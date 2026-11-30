<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Moderation,Store,Worker,Presentation,Admin};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}
wp_set_current_user(1);global $wpdb;$checks=[];$calls=[];$file='/tmp/jyc-website-scope-image.png';
function ws_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
$observe=static function($pre,$args,$url)use(&$calls){if(wp_parse_url($url,PHP_URL_HOST)==='green-cip.cn-shanghai.aliyuncs.com'){parse_str($args['body']??'',$params);if(($params['Action']??'')==='TextModerationPlus'){$calls[]=json_decode($params['ServiceParameters']??'{}',true)['content']??'';}}return $pre;};
add_filter('pre_http_request',$observe,9,3);$wpdb->query('START TRANSACTION');
try{
 $settings=get_option('jyc_settings',[]);$settings['enabled']=false;$settings['queue_paused']=false;update_option('jyc_settings',$settings,false);$table=Store::table('tasks');$wpdb->query("DELETE FROM $table");
 $post=wp_insert_post(['post_title'=>'网站字段边界测试','post_status'=>'draft']);
 $comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'合成读者','comment_content'=>'这是正常的评论。','comment_author_url'=>'https://example.invalid/JYC_BLOCK/JYC_META_URL_ONLY','comment_approved'=>0]);
 $snapshot=Moderation::snapshot('comment',$comment);$fingerprint=Moderation::fingerprint($snapshot);
 ws_check($snapshot['fields']['url']===get_comment($comment)->comment_author_url,'website remains stored as metadata instead of being erased');
 $calls=[];$result=Moderation::inspect($snapshot,'comment','website-boundary');
 ws_check($result['risk']==='none'&&$result['chunks']===2,'comment name and body are checked without flagging the separate website field');
 ws_check(count($calls)===2&&!str_contains(implode('\n',$calls),'JYC_META_URL_ONLY'),'website metadata is never sent to text moderation');
 ws_check(Moderation::fingerprint(Moderation::snapshot('comment',$comment))===$fingerprint,'inspection-scope correction does not change task fingerprints or create global content changes');
 $calls=[];$result=Moderation::text_fields(['url'=>'https://example.invalid/JYC_BLOCK/JYC_META_URL_ONLY'],'profile','website-profile');ws_check($result['risk']==='none'&&!$calls,'profile website-only changes do not use a comment-text detector');
 $result=Moderation::text_fields(['content'=>'正文实际写出的链接 https://example.invalid/JYC_BLOCK'],'comment','body-link');ws_check($result['risk']==='high'&&($result['findings'][0]['field']??'')==='content','URLs actually written in comment text remain part of text review');
 $result=Moderation::text_fields(['name'=>'JYC_BLOCK 昵称'],'comment','name-risk');ws_check($result['risk']==='high','nickname risk detection is retained');
 $result=Moderation::text_fields(['description'=>'JYC_BLOCK 个人简介'],'profile','profile-bio');ws_check($result['risk']==='high','profile descriptions still undergo content review');
 $result=Moderation::text_fields(['url'=>'JYC_BLOCK 文章字段'],'post','post-field');ws_check($result['risk']==='high','website-metadata exclusion is not a global URL or label whitelist');
 $url_finding=['field'=>'url','risk'=>'high','labels'=>[['label'=>'pt_to_contact','words'=>'https://example.invalid/']]];
 $body_finding=['field'=>'content','risk'=>'medium','labels'=>[['label'=>'fixture_risk']]];
 $legacy=['risk'=>'high','complete'=>true,'cursor'=>3,'findings'=>[$url_finding],'chunks'=>3,'manual'=>['action'=>'acknowledge','reason'=>'原复核记录']];
 $fixed=Moderation::normalize_website_result($legacy,'comment');
 ws_check($fixed['risk']==='none'&&!$fixed['findings'],'completed website-only findings no longer classify a comment as risky');
 ws_check($fixed['website_field_exclusion']['excluded_findings']===[$url_finding]&&$fixed['website_field_exclusion']['previous_risk']==='high','original website evidence is preserved in correction details');
 ws_check($fixed['manual']===$legacy['manual'],'reclassification preserves prior human review notes');
 $mixed=$legacy;$mixed['findings'][]=$body_finding;$fixed=Moderation::normalize_website_result($mixed,'comment');ws_check($fixed['risk']==='medium'&&$fixed['findings']===[$body_finding],'mixed body and website findings retain the actual body risk');
 $unknown=$legacy;$unknown['findings'][]=['field'=>'content','labels'=>[]];ws_check(Moderation::normalize_website_result($unknown,'comment')['risk']==='unknown','unexplained remaining findings never become a clean result');
 $uncovered=$legacy;$uncovered['uncovered']=['需要人工查看的内容'];ws_check(Moderation::normalize_website_result($uncovered,'comment')['risk']==='medium','uncovered content still needs manual review after website findings are excluded');
 $partial=$legacy;$partial['complete']=false;ws_check(Moderation::normalize_website_result($partial,'comment')===$partial,'unfinished inspection evidence is not reclassified as clean');
 $error=$legacy;$error['error']='未完成';ws_check(Moderation::normalize_website_result($error,'comment')===$error,'failed checks do not become clean by discarding a website finding');
 ws_check(Moderation::normalize_website_result($legacy,'post')===$legacy,'article and image result interpretation is unaffected');
 file_put_contents($file,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=').'JYC_BLOCK_IMAGE');
 $with_image=$snapshot;$with_image['images']=[['file'=>$file,'url'=>'https://example.invalid/test.png']];$result=Moderation::inspect($with_image,'comment','legacy-image-cursor',$legacy);
 ws_check($result['risk']==='high'&&$result['images']===1&&in_array('image',array_column($result['findings'],'field'),true),'old cursors restart safely so removing a website operation cannot skip comment images');
 $calls=[];$resume=['risk'=>'none','findings'=>[],'chunks'=>1,'images'=>0,'cursor'=>1,'inspection_scope'=>'content-without-website-v1'];Moderation::inspect($snapshot,'comment','new-cursor',$resume);ws_check($calls===['这是正常的评论。'],'new-plan checkpoints retain already completed text rather than repeating it');
 $task=Moderation::enqueue('comment',$comment,'report');$wpdb->update($table,['state'=>'done','result'=>wp_json_encode($legacy)],['id'=>$task]);$before_calls=(int)get_option('jyc_mock_calls',0);$before_count=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table");
 $stats=Moderation::normalize_website_results();$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$task));
 ws_check($stats['cleared']===1&&$row->state==='done'&&$row->fingerprint===$fingerprint,'stored website-only reports are corrected in place under their original task identity');
 ws_check((int)get_option('jyc_mock_calls',0)===$before_calls&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===$before_count,'correcting completed reports makes no new cloud calls or duplicate tasks');
 ws_check(Moderation::normalize_website_results()['adjusted']===0,'report correction is idempotent');
 ws_check(get_comment($comment)->comment_approved==='0','corrected reports do not automatically publish comments');
 ws_check(str_contains(Presentation::result($row),'已排除独立网站字段')&&str_contains(Presentation::result($row),'未发现风险'),'corrected report clearly explains the website-field exclusion');
 $scope=new ReflectionMethod(Admin::class,'view_scope');ws_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,'issues'))===0&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,'clean'))===0&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,'resolved'))===1,'corrected website-only reports leave issues; one already reviewed is listed under 已处理 only');
 $wpdb->update($table,['result'=>wp_json_encode($mixed)],['id'=>$task]);Worker::cli_config(true);$updated=json_decode($wpdb->get_var($wpdb->prepare("SELECT result FROM $table WHERE id=%d",$task)),true);ws_check($updated['risk']==='medium'&&isset($updated['website_field_exclusion']),'dispatcher also corrects results completed by an older in-flight worker');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{$wpdb->query('ROLLBACK');wp_cache_flush();remove_filter('pre_http_request',$observe,9);if(is_file($file)){unlink($file);}}
