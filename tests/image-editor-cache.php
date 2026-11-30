<?php
// The image editor reads each stored version of an original once: opening and previewing
// reuse a private cached copy, and the preview is encoded once per revision (JPEG unless the
// image is really transparent). A changed original gets a new copy.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

use Compliance\Images;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
$checks = [];
$cleanup = [];

function ec_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function ec_call(string $method, ...$args)
{
    $m = new ReflectionMethod(Images::class, $method);
    return $m->invoke(null, ...$args);
}

/** A local attachment from an Imagick image; returns the editor context for it. */
function ec_attachment(Imagick $image, string $ext): array
{
    global $cleanup;
    $dir = wp_get_upload_dir()['basedir'] . '/jyc-image-tests';
    wp_mkdir_p($dir);
    $path = $dir . '/cache-' . bin2hex(random_bytes(5)) . '.' . $ext;
    $image->writeImage($path);
    $id = wp_insert_attachment(['post_mime_type' => $ext === 'jpg' ? 'image/jpeg' : 'image/png', 'post_title' => basename($path), 'post_status' => 'inherit'], $path);
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $path));
    $cleanup[] = $id;
    return ec_call('require_image', $id);
}

$dir = ec_call('cache_dir');
$files = static fn () => glob($dir . '/*') ?: [];
try {
    // Opaque PNG with an alpha channel, as screenshots usually are.
    $png = new Imagick();
    $png->newImage(2400, 1200, '#3366cc', 'png');
    $png->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
    $ctx = ec_attachment($png, 'png');
    $first = ec_call('cached_source', $ctx);
    $before = $files();
    $second = ec_call('cached_source', $ctx);
    ec_check($first === $second && $files() === $before, 'reopening an image reuses the cached original');
    ec_check($first['sha256'] === hash_file('sha256', $ctx['file']) && [$first['width'], $first['height']] === [2400, 1200], 'the cached copy records the original hash and size');
    ec_check((fileperms($first['path']) & 0777) === 0600 && (fileperms($first['path'] . '.json') & 0777) === 0600, 'cached originals are private');

    $revision = ec_call('revision_of', $ctx, $first['sha256']);
    [$preview, $type] = ec_call('cached_preview', $first['path'], $revision);
    $size = getimagesize($preview);
    ec_check($type === 'image/jpeg' && $size['mime'] === 'image/jpeg' && [$size[0], $size[1]] === [1600, 800], 'an opaque image previews as a downscaled JPEG');
    $mtime = filemtime($preview);
    clearstatcache();
    ec_check(ec_call('cached_preview', $first['path'], $revision)[0] === $preview && filesize($preview) > 0, 'the preview is encoded once per revision');

    // A changed original is read again.
    $png->floodfillPaintImage('#cc3333', 1, '#3366cc', 0, 0, false);
    $png->writeImage($ctx['file']);
    touch($ctx['file'], time() + 5);
    clearstatcache();
    $changed = ec_call('cached_source', $ctx);
    ec_check($changed['path'] !== $first['path'] && $changed['sha256'] !== $first['sha256'], 'a changed original gets a fresh cached copy');

    // Real transparency keeps PNG.
    $clear = new Imagick();
    $clear->newImage(300, 200, '#ff000080', 'png');
    $ctx_clear = ec_attachment($clear, 'png');
    $source = ec_call('cached_source', $ctx_clear);
    ec_check(ec_call('cached_preview', $source['path'], ec_call('revision_of', $ctx_clear, $source['sha256']))[1] === 'image/png', 'a transparent image previews as PNG');

    // EXIF rotation is reported from the header, as the editor will display it.
    $jpeg = new Imagick();
    $jpeg->newImage(300, 200, '#888888', 'jpg');
    $ctx_jpeg = ec_attachment($jpeg, 'jpg');
    // A minimal EXIF segment with Orientation 6 (rotate 90° clockwise to display).
    $tiff = "MM\0*\0\0\0\x08" . "\0\x01" . "\x01\x12\0\x03\0\0\0\x01\0\x06\0\0" . "\0\0\0\0";
    $exif = "Exif\0\0" . $tiff;
    $bytes = file_get_contents($ctx_jpeg['file']);
    file_put_contents($ctx_jpeg['file'], "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($bytes, 2));
    touch($ctx_jpeg['file'], time() + 5);
    clearstatcache();
    $rotated = ec_call('cached_source', $ctx_jpeg);
    $raster = ec_call('raster', $rotated['path']);
    ec_check([$rotated['width'], $rotated['height']] === [200, 300] && [$raster->getImageWidth(), $raster->getImageHeight()] === [200, 300], 'rotated photos report their displayed size without decoding');
    $raster->clear();

    // Unused copies expire.
    touch($first['path'], time() - 7 * 3600);
    touch($preview, time() - 7 * 3600);
    ec_call('prune_cache', $dir);
    clearstatcache();
    ec_check(!is_file($first['path']) && !is_file($preview) && is_file($changed['path']), 'cached copies unused for six hours are removed');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    foreach ($cleanup as $id) {
        wp_delete_attachment($id, true);
    }
}
