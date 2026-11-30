<?php
// Aliyun generalOcr answers an image without text with RiskLevel none, only nonLabel and no
// Ext. That is a complete, clean answer; other responses missing Ext are still incomplete.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

use Compliance\{Moderation, Provider, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];
$files = [];

function on_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** A PNG file; $marker is appended for the mock provider. */
function on_png(string $marker): string
{
    global $files;
    $image = imagecreatetruecolor(160, 120);
    imagefilledrectangle($image, 0, 0, 40, 40, random_int(0, 0xFFFFFF));
    $file = wp_tempnam('jyc-ocr');
    imagepng($image, $file);
    imagedestroy($image);
    file_put_contents($file, $marker, FILE_APPEND);
    $files[] = $file;
    return $file;
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    $clean = Provider::image_file(on_png('JYC_OCR_NONE'), 'ocr-none-' . wp_generate_uuid4());
    on_check($clean['risk'] === 'none' && $clean['ocr'] === '', 'an image without text passes with empty OCR text');

    $failed = false;
    try {
        Provider::image_file(on_png('JYC_OCR_TRUNCATED'), 'ocr-truncated-' . wp_generate_uuid4());
    } catch (RuntimeException $e) {
        $failed = str_contains($e->getMessage(), 'OCR 结果不完整');
    }
    on_check($failed, 'a response missing both Ext and the nonLabel result is still incomplete');

    $text = Provider::image_file(on_png('JYC_OCR_BLOCK'), 'ocr-text-' . wp_generate_uuid4());
    on_check($text['ocr'] === 'JYC_BLOCK', 'text found in an image is still returned for moderation');

    // End to end: an attachment without text completes its report instead of failing.
    $file = on_png('JYC_OCR_NONE');
    $upload = wp_upload_bits('jyc-ocr-none-' . wp_generate_uuid4() . '.png', null, file_get_contents($file));
    $files[] = $upload['file'];
    $attachment = wp_insert_attachment(['post_title' => '无文字图片', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], $upload['file']);
    $task = Moderation::enqueue('attachment', $attachment, 'report');
    for ($i = 0; $i < 6 && Moderation::work(3); $i++);
    $row = $wpdb->get_row($wpdb->prepare('SELECT state,result FROM ' . Store::table('tasks') . ' WHERE id=%d', $task));
    $result = json_decode($row->result, true);
    on_check($row->state === 'done' && ($result['risk'] ?? '') === 'none', 'an attachment without text completes with no risk');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    foreach ($files as $file) {
        @unlink($file);
    }
}
