<?php
$_SERVER['HTTP_HOST']='localhost:18082';$_SERVER['SERVER_NAME']='localhost';$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=compliance';
require '/var/www/html/wp-load.php';require_once ABSPATH.'wp-admin/includes/admin.php';
use Compliance\{Admin,Store};
if(wp_get_environment_type()!=='local') {exit(1);}
wp_set_current_user(1);global $wpdb;$results=[];
function assert_ui(bool $value,string $name): void {global $results;if(!$value) {throw new RuntimeException($name);}$results[]=$name;}
function render_ui(array $args): array {
    $_GET=$args+['view'=>'all'];ob_start();Admin::page();$html=ob_get_clean();
    preg_match_all('/data-row-id="(\d+)"/',$html,$matches);
    return [$html,$matches[1]];
}
set_error_handler(static function($severity,$message,$file,$line) {throw new RuntimeException($message.' at '.$file.':'.$line);});
$wpdb->query('START TRANSACTION');
try {
    $post=(int)$wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='post' LIMIT 1");
    for($i=0;$i<45;$i++) {
        $wpdb->insert(Store::table('phones'),['user_id'=>900000+$i,'phone_hash'=>hash('sha256','pagination-'.$i),'phone_cipher'=>Store::encrypt('199'.str_pad((string)$i,8,'0',STR_PAD_LEFT)),'last4'=>str_pad((string)$i,4,'0',STR_PAD_LEFT),'verified_at'=>gmdate('Y-m-d H:i:s')]);
        $wpdb->insert(Store::table('audit'),['actor'=>0,'event'=>'ui_pagination_fixture','object_ref'=>'fixture:'.$i,'detail'=>'{}','created_at'=>gmdate('Y-m-d H:i:s')]);
        $wpdb->insert(Store::table('tasks'),['task_key'=>hash('sha256','ui-pagination-'.$i),'kind'=>'post','object_id'=>$post,'mode'=>'report','fingerprint'=>str_repeat('a',64),'state'=>'done','available'=>0,'result'=>'{"risk":"none"}','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')]);
    }
    foreach(['tasks'=>'审核任务列表','phones'=>'手机号绑定列表','audit'=>'操作记录列表'] as $tab=>$label) {
        [$html,$first]=render_ui(['tab'=>$tab]);
        assert_ui(count($first)===20,$tab.': first page limited to 20 rows');
        assert_ui(str_contains($html,'aria-label="'.$label.'"'),$tab.': active table visible');
        foreach(['审核任务列表','手机号绑定列表','操作记录列表'] as $other) {if($other!==$label) {assert_ui(!str_contains($html,'aria-label="'.$other.'"'),$tab.': other table omitted '.$other);}}
        [$html,$second]=render_ui(['tab'=>$tab,$tab.'_page'=>2]);
        assert_ui(count($second)===20 && !array_intersect($first,$second),$tab.': second page has distinct rows');
        assert_ui(str_contains(html_entity_decode($html),$tab.'_page=3'),$tab.': next page link');
        [$html,$rows]=render_ui(['tab'=>$tab,$tab.'_page'=>999999]);
        assert_ui(count($rows)>0 && count($rows)<=20 && !str_contains($html,'第 999999'),$tab.': out of range clamped');
        [$html,$rows]=render_ui(['tab'=>$tab,$tab.'_per_page'=>50]);
        assert_ui(count($rows)===min(50,(int)$wpdb->get_var('SELECT COUNT(*) FROM '.Store::table($tab==='audit'?'audit':($tab==='phones'?'phones':'tasks')))),$tab.': 50 rows supported');
    }
    [$html,$rows]=render_ui(['tab'=>'tasks','status'=>'done','tasks_page'=>2,'tasks_per_page'=>20,'phones_page'=>2]);
    assert_ui(str_contains(html_entity_decode($html),'status=done')&&str_contains(html_entity_decode($html),'tasks_page=3'),'filtered pagination preserves status');
    assert_ui(str_contains($html,'name="tab" value="tasks"')&&str_contains($html,'name="tasks_page" value="2"'),'POST form preserves active tab and page');
    assert_ui(str_contains(html_entity_decode($html),'phones_page=2'),'tab links preserve other list position');
    [$html,$rows]=render_ui(['tab'=>'tasks','status'=>'running']);
    assert_ui(count($rows)===0&&str_contains($html,'此状态下没有任务'),'empty filtered state has guidance');
    [$html,$rows]=render_ui(['tab'=>'settings']);
    assert_ui(!$rows&&str_contains($html,'保存设置')&&!str_contains($html,'aria-label="审核任务列表"'),'settings renders settings only');
    [$html,$rows]=render_ui(['tab'=>'invalid','status'=>'invalid','tasks_per_page'=>999]);
    assert_ui(count($rows)===20&&str_contains($html,'data-tab="tasks"'),'invalid parameters fall back safely');
    echo json_encode(['passed'=>count($results),'tests'=>$results],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
} finally {$wpdb->query('ROLLBACK');}
