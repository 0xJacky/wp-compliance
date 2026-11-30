<?php
// Profile changes that fail review are never reverted silently: profile screens
// refuse the save with an error, and other save paths leave the owner a notice.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-admin/profile.php';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\Admin;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];

function ph_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** Submit the profile form for a user, as wp-admin/profile.php does. */
function ph_submit_profile(int $user_id, array $changes)
{
    $user = get_userdata($user_id);
    $_POST = $changes + [
        'email' => $user->user_email,
        'nickname' => $user->nickname,
        'display_name' => $user->display_name,
        'description' => $user->description,
        'url' => $user->user_url,
    ];
    $result = edit_user($user_id);
    $_POST = [];
    clean_user_cache($user_id);
    return $result;
}

function ph_rendered_notices(): string
{
    ob_start();
    Admin::global_notices();
    return ob_get_clean();
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    update_option('jyc_settings', $options, false);

    $reader = wp_insert_user([
        'user_login' => 'jyc_profile_' . wp_generate_password(8, false),
        'user_email' => 'profile-' . wp_generate_password(8, false) . '@example.test',
        'user_pass' => wp_generate_password(24),
        'display_name' => '原来的显示名',
        'nickname' => '原来的昵称',
        'description' => '原来的简介',
        'role' => 'subscriber',
    ]);
    ph_check(is_int($reader), 'fixture subscriber is created');
    wp_set_current_user($reader);

    // Profile screen: a flagged nickname is refused with a visible error.
    $result = ph_submit_profile($reader, ['nickname' => 'JYC_BLOCK 风险昵称']);
    ph_check(is_wp_error($result) && $result->get_error_code() === 'jyc_profile_review', 'profile screen shows an error for a flagged nickname');
    ph_check(str_contains($result->get_error_message(), '未保存'), 'the error says the change was not saved');
    ph_check(get_userdata($reader)->nickname === '原来的昵称', 'the flagged nickname is not saved');

    // Profile screen: a failed check is reported as unavailable, not as a risk.
    $result = ph_submit_profile($reader, ['description' => 'JYC_ERROR 检查失败']);
    ph_check(is_wp_error($result) && $result->get_error_code() === 'jyc_profile_unavailable', 'profile screen reports an unavailable check');
    ph_check(get_userdata($reader)->description === '原来的简介', 'the unchecked description is not saved');

    // Profile screen: a clean change saves normally.
    $provider_calls = 0;
    $count_calls = static function ($pre, $args, $url) use (&$provider_calls) {
        if (str_contains($url, 'green-cip')) {
            ++$provider_calls;
        }
        return $pre;
    };
    add_filter('pre_http_request', $count_calls, 1, 3);
    $result = ph_submit_profile($reader, ['nickname' => '新的正常昵称', 'display_name' => '新的正常昵称']);
    remove_filter('pre_http_request', $count_calls, 1);
    ph_check(!is_wp_error($result), 'a clean profile change saves without errors');
    ph_check($provider_calls === 2, 'each changed field is checked once, not again by the save hooks');
    ph_check(get_userdata($reader)->nickname === '新的正常昵称', 'the clean nickname is saved');
    ph_check(get_userdata($reader)->display_name === '新的正常昵称', 'the clean display name is saved');
    ph_check(ph_rendered_notices() === '' || !str_contains(ph_rendered_notices(), 'profile-held'), 'a clean save leaves no held notice');

    // Other save paths (REST, plugins): the change is still held, and the owner is told.
    wp_update_user(['ID' => $reader, 'nickname' => 'JYC_BLOCK 接口修改']);
    clean_user_cache($reader);
    ph_check(get_userdata($reader)->nickname === '新的正常昵称', 'a flagged programmatic change is still held');
    $html = ph_rendered_notices();
    ph_check(str_contains($html, 'data-jyc-notice="profile-held"') && str_contains($html, '未保存'), 'the subscriber sees a notice on the next admin page');
    ph_check(!str_contains(ph_rendered_notices(), 'profile-held'), 'the notice is shown once');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    wp_set_current_user(1);
}
