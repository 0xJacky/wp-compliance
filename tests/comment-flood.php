<?php
// Phone-only accounts have no email. WordPress' flood check must still throttle
// each reader individually instead of putting all of them in one shared window.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require '/var/www/html/wp-load.php';

use Compliance\Store;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];

function cf_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** A subscriber registered by phone: no email, phone binding recorded. */
function cf_phone_reader(): int
{
    global $wpdb;
    $id = wp_insert_user([
        'user_login' => 'phone_' . bin2hex(random_bytes(10)),
        'user_pass' => wp_generate_password(40),
        'display_name' => '读者' . strtoupper(bin2hex(random_bytes(3))),
        'role' => 'subscriber',
    ]);
    $phone = '139' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $wpdb->insert(Store::table('phones'), [
        'user_id' => $id,
        'phone_hash' => Store::hash($phone),
        'phone_cipher' => Store::encrypt($phone),
        'last4' => substr($phone, -4),
        'verified_at' => current_time('mysql', true),
    ]);
    return $id;
}

function cf_comment(int $user_id, int $post_id, string $content)
{
    wp_set_current_user($user_id);
    return wp_new_comment(['comment_post_ID' => $post_id, 'comment_content' => $content], true);
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    update_option('jyc_settings', $options, false);
    $post_id = wp_insert_post(
        ['post_title' => '评论频控 ' . wp_generate_uuid4(), 'post_status' => 'publish', 'post_content' => '正文', 'comment_status' => 'open', 'post_author' => 1],
    );

    $first = cf_phone_reader();
    $second = cf_phone_reader();
    cf_check(get_userdata($first)->user_email === '' && get_userdata($second)->user_email === '', 'fixture readers have no email, like phone registrations');

    $comment = cf_comment($first, $post_id, '第一位读者的评论 ' . wp_generate_uuid4());
    cf_check(is_int($comment), 'the first phone reader can comment');

    $comment = cf_comment($second, $post_id, '第二位读者紧接着评论 ' . wp_generate_uuid4());
    cf_check(is_int($comment), 'another phone reader is not blocked by the first reader\'s comment');

    $again = cf_comment($second, $post_id, '同一位读者马上再评论 ' . wp_generate_uuid4());
    cf_check(
        is_wp_error($again) && $again->get_error_code() === 'comment_flood',
        'the same reader is still throttled by the 15-second flood check',
    );

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    wp_set_current_user(1);
}
