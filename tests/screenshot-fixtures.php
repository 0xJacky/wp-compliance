<?php
require '/var/www/html/wp-load.php';
if (wp_get_environment_type()!=='local' || getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
$login='existing_reader_screenshot';$user=get_user_by('login',$login);
if (!$user) {
    $password=wp_generate_password(32,true,true);
    $id=wp_insert_user(['user_login'=>$login,'user_pass'=>$password,'display_name'=>'已有账号示例','role'=>'subscriber']);
    if(is_wp_error($id)){throw new RuntimeException($id->get_error_message());}
    file_put_contents('/tmp/jyc-existing-reader-password',$password);
    chmod('/tmp/jyc-existing-reader-password',0600);
}
echo "Local screenshot fixture ready.\n";
