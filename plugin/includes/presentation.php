<?php

namespace Compliance;

defined('ABSPATH') || exit();

/** Human-readable admin views. Raw provider values stay inside technical details. */
final class Presentation
{
    public static function time(string $utc): string
    {
        $timestamp = strtotime($utc . ' UTC');
        return $timestamp === false
            ? '时间未记录'
            : wp_date('Y-m-d H:i', $timestamp, new \DateTimeZone('Asia/Shanghai'));
    }
    private static function excerpt(string $value, int $length = 76): string
    {
        $value = trim(
            preg_replace(
                '/\s+/u',
                ' ',
                html_entity_decode(wp_strip_all_tags(strip_shortcodes($value)), ENT_QUOTES, 'UTF-8'),
            ) ?? '',
        );
        return mb_strlen($value, 'UTF-8') > $length ? mb_substr($value, 0, $length, 'UTF-8') . '…' : $value;
    }
    public static function user(int $id): array
    {
        $user = get_userdata($id);
        return [
            'title' => $user ? ($user->display_name ?: $user->user_login) : '已删除的账号',
            'url' => $user ? (string) get_edit_user_link($id) : '',
            'subtitle' => $user
                ? (user_can($id, 'manage_options')
                    ? '站点管理员'
                    : '注册用户')
                : '该账号已不存在，可清理旧绑定',
        ];
    }
    public static function object(string $kind, int $id): array
    {
        if ($kind === 'profile' || $kind === 'user') {
            return self::user($id) + ['type' => '用户资料'];
        }
        if ($kind === 'comment') {
            $comment = get_comment($id);
            if (!$comment) {
                return ['title' => '已删除的评论', 'subtitle' => '原评论已不存在', 'url' => '', 'type' => '评论'];
            }
            $post = get_post($comment->comment_post_ID);
            return [
                'title' => self::excerpt($comment->comment_content, 70) ?: '空白评论',
                'subtitle' =>
                    ($comment->comment_author ?: '未命名访客') .
                    ' · ' .
                    ($post ? '《' . self::excerpt($post->post_title, 30) . '》下的评论' : '原文章已删除'),
                'url' => (string) get_edit_comment_link($id),
                'type' => '评论',
            ];
        }
        if (in_array($kind, ['post', 'attachment'], true)) {
            $post = get_post($id);
            if (!$post) {
                return [
                    'title' => '已删除的内容',
                    'subtitle' => '原内容已不存在',
                    'url' => '',
                    'type' => $kind === 'attachment' ? '附件' : '文章／页面',
                ];
            }
            $type =
                $post->post_type === 'page'
                    ? '页面'
                    : ($kind === 'attachment'
                        ? (str_starts_with($post->post_mime_type, 'image/')
                            ? '图片'
                            : '附件')
                        : '文章');
            return [
                'title' => self::excerpt($post->post_title, 70) ?: '未命名' . $type,
                'subtitle' =>
                    self::excerpt($post->post_excerpt ?: $post->post_content, 70) ?:
                    ($kind === 'attachment'
                        ? '查看图片及其标题、说明和替代文本'
                        : '暂无内容摘要'),
                'url' => (string) get_edit_post_link($id),
                'type' => $type,
            ];
        }
        return ['title' => '站点内容', 'subtitle' => '查看检查说明了解详情', 'url' => '', 'type' => '内容'];
    }
    public static function object_html(string $kind, int $id): string
    {
        $object = self::object($kind, $id);
        $title = $object['url']
            ? '<a href="' . esc_url($object['url']) . '">' . esc_html($object['title']) . '</a>'
            : esc_html($object['title']);
        return '<span class="jyc-object-type">' .
            esc_html($object['type']) .
            '</span><div class="jyc-object-title">' .
            $title .
            '</div><div class="description jyc-object-excerpt">' .
            esc_html($object['subtitle']) .
            '</div>';
    }
    private static function field(string $field): string
    {
        return [
            'title' => '标题',
            'post_title' => '图片标题',
            'excerpt' => '摘要',
            'post_excerpt' => '图片说明',
            'content' => '正文',
            'post_content' => '图片说明',
            'name' => '昵称',
            'nickname' => '昵称',
            'description' => '个人简介',
            'url' => '公开网址',
            'alt' => '图片替代文本',
            'image' => '图片',
            'image_ocr' => '图中文字',
        ][$field] ?? '内容';
    }
    private static function label(string $label): string
    {
        $known = [
            'pt_to_contact' => '疑似包含联系方式或引流信息',
            'pt_to_sites' => '疑似包含外部网址或引流信息',
            'pt_qrCode' => '图片中检测到二维码',
            'pt_logotoSocialNetwork' => '图片中检测到社交平台标识',
        ];
        if (isset($known[$label])) {
            return $known[$label];
        }
        if ($label === 'local_keyword') {
            return '命中你设置的审核关键词';
        }
        foreach (
            [
                '/porn|sexual|adult/i' => '疑似包含色情或低俗内容',
                '/politic|political|sface/i' => '疑似涉及敏感信息',
                '/terror|extrem|violent|violence/i' => '疑似包含暴力或恐怖内容',
                '/ad_|advert|promotion|spam/i' => '疑似包含广告或垃圾信息',
                '/abuse|insult|profan|bully/i' => '疑似包含辱骂或攻击性内容',
                '/privacy|personal|sensitive_data/i' => '可能泄露个人隐私',
                '/illegal|contraband|drug|gambl/i' => '疑似包含违禁信息',
            ]
            as $pattern => $text
        ) {
            if (preg_match($pattern, $label)) {
                return $text;
            }
        }
        return '审核服务提示此处需要人工复核';
    }
    private static function error(string $error): string
    {
        if (preg_match('/GIF|动图/i', $error)) {
            return '动图暂不支持完整自动检查，请人工查看或改用静态图片。';
        }
        if (preg_match('/格式|尺寸|20 MB|不可读/iu', $error)) {
            return '图片格式、尺寸或文件大小不适合自动检查。请调整图片后重试，或人工查看。';
        }
        if (preg_match('/图片下载|图片地址/iu', $error)) {
            return '检查服务无法读取这张图片。请确认图片能正常访问，再重新检查。';
        }
        if (preg_match('/密钥|凭据|AccessKey|Denied|权限|授权/iu', $error)) {
            return '审核服务配置或访问权限需要检查。请核对服务设置后重试。';
        }
        if (preg_match('/结果不完整|返回异常/iu', $error)) {
            return '审核服务没有返回完整结果，此次检查不能判定为通过。请稍后重试。';
        }
        return '审核服务暂时未能完成检查。请稍后重试；持续失败时请检查服务配置。';
    }
    private static function coverage(string $value): string
    {
        if (preg_match('/audio|音频/iu', $value)) {
            return '音频内容需要人工收听，本版本暂不支持自动检查。';
        }
        if (preg_match('/video|视频/iu', $value)) {
            return '视频内容需要人工查看，本版本暂不支持自动检查。';
        }
        if (preg_match('/短代码|嵌入/iu', $value)) {
            return '第三方嵌入页面和动态生成的内容需要人工查看。';
        }
        return '部分内容暂不支持自动检查，请人工查看原内容。';
    }
    public static function publication(object $task): string
    {
        $text = '';
        if ($task->kind === 'comment') {
            $c = get_comment($task->object_id);
            $text = $c ? self::comment_status((string) $c->comment_approved) : '已删除';
            if ($c && (string) $c->comment_approved === '0') {
                $text .= '（不公开）';
            }
        } elseif ($task->kind === 'post') {
            $text =
                [
                    'publish' => '已公开',
                    'future' => '定时发布',
                    'pending' => '待审核（不公开）',
                    'draft' => '草稿（不公开）',
                    'private' => '私密',
                    'trash' => '回收站',
                ][get_post_status($task->object_id)] ?? '原内容不可用';
        }
        return $text ? '<p class="jyc-publication-state">当前状态：' . esc_html($text) . '</p>' : '';
    }
    public static function issue_fields(array $result): string
    {
        $fields = [];
        foreach ($result['findings'] ?? [] as $finding) {
            $fields[] = self::field((string) ($finding['field'] ?? ''));
        }
        if (!empty($result['uncovered'])) {
            $fields[] = '需人工查看的内容';
        }
        return $fields
            ? '<p class="jyc-issue-fields">问题位置：<strong>' .
                    esc_html(implode('、', array_unique($fields))) .
                    '</strong></p>'
            : '';
    }
    /** Why a check flagged content, one plain sentence per reason. */
    public static function explanations(array $result): array
    {
        $explanations = [];
        foreach ($result['findings'] ?? [] as $finding) {
            $field = self::field((string) ($finding['field'] ?? ''));
            foreach (self::finding_reasons($finding) as $reason) {
                $explanations[] = $field . '：' . $reason;
            }
        }
        foreach ($result['uncovered'] ?? [] as $uncovered) {
            $explanations[] = self::coverage((string) $uncovered);
        }
        if (!empty($result['error'])) {
            $explanations[] = self::error((string) $result['error']);
        }
        return array_values(array_unique($explanations));
    }
    /** What one finding reports, label by label, with the matched words when there are any. */
    public static function finding_reasons(array $finding): array
    {
        $reasons = [];
        foreach ($finding['labels'] ?? [] as $label) {
            $code = (string) ($label['label'] ?? ($label['Label'] ?? ''));
            if ($code === 'nonLabel') {
                continue;
            }
            $reason = self::label($code);
            // Codes we do not translate still come with the provider's own description.
            if ($reason === self::label('') && trim((string) ($label['Description'] ?? '')) !== '') {
                $reason = '疑似' . trim((string) $label['Description']);
            }
            $word = (string) ($label['words'] ?? ($label['RiskWords'] ?? ''));
            $reasons[] = $reason . ($word !== '' ? '（提示内容：' . self::excerpt($word, 240) . '）' : '');
        }
        return array_values(array_unique($reasons));
    }
    public static function review_reasons(array $result): string
    {
        $reasons = self::explanations($result);
        $html = '<section class="jyc-review-reasons" aria-label="审核原因"><h3>审核原因</h3>';
        if ($reasons) {
            $html .= '<ul>';
            foreach ($reasons as $reason) {
                $html .= '<li>' . esc_html($reason) . '</li>';
            }
            $html .= '</ul>';
        } else {
            $html .=
                '<p>' .
                esc_html(
                    ($result['risk'] ?? '') === 'none'
                        ? '自动检查未发现风险提示。'
                        : '审核服务未提供具体命中内容，请结合原内容人工判断。',
                ) .
                '</p>';
        }
        return $html . '</section>';
    }
    /**
     * A task's result as it should be shown. Ignore rules (URL allowlist, administrator
     * setting) run when a check completes, so a check still in progress or retrying shows
     * its partial findings with the same rules applied. Display only; nothing is saved.
     */
    public static function display_result(object $task): array
    {
        $result = json_decode($task->result ?: '{}', true);
        $result = is_array($result) ? $result : [];
        if ($task->state === 'done' || empty($result['findings']) || !is_array($result['findings'])) {
            return $result;
        }
        $view = $result;
        unset($view['error']);
        $view['risk'] = in_array($view['risk'] ?? '', ['none', 'low', 'medium', 'high'], true) ? $view['risk'] : 'none';
        $view = UrlRules::apply($view, null, $task->kind, UrlRules::admin_author($task->kind, (int) $task->object_id));
        $result['findings'] = $view['findings'];
        $result['url_allowlist'] = $view['url_allowlist'] ?? ($result['url_allowlist'] ?? null);
        return array_filter($result, static fn($value) => $value !== null);
    }
    /** How converted, sliced or frame-sampled images were checked. */
    private static function coverage_notes(array $result): array
    {
        $notes = [];
        foreach ($result['coverage'] ?? [] as $part) {
            $notes[] = match ($part['kind'] ?? '') {
                'gif' => (int) $part['checked'] < (int) $part['total']
                    ? '动图共 ' . (int) $part['total'] . ' 帧，已均匀抽查 ' . (int) $part['checked'] . ' 帧。'
                    : '动图共 ' . (int) $part['total'] . ' 帧，已逐帧检查。',
                'slices' => '长图已分成 ' . (int) $part['checked'] . ' 段检查。',
                'converted' => preg_replace('/[^A-Z]/', '', (string) ($part['from'] ?? '')) . ' 图片已转换后检查。',
                default => '',
            };
        }
        return array_values(array_unique(array_filter($notes)));
    }
    public static function result(object $task): string
    {
        $result = self::display_result($task);
        $spam = $task->kind === 'comment' && Moderation::is_spam_comment((int) $task->object_id);
        [$title, $tone, $hint] = match ($spam ? 'skipped' : $task->state) {
            'queued' => [
                '等待检查',
                'neutral',
                setting('queue_paused', false)
                    ? '检查已暂停，可到服务设置中恢复。'
                    : (!empty($result['error'])
                        ? '上次检查未完成，系统会自动重试。'
                        : '系统会按顺序检查，请稍后查看结果。'),
            ],
            'running' => ['正在检查', 'info', '检查完成后会显示结果。'],
            'error' => ['检查未完成', 'warning', self::error((string) ($result['error'] ?? ''))],
            'stale' => ['内容已更新', 'neutral', '此报告对应旧内容，请查看更新后的检查结果。'],
            'skipped' => ['已跳过', 'neutral', 'WordPress 已标记为垃圾评论，无需内容检查。'],
            'removed' => ['原内容已删除', 'neutral', '无需继续处理这条记录。'],
            default => match ($result['risk'] ?? 'unknown') {
                'none' => ['未发现风险', 'success', '自动检查未发现风险提示。'],
                'low' => ['建议人工查看', 'warning', '检测到低风险提示，请结合上下文判断。'],
                'medium' => ['需要人工复核', 'warning', '部分内容需要你确认后再决定是否发布。'],
                'high' => ['建议暂不发布', 'danger', '检测到高风险提示，请先查看原因并人工复核。'],
                default => ['结果待确认', 'warning', '暂时无法判断是否适合发布，请人工查看。'],
            },
        };
        if ($task->state === 'queued' && !empty($result['error'])) {
            $hint =
                '已失败 ' .
                (int) $task->tries .
                ' 次，' .
                ((int) $task->available > time()
                    ? '将于 ' . self::time(gmdate('Y-m-d H:i:s', (int) $task->available)) . ' 自动重试。'
                    : '等待自动重试。');
        }
        if ($task->state === 'error' && Moderation::retry_limit() === 0) {
            $hint .= ' 自动重试已关闭。';
        } elseif ($task->state === 'error') {
            $hint .=
                ($result['retry_stopped'] ?? '') === 'input'
                    ? ' 此问题需处理后再重试。'
                    : ' 已达到自动重试上限，请检查原因后手动重试。';
        }
        if ($task->state === 'done' && ($notes = self::coverage_notes($result))) {
            $hint .= ' ' . implode(' ', $notes);
        }
        $manual = $result['manual'] ?? [];
        $reviewable = in_array($task->state, ['done', 'queued', 'running', 'error'], true);
        $human_approved = $reviewable && !$spam && ($manual['action'] ?? '') === 'approve';
        $human_reviewed =
            $reviewable &&
            !$spam &&
            ($manual['action'] ?? '') === 'acknowledge' &&
            ($manual['resolved'] ?? true) !== false;
        $human_decision = $human_approved || $human_reviewed;
        $machine_hint = $hint;
        if ($human_approved) {
            [$title, $tone, $hint] = ['已人工批准', 'success', '人工复核已通过，原自动检查结果保留在详情中。'];
            if (
                $task->kind === 'comment' &&
                (string) (get_comment((int) $task->object_id)->comment_approved ?? '') !== '1'
            ) {
                [$title, $tone, $hint] = ['待人工审核', 'warning', '评论当前未公开，可重新复核后批准。'];
            }
        }
        if ($human_reviewed) {
            [$title, $tone, $hint] = ['已人工复核', 'success', '人工复核已完成，原自动检查结果保留在详情中。'];
        }
        $html =
            '<span class="jyc-badge jyc-badge-' .
            $tone .
            '">' .
            esc_html($title) .
            '</span><p class="description jyc-result-hint">' .
            esc_html($hint) .
            '</p>';
        if ($task->state === 'done' && !$spam && !$human_decision) {
            $html .= self::issue_fields($result);
        }
        $manual = $result['manual'] ?? [];
        if (!empty($manual['action']) && !$human_decision) {
            $decision =
                [
                    'acknowledge' => '已人工复核',
                    'hide' => '已人工隐藏',
                    'restore' => '已恢复原状态',
                    'approve' => '已人工批准',
                    'rename' => '已修改名称，等待新检查',
                    'randomize_name' => '已生成新昵称，等待新检查',
                    'anonymize_name' => '已替换名称，等待新检查',
                ][$manual['action']] ?? '已完成人工处理';
            $html .= '<p class="jyc-manual">' . esc_html($decision) . '</p>';
        }
        $explanations = self::explanations($result);
        if ($task->state === 'stale') {
            $explanations[] = '原内容已经被编辑，旧报告不会用于批准新的内容。';
        }
        $html .= '<details class="jyc-review-details"><summary>查看检查说明</summary>';
        if ($human_decision) {
            $html .= '<p>原自动检查提示：' . esc_html($machine_hint) . '</p>' . self::issue_fields($result);
        }
        if (!empty($manual['reason'])) {
            $html .= '<p>人工处理原因：' . esc_html($manual['reason']) . '</p>';
        }
        if ($explanations) {
            $html .= '<ul>';
            foreach (array_unique($explanations) as $explanation) {
                $html .= '<li>' . esc_html($explanation) . '</li>';
            }
            $html .= '</ul>';
        } elseif ($task->state === 'done' && ($result['risk'] ?? '') === 'none') {
            $html .= '<p>本次自动检查没有发现需要提示的内容。你仍可打开原内容进行复核。</p>';
        } else {
            $html .= '<p>' . esc_html($hint) . '</p>';
        }
        if (!empty($result['url_allowlist']['excluded'])) {
            $html .=
                '<p class="description">' .
                (!empty($result['url_allowlist']['admin_ignored'])
                    ? '已按「忽略管理员内容中的引流广告与常见误报」设置忽略相关提示'
                    : '已按网址白名单忽略相关网址提示') .
                '，其他检查结果保留。</p>';
        }
        if (!empty($result['website_field_exclusion'])) {
            $html .= '<p class="description">已排除独立网站字段的旧提示，正文和昵称检查结果保留。</p>';
        }
        if (isset($result['chunks']) || isset($result['images'])) {
            $html .=
                '<p class="description">已检查文本 ' .
                (int) ($result['chunks'] ?? 0) .
                ' 段、图片 ' .
                (int) ($result['images'] ?? 0) .
                ' 张。</p>';
        }
        // Raw results include OCR text and image URLs; only site administrators need them.
        if (!current_user_can('manage_options')) {
            return $html . '</details>';
        }
        $html .= self::technical([
            '任务编号' => (int) $task->id,
            '内容编号' => $task->kind . ':' . $task->object_id,
            '内容版本' => $task->fingerprint,
            '原始检测结果' => $result,
        ]);
        return $html . '</details>';
    }
    private static function technical(array $data): string
    {
        return '<details class="jyc-technical"><summary>技术详情（排查问题时使用）</summary><pre>' .
            esc_html(wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) .
            '</pre></details>';
    }
    public static function event(object $entry): array
    {
        $detail = json_decode($entry->detail ?: '{}', true);
        $detail = is_array($detail) ? $detail : [];
        $title =
            [
                'image_redacted' => '图片打码并同步',
                'image_redaction_failed' => '图片保存未完成',
                'image_cache_refresh' => '提交图片缓存刷新',
                'image_cache_refresh_failed' => '图片缓存刷新未完成',
                'sms_sent' => '发送登录验证码',
                'phone_verified' => '手机号验证成功',
                'phone_unlinked' => '解除手机号绑定',
                'settings_changed' => '保存服务设置',
                'url_allowlist_refresh' => '重新核对白名单报告',
                'url_allowlist_reclassified' => '更新网址白名单报告',
                'website_field_reclassified' => '修正网站字段误判',
                'historical_scan_queued' => '开始检查历史内容',
                'manual_acknowledge' => '完成人工复核',
                'manual_hide' => '隐藏内容',
                'manual_rename' => '修改公开名称',
                'manual_randomize_name' => '生成新昵称',
                'manual_anonymize_name' => '替换公开名称',
                'manual_restore' => '恢复内容',
                'manual_approve' => '人工批准发布',
                'manual_retry' => '重新检查',
                'ocr_failures_requeued' => '重新安排图片检查',
                'comment_status_changed' => '更改评论状态',
                'origin_cache_invalidated' => '清理站点缓存',
                'cdn_refresh_submitted' => '提交 CDN 缓存刷新',
                'cdn_refresh_failed' => 'CDN 缓存刷新失败',
                'cdn_not_configured' => '等待处理 CDN 缓存',
                'profile_held' => '拦截昵称修改',
                'profile_meta_held' => '拦截公开资料修改',
                'attachment_alt_held' => '拦截图片替代文本修改',
                'attachment_fields_held' => '拦截附件说明修改',
            ][$entry->event] ?? '其他站点操作';
        $summary = match ($entry->event) {
            'image_redacted' => '打码后的图片已保存，已同步 ' .
                (int) ($detail['files'] ?? 0) .
                ' 个图片版本，原链接保留。',
            'image_redaction_failed' => !empty($detail['rollback_complete'])
                ? '图片保存中断，原文件已自动恢复。'
                : '图片保存中断，请核对 OSS 与非公开备份，暂勿重复提交。',
            'image_cache_refresh' => '图片缓存刷新请求已提交。',
            'image_cache_refresh_failed' => '图片已保存，但 CDN 刷新未完成，访客可能暂时看到旧图。',
            'sms_sent' => '验证码已提交发送。',
            'phone_verified' => '账号已完成手机号验证，可以发表评论。',
            'phone_unlinked' => '手机号绑定已解除，再次评论前需要重新验证。',
            'settings_changed' => '新的服务设置已保存。',
            'url_allowlist_refresh' => '按当前白名单核对 ' . (int) ($detail['reports'] ?? 0) . ' 条已有报告。',
            'url_allowlist_reclassified' => '已按网址白名单更新 ' .
                (int) ($detail['adjusted'] ?? 0) .
                ' 条报告，其中 ' .
                (int) ($detail['cleared'] ?? 0) .
                ' 条不再有风险提示。',
            'website_field_reclassified' => '已修正 ' .
                (int) ($detail['adjusted'] ?? 0) .
                ' 条网站字段记录，其中 ' .
                (int) ($detail['cleared'] ?? 0) .
                ' 条不再有正文或昵称风险提示。',
            'historical_scan_queued' => '已安排检查 ' .
                (int) ($detail['objects'] ?? 0) .
                ' 条内容，原有公开状态保持不变。',
            'origin_cache_invalidated' => '站点缓存已清理。',
            'cdn_refresh_submitted' => '刷新请求已提交，CDN 节点生效需要一些时间。',
            'cdn_refresh_failed' => '站点内容已处理，但 CDN 刷新未成功。请核对配置或到控制台重新刷新。',
            'cdn_not_configured' => '尚未配置 CDN 自动刷新；使用 CDN 时需手动刷新。',
            'comment_status_changed' => '评论已从“' .
                self::comment_status((string) ($detail['from'] ?? '')) .
                '”改为“' .
                self::comment_status((string) ($detail['to'] ?? '')) .
                '”。',
            default => !empty($detail['reason'])
                ? '处理原因：' . $detail['reason']
                : '操作已记录，可查看原内容或展开技术详情。',
        };
        $ref = (string) $entry->object_ref;
        if (preg_match('/^(post|comment|profile|attachment|user):(\d+)$/D', $ref, $m)) {
            $object = self::object_html($m[1], (int) $m[2]);
        } else {
            $object = esc_html(
                str_starts_with($ref, 'challenge:') ? '手机验证码' : ($ref === 'site' ? '整个站点' : '站点服务'),
            );
        }
        if ($entry->actor) {
            $actor = self::user((int) $entry->actor);
            $actor_html = $actor['url']
                ? '<a href="' . esc_url($actor['url']) . '">' . esc_html($actor['title']) . '</a>'
                : esc_html($actor['title']);
        } else {
            $actor_html = $entry->event === 'sms_sent' ? '未登录访客' : '系统任务';
        }
        return [
            'title' => $title,
            'summary' => $summary,
            'object' => $object,
            'actor' => $actor_html,
            'technical' => self::technical(['操作类型' => $entry->event, '关联记录' => $ref, '原始记录' => $detail]),
        ];
    }
    private static function comment_status(string $status): string
    {
        return [
            'approved' => '已公开',
            '1' => '已公开',
            'unapproved' => '待审核',
            '0' => '待审核',
            'spam' => '垃圾评论',
            'trash' => '回收站',
        ][$status] ?? '原状态';
    }
}
