<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';
require '/var/www/html/wp-load.php';
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}
if(($argv[1]??'')==='hold-exit'){Compliance\Worker::acquire(1);exit;}
echo Compliance\Moderation::work(8).PHP_EOL;
