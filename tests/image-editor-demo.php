<?php
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);
wp_set_current_user(1);global $wpdb;
if(get_option('jyc_image_editor_demo')){echo json_encode(get_option('jyc_image_editor_demo')).PHP_EOL;exit;}
$dir=wp_get_upload_dir()['basedir'].'/jyc-image-tests';wp_mkdir_p($dir);$path=$dir.'/demo-'.bin2hex(random_bytes(5)).'.png';
$im=new Imagick();$im->newImage(960,500,'#f7f7f7','png');$draw=new ImagickDraw();$draw->setFillColor('#1d2327');$draw->setFontSize(42);$draw->annotation(60,90,'Manual image review');$draw->setFontSize(30);$draw->annotation(60,170,'A sample screenshot for editor testing');$draw->setFillColor('#cce7f4');$draw->rectangle(55,220,900,400);$draw->setFillColor('#1d2327');$draw->setFontSize(38);$draw->annotation(85,290,'Name: Sample Reader');$draw->annotation(85,355,'Phone: 199 0000 0000');$im->drawImage($draw);$im->writeImage($path);$im->clear();
$p=wp_insert_post(['post_title'=>'图片逐条打码演示','post_status'=>'draft']);$a=wp_insert_attachment(['post_title'=>'合成信息截图','post_status'=>'inherit','post_mime_type'=>'image/png','post_parent'=>$p],$path,$p);$relative=substr($path,strlen(wp_get_upload_dir()['basedir'])+1);update_post_meta($a,'_wp_attachment_metadata',['file'=>$relative,'width'=>960,'height'=>500,'filesize'=>filesize($path),'sizes'=>[]]);
$t=Compliance\Moderation::enqueue('attachment',$a,'report');$wpdb->update(Compliance\Store::table('tasks'),['state'=>'done','result'=>json_encode(['risk'=>'high','complete'=>true,'findings'=>[['field'=>'image_ocr','risk'=>'high','labels'=>[['label'=>'privacy_personal','words'=>'本地合成信息']]]]])],['id'=>$t]);
$data=['post'=>$p,'attachment'=>$a,'task'=>$t,'relative'=>$relative];update_option('jyc_image_editor_demo',$data,false);echo json_encode($data).PHP_EOL;
