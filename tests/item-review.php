<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Admin,Moderation,Presentation,Store};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);
wp_set_current_user(1);global $wpdb;$checks=[];$table=Store::table('tasks');
function ir_check($yes,$label){global $checks;if(!$yes)throw new RuntimeException($label);$checks[]=$label;}
function ir_task($id){global $wpdb,$table;return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id));}
function ir_complete($kind,$id){global $wpdb,$table;$t=Moderation::enqueue($kind,$id,'report');$r=Moderation::inspect(Moderation::snapshot($kind,$id),$kind,'item-review-test');$wpdb->update($table,['state'=>'done','result'=>wp_json_encode($r)],['id'=>$t]);return ir_task($t);}
function ir_reject($fn,$label){$denied=false;try{$fn();}catch(Throwable $e){$denied=true;}ir_check($denied,$label);}
$wpdb->query('START TRANSACTION');
try{
 $settings=get_option('jyc_settings',[]);$settings['enabled']=false;update_option('jyc_settings',$settings,false);
 $p=wp_insert_post(['post_title'=>'逐条处理合成文章','post_status'=>'draft','post_content'=>'正文正常。']);
 $u=wp_insert_user(['user_login'=>'item_review_'.str_replace('-','',wp_generate_uuid4()),'user_pass'=>wp_generate_password(32),'display_name'=>'JYC_BLOCK 旧名称','nickname'=>'旧昵称','role'=>'subscriber']);
 $c=wp_insert_comment(['comment_post_ID'=>$p,'user_id'=>$u,'comment_author'=>'JYC_BLOCK 旧名称','comment_content'=>'正常正文，保留这段内容。','comment_author_url'=>'https://example.invalid/','comment_approved'=>0]);
 $other=wp_insert_comment(['comment_post_ID'=>$p,'user_id'=>$u,'comment_author'=>'JYC_BLOCK 旧名称','comment_content'=>'另一条历史评论。','comment_approved'=>0]);
 $settings['enabled']=true;update_option('jyc_settings',$settings,false);$t=ir_complete('comment',$c);
 ir_check(str_contains(Presentation::result($t),'问题位置：<strong>昵称'),'nickname-only issue is visible without expanding raw details');
 ir_check(str_contains(Presentation::publication($t),'待审核（不公开）'),'current visibility is displayed independently from risk');
 $ui=new ReflectionMethod(Admin::class,'item_review');$html=$ui->invoke(null,$t);
 ir_check(str_contains($html,'处理这条内容')&&str_contains($html,'改名并重新检查')&&str_contains($html,'生成新昵称')&&!str_contains($html,'名字改为匿名'),'each current comment has individual editing and random nickname generation');
 ir_check(str_contains($html,'只修改本条评论')&&str_contains($html,'正常正文')&&str_contains($html,'<details class="jyc-name-tools" open>'),'nickname findings expand name editing and preserve the original body preview');
 wp_set_current_user($u);ir_reject(fn()=>Moderation::rename($t,'新名字','权限测试'),'ordinary users cannot invoke admin rename');wp_set_current_user(1);
 ir_reject(fn()=>Moderation::rename($t,'','空名字'),'empty names are rejected');
 ir_reject(fn()=>Moderation::rename($t,'<script>bad</script>','注入'),'markup in names is rejected');
 ir_reject(fn()=>Moderation::rename($t,'JYC_BLOCK 新风险','风险名称'),'proposed risky name is rejected before any write');
 ir_check(get_comment($c)->comment_author==='JYC_BLOCK 旧名称','rejected names leave original author intact');
 $fail=static fn($pre,$args,$url)=>str_contains($url,'green-cip')?new WP_Error('fixture','network'): $pre;add_filter('pre_http_request',$fail,11,3);
 ir_reject(fn()=>Moderation::rename($t,'正常名字','网络异常'),'provider failure leaves the original name intact');remove_filter('pre_http_request',$fail,11);
 ir_check(get_comment($c)->comment_author==='JYC_BLOCK 旧名称','failed validation did not partially update the comment');
 $next=Moderation::rename($t,"读者 O'Reilly",'');$new=get_comment($c);
 ir_check($new->comment_author==="读者 O'Reilly"&&$new->comment_content==='正常正文，保留这段内容。','rename updates only the target author and preserves apostrophes and body');
 ir_check((string)$new->comment_approved==='0','renaming a held comment does not automatically publish it');
 ir_check(get_comment($other)->comment_author==='JYC_BLOCK 旧名称'&&get_userdata($u)->display_name==='JYC_BLOCK 旧名称','other comments and account name are untouched');
 ir_check(ir_task($t->id)->state==='stale'&&ir_task($next)->state==='queued','old evidence is archived and a new fingerprint is queued');
 ir_check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE kind='comment' AND object_id=%d AND state='queued'",$c))===1,'one edit schedules one fresh report without a duplicate live task');
 $log=json_decode($wpdb->get_var("SELECT detail FROM ".Store::table('audit')." WHERE event='manual_rename' ORDER BY id DESC LIMIT 1"),true);
 ir_check($log['original']['name']==='JYC_BLOCK 旧名称'&&$log['new_name']==="读者 O'Reilly"&&$log['reason']==='','rename accepts an empty optional reason and retains original and new names in the audit evidence');
 ir_reject(fn()=>Moderation::rename($t,'另一个名称','旧记录'),'old reports cannot overwrite a newer edit');
 $clean=ir_complete('comment',$c);ir_check(json_decode($clean->result,true)['risk']==='none','fresh check no longer flags the corrected name');
 Moderation::dispose($clean,'approve','人工确认仅署名问题已修正');
 ir_check((string)get_comment($c)->comment_approved==='1','publishing requires an explicit separate human approval');
 $profile=ir_complete('profile',$u);Moderation::rename($profile,'中性读者','修正账号公开名');
 ir_check(get_userdata($u)->display_name==='中性读者'&&get_userdata($u)->nickname==='中性读者','profile edit changes display name and nickname');
 ir_check(str_starts_with(get_userdata($u)->user_login,'item_review_')&&get_comment($other)->comment_author==='JYC_BLOCK 旧名称','profile edit preserves login identity and historical comment signatures');
 $task=ir_complete('comment',$other);$wpdb->update($wpdb->comments,['comment_content'=>'后来更新的正文'],['comment_ID'=>$other]);clean_comment_cache($other);
 ir_reject(fn()=>Moderation::rename($task,'过时编辑','版本冲突'),'stale fingerprints block name edits');
 $task=ir_complete('comment',$other);wp_set_comment_status($other,'spam');ir_reject(fn()=>Moderation::rename($task,'正常名字','垃圾评论'),'spam comments cannot be edited through review actions');
 $_GET=['tab'=>'tasks','view'=>'all'];ob_start();Admin::page();$page=ob_get_clean();
 $dom=new DOMDocument();libxml_use_internal_errors(true);$dom->loadHTML('<?xml encoding="utf-8" ?>'.$page);$xp=new DOMXPath($dom);
 ir_check($xp->query('//form//form')->length===0,'individual forms never nest inside bulk forms');
 ir_check($xp->query('//input[@name="task_ids[]" and @form="jyc-bulk-form"]')->length>0&&$xp->query('//form[@id="jyc-bulk-form"]')->length===1,'external checkboxes remain associated with the one bulk form');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{$wpdb->query('ROLLBACK');wp_cache_flush();wp_set_current_user(1);}
