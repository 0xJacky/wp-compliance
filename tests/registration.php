<?php
// New accounts: public names are checked right away and registration is rate limited per
// client IP and for the whole site. Signing in to an existing account is not limited.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 254);
require '/var/www/html/wp-load.php';

use Compliance\{Phone, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];
$tasks = Store::table('tasks');

function rg_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** Sign up or sign in with a phone number through the REST endpoints, as a guest. */
function rg_phone(string $phone): WP_REST_Response
{
    wp_set_current_user(0);
    $_COOKIE['jyc_session'] = bin2hex(random_bytes(32));
    $csrf = Phone::session()->get_data()['csrf'];
    $call = static function (string $path, array $params) use ($csrf) {
        $request = new WP_REST_Request('POST', '/compliance/v1/phone/' . $path);
        $request->set_header('origin', 'http://localhost:18082');
        $request->set_header('x-jyc-csrf', $csrf);
        $request->set_body_params($params);
        return rest_do_request($request);
    };
    $sent = $call('send', ['phone' => $phone, 'consent' => true]);
    return $call('verify', ['challenge' => $sent->get_data()['challenge'] ?? '', 'code' => '654321']);
}

function rg_phone_number(): string
{
    return '137' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    update_option('jyc_settings', $options, false);
    rest_get_server();

    // Phone sign-up: three new accounts per IP per hour, then a clear refusal.
    $phones = [rg_phone_number(), rg_phone_number(), rg_phone_number()];
    $users = [];
    foreach ($phones as $phone) {
        $reply = rg_phone($phone);
        $users[] = get_current_user_id();
        rg_check($reply->get_status() === 200 && get_current_user_id() > 0, 'a new phone number creates an account');
    }
    $task = $wpdb->get_row($wpdb->prepare("SELECT mode,state FROM $tasks WHERE kind='profile' AND object_id=%d ORDER BY id DESC LIMIT 1", $users[0]));
    rg_check($task && $task->mode === 'live', 'a new account is queued for an immediate profile check');

    $reply = rg_phone(rg_phone_number());
    rg_check($reply->get_status() === 429 && $reply->get_data()['code'] === 'jyc_register_rate', 'a fourth new account from the same IP within an hour is refused');
    rg_check(get_current_user_id() === 0, 'the refused sign-up is not logged in');

    // Existing accounts still sign in from the same IP (after the 60-second SMS cooldown).
    $wpdb->delete(Store::table('limits'), ['bucket' => Store::hash('sms-cooldown:' . Store::hash($phones[0]))]);
    $reply = rg_phone($phones[0]);
    rg_check($reply->get_status() === 200 && get_current_user_id() === $users[0], 'an existing account can still sign in');

    // Native registration (when enabled): usernames are checked at once.
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(1, 254);
    $errors = apply_filters('registration_errors', new WP_Error(), 'JYC_BLOCK_name', 'blocked@example.test');
    rg_check($errors->get_error_code() === 'jyc_register_name', 'a risky username is refused at registration');
    $errors = apply_filters('registration_errors', new WP_Error(), 'JYC_ERROR_name', 'error@example.test');
    rg_check(str_contains($errors->get_error_message(), '暂时无法检查'), 'an unavailable check refuses rather than allowing the name');
    for ($i = 0; $i < 3; $i++) {
        $errors = apply_filters('registration_errors', new WP_Error(), "reader_$i", "reader$i@example.test");
        rg_check(!$errors->has_errors(), 'a clean username registers');
    }
    $errors = apply_filters('registration_errors', new WP_Error(), 'reader_3', 'reader3@example.test');
    rg_check($errors->get_error_code() === 'jyc_register_rate', 'native registration shares the per-IP limit');

    // A later profile change is queued right away too.
    $before = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tasks WHERE kind='profile' AND object_id=%d", $users[1]));
    wp_update_user(['ID' => $users[1], 'display_name' => '新的正常昵称']);
    $after = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tasks WHERE kind='profile' AND object_id=%d", $users[1]));
    rg_check($after === $before + 1, 'a changed public profile is queued for an immediate check');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
    wp_set_current_user(0);
}
