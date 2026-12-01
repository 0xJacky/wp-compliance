<?php

namespace Compliance;

defined('ABSPATH') || exit();

final class Moderation
{
    // Preserve a concurrent human decision while a worker checkpoints machine results.
    private const KEEP_REVIEW = "IF(JSON_TYPE(JSON_EXTRACT(IF(JSON_VALID(result),result,'{}'),'$.manual'))='OBJECT',JSON_SET(%s,'$.manual',JSON_EXTRACT(IF(JSON_VALID(result),result,'{}'),'$.manual')),%s)";
    public const TEMPORARY_HIDE_REASON = '按站长要求暂时隐藏所有问题内容，保留原内容及审核记录，待人工复核。';
    private static bool $applying = false;
    private static array $publication_requests = [];
    /** Published posts taken offline in this request only because their featured image changed. */
    private static array $republishing = [];
    /** Profile values already checked clean in this request, keyed by field and value. */
    private static array $clean_profile_values = [];
    public static function boot(): void
    {
        add_filter(
            'pre_comment_approved',
            static fn($approved) => enabled() &&
            !is_wp_error($approved) &&
            !in_array($approved, ['spam', 'trash'], true)
                ? 0
                : $approved,
            PHP_INT_MAX,
        );
        add_action(
            'comment_post',
            static function ($id) {
                if (enabled()) {
                    self::enqueue('comment', (int) $id, 'live');
                }
            },
            1,
        );
        add_action('edit_comment', static function ($id) {
            if (enabled() && !self::$applying) {
                self::enqueue('comment', (int) $id, 'live');
            }
        });
        add_filter('wp_update_comment_data', [self::class, 'comment_update'], PHP_INT_MAX, 3);
        add_filter('wp_insert_post_data', [self::class, 'post_guard'], PHP_INT_MAX, 4);
        add_filter('wp_insert_attachment_data', [self::class, 'attachment_fields'], 100, 4);
        add_action('wp_after_insert_post', [self::class, 'post_saved'], 10, 4);
        // Core scheduled publishing bypasses wp_insert_post_data. Recheck its approval first.
        remove_action('publish_future_post', 'check_and_publish_future_post');
        add_action('publish_future_post', [self::class, 'publish_scheduled']);
        foreach (['wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter'] as $hook) {
            add_filter($hook, [self::class, 'upload_guard'], 1);
        }
        add_filter('wp_pre_insert_user_data', [self::class, 'profile_data'], 10, 4);
        add_filter('insert_user_meta', [self::class, 'profile_meta'], 10, 4);
        add_action('user_profile_update_errors', [self::class, 'profile_errors'], 10, 3);
        // Check new and changed public profiles right away instead of waiting for a historical scan.
        add_action('user_register', static function ($id) {
            if (enabled()) {
                self::enqueue('profile', (int) $id, 'live');
            }
        });
        add_action('profile_update', static function ($id) {
            if (enabled() && !self::$applying) {
                self::enqueue('profile', (int) $id, 'live');
            }
        });
        add_action('add_attachment', static function ($id) {
            if (enabled()) {
                self::enqueue('attachment', (int) $id, 'live');
            }
        });
        add_action('attachment_updated', static function ($id) {
            if (enabled()) {
                self::enqueue('attachment', (int) $id, 'live');
            }
        });
        add_action('added_post_meta', [self::class, 'attachment_meta'], 10, 4);
        add_action('updated_post_meta', [self::class, 'attachment_meta'], 10, 4);
        foreach (['add_post_metadata', 'update_post_metadata'] as $hook) {
            add_filter($hook, [self::class, 'alt_guard'], 10, 5);
        }
        // Checks of deleted content are history, whatever state they were in.
        add_action('deleted_post', static fn($id) => self::remove_tasks(['post', 'attachment'], (int) $id));
        add_action('deleted_comment', static fn($id) => self::remove_tasks(['comment'], (int) $id));
        add_action('deleted_user', static fn($id) => self::remove_tasks(['profile'], (int) $id));
        add_action(
            'transition_comment_status',
            static function ($new, $old, $comment) {
                if ($new === 'spam') {
                    self::skip_spam_tasks((int) $comment->comment_ID);
                } elseif ($old === 'spam' && enabled()) {
                    self::enqueue('comment', (int) $comment->comment_ID, 'live');
                }
                if (enabled() && $new !== $old) {
                    Store::audit('comment_status_changed', 'comment:' . $comment->comment_ID, [
                        'from' => $old,
                        'to' => $new,
                    ]);
                    if (!self::$applying && $new === 'approved' && current_user_can('moderate_comments')) {
                        Store::audit('manual_approve', 'comment:' . $comment->comment_ID, [
                            'source' => 'wordpress',
                            'reason' => '在 WordPress 评论管理中人工批准',
                            'previous_state' => $old,
                        ]);
                        $snapshot = self::snapshot('comment', (int) $comment->comment_ID);
                        if ($snapshot) {
                            self::record_review('comment', (int) $comment->comment_ID, self::fingerprint($snapshot), [
                                'action' => 'approve',
                                'reason' => '在 WordPress 评论管理中人工批准',
                                'at' => gmdate('c'),
                                'resolved' => true,
                                'source' => 'wordpress',
                            ]);
                        }
                    }
                    self::invalidate('comment', (int) $comment->comment_ID);
                }
            },
            10,
            3,
        );
    }
    public static function attachment_meta($meta_id, $post_id, $key, $value): void
    {
        if (enabled() && $key === '_wp_attachment_image_alt') {
            self::enqueue('attachment', (int) $post_id, 'live');
        }
        if (enabled() && $key === '_thumbnail_id' && in_array(get_post_type($post_id), ['post', 'page'], true)) {
            $status = get_post_status($post_id);
            if ($status === 'publish') {
                self::hold_for_republication((int) $post_id);
            } elseif ($status === 'pending') {
                // A featured image set in a separate write while held: check the new version now.
                self::enqueue('post', (int) $post_id, 'live');
            }
        }
    }
    /**
     * Take a published post offline for review while keeping its publish intent,
     * so a clean result republishes it automatically.
     */
    private static function hold_for_republication(int $post_id): void
    {
        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, ['post', 'page'], true)) {
            return;
        }
        // The REST controller fires wp_after_insert_post again after featured media is saved.
        self::$republishing[$post_id] = true;
        self::$publication_requests[self::publication_key($post_id, $post->to_array())] = 'publish';
        wp_update_post(['ID' => $post_id, 'post_status' => 'pending']);
    }
    public static function alt_guard($check, $id, $key, $value, $extra)
    {
        if (!enabled() || $check !== null || $key !== '_wp_attachment_image_alt') {
            return $check;
        }
        try {
            if (self::text_fields(['alt' => (string) $value], 'comment', 'attachment-alt')['risk'] === 'none') {
                return null;
            }
        } catch (\Throwable $e) {
            Store::audit('attachment_alt_held', 'attachment:' . $id);
        }
        set_transient(
            'jyc_held_notice_' . get_current_user_id(),
            '附件替代文本需复核或云端检测失败，未保存本次修改。',
            60,
        );
        return false;
    }
    public static function attachment_fields(array $data, array $postarr, array $raw, bool $update): array
    {
        if (!enabled() || $data['post_type'] !== 'attachment') {
            return $data;
        }
        $old = $update ? get_post((int) ($postarr['ID'] ?? 0)) : null;
        if (!$old && self::trusted_uploader()) {
            // A new upload keeps its title and caption; the queued check covers them.
            return $data;
        }
        $fields = [];
        foreach (['post_title', 'post_excerpt', 'post_content'] as $field) {
            if (!$old || wp_unslash($data[$field]) !== $old->$field) {
                $fields[$field] = wp_unslash($data[$field]);
            }
        }
        if (!$fields) {
            return $data;
        }
        try {
            if (self::text_fields($fields, 'comment', 'attachment-fields')['risk'] === 'none') {
                return $data;
            }
        } catch (\Throwable $e) {
            Store::audit('attachment_fields_held', 'attachment:' . ($old ? $old->ID : 0));
        }
        foreach (['post_title', 'post_excerpt', 'post_content'] as $field) {
            $data[$field] = wp_slash($old ? $old->$field : ($field === 'post_title' ? '图片' : ''));
        }
        set_transient('jyc_held_notice_' . get_current_user_id(), '附件标题或说明需复核，未公开本次修改。', 60);
        return $data;
    }
    public static function snapshot(string $kind, int $id): ?array
    {
        $fields = [];
        $images = [];
        $uncovered = [];
        $found = [];
        if ($kind === 'post' || $kind === 'attachment') {
            $p = get_post($id);
            if (!$p) {
                return null;
            }
            $fields = ['title' => $p->post_title, 'excerpt' => $p->post_excerpt, 'content' => $p->post_content];
            if ($kind === 'attachment') {
                $fields['alt'] = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
                if (wp_attachment_is_image($id)) {
                    $file = get_attached_file($id);
                    $url = wp_get_attachment_url($id);
                    $images[] = [
                        'attachment' => $id,
                        'url' => $url ?: '',
                        'file' => is_string($file) && is_file($file) ? $file : '',
                        'digest' => is_string($file) && is_file($file) ? Images::digest($id, $file) : '',
                    ];
                } else {
                    $fields['unsupported_media'] = $p->post_mime_type;
                }
            } else {
                if (preg_match('/\[(?:gallery|su_[a-z_]+)|<(?:iframe|video|audio)\b/i', $p->post_content)) {
                    $uncovered[] = '短代码动态输出、嵌入页面或音视频需人工核对；首版不执行第三方短代码。';
                }
                preg_match_all('/<(?:img|source)\b[^>]*>/iu', $p->post_content, $tags);
                $urls = [];
                // CSS url(...) only: not code such as loadURL(...) or get_avatar_url(...).
                preg_match_all('/(?<![\w$.\-])url\(\s*["\']?([^\s)"\']+)/iu', $p->post_content, $css_urls);
                $urls = array_merge(
                    $urls,
                    preg_grep(
                        '~^(?:https?:)?//|^/~i',
                        array_map(static fn($u) => html_entity_decode($u, ENT_QUOTES, 'UTF-8'), $css_urls[1]),
                    ),
                );
                foreach ($tags[0] as $tag) {
                    if (preg_match_all('/(?:src|data-src|data-original)\s*=\s*["\']([^"\']+)["\']/iu', $tag, $m)) {
                        $urls = array_merge($urls, $m[1]);
                    }
                    if (preg_match_all('/(?:srcset|data-srcset)\s*=\s*["\']([^"\']+)["\']/iu', $tag, $m)) {
                        foreach ($m[1] as $set) {
                            foreach (explode(',', $set) as $entry) {
                                $urls[] = preg_split('/\s+/', trim($entry))[0];
                            }
                        }
                    }
                }
                $thumb = (int) get_post_thumbnail_id($id);
                if ($thumb) {
                    $urls[] = (string) wp_get_attachment_url($thumb);
                }
                $sources = [];
                foreach (array_unique(array_filter($urls)) as $url) {
                    $url = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
                    if (str_starts_with($url, '//')) {
                        $url = 'https:' . $url;
                    } elseif (str_starts_with($url, '/')) {
                        $url = home_url($url);
                    }
                    $sources[] = $url;
                }
                $found = Images::attachments_for($sources);
                foreach ($sources as $url) {
                    $aid = $found[$url]['core'];
                    $file = $aid ? get_attached_file($aid) : '';
                    $images[] = [
                        'attachment' => $aid,
                        'url' => $url,
                        'file' => is_string($file) && is_file($file) ? $file : '',
                        'digest' => is_string($file) && is_file($file) ? Images::digest($aid, $file) : '',
                    ];
                }
            }
        } elseif ($kind === 'comment') {
            $c = get_comment($id);
            if (!$c) {
                return null;
            }
            $fields = ['name' => $c->comment_author, 'content' => $c->comment_content, 'url' => $c->comment_author_url];
            preg_match_all('/<img\b[^>]*src\s*=\s*["\']([^"\']+)["\']/iu', $c->comment_content, $m);
            foreach (array_unique($m[1]) as $url) {
                $images[] = ['url' => html_entity_decode($url, ENT_QUOTES, 'UTF-8'), 'file' => ''];
            }
            $found = Images::attachments_for(array_column($images, 'url'));
        } elseif ($kind === 'profile') {
            $u = get_userdata($id);
            if (!$u) {
                return null;
            }
            $fields = [
                'name' => $u->display_name,
                'nickname' => $u->nickname,
                'description' => $u->description,
                'url' => $u->user_url,
            ];
        } else {
            return null;
        }
        $images = array_map(
            static fn($image) => Images::decorate($image, $found[$image['url']]['id'] ?? null),
            $images,
        );
        return [
            'fields' => $fields,
            'images' => $images,
            'uncovered' => $uncovered,
            'rules' => (int) setting('rules_revision', 1),
        ];
    }
    public static function fingerprint(array $snapshot): string
    {
        return hash('sha256', wp_json_encode($snapshot));
    }
    public static function is_spam_comment(int $id): bool
    {
        global $wpdb;
        // Read the current database status, including changes made by another request.
        return $wpdb->get_var(
            $wpdb->prepare("SELECT comment_approved FROM {$wpdb->comments} WHERE comment_ID=%d", $id),
        ) === 'spam';
    }
    private static function spam_result(): array
    {
        return [
            'risk' => 'unknown',
            'skipped' => 'wordpress_spam',
            'note' => 'WordPress 已标记为垃圾评论，已跳过内容检查。',
        ];
    }
    public static function skip_spam_tasks(?int $comment_id = null): int
    {
        global $wpdb;
        $table = Store::table('tasks');
        $where = $comment_id === null ? '' : $wpdb->prepare(' AND t.object_id=%d', $comment_id);
        $count = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table t INNER JOIN {$wpdb->comments} c ON t.kind='comment' AND t.object_id=c.comment_ID SET t.state='skipped',t.result=%s,t.claim_token='',t.lease_until=0,t.available=0,t.updated_at=%s WHERE c.comment_approved='spam' AND t.state IN ('queued','running','error')",
                wp_json_encode(self::spam_result()),
                current_time('mysql', true),
            ) . $where,
        );
        if ($count === false) {
            throw new \RuntimeException('垃圾评论任务暂未能跳过，请稍后重试。');
        }
        return (int) $count;
    }
    public static function remove_tasks(array $kinds, int $id): void
    {
        global $wpdb;
        $kinds = implode(',', array_map(static fn($kind) => $wpdb->prepare('%s', $kind), $kinds));
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' .
                    Store::table('tasks') .
                    " SET state='removed',claim_token='',lease_until=0,available=0,updated_at=%s WHERE kind IN ($kinds) AND object_id=%d AND state IN ('queued','running','done','error','skipped')",
                current_time('mysql', true),
                $id,
            ),
        );
    }
    public static function enqueue(string $kind, int $id, string $mode = 'report', ?bool &$created = null): int
    {
        global $wpdb;
        $created = false;
        if ($kind === 'comment' && self::is_spam_comment($id)) {
            self::skip_spam_tasks($id);
            return 0;
        }
        $snapshot = self::snapshot($kind, $id);
        if (!$snapshot) {
            return 0;
        }
        $hash = self::fingerprint($snapshot);
        $key = hash('sha256', "$kind:$id:$mode:$hash");
        $table = Store::table('tasks');
        $now = current_time('mysql', true);
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO $table (task_key,kind,object_id,mode,fingerprint,state,available,created_at,updated_at) VALUES (%s,%s,%d,%s,%s,'queued',%d,%s,%s)",
                $key,
                $kind,
                $id,
                $mode,
                $hash,
                time(),
                $now,
                $now,
            ),
        );
        if ($inserted === false) {
            throw new \RuntimeException('无法保存检查任务，请稍后重试。');
        }
        $created = $inserted === 1;
        $task_id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE task_key=%s", $key));
        if ($task_id) {
            // Content back at a superseded version, or a comment restored from spam, is checked again.
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET state='queued',tries=0,available=%d,claim_token='',lease_until=0,result=NULL,updated_at=%s WHERE id=%d AND state IN (" .
                        ($kind === 'comment' ? "'stale','skipped'" : "'stale'") .
                        ')',
                    time(),
                    $now,
                    $task_id,
                ),
            );
        }
        return $task_id;
    }
    /**
     * Queue report tasks for all public content, resumably. Progress is kept in the jyc_scan
     * option as a phase and the last object id, so a time-limited request can stop and
     * work() continues the remaining batches in the background.
     *
     * @param float|null $seconds Time budget for this call; null runs to completion.
     * @return int Objects queued so far in the current scan.
     */
    public static function start_scan(?array &$summary = null, ?float $seconds = null): int
    {
        $state = self::scan_state();
        if (($state['status'] ?? '') !== 'running') {
            self::skip_spam_tasks();
            update_option(
                'jyc_scan',
                [
                    'status' => 'running',
                    'phase' => 'posts',
                    'after' => 0,
                    'objects' => 0,
                    'created' => 0,
                    'existing' => 0,
                    'started_at' => time(),
                ],
                false,
            );
        }
        $state = self::scan_step($seconds ?? PHP_FLOAT_MAX) ?? self::scan_state();
        $summary = [
            'created' => (int) ($state['created'] ?? 0),
            'existing' => (int) ($state['existing'] ?? 0),
            'done' => ($state['status'] ?? '') === 'done',
        ];
        return (int) ($state['objects'] ?? 0);
    }
    /** The current or last historical scan, read past the options cache. */
    public static function scan_state(): ?array
    {
        wp_cache_delete('jyc_scan', 'options');
        $state = get_option('jyc_scan', null);
        return is_array($state) ? $state : null;
    }
    /**
     * Continue a running scan for up to $seconds. Returns the saved state, or null when
     * no scan is running or another process holds the scan lock.
     */
    public static function scan_step(float $seconds): ?array
    {
        global $wpdb;
        if ((self::scan_state()['status'] ?? '') !== 'running') {
            return null;
        }
        $lock = Store::lock_name('scan');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return null;
        }
        try {
            $state = self::scan_state();
            if (($state['status'] ?? '') !== 'running') {
                return $state;
            }
            $deadline = microtime(true) + max(0.0, $seconds);
            // Read-only content scan; draft/private/revision bodies are deliberately not sent to a provider.
            $phases = [
                'posts' => "SELECT ID AS id,post_type AS type FROM {$wpdb->posts} WHERE ((post_type IN ('post','page') AND post_status='publish') OR post_type='attachment') AND ID>%d ORDER BY ID LIMIT 200",
                'comments' => "SELECT comment_ID AS id,'comment' AS type FROM {$wpdb->comments} WHERE comment_approved<>'spam' AND comment_ID>%d ORDER BY comment_ID LIMIT 200",
                'users' => "SELECT ID AS id,'profile' AS type FROM {$wpdb->users} WHERE ID>%d ORDER BY ID LIMIT 200",
            ];
            $order = array_keys($phases);
            while (microtime(true) < $deadline) {
                $rows = $wpdb->get_results($wpdb->prepare($phases[$state['phase']], (int) $state['after']));
                foreach ($rows as $row) {
                    $kind = match ($row->type) {
                        'attachment' => 'attachment',
                        'comment', 'profile' => $row->type,
                        default => 'post',
                    };
                    $created = false;
                    if (self::enqueue($kind, (int) $row->id, 'report', $created) > 0) {
                        ++$state['objects'];
                        ++$state[$created ? 'created' : 'existing'];
                    }
                    $state['after'] = (int) $row->id;
                    if (microtime(true) >= $deadline) {
                        break;
                    }
                }
                if (!$rows) {
                    $next = array_search($state['phase'], $order, true) + 1;
                    if (!isset($order[$next])) {
                        $state['status'] = 'done';
                        $state['finished_at'] = time();
                        update_option('jyc_scan', $state, false);
                        Store::audit('historical_scan_queued', 'site', ['objects' => $state['objects']]);
                        return $state;
                    }
                    $state['phase'] = $order[$next];
                    $state['after'] = 0;
                }
                update_option('jyc_scan', $state, false);
            }
            return $state;
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    public static function chunks(string $text, int $size, int $overlap): array
    {
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        $len = mb_strlen($text, 'UTF-8');
        $chunks = [];
        for ($offset = 0; $offset < $len; $offset += $size - $overlap) {
            $chunks[] = ['offset' => $offset, 'text' => mb_substr($text, $offset, $size, 'UTF-8')];
            if ($offset + $size >= $len) {
                break;
            }
        }
        return $chunks;
    }
    /**
     * How a text field is checked: its moderation service and chunking. UrlRules relies on the
     * same chunking to find the text an older finding came from by its offset.
     *
     * @return array{service: string, size: int, overlap: int}
     */
    public static function text_plan(string $kind, string $field): array
    {
        $service = in_array($field, ['name', 'nickname'], true)
            ? 'nickname_detection_pro'
            : ($kind === 'post'
                ? 'ugc_moderation_byllm'
                : 'comment_detection_pro');
        $long = $service === 'ugc_moderation_byllm';
        return ['service' => $service, 'size' => $long ? 1800 : 550, 'overlap' => $long ? 200 : 50];
    }
    /** Check one text chunk against the local keywords and the provider, adding its findings. */
    private static function check_chunk(
        array &$result,
        string $field,
        array $chunk,
        string $service,
        string $data_id,
    ): void {
        foreach (preg_split('/\R/u', (string) setting('keywords', '')) as $word) {
            $word = trim($word);
            if ($word !== '' && mb_stripos($chunk['text'], $word, 0, 'UTF-8') !== false) {
                $result['findings'][] = [
                    'field' => $field,
                    'offset' => $chunk['offset'],
                    'risk' => 'medium',
                    'labels' => [['label' => 'local_keyword', 'words' => $word]],
                ];
                $result['risk'] = max_risk($result['risk'], 'medium');
            }
        }
        $data = Provider::text($chunk['text'], $service, $data_id);
        ++$result['chunks'];
        $result['risk'] = max_risk($result['risk'], $data['risk']);
        if ($data['risk'] !== 'none') {
            $result['findings'][] =
                ['field' => $field, 'offset' => $chunk['offset'], 'source_urls' => UrlRules::urls($chunk['text'])] +
                $data;
        }
    }
    public static function text_fields(array $fields, string $kind, string $ref): array
    {
        $result = ['risk' => 'none', 'findings' => [], 'chunks' => 0];
        foreach ($fields as $field => $value) {
            if (in_array($kind, ['comment', 'profile'], true) && $field === 'url') {
                continue;
            }
            if ($field === 'unsupported_media') {
                $result['uncovered'][] = '音视频或文档内容未覆盖：' . $value;
                continue;
            }
            ['service' => $service, 'size' => $size, 'overlap' => $overlap] = self::text_plan($kind, $field);
            foreach (self::chunks((string) $value, $size, $overlap) as $index => $chunk) {
                self::check_chunk(
                    $result,
                    $field,
                    $chunk,
                    $service,
                    substr(hash('sha256', "$ref:$field:$index"), 0, 40),
                );
            }
        }
        return UrlRules::apply($result);
    }
    public static function inspect(
        array $snapshot,
        string $kind,
        string $ref,
        array $resume = [],
        ?callable $checkpoint = null,
        float $deadline = PHP_FLOAT_MAX,
        int $object_id = 0,
    ): array {
        $ops = [];
        foreach ($snapshot['fields'] as $field => $value) {
            if (in_array($kind, ['comment', 'profile'], true) && $field === 'url') {
                continue;
            }
            if ($field === 'unsupported_media') {
                $ops[] = ['type' => 'unsupported', 'value' => $value];
                continue;
            }
            ['service' => $service, 'size' => $size, 'overlap' => $overlap] = self::text_plan($kind, $field);
            foreach (self::chunks((string) $value, $size, $overlap) as $chunk) {
                $ops[] = ['type' => 'text', 'field' => $field, 'service' => $service] + $chunk;
            }
        }
        foreach ($snapshot['images'] as $image) {
            $ops[] = ['type' => 'image', 'image' => $image];
        }
        $content_only = in_array($kind, ['comment', 'profile'], true);
        // Removing the website operation shifts the old cursor, especially before comment images.
        if ($content_only && ($resume['inspection_scope'] ?? '') !== 'content-without-website-v1') {
            $resume = [];
        }
        $result = $resume ?: ['risk' => 'none', 'findings' => [], 'chunks' => 0, 'images' => 0, 'cursor' => 0];
        if ($content_only) {
            $result['inspection_scope'] = 'content-without-website-v1';
        }

        if (!empty($snapshot['uncovered'])) {
            $result['uncovered'] = $snapshot['uncovered'];
            $result['risk'] = max_risk($result['risk'], 'medium');
        }
        unset(
            $result['error'],
            $result['pending_error'],
            $result['automatic_retry'],
            $result['next_retry_at'],
            $result['retry_stopped'],
        );
        for ($i = (int) ($result['cursor'] ?? 0); $i < count($ops); ++$i) {
            if (microtime(true) >= $deadline) {
                return $result;
            }
            $op = $ops[$i];
            if ($op['type'] === 'unsupported') {
                $result['uncovered'][] = '音视频或文档内容未覆盖：' . $op['value'];
                $result['risk'] = max_risk($result['risk'], 'medium');
            } elseif ($op['type'] === 'text') {
                self::check_chunk($result, $op['field'], $op, $op['service'], substr(hash('sha256', "$ref:$i"), 0, 40));
            } else {
                $image = $op['image'];
                $data = !empty($image['file'])
                    ? Provider::image_file($image['file'], substr(hash('sha256', "$ref:image:$i"), 0, 40))
                    : self::remote_image(
                        (string) ($image['url'] ?? ''),
                        substr(hash('sha256', "$ref:image:$i"), 0, 40),
                    );
                ++$result['images'];
                if (!empty($data['parts'])) {
                    // Converted, sliced or frame-sampled images say what the check covered.
                    $result['coverage'][] = ['url' => $image['url'] ?? ''] + $data['parts'];
                }
                $result['risk'] = max_risk($result['risk'], $data['risk']);
                if ($data['risk'] !== 'none') {
                    $result['findings'][] = ['field' => 'image', 'url' => $image['url'] ?? ''] + $data;
                }
                if ($data['ocr'] !== '') {
                    $ocr = self::text_fields(['image_ocr' => $data['ocr']], 'comment', "$ref:ocr:$i");
                    $result['risk'] = max_risk($result['risk'], $ocr['risk']);
                    // Record which image the text came from, so review can open just that image.
                    $source = $image['url'] ?? '';
                    $result['findings'] = array_merge(
                        $result['findings'],
                        array_map(
                            static fn($finding) => is_array($finding) ? $finding + ['url' => $source] : $finding,
                            $ocr['url_allowlist']['original_findings'] ?? $ocr['findings'],
                        ),
                    );
                    $result['risk'] = max_risk($result['risk'], $ocr['url_allowlist']['original_risk'] ?? $ocr['risk']);
                    $result['chunks'] += $ocr['chunks'];
                }
            }
            $result['cursor'] = $i + 1;
            if ($checkpoint) {
                $checkpoint($result);
            }
        }
        $result['complete'] = true;
        return UrlRules::apply($result, $snapshot, $kind, UrlRules::admin_author($kind, $object_id));
    }
    /**
     * Check an image referenced by URL. Site uploads served from the OSS static host are read
     * from storage instead of downloaded through the CDN, which timed out under load.
     */
    private static function remote_image(string $url, string $data_id): array
    {
        $copy = Images::stored_copy($url, $temporary);
        if ($copy === null) {
            return Provider::image($url, $data_id);
        }
        try {
            return Provider::image_file($copy, $data_id);
        } finally {
            if ($temporary) {
                @unlink($copy);
            }
        }
    }
    public static function normalize_website_result(array $result, string $kind): array
    {
        if (
            !in_array($kind, ['comment', 'profile'], true) ||
            empty($result['complete']) ||
            !empty($result['error']) ||
            !is_array($result['findings'] ?? null) ||
            !in_array($result['risk'] ?? '', ['none', 'low', 'medium', 'high'], true)
        ) {
            return $result;
        }
        $retained = [];
        $excluded = [];
        foreach ($result['findings'] as $finding) {
            if (is_array($finding) && ($finding['field'] ?? '') === 'url') {
                $excluded[] = $finding;
            } else {
                $retained[] = $finding;
            }
        }
        if (!$excluded) {
            return $result;
        }
        $risk = 'none';
        foreach ($retained as $finding) {
            $risk = max_risk($risk, is_array($finding) ? (string) ($finding['risk'] ?? 'unknown') : 'unknown');
        }
        if (!empty($result['uncovered'])) {
            $risk = max_risk($risk, 'medium');
        }
        $result['website_field_exclusion'] = [
            'previous_risk' => $result['risk'],
            'excluded_findings' => $excluded,
            'corrected_at' => gmdate('c'),
        ];
        $result['findings'] = $retained;
        $result['risk'] = $risk;
        return $result;
    }
    /**
     * @param string $since Only reports written at or after this UTC time. The
     *                      heartbeat passes its previous run, so finished data is not rescanned.
     */
    public static function normalize_website_results(int $limit = 1000, string $since = '1970-01-01 00:00:00'): array
    {
        global $wpdb;
        $table = Store::table('tasks');
        $stats = ['adjusted' => 0, 'cleared' => 0, 'retained_risk' => 0];
        $limit = max(1, min(5000, $limit));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id,kind,result FROM $table WHERE state='done' AND kind IN ('comment','profile') AND updated_at>=%s AND result REGEXP %s AND result NOT LIKE %s ORDER BY id LIMIT %d",
                $since,
                '"field"[[:space:]]*:[[:space:]]*"url"',
                '%"website_field_exclusion"%',
                $limit,
            ),
        );
        $stats['complete'] = count($rows) < $limit;
        foreach ($rows as $row) {
            $old = json_decode($row->result, true);
            if (!is_array($old)) {
                continue;
            }
            $new = self::normalize_website_result($old, $row->kind);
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
            if ($updated === 1) {
                $stats['adjusted']++;
                $stats[$new['risk'] === 'none' ? 'cleared' : 'retained_risk']++;
            }
        }
        if ($stats['adjusted']) {
            Store::audit('website_field_reclassified', 'site', $stats);
        }
        return $stats;
    }
    public static function retry_limit(): int
    {
        return max(0, min(10, (int) setting('review_retry_limit', 5)));
    }
    public static function retryable(string $error): bool
    {
        return !preg_match(
            '/GIF 首版|图片不可读或超过|图片格式[／\/]尺寸不支持|图片地址不是可访问的公网|图片地址返回的不是图片|不支持的云产品/u',
            $error,
        );
    }
    private static function retry_delay(int $failures): int
    {
        $delays = [60, 300, 900, 1800, 3600];
        return $delays[min(4, max(0, $failures - 1))];
    }
    public static function schedule_failed_retries(): int
    {
        global $wpdb;
        if (Worker::config()['paused']) {
            return 0;
        }
        self::skip_spam_tasks();
        $table = Store::table('tasks');
        $count = 0;
        $limit = self::retry_limit();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id,tries,result,available FROM $table WHERE state='error' AND tries<=%d AND (result IS NULL OR result NOT LIKE %s) ORDER BY id LIMIT 100",
                $limit,
                '%"retry_stopped":"input"%',
            ),
        );
        foreach ($rows as $row) {
            $result = json_decode($row->result ?: '{}', true);
            $result = is_array($result) ? $result : [];
            $retryable = self::retryable((string) ($result['error'] ?? ''));
            if (!$retryable) {
                $result['retry_stopped'] = 'input';
                $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE $table SET result=%s WHERE id=%d AND state='error' AND tries=%d",
                        wp_json_encode($result),
                        $row->id,
                        $row->tries,
                    ),
                );
                continue;
            }
            if ($limit === 0) {
                continue;
            }
            $next = max(time(), (int) $row->available);
            $result['automatic_retry'] = true;
            $result['next_retry_at'] = gmdate('c', $next);
            unset($result['retry_stopped']);
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET state='queued',result=%s,available=%d,updated_at=%s WHERE id=%d AND state='error' AND tries=%d",
                    wp_json_encode($result),
                    $next,
                    current_time('mysql', true),
                    $row->id,
                    $row->tries,
                ),
            );
            if ($updated === 1) {
                ++$count;
            }
        }
        return $count;
    }
    /**
     * Publish a post held for its check, once the check passed for its current content.
     * Returns whether it was published (or scheduled).
     *
     * Saving the post again through WordPress replaces or cancels the request, so the intent
     * follows changes made outside the editor (a featured image set in a second write, a rules
     * change): those are checked again rather than leaving the post 待审.
     */
    private static function release(int $id, string $fingerprint): bool
    {
        $snapshot = self::snapshot('post', $id);
        if (
            get_post_status($id) !== 'pending' ||
            !is_array(get_post_meta($id, '_jyc_publication_request', true)) ||
            !$snapshot ||
            self::fingerprint($snapshot) !== $fingerprint
        ) {
            return false;
        }
        $status = get_post($id)->post_date_gmt > gmdate('Y-m-d H:i:s') ? 'future' : 'publish';
        self::$applying = true;
        try {
            $updated = wp_update_post(['ID' => $id, 'post_status' => $status], true);
            if (is_wp_error($updated)) {
                throw new \RuntimeException('检查通过，但发布未完成，请在文章编辑页重试。');
            }
            delete_post_meta($id, '_jyc_publication_request');
            self::invalidate('post', $id);
        } finally {
            self::$applying = false;
        }
        return true;
    }
    /**
     * A held post is never left 待审 after its check passed: posts whose release was missed
     * (the plugin was off when the check finished, or publishing failed) are released here.
     */
    public static function release_passed(): int
    {
        global $wpdb;
        if (!enabled()) {
            return 0;
        }
        $table = Store::table('tasks');
        // Held posts whose latest check is finished and clean; a queued recheck still decides.
        $candidates = $wpdb->get_results(
            "SELECT p.ID AS id,t.fingerprint FROM {$wpdb->posts} p " .
                "INNER JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_jyc_publication_request' " .
                "INNER JOIN $table t ON t.id=(SELECT MAX(id) FROM $table WHERE kind='post' AND object_id=p.ID AND state IN ('queued','running','done','error')) " .
                "WHERE p.post_status='pending' AND p.post_type IN ('post','page') AND t.state='done' AND t.review_risk='none' ORDER BY p.ID LIMIT 20",
        );
        $released = 0;
        foreach ($candidates as $candidate) {
            try {
                $released += (int) self::release((int) $candidate->id, $candidate->fingerprint);
            } catch (\Throwable $e) {
                // Tried again on the next heartbeat.
            }
        }
        return $released;
    }
    public static function work(int $seconds = 20, ?int $preferred_slot = null): int
    {
        Store::maybe_upgrade();
        // A historical scan started from the admin screen continues here in the background.
        self::scan_step(min(10.0, $seconds / 2));
        self::schedule_failed_retries();
        if (Worker::acquire($preferred_slot) === null) {
            return 0;
        }
        try {
            return self::work_batch($seconds);
        } finally {
            Worker::release();
        }
    }
    /**
     * The oldest claimable task, live publication checks first.
     * Each lookup walks the claim (state,mode,id) index instead of sorting the whole ready set.
     */
    public static function next_task_id(int $now): int
    {
        global $wpdb;
        $table = Store::table('tasks');
        foreach (['live', 'report'] as $mode) {
            $queued = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM $table WHERE state='queued' AND mode=%s AND available<=%d ORDER BY id LIMIT 1",
                    $mode,
                    $now,
                ),
            );
            $expired = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM $table WHERE state='running' AND mode=%s AND lease_until<%d ORDER BY id LIMIT 1",
                    $mode,
                    $now,
                ),
            );
            $ids = array_filter([$queued, $expired]);
            if ($ids) {
                return min($ids);
            }
        }
        return 0;
    }
    private static function work_batch(int $seconds): int
    {
        global $wpdb;
        $table = Store::table('tasks');
        $deadline = microtime(true) + max(1, min(45, $seconds));
        $count = 0;
        Store::cleanup();
        while (microtime(true) < $deadline) {
            if (!Worker::admitted()) {
                break;
            }
            $now = time();
            $task_id = self::next_task_id($now);
            if (!$task_id) {
                break;
            }
            $claim = bin2hex(random_bytes(16));
            $locked = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET state='running',lease_until=%d,claim_token=%s WHERE id=%d AND ((state='queued' AND available<=%d) OR (state='running' AND lease_until<%d))",
                    $now + 600,
                    $claim,
                    $task_id,
                    $now,
                    $now,
                ),
            );
            if ($locked !== 1) {
                continue;
            }
            $task = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $task_id));
            try {
                $spam = static fn() => $task->kind === 'comment' && self::is_spam_comment((int) $task->object_id);
                $snapshot = self::snapshot($task->kind, (int) $task->object_id);
                if ($spam()) {
                    $result = self::spam_result();
                    $state = 'skipped';
                } elseif (!$snapshot) {
                    $result = ['risk' => 'none', 'note' => '对象已删除'];
                    $state = 'removed';
                } elseif (self::fingerprint($snapshot) !== $task->fingerprint) {
                    $result = ['risk' => 'unknown', 'note' => '内容已变更，已排入新任务'];
                    $state = 'stale';
                    self::enqueue($task->kind, (int) $task->object_id, $task->mode);
                } else {
                    $resume = json_decode($task->result ?: '{}', true);
                    if (!isset($resume['cursor'])) {
                        $resume = [];
                    }
                    $checkpoint = static function (array $progress) use ($wpdb, $table, $task, $claim) {
                        $saved = self::save_claimed($task, $claim, $progress, ['lease_until' => ['%d', time() + 600]]);
                        if (
                            $saved === false ||
                            (string) $wpdb->get_var(
                                $wpdb->prepare("SELECT claim_token FROM $table WHERE id=%d", $task->id),
                            ) !== $claim
                        ) {
                            throw new \RuntimeException('任务进度无法保存或任务已被其他进程接管。');
                        }
                    };
                    $result = self::inspect(
                        $snapshot,
                        $task->kind,
                        'task:' . $task->id,
                        $resume,
                        $checkpoint,
                        $deadline,
                        (int) $task->object_id,
                    );
                    $current = self::snapshot($task->kind, (int) $task->object_id);
                    if ($spam()) {
                        $result = self::spam_result();
                        $state = 'skipped';
                    } elseif (!$current || self::fingerprint($current) !== $task->fingerprint) {
                        $state = 'stale';
                        $result['note'] = '检测期间内容已变更，结果不放行';
                        self::enqueue($task->kind, (int) $task->object_id, $task->mode);
                    } else {
                        $state = !empty($result['complete']) ? 'done' : 'queued';
                    }
                }
                $saved = self::save_claimed($task, $claim, $result, [
                    'state' => ['%s', $state],
                    'lease_until' => ['%d', 0],
                    'updated_at' => ['%s', current_time('mysql', true)],
                ]);
                if (
                    $saved === 1 &&
                    $state === 'done' &&
                    $task->mode === 'live' &&
                    $task->kind === 'post' &&
                    enabled() &&
                    $result['risk'] === 'none'
                ) {
                    self::release((int) $task->object_id, $task->fingerprint);
                }
                ++$count;
            } catch (\Throwable $e) {
                if ($spam()) {
                    self::skip_spam_tasks((int) $task->object_id);
                    ++$count;
                    continue;
                }
                $tries = (int) $task->tries + 1;
                $progress =
                    json_decode(
                        (string) $wpdb->get_var(
                            $wpdb->prepare(
                                "SELECT result FROM $table WHERE id=%d AND claim_token=%s",
                                $task->id,
                                $claim,
                            ),
                        ),
                        true,
                    ) ?:
                    [];
                $progress['error'] = $e->getMessage();
                $progress['pending_error'] = true;
                $retryable = self::retryable($e->getMessage());
                $automatic = $retryable && $tries <= self::retry_limit();
                $next = time() + self::retry_delay($tries);
                $progress['automatic_retry'] = $automatic;
                if ($automatic) {
                    $progress['next_retry_at'] = gmdate('c', $next);
                    unset($progress['retry_stopped']);
                } else {
                    $progress['retry_stopped'] = $retryable ? 'limit' : 'input';
                    unset($progress['next_retry_at']);
                }
                self::save_claimed($task, $claim, $progress, [
                    'state' => ['%s', $automatic ? 'queued' : 'error'],
                    'tries' => ['%d', $tries],
                    'available' => ['%d', $automatic ? $next : 0],
                    'lease_until' => ['%d', 0],
                    'updated_at' => ['%s', current_time('mysql', true)],
                ]);
                ++$count;
            }
        }
        return $count;
    }
    /**
     * Save a claimed task's result, keeping any human decision already recorded on it, plus
     * the given column changes. Returns the affected row count, or false on a database error.
     *
     * @param array<string, array{0: string, 1: mixed}> $set Column => [placeholder, value].
     */
    private static function save_claimed(object $task, string $claim, array $result, array $set): int|false
    {
        global $wpdb;
        $json = wp_json_encode($result);
        // result first: MySQL applies assignments in order, and KEEP_REVIEW reads the stored row.
        $sql = 'UPDATE ' . Store::table('tasks') . ' SET result=' . self::KEEP_REVIEW;
        $args = [$json, $json];
        foreach ($set as $column => [$placeholder, $value]) {
            $sql .= ",$column=$placeholder";
            $args[] = $value;
        }
        return $wpdb->query(
            $wpdb->prepare($sql . ' WHERE id=%d AND claim_token=%s', ...$args, ...[(int) $task->id, $claim]),
        );
    }
    public static function post_guard(array $data, array $postarr, array $raw, bool $update): array
    {
        if (
            !enabled() ||
            self::$applying ||
            !in_array($data['post_type'], ['post', 'page'], true) ||
            !in_array($data['post_status'], ['publish', 'future'], true)
        ) {
            return $data;
        }
        $old = $update ? get_post((int) ($postarr['ID'] ?? 0)) : null;
        $changed = !$old || $old->post_status !== 'publish';
        foreach (['post_title', 'post_content', 'post_excerpt'] as $key) {
            if (!$old || wp_unslash($data[$key]) !== $old->$key) {
                $changed = true;
            }
        }
        if ($changed) {
            $target = $data['post_status'];
            $data['post_status'] = 'pending';
            self::$publication_requests[
                self::publication_key((int) ($postarr['ID'] ?? 0), wp_unslash($data))
            ] = $target;
        }
        return $data;
    }
    private static function publication_key(int $id, array $data): string
    {
        return $id .
            ':' .
            hash(
                'sha256',
                wp_json_encode([
                    $data['post_type'] ?? '',
                    $data['post_title'] ?? '',
                    $data['post_content'] ?? '',
                    $data['post_excerpt'] ?? '',
                ]),
            );
    }
    public static function post_saved(int $id, \WP_Post $post, bool $update = false, ?\WP_Post $before = null): void
    {
        if (!enabled() || self::$applying || !in_array($post->post_type, ['post', 'page'], true)) {
            return;
        }
        $fields = $post->to_array();
        $key = self::publication_key($id, $fields);
        // The block editor saves legacy meta boxes in a second request right after publishing,
        // and other plugins save posts too. A save that changes neither status nor content is
        // no decision about publishing: the request and its check stand.
        if (
            $before &&
            $before->post_status === 'pending' &&
            $post->post_status === 'pending' &&
            !isset(self::$publication_requests[$key]) &&
            !isset(self::$republishing[$id]) &&
            self::publication_key($id, $before->to_array()) === $key &&
            is_array(get_post_meta($id, '_jyc_publication_request', true))
        ) {
            return;
        }
        $new_key = self::publication_key(0, $fields);
        $target = self::$publication_requests[$key] ?? (self::$publication_requests[$new_key] ?? null);
        unset(self::$publication_requests[$key], self::$publication_requests[$new_key]);
        if (!$target && $post->post_status === 'pending' && isset(self::$republishing[$id])) {
            $target = 'publish';
        }
        if ($post->post_status === 'pending' && $target) {
            update_post_meta($id, '_jyc_publication_request', [
                'target' => $target,
                'fingerprint' => self::fingerprint(self::snapshot('post', $id)),
            ]);
        } else {
            delete_post_meta($id, '_jyc_publication_request');
        }
        if ($post->post_status === 'pending') {
            $task_id = self::enqueue('post', $id, 'live');
            // A repeated publish request may reuse an already completed content fingerprint.
            if ($target) {
                global $wpdb;
                $wpdb->query(
                    $wpdb->prepare(
                        'UPDATE ' .
                            Store::table('tasks') .
                            " SET state='queued',result=NULL,tries=0,available=%d WHERE id=%d AND state IN ('done','error')",
                        time(),
                        $task_id,
                    ),
                );
            }
        }
    }
    /**
     * What the editor shows after a publish click: whether the held post is still being
     * checked, was published, or stays 待审 for a person, with a sentence saying why.
     */
    public static function publication_state(int $id): array
    {
        $status = (string) get_post_status($id);
        $request = get_post_meta($id, '_jyc_publication_request', true);
        if ($status === 'publish' || $status === 'future') {
            return [
                'state' => $status === 'publish' ? 'published' : 'scheduled',
                'message' => $status === 'publish' ? '检查通过，文章已发布。' : '检查通过，文章将按设定时间发布。',
                'link' => $status === 'publish' ? (string) get_permalink($id) : '',
            ];
        }
        if ($status !== 'pending' || !is_array($request)) {
            return ['state' => 'none'];
        }
        $task = self::current_task('post', $id);
        $result = $task ? Presentation::display_result($task) : [];
        $reasons = static fn(): string => implode('；', array_slice(Presentation::explanations($result), 0, 3));
        if ($task && $task->state === 'done' && ($result['risk'] ?? '') !== 'none') {
            $why = $reasons();
            return [
                'state' => 'review',
                'message' => '检查发现需要人工复核的内容，文章保持待审。' . ($why !== '' ? $why : ''),
            ];
        }
        if ($task && $task->state === 'error') {
            $why = $reasons();
            return ['state' => 'failed', 'message' => '检查未完成，文章保持待审。' . ($why !== '' ? $why : '')];
        }
        return [
            'state' => 'checking',
            'message' => setting('queue_paused', false)
                ? '检查队列已暂停，文章保持待审；恢复后会自动检查，通过即发布。'
                : ($task && $task->state === 'done'
                    ? '检查通过，正在发布…'
                    : ($task && !empty($result['error'])
                        ? '检查暂时没有完成，系统会自动重试，通过后自动发布。'
                        : '正在检查标题、摘要、正文和图片，通过后自动发布。')),
        ];
    }
    public static function current_task(string $kind, int $id, bool $live_only = false): ?object
    {
        global $wpdb;
        $snapshot = self::snapshot($kind, $id);
        if (!$snapshot) {
            return null;
        }
        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' .
                    Store::table('tasks') .
                    ' WHERE kind=%s AND object_id=%d AND fingerprint=%s' .
                    ($live_only ? " AND mode='live'" : '') .
                    ' ORDER BY id DESC LIMIT 1',
                $kind,
                $id,
                self::fingerprint($snapshot),
            ),
        );
    }
    private static function clean_task(?object $task): bool
    {
        $result = $task ? json_decode($task->result ?: '{}', true) : [];
        return $task &&
            $task->state === 'done' &&
            ($result['risk'] ?? '') === 'none' &&
            !empty($result['complete']) &&
            empty($result['error']);
    }
    public static function publish_scheduled(int $id): void
    {
        $post = get_post($id);
        if (
            !enabled() ||
            !$post ||
            !in_array($post->post_type, ['post', 'page'], true) ||
            $post->post_status !== 'future' ||
            strtotime($post->post_date_gmt . ' UTC') > time()
        ) {
            check_and_publish_future_post($id);
            return;
        }
        $task = self::current_task('post', $id, true);
        $result = $task ? json_decode($task->result ?: '{}', true) : [];
        $manual =
            $task &&
            $task->state === 'done' &&
            ($result['manual']['action'] ?? '') === 'approve' &&
            !empty($result['manual']['reason']);
        if (self::clean_task($task) || $manual) {
            check_and_publish_future_post($id);
            return;
        }
        wp_update_post(['ID' => $id, 'post_status' => 'publish']);
    }
    public static function comment_update(array $data, array $old, array $raw): array
    {
        if (!enabled() || self::$applying) {
            return $data;
        }
        if ((string) ($data['comment_approved'] ?? ($old['comment_approved'] ?? '')) === 'spam') {
            return $data;
        }
        $changed = false;
        foreach (['comment_content', 'comment_author', 'comment_author_url'] as $key) {
            if (isset($data[$key]) && wp_unslash($data[$key]) !== ($old[$key] ?? '')) {
                $changed = true;
            }
        }
        if ($changed) {
            $data['comment_approved'] = 0;
        }
        // Match core's explicit moderator approval from list, bulk, edit and REST screens.
        if ((string) ($data['comment_approved'] ?? '') === '1' && !current_user_can('moderate_comments')) {
            if (!self::clean_task(self::current_task('comment', (int) ($old['comment_ID'] ?? 0)))) {
                $data['comment_approved'] = 0;
            }
        }
        return $data;
    }
    /**
     * People who may use the media library are not stopped by the check: the new attachment is
     * queued by add_attachment and a risk is reported afterwards (see Admin::attachment_notice).
     */
    private static function trusted_uploader(): bool
    {
        return current_user_can('upload_files') || (defined('WP_CLI') && \WP_CLI);
    }
    /** Front-end uploads, such as a visitor's avatar, may never become attachments: check them before they are stored. */
    public static function upload_guard(array $file): array
    {
        $type = wp_check_filetype($file['name'] ?? '')['type'] ?? '';
        if (
            !enabled() ||
            self::trusted_uploader() ||
            !empty($file['error']) ||
            (!str_starts_with((string) $type, 'image/') &&
                !str_starts_with((string) ($file['type'] ?? ''), 'image/') &&
                !@getimagesize($file['tmp_name'] ?? ''))
        ) {
            return $file;
        }
        try {
            $result = Provider::image_file($file['tmp_name'], 'upload-' . bin2hex(random_bytes(10)));
            $ocr = self::text_fields(['image_ocr' => $result['ocr']], 'comment', 'upload-ocr');
            if ($result['risk'] !== 'none' || $ocr['risk'] !== 'none') {
                throw new \RuntimeException('图片或图中文字需要人工复核，暂不上传。');
            }
        } catch (\Throwable $e) {
            $file['error'] = '内容审核：' . $e->getMessage();
        }
        return $file;
    }
    /**
     * Check changed public profile text.
     *
     * @return string 'clean', 'risk' or 'unavailable' (the check itself failed).
     */
    private static function profile_verdict(array $fields, string $ref): string
    {
        $pending = [];
        foreach ($fields as $field => $value) {
            if (!isset(self::$clean_profile_values[hash('sha256', $field . "\0" . $value)])) {
                $pending[$field] = $value;
            }
        }
        if (!$pending) {
            return 'clean';
        }
        try {
            if (self::text_fields($pending, 'profile', $ref)['risk'] !== 'none') {
                return 'risk';
            }
        } catch (\Throwable $e) {
            return 'unavailable';
        }
        // The profile screen checks before saving; the save hooks must not call the provider again.
        foreach ($pending as $field => $value) {
            self::$clean_profile_values[hash('sha256', $field . "\0" . $value)] = true;
        }
        return 'clean';
    }
    /** Check a proposed public name; returns 'clean', 'risk' or 'unavailable'. */
    public static function check_public_name(string $name): string
    {
        return self::profile_verdict(['name' => $name], 'register-name');
    }
    private static function profile_message(string $verdict): string
    {
        return $verdict === 'risk'
            ? '你修改的昵称、显示名称或个人说明需要人工复核，本次修改未保存，已保留原资料。请调整后再保存。'
            : '内容检查暂时不可用，本次资料修改未保存，已保留原资料。请稍后重试。';
    }
    /** Tell the account owner on their next admin page view that a change was not saved. */
    private static function profile_notice(int $user_id, string $verdict): void
    {
        set_transient('jyc_profile_notice_' . $user_id, self::profile_message($verdict), DAY_IN_SECONDS);
    }
    /** Profile screens: refuse the save with a visible error instead of reverting it silently. */
    public static function profile_errors(\WP_Error $errors, bool $update, \stdClass $user): void
    {
        if (!enabled() || self::$applying || $errors->has_errors()) {
            return;
        }
        $old = $update ? get_userdata((int) $user->ID) : null;
        $fields = [];
        foreach (
            ['display_name' => 'name', 'nickname' => 'nickname', 'description' => 'description']
            as $key => $label
        ) {
            $value = (string) ($user->$key ?? '');
            if ($value !== '' && (!$old || $value !== (string) $old->$key)) {
                $fields[$label] = $value;
            }
        }
        if (!$fields) {
            return;
        }
        $verdict = self::profile_verdict($fields, 'profile-form');
        if ($verdict !== 'clean') {
            if ($verdict === 'unavailable') {
                Store::audit('profile_held', 'user:' . (int) ($user->ID ?? 0));
            }
            $errors->add(
                $verdict === 'risk' ? 'jyc_profile_review' : 'jyc_profile_unavailable',
                self::profile_message($verdict),
            );
        }
    }
    public static function profile_data(array $data, bool $update, ?int $id, array $raw): array
    {
        if (!enabled() || self::$applying) {
            return $data;
        }
        $old = $id ? get_userdata($id) : null;
        $fields = [];
        foreach (['display_name' => 'name', 'user_url' => 'url'] as $key => $label) {
            if (!$old || $data[$key] !== $old->$key) {
                $fields[$label] = $data[$key];
            }
        }
        if (!$fields) {
            return $data;
        }
        $verdict = self::profile_verdict($fields, 'profile-save');
        if ($verdict === 'clean') {
            return $data;
        }
        if ($verdict === 'unavailable') {
            Store::audit('profile_held', 'user:' . ($id ?? 0));
        }
        if ($id) {
            self::profile_notice($id, $verdict);
        }
        $data['display_name'] = $old ? $old->display_name : '读者' . strtoupper(bin2hex(random_bytes(3)));
        $data['user_url'] = $old ? $old->user_url : '';
        return $data;
    }
    public static function profile_meta(array $meta, \WP_User $user, bool $update, array $raw): array
    {
        if (!enabled() || self::$applying) {
            return $meta;
        }
        foreach (['nickname', 'description'] as $key) {
            $old = $update ? (string) get_user_meta($user->ID, $key, true) : '';
            if (!isset($meta[$key]) || $meta[$key] === $old || $meta[$key] === '') {
                continue;
            }
            $verdict = self::profile_verdict([$key => $meta[$key]], 'profile-meta');
            if ($verdict === 'clean') {
                continue;
            }
            if ($verdict === 'unavailable') {
                Store::audit('profile_meta_held', 'user:' . $user->ID, ['field' => $key]);
            }
            if ($update) {
                self::profile_notice($user->ID, $verdict);
            }
            $meta[$key] = $old;
        }
        return $meta;
    }
    public static function invalidate(string $kind, int $id): void
    {
        if ($kind === 'comment') {
            clean_comment_cache($id);
            $post_id = (int) get_comment($id)->comment_post_ID;
            clean_post_cache($post_id);
            $url = get_permalink($post_id);
        } else {
            clean_post_cache($id);
            $url = get_permalink($id);
        }
        do_action('compliance_content_changed', $kind, $id, $url);
        Store::audit('origin_cache_invalidated', "$kind:$id");
    }
    /** Change one public name; preserve content, publication state and original audit evidence. */
    public static function rename(object $task, string $name, string $reason): int
    {
        if (!current_user_can('manage_options')) {
            throw new \RuntimeException('无权修改公开名称。');
        }
        if ($task->state !== 'done' || !in_array($task->kind, ['comment', 'profile'], true)) {
            throw new \RuntimeException('此条目暂不能直接改名，请等待检查完成或打开原编辑器。');
        }
        if (!current_user_can($task->kind === 'profile' ? 'edit_user' : 'edit_comment', (int) $task->object_id)) {
            throw new \RuntimeException('无权修改公开名称。');
        }
        if ($task->kind === 'comment' && self::is_spam_comment((int) $task->object_id)) {
            throw new \RuntimeException('垃圾评论无需在这里处理。');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 100 || sanitize_text_field($name) !== $name) {
            throw new \RuntimeException('请填写 1–100 个字的纯文本名称。');
        }
        $snapshot = self::snapshot($task->kind, (int) $task->object_id);
        if (!$snapshot || self::fingerprint($snapshot) !== $task->fingerprint) {
            throw new \RuntimeException('内容已被修改，请刷新后处理最新记录。');
        }
        $old = ['name' => $snapshot['fields']['name']];
        if ($task->kind === 'profile') {
            $old['nickname'] = $snapshot['fields']['nickname'];
        }
        if ($old['name'] === $name && ($task->kind !== 'profile' || $old['nickname'] === $name)) {
            throw new \RuntimeException('名称没有变化。');
        }
        // Validate the proposed name before writing; failed cloud checks must leave original fields intact.
        if (self::text_fields(['name' => $name], $task->kind, 'manual-name:' . $task->object_id)['risk'] !== 'none') {
            throw new \RuntimeException('这个名称仍有风险提示，请换一个名称后再保存。');
        }
        $current = self::snapshot($task->kind, (int) $task->object_id);
        if (!$current || self::fingerprint($current) !== $task->fingerprint) {
            throw new \RuntimeException('检查名称期间内容发生了变化，请刷新后重试。');
        }
        $previous = $task->kind === 'comment' ? (string) get_comment($task->object_id)->comment_approved : '';
        self::$applying = true;
        try {
            if ($task->kind === 'comment') {
                $saved = wp_update_comment(
                    [
                        'comment_ID' => (int) $task->object_id,
                        'comment_author' => wp_slash($name),
                        'comment_approved' => $previous,
                    ],
                    true,
                );
                if (is_wp_error($saved)) {
                    throw new \RuntimeException('名称未保存，请稍后重试。');
                }
                $comment = get_comment($task->object_id);
                if ($comment->comment_author !== $name || (string) $comment->comment_approved !== $previous) {
                    throw new \RuntimeException('保存结果未通过核对，请刷新检查。');
                }
                self::invalidate('comment', (int) $task->object_id);
            } else {
                $saved = wp_update_user(['ID' => (int) $task->object_id, 'display_name' => $name, 'nickname' => $name]);
                if (is_wp_error($saved)) {
                    throw new \RuntimeException('名称未保存，请稍后重试。');
                }
                $user = get_userdata($task->object_id);
                if ($user->display_name !== $name || $user->nickname !== $name) {
                    throw new \RuntimeException('名称未通过资料保存检查，请刷新后重试。');
                }
            }
        } finally {
            self::$applying = false;
        }
        $action = 'rename';
        $new_fingerprint = self::fingerprint(self::snapshot($task->kind, (int) $task->object_id));
        Store::audit('manual_' . $action, $task->kind . ':' . $task->object_id, [
            'task' => (int) $task->id,
            'reason' => $reason,
            'original' => $old,
            'new_name' => $name,
            'fingerprint' => $task->fingerprint,
            'new_fingerprint' => $new_fingerprint,
            'previous_state' => $previous,
        ]);
        global $wpdb;
        $table = Store::table('tasks');
        $result = json_decode($task->result ?: '{}', true) ?: [];
        $result['manual'] = ['action' => $action, 'reason' => $reason, 'at' => gmdate('c')];
        $wpdb->update(
            $table,
            ['state' => 'stale', 'result' => wp_json_encode($result), 'updated_at' => current_time('mysql', true)],
            ['id' => (int) $task->id],
        );
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table SET state='stale',claim_token='',lease_until=0,updated_at=%s WHERE kind=%s AND object_id=%d AND fingerprint=%s AND state IN ('queued','running','done','error')",
                current_time('mysql', true),
                $task->kind,
                $task->object_id,
                $task->fingerprint,
            ),
        );
        $next = self::enqueue($task->kind, (int) $task->object_id, 'report');
        if (!$next) {
            throw new \RuntimeException('名称已保存，但重新检查未能排队，请重新扫描此条内容。');
        }
        return $next;
    }
    /** Requeue one failed check from the review dialog, with a fresh retry budget. */
    public static function retry_task(object $task): void
    {
        global $wpdb;
        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' .
                    Store::table('tasks') .
                    " SET state='queued',tries=0,available=%d,claim_token='',lease_until=0,updated_at=%s WHERE id=%d AND state='error'",
                time(),
                current_time('mysql', true),
                $task->id,
            ),
        );
        if ($updated !== 1) {
            throw new \RuntimeException('这条检查已在重新进行或已更新，请刷新后查看。');
        }
        Store::audit('manual_retry', $task->kind . ':' . $task->object_id, ['task' => (int) $task->id]);
    }
    /** Update only the review decision, preserving each report's original machine evidence. */
    private static function record_review(string $kind, int $id, string $fingerprint, array $manual): void
    {
        global $wpdb;
        $table = Store::table('tasks');
        $saved = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table SET result=JSON_SET(IF(JSON_VALID(result),result,'{}'),'$.manual',JSON_EXTRACT(%s,'$')),updated_at=%s WHERE kind=%s AND object_id=%d AND fingerprint=%s AND state IN ('done','queued','running','error')",
                wp_json_encode($manual),
                current_time('mysql', true),
                $kind,
                $id,
                $fingerprint,
            ),
        );
        if ($saved === false) {
            throw new \RuntimeException('内容操作已执行，但复核记录未保存，请刷新核对后重试。');
        }
    }
    /**
     * The status a hidden post or comment had before the plugin hid it, when the latest hide
     * record matches this check's content; null when there is nothing to restore.
     */
    public static function hidden_state(object $task): ?string
    {
        global $wpdb;
        $detail = json_decode(
            (string) $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT detail FROM ' .
                        Store::table('audit') .
                        " WHERE object_ref=%s AND event='manual_hide' ORDER BY id DESC LIMIT 1",
                    $task->kind . ':' . $task->object_id,
                ),
            ) ?:
            '{}',
            true,
        );
        return ($detail['fingerprint'] ?? '') === $task->fingerprint && isset($detail['previous_state'])
            ? (string) $detail['previous_state']
            : null;
    }
    public static function dispose(object $task, string $action, string $reason): void
    {
        if ($task->kind === 'comment' && self::is_spam_comment((int) $task->object_id)) {
            throw new \RuntimeException('此评论已标记为垃圾评论，请在 WordPress 评论管理中恢复后再复核。');
        }
        if (trim($reason) === '') {
            $reason = match ($action) {
                'acknowledge' => '管理员标记为已复核。',
                'hide' => '管理员手动隐藏内容。',
                'restore' => '管理员手动恢复内容。',
                'approve' => '管理员手动批准公开。',
                default => '',
            };
        }
        $snapshot = self::snapshot($task->kind, (int) $task->object_id);
        if (!$snapshot || self::fingerprint($snapshot) !== $task->fingerprint) {
            throw new \RuntimeException('对象内容已变更，请重新扫描后处理。');
        }
        $previous =
            $task->kind === 'comment'
                ? (string) get_comment($task->object_id)->comment_approved
                : ($task->kind === 'post'
                    ? get_post_status($task->object_id)
                    : '');
        self::$applying = true;
        try {
            if ($action === 'hide' && $task->kind === 'comment') {
                wp_set_comment_status((int) $task->object_id, 'hold');
                self::invalidate('comment', (int) $task->object_id);
            } elseif ($action === 'hide' && $task->kind === 'post') {
                wp_update_post(['ID' => (int) $task->object_id, 'post_status' => 'draft']);
                self::invalidate('post', (int) $task->object_id);
            } elseif ($action === 'approve' && $task->kind === 'comment') {
                wp_set_comment_status((int) $task->object_id, 'approve');
                self::invalidate('comment', (int) $task->object_id);
            } elseif ($action === 'approve' && $task->kind === 'post') {
                wp_update_post(['ID' => (int) $task->object_id, 'post_status' => 'publish']);
                self::invalidate('post', (int) $task->object_id);
            } elseif ($action === 'restore' && in_array($task->kind, ['post', 'comment'], true)) {
                $restore_to = self::hidden_state($task);
                if ($restore_to === null) {
                    throw new \RuntimeException('没有与当前内容匹配的隐藏记录。');
                }
                if ($task->kind === 'post') {
                    wp_update_post(['ID' => (int) $task->object_id, 'post_status' => $restore_to]);
                } else {
                    wp_set_comment_status(
                        (int) $task->object_id,
                        $restore_to === '1' ? 'approve' : ($restore_to === '0' ? 'hold' : $restore_to),
                    );
                }
                self::invalidate($task->kind, (int) $task->object_id);
            } elseif ($action !== 'acknowledge') {
                throw new \RuntimeException('此对象请在原编辑器修改；图片需另处理 OSS 原件、缩略图和 CDN。');
            }
        } finally {
            self::$applying = false;
        }
        if ($task->kind === 'post' && in_array($action, ['hide', 'approve', 'restore'], true)) {
            delete_post_meta((int) $task->object_id, '_jyc_publication_request');
        }
        Store::audit('manual_' . $action, $task->kind . ':' . $task->object_id, [
            'task' => (int) $task->id,
            'reason' => $reason,
            'fingerprint' => $task->fingerprint,
            'previous_state' => $previous,
        ]);
        self::record_review($task->kind, (int) $task->object_id, $task->fingerprint, [
            'action' => $action,
            'reason' => $reason,
            'at' => gmdate('c'),
            'resolved' => !($action === 'hide' && $reason === self::TEMPORARY_HIDE_REASON),
        ]);
    }
}
