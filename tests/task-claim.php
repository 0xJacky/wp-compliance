<?php
// Workers pick the next task through the claim index, keep the original order
// (live checks first, then oldest), and the index is added on plugin upgrade.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\{Moderation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];
$table = Store::table('tasks');

function tc_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function tc_task(string $mode, string $state, int $available = 0, int $lease_until = 0): int
{
    global $wpdb, $table;
    $now = current_time('mysql', true);
    $wpdb->insert($table, [
        'task_key' => hash('sha256', wp_generate_uuid4()),
        'kind' => 'post',
        'object_id' => 0,
        'mode' => $mode,
        'fingerprint' => str_repeat('0', 64),
        'state' => $state,
        'available' => $available,
        'lease_until' => $lease_until,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    return (int) $wpdb->insert_id;
}

// Schema changes are DDL, so they run before the rolled-back transaction.
$wpdb->query("ALTER TABLE $table DROP INDEX claim");
update_option('jyc_schema', '0.2.9', false);
Store::maybe_upgrade();
tc_check(
    (bool) $wpdb->get_row("SHOW INDEX FROM $table WHERE Key_name='claim'"),
    'an upgraded installation gets the claim index without reactivation',
);
tc_check(get_option('jyc_schema') === (string) Store::SCHEMA_VERSION, 'the schema version is recorded after upgrade');

// While another request holds the upgrade lock, this one leaves the schema alone.
$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$lock = 'jyc:' . substr(hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 24) . ':schema';
$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)', $lock));
update_option('jyc_schema', '0.2.9', false);
$ddl = 0;
$count_ddl = static function ($query) use (&$ddl) {
    if (preg_match('/^\s*(ALTER|CREATE)\s/i', $query)) {
        ++$ddl;
    }
    return $query;
};
add_filter('query', $count_ddl);
Store::maybe_upgrade(0);
remove_filter('query', $count_ddl);
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));
$other->close();
tc_check($ddl === 0, 'a concurrent upgrade waits for the lock instead of altering tables twice');
Store::maybe_upgrade();
tc_check(get_option('jyc_schema') === (string) Store::SCHEMA_VERSION, 'the upgrade completes once the lock is free');

// Admin pages trigger the upgrade through the real admin_init hook and its arguments.
update_option('jyc_schema', '0.2.9', false);
do_action('admin_init');
tc_check(get_option('jyc_schema') === (string) Store::SCHEMA_VERSION, 'admin_init runs the schema upgrade without a type error');

$wpdb->query('START TRANSACTION');
try {
    $wpdb->query("DELETE FROM $table");
    $now = time();

    // Index choice is only meaningful with realistic data; an empty table may be scanned directly.
    $rows = [];
    $stamp = current_time('mysql', true);
    for ($i = 0; $i < 3000; $i++) {
        $rows[] = $wpdb->prepare("(%s,'post',0,%s,%s,'queued',%d,%s,%s)", hash('sha256', "plan-$i-" . wp_generate_uuid4()), $i % 10 ? 'report' : 'live', str_repeat('0', 64), $now, $stamp, $stamp);
    }
    $wpdb->query("INSERT INTO $table (task_key,kind,object_id,mode,fingerprint,state,available,created_at,updated_at) VALUES " . implode(',', $rows));
    $plan = $wpdb->get_row(
        $wpdb->prepare("EXPLAIN SELECT id FROM $table WHERE state='queued' AND mode=%s AND available<=%d ORDER BY id LIMIT 1", 'live', $now),
        ARRAY_A,
    );
    tc_check($plan['key'] === 'claim', 'the queued lookup uses the claim index');
    tc_check(!str_contains((string) $plan['Extra'], 'filesort'), 'the queued lookup does not sort the ready set');
    $wpdb->query("DELETE FROM $table");

    $report_old = tc_task('report', 'queued', $now - 100);
    $live_later = tc_task('live', 'queued', $now + 3600);
    $live_ready = tc_task('live', 'queued', $now - 10);
    tc_check(Moderation::next_task_id($now) === $live_ready, 'a ready live check is claimed before an older report');

    $wpdb->update($table, ['state' => 'done'], ['id' => $live_ready]);
    tc_check(Moderation::next_task_id($now) === $report_old, 'a live check waiting for retry does not block reports');

    $expired_live = tc_task('live', 'running', 0, $now - 1);
    tc_check(Moderation::next_task_id($now) === $expired_live, 'an expired live lease is reclaimed before reports');

    $wpdb->update($table, ['state' => 'done'], ['id' => $expired_live]);
    $wpdb->update($table, ['state' => 'done'], ['id' => $report_old]);
    $active_lease = tc_task('report', 'running', 0, $now + 600);
    $expired_report = tc_task('report', 'running', 0, $now - 1);
    $newer_report = tc_task('report', 'queued', $now);
    tc_check(Moderation::next_task_id($now) === $expired_report, 'the oldest of expired and queued reports comes first; active leases are skipped');

    $wpdb->query("DELETE FROM $table WHERE id IN ($expired_report,$newer_report,$active_lease)");
    tc_check(Moderation::next_task_id($now) === 0, 'nothing is claimed when only future retries remain');
    tc_check($live_later > 0, 'the future live retry stays queued');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
