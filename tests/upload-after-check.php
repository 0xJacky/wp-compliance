<?php
// Uploads by people who may use the media library are stored first and checked afterwards; a risk
// is reported in the administration. Visitors without that permission are still checked first.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/index.php';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\{Admin, Moderation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];
$table = Store::table('tasks');
$made = [];

function ua_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function ua_image(string $marker = ''): string
{
    $file = wp_tempnam('jyc-upload');
    $im = imagecreatetruecolor(220, 220);
    imagepng($im, $file);
    imagedestroy($im);
    if ($marker !== '') {
        file_put_contents($file, $marker, FILE_APPEND);
    }
    return $file;
}

function ua_upload(string $marker, string $name): int
{
    global $made;
    $id = media_handle_sideload(['name' => $name, 'tmp_name' => ua_image($marker)], 0);
    if (is_wp_error($id)) {
        throw new RuntimeException('upload refused: ' . $id->get_error_message());
    }
    return $made[] = $id;
}

function ua_drain(): void
{
    for ($i = 0; $i < 20 && Moderation::work(5); $i++);
}

function ua_task(int $id): ?object
{
    return Moderation::current_task('attachment', $id);
}

function ua_notice(): string
{
    ob_start();
    Admin::global_notices();
    $html = ob_get_clean();
    return preg_match('~data-jyc-notice="attachments"><p>(.*?)</p>~u', $html, $m) ? $m[1] : '';
}

try {
    wp_set_current_user(1);
    ua_drain();
    $before = preg_match('~有 (\d+) 个~u', ua_notice(), $m) ? (int) $m[1] : 0;

    foreach (['JYC_BLOCK_IMAGE' => 'risky image', 'JYC_OCR_BLOCK' => 'risky text in image'] as $marker => $label) {
        $file = ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => ua_image($marker), 'error' => 0];
        ua_check(empty(apply_filters('wp_handle_upload_prefilter', $file)['error']), "$label is accepted from an administrator");
        wp_delete_file($file['tmp_name']);
    }

    $risky = ua_upload('JYC_BLOCK_IMAGE', 'risky.png');
    $task = ua_task($risky);
    ua_check($task && $task->state === 'queued', 'the stored upload is queued for its check');
    ua_drain();
    $task = ua_task($risky);
    ua_check($task->state === 'done' && json_decode($task->result)->risk !== 'none', 'the check afterwards finds the risk');
    ua_check(str_contains(ua_notice(), '有 ' . ($before + 1) . ' 个') && str_contains(ua_notice(), 'view=issues'), 'the administration says how many uploads need a decision, with a link');

    $clean = ua_upload('', 'clean.png');
    ua_drain();
    ua_check(json_decode(ua_task($clean)->result)->risk === 'none', 'a clean upload is checked too');
    ua_check(str_contains(ua_notice(), '有 ' . ($before + 1) . ' 个'), 'a clean upload is not reported');

    $titled = $made[] = wp_insert_attachment(['post_title' => 'JYC_BLOCK 标题', 'post_mime_type' => 'image/png']);
    ua_check(get_post($titled)->post_title === 'JYC_BLOCK 标题', 'a new upload keeps its own title');
    ua_drain();
    ua_check(json_decode(ua_task($titled)->result)->risk !== 'none', 'its title is checked afterwards');
    wp_update_post(['ID' => $clean, 'post_excerpt' => 'JYC_BLOCK 说明']);
    ua_check(get_post($clean)->post_excerpt === '', 'editing an existing attachment is still held');

    Moderation::dispose(ua_task($risky), 'acknowledge', '测试：人工确认');
    Moderation::dispose(ua_task($titled), 'acknowledge', '测试：人工确认');
    $after = preg_match('~有 (\d+) 个~u', ua_notice(), $m) ? (int) $m[1] : 0;
    ua_check($after === $before, 'the notice goes away once the uploads are handled');

    $reader = wp_insert_user(['user_login' => 'ua_reader_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    foreach ([0 => 'an anonymous visitor', $reader => 'a subscriber'] as $user => $label) {
        wp_set_current_user($user);
        $file = ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => ua_image('JYC_BLOCK_IMAGE'), 'error' => 0];
        ua_check(!empty(apply_filters('wp_handle_upload_prefilter', $file)['error']), "a risky image from $label is still refused");
        wp_delete_file($file['tmp_name']);
        ua_check(ua_notice() === '', "$label does not see the notice");
    }
} finally {
    wp_set_current_user(1);
    foreach ($made as $id) {
        wp_delete_attachment($id, true);
    }
    if (!empty($reader) && is_int($reader)) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($reader);
    }
}
echo wp_json_encode(['pass' => count($checks), 'checks' => $checks], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
