<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{UrlRules,Moderation,Store,Admin,Worker,Presentation};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}
wp_set_current_user(1);global $wpdb;$checks=[];$calls=0;$wpdb->query('START TRANSACTION');
function ua_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
function ua_rules($rules){$options=get_option('jyc_settings',[]);$options['url_allowlist']=$rules;update_option('jyc_settings',$options,false);}
function ua_finding($words,$sources=null,$labels=[],$field='content'){$f=['field'=>$field,'offset'=>0,'risk'=>'high','labels'=>array_merge([['label'=>'pt_to_contact','words'=>$words]],$labels)];if($sources!==null){$f['source_urls']=$sources;}return $f;}
function ua_result($findings){return ['risk'=>'high','complete'=>true,'findings'=>$findings,'chunks'=>1];}
$mock=static function($pre,$args,$url)use(&$calls){if(wp_parse_url($url,PHP_URL_HOST)!=='green-cip.cn-shanghai.aliyuncs.com'){return $pre;}parse_str($args['body']??'',$params);if(($params['Action']??'')!=='TextModerationPlus'){return $pre;}$calls++;$text=json_decode($params['ServiceParameters'],true)['content']??'';$labels=[['Label'=>'pt_to_contact','Confidence'=>99,'RiskWords'=>'blog.example']];if(str_contains($text,'BAD_NAME')){$labels[]=['Label'=>'pornographic_adult','Confidence'=>99,'RiskWords'=>'BAD_NAME'];}return ['headers'=>[],'body'=>wp_json_encode(['Code'=>200,'Data'=>['RiskLevel'=>'high','Result'=>$labels],'RequestId'=>'allowlist-fixture']),'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[]];};
try {
 $options=get_option('jyc_settings',[]);$options['enabled']=false;$options['queue_paused']=false;update_option('jyc_settings',$options,false);
 ua_rules("blog.example\nhttps://github.com/0xJacky");
 ua_check(UrlRules::validate(" blog.example\n\nblog.example ")==='blog.example','rules trim blanks and duplicates');
 foreach(['*.example.com','https://user:pass@example.com','https://example.com/#all','javascript:alert(1)','example.com.evil/../safe'] as $invalid){$rejected=false;try{UrlRules::validate($invalid);}catch(Throwable $e){$rejected=true;}ua_check($rejected,'invalid rule rejected: '.$invalid);}
 foreach(['https://blog.example/hello?x=1','HTTP://BLOG.EXAMPLE/path#reply','blog.example','https://github.com/0xJacky/nginx-ui'] as $url){ua_check(UrlRules::allows($url),'trusted URL matches: '.$url);}
 foreach(['https://blog.example.evil.example/','https://evil.example/?url=https://blog.example','https://blog.example@evil.example/','https://sub.blog.example/','https://github.com/0xJackyEvil','https://github.com/0xJacky/%2e%2e/other','https://github.com/other','https://blog.example:8080/'] as $url){ua_check(!UrlRules::allows($url),'untrusted boundary retained: '.$url);}
 $source='https://blog.example/a';$original=ua_result([ua_finding('blog.example',[$source])]);$clean=UrlRules::apply($original);
 ua_check($clean['risk']==='none'&&!$clean['findings'],'trusted URL-only contact finding clears');
 ua_check($clean['url_allowlist']['original_findings']===$original['findings'],'full original evidence remains available');
 ua_check(UrlRules::apply($clean)===$clean,'applying an unchanged policy is idempotent');
 ua_check(UrlRules::apply(ua_result([ua_finding('github.com',['https://github.com/0xJacky/nginx-ui'])]))['risk']==='none','provider domain-only evidence can resolve to a trusted path from the actual text');
 ua_check(UrlRules::urls('https://blog.example/a,https://other.example/x')===['https://blog.example/a','https://other.example/x'],'comma-separated URLs are separate sources rather than a trusted URL path');
 $mixed=ua_result([ua_finding('blog.example',[$source,'https://other.example/'])]);ua_check(UrlRules::apply($mixed)['risk']==='high','trusted and untrusted URLs in one finding remain reviewable');
 foreach(['QQ,qq,blog.example','blog.example,13800000000',''] as $words){ua_check(UrlRules::apply(ua_result([ua_finding($words,[$source])]))['risk']==='high','non-URL or missing contact evidence is retained: '.$words);}
 $porn=['label'=>'pornographic_adult','words'=>'BAD_NAME'];$mixed=UrlRules::apply(ua_result([ua_finding('blog.example',[$source],[$porn])]));ua_check($mixed['risk']==='high'&&$mixed['findings'][0]['labels']===[$porn],'mixed labels preserve other risks in the same finding');
 $image=['field'=>'image','risk'=>'high','labels'=>[['label'=>'pt_to_sites','words'=>'blog.example']],'source_urls'=>[$source]];
 ua_check(UrlRules::apply(ua_result([ua_finding('blog.example',[$source]),$image]))['findings']===[$image],'visual image risks are not whitelisted by a URL');
 $keyword=['field'=>'content','risk'=>'medium','labels'=>[['label'=>'local_keyword','words'=>'blog.example']]];
 ua_check(UrlRules::apply(ua_result([ua_finding('blog.example',[$source]),$keyword]))['risk']==='medium','explicit local review keywords remain effective');
 $uncovered=$original;$uncovered['uncovered']=['video'];ua_check(UrlRules::apply($uncovered)['risk']==='medium','unsupported content still requires review');
 $error=$original;$error['error']='unavailable';ua_check(UrlRules::apply($error)===$error,'errors cannot become clean');
 ua_check(UrlRules::apply(ua_result([ua_finding('blog.example',null)]))['risk']==='high','legacy missing source context remains conservative');
 ua_rules('');$restored=UrlRules::apply($clean);ua_check($restored['risk']==='high'&&$restored['findings']===$original['findings'],'removing a whitelist entry restores its previous findings without a new cloud call');ua_rules('blog.example');
 add_filter('pre_http_request',$mock,11,3);
 $result=Moderation::text_fields(['content'=>'请看 https://blog.example/a'],'comment','allowlist-sync');ua_check($result['risk']==='none','synchronous comment and profile text review honors the whitelist');
 $result=Moderation::text_fields(['content'=>'https://blog.example/a BAD_NAME'],'comment','allowlist-other');ua_check($result['risk']==='high','synchronous review still detects other risk labels');
 $snapshot=['fields'=>['content'=>'https://blog.example/a'],'images'=>[],'uncovered'=>[]];$checkpoints=[];
 $result=Moderation::inspect($snapshot,'comment','allowlist-worker',[],static function($r)use(&$checkpoints){$checkpoints[]=$r;});
 ua_check($result['complete']&&$result['risk']==='none'&&end($checkpoints)['risk']==='high','worker keeps raw checkpoints and applies the rule to the completed result');
 $result=Moderation::inspect($snapshot,'comment','allowlist-resume',end($checkpoints));ua_check($result['risk']==='none','raw completed-operation checkpoints resume into the same whitelist result');
 $table=Store::table('tasks');$wpdb->query("DELETE FROM $table");
 $post=wp_insert_post(['post_title'=>'合成网址规则测试','post_status'=>'draft']);$comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'测试读者','comment_content'=>'https://blog.example/a','comment_approved'=>0]);
 $task=Moderation::enqueue('comment',$comment,'report');$legacy=ua_result([ua_finding('blog.example',null)]);$legacy['manual']=['action'=>'hide','reason'=>'人工隐藏'];$wpdb->update($table,['state'=>'done','result'=>wp_json_encode($legacy)],['id'=>$task]);
 $before=$calls;$stats=UrlRules::normalize();$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$task));$stored=json_decode($row->result,true);
 ua_check($stats['cleared']===1&&$stored['risk']==='none','existing reports use exact-version text to reclassify trusted URL evidence');
 ua_check($calls===$before&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===1,'stored reclassification makes no cloud calls and creates no duplicate tasks');
 ua_check($stored['manual']===$legacy['manual']&&get_comment($comment)->comment_approved==='0'&&get_post_status($post)==='draft','reclassification preserves manual decisions and all public statuses');
 ua_check(UrlRules::normalize()['adjusted']===0,'stored reclassification is idempotent');
 $scope=new ReflectionMethod(Admin::class,'view_scope');ua_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,'issues'))===0&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,'clean'))===0&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE ".$scope->invoke(null,'resolved'))===1,'whitelist-only reports leave issues; one already handled is listed under 已处理 only');
 ua_check(str_contains(Presentation::result($row),'已按网址白名单忽略'),'report explains ignored URL findings');
 ua_rules('');Worker::cli_config(true);$restored=json_decode($wpdb->get_var($wpdb->prepare("SELECT result FROM $table WHERE id=%d",$task)),true);ua_check($restored['risk']==='high'&&$restored['findings']===$legacy['findings'],'dispatcher restores original report risk after removing a rule');
 $save=new ReflectionMethod(Admin::class,'save_settings');$old=get_option('jyc_settings',[]);$old['url_allowlist']='blog.example';update_option('jyc_settings',$old,false);$result=$save->invoke(null,['url_allowlist'=>'*.example.com','sms_daily_limit'=>'234']);$saved=get_option('jyc_settings',[]);
 ua_check(isset($result['errors']['url_allowlist'])&&$saved['url_allowlist']==='blog.example'&&$saved['sms_daily_limit']===234,'invalid whitelist preserves old rules while unrelated valid fields save');
 $revision=$saved['rules_revision'];$save->invoke(null,['url_allowlist'=>'nginxui.com']);ua_check(get_option('jyc_settings')['rules_revision']===$revision,'whitelist changes do not invalidate every content fingerprint');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{remove_filter('pre_http_request',$mock,11);$wpdb->query('ROLLBACK');wp_cache_flush();}
