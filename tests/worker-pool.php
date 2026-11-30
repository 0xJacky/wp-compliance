<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Worker,Moderation,Store,Admin};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}
wp_set_current_user(1);global $wpdb;$checks=[];$table=Store::table('tasks');$ids=[];$tasks=[];
function pool_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
function pool_seed(int $post,int $count):array{global $ids,$tasks; $result=[];for($i=0;$i<$count;$i++){$id=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'并行测试读者','comment_content'=>'并行测试 '.wp_generate_uuid4(),'comment_approved'=>0]);$ids[]=$id;$task=Moderation::enqueue('comment',$id,'report');$tasks[]=$task;$result[]=$task;}return $result;}
function pool_run(int $children,?callable $change=null):array{
 global $wpdb,$table;$processes=[];$result=[];$max=0;$changed=false;$after=0;$begin=microtime(true);
 for($i=0;$i<$children;$i++){$pipes=[];$proc=proc_open([PHP_BINARY,'/tests/pool-child.php'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);$processes[]=[$proc,$pipes];}
 while(true){$running=0;foreach($processes as [$proc,$pipes]){if(proc_get_status($proc)['running']){$running++;}}
  $active=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='running'");$max=max($max,$active);
  if($change&&!$changed&&microtime(true)-$begin>.5){$change();$changed=true;}
  if($changed&&microtime(true)-$begin>1.5){$after=max($after,$active);}
  if(!$running){break;}if(microtime(true)-$begin>20){throw new RuntimeException('parallel worker test timeout');}usleep(40000);
 }
 foreach($processes as [$proc,$pipes]){foreach($pipes as $pipe){$result[]=stream_get_contents($pipe);fclose($pipe);}proc_close($proc);}
 return ['max'=>$max,'after_change'=>$after,'seconds'=>microtime(true)-$begin,'outputs'=>$result];
}
$heartbeat=get_option('jyc_dispatcher_heartbeat',null);$saved=get_option('jyc_settings',[]);$isolated=$wpdb->get_results("SELECT id,state,available,lease_until FROM $table WHERE state IN ('queued','running','error')",ARRAY_A);
try{
 $s=$saved;$s['enabled']=false;$s['queue_paused']=false;$s['worker_parallelism']=3;$s['worker_interval']=5;update_option('jyc_settings',$s,false);
 $wpdb->query("UPDATE $table SET state='done',available=UNIX_TIMESTAMP()+3600,lease_until=UNIX_TIMESTAMP()+3600 WHERE state IN ('queued','running','error')");
 pool_check(Worker::config()['parallelism']===3&&Worker::config()['interval']===5,'runtime config uses three workers and five-second batch intervals');
 pool_check(Worker::acquire(1)===1&&Worker::admitted(),'worker can acquire and verify ownership of a database slot');
 pool_check(Worker::acquire(2)===null,'nested worker entry cannot acquire another slot');Worker::release();pool_check(Worker::occupied()===0,'explicit release frees the database worker slot');
 $post=wp_insert_post(['post_type'=>'post','post_status'=>'draft','post_title'=>'多进程测试容器']);
 set_transient('jyc_mock_worker_delay',180,300);file_put_contents('/tmp/jyc-pool-test-calls.jsonl','');
 $round=pool_seed($post,9);$metrics=pool_run(5);
 pool_check($metrics['max']===3,'five processes process tasks concurrently but never exceed the three-worker limit');
 pool_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE id IN (".implode(',',$round).") AND state='done'")===9,'all concurrent tasks finish without lost claims');
 $events=array_filter(explode("\n",trim(file_get_contents('/tmp/jyc-pool-test-calls.jsonl'))));$keys=[];foreach($events as $event){$keys[]=json_decode($event,true)['data_id'];}
 pool_check(count($keys)===18&&count(array_unique($keys))===18,'each task field is submitted exactly once across competing processes');
 pool_check(Worker::occupied()===0,'completed parallel batches release all worker slots');
 $s['worker_parallelism']=2;update_option('jyc_settings',$s,false);$round=pool_seed($post,6);$metrics=pool_run(4);pool_check($metrics['max']===2,'updated two-worker cap applies to fresh batches');
 $s['worker_parallelism']=3;update_option('jyc_settings',$s,false);$round=pool_seed($post,15);
 $metrics=pool_run(4,static function()use(&$s){$s['queue_paused']=true;update_option('jyc_settings',$s,false);});
 pool_check($metrics['max']===3&&$metrics['seconds']<4,'a background pause is read during a live batch and stops further task claims promptly');
 pool_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE id IN (".implode(',',$round).") AND state='queued'")>0,'pausing preserves unprocessed tasks in the queue');
 pool_check(Worker::acquire()===null,'paused queue cannot acquire new worker slots');
 $s['queue_paused']=false;update_option('jyc_settings',$s,false);$metrics=pool_run(4,static function()use(&$s){$s['worker_parallelism']=1;update_option('jyc_settings',$s,false);});
 pool_check($metrics['max']<=3&&$metrics['after_change']<=1,'reducing parallelism takes effect after in-flight content finishes');
 $pipes=[];$proc=proc_open([PHP_BINARY,'/tests/pool-child.php','hold-exit'],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);proc_close($proc);pool_check(Worker::occupied()===0,'database connection exit releases a worker slot even without explicit cleanup');
 $save=new ReflectionMethod(Admin::class,'save_settings');$feedback=$save->invoke(null,['worker_parallelism'=>'4','worker_interval'=>'2']);pool_check(empty($feedback['errors'])&&get_option('jyc_settings')['worker_parallelism']===4&&get_option('jyc_settings')['worker_interval']===2,'backend accepts independently validated worker settings');
 $feedback=$save->invoke(null,['worker_parallelism'=>'7','worker_interval'=>'0']);pool_check(isset($feedback['errors']['worker_parallelism'],$feedback['errors']['worker_interval'])&&get_option('jyc_settings')['worker_parallelism']===4&&get_option('jyc_settings')['worker_interval']===2,'invalid worker settings preserve the previous values with field errors');
 $pending=pool_seed($post,1)[0];$calls=(int)get_option('jyc_mock_calls',0);Worker::cli_config(true);
 pool_check(Worker::dispatcher_alive(),'CLI dispatcher publishes a short-lived health heartbeat');Worker::cron();
 pool_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d",$pending))==='queued'&&(int)get_option('jyc_mock_calls',0)===$calls,'WordPress fallback does not dispatch extra work while the system pool is healthy');
 update_option('jyc_dispatcher_heartbeat',time()-91,false);Worker::cron();
 pool_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d",$pending))==='done','WordPress fallback resumes processing when the dispatcher heartbeat expires');
 $reverted=pool_seed($post,1)[0];$wpdb->update($table,['state'=>'stale'],['id'=>$reverted]);$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$reverted));Moderation::enqueue($row->kind,(int)$row->object_id,$row->mode);
 pool_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d",$reverted))==='queued','a current content version can resume its previously superseded task');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{
 if($heartbeat===null){delete_option('jyc_dispatcher_heartbeat');}else{update_option('jyc_dispatcher_heartbeat',$heartbeat,false);}
 Worker::release();delete_transient('jyc_mock_worker_delay');update_option('jyc_settings',$saved,false);delete_transient('jyc_settings_feedback_1');
 if($tasks){$wpdb->query("DELETE FROM $table WHERE id IN (".implode(',',$tasks).")");}
 foreach($ids as $id){wp_delete_comment($id,true);}if(isset($post)){wp_delete_post($post,true);}foreach($isolated as $row){$id=$row['id'];unset($row['id']);$wpdb->update($table,$row,['id'=>$id]);}
 wp_cache_flush();
}
