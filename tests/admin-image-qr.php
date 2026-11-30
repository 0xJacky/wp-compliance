<?php
// Under the administrator promotion setting, QR codes and social network logos detected in
// an administrator's image are ignored like their links and contact details. Other picture
// risks stay.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\UrlRules;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];

function qr_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** A completed report with one picture finding carrying the given provider labels. */
function qr_report(array $labels, string $risk = 'medium'): array
{
    return [
        'complete' => true,
        'risk' => $risk,
        'findings' => [['field' => 'image', 'url' => 'https://example.test/a.png', 'risk' => $risk, 'labels' => $labels]],
    ];
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['ignore_admin_urls'] = true;
    $options['url_allowlist'] = 'example.test';
    update_option('jyc_settings', $options, false);

    $qr = [['Label' => 'pt_qrCode', 'Confidence' => 98]];
    $admin = UrlRules::apply(qr_report($qr), null, 'post', true);
    qr_check($admin['risk'] === 'none' && $admin['findings'] === [], 'a QR code in an administrator image is ignored');
    qr_check(($admin['url_allowlist']['admin_ignored'] ?? 0) === 1, 'the ignored QR label is counted as an administrator exception');
    qr_check(($admin['url_allowlist']['original_findings'][0]['labels'] ?? null) === $qr, 'the original QR evidence is kept for reversal');

    qr_check(UrlRules::apply(qr_report($qr), null, 'post', false)['risk'] === 'medium', 'a QR code in an ordinary user image still needs review');
    qr_check(UrlRules::apply(qr_report([['label' => 'pt_qrCode']]), null, 'post', true)['risk'] === 'none', 'lower-case label keys are recognised too');

    $mixed = UrlRules::apply(qr_report([['Label' => 'pt_qrCode'], ['Label' => 'pornographic_adult']], 'high'), null, 'post', true);
    qr_check(
        $mixed['risk'] === 'high' && array_column($mixed['findings'][0]['labels'], 'Label') === ['pornographic_adult'],
        'other picture risks in the same image remain',
    );
    $logo = [['Label' => 'pt_logotoSocialNetwork']];
    qr_check(UrlRules::apply(qr_report($logo), null, 'post', true)['risk'] === 'none', 'a social network logo in an administrator image is ignored');
    qr_check(UrlRules::apply(qr_report($logo), null, 'post', false)['risk'] === 'medium', 'a social network logo in an ordinary user image still needs review');
    qr_check(UrlRules::apply(qr_report([['Label' => 'violent_explosion']]), null, 'post', true)['risk'] === 'medium', 'other picture labels in administrator images are not covered');

    $options['ignore_admin_urls'] = false;
    update_option('jyc_settings', $options, false);
    qr_check(UrlRules::apply(qr_report($qr), null, 'post', UrlRules::admin_author('post', 1))['risk'] === 'medium', 'with the setting off, administrator QR codes need review');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
