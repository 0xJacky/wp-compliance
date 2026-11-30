<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Moderation,Worker,Store,Admin,Presentation};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}
wp_set_current_user(1);global $wpdb;$checks=[];$table=Store::table('tasks');
function rv_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
function rv_render(string $view='',array $extra=[]):string{$_GET=['page'=>'compliance','tab'=>'tasks','status'=>'all']+$extra;if($view!==''){$_GET['view']=$view;}ob_start();Admin::page();return ob_get_clean();}
function rv_rows(string $html):array{preg_match_all('/<tr data-row-id="(\d+)"/',$html,$m);return array_map('intval',$m[1]);}
$wpdb->query('START TRANSACTION');
try{
 $s=get_option('jyc_settings',[]);$s['enabled']=false;$s['queue_paused']=false;$s['review_retry_limit']=5;update_option('jyc_settings',$s,false);
 $wpdb->query("DELETE FROM $table");
 $post=wp_insert_post(['post_type'=>'post','post_status'=>'draft','post_title'=>'结果分类与重试测试']);
 $comments=[];$tasks=[];
 foreach(['clean','low','medium','high','unknown','waiting','failure','unsupported','spam','stale'] as $key){$comments[$key]=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'本地合成读者','comment_content'=>'合成内容 '.$key,'comment_approved'=>0]);$tasks[$key]=Moderation::enqueue('comment',$comments[$key],'report');}
 foreach(['clean'=>'none','low'=>'low','medium'=>'medium','high'=>'high','unknown'=>'unknown','spam'=>'none'] as $key=>$risk){$wpdb->update($table,['state'=>'done','result'=>wp_json_encode(['risk'=>$risk,'complete'=>true])],['id'=>$tasks[$key]]);}
 $wpdb->update($table,['state'=>'error','tries'=>3,'available'=>time()-1,'result'=>wp_json_encode(['error'=>'阿里云请求失败，请稍后重试。','cursor'=>1,'chunks'=>1,'risk'=>'none'])],['id'=>$tasks['failure']]);
 $wpdb->update($table,['state'=>'error','tries'=>1,'available'=>0,'result'=>wp_json_encode(['error'=>'图片格式／尺寸不支持自动审核，需人工处理。'])],['id'=>$tasks['unsupported']]);
 $wpdb->update($table,['state'=>'stale'],['id'=>$tasks['stale']]);$wpdb->update($wpdb->comments,['comment_approved'=>'spam'],['comment_ID'=>$comments['spam']]);clean_comment_cache($comments['spam']);
 $expected=[$tasks['low'],$tasks['medium'],$tasks['high'],$tasks['unknown']];$rows=rv_rows(rv_render());sort($rows);sort($expected);rv_check($rows===$expected,'default view contains only risk or uncertain completed results');
 rv_check(rv_rows(rv_render('clean'))===[$tasks['clean']],'clean results are separated from risk results and current spam comments');
 rv_check(rv_rows(rv_render('pending'))===[$tasks['waiting']],'pending view contains neither failed nor completed records');
 rv_check(count(rv_rows(rv_render('errors')))===2,'failed checks are separated from actual risk findings');
 rv_check(count(rv_rows(rv_render('all')))===10,'all-records view retains the complete history including superseded records');
 $html=rv_render('clean');rv_check(str_contains($html,'view=clean')&&str_contains($html,'name="view" value="clean"'),'category is preserved in pagination and action context');
 $html=rv_render('issues',['tasks_page'=>99]);rv_check(str_contains($html,'第 1 / 1 页'),'category pagination clamps to its own result count');
 $html=rv_render('errors');rv_check(str_contains($html,'检查失败不代表发现风险'),'failure category explicitly distinguishes errors from risk results');
 $count=Moderation::schedule_failed_retries();rv_check($count===1,'recoverable legacy failures automatically return to the queue');
 $retry=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$tasks['failure']));$result=json_decode($retry->result,true);
 rv_check($retry->state==='queued'&&(int)$retry->tries===3&&$result['cursor']===1,'retry preserves both prior attempts and completed checkpoints');
 rv_check(isset($result['next_retry_at'])&&str_contains(Presentation::result($retry),'自动重试'),'retry report announces its automatic retry state');
 $permanent=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$tasks['unsupported']));rv_check($permanent->state==='error'&&(json_decode($permanent->result,true)['retry_stopped']??'')==='input','unsupported image input remains actionable instead of an infinite retry loop');
 rv_check(Moderation::schedule_failed_retries()===0,'repeat scheduling does not reset attempts or duplicate queued work');
 $wpdb->update($table,['state'=>'error','tries'=>6,'result'=>wp_json_encode(['error'=>'阿里云请求失败，请稍后重试。','retry_stopped'=>'limit'])],['id'=>$tasks['failure']]);
 rv_check(Moderation::schedule_failed_retries()===0,'default retry limit stops after five retries plus the initial attempt');
 $s['review_retry_limit']=6;update_option('jyc_settings',$s,false);rv_check(Moderation::schedule_failed_retries()===1,'increasing the backend limit permits remaining retries without clearing past attempts');
 $s['review_retry_limit']=0;update_option('jyc_settings',$s,false);$wpdb->update($table,['state'=>'error','tries'=>1],['id'=>$tasks['failure']]);rv_check(Moderation::schedule_failed_retries()===0,'zero retry setting disables automatic rescheduling');
 $s['review_retry_limit']=5;$s['queue_paused']=true;update_option('jyc_settings',$s,false);rv_check(Moderation::schedule_failed_retries()===0,'queue pause also pauses automatic retry scheduling');
 $s['queue_paused']=false;update_option('jyc_settings',$s,false);
 // Real worker failure and backoff; avoid processing the other isolated fixtures.
 $wpdb->query("UPDATE $table SET available=UNIX_TIMESTAMP()+3600 WHERE state='queued'");
 $bad=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'重试读者','comment_content'=>'JYC_ERROR','comment_approved'=>0]);$bad_task=Moderation::enqueue('comment',$bad,'live');
 $before=time();Moderation::work(1);$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$bad_task));
 rv_check($row->state==='queued'&&(int)$row->tries===1&&(int)$row->available>=$before+60,'first recoverable error schedules the first retry after one minute');
 $wpdb->update($table,['tries'=>5,'available'=>0],['id'=>$bad_task]);Moderation::work(1);$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$bad_task));
 rv_check($row->state==='error'&&(int)$row->tries===6&&(json_decode($row->result,true)['retry_stopped']??'')==='limit','real worker retains an exhausted task in the failure list');
 rv_check(str_contains(Presentation::result($row),'自动重试上限'),'exhausted task explains why automatic retries have stopped');
 $save=new ReflectionMethod(Admin::class,'save_settings');$feedback=$save->invoke(null,['review_retry_limit'=>'11']);rv_check(isset($feedback['errors']['review_retry_limit'])&&get_option('jyc_settings')['review_retry_limit']===5,'invalid retry setting preserves the configured limit');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{$wpdb->query('ROLLBACK');wp_cache_flush();}
