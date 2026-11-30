<?php
define('WP_INSTALLING',true);
$_SERVER['HTTP_HOST']='localhost:18082'; $_SERVER['SERVER_NAME']='localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(!is_blog_installed()) {
    $password=trim(file_get_contents('/tests/admin-password'));
    wp_install('Compliance 本地测试','compliance_admin','local-admin@example.invalid',false,'',$password);
}
$themes=wp_get_themes();
foreach(['twentytwentyfive','twentytwentysix','twentytwentyfour'] as $theme) {if(isset($themes[$theme])) {switch_theme($theme);break;}}
activate_plugin('compliance/compliance.php');
// Private image backups live outside the web root, as on production .
$backups='/var/lib/wp-compliance-images';
if(!is_dir($backups)) {mkdir($backups,0700,true);}
chown($backups,'www-data');chgrp($backups,'www-data');chmod($backups,0700);
Compliance\Store::install();
wp_set_current_user(1);
Compliance\Vault::ensure();
if(!Compliance\secret('JYC_ALIYUN_ACCESS_KEY_ID')||!Compliance\secret('JYC_ALIYUN_ACCESS_KEY_SECRET')) {
    Compliance\Vault::commit(Compliance\Vault::prepare(['aliyun_access_key_id'=>'local-fixture-key','aliyun_access_key_secret'=>'local-fixture-secret']));
}
$options=get_option('jyc_settings',[]);
if(!$options) {
    $privacy=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'本地测试隐私说明','post_name'=>'privacy','post_content'=>'本地测试不发送真实短信，使用模拟响应。手机号加密保存在独立测试数据库中。请勿输入真实手机号。']);
    update_option('wp_page_for_privacy_policy',$privacy);
    update_option('jyc_settings',['enabled'=>true,'sms_sign'=>'local-fixture','sms_template'=>'100001','sms_daily_limit'=>100,'keywords'=>'本地待审测试词','rules_revision'=>1],false);
}
update_option('permalink_structure','');
echo wp_json_encode(['wp'=>get_bloginfo('version'),'php'=>PHP_VERSION,'theme'=>get_stylesheet(),'login'=>Compliance\Phone::url(home_url('/'))],JSON_UNESCAPED_UNICODE).PHP_EOL;
