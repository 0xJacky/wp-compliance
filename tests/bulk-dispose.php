<?php
// Bulk review decisions process each selected report independently and report
// partial results instead of aborting halfway with a misleading error.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\{Admin, Moderation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];

function bd_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function bd_drain(): void
{
    for ($i = 0; $i < 8; $i++) {
        if (!Moderation::work(3)) {
            break;
        }
    }
}

/** A published-but-flagged comment with a completed report. */
function bd_flagged_comment(int $post_id): array
{
    $comment = wp_insert_comment([
        'comment_post_ID' => $post_id,
        'comment_author' => '批量测试读者',
        'comment_content' => 'JYC_REVIEW 需要复核的评论 ' . wp_generate_uuid4(),
        'comment_approved' => 0,
    ]);
    Moderation::enqueue('comment', $comment, 'live');
    bd_drain();
    wp_set_comment_status($comment, 'approve');
    $task = Moderation::current_task('comment', $comment);
    if (!$task || $task->state !== 'done') {
        throw new RuntimeException('fixture comment was not checked');
    }
    return [$comment, (int) $task->id];
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    $post_id = wp_insert_post(
        ['post_title' => '批量处置 ' . wp_generate_uuid4(), 'post_content' => '正常正文。', 'post_status' => 'publish', 'post_author' => 1],
        true,
    );
    bd_drain();

    // All selected reports are ready: every one is processed.
    [$first, $first_task] = bd_flagged_comment($post_id);
    [$second, $second_task] = bd_flagged_comment($post_id);
    [$message, $type] = Admin::dispose_selected([$first_task, $second_task], 'hide', '测试：批量隐藏');
    bd_check($type === 'success' && str_contains($message, '2 条'), 'a fully successful batch reports every processed item');
    bd_check(
        (string) get_comment($first)->comment_approved === '0' && (string) get_comment($second)->comment_approved === '0',
        'a fully successful batch hides every selected comment',
    );

    // One selected report went back to the queue after the page was rendered.
    [$ready, $ready_task] = bd_flagged_comment($post_id);
    [$requeued, $requeued_task] = bd_flagged_comment($post_id);
    [$later, $later_task] = bd_flagged_comment($post_id);
    $wpdb->update(Store::table('tasks'), ['state' => 'queued'], ['id' => $requeued_task]);
    [$message, $type] = Admin::dispose_selected([$ready_task, $requeued_task, $later_task], 'hide', '测试：部分可处理');
    bd_check($type === 'warning', 'a partially successful batch is reported as a warning, not an error');
    bd_check(
        str_contains($message, '已处理 2 条') && str_contains($message, '1 条未处理'),
        'a partially successful batch states how many items changed and how many did not',
    );
    bd_check(str_contains($message, '还没有完成检查'), 'the skipped item is named with its reason');
    bd_check(!str_contains($message, '。；') && !str_contains($message, '。。'), 'joined reasons have no doubled punctuation');
    bd_check(
        (string) get_comment($ready)->comment_approved === '0' && (string) get_comment($later)->comment_approved === '0',
        'items before and after the skipped one are still processed',
    );
    bd_check((string) get_comment($requeued)->comment_approved === '1', 'the skipped item is left unchanged');

    // Nothing in the selection can be processed.
    [$message, $type] = Admin::dispose_selected([$requeued_task], 'hide', '');
    bd_check($type === 'error' && str_contains($message, '均未处理'), 'a batch where nothing changed is reported as an error');

    // Invalid input is rejected before any item changes.
    $rejected = false;
    try {
        Admin::dispose_selected([$ready_task], 'rename', '');
    } catch (RuntimeException $e) {
        $rejected = true;
    }
    bd_check($rejected, 'an unsupported bulk decision is rejected before processing');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
