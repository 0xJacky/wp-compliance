<?php
// The administrator setting ignores promotion, advertising and common false positives in
// administrator content, and nothing else: political, sexual, violent, contraband, minor,
// privacy, religious, profanity, superstition and fireworks labels still need review.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\UrlRules;

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];

function ex_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function ex_risk(string $field, string $label, bool $admin): string
{
    $key = $field === 'image' ? 'Label' : 'label';
    $report = [
        'complete' => true,
        'risk' => 'medium',
        'findings' => [['field' => $field, 'offset' => 0, 'url' => 'https://example.test/a.png', 'risk' => 'medium', 'labels' => [[$key => $label, 'words' => 'QQ 12345']]]],
    ];
    return UrlRules::apply($report, null, 'post', $admin)['risk'];
}

$ignored_text = [
    'pt_to_sites', 'pt_to_contact', 'pt_to_phone', 'pt_by_spam', 'pt_by_tradeingame', 'pt_by_recruitment',
    'ad_compliance', 'inappropriate_oral', 'inappropriate_nonsense', 'special_language', 'aigc',
];
$ignored_image = [
    'pt_qrCode', 'pt_programCode', 'pt_logotoSocialNetwork', 'pt_toDirectContact_tii', 'pt_toSocialNetwork_tii',
    'pt_toShortVideos_tii', 'pt_investment_tii', 'pt_recruitment_tii', 'ad_compliance_shampaign_tii',
    'ad_compliance_healthCare_tii', 'ad_compliance_prohibit_tii', 'ad_compliance_wordLimit_tii', 'logo_brand', 'logo_tv',
    'logo_streaming', 'inappropriate_smoking', 'inappropriate_drinking', 'inappropriate_tattoo', 'inappropriate_middleFinger',
    'inappropriate_foodWasting', 'PDA_kiss', 'PDA_physicalContact', 'PDA_physicalContact_cartoon', 'object_landmark',
    'object_rmb', 'object_foreignCurrency', 'object_carcrash', 'object_candle', 'object_flood',
];
$kept_text = [
    'political_entity', 'political_figure', 'political_n', 'pornographic_adult', 'sexual_suggestive', 'sexual_terms',
    'violent_weapons', 'contraband_drug', 'contraband_gambling', 'contraband_fraud', 'inappropriate_minor',
    'privacy_p', 'privacy_b', 'inappropriate_suicide', 'inappropriate_discrimination', 'inappropriate_ethics',
    'inappropriate_profanity', 'inappropriate_superstition', 'religion_b', 'religion_c', 'customized', 'customized_p',
];
$kept_image = [
    'political_Chinaflag', 'political_Chinamap', 'political_badge', 'political_outfit', 'political_logo',
    'political_politicalFigure_1', 'object_wn', 'violent_crowding', 'pornographic_adultContent', 'sexual_suggestiveContent',
    'sexual_cleavage', 'sexual_underage', 'violent_gun', 'violent_blood', 'violent_explosion', 'violent_burning',
    'contraband_drug', 'contraband_gamble', 'contraband_certificate_tii', 'pt_certificate_tii', 'religion_buddhism',
    'religion_tii', 'racism_tii', 'quality_meaningless',
];

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['ignore_admin_urls'] = true;
    $options['url_allowlist'] = '';
    update_option('jyc_settings', $options, false);

    foreach (['content', 'title', 'image_ocr'] as $field) {
        foreach ($ignored_text as $label) {
            ex_check(ex_risk($field, $label, true) === 'none', "administrator $field ignores $label");
            ex_check(ex_risk($field, $label, false) === 'medium', "ordinary-user $field keeps $label");
        }
        foreach ($kept_text as $label) {
            ex_check(ex_risk($field, $label, true) === 'medium', "administrator $field keeps $label");
        }
    }
    foreach ($ignored_image as $label) {
        ex_check(ex_risk('image', $label, true) === 'none', "administrator image ignores $label");
        ex_check(ex_risk('image', $label, false) === 'medium', "ordinary-user image keeps $label");
    }
    foreach ($kept_image as $label) {
        ex_check(ex_risk('image', $label, true) === 'medium', "administrator image keeps $label");
    }
    foreach (['name', 'nickname'] as $field) {
        ex_check(ex_risk($field, 'pt_to_contact', true) === 'medium', "administrator $field is not covered");
    }

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
