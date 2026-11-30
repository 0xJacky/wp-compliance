<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Moderation,Store,Admin};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}wp_set_current_user(1);global $wpdb;$checks=[];$table=Store::table('tasks');$scope=new ReflectionMethod(Admin::class,'view_scope');
function rr_check($ok,$name){global $checks;if(!$ok){throw new RuntimeException($name);}$checks[]=$name;}
function rr_count($view,$id=null){global $wpdb,$table,$scope;return (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,$view).($id===null?'':$wpdb->prepare(' AND id=%d',$id)));}
function rr_row($id){global $wpdb,$table;return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id));}
function rr_task($post,$label,$manual=null){global $wpdb,$table;$comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'合成读者','comment_content'=>'待处理合成内容 '.$label,'comment_approved'=>0]);$task=Moderation::enqueue('comment',$comment,'report');$result=['complete'=>true,'risk'=>'high','findings'=>[['field'=>'content','risk'=>'high','labels'=>[['label'=>'fixture_risk','words'=>'保留证据']]]]];if($manual!==null){$result['manual']=$manual;}$wpdb->update($table,['state'=>'done','result'=>wp_json_encode($result)],['id'=>$task]);return rr_row($task);}
$wpdb->query('START TRANSACTION');
try{
 $settings=get_option('jyc_settings',[]);$settings['enabled']=false;update_option('jyc_settings',$settings,false);$wpdb->query("DELETE FROM $table");$post=wp_insert_post(['post_status'=>'draft','post_title'=>'处理状态测试']);
 foreach(['approve','acknowledge','restore','hide'] as $action){$row=rr_task($post,'legacy-'.$action,['action'=>$action,'reason'=>'已人工处理']);rr_check(rr_count('issues',$row->id)===0&&rr_count('resolved',$row->id)===1,'legacy '.$action.' is resolved without reprocessing or deleting evidence');}
 $temp=rr_task($post,'temporary',['action'=>'hide','reason'=>Moderation::TEMPORARY_HIDE_REASON]);rr_check(rr_count('issues',$temp->id)===1&&rr_count('resolved',$temp->id)===0,'legacy blanket temporary hide remains actionable until actually reviewed');
 $pending=rr_task($post,'explicit-pending',['action'=>'hide','reason'=>'待复核','resolved'=>false]);rr_check(rr_count('issues',$pending->id)===1,'explicit unresolved marker overrides the legacy handled-action fallback');
 $unhandled=rr_task($post,'unhandled');rr_check(rr_count('issues',$unhandled->id)===1,'a risky result with no human decision remains actionable');
 $raw=json_decode($unhandled->result,true);$duplicate=Moderation::enqueue('comment',(int)$unhandled->object_id,'live');$other=$raw;$other['findings'][0]['labels'][0]['words']='另一份检查的原始证据';$wpdb->update($table,['state'=>'done','result'=>wp_json_encode($other)],['id'=>$duplicate]);
 $calls=(int)get_option('jyc_mock_calls',0);Moderation::dispose($unhandled,'acknowledge','');$after=json_decode(rr_row($unhandled->id)->result,true);$sibling=json_decode(rr_row($duplicate)->result,true);
 rr_check(rr_count('issues',$unhandled->id)===0&&rr_count('issues',$duplicate)===0,'one human decision resolves report/live records of the exact same content version');
 rr_check($after['risk']===$raw['risk']&&$after['findings']==$raw['findings']&&$sibling['findings']==$other['findings'],'resolution preserves each record original risk and findings');
 rr_check($after['manual']['resolved']===true&&$sibling['manual']['resolved']===true,'resolved decision is recorded explicitly on matching completed reports');
 rr_check((int)get_option('jyc_mock_calls',0)===$calls,'moving handled content does not invoke the cloud provider');
 rr_check((string)get_comment($unhandled->object_id)->comment_approved==='0','acknowledgement does not change comment publication status');
 rr_check(rr_count('clean',$unhandled->id)===0&&rr_count('all',$unhandled->id)===1,'handled risky content remains in full history and is not mislabeled machine-clean');
 Moderation::dispose($temp,'hide',Moderation::TEMPORARY_HIDE_REASON);rr_check(json_decode(rr_row($temp->id)->result,true)['manual']['resolved']===false&&rr_count('issues',$temp->id)===1,'temporary holds created after this release also remain unresolved');
 $native=rr_task($post,'native');$settings['enabled']=true;update_option('jyc_settings',$settings,false);wp_set_comment_status($native->object_id,'approve');$native_result=json_decode(rr_row($native->id)->result,true);
 rr_check(rr_count('issues',$native->id)===0&&$native_result['manual']['source']==='wordpress','native WordPress approval also removes the matching completed issue');
 wp_update_comment(['comment_ID'=>(int)$native->object_id,'comment_content'=>'修改后的新版本 JYC_BLOCK']);$new=Moderation::current_task('comment',(int)$native->object_id);rr_check($new&&$new->fingerprint!==$native->fingerprint,'editing handled content creates a different review version');
 $wpdb->update($table,['state'=>'done','result'=>wp_json_encode($raw)],['id'=>$new->id]);rr_check(rr_count('issues',$new->id)===1&&rr_count('resolved',$new->id)===0,'a new risky content version does not inherit an earlier approval');
 $settings['enabled']=false;update_option('jyc_settings',$settings,false);$wpdb->query("DELETE FROM $table");$rows=[];for($i=0;$i<21;$i++){$rows[]=rr_task($post,'pagination-'.$i);}
 rr_check(rr_count('issues')===21,'initial actionable count uses the complete result set');Moderation::dispose($rows[0],'acknowledge','');
 $_GET=['tab'=>'tasks','view'=>'issues','tasks_page'=>2,'tasks_per_page'=>20];ob_start();Admin::page();$html=ob_get_clean();
 rr_check(rr_count('issues')===20&&str_contains($html,'第 1 / 1 页'),'handling the final row on the last page recalculates counts and clamps pagination');
 rr_check(!str_contains($html,'data-row-id="'.$rows[0]->id.'"')&&str_contains($html,'已处理'),'handled row leaves the actionable table and a resolved-history link is available');
 rr_check(rr_count('resolved')===1&&rr_count('all')===21,'handling does not delete task history');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{$wpdb->query('ROLLBACK');wp_cache_flush();}
