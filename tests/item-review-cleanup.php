<?php
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1')exit(2);
$d=get_option('jyc_item_demo');if(!$d)exit;
wp_set_current_user(1);global $wpdb;
$wpdb->query($wpdb->prepare('DELETE FROM '.Compliance\Store::table('tasks')." WHERE (kind='comment' AND object_id=%d) OR (kind='post' AND object_id=%d)",$d['comment'],$d['post']));
$wpdb->query($wpdb->prepare('DELETE FROM '.Compliance\Store::table('audit').' WHERE object_ref IN (%s,%s)','comment:'.$d['comment'],'post:'.$d['post']));
wp_delete_comment($d['comment'],true);wp_delete_post($d['post'],true);delete_option('jyc_item_demo');echo "Local synthetic demo removed.\n";
