<?php
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);
$d=get_option('jyc_image_editor_demo');if(!$d)exit;wp_set_current_user(1);global $wpdb;
$wpdb->query($wpdb->prepare('DELETE FROM '.Compliance\Store::table('tasks')." WHERE (kind='attachment' AND object_id=%d) OR (kind='post' AND object_id=%d)",$d['attachment'],$d['post']));
$wpdb->query($wpdb->prepare('DELETE FROM '.Compliance\Store::table('audit').' WHERE object_ref IN (%s,%s)','attachment:'.$d['attachment'],'post:'.$d['post']));
wp_delete_attachment($d['attachment'],true);wp_delete_post($d['post'],true);delete_option('jyc_image_editor_demo');
foreach(glob('/var/lib/wp-compliance-images/*/manifest.json')?:[] as $manifest){$m=json_decode(file_get_contents($manifest),true);if(($m['attachment']??0)!==$d['attachment'])continue;$dir=dirname($manifest);foreach(glob($dir.'/*')?:[] as $file)if(is_file($file))unlink($file);rmdir($dir);}echo "Synthetic local image and its private backup removed.\n";
