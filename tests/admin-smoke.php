<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance&status=stale';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
wp_set_current_user(1);$_GET['tab']='phones';
set_error_handler(static function($severity,$message,$file,$line) {throw new RuntimeException($message.' at '.$file.':'.$line);});
ob_start();Compliance\Admin::page();$html=ob_get_clean();
if(!str_contains($html,'手机号绑定') || str_contains($html,Compliance\secret('JYC_ALIYUN_ACCESS_KEY_SECRET'))) {throw new RuntimeException('Admin output validation failed.');}
echo json_encode(['passed'=>1,'test'=>'single-page admin report renders without PHP warnings or exposed secrets']),PHP_EOL;
