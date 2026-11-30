<?php

namespace Compliance;

defined('ABSPATH') || exit();

/** Ignore only URL evidence, retaining the original findings for reversible rule changes. */
final class UrlRules
{
    /**
     * Labels the administrator setting ignores in administrator text (title, excerpt, body,
     * alt text and image text): promotion and advertising, and common false positives such
     * as colloquial language. Political, sexual, violent, contraband, minor, privacy,
     * religious, profanity and superstition labels are never listed here.
     */
    private const ADMIN_TEXT_LABELS = [
        'pt_to_sites',
        'pt_to_contact',
        'pt_to_phone',
        'pt_by_spam',
        'pt_by_tradeingame',
        'pt_by_recruitment',
        'ad_compliance',
        'inappropriate_oral',
        'inappropriate_nonsense',
        'special_language',
        'aigc',
    ];
    /** The same for administrator images: promotion, logos, everyday behaviour and objects. */
    private const ADMIN_IMAGE_LABELS = [
        'pt_qrCode',
        'pt_programCode',
        'pt_logotoSocialNetwork',
        'pt_toDirectContact_tii',
        'pt_toSocialNetwork_tii',
        'pt_toShortVideos_tii',
        'pt_investment_tii',
        'pt_recruitment_tii',
        'ad_compliance_shampaign_tii',
        'ad_compliance_healthCare_tii',
        'ad_compliance_prohibit_tii',
        'ad_compliance_wordLimit_tii',
        'logo_brand',
        'logo_tv',
        'logo_streaming',
        'inappropriate_smoking',
        'inappropriate_drinking',
        'inappropriate_tattoo',
        'inappropriate_middleFinger',
        'inappropriate_foodWasting',
        'PDA_kiss',
        'PDA_physicalContact',
        'PDA_physicalContact_cartoon',
        'object_landmark',
        'object_rmb',
        'object_foreignCurrency',
        'object_carcrash',
        'object_candle',
        'object_flood',
    ];

    private static function parse(string $value): ?array
    {
        $value = trim($value);
        if ($value === '' || preg_match('/[\s\x00-\x1f\x7f<>"\'\\\\]/u', $value)) {
            return null;
        }
        $parts = wp_parse_url(preg_match('~^https?://~i', $value) ? $value : 'https://' . $value);
        if (
            !is_array($parts) ||
            !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
            isset($parts['user']) ||
            isset($parts['pass'])
        ) {
            return null;
        }
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)) {
            return null;
        }
        $port = (int) ($parts['port'] ?? 0);
        if (in_array($port, [80, 443], true)) {
            $port = 0;
        }
        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        // Dot segments and escaped separators must not broaden a trusted path.
        if (preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)|%2e|%2f|%5c~i', $path)) {
            return null;
        }
        return ['host' => $host, 'port' => $port, 'path' => $path, 'query' => $parts['query'] ?? ''];
    }
    public static function validate(string $input): string
    {
        if (strlen($input) > 32768) {
            throw new \RuntimeException('最多填写 100 个网址，每行一个。');
        }
        $rules = [];
        foreach (preg_split('/\R/u', $input) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_contains($line, '#') || !self::parse($line)) {
                throw new \RuntimeException('请每行填写一个有效域名或 HTTP(S) 网址，不支持通配符、账号或锚点。');
            }
            $rules[] = $line;
        }
        $rules = array_values(array_unique($rules));
        if (count($rules) > 100) {
            throw new \RuntimeException('最多填写 100 个网址，每行一个。');
        }
        return implode("\n", $rules);
    }
    private static function rules(): array
    {
        $rules = [];
        foreach (preg_split('/\R/u', (string) setting('url_allowlist', '')) as $line) {
            if ($rule = self::parse($line)) {
                $rules[] = $rule;
            }
        }
        return $rules;
    }
    public static function policy(): string
    {
        $revision = (int) setting('url_allowlist_refresh', 0);
        return hash(
            'sha256',
            'url-evidence-v2|' .
                wp_json_encode(self::rules()) .
                ($revision ? '|' . $revision : '') .
                (setting('ignore_admin_urls', false) ? '|admin-promotion-false-positives-v8' : ''),
        );
    }
    public static function admin_author(string $kind, int $id): bool
    {
        if (
            !setting('ignore_admin_urls', false) ||
            $id < 1 ||
            !in_array($kind, ['post', 'comment', 'attachment'], true)
        ) {
            return false;
        }
        $object = $kind === 'comment' ? get_comment($id) : get_post($id);
        $author = $object ? (int) ($kind === 'comment' ? $object->user_id : $object->post_author) : 0;
        return $author > 0 && user_can($author, 'manage_options');
    }
    private static function contains(array $base, array $url): bool
    {
        if ($base['host'] !== $url['host'] || $base['port'] !== $url['port']) {
            return false;
        }
        $path = rtrim($base['path'], '/');
        if ($path !== '' && $url['path'] !== $path && !str_starts_with($url['path'], $path . '/')) {
            return false;
        }
        return $base['query'] === '' ||
            $url['query'] === $base['query'] ||
            str_starts_with($url['query'], $base['query'] . '&');
    }
    public static function allows(string $url): bool
    {
        $parsed = self::parse($url);
        if (!$parsed) {
            return false;
        }
        foreach (self::rules() as $rule) {
            if (self::contains($rule, $parsed)) {
                return true;
            }
        }
        return false;
    }
    public static function urls(string $text): array
    {
        // Consume each complete URL, so a trusted domain inside an untrusted URL is not a match.
        preg_match_all(
            '~(?<![\pL\pN_@./-])(?:https?://[^\s<>"\',;|()，。；！？（）【】]+|(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}(?::[0-9]+)?(?:[/?][^\s<>"\',;|()，。；！？（）【】]*)?)~iu',
            $text,
            $matches,
        );
        $urls = [];
        foreach ($matches[0] as $url) {
            $url = rtrim($url, '.,;:!?)]}');
            $urls[] = $url;
        }
        return array_values(array_unique($urls));
    }
    /** Whether the administrator setting ignores this label in an administrator's text or image. */
    private static function admin_ignored_label(array $label, bool $image): bool
    {
        return in_array(
            $label['label'] ?? ($label['Label'] ?? ''),
            $image ? self::ADMIN_IMAGE_LABELS : self::ADMIN_TEXT_LABELS,
            true,
        );
    }
    private static function ignored_label(array $label, array $sources, bool $ocr = false): bool
    {
        if (!in_array($label['label'] ?? '', ['pt_to_contact', 'pt_to_sites'], true)) {
            return false;
        }
        $words = trim((string) ($label['words'] ?? ''));
        $evidence = self::urls($words);
        if (!$evidence) {
            return false;
        }
        $residue = str_replace($evidence, '', $words);
        if (preg_replace('/[\s,，;；|、。]+/u', '', $residue) !== '') {
            return false;
        }
        // Older OCR reports retain the provider's URL evidence but not the OCR text.
        // Only complete URL-only evidence can stand in for that missing context.
        if (!$sources && $ocr) {
            $sources = $evidence;
        }
        if (!$sources) {
            return false;
        }
        foreach ($sources as $source) {
            if (!self::allows($source)) {
                return false;
            }
        }
        foreach ($evidence as $word) {
            $parsed = self::parse($word);
            $found = false;
            if (!$parsed) {
                return false;
            }
            foreach ($sources as $source) {
                if (($actual = self::parse($source)) && self::contains($parsed, $actual)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }
    public static function apply(
        array $result,
        ?array $snapshot = null,
        string $kind = '',
        bool $admin_author = false,
    ): array {
        if (
            !is_array($result['findings'] ?? null) ||
            !in_array($result['risk'] ?? '', ['none', 'low', 'medium', 'high'], true) ||
            !empty($result['error'])
        ) {
            return $result;
        }
        $previous = $result['url_allowlist'] ?? [];
        $baseline = $previous['original_findings'] ?? $result['findings'];
        $original_risk = $previous['original_risk'] ?? $result['risk'];
        $findings = [];
        $excluded = [];
        $rules = self::rules();
        $admin_ignored = 0;
        foreach ($baseline as $finding) {
            $admin_urls =
                $admin_author &&
                in_array($finding['field'] ?? '', ['title', 'excerpt', 'content', 'alt', 'image_ocr', 'image'], true);
            $image = ($finding['field'] ?? '') === 'image';
            // Picture findings are only touched by the administrator setting, never by URL rules.
            if ((!$rules && !$admin_urls) || !is_array($finding) || ($image && !$admin_urls)) {
                $findings[] = $finding;
                continue;
            }
            $sources = $finding['source_urls'] ?? null;
            if ($sources === null && $snapshot) {
                $field = $finding['field'] ?? '';
                $text = $snapshot['fields'][$field] ?? null;
                if (is_string($text)) {
                    ['size' => $size, 'overlap' => $overlap] = Moderation::text_plan($kind, $field);
                    foreach (Moderation::chunks($text, $size, $overlap) as $chunk) {
                        if ($chunk['offset'] === ($finding['offset'] ?? 0)) {
                            $sources = self::urls($chunk['text']);
                            break;
                        }
                    }
                }
            }
            $labels = [];
            $removed = [];
            foreach ($finding['labels'] ?? [] as $label) {
                if (
                    is_array($label) &&
                    (($admin_urls && self::admin_ignored_label($label, $image)) ||
                        (!$image &&
                            self::ignored_label(
                                $label,
                                is_array($sources) ? $sources : [],
                                ($finding['field'] ?? '') === 'image_ocr',
                            )))
                ) {
                    $removed[] = $label;
                } else {
                    $labels[] = $label;
                }
            }
            if (!$removed) {
                $findings[] = $finding;
                continue;
            }
            if ($admin_urls) {
                $admin_ignored += count($removed);
            }
            $excluded[] = [
                'field' => $finding['field'] ?? '',
                'offset' => $finding['offset'] ?? 0,
                'labels' => $removed,
            ];
            // What is left of a finding decides its risk: labels without a risk do not keep
            // it, and a picture finding takes the highest level of its remaining labels.
            $labels = array_values(
                array_filter(
                    $labels,
                    static fn($label) => !is_array($label) ||
                        (($label['Label'] ?? '') !== 'nonLabel' && ($label['RiskLevel'] ?? '') !== 'none'),
                ),
            );
            if ($labels) {
                $levels = array_column($labels, 'RiskLevel');
                if ($image && count($levels) === count($labels)) {
                    $finding['risk'] = array_reduce($levels, max_risk(...), 'none');
                }
                $finding['labels'] = $labels;
                $findings[] = $finding;
            }
        }
        $risk = $original_risk;
        if ($excluded) {
            $risk = 'none';
            foreach ($findings as $finding) {
                $risk = max_risk($risk, (string) ($finding['risk'] ?? 'unknown'));
            }
            if (!empty($result['uncovered'])) {
                $risk = max_risk($risk, 'medium');
            }
        }
        $result['findings'] = $findings;
        $result['risk'] = $risk;
        $result['url_allowlist'] = ['policy' => self::policy()];
        if ($excluded) {
            $result['url_allowlist'] += [
                'original_findings' => $baseline,
                'original_risk' => $original_risk,
                'excluded' => $excluded,
            ];
            if ($admin_ignored) {
                $result['url_allowlist']['admin_ignored'] = $admin_ignored;
            }
        }
        return $result;
    }
    private static function eligible(): string
    {
        $extra =
            self::rules() || setting('ignore_admin_urls', false) || (int) setting('url_allowlist_refresh', 0) > 0
                ? ''
                : " AND result LIKE '%\"url_allowlist\"%'";
        return "state='done' AND JSON_VALID(result) AND JSON_EXTRACT(result,'$.complete')=true AND JSON_TYPE(JSON_EXTRACT(result,'$.findings'))='ARRAY' AND JSON_UNQUOTE(JSON_EXTRACT(result,'$.risk')) IN ('none','low','medium','high') AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$.error')),'') IN ('','null')" .
            $extra;
    }
    public static function status(): array
    {
        global $wpdb;
        $table = Store::table('tasks');
        $eligible = self::eligible();
        $matches = $wpdb->prepare("JSON_UNQUOTE(JSON_EXTRACT(result,'$.url_allowlist.policy'))=%s", self::policy());
        $row = $wpdb->get_row(
            "SELECT COUNT(*) AS total,COALESCE(SUM(CASE WHEN $matches THEN 1 ELSE 0 END),0) AS checked,COALESCE(SUM(CASE WHEN ($matches) AND JSON_LENGTH(JSON_EXTRACT(result,'$.url_allowlist.excluded'))>0 THEN 1 ELSE 0 END),0) AS ignored FROM $table WHERE $eligible",
            ARRAY_A,
        );
        if (!is_array($row)) {
            throw new \RuntimeException('暂时无法读取白名单更新进度，请稍后重试。');
        }
        $status = array_map('intval', $row);
        $status['pending'] = max(0, $status['total'] - $status['checked']);
        return $status;
    }
    public static function status_text(array $status): string
    {
        if (!$status['total']) {
            return '暂无可更新的已完成报告。';
        }
        if ($status['pending'] && !$status['checked']) {
            return '已安排后台更新，共 ' . $status['total'] . ' 条报告，进度会自动刷新。';
        }
        return $status['pending']
            ? '已按网址忽略规则更新 ' .
                    $status['checked'] .
                    ' / ' .
                    $status['total'] .
                    ' 条报告，后台继续处理剩余 ' .
                    $status['pending'] .
                    ' 条。'
            : '已按网址忽略规则更新全部 ' .
                    $status['total'] .
                    ' 条报告，其中 ' .
                    $status['ignored'] .
                    ' 条已忽略网址提示。';
    }
    public static function refresh(): array
    {
        $options = get_option('jyc_settings', []);
        $options['url_allowlist_refresh'] = (int) ($options['url_allowlist_refresh'] ?? 0) + 1;
        update_option('jyc_settings', $options, false);
        self::schedule();
        $status = self::status();
        Store::audit('url_allowlist_refresh', 'site', ['reports' => $status['total'], 'pending' => $status['pending']]);
        return $status;
    }
    public static function schedule(int $delay = 1): void
    {
        if (wp_next_scheduled('jyc_url_rules_update')) {
            return;
        }
        $scheduled = wp_schedule_single_event(time() + max(1, $delay), 'jyc_url_rules_update', [], true);
        if ($scheduled !== true && !wp_next_scheduled('jyc_url_rules_update')) {
            throw new \RuntimeException('后台更新任务未能安排，请稍后重试。');
        }
    }
    public static function background(): void
    {
        try {
            if (!self::status()['pending']) {
                return;
            }
            self::normalize();
            if (self::status()['pending']) {
                self::schedule(5);
            }
        } catch (\Throwable $e) {
            self::schedule(30);
        }
    }
    /**
     * Run a normalization batch only while reports may still carry an older policy.
     * normalize() records the policy every report was last brought to. For two minutes
     * after a policy first gets there, every heartbeat still checks, because a worker that
     * loaded the old settings can finish a batch (at most 45 s) afterwards; later passes are
     * re-verified every ten minutes.
     */
    public static function normalize_if_due(): void
    {
        $checked = get_option('jyc_url_rules_checked');
        $settled =
            is_array($checked) &&
            ($checked['policy'] ?? '') === self::policy() &&
            time() - (int) ($checked['since'] ?? 0) >= 120;
        if ($settled && time() - (int) ($checked['at'] ?? 0) < 600) {
            return;
        }
        self::normalize();
    }
    public static function normalize(int $limit = 250, ?bool &$complete = null): array
    {
        global $wpdb;
        $table = Store::table('tasks');
        $stats = ['adjusted' => 0, 'cleared' => 0];
        $policy = self::policy();
        $eligible = self::eligible();
        $limit = max(1, min(1000, $limit));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table WHERE $eligible AND (JSON_UNQUOTE(JSON_EXTRACT(result,'$.url_allowlist.policy')) IS NULL OR JSON_UNQUOTE(JSON_EXTRACT(result,'$.url_allowlist.policy'))<>%s) ORDER BY id LIMIT %d",
                $policy,
                $limit,
            ),
        );
        $complete = count($rows) < $limit;
        foreach ($rows as $row) {
            $old = json_decode($row->result, true);
            if (!is_array($old) || empty($old['complete']) || !empty($old['error'])) {
                continue;
            }
            $needs_context = false;
            foreach ($old['url_allowlist']['original_findings'] ?? ($old['findings'] ?? []) as $finding) {
                if (($finding['field'] ?? '') === 'image' || isset($finding['source_urls'])) {
                    continue;
                }
                foreach ($finding['labels'] ?? [] as $label) {
                    if (in_array($label['label'] ?? '', ['pt_to_contact', 'pt_to_sites'], true)) {
                        $needs_context = true;
                        break 2;
                    }
                }
            }
            $admin_author = self::admin_author($row->kind, (int) $row->object_id);
            $snapshot =
                $admin_author || ($needs_context && self::rules())
                    ? Moderation::snapshot($row->kind, (int) $row->object_id)
                    : null;
            // A historical report can only borrow source URLs from its exact content version.
            // Ownership does not depend on the content version. Only borrowed text does.
            if ($snapshot && Moderation::fingerprint($snapshot) !== $row->fingerprint) {
                $snapshot = null;
            }
            $new = self::apply($old, $snapshot, $row->kind, $admin_author);
            if ($new === $old) {
                continue;
            }
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET result=%s,updated_at=%s WHERE id=%d AND state='done' AND BINARY result=BINARY %s",
                    wp_json_encode($new),
                    current_time('mysql', true),
                    $row->id,
                    $row->result,
                ),
            );
            if ($updated === 1 && ($new['findings'] !== $old['findings'] || $new['risk'] !== $old['risk'])) {
                $stats['adjusted']++;
                if ($new['risk'] === 'none') {
                    $stats['cleared']++;
                }
            }
        }
        if ($stats['adjusted']) {
            Store::audit('url_allowlist_reclassified', 'site', $stats);
        }
        // Every caller (heartbeat, cron, settings) keeps the marker true: it names the policy
        // all reports were brought to, and is cleared while a pass is still unfinished.
        if ($complete) {
            $checked = get_option('jyc_url_rules_checked');
            $since =
                is_array($checked) && ($checked['policy'] ?? '') === $policy
                    ? (int) ($checked['since'] ?? time())
                    : time();
            update_option('jyc_url_rules_checked', ['policy' => $policy, 'at' => time(), 'since' => $since], false);
        } else {
            delete_option('jyc_url_rules_checked');
        }
        return $stats;
    }
}
