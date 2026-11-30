<?php
// Article images served from the OSS static host (a CDN) are site uploads. Review reads them
// from the upload directory or OSS instead of downloading them through the CDN.

namespace OSS\WP {
    if (!class_exists(Config::class)) {
        class Config
        {
            public static $bucket = 'fixture';
            public static $accessKeyId = 'fixture-key';
            public static $accessKeySecret = 'fixture-secret';
            public static $endpoint = 'oss-cn-hangzhou.aliyuncs.com';
            public static $exclude = null;
            public static $disableUpload = false;
            public static $staticHost = 'https://cdn.example.test';
            public static $safeStaticHost = 'https://fixture.oss-cn-hangzhou.aliyuncs.com';
            public static $storePath = '/blog';
            public static $ossClient = null;
        }
    }
}

namespace OSS {
    if (!class_exists(OssClient::class)) {
        class OssClient
        {
            public const OSS_FILE_DOWNLOAD = 'fileDownload';
        }
    }
}

namespace {
    $_SERVER['HTTP_HOST'] = 'localhost:18082';
    $_SERVER['SERVER_NAME'] = 'localhost';
    require '/var/www/html/wp-load.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';

    use Compliance\{Images, Moderation, Store};
    use OSS\WP\Config;

    if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
        exit(1);
    }

    /** Serves objects from memory and records every read. */
    final class FakeOssClient
    {
        public array $objects = [];
        public array $reads = [];
        public function getObjectMeta($bucket, $key)
        {
            if (!isset($this->objects[$key])) {
                throw new RuntimeException('NoSuchKey');
            }
            return ['Content-Length' => (string) strlen($this->objects[$key])];
        }
        public function getObject($bucket, $key, $options)
        {
            $this->reads[] = $key;
            if (!isset($this->objects[$key])) {
                throw new RuntimeException('NoSuchKey');
            }
            file_put_contents($options[\OSS\OssClient::OSS_FILE_DOWNLOAD], $this->objects[$key]);
        }
    }

    wp_set_current_user(0);
    global $wpdb;
    $checks = [];
    $cleanup = [];

    function sc_check(bool $ok, string $label): void
    {
        global $checks;
        if (!$ok) {
            throw new RuntimeException($label);
        }
        $checks[] = $label;
    }

    function sc_png(): string
    {
        $image = imagecreatetruecolor(180, 120);
        imagefilledrectangle($image, 10, 10, 60, 60, random_int(0, 0xFFFFFF));
        ob_start();
        imagepng($image);
        imagedestroy($image);
        return ob_get_clean();
    }

    $client = new FakeOssClient();
    Config::$ossClient = $client;
    $cdn_requests = 0;
    add_filter('pre_http_request', static function ($pre, $args, $url) use (&$cdn_requests) {
        if (wp_parse_url($url, PHP_URL_HOST) === 'cdn.example.test') {
            ++$cdn_requests;
            return new WP_Error('http_request_failed', 'cURL error 28: SSL connection timeout');
        }
        return $pre;
    }, PHP_INT_MAX, 3);

    $wpdb->query('START TRANSACTION');
    try {
        $options = get_option('jyc_settings');
        $options['enabled'] = true;
        $options['queue_paused'] = false;
        update_option('jyc_settings', $options, false);

        // Only in OSS: read from the bucket, never through the CDN.
        $stamp = wp_generate_uuid4();
        $oss_only = "2024/12/jyc-oss-only-$stamp.png";
        $client->objects["blog/$oss_only"] = sc_png();
        $copy = Images::stored_copy("https://cdn.example.test/blog/$oss_only", $temporary);
        sc_check($copy !== null && $temporary && file_get_contents($copy) === $client->objects["blog/$oss_only"], 'an OSS-only upload is read from the bucket');
        @unlink($copy);
        sc_check($cdn_requests === 0, 'reading it makes no CDN request');

        // Kept locally as well: use the local file.
        $local = "2024/12/jyc-local-$stamp.png";
        $path = wp_get_upload_dir()['basedir'] . '/' . $local;
        wp_mkdir_p(dirname($path));
        file_put_contents($path, sc_png());
        $cleanup[] = $path;
        $reads = count($client->reads);
        $copy = Images::stored_copy("https://cdn.example.test/blog/$local", $temporary);
        sc_check($copy === $path && !$temporary && count($client->reads) === $reads, 'a locally kept upload is used directly');

        // End to end: an article with CDN images completes instead of failing to download.
        $post = wp_insert_post(['post_title' => 'CDN 图片 ' . $stamp, 'post_status' => 'draft', 'post_content' => "<img src=\"https://cdn.example.test/blog/$oss_only\"><img src=\"https://cdn.example.test/blog/$local\">"]);
        $task = Moderation::enqueue('post', $post, 'report');
        for ($i = 0; $i < 6 && Moderation::work(3); $i++);
        $row = $wpdb->get_row($wpdb->prepare('SELECT state,result FROM ' . Store::table('tasks') . ' WHERE id=%d', $task));
        $result = json_decode($row->result, true);
        sc_check($row->state === 'done' && ($result['images'] ?? 0) === 2, 'an article with CDN images completes its check');
        sc_check($cdn_requests === 0, 'the article check made no CDN request');

        // An object too large for review is not downloaded.
        $big = "2024/12/jyc-big-$stamp.png";
        $client->objects["blog/$big"] = str_repeat('x', 20971521);
        $reads = count($client->reads);
        sc_check(Images::stored_copy("https://cdn.example.test/blog/$big") === null && count($client->reads) === $reads, 'an object over 20 MB is not downloaded');

        // Not stored anywhere, or not a site upload: fall back to the URL as before.
        $copy = Images::stored_copy("https://cdn.example.test/blog/2024/12/missing-$stamp.png", $temporary);
        sc_check($copy === null, 'a missing stored object falls back to the URL');
        sc_check(Images::stored_copy('https://elsewhere.example.org/a.png') === null, 'a foreign image is not treated as a site upload');

        echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } finally {
        $wpdb->query('ROLLBACK');
        wp_cache_flush();
        foreach ($cleanup as $file) {
            @unlink($file);
        }
    }
}
