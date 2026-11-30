<?php
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);
use Compliance\{Moderation,Store};
wp_set_current_user(1);global $wpdb;
if(get_option('jyc_item_demo')){echo wp_json_encode(get_option('jyc_item_demo')).PHP_EOL;exit;}
$p=wp_insert_post(['post_status'=>'draft','post_title'=>'逐条复核演示文章','post_content'=>'本地合成内容。']);
$c=wp_insert_comment(['comment_post_ID'=>$p,'comment_author'=>'JYC_BLOCK 署名示例','comment_content'=>'这段评论正文正常，希望保留正文，只处理署名。','comment_approved'=>0]);
$t=Moderation::enqueue('comment',$c,'report');$result=Moderation::inspect(Moderation::snapshot('comment',$c),'comment','item-demo');$wpdb->update(Store::table('tasks'),['state'=>'done','result'=>wp_json_encode($result)],['id'=>$t]);
$data=['post'=>$p,'comment'=>$c,'task'=>$t];update_option('jyc_item_demo',$data,false);echo wp_json_encode($data).PHP_EOL;
