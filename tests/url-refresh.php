<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Moderation,Store,UrlRules,Admin,Worker};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}wp_set_current_user(1);global $wpdb;$checks=[];$table=Store::table('tasks');
function ur_check($ok,$name){global $checks;if(!$ok){throw new RuntimeException($name);}$checks[]=$name;}
$wpdb->query('START TRANSACTION');
try {
 $options=get_option('jyc_settings',[]);$options['enabled']=false;$options['url_allowlist']='blog.example';unset($options['url_allowlist_refresh']);update_option('jyc_settings',$options,false);$wpdb->query("DELETE FROM $table");
 ur_check(UrlRules::status()['total']===0&&str_contains(UrlRules::status_text(UrlRules::status()),'暂无'),'empty completed-report state is clear');
 $post=wp_insert_post(['post_status'=>'draft','post_title'=>'白名单更新进度测试']);$ids=[];
 $finding=['field'=>'content','offset'=>0,'risk'=>'high','source_urls'=>['https://blog.example/a'],'labels'=>[['label'=>'pt_to_contact','words'=>'blog.example']]];
 $raw=['complete'=>true,'risk'=>'high','findings'=>[$finding],'manual'=>['action'=>'hide','reason'=>'人工隐藏','resolved'=>true]];
 for($i=0;$i<251;$i++) {$comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'合成读者','comment_content'=>'https://blog.example/a '.$i,'comment_approved'=>0]);$id=Moderation::enqueue('comment',$comment,'report');$wpdb->update($table,['state'=>'done','result'=>wp_json_encode($raw)],['id'=>$id]);$ids[]=$id;}
 $bad=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'合成读者','comment_content'=>'无完整检测结果','comment_approved'=>0]);$bad_id=Moderation::enqueue('comment',$bad,'report');$wpdb->update($table,['state'=>'done','result'=>wp_json_encode(['complete'=>true,'risk'=>'none'])],['id'=>$bad_id]);
 $pending=Moderation::enqueue('comment',$bad,'live');
 $before_calls=(int)get_option('jyc_mock_calls',0);$before_tasks=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table");$snapshot=Moderation::fingerprint(Moderation::snapshot('comment',(int)$wpdb->get_var($wpdb->prepare("SELECT object_id FROM $table WHERE id=%d",$ids[0]))));
 ur_check(UrlRules::status()===['total'=>251,'checked'=>0,'ignored'=>0,'pending'=>251],'progress counts valid completed reports and excludes pending or malformed results');
 UrlRules::normalize(1);$s=UrlRules::status();ur_check($s['checked']===1&&$s['pending']===250&&str_contains(UrlRules::status_text($s),'后台继续处理'),'partial background batches show checked and remaining counts');
 $old_policy=UrlRules::policy();$status=UrlRules::refresh();
 ur_check(UrlRules::policy()!==$old_policy,'explicit refresh re-evaluates reports even if the configured whitelist did not change');
 ur_check($status===['total'=>251,'checked'=>0,'ignored'=>0,'pending'=>251],'explicit refresh only queues work and returns before processing reports');
 $stamp=wp_next_scheduled('jyc_url_rules_update');ur_check((bool)$stamp,'refresh schedules a persistent background event');UrlRules::schedule();ur_check(wp_next_scheduled('jyc_url_rules_update')===$stamp,'repeated scheduling does not create duplicate events');
 wp_unschedule_event($stamp,'jyc_url_rules_update');do_action('jyc_url_rules_update');$status=UrlRules::status();ur_check($status['checked']===250&&$status['pending']===1&&(bool)wp_next_scheduled('jyc_url_rules_update'),'one background callback handles a bounded batch and schedules its continuation');
 wp_unschedule_event(wp_next_scheduled('jyc_url_rules_update'),'jyc_url_rules_update');do_action('jyc_url_rules_update');$status=UrlRules::status();ur_check($status===['total'=>251,'checked'=>251,'ignored'=>251,'pending'=>0],'background continuation completes all batches with exact counts');
 ur_check((int)get_option('jyc_mock_calls',0)===$before_calls&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===$before_tasks,'refresh makes no cloud calls and creates no duplicate scan tasks');
 $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$ids[0]));$result=json_decode($row->result,true);
 ur_check($result['risk']==='none'&&$result['manual']==$raw['manual']&&$row->fingerprint===$snapshot,'refresh preserves content version and manual decisions while clearing whitelisted evidence');
 ur_check((string)get_comment($row->object_id)->comment_approved==='0'&&get_post_status($post)==='draft','report refresh does not publish or restore any content');
 ur_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d",$pending))==='queued','pending tasks are left pending');
 $digest=hash('sha256',serialize($wpdb->get_results("SELECT id,result FROM $table ORDER BY id",ARRAY_A)));UrlRules::status();
 ur_check($digest===hash('sha256',serialize($wpdb->get_results("SELECT id,result FROM $table ORDER BY id",ARRAY_A))),'reading progress does not mutate reports');
 $s=get_option('jyc_settings',[]);$s['url_allowlist']='';update_option('jyc_settings',$s,false);$status=UrlRules::refresh();ur_check($status['pending']===251,'removing rules also queues background restoration');UrlRules::background();UrlRules::background();$status=UrlRules::status();$result=json_decode($wpdb->get_var($wpdb->prepare("SELECT result FROM $table WHERE id=%d",$ids[0])),true);
 ur_check($status['pending']===0&&$result['risk']==='high'&&$result['findings']==$raw['findings'],'clearing the whitelist explicitly refreshes and restores prior evidence');
 $s=get_option('jyc_settings',[]);$s['url_allowlist']='blog.example';update_option('jyc_settings',$s,false);UrlRules::normalize(1);Worker::cli_config(true);Worker::cli_config(true);
 ur_check(UrlRules::status()['pending']===0,'existing dispatcher heartbeat completes remaining report batches');
 $_GET=['tab'=>'settings'];ob_start();Admin::page();$html=ob_get_clean();
 ur_check(str_contains($html,'name="operation" value="refresh_url_reports"')&&str_contains($html,'保存并更新已有报告')&&str_contains($html,'data-jyc-url-status'),'settings exposes a clearly named update button and live progress region');
 $dom=new DOMDocument();libxml_use_internal_errors(true);$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);$xp=new DOMXPath($dom);
 ur_check($xp->query('//div[@class="jyc-settings-actions"]//button[@value="refresh_url_reports"]')->length===1&&$xp->query('//td//button[@value="refresh_url_reports"]')->length===0&&$xp->query('//div[@class="jyc-settings-actions"]//input[@name="jyc-save"]')->length===1,'report refresh sits beside Save Settings outside the settings table');
 ur_check(str_contains($html,'data-jyc-settings-feedback'),'settings has inline asynchronous feedback next to its footer actions');
 ur_check(str_contains($html,'不重复调用阿里云')&&str_contains($html,'data-pending="0"'),'completed status explains that no cloud re-scan is needed');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_cache_flush();}
