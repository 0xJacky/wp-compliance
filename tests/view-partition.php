<?php
// Every item is listed once, by its latest check, in exactly one review view; earlier checks
// and superseded, skipped and removed records are history, listed under 全部记录 only.
// Deleting content makes its checks history.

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
const VP_VIEWS = ['issues', 'resolved', 'clean', 'pending', 'errors'];

function vp_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** Task ids listed in a view. */
function vp_rows(string $view): array
{
    $_GET = ['page' => 'compliance', 'tab' => 'tasks', 'view' => $view, 'status' => 'all', 'tasks_per_page' => 200];
    ob_start();
    Admin::page();
    preg_match_all('/<tr data-row-id="(\d+)"/', ob_get_clean(), $m);
    return array_map('intval', $m[1]);
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = true;
    update_option('jyc_settings', $options, false);
    $wpdb->query("DELETE FROM $table");

    $post = wp_insert_post(['post_title' => '分类测试', 'post_status' => 'publish', 'post_content' => '正文']);
    $task = static function (string $state, array $result, ?int $comment = null) use ($post, $wpdb, $table): int {
        $comment ??= wp_insert_comment(['comment_post_ID' => $post, 'comment_author' => '读者', 'comment_content' => wp_generate_uuid4(), 'comment_approved' => 0]);
        $id = Moderation::enqueue('comment', $comment, 'report');
        $wpdb->update($table, ['state' => $state, 'result' => wp_json_encode($result)], ['id' => $id]);
        return $id;
    };
    $handled = ['action' => 'acknowledge', 'reason' => '已复核', 'resolved' => true];
    $current = [
        'clean' => $task('done', ['risk' => 'none']),
        'risky' => $task('done', ['risk' => 'high']),
        'handled clean' => $task('done', ['risk' => 'none', 'manual' => $handled]),
        'handled risky' => $task('done', ['risk' => 'high', 'manual' => $handled]),
        'handled failure' => $task('error', ['error' => '审核服务暂时不可用。', 'manual' => $handled]),
        'waiting' => $task('queued', []),
        'failure' => $task('error', ['error' => '审核服务暂时不可用。']),
    ];
    $held = wp_insert_post(['post_title' => '待审', 'post_status' => 'draft', 'post_content' => '正文']);
    $current['held clean post'] = Moderation::enqueue('post', $held, 'report');
    $wpdb->update($table, ['state' => 'done', 'result' => wp_json_encode(['risk' => 'none'])], ['id' => $current['held clean post']]);
    $wpdb->update($wpdb->posts, ['post_status' => 'pending'], ['ID' => $held]);
    clean_post_cache($held);
    $history = ['superseded' => $task('stale', ['risk' => 'unknown'])];

    // An item checked again after an edit: only its latest check is current.
    $edited = wp_insert_comment(['comment_post_ID' => $post, 'comment_author' => '读者', 'comment_content' => '修改前', 'comment_approved' => 0]);
    $history['earlier version'] = $task('done', ['risk' => 'high'], $edited);
    wp_update_comment(['comment_ID' => $edited, 'comment_content' => '修改后 ' . wp_generate_uuid4()]);
    $current['edited'] = Moderation::enqueue('comment', $edited, 'report');
    $wpdb->update($table, ['state' => 'done', 'result' => wp_json_encode(['risk' => 'none'])], ['id' => $current['edited']]);
    $wpdb->update($table, ['state' => 'done'], ['id' => $history['earlier version']]);

    $deleted = wp_insert_comment(['comment_post_ID' => $post, 'comment_author' => '读者', 'comment_content' => '将被删除', 'comment_approved' => 0]);
    $history['deleted'] = $task('done', ['risk' => 'high'], $deleted);
    wp_delete_comment($deleted, true);
    vp_check($wpdb->get_var($wpdb->prepare("SELECT state FROM $table WHERE id=%d", $history['deleted'])) === 'removed', 'deleting content marks its finished check as removed');

    $listed = [];
    foreach (VP_VIEWS as $view) {
        foreach (vp_rows($view) as $id) {
            $listed[$id][] = $view;
        }
    }
    foreach ($current as $name => $id) {
        vp_check(count($listed[$id] ?? []) === 1, "the $name check is listed in exactly one view (" . implode(',', $listed[$id] ?? []) . ')');
    }
    vp_check(($listed[$current['handled clean']] ?? []) === ['resolved'], 'a handled clean result is listed under 已处理 only');
    foreach ($history as $name => $id) {
        vp_check(!isset($listed[$id]), "the $name record is history, not in a review view");
    }
    $all = vp_rows('all');
    vp_check(!array_diff(array_merge(array_values($current), array_values($history)), $all), '全部记录 still lists every record');

    $states = $wpdb->get_col("SELECT DISTINCT state FROM $table");
    $known = ['queued', 'running', 'done', 'error', 'stale', 'removed', 'skipped'];
    vp_check(!array_diff($states, $known), 'every stored state has a status filter in 全部记录');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
