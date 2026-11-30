<?php
// The block editor shows how a held post's check is going and learns when it was published,
// so nobody has to reload the page to find out.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/post.php';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\Moderation;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];

function ep_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function ep_drain(): void
{
    for ($i = 0; $i < 8; $i++) {
        if (!Moderation::work(3)) {
            break;
        }
    }
}

function ep_post(string $content, string $status = 'publish'): int
{
    return wp_insert_post(
        ['post_title' => '编辑器状态 ' . wp_generate_uuid4(), 'post_content' => $content, 'post_status' => $status, 'post_author' => 1],
        true,
    );
}

/** The endpoint's JSON for a post, as the editor script receives it. */
function ep_ajax(int $id, ?string $nonce = null): array
{
    $_POST = $_REQUEST = ['action' => 'jyc_publication_state', 'post' => (string) $id, '_wpnonce' => $nonce ?? wp_create_nonce('jyc_publication_state')];
    add_filter('wp_doing_ajax', '__return_true');
    $die = static fn() => static function () {
        throw new RuntimeException('json-sent');
    };
    add_filter('wp_die_ajax_handler', $die);
    ob_start();
    try {
        do_action('wp_ajax_jyc_publication_state');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'json-sent') {
            throw $e;
        }
    } finally {
        $out = ob_get_clean();
        remove_filter('wp_die_ajax_handler', $die);
        remove_filter('wp_doing_ajax', '__return_true');
    }
    return json_decode($out, true) ?: ['raw' => $out];
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    $clean = ep_post('正常测试正文。');
    $state = Moderation::publication_state($clean);
    ep_check($state['state'] === 'checking' && str_contains($state['message'], '通过后自动发布'), 'a held post reports that it is being checked');
    ep_drain();
    $state = Moderation::publication_state($clean);
    ep_check($state['state'] === 'published' && $state['link'] === get_permalink($clean), 'a clean check reports the post published, with its link');

    $risky = ep_post('JYC_BLOCK 风险正文。');
    ep_drain();
    $state = Moderation::publication_state($risky);
    ep_check($state['state'] === 'review' && str_contains($state['message'], '保持待审'), 'a risky check reports that the post stays 待审');

    $failed = ep_post('JYC_ERROR');
    ep_drain();
    ep_check(in_array(Moderation::publication_state($failed)['state'], ['checking', 'failed'], true), 'a failed check is retried or reported, never shown as published');

    $manual = ep_post('人工待审稿。', 'pending');
    ep_check(Moderation::publication_state($manual)['state'] === 'none', 'a post saved as 待审 by a person has nothing to report');

    $options['queue_paused'] = true;
    update_option('jyc_settings', $options, false);
    $paused = ep_post('暂停时发布。');
    ep_check(str_contains(Moderation::publication_state($paused)['message'], '已暂停'), 'a paused queue is said so');
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    $reply = ep_ajax($clean);
    ep_check(($reply['success'] ?? false) && ($reply['data']['state'] ?? '') === 'published', 'the editor endpoint returns the state');
    $reply = ep_ajax($clean, 'bad');
    ep_check(($reply['success'] ?? true) === false, 'the editor endpoint needs its nonce');
    $subscriber = wp_insert_user(['user_login' => 'ep_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    wp_set_current_user($subscriber);
    $reply = ep_ajax($clean);
    ep_check(($reply['success'] ?? true) === false, 'someone who cannot edit the post gets nothing');
    wp_set_current_user(1);

    set_current_screen('post');
    $screen = get_current_screen();
    $screen->post_type = 'post';
    do_action('enqueue_block_editor_assets');
    ep_check(wp_script_is('jyc-editor', 'enqueued'), 'the block editor loads the publication script');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    wp_set_current_user(1);
}
