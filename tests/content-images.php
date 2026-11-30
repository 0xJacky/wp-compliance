<?php
// Images found in article content: code samples are not images, and a URL that answers with
// an HTML page instead of an image is reported as a dead link, without automatic retries.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

use Compliance\{Moderation, Provider};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];

function ci_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function ci_png(): string
{
    $image = imagecreatetruecolor(120, 80);
    ob_start();
    imagepng($image);
    imagedestroy($image);
    return ob_get_clean();
}

// Serve fake responses for two URLs on the site's own host.
$dead = home_url('/jyc-dead-image.png');
$octet = home_url('/jyc-octet-image.png');
add_filter('pre_http_request', static function ($pre, $args, $url) use ($dead, $octet) {
    if ($url !== $dead && $url !== $octet) {
        return $pre;
    }
    $html = $url === $dead;
    $body = $html ? '<!DOCTYPE html><html><body>Not Found</body></html>' : ci_png();
    if (!empty($args['filename'])) {
        file_put_contents($args['filename'], $body);
    }
    return [
        'headers' => ['content-type' => $html ? 'text/html' : 'application/octet-stream'],
        'body' => $body,
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [],
        'filename' => $args['filename'] ?? null,
    ];
}, PHP_INT_MAX, 3);

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    update_option('jyc_settings', $options, false);

    $content = '<pre><code>mainWindow.loadURL(process.env.WEBPACK_DEV_SERVER_URL);' .
        "\nloadURL('app://./index.html');\nget_avatar_url(\$id_or_email, 96);\nurl('x')</code></pre>" .
        '<div style="background:url(https://example.com/bg.png)">正文</div>';
    $post = wp_insert_post(['post_title' => '代码示例', 'post_content' => $content, 'post_status' => 'draft']);
    $urls = array_column(Moderation::snapshot('post', $post)['images'], 'url');
    ci_check($urls === ['https://example.com/bg.png'], 'code samples are not taken for images, CSS backgrounds still are');

    $message = '';
    try {
        Provider::image($dead, 'dead-' . wp_generate_uuid4());
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    ci_check(str_contains($message, '图片地址返回的不是图片'), 'an HTML page served for an image is reported as a dead link');
    ci_check(!Moderation::retryable($message), 'a dead link is not retried automatically');

    $result = Provider::image($octet, 'octet-' . wp_generate_uuid4());
    ci_check(($result['risk'] ?? '') === 'none', 'a real image sent as application/octet-stream is still checked');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
