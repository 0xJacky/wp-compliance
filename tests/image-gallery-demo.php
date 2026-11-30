<?php
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);
wp_set_current_user(1);global $wpdb;
if($existing=get_option('jyc_image_gallery_demo')){echo json_encode($existing).PHP_EOL;exit;}
$p=wp_insert_post(['post_title'=>'多图切换本地验证','post_status'=>'draft']);$ids=[];$html='';$dir=wp_get_upload_dir()['basedir'].'/jyc-image-tests';wp_mkdir_p($dir);
foreach(['#d8e9f0','#f3dfc2','#dce9da'] as $i=>$color){$path=$dir.'/gallery-'.bin2hex(random_bytes(5)).'.png';$im=new Imagick();$im->newImage(960,500,$color,'png');$d=new ImagickDraw();$d->setFillColor('#1d2327');$d->setFontSize(48);$d->annotation(70,120,'Gallery image '.($i+1));$d->setFontSize(30);$d->annotation(70,230,'Synthetic local test');$im->drawImage($d);$im->writeImage($path);$im->clear();$id=wp_insert_attachment(['post_title'=>'合成图片 '.($i+1),'post_status'=>'inherit','post_mime_type'=>'image/png','post_parent'=>$p],$path,$p);$relative=substr($path,strlen(wp_get_upload_dir()['basedir'])+1);update_post_meta($id,'_wp_attachment_metadata',['file'=>$relative,'width'=>960,'height'=>500,'filesize'=>filesize($path),'sizes'=>[]]);$ids[]=$id;$html.='<img class="wp-image-'.$id.'" src="'.wp_get_attachment_url($id).'">';}
wp_update_post(['ID'=>$p,'post_content'=>$html]);$t=Compliance\Moderation::enqueue('post',$p,'report');$wpdb->update(Compliance\Store::table('tasks'),['state'=>'done','result'=>json_encode(['risk'=>'high','complete'=>true,'findings'=>[['field'=>'image_ocr','risk'=>'high','labels'=>[['label'=>'privacy_personal','words'=>'本地合成测试']]]]])],['id'=>$t]);
$data=['post'=>$p,'attachments'=>$ids,'task'=>$t];update_option('jyc_image_gallery_demo',$data,false);echo json_encode($data).PHP_EOL;
