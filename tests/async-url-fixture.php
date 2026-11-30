<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';require '/var/www/html/wp-load.php';
use Compliance\{UrlRules,Store,Vault};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}wp_set_current_user(1);global $wpdb;
$file='/tmp/jyc-async-url-fixture.json';$table=Store::table('tasks');$mode=$argv[1]??'';
if($mode==='backup') {
 if(is_file($file))throw new RuntimeException('An async URL fixture is already active');
 $saved=['settings'=>get_option('jyc_settings'),'cron'=>get_option('cron'),'reports'=>$wpdb->get_results("SELECT id,result,updated_at FROM $table",ARRAY_A)];file_put_contents($file,wp_json_encode($saved));chmod($file,0600);echo '{"backed_up":true}';
} elseif($mode==='state') {
 echo wp_json_encode(['status'=>UrlRules::status(),'report_digest'=>hash('sha256',wp_json_encode($wpdb->get_results("SELECT id,result,updated_at FROM $table ORDER BY id",ARRAY_A))),'vault_digest'=>hash('sha256',serialize(get_option(Vault::OPTION))),'settings_digest'=>hash('sha256',serialize(get_option('jyc_settings'))),'scheduled'=>(bool)wp_next_scheduled('jyc_url_rules_update')]);
} elseif($mode==='process') {
 $stamp=wp_next_scheduled('jyc_url_rules_update');if($stamp)wp_unschedule_event($stamp,'jyc_url_rules_update');do_action('jyc_url_rules_update');echo wp_json_encode(UrlRules::status());
} elseif($mode==='restore') {
 if(!is_file($file))throw new RuntimeException('Missing fixture snapshot');$saved=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
 foreach($saved['reports'] as $r){$id=(int)$r['id'];unset($r['id']);$wpdb->update($table,$r,['id'=>$id]);}
 update_option('jyc_settings',$saved['settings'],false);update_option('cron',$saved['cron']);delete_transient('jyc_settings_feedback_1');unlink($file);echo '{"restored":true}';
}
