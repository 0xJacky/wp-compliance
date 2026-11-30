<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
$count=Compliance\Moderation::work(15);
if($count) {echo gmdate('c').' processed='.$count.PHP_EOL;}
