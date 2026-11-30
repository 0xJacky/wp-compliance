<?php
// Changing only the featured image of a published post must hold it for review
// and republish it automatically once the new version passes.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\Moderation;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];
$files = [];

function fi_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function fi_drain(): void
{
    for ($i = 0; $i < 8; $i++) {
        if (!Moderation::work(3)) {
            break;
        }
    }
}

function fi_image(): int
{
    global $files;
    $image = imagecreatetruecolor(220, 220);
    ob_start();
    imagepng($image);
    $png = ob_get_clean();
    imagedestroy($image);
    $upload = wp_upload_bits('jyc-featured-' . wp_generate_uuid4() . '.png', null, $png);
    if (!empty($upload['error'])) {
        throw new RuntimeException($upload['error']);
    }
    $files[] = $upload['file'];
    $id = wp_insert_attachment(
        ['post_title' => '正常特色图片', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'],
        $upload['file'],
    );
    fi_drain();
    return $id;
}

function fi_published_post(): int
{
    $id = wp_insert_post(
        [
            'post_title' => '特色图片重审 ' . wp_generate_uuid4(),
            'post_content' => '正常测试正文。',
            'post_status' => 'publish',
            'post_author' => 1,
        ],
        true,
    );
    fi_drain();
    if (get_post_status($id) !== 'publish') {
        throw new RuntimeException('fixture post did not publish');
    }
    return $id;
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = false;
    update_option('jyc_settings', $options, false);

    // Direct API call, as used by themes, importers and other plugins.
    $post_id = fi_published_post();
    set_post_thumbnail($post_id, fi_image());
    fi_check(get_post_status($post_id) === 'pending', 'changing the featured image holds a published post for review');
    $request = get_post_meta($post_id, '_jyc_publication_request', true);
    fi_check(
        ($request['target'] ?? '') === 'publish',
        'the held post keeps its publish intent',
    );
    fi_check(
        ($request['fingerprint'] ?? '') === Moderation::fingerprint(Moderation::snapshot('post', $post_id)),
        'the publish intent matches the version with the new featured image',
    );
    fi_drain();
    fi_check(get_post_status($post_id) === 'publish', 'a clean review republishes the post automatically');
    fi_check(!get_post_meta($post_id, '_jyc_publication_request', true), 'republishing clears the publish intent');

    // Block editor: only featured_media changes, and the REST controller fires
    // wp_after_insert_post once more after saving the featured image.
    $post_id = fi_published_post();
    rest_get_server();
    $request = new WP_REST_Request('POST', '/wp/v2/posts/' . $post_id);
    $request->set_body_params(['featured_media' => fi_image()]);
    $reply = rest_do_request($request);
    fi_check($reply->get_status() === 200, 'block-editor featured image update succeeds');
    fi_check(get_post_status($post_id) === 'pending', 'block-editor featured image change is held for review');
    fi_check(
        (get_post_meta($post_id, '_jyc_publication_request', true)['target'] ?? '') === 'publish',
        'the trailing REST after-insert hook does not discard the publish intent',
    );
    fi_drain();
    fi_check(get_post_status($post_id) === 'publish', 'block-editor featured image change republishes after review');

    // A new post held for its first check gets its featured image in a second write, as
    // `wp post create` followed by `wp media import --featured_image` does.
    $image_id = fi_image();
    $post_id = wp_insert_post(
        [
            'post_title' => '分步写入 ' . wp_generate_uuid4(),
            'post_content' => '正常测试正文。',
            'post_status' => 'publish',
            'post_author' => 1,
        ],
        true,
    );
    fi_check(get_post_status($post_id) === 'pending', 'a new post is held for its first check');
    set_post_thumbnail($post_id, $image_id);
    fi_check(
        (get_post_meta($post_id, '_jyc_publication_request', true)['target'] ?? '') === 'publish',
        'a featured image added while held keeps the publish intent',
    );
    fi_drain();
    fi_check(get_post_status($post_id) === 'publish', 'a held post whose featured image was added later is published after review');
    fi_check(!get_post_meta($post_id, '_jyc_publication_request', true), 'publishing it clears the publish intent');

    // The same change when the worker was not running: the heartbeat sweep publishes it.
    $image_id = fi_image();
    $post_id = wp_insert_post(
        [
            'post_title' => '分步写入补发 ' . wp_generate_uuid4(),
            'post_content' => '正常测试正文。',
            'post_status' => 'publish',
            'post_author' => 1,
        ],
        true,
    );
    set_post_thumbnail($post_id, $image_id);
    $options['enabled'] = false;
    update_option('jyc_settings', $options, false);
    fi_drain();
    $options['enabled'] = true;
    update_option('jyc_settings', $options, false);
    fi_check(get_post_status($post_id) === 'pending', 'a check finished while the plugin was off does not publish');
    Moderation::release_passed();
    fi_check(get_post_status($post_id) === 'publish', 'the sweep publishes the post whose current version passed');

    // An explicit save back to draft still cancels automatic publication.
    $post_id = fi_published_post();
    set_post_thumbnail($post_id, fi_image());
    wp_update_post(['ID' => $post_id, 'post_status' => 'draft']);
    fi_drain();
    fi_check(
        get_post_status($post_id) === 'draft' && !get_post_meta($post_id, '_jyc_publication_request', true),
        'saving back to draft cancels the automatic republication',
    );

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    foreach ($files as $file) {
        @unlink($file);
    }
}
