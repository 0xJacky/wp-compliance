<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Presentation,Admin};
if(wp_get_environment_type()!=='local') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];$created=[];
function friendly_check(bool $yes,string $label):void {global $checks;if(!$yes) {throw new RuntimeException($label);}$checks[]=$label;}
function visible_copy(string $html):string {
    $previous=libxml_use_internal_errors(true);$doc=new DOMDocument();$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    $xp=new DOMXPath($doc);foreach($xp->query('//details[contains(@class,"jyc-technical")]') as $node) {$node->parentNode->removeChild($node);}
    $result=$doc->textContent;libxml_clear_errors();libxml_use_internal_errors($previous);return $result;
}
function sample_task(string $state,array $result):object {return(object)['id'=>9,'kind'=>'comment','object_id'=>1,'state'=>$state,'result'=>json_encode($result),'fingerprint'=>str_repeat('a',64)];}
set_error_handler(static function($severity,$message,$file,$line){throw new RuntimeException($message.' at '.$file.':'.$line);});
$wpdb->query('START TRANSACTION');
try {
    $post=wp_insert_post(['post_status'=>'draft','post_title'=>'友好展示示例标题','post_content'=>'这是文章摘要的示例内容。']);$created[]=$post;
    $comment=wp_insert_comment(['comment_post_ID'=>$post,'comment_author'=>'测试读者','comment_content'=>'这是一条读者评论摘要。','comment_approved'=>0]);
    $object=visible_copy(Presentation::object_html('post',$post));
    friendly_check(str_contains($object,'友好展示示例标题')&&str_contains($object,'示例内容'),'article title and excerpt replace internal id');
    $object=visible_copy(Presentation::object_html('comment',$comment));
    friendly_check(str_contains($object,'读者评论摘要')&&str_contains($object,'测试读者')&&str_contains($object,'友好展示示例标题'),'comment shows text, author and article context');
    $object=visible_copy(Presentation::object_html('profile',1));
    friendly_check(str_contains($object,get_userdata(1)->display_name)&&!str_contains($object,'用户 #1'),'profile shows display name');
    friendly_check(str_contains(Presentation::object_html('post',99999999),'已删除的内容'),'deleted content has a clear fallback');
    friendly_check(Presentation::time('2026-10-19 04:00:00')==='2026-10-19 12:00','time converted to Beijing time');
    $task=sample_task('done',['risk'=>'high','findings'=>[['field'=>'image_ocr','labels'=>[['label'=>'pornographic_adultContent','words'=>'测试风险词']]]]]);
    $html=Presentation::result($task);$copy=visible_copy($html);
    friendly_check(str_contains($copy,'建议暂不发布')&&str_contains($copy,'图中文字')&&str_contains($copy,'色情或低俗'),'risk and affected field explained in Chinese');
    friendly_check(!str_contains($copy,'pornographic_adultContent')&&!str_contains($copy,'fingerprint'),'raw provider fields hidden from normal explanations');
    friendly_check(str_contains($html,'技术详情（排查问题时使用）')&&str_contains($html,'pornographic_adultContent'),'technical evidence retained in collapsed details');
    $copy=visible_copy(Presentation::result(sample_task('error',['risk'=>'none','error'=>'AccessKey.Invalid'])));
    friendly_check(str_contains($copy,'检查未完成')&&str_contains($copy,'配置或访问权限')&&!str_contains($copy,'未发现风险'),'failed partial results cannot appear clean');
    $copy=visible_copy(Presentation::result(sample_task('queued',['risk'=>'none'])));
    friendly_check(str_contains($copy,'等待检查')&&!str_contains($copy,'未发现风险'),'queued results cannot appear clean');
    $copy=visible_copy(Presentation::result(sample_task('stale',['risk'=>'none'])));
    friendly_check(str_contains($copy,'内容已更新')&&str_contains($copy,'旧内容'),'stale result explains why it no longer applies');
    $copy=visible_copy(Presentation::result(sample_task('done',['risk'=>'none'])));
    friendly_check(str_contains($copy,'未发现风险')&&!str_contains($copy,'完全安全'),'clean result avoids absolute safety claim');
    $copy=visible_copy(Presentation::result(sample_task('done',['risk'=>'medium','uncovered'=>['音视频或文档内容未覆盖：video/mp4']])));
    friendly_check(str_contains($copy,'视频内容需要人工查看')&&!str_contains($copy,'video/mp4'),'unsupported media explains manual next step');
    $copy=visible_copy(Presentation::result(sample_task('done',['risk'=>'high','manual'=>['action'=>'hide','reason'=>'人工确认需隐藏']])));
    friendly_check(str_contains($copy,'已人工隐藏')&&str_contains($copy,'人工确认需隐藏'),'manual decision and reason visible');
    $copy=visible_copy(Presentation::result(sample_task('done',['risk'=>'high','findings'=>[['field'=>'name','labels'=>[['label'=>'local_keyword','words'=>'<script>alert(1)</script>正常词']]]]])));
    friendly_check(!str_contains($copy,'<script>'),'provider content rendered without executable HTML');
    $event=Presentation::event((object)['event'=>'historical_scan_queued','object_ref'=>'site','actor'=>1,'detail'=>'{"objects":52}']);
    friendly_check($event['title']==='开始检查历史内容'&&str_contains($event['summary'],'52 条内容')&&$event['object']==='整个站点','audit event and counts translated');
    $event=Presentation::event((object)['event'=>'sms_sent','object_ref'=>'challenge:private-reference','actor'=>0,'detail'=>'{}']);
    friendly_check($event['object']==='手机验证码'&&$event['actor']==='未登录访客','audit hides internal verification reference');
    $event=Presentation::event((object)['event'=>'comment_status_changed','object_ref'=>'comment:'.$comment,'actor'=>1,'detail'=>'{"from":"unapproved","to":"approved"}']);
    friendly_check(str_contains($event['summary'],'待审核')&&str_contains($event['summary'],'已公开'),'comment status transition explained');
    foreach(['phones','tasks','audit'] as $tab) {
        $_GET=['tab'=>$tab];ob_start();Admin::page();$html=ob_get_clean();
        friendly_check(str_contains($html,'北京时间')&&!str_contains($html,'时间（UTC）'),$tab.': friendly time headers');
        if($tab==='phones') {friendly_check(!str_contains($html,'<label>用户 ID')&&str_contains($html,'选择账号'),'unbind chooses a named account instead of requiring numeric id');}
        if($tab==='audit') {friendly_check(!str_contains(visible_copy($html),'historical_scan_queued'),'audit internal event codes are technical details only');}
    }
    echo json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');foreach($created as $id) {clean_post_cache($id);}if(isset($comment)) {clean_comment_cache($comment);}
}
