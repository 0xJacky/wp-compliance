<?php
// Images named in content are fetched only from public addresses, on every redirect hop, and
// are sized up from their headers before ImageMagick decodes them.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

use Compliance\{Moderation, Provider};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

$checks = [];
$files = [];

function fs_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function fs_error(callable $fn): string
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
}

function fs_png(): string
{
    $image = imagecreatetruecolor(40, 30);
    ob_start();
    imagepng($image);
    imagedestroy($image);
    return ob_get_clean();
}

/** A PNG whose header claims $width x $height, with no pixel data: decoding it would explode. */
function fs_claimed_png(int $width, int $height): string
{
    global $files;
    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress('')) . $chunk('IEND', '');
    $path = wp_tempnam('jyc-bomb') . '.png';
    file_put_contents($path, $png);
    return $files[] = $path;
}

// Fake responses for a few public IP literals; nothing here touches the network.
$routes = [
    'http://93.184.215.14/redirect-private.png' => ['302', 'http://127.0.0.1:8080/admin'],
    'http://93.184.215.14/redirect-mapped.png' => ['302', 'http://[::ffff:127.0.0.1]/x.png'],
    'http://93.184.215.14/redirect-metadata.png' => ['302', 'http://100.100.100.200/latest/meta-data/'],
    'http://93.184.215.14/redirect-public.png' => ['302', 'http://93.184.215.15/image.png'],
    'http://93.184.215.15/image.png' => ['200', ''],
];
$requested = [];
add_filter('pre_http_request', static function ($pre, $args, $url) use ($routes, &$requested) {
    $requested[] = $url;
    if (!isset($routes[$url])) {
        return $pre;
    }
    [$code, $location] = $routes[$url];
    if ($code === '200' && !empty($args['filename'])) {
        file_put_contents($args['filename'], fs_png());
    }
    return [
        'headers' => $location ? ['location' => $location] : ['content-type' => 'image/png'],
        'body' => '',
        'response' => ['code' => (int) $code, 'message' => ''],
        'cookies' => [],
        'filename' => $args['filename'] ?? null,
    ];
}, PHP_INT_MAX, 3);

$options = get_option('jyc_settings');
$saved = $options;
$options['enabled'] = true;
update_option('jyc_settings', $options, false);
try {
    $refused = '图片地址不是可访问的公网';
    foreach (['http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data/', 'http://100.100.100.200/latest/', 'http://[::ffff:127.0.0.1]/a.png', 'http://[fd00::1]/a.png'] as $url) {
        fs_check(str_contains(fs_error(fn () => Provider::image($url, 'ssrf-' . wp_generate_uuid4())), $refused), "an internal address is refused: $url");
    }
    foreach (['private', 'mapped', 'metadata'] as $target) {
        $requested = [];
        $message = fs_error(fn () => Provider::image("http://93.184.215.14/redirect-$target.png", 'ssrf-' . wp_generate_uuid4()));
        fs_check(str_contains($message, $refused) && count($requested) === 1, "a redirect to an internal address ($target) is refused before it is requested");
    }
    $result = Provider::image('http://93.184.215.14/redirect-public.png', 'ssrf-' . wp_generate_uuid4());
    fs_check(($result['risk'] ?? '') === 'none', 'a redirect between public addresses is followed');
    fs_check(!Moderation::retryable($refused), 'an internal address is not retried');

    // Decompression bombs are refused from the header, before any pixels are decoded.
    $unsupported = '图片格式／尺寸不支持自动审核';
    fs_check(str_contains(fs_error(fn () => Provider::image_file(fs_claimed_png(4000, 70000), 'bomb-' . wp_generate_uuid4())), $unsupported), 'a long image beyond the decode budget is refused');
    fs_check(str_contains(fs_error(fn () => Provider::image_file(fs_claimed_png(20000, 20000), 'bomb-' . wp_generate_uuid4())), $unsupported), 'an image too wide to slice is refused');
    $gif = new Imagick();
    for ($n = 0; $n < 1001; $n++) {
        $frame = new Imagick();
        $frame->newImage(2, 2, $n % 2 ? '#000000' : '#ffffff', 'gif');
        $gif->addImage($frame);
    }
    $many = wp_tempnam('jyc-frames') . '.gif';
    $gif->writeImages($many, true);
    $files[] = $many;
    fs_check(str_contains(fs_error(fn () => Provider::image_file($many, 'frames-' . wp_generate_uuid4())), $unsupported), 'an animation with too many frames is refused');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    update_option('jyc_settings', $saved, false);
    foreach ($files as $file) {
        @unlink($file);
    }
}
