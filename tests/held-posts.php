<?php
// A post held for its check is never left 待审 once the check passed: missed releases are
// published by the heartbeat sweep. A post a person saved as 待审 is WordPress's own state;
// after a clean check it is an ordinary clean result. 等待结果 lists unfinished checks only.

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

function hp_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function hp_page(string $view, string $status = 'all'): string
{
    $_GET = ['page' => 'compliance', 'tab' => 'tasks', 'view' => $view, 'status' => $status];
    ob_start();
    Admin::page();
    return ob_get_clean();
}

function hp_listed(string $view, int $task): bool
{
    return str_contains(hp_page($view), 'data-jyc-open-item="jyc-item-' . $task . '"');
}

/** A pending post whose latest check finished with $risk; with a publication request if $held. */
function hp_post(string $risk, bool $held, string $state = 'done'): array
{
    global $wpdb, $table;
    $post = wp_insert_post(['post_title' => '待审 ' . wp_generate_uuid4(), 'post_status' => 'draft', 'post_content' => '正文']);
    $task = Moderation::enqueue('post', $post, 'live');
    $wpdb->update($table, ['state' => $state, 'result' => wp_json_encode(['risk' => $risk, 'findings' => []])], ['id' => $task]);
    // Set the status directly so no hooks run, as when a release was missed.
    $wpdb->update($wpdb->posts, ['post_status' => 'pending'], ['ID' => $post]);
    clean_post_cache($post);
    if ($held) {
        update_post_meta($post, '_jyc_publication_request', [
            'target' => 'publish',
            'fingerprint' => Moderation::fingerprint(Moderation::snapshot('post', $post)),
        ]);
    }
    return [$post, $task];
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = true;
    update_option('jyc_settings', $options, false);
    $wpdb->query("DELETE FROM $table");

    [$missed] = hp_post('none', true);
    [$risky] = hp_post('high', true);
    [$rechecking] = hp_post('none', true, 'queued');
    [$manual, $manual_task] = hp_post('none', false);

    hp_check(Moderation::release_passed() === 1, 'the sweep releases exactly one post');
    hp_check(get_post_status($missed) === 'publish' && !get_post_meta($missed, '_jyc_publication_request', true), 'a held post whose check passed is published and its request cleared');
    hp_check(get_post_status($risky) === 'pending', 'a held post with a risky result stays 待审');
    hp_check(get_post_status($rechecking) === 'pending', 'a held post whose check is still running waits for it');
    hp_check(get_post_status($manual) === 'pending', 'a post a person saved as 待审 is not published by the plugin');
    hp_check(Moderation::release_passed() === 0, 'the sweep is idempotent');

    hp_check(hp_listed('clean', $manual_task) && !hp_listed('pending', $manual_task), 'a clean 待审 post is an ordinary clean result, not 等待结果');
    $pending = hp_page('pending');
    hp_check(!str_contains($pending, '待你决定发布') && !str_contains($pending, 'status=done'), '等待结果 offers only 等待检查 and 正在检查');

    $options['enabled'] = false;
    update_option('jyc_settings', $options, false);
    [$off] = hp_post('none', true);
    hp_check(Moderation::release_passed() === 0 && get_post_status($off) === 'pending', 'nothing is released while the plugin is off');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
