<?php
// Only verification codes actually handed to the SMS provider count against
// the cooldown and daily limits. Failed or rejected attempts give their hits back.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '192.0.2.' . random_int(1, 254);
require '/var/www/html/wp-load.php';

use Compliance\{Phone, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(0);
global $wpdb;
$checks = [];

function sr_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function sr_phone(): string
{
    return '139' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
}

function sr_send(string $phone)
{
    $request = new WP_REST_Request('POST', '/compliance/v1/phone/send');
    $request->set_param('phone', $phone);
    $request->set_param('consent', true);
    return Phone::send($request);
}

function sr_status($response): int
{
    return is_wp_error($response) ? (int) ($response->get_error_data()['status'] ?? 0) : $response->get_status();
}

function sr_hits(string $bucket): int
{
    global $wpdb;
    return (int) $wpdb->get_var(
        $wpdb->prepare('SELECT hits FROM ' . Store::table('limits') . ' WHERE bucket=%s', Store::hash($bucket)),
    );
}

/** Make the provider fail for SMS sends only, after the local mock has answered. */
function sr_fail_sms(): callable
{
    $fail = static function ($pre, $args, $url) {
        return str_contains($url, 'dypnsapi') ? new WP_Error('http_request_failed', 'fixture SMS outage') : $pre;
    };
    add_filter('pre_http_request', $fail, PHP_INT_MAX, 3);
    return $fail;
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    update_option('jyc_settings', $options, false);
    $ip = $_SERVER['REMOTE_ADDR'];

    // A provider failure does not spend the cooldown or the daily allowance.
    $phone = sr_phone();
    $hash = Store::hash($phone);
    $site_before = sr_hits('sms-site');
    $fail = sr_fail_sms();
    $failed = sr_send($phone);
    remove_filter('pre_http_request', $fail, PHP_INT_MAX);
    sr_check(sr_status($failed) === 503, 'a provider failure is reported to the visitor');
    sr_check(
        sr_hits('sms-cooldown:' . $hash) === 0 && sr_hits('sms-phone:' . $hash) === 0,
        'a failed send gives back the phone cooldown and daily allowance',
    );
    sr_check(sr_hits('sms-ip:' . $ip) === 0 && sr_hits('sms-site') === $site_before, 'a failed send gives back the IP and site allowance');
    sr_check(
        (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM ' . Store::table('challenges') . " WHERE phone_hash=%s AND state='sending'", $hash),
        ) === 0,
        'a failed send leaves no half-created challenge',
    );

    // The visitor can retry immediately after a failure, and the cooldown still applies after success.
    sr_check(sr_status(sr_send($phone)) === 200, 'retrying right after a failed send succeeds');
    sr_check(sr_hits('sms-cooldown:' . $hash) === 1 && sr_hits('sms-phone:' . $hash) === 1, 'a sent code counts once');
    sr_check(sr_status(sr_send($phone)) === 429, 'the cooldown still blocks a second code within 60 seconds');
    sr_check(sr_hits('sms-phone:' . $hash) === 1, 'a cooldown rejection does not spend the daily allowance');

    // A rejection by a later limit gives back the earlier buckets it touched.
    $wpdb->replace(Store::table('limits'), ['bucket' => Store::hash('sms-ip:' . $ip), 'hits' => 20, 'expires' => time() + 3600]);
    $other = sr_phone();
    $other_hash = Store::hash($other);
    sr_check(sr_status(sr_send($other)) === 429, 'the IP limit rejects a new phone');
    sr_check(
        sr_hits('sms-cooldown:' . $other_hash) === 0 && sr_hits('sms-phone:' . $other_hash) === 0,
        'an IP-limit rejection does not spend the new phone cooldown or daily allowance',
    );
    sr_check(sr_hits('sms-ip:' . $ip) === 20, 'a rejection does not push the IP counter past its limit');

    // One session cannot rotate through numbers: five codes per hour.
    $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 254);
    $_COOKIE['jyc_session'] = bin2hex(random_bytes(32));
    for ($i = 0; $i < 5; $i++) {
        $sent = sr_status(sr_send(sr_phone()));
        sr_check($sent === 200, 'a session can send codes to a few numbers');
    }
    sr_check(sr_status(sr_send(sr_phone())) === 429, 'a sixth number from the same session within the hour is refused');

    // IPv6 clients are limited per /64, so rotating addresses within a line does not help.
    $_COOKIE['jyc_session'] = bin2hex(random_bytes(32));
    foreach (['2001:db8:1:2::5', '2001:db8:1:2:ffff::9'] as $address) {
        $_SERVER['REMOTE_ADDR'] = $address;
        sr_send(sr_phone());
    }
    sr_check(sr_hits('sms-ip:20010db800010002::/64') === 2, 'two addresses in one IPv6 /64 share the IP limit');

    // A request without the CSRF header is refused cleanly, not with a PHP error.
    $request = new WP_REST_Request('POST', '/compliance/v1/phone/send');
    $request->set_header('origin', home_url());
    $refused = Phone::allowed($request);
    sr_check(is_wp_error($refused) && $refused->get_error_code() === 'jyc_csrf', 'a missing CSRF header is refused without a PHP error');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
