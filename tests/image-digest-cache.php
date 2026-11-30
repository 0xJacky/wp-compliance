<?php
// Content fingerprints include each image's sha256. The digest is cached per file
// version so list screens do not re-read every image, but any file change is seen.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\{Images, Moderation};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];
$files = [];

function dc_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function dc_png(int $seed): string
{
    $image = imagecreatetruecolor(200 + $seed, 200);
    imagefilledrectangle($image, 0, 0, 20, 20, $seed * 1000);
    ob_start();
    imagepng($image);
    imagedestroy($image);
    return ob_get_clean();
}

/** Simulate a new request: drop the per-request memo. */
function dc_new_request(): void
{
    $memo = new ReflectionProperty(Images::class, 'digests');
    $memo->setAccessible(true);
    $memo->setValue(null, []);
    wp_cache_flush();
}

function dc_snapshot_digest(int $attachment): string
{
    return Moderation::snapshot('attachment', $attachment)['images'][0]['digest'];
}

$wpdb->query('START TRANSACTION');
try {
    $upload = wp_upload_bits('jyc-digest-' . wp_generate_uuid4() . '.png', null, dc_png(1));
    $file = $upload['file'];
    $files[] = $file;
    $attachment = wp_insert_attachment(['post_title' => '摘要缓存', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], $file);

    // Files written in the last two seconds are never cached; let this one settle.
    dc_check(dc_snapshot_digest($attachment) === hash_file('sha256', $file) && !get_post_meta($attachment, '_jyc_digest', true), 'a just-written file is hashed without caching');
    sleep(3);
    $first = dc_snapshot_digest($attachment);
    dc_check($first === hash_file('sha256', $file), 'the snapshot digest is the file sha256');
    $cached = get_post_meta($attachment, '_jyc_digest', true);
    dc_check(($cached['sha256'] ?? '') === $first && ($cached['file'] ?? '') === $file, 'the digest is stored on the attachment');

    // A later request trusts the stored digest while the file is unchanged.
    $marked = $cached;
    $marked['sha256'] = str_repeat('a', 64);
    update_post_meta($attachment, '_jyc_digest', $marked);
    dc_new_request();
    dc_check(dc_snapshot_digest($attachment) === str_repeat('a', 64), 'an unchanged file is not hashed again in a later request');

    // Plugin saves replace the file by rename: new inode, new digest.
    $temp = $file . '.tmp';
    file_put_contents($temp, dc_png(2));
    rename($temp, $file);
    sleep(3);
    dc_new_request();
    $replaced = dc_snapshot_digest($attachment);
    dc_check($replaced === hash_file('sha256', $file) && $replaced !== $first, 'a file replaced by rename is hashed again');

    // An in-place overwrite with different content is also seen, even in the same request.
    file_put_contents($file, dc_png(3));
    $overwritten = dc_snapshot_digest($attachment);
    dc_check($overwritten === hash_file('sha256', $file) && $overwritten !== $replaced, 'an in-place overwrite is hashed again within the same request');

    // Posts embedding the image use the same cached digest.
    $post = wp_insert_post(['post_title' => '摘要缓存文章', 'post_content' => '<img src="' . wp_get_attachment_url($attachment) . '">', 'post_status' => 'draft']);
    $images = Moderation::snapshot('post', $post)['images'];
    dc_check(($images[0]['digest'] ?? '') === hash_file('sha256', $file), 'post snapshots use the same file digest');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    foreach ($files as $path) {
        @unlink($path);
    }
}
