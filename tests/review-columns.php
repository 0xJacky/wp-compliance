<?php
// The review lists filter on stored columns generated from the result JSON.
// They must match the original JSON expressions exactly and follow every write.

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

function rc_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function rc_task(?string $result, string $state = 'done'): int
{
    global $wpdb, $table;
    $now = current_time('mysql', true);
    $wpdb->insert($table, [
        'task_key' => hash('sha256', wp_generate_uuid4()),
        'kind' => 'post',
        'object_id' => 0,
        'mode' => 'report',
        'fingerprint' => str_repeat('0', 64),
        'state' => $state,
        'result' => $result,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    return (int) $wpdb->insert_id;
}

// The JSON expressions the review views used before the generated columns existed.
$action = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$.manual.action')),'')";
$flag = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$.manual.resolved')),'')";
$temporary = $wpdb->prepare("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$.manual.reason')),'')=%s", Moderation::TEMPORARY_HIDE_REASON);
$legacy_risk = "(CASE WHEN JSON_VALID(result) THEN COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$.risk')),'unknown') ELSE 'unknown' END)";
$legacy_resolved = "(CASE WHEN JSON_VALID(result) THEN ($action IN ('approve','acknowledge','hide','restore') AND ($flag='true' OR ($flag='' AND NOT ($action='hide' AND $temporary)))) ELSE FALSE END)";

Store::maybe_upgrade();
$wpdb->query('START TRANSACTION');
try {
    $wpdb->query("DELETE FROM $table");
    $manual = static fn(array $manual, string $risk = 'high') => wp_json_encode(['risk' => $risk, 'complete' => true, 'findings' => [], 'manual' => $manual]);
    $cases = [
        'no result' => null,
        'invalid json' => '{not json',
        'no risk key' => wp_json_encode(['complete' => true]),
        'risk none' => wp_json_encode(['risk' => 'none', 'complete' => true]),
        'risk high' => wp_json_encode(['risk' => 'high']),
        'risk json null' => '{"risk":null}',
        'acknowledged' => $manual(['action' => 'acknowledge', 'reason' => '已复核']),
        'approved resolved flag' => $manual(['action' => 'approve', 'resolved' => true]),
        'hide marked unresolved' => $manual(['action' => 'hide', 'resolved' => false]),
        'temporary hide' => $manual(['action' => 'hide', 'reason' => Moderation::TEMPORARY_HIDE_REASON]),
        'ordinary hide' => $manual(['action' => 'hide', 'reason' => '人工隐藏']),
        'restored' => $manual(['action' => 'restore']),
        'rename only' => $manual(['action' => 'rename', 'reason' => '改名']),
    ];
    $ids = [];
    foreach ($cases as $label => $result) {
        $ids[$label] = rc_task($result);
    }
    foreach ($ids as $label => $id) {
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT review_risk,review_resolved,$legacy_risk AS legacy_risk,$legacy_resolved AS legacy_resolved FROM $table WHERE id=%d", $id),
        );
        rc_check(
            $row->review_risk === $row->legacy_risk && (int) $row->review_resolved === (int) $row->legacy_resolved,
            "generated columns match the original expressions: $label",
        );
    }

    // Updates through JSON_SET (as manual review and worker checkpoints do) refresh the columns.
    $id = $ids['risk high'];
    $wpdb->query($wpdb->prepare("UPDATE $table SET result=JSON_SET(result,'$.manual',JSON_EXTRACT(%s,'$')) WHERE id=%d", wp_json_encode(['action' => 'acknowledge', 'resolved' => true]), $id));
    rc_check((int) $wpdb->get_var("SELECT review_resolved FROM $table WHERE id=$id") === 1, 'a recorded human review updates the resolved column');
    $wpdb->update($table, ['result' => wp_json_encode(['risk' => 'none', 'complete' => true])], ['id' => $id]);
    rc_check($wpdb->get_var("SELECT review_risk FROM $table WHERE id=$id") === 'none', 'a new machine result updates the risk column');

    // An unexpected provider risk value never makes the write fail.
    $long = rc_task(wp_json_encode(['risk' => str_repeat('very-long-risk-', 10)]));
    rc_check($long > 0 && strlen($wpdb->get_var("SELECT review_risk FROM $table WHERE id=$long")) === 32, 'an over-long risk value is truncated instead of rejecting the write');

    $plan = $wpdb->get_row("EXPLAIN SELECT COUNT(*) FROM $table WHERE state='done' AND review_risk<>'none' AND review_resolved=0", ARRAY_A);
    // Small fixture tables may be scanned directly; the index must at least be usable.
    rc_check(str_contains((string) $plan['possible_keys'], 'review_view'), 'the issues count can use the review_view index');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
