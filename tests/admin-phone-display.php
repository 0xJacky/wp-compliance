<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance&tab=phones';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Admin,Store,Phone};
if(wp_get_environment_type()!=='local') {exit(1);}
function phone_assert(bool $ok,string $label):void {global $results;if(!$ok) {throw new RuntimeException($label);}$results[]=$label;}
function phone_page(int $uid):string {wp_set_current_user($uid);$_GET=['tab'=>'phones'];ob_start();Admin::page();return ob_get_clean();}
set_error_handler(static function($severity,$message,$file,$line){throw new RuntimeException($message.' at '.$file.':'.$line);});
global $wpdb;$results=[];$phone='19988776655';$cipher=Store::encrypt($phone);$table=Store::table('phones');
$wpdb->query('START TRANSACTION');
try {
    $wpdb->insert($table,['user_id'=>900990,'phone_hash'=>Store::hash($phone),'phone_cipher'=>$cipher,'last4'=>'6655','verified_at'=>gmdate('Y-m-d H:i:s')]);
    $html=phone_page(1);
    phone_assert(str_contains($html,'<td>'.$phone.'</td>'),'administrator sees complete phone in the binding table');
    phone_assert(str_contains($html,'（'.$phone.'）</option>'),'account selector shows complete phone');
    phone_assert(!str_contains($html,$cipher),'ciphertext is never exposed in HTML');
    phone_assert($wpdb->get_var($wpdb->prepare("SELECT phone_cipher FROM $table WHERE user_id=%d",900990))===$cipher,'viewing does not change encrypted storage');
    phone_assert(phone_page(0)==='','anonymous user cannot view administrator phone records');
    $users=get_users(['role'=>'subscriber','number'=>1]);
    phone_assert($users&&phone_page($users[0]->ID)==='','subscriber cannot view administrator phone records');
    wp_set_current_user(0);phone_assert(!str_contains(Phone::form(),$phone),'public authentication form does not expose bound phone');
    $wpdb->update($table,['phone_cipher'=>'not-valid-private-cipher'],['user_id'=>900990]);
    $html=phone_page(1);
    phone_assert(str_contains($html,'号码暂不可读，请检查加密密钥'),'decryption failure produces a readable fallback');
    phone_assert(!str_contains($html,'not-valid-private-cipher')&&!str_contains($html,$phone),'failed record leaks neither ciphertext nor a stale phone');
    echo json_encode(['passed'=>count($results),'tests'=>$results],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_set_current_user(1);}
