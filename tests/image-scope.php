<?php
// When one image in an article is flagged, review opens just that image. Older reports
// that did not record their image still list every image, and say why.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\{Images, Moderation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];
$files = [];
$table = Store::table('tasks');

function is_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function is_drain(): void
{
    for ($i = 0; $i < 10; $i++) {
        if (!Moderation::work(5)) {
            break;
        }
    }
}

/** An image attachment; $marker is appended to the file for the mock provider. */
function is_image(string $marker = ''): int
{
    global $files;
    $image = imagecreatetruecolor(240, 160);
    ob_start();
    imagepng($image);
    imagedestroy($image);
    $upload = wp_upload_bits('jyc-scope-' . wp_generate_uuid4() . '.png', null, ob_get_clean() . $marker);
    $files[] = $upload['file'];
    return wp_insert_attachment(['post_title' => '范围测试图片', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], $upload['file']);
}

/** Images::choices() for a task, with its scope. */
function is_choices(int $task_id, ?array &$entries = null): array
{
    $method = new ReflectionMethod(Images::class, 'choices');
    $method->setAccessible(true);
    $scope = null;
    $args = [$task_id, &$scope];
    $entries = $method->invokeArgs(null, $args);
    return [array_column($entries, 'id'), $scope];
}

function is_report(array $attachments): object
{
    global $wpdb, $table;
    $html = '';
    foreach ($attachments as $id) {
        $html .= '<p>正常正文。</p><img src="' . wp_get_attachment_url($id) . '">';
    }
    $post = wp_insert_post(['post_title' => '图片范围 ' . wp_generate_uuid4(), 'post_content' => $html, 'post_status' => 'draft']);
    $task = Moderation::enqueue('post', $post, 'report');
    is_drain();
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $task));
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    // Only the second image carries risky text.
    $images = [is_image(), is_image('JYC_OCR_BLOCK'), is_image()];
    $task = is_report($images);
    $result = json_decode($task->result, true);
    $ocr = array_values(array_filter($result['findings'], static fn($f) => ($f['field'] ?? '') === 'image_ocr'));
    is_check($task->state === 'done' && $ocr !== [], 'the report flags text in an image');
    is_check(($ocr[0]['url'] ?? '') === wp_get_attachment_url($images[1]), 'the text finding records which image it came from');

    [$ids, $scope] = is_choices((int) $task->id);
    is_check($ids === [$images[1]], 'review opens only the flagged image');
    is_check($scope === ['flagged' => 1, 'total' => 3], 'the scope says one of three images is flagged');

    // A vision finding on the third image adds it to the list.
    $images = [is_image(), is_image('JYC_OCR_BLOCK'), is_image('JYC_BLOCK_IMAGE')];
    $task = is_report($images);
    [$ids, $scope] = is_choices((int) $task->id, $entries);
    is_check($ids === [$images[1], $images[2]] && $scope === ['flagged' => 2, 'total' => 3], 'text and picture findings on different images list exactly those images');
    is_check($entries[0]['reasons'] && $entries[1]['reasons'] && $entries[0]['reasons'] !== $entries[1]['reasons'], 'each listed image says what was found in it');
    is_check(str_contains(Images::review_attributes($task), 'data-jyc-image-task'), 'a report with flagged images offers the image editor');

    // The flagged image is no longer in the content: list every image rather than none.
    $moved = json_decode($task->result, true);
    foreach ($moved['findings'] as &$finding) {
        if (isset($finding['url'])) {
            $finding['url'] = 'https://elsewhere.example.org/' . wp_generate_uuid4() . '.png';
        }
    }
    unset($finding);
    $wpdb->update($table, ['result' => wp_json_encode($moved)], ['id' => $task->id]);
    [$ids, $scope] = is_choices((int) $task->id);
    is_check(count($ids) === 3 && $scope === ['flagged' => null, 'total' => 3], 'flagged images that left the content fall back to every image');
    $wpdb->update($table, ['result' => $task->result], ['id' => $task->id]);

    // A clean report flags no image: nothing to open.
    $clean = is_report([is_image(), is_image()]);
    [$ids] = is_choices((int) $clean->id);
    is_check($ids === [] && Images::review_attributes($clean) === '', 'a report without image findings lists no images and offers no editor');

    // Reports written before image sources were recorded keep listing every image.
    $legacy = json_decode($task->result, true);
    foreach ($legacy['findings'] as &$finding) {
        if (($finding['field'] ?? '') === 'image_ocr') {
            unset($finding['url']);
        }
    }
    unset($finding);
    $wpdb->update($table, ['result' => wp_json_encode($legacy)], ['id' => $task->id]);
    [$ids, $scope] = is_choices((int) $task->id);
    is_check(count($ids) === 3 && $scope === ['flagged' => null, 'total' => 3], 'an older report without image sources lists every image');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    foreach ($files as $file) {
        @unlink($file);
    }
}
