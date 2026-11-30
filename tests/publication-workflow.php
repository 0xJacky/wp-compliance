<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Moderation,Store,Admin};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];
function wf_check($ok,$label) {global $checks;if(!$ok) {throw new RuntimeException($label);}$checks[]=$label;}
function wf_drain() {for($i=0;$i<8;$i++) {if(!Moderation::work(3)) {break;}}}
function wf_post($status,$content='正常测试正文。',$extra=[]) {return wp_insert_post($extra+['post_title'=>'本地发布流程验证 '.wp_generate_uuid4(),'post_content'=>$content,'post_status'=>$status,'post_author'=>1],true);}
$wpdb->query('START TRANSACTION');
try {
    $options=get_option('jyc_settings');$options['enabled']=true;$options['queue_paused']=false;update_option('jyc_settings',$options,false);
    $id=wf_post('publish');wf_check(is_int($id)&&get_post_status($id)==='pending'&&!is_post_publicly_viewable($id),'publish request is held before the article becomes public');
    wf_check((get_post_meta($id,'_jyc_publication_request',true)['target']??'')==='publish','explicit publication intent is persisted');
    wf_drain();wf_check(get_post_status($id)==='publish','clean completed scan releases an explicit publish request');
    wf_check(!get_post_meta($id,'_jyc_publication_request',true),'completed publication clears its pending intent');
    $manual=wf_post('pending');wf_drain();wf_check(get_post_status($manual)==='pending'&&Moderation::current_task('post',$manual)->state==='done','human editorial review stays pending after a clean machine result');
    wp_update_post(['ID'=>$manual,'post_status'=>'publish']);wf_check(get_post_status($manual)==='pending','publishing a previously checked pending draft still goes through the gate');
    wf_drain();wf_check(get_post_status($manual)==='publish','reused completed task is rechecked rather than leaving publish stuck');
    $draft=wf_post('draft');wf_drain();wf_check(get_post_status($draft)==='draft'&&!Moderation::current_task('post',$draft),'saving an ordinary draft sends no content for review');
    wp_update_post(['ID'=>$draft,'post_status'=>'publish']);wf_drain();wf_check(get_post_status($draft)==='publish','publishing an existing draft works after review');
    foreach(['post_title','post_excerpt','post_content'] as $field) {
        $risk=wf_post('publish','正常内容。',[$field=>'JYC_BLOCK 风险字段']);wf_drain();
        wf_check(get_post_status($risk)==='pending'&&(json_decode(Moderation::current_task('post',$risk)->result,true)['risk']??'')==='high',$field.' risk blocks public release');
    }
    $failure=wf_post('publish','JYC_ERROR');wf_drain();wf_check(get_post_status($failure)==='pending'&&!is_post_publicly_viewable($failure),'provider failure leaves requested article unpublished');
    // Block editor with legacy meta boxes saves the post a second time right after publishing.
    $boxes=wf_post('publish');wp_update_post(['ID'=>$boxes]);wf_check((get_post_meta($boxes,'_jyc_publication_request',true)['target']??'')==='publish','a second save that changes nothing keeps the publish intent');
    wf_drain();wf_check(get_post_status($boxes)==='publish','a post saved again by meta boxes is published after review');
    $edited=wf_post('publish');wp_update_post(['ID'=>$edited,'post_content'=>'改过的正文。']);wf_drain();wf_check(get_post_status($edited)==='pending'&&!get_post_meta($edited,'_jyc_publication_request',true),'saving changed content as 待审 cancels automatic publication');
    $cancel=wf_post('publish');wp_update_post(['ID'=>$cancel,'post_status'=>'draft']);wf_drain();wf_check(get_post_status($cancel)==='draft'&&!get_post_meta($cancel,'_jyc_publication_request',true),'saving back to draft cancels automatic publication');
    $quoted=wf_post('publish',"引号：\"hello\"；路径 C:\\demo；JSON {\"a\":\"b\"}");wf_drain();wf_check(get_post_status($quoted)==='publish','escaped content retains its publication intent correctly');
    $future=wf_post('future','正常定时正文。',['post_date'=>gmdate('Y-m-d H:i:s',time()+86400),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()+86400)]);
    wf_check(get_post_status($future)==='pending','scheduling a new article waits for initial content review');wf_drain();wf_check(get_post_status($future)==='future','clean scheduled article retains its future date');
    do_action('publish_future_post',$future);wf_check(get_post_status($future)==='future','early cron invocation cannot publish before its time');
    $wpdb->update($wpdb->posts,['post_date'=>gmdate('Y-m-d H:i:s',time()-120),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()-120)],['ID'=>$future]);clean_post_cache($future);
    do_action('publish_future_post',$future);wf_check(get_post_status($future)==='publish','due cron publishes content whose current version passed review');
    $revision=wf_post('future','正常定时内容。',['post_date'=>gmdate('Y-m-d H:i:s',time()+86400),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()+86400)]);wf_drain();
    $options['rules_revision']=(int)($options['rules_revision']??1)+1;update_option('jyc_settings',$options,false);
    $wpdb->update($wpdb->posts,['post_date'=>gmdate('Y-m-d H:i:s',time()-120),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()-120)],['ID'=>$revision]);clean_post_cache($revision);
    do_action('publish_future_post',$revision);wf_check(get_post_status($revision)==='pending','scheduled publication rechecks when the moderation policy changed');wf_drain();wf_check(get_post_status($revision)==='publish','new policy review can release the now-due scheduled article');
    wf_check(has_action('publish_future_post','check_and_publish_future_post')===false,'core direct scheduled publisher is replaced by the review-aware wrapper');
    $manual_future=wf_post('future','JYC_BLOCK 人工复核定时稿。',['post_date'=>gmdate('Y-m-d H:i:s',time()+86400),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()+86400)]);wf_drain();
    wf_check(get_post_status($manual_future)==='pending','risky scheduled draft does not release automatically');
    Moderation::dispose(Moderation::current_task('post',$manual_future,true),'approve','测试：人工确认后按原定时间发布');wf_check(get_post_status($manual_future)==='future','explicit manual approval preserves the selected future date');
    $wpdb->update($wpdb->posts,['post_date'=>gmdate('Y-m-d H:i:s',time()-120),'post_date_gmt'=>gmdate('Y-m-d H:i:s',time()-120)],['ID'=>$manual_future]);clean_post_cache($manual_future);
    do_action('publish_future_post',$manual_future);wf_check(get_post_status($manual_future)==='publish','scheduled wrapper respects a matching explicit human approval');

    wf_check(apply_filters('pre_comment_approved',1,[])===0,'new comments remain pending even when core would auto-approve');
    wf_check(apply_filters('pre_comment_approved','spam',[])==='spam'&&apply_filters('pre_comment_approved','trash',[])==='trash','core spam and trash decisions are preserved');
    $comment=wp_insert_comment(['comment_post_ID'=>$id,'comment_author'=>'合成读者','comment_content'=>'正常评论。','comment_approved'=>0]);Moderation::enqueue('comment',$comment,'live');wf_drain();
    wf_check((string)get_comment($comment)->comment_approved==='0','machine-clean comment still waits in the native WordPress moderation queue');
    wp_set_comment_status($comment,'approve');wf_check((string)get_comment($comment)->comment_approved==='1','native WordPress list approval is the human publication decision');
    wf_check((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.Store::table('audit')." WHERE event='manual_approve' AND object_ref=%s AND detail LIKE %s",'comment:'.$comment,'%wordpress%'))>0,'native manual approval is recorded in the plugin audit');
    wp_update_comment(['comment_ID'=>$comment,'comment_content'=>'JYC_BLOCK 已修改评论']);wf_drain();wf_check((string)get_comment($comment)->comment_approved==='0','editing approved comment content requires a fresh review');
    wp_update_comment(['comment_ID'=>$comment,'comment_approved'=>1]);wf_check((string)get_comment($comment)->comment_approved==='1','moderator edit-screen approval matches native list approval even after a risk warning');
    $subs=get_users(['role'=>'subscriber','number'=>1]);wp_set_current_user($subs[0]->ID);wp_update_comment(['comment_ID'=>$comment,'comment_approved'=>0]);wp_update_comment(['comment_ID'=>$comment,'comment_approved'=>1]);wf_check((string)get_comment($comment)->comment_approved==='0','non-moderator code cannot use the edit approval path to override a risky result');wp_set_current_user(1);
    $cols=apply_filters('manage_edit-comments_columns',['comment'=>'Comment']);wf_check(($cols['jyc_review']??'')==='内容检查','native comments list includes content review results');
    ob_start();do_action('manage_comments_custom_column','jyc_review',$comment);$html=ob_get_clean();wf_check(str_contains($html,'待人工审核')&&!str_contains($html,'建议暂不发布')&&str_contains($html,'jyc-state-pending'),'withdrawn human approval shows the current pending state while retaining core AJAX state markers');
    wf_check(isset(apply_filters('manage_post_posts_columns',[])['jyc_review'])&&isset(apply_filters('manage_page_posts_columns',[])['jyc_review']),'post and page lists show pre-publication review');
    ob_start();do_action('manage_posts_custom_column','jyc_review',$failure);$html=ob_get_clean();wf_check(str_contains($html,'检查通过后自动发布')&&!str_contains($html,'已公开'),'failed pending publication has an accurate release explanation');
    ob_start();do_action('manage_posts_custom_column','jyc_review',$manual);$html=ob_get_clean();wf_check(str_contains($html,'文章已公开'),'public article status is distinct from its machine result');
    rest_get_server();$req=new WP_REST_Request('POST','/wp/v2/posts');$req->set_body_params(['title'=>'REST 发布前审核','content'=>'JYC_BLOCK REST 正文','status'=>'publish']);$reply=rest_do_request($req);$data=$reply->get_data();wf_check($reply->get_status()===201&&$data['status']==='pending','block-editor REST publication also waits for review');wf_drain();wf_check(get_post_status($data['id'])==='pending','risky REST article remains unpublished after review');
    echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_cache_flush();wp_set_current_user(1);}
