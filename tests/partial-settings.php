<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance&tab=settings';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Admin,Vault,Store};
use function Compliance\secret;
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];
function partial_check($ok,$name) {global $checks;if(!$ok){throw new RuntimeException($name);}$checks[]=$name;}
function partial_save(array $input):array {return (new ReflectionMethod(Admin::class,'save_settings'))->invoke(null,wp_slash($input));}
function partial_render(array $feedback):string {set_transient('jyc_settings_feedback_1',$feedback,600);$_GET=['tab'=>'settings'];ob_start();Admin::page();return ob_get_clean();}
$wpdb->query('START TRANSACTION');
try {
    $original_key=secret('JYC_ENCRYPTION_KEY');$settings=get_option('jyc_settings',[]);$settings['enabled']=false;$settings['login_page']=0;$settings['sms_daily_limit']=100;update_option('jyc_settings',$settings,false);update_option('wp_page_for_privacy_policy',0);
    $login=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'分项保存测试登录','post_content'=>'[compliance_phone]']);
    $invalid_page=wp_insert_post(['post_type'=>'page','post_status'=>'draft','post_title'=>'不应出现在选择器的草稿','post_content'=>'[compliance_phone]']);
    $privacy=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'分项保存测试隐私说明','post_content'=>'本地测试页面。']);
    $feedback=partial_save(['enabled'=>1,'aliyun_access_key_id'=>'partial-fixture-id','aliyun_access_key_secret'=>'partial-fixture-secret','sms_sign'=>'测试签名','sms_template'=>'100001','sms_daily_limit'=>'200','login_page'=>'999999999','keywords'=>'示例补充词']);
    $saved=get_option('jyc_settings');
    partial_check(secret('JYC_ALIYUN_ACCESS_KEY_ID')==='partial-fixture-id'&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='partial-fixture-secret','valid cloud credentials survive an invalid login page');
    partial_check($saved['sms_template']==='100001'&&$saved['sms_sign']==='测试签名','valid PNVS fields saved independently');
    partial_check($saved['sms_daily_limit']===200&&$saved['keywords']==='示例补充词','unrelated valid limit and keyword changes saved');
    partial_check(!array_key_exists('login_page',$saved),'obsolete login page values are retired');
    partial_check(!$saved['enabled'],'missing prerequisites block activation without discarding valid values');
    partial_check(isset($feedback['errors']['privacy_page'],$feedback['errors']['enabled'])&&!isset($feedback['errors']['login_page']),'all missing prerequisites are reported together');
    partial_check(!str_contains(json_encode($feedback),'partial-fixture-secret')&&!str_contains(json_encode($feedback),'partial-fixture-id'),'save feedback never stores submitted credentials');
    $html=partial_render($feedback);
    partial_check(str_contains($html,'有效配置已保存')&&str_contains($html,'jyc-error-enabled')&&str_contains($html,'jyc-error-privacy_page'),'partial-save summary and inline page errors render');
    partial_check((bool)preg_match('/<input[^>]*id="enabled"[^>]*aria-invalid="true"/',$html),'blocked activation is identified accessibly');
    partial_check(str_contains($html,'novalidate'),'whole-form browser constraints cannot prevent saving valid fields');
    partial_check(!str_contains($html,'name="login_page"')&&str_contains($html,'前往隐私设置'),'setup errors link to the relevant WordPress screens');
    partial_check(!str_contains($html,'partial-fixture-secret')&&!str_contains($html,'partial-fixture-id'),'saved credentials remain blank after a partial save');
    partial_check(str_contains($html,'阿里云内容审核')&&str_contains($html,'下方关键词仅作补充'),'settings explicitly identify cloud moderation as the provider');
    $feedback=partial_save(['sms_daily_limit'=>'0','sms_template'=>'100004','login_page'=>(string)$login]);$saved=get_option('jyc_settings');
    partial_check(isset($feedback['errors']['sms_daily_limit'])&&$saved['sms_daily_limit']===200,'invalid numeric limit keeps its previous value');
    partial_check($saved['sms_template']==='100004'&&!array_key_exists('login_page',$saved),'valid template saves without an independent login page');
    $feedback=partial_save(['sms_template'=>str_repeat('长',129),'sms_sign'=>'新的有效签名','sms_daily_limit'=>['unexpected']]);$saved=get_option('jyc_settings');
    partial_check(isset($feedback['errors']['sms_template'],$feedback['errors']['sms_daily_limit'])&&$saved['sms_template']==='100004','invalid text and array values are reported without exceptions');
    partial_check($saved['sms_sign']==='新的有效签名','valid field saves despite multiple other errors');
    $feedback=partial_save(['aliyun_access_key_secret'=>"bad\nsecret",'aliyun_security_token'=>'valid-partial-token','sms_template'=>'100001']);
    partial_check(isset($feedback['errors']['aliyun_access_key_secret'])&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='partial-fixture-secret','invalid secret input cannot overwrite its previous value');
    partial_check(secret('JYC_ALIYUN_SECURITY_TOKEN')==='valid-partial-token'&&get_option('jyc_settings')['sms_template']==='100001','other valid credential and ordinary fields survive a secret error');
    if(!(int)$wpdb->get_var('SELECT COUNT(*) FROM '.Store::table('phones'))) {$wpdb->insert(Store::table('phones'),['user_id'=>990001,'phone_hash'=>Store::hash('19999999123'),'phone_cipher'=>Store::encrypt('19999999123'),'last4'=>'9123','verified_at'=>gmdate('Y-m-d H:i:s')]);}
    $feedback=partial_save(['phone_encryption_key'=>base64_encode(random_bytes(32)),'aliyun_access_key_secret'=>'valid-other-secret']);
    partial_check(isset($feedback['errors']['phone_encryption_key'])&&secret('JYC_ENCRYPTION_KEY')===$original_key,'bound phone encryption key remains protected during partial saves');
    partial_check(secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='valid-other-secret','protected phone key does not block updating an unrelated cloud secret');
    $html=partial_render($feedback);partial_check((bool)preg_match('/<details class="jyc-help" open>/', $html)&&str_contains($html,'jyc-error-phone_encryption_key'),'advanced section opens when it contains a field error');
    update_option('wp_page_for_privacy_policy',$privacy);$feedback=partial_save(['enabled'=>1,'login_page'=>(string)$login,'sms_daily_limit'=>'300']);
    partial_check(empty($feedback['errors'])&&get_option('jyc_settings')['enabled']===true,'ready persisted configuration can be activated after correcting prerequisites');
    partial_check(secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='valid-other-secret','activation retry needs no credential re-entry');
    $feedback=partial_save(['enabled'=>1,'sms_daily_limit'=>'-1','sms_template'=>'100001']);
    partial_check(isset($feedback['errors']['sms_daily_limit'])&&get_option('jyc_settings')['enabled']===true,'rejected replacement does not break a valid existing service configuration');
    $feedback=partial_save(['sms_daily_limit'=>'-1']);partial_check(get_option('jyc_settings')['enabled']===false,'explicit disable still applies when an unrelated field is invalid');
    $feedback=partial_save(['login_page'=>(string)$invalid_page,'keywords'=>'另一个有效关键词']);
    partial_check(!isset($feedback['errors']['login_page'])&&get_option('jyc_settings')['keywords']==='另一个有效关键词','obsolete login page input cannot block valid settings');
    $html=partial_render($feedback);partial_check(!str_contains($html,'name="login_page"')&&!str_contains($html,'使用弹窗登录或绑定'),'settings omit the retired login-page field and redundant modal description');
    $snapshot=get_option(Vault::OPTION);$feedback=partial_save(['aliyun_access_key_id'=>'','aliyun_access_key_secret'=>'  ','phone_encryption_key'=>'']);partial_check(get_option(Vault::OPTION)===$snapshot,'blank credentials preserve existing ciphertext');
    $feedback=partial_save(['aliyun_access_key_id'=>['bad'],'sms_sign'=>'仍可保存']);partial_check(isset($feedback['errors']['aliyun_access_key_id'])&&get_option('jyc_settings')['sms_sign']==='仍可保存','malformed credential arrays do not block valid normal fields');
    $valid=get_option(Vault::OPTION);$corrupt=$valid;$corrupt['ciphertext']=base64_encode(random_bytes(64));update_option(Vault::OPTION,$corrupt,false);
    $feedback=partial_save(['enabled'=>1,'sms_sign'=>'密钥不可读时仍可保存']);partial_check(get_option(Vault::OPTION)===$corrupt&&get_option('jyc_settings')['sms_sign']==='密钥不可读时仍可保存'&&!get_option('jyc_settings')['enabled'],'unreadable vault is retained while ordinary fields save and activation fails closed');
    update_option(Vault::OPTION,$valid,false);
    $subs=get_users(['role'=>'subscriber','number'=>1]);wp_set_current_user($subs[0]->ID);$before=get_option('jyc_settings');$denied=false;try{partial_save(['sms_sign'=>'unauthorized']);}catch(Throwable $e){$denied=true;}
    partial_check($denied&&get_option('jyc_settings')===$before,'partial saves retain the administrator permission boundary');wp_set_current_user(1);
    $logs=wp_json_encode($wpdb->get_results('SELECT detail FROM '.Store::table('audit')));partial_check(!str_contains($logs,'valid-other-secret')&&!str_contains($logs,'valid-partial-token'),'configuration audit includes field names without submitted secret values');
    echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_cache_flush();wp_set_current_user(1);}
