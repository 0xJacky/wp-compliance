<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance&tab=settings';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Vault,Store,Admin};
use function Compliance\secret;
if(wp_get_environment_type()!=='local') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];
function key_check(bool $yes,string $label):void {global $checks;if(!$yes) {throw new RuntimeException($label);}$checks[]=$label;}
function save_backend(array $input):array {return (new ReflectionMethod(Admin::class,'save_settings'))->invoke(null,wp_slash($input));}
$environment=[];foreach(Vault::FIELDS as $name) {$environment[$name]=getenv($name);}
$clear_cache=static function(){foreach([Vault::OPTION,'jyc_settings','alloptions','notoptions'] as $key) {wp_cache_delete($key,'options');}};
$wpdb->query('START TRANSACTION');
try {
    $before=secret('JYC_ENCRYPTION_KEY');Vault::ensure();
    key_check(hash_equals($before,secret('JYC_ENCRYPTION_KEY')),'existing phone encryption key preserved during initialization');
    $binding=$wpdb->get_row('SELECT phone_cipher,phone_hash FROM '.Store::table('phones').' LIMIT 1');
    key_check(!$binding||hash_equals(Store::hash(Store::decrypt($binding->phone_cipher)),$binding->phone_hash),'existing phone binding remains decryptable and searchable');
    foreach(Vault::FIELDS as $name) {putenv($name.'=');}
    delete_option(Vault::OPTION);Vault::ensure();
    $key=secret('JYC_ENCRYPTION_KEY');
    key_check(strlen(base64_decode($key,true))===32,'fresh installation auto-generates phone key without environment variables');
    key_check(secret('JYC_ALIYUN_ACCESS_KEY_ID')==='','fresh installation starts without implicit cloud credentials');
    key_check(!in_array($wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s",Vault::OPTION)),['yes','on','auto-on','auto'],true),'credential option is not autoloaded');
    $base=get_option('jyc_settings');$base['enabled']=1;
    $id='RAM-backend-fixture-id';$value='backend-fixture-secret+/.=';
    save_backend($base+['aliyun_access_key_id'=>$id,'aliyun_access_key_secret'=>$value]);
    key_check(secret('JYC_ALIYUN_ACCESS_KEY_ID')===$id&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')===$value,'cloud credentials can be configured entirely through backend settings');
    $stored=get_option(Vault::OPTION);$encoded=maybe_serialize($stored);
    key_check(!str_contains($encoded,$id)&&!str_contains($encoded,$value)&&!str_contains($encoded,$key),'cloud and phone keys encrypted at rest');
    key_check(!str_contains(maybe_serialize(get_option('jyc_settings')),$value),'ordinary settings do not contain plaintext credentials');
    $_GET=['tab'=>'settings'];ob_start();Admin::page();$html=ob_get_clean();
    key_check(!str_contains($html,$id)&&!str_contains($html,$value)&&!str_contains($html,$key),'backend HTML never re-displays saved secrets');
    $prior=libxml_use_internal_errors(true);$doc=new DOMDocument();$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);$xp=new DOMXPath($doc);$passwords=$xp->query('//input[@type="password"]');
    $empty=$passwords->length===4;foreach($passwords as $node) {$empty=$empty&&$node->getAttribute('value')==='';}
    libxml_clear_errors();libxml_use_internal_errors($prior);
    key_check($empty,'all four saved credential inputs render empty');
    key_check(!str_contains($html,'cdn_enabled')&&!str_contains($html,'cdn_domains')&&!str_contains($html,'网站缓存刷新'),'removed CDN feature is absent from settings');
    save_backend($base+['cdn_enabled'=>1,'cdn_domains'=>'https://cdn.example.invalid']);
    key_check(!array_key_exists('cdn_enabled',get_option('jyc_settings'))&&!array_key_exists('cdn_domains',get_option('jyc_settings')),'legacy or forged CDN settings are discarded on save');
    key_check(!str_contains($html,'wp-config.php')&&str_contains($html,'留空会保留原值'),'setup no longer requires editing wp-config.php');
    save_backend($base+['aliyun_access_key_id'=>'','aliyun_access_key_secret'=>'  ','phone_encryption_key'=>'']);
    key_check(get_option(Vault::OPTION)===$stored&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')===$value,'blank or whitespace inputs preserve original values and ciphertext');
    save_backend($base+['aliyun_access_key_secret'=>'replacement-fixture-secret']);
    key_check(secret('JYC_ALIYUN_ACCESS_KEY_ID')===$id&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='replacement-fixture-secret','partial credential update preserves other fields');
    putenv('JYC_ALIYUN_ACCESS_KEY_SECRET=conflicting-environment-value');
    key_check(secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='replacement-fixture-secret','backend values take precedence over legacy environment variables');
    $invalid=$base;$invalid['sms_daily_limit']=0;
    $feedback=save_backend($invalid+['aliyun_access_key_secret'=>'independent-save-secret']);
    key_check(isset($feedback['errors']['sms_daily_limit'])&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='independent-save-secret','invalid ordinary field cannot discard a valid credential update');
    $unchanged=get_option(Vault::OPTION);
    $feedback=save_backend($base+['phone_encryption_key'=>base64_encode(random_bytes(32))]);
    key_check(isset($feedback['errors']['phone_encryption_key'])&&secret('JYC_ENCRYPTION_KEY')===$key,'existing phone records protect against accidental encryption-key replacement');
    $feedback=save_backend($base+['aliyun_access_key_secret'=>"invalid\nsecret"]);
    key_check(isset($feedback['errors']['aliyun_access_key_secret'])&&get_option(Vault::OPTION)===$unchanged,'invalid credential field preserves its saved value');
    save_backend($base+['aliyun_security_token'=>'temporary-fixture-token']);
    save_backend($base+['aliyun_security_token'=>'']);
    key_check(secret('JYC_ALIYUN_SECURITY_TOKEN')==='temporary-fixture-token','blank temporary token is retained');
    putenv('JYC_ALIYUN_SECURITY_TOKEN=legacy-token');save_backend($base+['clear_security_token'=>1]);
    key_check(secret('JYC_ALIYUN_SECURITY_TOKEN')==='','explicit token removal does not fall back to a legacy token');
    $a=Vault::prepare(['aliyun_access_key_secret'=>'stale-update']);$b=Vault::prepare(['aliyun_access_key_secret'=>'newer-update']);Vault::commit($b);
    $failed=false;try {Vault::commit($a);}catch(Throwable $e){$failed=true;}
    key_check($failed&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='newer-update','stale concurrent credential update is rejected');
    $subscribers=get_users(['role'=>'subscriber','number'=>1]);wp_set_current_user($subscribers[0]->ID);$failed=false;
    try {save_backend($base+['aliyun_access_key_secret'=>'unauthorized']);}catch(Throwable $e){$failed=true;}
    key_check($failed&&secret('JYC_ALIYUN_ACCESS_KEY_SECRET')==='newer-update','subscriber cannot update credentials');
    wp_set_current_user(1);$valid=get_option(Vault::OPTION);$corrupt=$valid;$corrupt['ciphertext']=base64_encode(random_bytes(64));update_option(Vault::OPTION,$corrupt,false);$failed=false;
    try {Vault::ensure();}catch(Throwable $e){$failed=true;}
    key_check($failed&&get_option(Vault::OPTION)===$corrupt,'unreadable vault fails closed without resetting the phone key');
    update_option(Vault::OPTION,$valid,false);
    $logs=wp_json_encode($wpdb->get_results('SELECT event,detail FROM '.Store::table('audit')));
    key_check(!str_contains($logs,$value)&&!str_contains($logs,$id),'configuration audit does not log credentials');
    echo json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');$clear_cache();foreach($environment as $name=>$value) {putenv($value===false?$name:$name.'='.$value);}wp_set_current_user(1);
}
