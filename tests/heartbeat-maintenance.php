<?php
// The dispatcher heartbeat runs every few seconds. URL report normalization must only
// scan the task table when there is something to do, yet still pick up policy changes
// and results written by workers that loaded the old settings.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\{Store, UrlRules, Worker};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];
$table = Store::table('tasks');

function hm_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** SQL statements sent during one heartbeat. */
function hm_heartbeat(): array
{
    $queries = [];
    $log = static function ($query) use (&$queries) {
        $queries[] = $query;
        return $query;
    };
    add_filter('query', $log);
    Worker::cli_config(true);
    remove_filter('query', $log);
    return $queries;
}

/** Move the URL marker past its two-minute grace period. */
function hm_settle(): void
{
    $checked = get_option('jyc_url_rules_checked');
    $checked['since'] -= 121;
    update_option('jyc_url_rules_checked', $checked, false);
}

function hm_scans(array $queries, string $needle): int
{
    return count(array_filter($queries, static fn($query) => str_starts_with(ltrim($query), 'SELECT') && str_contains($query, $needle)));
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    $options['url_allowlist'] = '';
    update_option('jyc_settings', $options, false);
    $wpdb->query("DELETE FROM $table");
    delete_option('jyc_url_rules_checked');

    // A completed report whose URL finding the allowlist can later exclude.
    $now = current_time('mysql', true);
    $finding = ['field' => 'content', 'risk' => 'medium', 'labels' => [['label' => 'pt_to_sites', 'words' => 'example.org']], 'source_urls' => ['https://example.org/page']];
    $wpdb->insert($table, [
        'task_key' => hash('sha256', wp_generate_uuid4()),
        'kind' => 'post',
        'object_id' => 0,
        'mode' => 'report',
        'fingerprint' => str_repeat('0', 64),
        'state' => 'done',
        'result' => wp_json_encode(['risk' => 'medium', 'complete' => true, 'findings' => [$finding], 'chunks' => 1]),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $report = (int) $wpdb->insert_id;

    $first = hm_heartbeat();
    hm_check(hm_scans($first, 'url_allowlist.policy') === 1, 'the first heartbeat checks reports against the current URL policy');
    hm_check(hm_scans($first, 'REGEXP') === 1, 'the heartbeat checks legacy website-field reports');

    // Within two minutes of a policy being reached, heartbeats keep checking for in-flight workers.
    hm_check(hm_scans(hm_heartbeat(), 'url_allowlist.policy') === 1, 'a just-reached policy is still checked during its grace period');
    hm_settle();
    $idle = hm_heartbeat();
    hm_check(hm_scans($idle, 'url_allowlist.policy') === 0, 'a settled, unchanged URL policy is not rescanned');
    hm_check(hm_scans($idle, 'REGEXP') === 1, 'legacy website-field correction still runs on every heartbeat');

    // An allowlist change takes effect on the very next heartbeat.
    $options['url_allowlist'] = 'example.org';
    update_option('jyc_settings', $options, false);
    hm_check(UrlRules::status()['pending'] === 1, 'an allowlist change leaves the report pending');
    $after_change = hm_heartbeat();
    hm_check(hm_scans($after_change, 'url_allowlist.policy') === 1, 'a policy change is picked up on the next heartbeat');
    $result = json_decode($wpdb->get_var($wpdb->prepare("SELECT result FROM $table WHERE id=%d", $report)), true);
    hm_check(UrlRules::status()['pending'] === 0 && $result['risk'] === 'none', 'the pending report is reclassified by that heartbeat');

    // A worker that loaded the old settings finishes its batch after the change.
    $wpdb->update($table, ['result' => wp_json_encode(['risk' => 'medium', 'complete' => true, 'findings' => [$finding], 'chunks' => 1])], ['id' => $report]);
    hm_heartbeat();
    $result = json_decode($wpdb->get_var($wpdb->prepare("SELECT result FROM $table WHERE id=%d", $report)), true);
    hm_check($result['risk'] === 'none', 'a stale result from an in-flight worker is corrected during the grace period');

    // Reports moved to another policy by the cron path, then the rules are reverted:
    // the heartbeat must not trust the marker it recorded for the original policy.
    hm_settle();
    $options['url_allowlist'] = 'other.example';
    update_option('jyc_settings', $options, false);
    UrlRules::normalize();
    $options['url_allowlist'] = 'example.org';
    update_option('jyc_settings', $options, false);
    hm_check(hm_scans(hm_heartbeat(), 'url_allowlist.policy') === 1, 'reverting rules after a cron reclassification is picked up');

    // The ten-minute safety pass still runs for a settled policy.
    hm_settle();
    hm_check(hm_scans(hm_heartbeat(), 'url_allowlist.policy') === 0, 'the reclassified policy is remembered once settled');
    $checked = get_option('jyc_url_rules_checked');
    $checked['at'] -= 601;
    update_option('jyc_url_rules_checked', $checked, false);
    hm_check(hm_scans(hm_heartbeat(), 'url_allowlist.policy') === 1, 'a settled policy is re-verified after ten minutes');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
