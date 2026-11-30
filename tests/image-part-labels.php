<?php
// When ignore rules remove labels from a picture finding, what is left decides it: labels
// without a risk (nonLabel from clean frames or slices) do not keep the finding, and its risk
// is the highest level among the remaining labels. Unknown label codes are explained with
// the provider's own description.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\{Presentation, UrlRules};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

$checks = [];

function pl_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

$options = get_option('jyc_settings');
$saved = $options;
$options['ignore_admin_urls'] = true;
update_option('jyc_settings', $options, false);
try {
    $logo = ['Label' => 'pt_logotoSocialNetwork', 'RiskLevel' => 'high', 'Description' => '常见网络社交平台水印', 'Part' => 1];
    $clean = ['Label' => 'nonLabel', 'RiskLevel' => 'none', 'Description' => '未检测出风险', 'Part' => 3];
    $religion = ['Label' => 'religion_christianity', 'RiskLevel' => 'medium', 'Description' => '基督教服饰、标识', 'Part' => 5];
    $report = static fn (array $labels) => ['risk' => 'high', 'findings' => [['field' => 'image', 'url' => 'https://example.test/a.gif', 'risk' => 'high', 'labels' => $labels]]];

    // An administrator's GIF whose only risky frames show social platform logos.
    $result = UrlRules::apply($report([$logo, $clean]), null, 'attachment', true);
    pl_check($result['risk'] === 'none' && $result['findings'] === [], 'ignored logo frames plus clean frames leave nothing to review');

    // Something kept: the finding's risk follows what remains.
    $result = UrlRules::apply($report([$logo, $religion, $clean]), null, 'attachment', true);
    pl_check($result['risk'] === 'medium' && $result['findings'][0]['risk'] === 'medium', 'the remaining label sets the finding risk');
    pl_check(array_column($result['findings'][0]['labels'], 'Label') === ['religion_christianity'], 'only labels with a risk remain');
    pl_check(Presentation::finding_reasons($result['findings'][0]) === ['疑似基督教服饰、标识'], 'an untranslated label is explained with the provider description');

    // Other authors' content is not touched by the administrator setting.
    $result = UrlRules::apply($report([$logo, $clean]), null, 'attachment', false);
    pl_check($result['risk'] === 'high', 'the same report from another author still needs review');

    pl_check(Presentation::finding_reasons(['labels' => [$clean, $clean]]) === [], 'nonLabel is never shown as a reason');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    update_option('jyc_settings', $saved, false);
}
