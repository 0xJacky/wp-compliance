<?php
require '/var/www/html/wp-load.php';if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);wp_set_current_user(1);global $wpdb;
$d=get_option('jyc_image_gallery_demo');if(!$d)throw new RuntimeException('No fixture');
if(($argv[1]??'')==='change'){wp_update_post(['ID'=>$d['post'],'post_title'=>'多图切换本地验证：并发修改']);}
$t=Compliance\Moderation::current_task('post',$d['post']);$a=Compliance\Moderation::current_task('attachment',$d['attachments'][0]);
echo json_encode($d+['task_state'=>$t->state,'current_task'=>(int)$t->id,'fingerprint'=>$t->fingerprint,'result'=>json_decode($t->result?:'{}',true),'post_status'=>get_post_status($d['post']),'source_hash'=>hash_file('sha256',get_attached_file($d['attachments'][0]))],JSON_UNESCAPED_UNICODE).PHP_EOL;
