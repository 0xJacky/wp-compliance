<?php
// The admin "scan history" button gets a time budget. Whatever it cannot queue in time
// continues in the background through work(), from the saved cursor, exactly once.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=compliance';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\{Admin, Moderation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];
$table = Store::table('tasks');

function rs_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function rs_eligible(): int
{
    global $wpdb;
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE (post_type IN ('post','page') AND post_status='publish') OR post_type='attachment'") +
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved<>'spam'") +
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = true; // Keep work() from spending its budget on the queued tasks.
    update_option('jyc_settings', $options, false);
    delete_option('jyc_scan');
    $wpdb->query("DELETE FROM $table");

    // Enough published posts that a 50 ms budget cannot queue them all.
    $now = current_time('mysql', true);
    $rows = [];
    for ($i = 0; $i < 1500; $i++) {
        $rows[] = $wpdb->prepare("(1,%s,%s,%s,%s,'publish','post','',%s,%s,'','','')", $now, $now, "历史正文 $i", "历史文章 $i", $now, $now);
    }
    $wpdb->query("INSERT INTO {$wpdb->posts} (post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_type,post_excerpt,post_modified,post_modified_gmt,to_ping,pinged,post_content_filtered) VALUES " . implode(',', $rows));
    $total = rs_eligible();

    $queued = Moderation::start_scan($summary, 0.05);
    $state = Moderation::scan_state();
    rs_check(!$summary['done'] && $state['status'] === 'running', 'a time-limited scan stops early and stays running');
    rs_check($queued > 0 && $queued < $total && (int) $state['after'] > 0, 'it saves the objects queued so far and its cursor');

    $_GET = ['page' => 'compliance', 'tab' => 'tasks'];
    ob_start();
    Admin::page();
    $html = ob_get_clean();
    rs_check(str_contains($html, '历史内容正在后台排队') && str_contains($html, '已加入 ' . $queued . ' 条'), 'the tasks tab shows the background scan progress');

    $again = Moderation::start_scan($summary, 0.05);
    rs_check($again > $queued, 'starting again continues from the cursor instead of restarting');

    // Another process holding the scan lock: this one must not run a parallel pass.
    $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $lock = 'jyc:' . substr(hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 24) . ':scan';
    $other->get_var($other->prepare('SELECT GET_LOCK(%s,0)', $lock));
    rs_check(Moderation::scan_step(5) === null, 'only one process advances the scan at a time');
    $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    $other->close();

    $before = Moderation::scan_state()['objects'];
    Moderation::work(1);
    rs_check(Moderation::scan_state()['objects'] > $before, 'queue work continues the scan in the background');

    for ($i = 0; $i < 200 && Moderation::scan_state()['status'] === 'running'; $i++) {
        Moderation::scan_step(1);
    }
    $state = Moderation::scan_state();
    rs_check($state['status'] === 'done' && (int) $state['objects'] === $total, 'the resumed scan queues every eligible object once');
    rs_check((int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE mode='report'") === $total, 'no object is queued twice across steps');
    rs_check(
        (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Store::table('audit') . " WHERE event='historical_scan_queued' AND detail LIKE %s", '%"objects":' . $total . '%')) === 1,
        'one audit entry records the finished scan',
    );

    // CLI and existing callers without a budget still finish in one call.
    delete_option('jyc_scan');
    $all = Moderation::start_scan($summary);
    rs_check($summary['done'] && $all === $total && $summary['existing'] === $total, 'an unbounded scan completes in one call and reuses existing tasks');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
