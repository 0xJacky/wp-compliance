<?php
// Validate command registration without installing an extra local CLI binary.
define('WP_CLI',true);
class WP_CLI {public static array $commands=[];public static array $out=[];public static function add_command($name,$callback,$options=[]){self::$commands[$name]=$callback;}public static function line($text){self::$out[]=$text;}public static function success($text){self::$out[]=$text;}public static function error($text){throw new RuntimeException($text);}}
$_SERVER['HTTP_HOST']='localhost:18082';require '/var/www/html/wp-load.php';if(wp_get_environment_type()!=='local')exit(2);
$expected=['compliance scan','compliance work','compliance worker-config'];if(array_keys(WP_CLI::$commands)!==$expected)throw new RuntimeException('Command namespace mismatch');
WP_CLI::$commands['compliance worker-config']([],[]);$config=json_decode(WP_CLI::$out[0],true);if(!$config['active'])throw new RuntimeException('New plugin identity is not active');
Compliance\Vault::ensure();foreach(Compliance\Vault::FIELDS as $key){Compliance\Vault::get($key);}
$checks=['command_namespace'=>true,'worker_recognizes_new_active_plugin'=>true,'encrypted_credentials_readable'=>true,'vault_format_v2'=>(get_option('jyc_secrets')['version']??0)===2];
rest_get_server();$routes=rest_get_server()->get_routes();foreach(['/compliance/v1/phone/session','/compliance/v1/phone/send','/compliance/v1/phone/verify'] as $route){if(!isset($routes[$route]))throw new RuntimeException('Missing route');}$checks['new_rest_routes']=true;
if(!shortcode_exists('compliance_phone'))throw new RuntimeException('Missing shortcode');$checks['new_shortcode']=true;
echo wp_json_encode(['checks'=>$checks],JSON_PRETTY_PRINT).PHP_EOL;
