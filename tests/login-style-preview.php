<?php
require '/var/www/html/wp-load.php';
if(!Compliance\local_test()) {http_response_code(404);exit;}
wp_set_current_user(0);
$_GET['jyc_phone']='1';
$_SERVER['PHP_SELF']='/wp-login.php';
add_action('login_head', static function(){echo '<style>.login form{border-radius:8px;box-shadow:0 5px 20px rgba(17,58,93,.1)}</style>';},100);
add_action('login_enqueue_scripts',static function(){wp_dequeue_script('jyc-phone');},1000);
require '/var/www/html/wp-login.php';
