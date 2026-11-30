<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Admin,Phone,Vault};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];$calls=[];
function scheme_check($value,$label) {global $checks;if(!$value){throw new RuntimeException($label);}$checks[]=$label;}
$observe=static function($pre,$args,$url)use(&$calls){if(wp_parse_url($url,PHP_URL_HOST)==='dypnsapi.aliyuncs.com'){parse_str($args['body'],$params);$calls[]=['url'=>$url,'params'=>$params];}return $pre;};
$wpdb->query('START TRANSACTION');
try {
    Vault::commit(Vault::prepare(['aliyun_access_key_id'=>'local-fixture-id','aliyun_access_key_secret'=>'local-fixture-secret']));
    $s=get_option('jyc_settings',[]);$s['sms_scheme']='old-custom-name';update_option('jyc_settings',$s,false);
    $feedback=(new ReflectionMethod(Admin::class,'save_settings'))->invoke(null,wp_slash(['enabled'=>1,'sms_sign'=>'恒创联众','sms_template'=>'100001','sms_daily_limit'=>100]));
    scheme_check(empty($feedback['errors'])&&get_option('jyc_settings')['enabled'],'service can activate without a scheme field');
    scheme_check(!array_key_exists('sms_scheme',get_option('jyc_settings')),'saving settings retires the obsolete scheme value');
    $_GET=['tab'=>'settings'];ob_start();Admin::page();$html=ob_get_clean();scheme_check(!str_contains($html,'sms_scheme')&&!str_contains($html,'短信认证方案名称'),'backend no longer displays or requests a scheme name');
    $s=get_option('jyc_settings');$s['sms_scheme']='ignored-old-scheme';update_option('jyc_settings',$s,false);
    wp_set_current_user(0);$_COOKIE['jyc_session']=bin2hex(random_bytes(32));$session=Phone::session()->get_data();rest_get_server();add_filter('pre_http_request',$observe,1,3);
    $request=static function($path,$params)use($session){$r=new WP_REST_Request('POST','/compliance/v1/phone/'.$path);$r->set_header('origin','http://localhost:18082');$r->set_header('x-jyc-csrf',$session['csrf']);$r->set_body_params($params);return rest_do_request($r);};
    $sent=$request('send',['phone'=>'199'.str_pad((string)random_int(10000000,99999999),8,'0',STR_PAD_LEFT),'consent'=>true]);
    scheme_check($sent->get_status()===200,'default-scheme SMS send succeeds through the normal REST path');
    $send=$calls[0]['params'];scheme_check(($send['Action']??'')==='SendSmsVerifyCode'&&!array_key_exists('SchemeName',$send),'send request omits SchemeName even with an obsolete stored value');
    scheme_check($calls[0]['url']==='https://dypnsapi.aliyuncs.com/'&&$send['Version']==='2017-05-25','request uses PNVS rather than ordinary SMS service');
    scheme_check($send['SignName']==='恒创联众'&&$send['TemplateCode']==='100001','gifted sign name and template code are passed unchanged');
    scheme_check(json_decode($send['TemplateParam'],true)===['code'=>'##code##','min'=>'5']&&$send['ReturnVerifyCode']==='false','provider-generated code and matching template variables are retained');
    $challenge=$sent->get_data()['challenge'];$wrong=$request('verify',['challenge'=>$challenge,'code'=>'000000']);scheme_check($wrong->get_status()===400,'UNKNOWN verification still fails closed');
    $verified=$request('verify',['challenge'=>$challenge,'code'=>'654321']);scheme_check($verified->get_status()===200&&Phone::verified(get_current_user_id()),'default-scheme proof verifies and binds the new subscriber');
    $checks_only=array_values(array_filter($calls,static fn($call)=>($call['params']['Action']??'')==='CheckSmsVerifyCode'));
    scheme_check(count($checks_only)===2&&!array_key_exists('SchemeName',$checks_only[0]['params'])&&!array_key_exists('SchemeName',$checks_only[1]['params']),'both failed and successful verification use the same default scheme as sending');
    scheme_check(get_userdata(get_current_user_id())->roles===['subscriber'],'registration permission boundary remains unchanged');
    echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {remove_filter('pre_http_request',$observe,1);$wpdb->query('ROLLBACK');wp_cache_flush();wp_set_current_user(1);}
