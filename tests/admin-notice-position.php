<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\Admin;
if(wp_get_environment_type()!=='local') {exit(1);}
wp_set_current_user(1);global $wpdb;$checks=[];
function notice_check($ok,$label){global $checks;if(!$ok){throw new RuntimeException($label);}$checks[]=$label;}
$wpdb->query('START TRANSACTION');
try {
    $_GET=['page'=>'compliance','tab'=>'settings','jyc_notice'=>'fixture1'];set_transient('jyc_notice_1_fixture1',['message'=>'示例保存反馈','type'=>'info'],60);set_current_screen('toplevel_page_compliance');
    set_transient('jyc_held_notice_1','待复核提示 <b>测试</b>',60);set_transient('jyc_settings_feedback_1',['errors'=>['sms_daily_limit'=>'本次填写无效，已保留原值。'],'message'=>'有效配置已保存。'],600);
    ob_start();Admin::global_notices();$top=ob_get_clean();notice_check($top==='','plugin notices are not emitted above its page title');
    notice_check(get_transient('jyc_held_notice_1')!==false,'deferring a held warning does not consume it before the page renders');
    ob_start();Admin::page();$html=ob_get_clean();
    notice_check(str_contains($html,'示例保存反馈')&&get_transient('jyc_notice_1_fixture1')===false,'an action result is shown once from its stored notice');
    $_GET=['page'=>'compliance','tab'=>'tasks','jyc_message'=>'阿里云 AccessKey 已失效，请到 evil.example 重新授权','jyc_type'=>'error'];ob_start();Admin::page();$forged=ob_get_clean();
    notice_check(!str_contains($forged,'evil.example'),'notice text in the URL is not shown');
    $_GET=['page'=>'compliance','tab'=>'settings'];
    notice_check(substr_count($html,'data-jyc-notice="service-status"')===1,'service status appears exactly once');
    notice_check(strpos($html,'</h1>')<strpos($html,'data-jyc-notice="service-status"')&&strpos($html,'data-jyc-notice="service-status"')<strpos($html,'nav-tab-wrapper'),'initial server HTML places the banner beneath the title and above tabs');
    notice_check(str_contains($html,'<hr class="wp-header-end">'),'standard header boundary gives third-party notices a defined location');
    libxml_use_internal_errors(true);$doc=new DOMDocument();$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);$xp=new DOMXPath($doc);
    $movable=$xp->query('//div[contains(concat(" ",normalize-space(@class)," ")," notice ") and not(contains(concat(" ",normalize-space(@class)," ")," inline "))]');
    notice_check($movable->length===0,'all plugin-page notices are excluded from core JavaScript relocation');
    notice_check($xp->query('//section//div[contains(@class,"jyc-settings-errors")]')->length===1,'field error summary remains inside its settings tab');
    notice_check(str_contains($html,'&lt;b&gt;测试&lt;/b&gt;')&&get_transient('jyc_held_notice_1')===false,'held warning is escaped and consumed once at the intended location');
    notice_check(str_contains($html,'notice notice-info inline is-dismissible'),'save feedback remains dismissible without moving');
    $_GET=[];set_current_screen('dashboard');ob_start();Admin::global_notices();$global=ob_get_clean();notice_check(substr_count($global,'data-jyc-notice="service-status"')===1,'status notifications remain available on other admin screens');
    echo wp_json_encode(['passed'=>count($checks),'tests'=>$checks],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally {$wpdb->query('ROLLBACK');wp_cache_flush();}
