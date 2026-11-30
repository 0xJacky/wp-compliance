<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Moderation,Store,Admin,Presentation};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];$table=Store::table('tasks');
function spam_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
$wpdb->query('START TRANSACTION');
try {
 $s=get_option('jyc_settings',[]);$s['enabled']=false;$s['queue_paused']=false;update_option('jyc_settings',$s,false);
 $post=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'垃圾评论排除测试','post_content'=>'本地合成数据。']);
 $spam=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'JYC_BLOCK 垃圾昵称','comment_content'=>'JYC_BLOCK 垃圾正文','comment_approved'=>'spam']);
 $s['enabled']=true;update_option('jyc_settings',$s,false);
 $calls=(int)get_option('jyc_mock_calls',0);$created=true;
 spam_check(Moderation::enqueue('comment',$spam,'live',$created)===0&&!$created,'direct enqueue excludes both spam text and author name');
 do_action('comment_post',$spam,'spam',[]);do_action('edit_comment',$spam);
 spam_check(!(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE kind='comment' AND object_id=%d",$spam)),'new and edited spam comment hooks create no moderation tasks');
 Moderation::start_scan($summary);
 spam_check(!(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE kind='comment' AND object_id=%d",$spam)),'historical scan excludes WordPress spam comments');
 spam_check((int)get_option('jyc_mock_calls',0)===$calls,'excluding spam and scanning only enqueue work, without provider calls');
 // Isolate worker behavior from any ordinary local queue inside this rolled-back transaction.
 $wpdb->query("UPDATE $table SET state='done' WHERE state IN ('queued','running')");
 $legacy=[];
 foreach(['queued','running','error'] as $state){
  $id=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'待排除昵称','comment_content'=>'JYC_BLOCK 后标记垃圾','comment_approved'=>0]);
  $task=Moderation::enqueue('comment',$id,'live');$wpdb->update($table,['state'=>$state,'claim_token'=>'legacy-claim','lease_until'=>time()+600],['id'=>$task]);
  $wpdb->update($wpdb->comments,['comment_approved'=>'spam'],['comment_ID'=>$id]);clean_comment_cache($id);$legacy[$state]=[$id,$task];
 }
 $calls=(int)get_option('jyc_mock_calls',0);Moderation::work(2);
 foreach($legacy as $state=>[$id,$task]){
  $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$task));
  spam_check($row->state==='skipped'&&$row->claim_token===''&&(int)$row->lease_until===0,'legacy '.$state.' spam task is skipped and its worker lease revoked');
 }
 spam_check((int)get_option('jyc_mock_calls',0)===$calls,'skipped legacy tasks make no provider calls and are not marked clean');
 $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$legacy['queued'][1]));
 spam_check(str_contains(Presentation::result($row),'垃圾评论')&&str_contains(Presentation::result($row),'已跳过')&&!str_contains(Presentation::result($row),'未发现风险'),'skipped report explicitly distinguishes exclusion from a clean result');
 ob_start();do_action('manage_comments_custom_column','jyc_review',$spam);$html=ob_get_clean();spam_check(str_contains($html,'已跳过'),'native WordPress comment review column shows why spam is excluded');
 $data=apply_filters('wp_update_comment_data',['comment_content'=>'编辑后的垃圾内容','comment_approved'=>'spam'],['comment_ID'=>$spam,'comment_approved'=>'spam','comment_content'=>'old'],[]);
 spam_check($data['comment_approved']==='spam','editing a spam comment preserves its native spam state');
 $id=$legacy['queued'][0];$task=$legacy['queued'][1];wp_set_comment_status($id,'hold');
 spam_check(Moderation::current_task('comment',$id)->state==='queued','restoring from spam resumes review for the same content');
 Moderation::work(3);$row=Moderation::current_task('comment',$id);
 spam_check($row->state==='done'&&(int)get_option('jyc_mock_calls',0)>$calls,'restored ordinary comment is reviewed normally');
 spam_check(get_comment($id)->comment_approved==='0','machine review of restored comments still waits for WordPress manual approval');
 wp_set_comment_status($id,'spam');
 spam_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d",$task))==='done','completed historical results remain preserved when a comment is later marked spam');
 $blocked=false;try{Moderation::dispose($row,'approve','不应通过插件公开垃圾评论');}catch(Throwable $e){$blocked=str_contains($e->getMessage(),'垃圾评论');}
 spam_check($blocked&&get_comment($id)->comment_approved==='spam','plugin dispositions cannot bypass the WordPress spam decision');
 // A new queued task becomes spam through WordPress's real transition hook.
 $another=wp_insert_comment(['comment_post_ID'=>$post,'comment_content'=>'正常待审评论','comment_approved'=>0]);$q=Moderation::enqueue('comment',$another,'live');wp_set_comment_status($another,'spam');
 spam_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d",$q))==='skipped','marking a queued comment as spam cancels its pending task immediately');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_cache_flush();}
