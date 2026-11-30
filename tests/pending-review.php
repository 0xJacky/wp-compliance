<?php
// Pending and failed checks can be handled by a person from the same review dialog; a failed
// check can be retried on its own. Renaming still waits for a finished check.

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

function pr_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function pr_dialog(string $html, int $task): string
{
    return preg_match('~<dialog id="jyc-item-' . $task . '".*?</dialog>~s', $html, $m) ? $m[0] : '';
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = true; // Hold tasks in their prepared states while rendering.
    update_option('jyc_settings', $options, false);
    $wpdb->query("DELETE FROM $table");

    $post = wp_insert_post(['post_title' => '人工处理未完成检查', 'post_status' => 'publish', 'post_content' => '正文'], true);
    $comment = static function (string $text) use ($post): int {
        $id = wp_insert_comment(['comment_post_ID' => $post, 'comment_author' => '读者', 'comment_content' => $text . wp_generate_uuid4(), 'comment_approved' => 0]);
        return Moderation::enqueue('comment', $id, 'live');
    };
    $queued = $comment('等待检查的评论 ');
    $failed = $comment('检查失败的评论 ');
    $stopped = $comment('无法自动检查的评论 ');
    $wpdb->update($table, ['state' => 'error', 'tries' => 6, 'result' => wp_json_encode(['error' => '审核服务暂时不可用。', 'retry_stopped' => 'limit'])], ['id' => $failed]);
    $wpdb->update($table, ['state' => 'error', 'tries' => 1, 'result' => wp_json_encode(['error' => 'GIF 首版不自动放行，请人工复核或改为静态图片。', 'retry_stopped' => 'input'])], ['id' => $stopped]);

    $_GET = ['page' => 'compliance', 'tab' => 'tasks', 'view' => 'all', 'status' => 'all'];
    ob_start();
    Admin::page();
    $html = ob_get_clean();
    foreach (['queued' => $queued, 'failed' => $failed, 'stopped' => $stopped] as $name => $task) {
        pr_check(str_contains($html, 'data-jyc-open-item="jyc-item-' . $task . '"'), "a $name check has a handling button");
    }
    $pending_dialog = pr_dialog($html, $queued);
    pr_check(str_contains($pending_dialog, '检查尚未完成') && str_contains($pending_dialog, 'value="acknowledge"'), 'a pending check can be reviewed while it waits');
    pr_check(!str_contains($pending_dialog, 'value="rename"'), 'renaming is not offered before the check finishes');
    pr_check(str_contains(pr_dialog($html, $failed), 'value="retry"'), 'a failed check offers a retry');
    $stopped_dialog = pr_dialog($html, $stopped);
    pr_check(!str_contains($stopped_dialog, 'value="retry"') && str_contains($stopped_dialog, '请直接人工处理'), 'a check that cannot complete automatically asks for manual handling');

    $row = static fn(int $id) => $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $id));
    pr_check(Admin::review_allowed($row($queued), 'acknowledge') && Admin::review_allowed($row($failed), 'approve'), 'pending and failed checks accept review decisions');
    pr_check(!Admin::review_allowed($row($queued), 'rename') && !Admin::review_allowed($row($queued), 'retry'), 'pending checks cannot be renamed or retried');

    // A human decision on a pending check survives the machine result.
    Moderation::dispose($row($queued), 'acknowledge', '测试：人工先复核');
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);
    for ($i = 0; $i < 6 && Moderation::work(3); $i++);
    $done = $row($queued);
    $result = json_decode($done->result, true);
    pr_check($done->state === 'done' && ($result['manual']['action'] ?? '') === 'acknowledge' && (int) $done->review_resolved === 1, 'the human decision is kept after the machine check completes');

    // Once handled, a failed check is listed under 已处理 only.
    Moderation::dispose($row($stopped), 'acknowledge', '测试：人工处理失败检查');
    $listed = static function (string $view) use ($stopped): bool {
        $_GET = ['page' => 'compliance', 'tab' => 'tasks', 'view' => $view, 'status' => 'all'];
        ob_start();
        Admin::page();
        return str_contains(ob_get_clean(), 'data-jyc-open-item="jyc-item-' . $stopped . '"');
    };
    pr_check(!$listed('errors') && $listed('resolved'), 'a handled failed check leaves 检查失败 for 已处理');

    // A failed check is retried on its own, once.
    Moderation::retry_task($row($failed));
    $retried = $row($failed);
    pr_check(in_array($retried->state, ['queued', 'running', 'done'], true) && (int) $retried->tries === 0, 'a failed check is requeued with a fresh retry budget');
    $again = false;
    try {
        Moderation::retry_task($row($failed));
    } catch (RuntimeException $e) {
        $again = true;
    }
    pr_check($again, 'retrying a check that is no longer failed is refused');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
