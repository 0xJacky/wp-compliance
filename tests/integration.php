<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
use Compliance\{Store,Phone,Provider,Moderation};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {throw new RuntimeException('Local fixtures only.');}
$results=[];
function check($condition,$label): void {global $results;$results[]=['test'=>$label,'pass'=>(bool)$condition];if(!$condition) {throw new RuntimeException($label);}}
function request($path,$params=[],$csrf=null,$origin='http://localhost:18082') {
    $r=new WP_REST_Request('POST','/compliance/v1/phone/'.$path);$r->set_header('origin',$origin);$r->set_header('x-jyc-csrf',$csrf??$GLOBALS['csrf']);$r->set_body_params($params);return rest_do_request($r);
}
function flag($value): void {$s=get_option('jyc_settings');$s['enabled']=$value;update_option('jyc_settings',$s,false);}
function row($id) {global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.Store::table('tasks').' WHERE id=%d',$id));}
function drain(): void {for($i=0;$i<10;$i++) {if(!Moderation::work(10)) {break;}}}
try {
    global $wpdb;Store::install();
    // Reset only this disposable test site's dedicated plugin state.
    foreach(['phones','challenges','limits','tasks','audit'] as $table) {$wpdb->query('DELETE FROM '.Store::table($table));}
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_jyc_img_%' OR option_name LIKE '_transient_timeout_jyc_img_%'");
    flag(false);
    $post=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'本地测试文章','post_content'=>'用于验证评论和手机号流程。','comment_status'=>'open']);
    $history=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'JYC_BLOCK 历史昵称','comment_author_email'=>'old@example.invalid','comment_content'=>'历史评论正文','comment_approved'=>1]);
    flag(true);wp_set_current_user(0);rest_get_server();
    $_COOKIE['jyc_session']=str_repeat('a',64);$csrf=Phone::session()->get_data()['csrf'];
    check(request('send',['phone'=>'19900000001','consent'=>true],'invalid')->get_status()===403,'CSRF blocks SMS send');
    check(request('send',['phone'=>'19900000001','consent'=>true],null,'https://attacker.example')->get_status()===403,'cross-origin SMS request denied');
    check(request('send',['phone'=>'19900000001','consent'=>false])->get_status()===400,'consent required');
    check(request('send',['phone'=>'123','consent'=>true])->get_status()===400,'phone format checked');
    $send=request('send',['phone'=>'19900000001','consent'=>true]);check($send->get_status()===200,'signed PNVS send succeeds');$challenge=$send->get_data()['challenge'];
    check(request('send',['phone'=>'19900000001','consent'=>true])->get_status()===429,'SMS resend cooldown enforced');
    check(request('verify',['challenge'=>$challenge,'code'=>'000000'])->get_status()===400,'provider OK with VerifyResult UNKNOWN rejected');
    $verified=request('verify',['challenge'=>$challenge,'code'=>'654321','redirect_to'=>'https://evil.example/']);
    check($verified->get_status()===200,'valid SMS proof registers subscriber');$reader=get_current_user_id();
    check($reader>1 && get_userdata($reader)->roles===['subscriber'],'new account has subscriber permissions only');
    check($verified->get_data()['redirect']==='http://localhost:18082/','external redirect blocked');
    check(Phone::verified($reader),'phone binding persisted');
    $stored=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.Store::table('phones').' WHERE user_id=%d',$reader));
    check(!str_contains($stored->phone_cipher,'19900000001') && Store::decrypt($stored->phone_cipher)==='19900000001','phone encrypted and recoverable only with key');
    check(request('verify',['challenge'=>$challenge,'code'=>'654321'])->get_status()!==200,'passing SMS proof cannot be replayed');
    wp_set_current_user(0);
    $req=new WP_REST_Request('POST','/wp/v2/comments');$req->set_body_params(['post'=>$post,'content'=>'游客绕过尝试']);
    check(in_array(rest_do_request($req)->get_status(),[401,403],true),'REST guest comment denied');
    add_filter('wp_die_handler',static fn()=>static function($message){throw new RuntimeException('WP_DIE:'.wp_strip_all_tags($message));});
    $denied=false;try {wp_new_comment(['comment_post_ID'=>$post,'comment_content'=>'直接提交游客评论','comment_author'=>'guest','comment_author_email'=>'guest@example.invalid'],true);}catch(Throwable $e){$denied=str_starts_with($e->getMessage(),'WP_DIE:');}
    check($denied,'standard comment submission requires verified phone');
    wp_set_current_user($reader);
    $comment=wp_new_comment(['comment_post_ID'=>$post,'comment_content'=>'已经验证手机号的正常评论。','comment_author'=>'伪造名称','user_id'=>1],true);
    check(is_int($comment) && (string)get_comment($comment)->comment_approved==='0','verified reader comment held for human review');
    check((int)get_comment($comment)->user_id===$reader,'submitted user id cannot impersonate administrator');
    drain();check((string)get_comment($comment)->comment_approved==='0','machine clean result does not auto-approve comment');
    wp_set_current_user(1);wp_update_comment(['comment_ID'=>$comment,'comment_approved'=>1]);
    check((string)get_comment($comment)->comment_approved==='1','administrator can approve clean comment');
    wp_update_comment(['comment_ID'=>$comment,'comment_content'=>'JYC_BLOCK 编辑后风险内容']);
    check((string)get_comment($comment)->comment_approved==='0','editing approved comment returns it to pending');drain();
    $task_id=Moderation::enqueue('comment',$comment,'live');check(json_decode(row($task_id)->result,true)['risk']==='high','edited risky comment detected');
    $historic_task=Moderation::enqueue('comment',$history,'report');drain();
    check(json_decode(row($historic_task)->result,true)['risk']==='high','historical commenter name scanned');
    check((string)get_comment($history)->comment_approved==='1','historical scan never changes public state');
    $task=row($historic_task);Moderation::dispose($task,'hide','本地测试：人工确认隐藏');
    check((string)get_comment($history)->comment_approved==='0','explicit report disposition can hide comment');
    Moderation::dispose(row($historic_task),'restore','本地测试：恢复上次状态');
    check((string)get_comment($history)->comment_approved==='1','manual hide can be restored without deleting history');
    $long=wp_insert_post(['post_title'=>'长文尾部风险测试','post_status'=>'publish','post_content'=>str_repeat('技术正文',22000).'JYC_BLOCK']);
    check(get_post_status($long)==='pending','new post publication held pending audit');drain();
    $longtask=Moderation::enqueue('post',$long,'live');$data=json_decode(row($longtask)->result,true);
    check($data['risk']==='high' && $data['chunks']>40,'risk beyond 87000 characters is detected without truncation');
    $clean=wp_insert_post(['post_title'=>'审核通过发布测试','post_status'=>'publish','post_content'=>'这是正常文章。']);drain();check(get_post_status($clean)==='publish','clean new post published only after completed scan');
    $scheduled=wp_insert_post(['post_title'=>'定时发布测试','post_status'=>'future','post_date'=>gmdate('Y-m-d H:i:s',time()+86400),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()+86400),'post_content'=>'定时文章正常正文']);drain();check(get_post_status($scheduled)==='future','scheduled post does not publish early');
    $error=wp_insert_post(['post_title'=>'失败不放行测试','post_status'=>'publish','post_content'=>'JYC_ERROR']);drain();check(get_post_status($error)==='pending','provider outage fails closed');
    $incomplete=wp_insert_post(['post_title'=>'不完整结果测试','post_status'=>'publish','post_content'=>'JYC_INCOMPLETE']);drain();check(get_post_status($incomplete)==='pending','incomplete provider response fails closed');
    $snapshot=['fields'=>['content'=>str_repeat('测试内容',1000).'JYC_BLOCK'],'images'=>[],'rules'=>1];$saved=[];
    $partial=Moderation::inspect($snapshot,'post','resume-test',[],static function($state)use(&$saved){$saved=$state;usleep(30000);},microtime(true)+0.02);
    check(empty($partial['complete']) && $partial['cursor']===1,'long scan saves checkpoint before yielding');
    $finished=Moderation::inspect($snapshot,'post','resume-test',$saved);check($finished['complete']&&$finished['risk']==='high','resumed scan reaches trailing risk');
    $embed=Moderation::inspect(['fields'=>['content'=>'<iframe src="https://example.com"></iframe>'],'images'=>[],'uncovered'=>['第三方嵌入未覆盖'],'rules'=>1],'post','embed-test');
    check($embed['risk']==='medium' && !empty($embed['uncovered']),'unsupported embedded content is not falsely marked clean');
    $stale=Moderation::enqueue('post',$clean,'report');wp_update_post(['ID'=>$clean,'post_content'=>'检测前已更新的正常正文']);drain();check(row($stale)->state==='stale','stale fingerprint is not applied');
    $image=wp_tempnam('jyc-test-image');$im=imagecreatetruecolor(220,220);imagepng($im,$image);imagedestroy($im);
    wp_set_current_user(0);
    $pass=Moderation::upload_guard(['name'=>'test.png','type'=>'image/png','tmp_name'=>$image,'error'=>0]);check(empty($pass['error']),'clean image preflight succeeds');
    file_put_contents($image,'JYC_BLOCK_IMAGE',FILE_APPEND);
    $bad=Moderation::upload_guard(['name'=>'test.png','type'=>'application/octet-stream','tmp_name'=>$image,'error'=>0]);check(!empty($bad['error']),'image risk blocked even with forged browser MIME');
    file_put_contents($image,'JYC_OCR_BLOCK',FILE_APPEND);$im=imagecreatetruecolor(220,220);imagepng($im,$image);imagedestroy($im);file_put_contents($image,'JYC_OCR_BLOCK',FILE_APPEND);
    $ocr=Moderation::upload_guard(['name'=>'ocr.png','type'=>'image/png','tmp_name'=>$image,'error'=>0]);check(!empty($ocr['error']),'text in clean-looking image is moderated');wp_delete_file($image);wp_set_current_user(1);
    $attachment=wp_insert_attachment(['post_title'=>'正常图片标题','post_excerpt'=>'正常图片说明','post_mime_type'=>'image/png']);
    update_post_meta($attachment,'_wp_attachment_image_alt','正常替代文本');
    update_post_meta($attachment,'_wp_attachment_image_alt','JYC_BLOCK 替代文本');
    check(get_post_meta($attachment,'_wp_attachment_image_alt',true)==='正常替代文本','risky attachment alt text rejected before persistence');
    wp_update_post(['ID'=>$attachment,'post_excerpt'=>'JYC_BLOCK 图片说明']);
    check(get_post($attachment)->post_excerpt==='正常图片说明','risky attachment caption not publicly saved');
    update_post_meta($clean,'_thumbnail_id',$attachment);
    check(get_post_status($clean)==='pending','changing featured image returns published post to review');
    delete_post_meta($clean,'_thumbnail_id');
    $name=get_userdata($reader)->display_name;wp_update_user(['ID'=>$reader,'display_name'=>'JYC_BLOCK 昵称']);check(get_userdata($reader)->display_name===$name,'risky public profile name not saved');
    // Existing privileged accounts must bind only inside their original authenticated session.
    wp_set_current_user(1);$_COOKIE['jyc_session']=str_repeat('b',64);$csrf=Phone::session()->get_data()['csrf'];
    $s=request('send',['phone'=>'19900000002','consent'=>true]);$v=request('verify',['challenge'=>$s->get_data()['challenge'],'code'=>'654321']);check($v->get_status()===200&&get_current_user_id()===1,'administrator can bind without losing original account');
    wp_set_current_user(0);$_COOKIE['jyc_session']=str_repeat('c',64);$csrf=Phone::session()->get_data()['csrf'];
    $wpdb->query('DELETE FROM '.Store::table('limits'));
    $s=request('send',['phone'=>'19900000002','consent'=>true]);$v=request('verify',['challenge'=>$s->get_data()['challenge'],'code'=>'654321']);check($v->get_status()===403&&!is_user_logged_in(),'SMS alone cannot sign into administrator');
    $s=request('send',['phone'=>'19900000003','consent'=>true]);$ch=$s->get_data()['challenge'];for($i=0;$i<5;$i++){request('verify',['challenge'=>$ch,'code'=>'000000']);}
    check(request('verify',['challenge'=>$ch,'code'=>'654321'])->get_status()===409,'five wrong attempts lock the challenge');
    $s=request('send',['phone'=>'19900000004','consent'=>true]);$ch=$s->get_data()['challenge'];
    $wpdb->update(Store::table('challenges'),['expires'=>time()-1],['id'=>$ch]);
    check(request('verify',['challenge'=>$ch,'code'=>'654321'])->get_status()===400,'expired proof cannot verify or create an account');
    $export=Phone::export('local-admin@example.invalid');check(count($export['data'])===1,'privacy export includes phone verification');
    check(!str_contains(wp_json_encode($wpdb->get_results('SELECT * FROM '.Store::table('audit'))),'1990000000'),'audit log excludes plaintext phone and OTP');
    // Old installations may retain CDN settings: content changes must ignore them.
    $s=get_option('jyc_settings');$s['cdn_enabled']=true;$s['cdn_domains']='https://cdn.example.invalid';update_option('jyc_settings',$s,false);
    $cdn_requests=0;$observe=static function($pre,$args,$url)use(&$cdn_requests){if(wp_parse_url($url,PHP_URL_HOST)==='cdn.aliyuncs.com') {$cdn_requests++;}return $pre;};
    add_filter('pre_http_request',$observe,1,3);
    $origin_before=(int)$wpdb->get_var('SELECT COUNT(*) FROM '.Store::table('audit')." WHERE event='origin_cache_invalidated'");
    $cdn_before=(int)$wpdb->get_var('SELECT COUNT(*) FROM '.Store::table('audit')." WHERE event LIKE 'cdn_%'");
    $hook_fired=false;$hook=static function($kind,$id,$url)use(&$hook_fired,$clean){$hook_fired=$kind==='post'&&$id===$clean&&$url===get_permalink($clean);};
    add_action('compliance_content_changed',$hook,10,3);Moderation::invalidate('post',$clean);
    remove_action('compliance_content_changed',$hook,10);remove_filter('pre_http_request',$observe,1);
    check($cdn_requests===0 && (int)$wpdb->get_var('SELECT COUNT(*) FROM '.Store::table('audit')." WHERE event LIKE 'cdn_%'")===$cdn_before,'legacy CDN settings cannot trigger cloud refresh or new CDN audit entries');
    check($hook_fired && (int)$wpdb->get_var('SELECT COUNT(*) FROM '.Store::table('audit')." WHERE event='origin_cache_invalidated'")===$origin_before+1,'content changes retain origin cache invalidation and integration hook');
    unset($s['cdn_enabled'],$s['cdn_domains']);update_option('jyc_settings',$s,false);
    $s['queue_paused']=true;update_option('jyc_settings',$s,false);
    check(Moderation::work(1)===0,'paused queue does not process content');
    $s['queue_paused']=false;update_option('jyc_settings',$s,false);
    wp_set_current_user(1);flag(false);$demo=wp_insert_post(['post_title'=>'本地默认主题测试入口','post_status'=>'publish','post_content'=>'此站使用 Twenty Twenty-Five 默认主题。可从“手机号验证”页面使用模拟验证码登录，再在本文测试评论。所有测试均与线上隔离。','comment_status'=>'open']);flag(true);
    echo wp_json_encode(['passed'=>count($results),'results'=>$results,'demo'=>get_permalink($demo)],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){echo wp_json_encode(['error'=>$e->getMessage(),'trace'=>$e->getTraceAsString(),'results'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit(1);}
