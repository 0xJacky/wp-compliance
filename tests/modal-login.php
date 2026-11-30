<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Admin,Phone,Vault};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];
function modal_check($ok,$name) {global $checks;if(!$ok){throw new RuntimeException($name);}$checks[]=$name;}
$wpdb->query('START TRANSACTION');
try {
 $s=get_option('jyc_settings',[]);$s['enabled']=false;unset($s['login_page']);update_option('jyc_settings',$s,false);
 $privacy=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'弹窗测试隐私说明','post_content'=>'本地测试。']);update_option('wp_page_for_privacy_policy',$privacy);
 Vault::commit(Vault::prepare(['aliyun_access_key_id'=>'local-fixture-id','aliyun_access_key_secret'=>'local-fixture-secret']));
 $feedback=(new ReflectionMethod(Admin::class,'save_settings'))->invoke(null,wp_slash(['enabled'=>1,'sms_sign'=>'恒创联众','sms_template'=>'100001']));
 modal_check(empty($feedback['errors'])&&get_option('jyc_settings')['enabled'],'activation no longer needs a separate login page');
 modal_check(!array_key_exists('login_page',get_option('jyc_settings')),'no legacy login page is persisted as a dependency');
 $_GET=['tab'=>'settings','page'=>'compliance','jyc_message'=>'请选择包含 [compliance_phone] 且已发布的登录页面。'];ob_start();Admin::page();$settings=ob_get_clean();
 modal_check(!str_contains($settings,'name="login_page"')&&!str_contains($settings,'<th>手机号登录</th>')&&!str_contains($settings,'使用弹窗登录或绑定'),'backend omits redundant phone-login explanation and page selector');
 modal_check(!str_contains($settings,'请选择包含 [compliance_phone] 且已发布的登录页面。'),'obsolete error URL no longer displays a removed prerequisite');
 update_option('wp_page_for_privacy_policy',0);$feedback=(new ReflectionMethod(Admin::class,'save_settings'))->invoke(null,wp_slash(['enabled'=>1]));
 modal_check(isset($feedback['errors']['privacy_page'])&&!isset($feedback['errors']['login_page'])&&!get_option('jyc_settings')['enabled'],'privacy prerequisite remains enforced independently');
 update_option('wp_page_for_privacy_policy',$privacy);$s=get_option('jyc_settings');$s['enabled']=true;update_option('jyc_settings',$s,false);$_GET=[];
 $target=home_url('/?p=92#respond');$url=wp_login_url($target);$query=[];parse_str(wp_parse_url($url,PHP_URL_QUERY),$query);
 modal_check(($query['jyc_phone']??'')==='1'&&($query['redirect_to']??'')===$target,'frontend login URL preserves its article return target without a custom page');
 modal_check(str_contains($url,'wp-login.php')&&!str_contains($url,'page_id='),'non-JavaScript fallback uses the existing WordPress login route');
 modal_check(!str_contains(wp_login_url(admin_url(),true),'jyc_phone'),'forced administrator login continues using the native secure flow');
 wp_set_current_user(0);$defaults=apply_filters('comment_form_defaults',['must_log_in'=>'old','logged_in_as'=>'old']);
 modal_check(str_contains($defaults['must_log_in'],'data-jyc-phone-open')&&str_contains($defaults['must_log_in'],'手机号登录'),'guest article comments expose a modal login trigger');
 $user=wp_insert_user(['user_login'=>'modal_existing_'.wp_generate_uuid4(),'display_name'=>'弹窗合成老用户','user_pass'=>wp_generate_password(32),'role'=>'subscriber']);wp_set_current_user($user);
 $defaults=apply_filters('comment_form_defaults',['must_log_in'=>'old','logged_in_as'=>'old']);modal_check(str_contains($defaults['logged_in_as'],'验证手机号')&&str_contains($defaults['logged_in_as'],'data-jyc-phone-open'),'existing unbound users get a binding modal trigger');
 ob_start();Phone::modal();$modal=ob_get_clean();
 modal_check(str_contains($modal,'<dialog id="jyc-phone-dialog"')&&!preg_match('/<dialog[^>]*\\sopen(?:\\s|>)/',$modal),'native accessible dialog is initially closed without a flash');
 modal_check(str_contains($modal,'aria-labelledby="jyc-phone-dialog-title"')&&str_contains($modal,'aria-label="关闭手机号登录"'),'modal has an accessible title and close control');
 modal_check(str_contains($modal,'data-jyc-phone-form')&&str_contains($modal,'method="post"'),'fallback form never submits phone and code in a GET URL');
 modal_check(str_contains($modal,'data-jyc-submit disabled')&&str_contains($modal,'data-jyc-send disabled'),'auth actions stay disabled until JavaScript initializes');
 modal_check(str_contains($modal,'使用原有账号登录')&&str_contains($modal,'data-jyc-account'),'existing account login remains available as an alternative');
 ob_start();Phone::modal();$again=ob_get_clean();modal_check($again==='','footer renders at most one dialog per document');
 $data=wp_scripts()->get_data('jyc-phone','data');modal_check(str_contains($data,'jyc_phone_session')&&!preg_match('/["\\\']nonce["\\\']\\s*:/',$data),'cacheable page script data contains a session URL rather than a user nonce');
 modal_check(has_action('wp_ajax_jyc_phone_session')!==false&&has_action('wp_ajax_nopriv_jyc_phone_session')!==false,'fresh-session bootstrap supports both authenticated and guest visitors');
 $_GET=['redirect_to'=>'https://attacker.example/'];modal_check(Phone::return_url()===home_url('/'),'fallback return target rejects an external domain');
 $_GET=['jyc_phone'=>'1','redirect_to'=>$target];$_SERVER['PHP_SELF']='/wp-login.php';$classes=apply_filters('login_body_class',[]);modal_check(in_array('jyc-phone-fallback',$classes,true),'native phone fallback gets a dedicated layout without creating a Page');
 modal_check(!str_contains(wp_login_url(),'jyc_phone'),'native login and logout redirects do not switch the administrator to phone login');
 $fallback=apply_filters('login_message','');modal_check(str_contains($fallback,'data-jyc-phone-form')&&str_contains($fallback,'隐私政策'),'native fallback renders its own standalone phone form');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_cache_flush();wp_set_current_user(1);}
