<?php
// Images the image service cannot take as they are are checked in parts: long images as
// overlapping slices, HEIC as a converted JPEG, animated GIFs frame by frame (sampled when
// long). Other formats such as SVG still need a person. The local mock reads pure red pixels
// as a risky picture and pure blue pixels as risky text. Identical parts share one cached
// provider result, so coverage is asserted from the parts, not from provider calls.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

use Compliance\{Moderation, Presentation, Provider, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];
$files = [];

function ip_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** A file from an Imagick image; $marks are [color, x, y, w, h] blocks. */
function ip_file(int $width, int $height, string $format, array $marks = []): string
{
    global $files;
    $image = new Imagick();
    $image->newImage($width, $height, '#f4f4f4', $format);
    foreach ($marks as [$color, $x, $y, $w, $h]) {
        $draw = new ImagickDraw();
        $draw->setFillColor($color);
        $draw->rectangle($x, $y, $x + $w, $y + $h);
        $image->drawImage($draw);
    }
    $path = wp_tempnam('jyc-parts') . '.' . $format;
    $image->writeImage($format . ':' . $path);
    $image->clear();
    return $files[] = $path;
}

/** An animated GIF of $count frames; frames listed in $red carry a red block. */
function ip_gif(int $count, array $red): string
{
    global $files;
    $gif = new Imagick();
    for ($n = 0; $n < $count; $n++) {
        $frame = new Imagick();
        $frame->newImage(120, 80, $n % 2 ? '#dddddd' : '#eeeeee', 'gif');
        if (in_array($n, $red, true)) {
            $draw = new ImagickDraw();
            $draw->setFillColor('#ff0000');
            $draw->rectangle(10, 10, 60, 60);
            $frame->drawImage($draw);
        }
        $frame->setImageDelay(10);
        $gif->addImage($frame);
        $frame->clear();
    }
    $path = wp_tempnam('jyc-parts') . '.gif';
    $gif->writeImages($path, true);
    $gif->clear();
    return $files[] = $path;
}

function ip_calls(callable $fn): array
{
    @unlink('/tmp/jyc-mock-image-calls.log');
    $result = $fn();
    $log = array_filter(explode("\n", (string) @file_get_contents('/tmp/jyc-mock-image-calls.log')));
    return [$result, count(array_filter($log, static fn ($line) => str_starts_with($line, 'postImageCheck')))];
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    // An ordinary image is checked as it is.
    [$plain, $calls] = ip_calls(fn () => Provider::image_file(ip_file(800, 600, 'png'), 'plain-' . wp_generate_uuid4()));
    ip_check($calls === 1 && !isset($plain['parts']) && $plain['risk'] === 'none', 'an ordinary image is checked once, as it is');

    // A long screenshot: 20000 px high becomes six overlapping slices of at most 4096 px.
    $long = ip_file(300, 20000, 'jpeg', [['#ff0000', 20, 15500, 100, 100], ['#0000ff', 20, 9000, 100, 100]]);
    [$result] = ip_calls(fn () => Provider::image_file($long, 'long-' . wp_generate_uuid4()));
    ip_check($result['parts'] === ['kind' => 'slices', 'checked' => 6, 'total' => 6], 'a 20000 px image is checked as six slices');
    ip_check($result['risk'] === 'high', 'a risky picture in one slice makes the whole image risky');
    ip_check(!in_array('nonLabel', array_column($result['labels'], 'Label'), true), 'clean slices add no labels to the finding');
    ip_check(str_contains($result['ocr'], 'JYC_BLOCK'), 'text found in any slice is kept for the text check');
    [$clean] = ip_calls(fn () => Provider::image_file(ip_file(300, 20000, 'jpeg'), 'long-clean-' . wp_generate_uuid4()));
    ip_check($clean['risk'] === 'none' && ($clean['parts']['kind'] ?? '') === 'slices', 'a clean long image passes after every slice is checked');
    // A mark right on a boundary (3968-4096 overlap) is whole in one slice.
    [$edge] = ip_calls(fn () => Provider::image_file(ip_file(300, 20000, 'jpeg', [['#ff0000', 20, 4000, 60, 60]]), 'edge-' . wp_generate_uuid4()));
    ip_check($edge['risk'] === 'high', 'slices overlap, so a mark on a boundary is not lost');
    [$wide] = ip_calls(fn () => Provider::image_file(ip_file(20000, 300, 'png', [['#ff0000', 18000, 20, 100, 100]]), 'wide-' . wp_generate_uuid4()));
    ip_check(($wide['parts']['checked'] ?? 0) === 6 && $wide['risk'] === 'high', 'a very wide image is sliced across its width');

    // HEIC is converted to JPEG.
    [$heic] = ip_calls(fn () => Provider::image_file(ip_file(640, 480, 'heic', [['#ff0000', 100, 100, 200, 200]]), 'heic-' . wp_generate_uuid4()));
    ip_check($heic['parts'] === ['kind' => 'converted', 'from' => 'HEIC'] && $heic['risk'] === 'high', 'a HEIC photo is converted and checked');
    [$heic_clean] = ip_calls(fn () => Provider::image_file(ip_file(640, 480, 'heic'), 'heic-clean-' . wp_generate_uuid4()));
    ip_check($heic_clean['risk'] === 'none', 'a clean HEIC photo passes');

    // Animated GIFs: every frame when short, ten evenly spaced frames (first and last included) when long.
    [$short] = ip_calls(fn () => Provider::image_file(ip_gif(4, [2]), 'gif-' . wp_generate_uuid4()));
    ip_check($short['parts'] === ['kind' => 'gif', 'checked' => 4, 'total' => 4] && $short['risk'] === 'high', 'a short GIF is checked frame by frame and a risky middle frame is found');
    [$sampled] = ip_calls(fn () => Provider::image_file(ip_gif(25, [24]), 'gif-long-' . wp_generate_uuid4()));
    ip_check($sampled['parts'] === ['kind' => 'gif', 'checked' => 10, 'total' => 25] && $sampled['risk'] === 'high', 'a long GIF is sampled evenly, including its last frame');
    $parts = new ReflectionMethod(Provider::class, 'image_parts');
    $gif = ip_gif(12, []);
    $digests = static function () use ($parts, $gif): array {
        [$files] = $parts->invoke(null, $gif, getimagesize($gif));
        $hashes = array_map(static fn ($f) => hash_file('sha256', $f), $files);
        array_map('unlink', $files);
        return $hashes;
    };
    $first = $digests();
    sleep(1);
    ip_check($first === $digests() && count(array_unique($first)) === 2, 'frames are written without timestamps, so repeats hit the result cache');
    [$still] = ip_calls(fn () => Provider::image_file(ip_gif(1, []), 'gif-still-' . wp_generate_uuid4()));
    ip_check($still['risk'] === 'none' && $still['parts']['total'] === 1, 'a still GIF is checked too');

    // Formats without a safe decoder still need a person.
    $svg = wp_tempnam('jyc-parts') . '.svg';
    file_put_contents($svg, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
    $files[] = $svg;
    $message = '';
    try {
        Provider::image_file($svg, 'svg-' . wp_generate_uuid4());
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    ip_check(str_contains($message, '图片格式／尺寸不支持') && Moderation::retryable($message) === false, 'an SVG still needs manual handling, without retries');

    // End to end: an uploaded long image is checked and the report says how.
    $upload = wp_upload_bits('jyc-long-' . wp_generate_uuid4() . '.jpg', null, file_get_contents($long));
    $files[] = $upload['file'];
    $attachment = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => '长图测试', 'post_status' => 'inherit'], $upload['file']);
    $task = Moderation::enqueue('attachment', $attachment, 'report');
    for ($i = 0; $i < 6 && Moderation::work(5); $i++);
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Store::table('tasks') . ' WHERE id=%d', $task));
    $stored = json_decode($row->result, true);
    ip_check($row->state === 'done' && ($stored['coverage'][0]['kind'] ?? '') === 'slices', 'a long attachment completes its check');
    ip_check(str_contains(Presentation::result($row), '长图已分成 6 段检查'), 'the report says the long image was checked in six slices');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    foreach ($files as $file) {
        @unlink($file);
    }
    @unlink('/tmp/jyc-mock-image-calls.log');
}
