<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Phone,Store,Moderation};
if(wp_get_environment_type()!=='local'||getenv('JYC_LOCAL_TEST')!=='1'){exit(2);}
global $wpdb;$checks=[];$phones=Store::table('phones');
function ap_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
$die_filter=static fn()=>static function($message){throw new RuntimeException('PHONE_DENIED:'.wp_strip_all_tags($message));};
add_filter('wp_die_handler',$die_filter);
$wpdb->query('START TRANSACTION');
try{
 $s=get_option('jyc_settings',[]);$s['enabled']=false;update_option('jyc_settings',$s,false);wp_set_current_user(1);
 $post=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'管理员免手机号评论测试','post_content'=>'本地合成文章。','comment_status'=>'open']);
 $users=[];foreach(['administrator','editor','subscriber'] as $role){$login='phone_policy_'.str_replace('-','',wp_generate_uuid4());$users[$role]=wp_insert_user(['user_login'=>$login,'user_email'=>$login.'@example.invalid','display_name'=>'免验证测试 '.$role,'user_pass'=>wp_generate_password(32),'role'=>$role]);}
 $admin=$users['administrator'];$subscriber=$users['subscriber'];$editor=$users['editor'];$s['enabled']=true;update_option('jyc_settings',$s,false);$_COOKIE['jyc_session']=str_repeat('d',64);
 $before=(int)$wpdb->get_var("SELECT COUNT(*) FROM $phones");wp_set_current_user($admin);
 ap_check(!Phone::verified($admin)&&Phone::can_comment($admin)&&Phone::phone_exempt($admin),'authenticated unbound administrator may comment without fabricating a phone proof');
 $session=Phone::session()->get_data();ap_check($session['phone_exempt']===true&&$session['can_comment']===true&&$session['verified']===false,'bootstrap distinguishes admin exemption from an actual verified phone');
 $defaults=apply_filters('comment_form_defaults',['logged_in_as'=>'native account controls','must_log_in'=>'native login']);ap_check($defaults['logged_in_as']==='native account controls'&&!str_contains($defaults['logged_in_as'],'验证手机号'),'default-theme admin comment form has no phone requirement prompt');
 $data=Phone::guard_comment(['user_id'=>$subscriber,'user_ID'=>$subscriber,'comment_author'=>'spoof']);ap_check($data['user_id']===$admin&&$data['user_ID']===$admin&&$data['comment_author']===get_userdata($admin)->display_name,'admin exemption retains server-derived comment author identity');
 $prepared=(object)['comment_content'=>'管理员 REST 评论'];$rest=apply_filters('rest_pre_insert_comment',$prepared,new WP_REST_Request('POST','/wp/v2/comments'));ap_check($rest===$prepared,'REST comment preflight allows an authenticated administrator without a binding');
 $comment=wp_new_comment(['comment_post_ID'=>$post,'user_id'=>$admin,'comment_content'=>'管理员无需手机号，可直接提交本地测试评论。'],true);ap_check(is_int($comment)&&$comment>0,'native WordPress comment submission succeeds for an unbound administrator');
 ap_check(get_comment($comment)->comment_approved==='0','admin phone exemption does not bypass the existing content/manual review policy');
 ap_check(Moderation::current_task('comment',$comment)!==null,'administrator comment still enters content review');
 ap_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $phones")===$before&&!Phone::verified($admin),'commenting creates no phone binding or false verified status');
 ap_check(str_contains(do_shortcode('[compliance_phone]'),'管理员可直接发表评论')&&!str_contains(do_shortcode('[compliance_phone]'),'账号已完成手机号验证'),'legacy shortcode explains the admin exemption truthfully');
 foreach(['editor'=>$editor,'subscriber'=>$subscriber] as $role=>$uid){
  wp_set_current_user($uid);ap_check(!Phone::can_comment($uid)&&!Phone::phone_exempt($uid),'unbound '.$role.' remains subject to phone verification');
  $blocked=false;try{Phone::guard_comment(['user_id'=>$admin,'user_ID'=>$admin,'comment_author'=>'admin']);}catch(RuntimeException $e){$blocked=str_starts_with($e->getMessage(),'PHONE_DENIED:');}
  ap_check($blocked,'submitted administrator IDs cannot bypass the '.$role.' phone requirement');
  $result=apply_filters('rest_pre_insert_comment',(object)['comment_content'=>'unbound'],new WP_REST_Request('POST','/wp/v2/comments'));ap_check(is_wp_error($result)&&$result->get_error_code()==='jyc_phone_required','REST still blocks an unbound '.$role);
 }
 wp_set_current_user(0);$session=Phone::session()->get_data();ap_check(!$session['phone_exempt']&&!$session['can_comment']&&!$session['verified'],'guest bootstrap grants no administrative exemption');
 $blocked=false;try{Phone::guard_comment(['user_id'=>$admin,'role'=>'administrator']);}catch(RuntimeException $e){$blocked=true;}ap_check($blocked,'guest cannot obtain exemption by forging an administrator ID or role');
 wp_set_current_user($subscriber);$phone='19900008888';$wpdb->insert($phones,['user_id'=>$subscriber,'phone_hash'=>Store::hash($phone),'phone_cipher'=>Store::encrypt($phone),'last4'=>'8888','verified_at'=>current_time('mysql',true)]);
 ap_check(Phone::verified($subscriber)&&Phone::can_comment($subscriber)&&!Phone::phone_exempt($subscriber),'verified ordinary users continue using the existing phone-based flow');
 $defaults=apply_filters('comment_form_defaults',['logged_in_as'=>'native verified account','must_log_in'=>'native login']);ap_check($defaults['logged_in_as']==='native verified account','verified ordinary users are not shown a redundant binding prompt');
 echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{$wpdb->query('ROLLBACK');wp_cache_flush();remove_filter('wp_die_handler',$die_filter);wp_set_current_user(1);}
