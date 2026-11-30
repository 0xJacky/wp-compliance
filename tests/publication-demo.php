<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';
require '/var/www/html/wp-load.php';
use Compliance\Moderation;
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
wp_set_current_user(1);
foreach([
 ['title'=>'发布前审核示例：普通草稿','status'=>'draft','content'=>'这是一篇尚未提交发布的草稿，不会自动送审。'],
 ['title'=>'发布前审核示例：人工待审稿','status'=>'pending','content'=>'这篇稿件需要编辑人工确认，机器检查通过也不会自动公开。'],
 ['title'=>'发布前审核示例：风险拦截','status'=>'publish','content'=>'本地模拟审核示例：JYC_REVIEW。这篇文章会保留待审，等待人工复核。']
] as $sample) {
 $id=wp_insert_post(['post_title'=>$sample['title'],'post_status'=>$sample['status'],'post_content'=>$sample['content'],'post_author'=>1]);$ids[]=$id;
}
Moderation::work(3);
// Restore the synthetic comment used for the browser approval check to its original pending state.
if(get_comment(27) && get_comment(27)->comment_content==='再次用同一手机号登录，仍是原来的账号，可以继续评论。') {wp_set_comment_status(27,'hold');}
echo wp_json_encode(['demo_posts'=>$ids]),PHP_EOL;
