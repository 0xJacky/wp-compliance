<?php

namespace Compliance;

defined('ABSPATH') || exit();

final class Admin
{
    private static array $settings_errors = [];
    private const SETTINGS_LABELS = [
        'enabled' => '启用服务',
        'worker_parallelism' => '同时检查数',
        'worker_interval' => '批间隔',
        'review_retry_limit' => '自动重试次数',
        'aliyun_access_key_id' => 'AccessKey ID',
        'aliyun_access_key_secret' => 'AccessKey Secret',
        'aliyun_security_token' => '临时令牌',
        'phone_encryption_key' => '手机号加密密钥',
        'sms_sign' => '短信签名',
        'sms_template' => '短信模板编号',
        'sms_daily_limit' => '每日短信上限',
        'privacy_page' => '隐私政策页面',
        'keywords' => '补充审核关键词',
        'url_allowlist' => '网址白名单',
        'ignore_admin_urls' => '管理员内容的引流与误报',
    ];
    public static function boot(): void
    {
        add_action(
            'admin_menu',
            static function () {
                $page = is_string($_GET['page'] ?? null) ? sanitize_key($_GET['page']) : '';
                if (current_user_can('manage_options') && str_ends_with($page, '-compliance')) {
                    wp_safe_redirect(
                        add_query_arg(['page' => 'compliance'] + self::context($_GET), admin_url('admin.php')),
                        302,
                    );
                    exit();
                }
            },
            0,
        );
        add_action('admin_menu', static function () {
            add_menu_page(
                '认证与内容审核',
                '认证与审核',
                'manage_options',
                'compliance',
                [self::class, 'page'],
                'dashicons-shield',
                81,
            );
        });
        add_action('admin_post_jyc_action', [self::class, 'action']);
        add_action('wp_ajax_jyc_admin_snapshot', [self::class, 'snapshot']);
        add_action('wp_ajax_jyc_native_review', [self::class, 'native_snapshot']);
        add_action('wp_ajax_jyc_publication_state', [self::class, 'publication_state']);
        add_action('enqueue_block_editor_assets', static function () {
            $screen = get_current_screen();
            if (!enabled() || !$screen || $screen->base !== 'post' || !in_array($screen->post_type, ['post', 'page'], true)) {
                return;
            }
            wp_enqueue_script('jyc-editor', asset_url('editor.js'), ['wp-data', 'wp-notices', 'wp-api-fetch', 'wp-editor'], VERSION, true);
            wp_localize_script('jyc-editor', 'jycEditor', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('jyc_publication_state'),
                'reviewUrl' => current_user_can('manage_options')
                    ? admin_url('admin.php?page=compliance&tab=tasks&view=issues')
                    : '',
            ]);
        });
        add_action('admin_footer', [self::class, 'native_shell']);
        add_action('admin_enqueue_scripts', static function ($hook) {
            if (
                $hook === 'toplevel_page_compliance' ||
                (enabled() &&
                    in_array($hook, ['edit-comments.php', 'comment.php', 'post.php', 'post-new.php', 'edit.php'], true))
            ) {
                wp_enqueue_style('jyc-admin', asset_url('admin.css'), [], VERSION);
            }
            if (
                $hook === 'toplevel_page_compliance' ||
                (enabled() &&
                    current_user_can('manage_options') &&
                    in_array($hook, ['edit-comments.php', 'comment.php', 'post.php', 'post-new.php', 'edit.php'], true))
            ) {
                wp_enqueue_script('jyc-admin', asset_url('admin.js'), [], VERSION, true);
                wp_localize_script('jyc-admin', 'jycAdmin', [
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('jyc_admin'),
                ]);
            }
        });
        add_filter('manage_edit-comments_columns', static function ($columns) {
            if (enabled()) {
                $columns['jyc_review'] = '内容检查';
            }
            return $columns;
        });
        add_action(
            'manage_comments_custom_column',
            static function ($column, $id) {
                if ($column === 'jyc_review') {
                    self::native_review('comment', (int) $id);
                }
            },
            10,
            2,
        );
        foreach (['post', 'page'] as $type) {
            add_filter('manage_' . $type . '_posts_columns', static function ($columns) {
                if (enabled()) {
                    $columns['jyc_review'] = '发布前审核';
                }
                return $columns;
            });
        }
        foreach (['manage_posts_custom_column', 'manage_pages_custom_column'] as $hook) {
            add_action(
                $hook,
                static function ($column, $id) {
                    if ($column === 'jyc_review') {
                        self::native_review('post', (int) $id);
                    }
                },
                10,
                2,
            );
        }
        add_action('add_meta_boxes', static function () {
            if (enabled()) {
                add_meta_box(
                    'jyc-publication-review',
                    '发布前审核',
                    static function ($post) {
                        self::native_review('post', (int) $post->ID);
                    },
                    ['post', 'page'],
                    'side',
                    'high',
                );
            }
        });
        add_action('admin_notices', static function () {
            $screen = get_current_screen();
            if (enabled() && $screen && $screen->id === 'edit-comments' && current_user_can('moderate_comments')) {
                echo '<div class="notice notice-info"><p>新评论先进入待审核。机器检查不会自动批准；请查看检查结果，再使用 WordPress 的批准、垃圾或删除操作。点击批准即表示人工确认公开。</p></div>';
            }
        });
        add_action('admin_init', static function () {
            if (current_user_can('manage_options')) {
                try {
                    Vault::ensure();
                } catch (\Throwable $e) {
                    set_transient('jyc_held_notice_' . get_current_user_id(), $e->getMessage(), 60);
                }
            }
            if (function_exists('wp_add_privacy_policy_content')) {
                wp_add_privacy_policy_content(
                    '手机号认证与内容审核',
                    '<p>本站为账号认证和评论服务使用手机号，借助阿里云号码认证服务发送与校验短信验证码。手机号加密保存，前台使用昵称；不收集身份证照片。公开昵称、文章、评论及图片会发送至阿里云中国大陆节点进行内容检测。管理员可人工复核。手机号绑定随账号删除或个人信息删除请求移除，运行审计记录保留七个月。登录前的评论草稿仅在当前浏览器标签页临时保存，恢复后清除。请通过本站公布的联系方式提出访问、更正或删除请求。</p>',
                );
            }
        });
        add_action('admin_notices', [self::class, 'global_notices']);
    }
    public static function global_notices(): void
    {
        self::profile_notice();
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (($screen && $screen->id === 'toplevel_page_compliance') || ($_GET['page'] ?? '') === 'compliance') {
            return;
        }
        self::notices(false);
        self::attachment_notice();
    }
    /** Uploads are checked after they are stored: say which ones still need a decision. */
    private static function attachment_notice(): void
    {
        if (!enabled() || !current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        $count = (int) $wpdb->get_var(
            'SELECT COUNT(*) FROM ' . Store::table('tasks') . " WHERE kind='attachment' AND " . self::view_scope('issues'),
        );
        if (!$count) {
            return;
        }
        echo '<div class="notice notice-warning" data-jyc-notice="attachments"><p>' .
            esc_html("有 $count 个已上传的附件检查出风险，等待人工处理。") .
            ' <a href="' .
            esc_url(
                add_query_arg(
                    ['page' => 'compliance', 'tab' => 'tasks', 'view' => 'issues'],
                    admin_url('admin.php'),
                ),
            ) .
            '">查看有问题的内容</a></p></div>';
    }
    /** Shown to the account owner, whatever their role, after a profile change was held. */
    private static function profile_notice(): void
    {
        $key = 'jyc_profile_notice_' . get_current_user_id();
        $message = get_current_user_id() ? get_transient($key) : false;
        if (!$message) {
            return;
        }
        echo '<div class="notice notice-warning is-dismissible" data-jyc-notice="profile-held"><p>' .
            esc_html($message) .
            '</p></div>';
        delete_transient($key);
    }
    private static function notices(bool $inline): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $class = $inline ? ' inline' : '';
        $held = get_transient('jyc_held_notice_' . get_current_user_id());
        if ($held) {
            echo '<div class="notice notice-warning' .
                $class .
                '" data-jyc-notice="held"><p>' .
                esc_html($held) .
                '</p></div>';
            delete_transient('jyc_held_notice_' . get_current_user_id());
        }
        if (local_test()) {
            echo '<div class="notice notice-warning' .
                $class .
                '" data-jyc-notice="service-status"><p>本地模拟测试，不发送真实短信，不调用真实内容审核。</p></div>';
        } elseif (!enabled()) {
            echo '<div class="notice notice-info' .
                $class .
                '" data-jyc-notice="service-status"><p>手机号认证与内容审核尚未启用，请先配置服务并在插件后台开启。</p></div>';
        }
    }
    /** @param false|object|null $task Receives the current task when it was looked up (false otherwise). */
    private static function native_review(string $kind, int $id, false|object|null &$task = false): void
    {
        // The post and comment lists also show items the current user cannot edit.
        if (!enabled() || !current_user_can($kind === 'comment' ? 'edit_comment' : 'edit_post', $id)) {
            return;
        }
        if ($kind === 'comment' && Moderation::is_spam_comment($id)) {
            echo '<span class="jyc-badge jyc-badge-neutral">已跳过</span><p class="description">WordPress 已标记为垃圾评论，无需内容检查。</p>';
            return;
        }
        $task = Moderation::current_task($kind, $id);
        echo '<div class="jyc-native-review" data-jyc-kind="' .
            esc_attr($kind) .
            '" data-jyc-object="' .
            $id .
            '" data-comment-state="' .
            ($kind === 'comment' ? esc_attr((string) get_comment($id)->comment_approved) : '') .
            '">';
        if ($task) {
            echo Presentation::result($task);
        } else {
            echo '<span class="jyc-badge jyc-badge-neutral">尚未检查</span>';
        }
        if ($kind === 'comment') {
            // Core toggles these row classes after AJAX approval without rebuilding custom cells.
            echo '<p class="description jyc-comment-state"><span class="jyc-state-pending">仍待人工审核；机器通过不会自动公开。</span><span class="jyc-state-approved">已在 WordPress 批准公开。</span><span class="jyc-state-spam">已标记为垃圾评论。</span><span class="jyc-state-trash">已移至回收站。</span></p>';
        } else {
            $status = get_post_status($id);
            $request = get_post_meta($id, '_jyc_publication_request', true);
            $hint = match ($status) {
                'draft', 'auto-draft' => '草稿不会送审。点击发布后先检查标题、摘要、正文和图片，通过后才公开。',
                'pending' => is_array($request) && !empty($request['fingerprint'])
                    ? (($request['target'] ?? '') === 'future'
                        ? '检查通过后按设定时间发布；有风险或检查失败时保留待审核。'
                        : '检查通过后自动发布；有风险或检查失败时保留待审核。')
                    : '这是人工待审稿，机器通过也不会自动发布。',
                'future' => '已设定发布时间；到期发布时会核对当前内容的审核结果。',
                'publish' => '文章已公开。修改标题、摘要、正文或特色图片后需要重新检查。',
                default => '提交发布时将进行内容检查。',
            };
        }
        if ($kind !== 'comment') {
            echo '<p class="description">' . esc_html($hint) . '</p>';
        }
        if (current_user_can('manage_options')) {
            echo '<button type="button" class="button-link" data-jyc-native-open aria-haspopup="dialog">查看审核任务</button>';
        }
        echo '</div>';
    }
    public static function native_shell(): void
    {
        $screen = get_current_screen();
        if (
            !enabled() ||
            !current_user_can('manage_options') ||
            !$screen ||
            !in_array($screen->base, ['edit-comments', 'comment', 'post', 'edit'], true)
        ) {
            return;
        }
        echo '<div class="jyc-admin jyc-native-shell"><p class="jyc-feedback" role="status" aria-live="polite" tabindex="-1" hidden></p><section class="jyc-tab-content jyc-native-dialogs"></section></div>';
    }
    public static function native_snapshot(): void
    {
        nocache_headers();
        if (!current_user_can('manage_options') || !enabled()) {
            wp_send_json_error(['message' => '没有管理权限或服务尚未启用。'], 403);
        }
        if (!check_ajax_referer('jyc_admin', '_wpnonce', false)) {
            wp_send_json_error(['message' => '页面验证已过期，请刷新页面后重试。'], 403);
        }
        try {
            wp_send_json_success(
                self::native_view(
                    sanitize_key($_POST['kind'] ?? ''),
                    absint($_POST['object_id'] ?? 0),
                    !empty($_POST['render_row']),
                ),
            );
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }
    /** The block editor polls this after a publish click until the held post's check is decided. */
    public static function publication_state(): void
    {
        nocache_headers();
        $id = absint($_POST['post'] ?? 0);
        if (!check_ajax_referer('jyc_publication_state', '_wpnonce', false)) {
            wp_send_json_error(['message' => '页面验证已过期，请刷新页面。'], 403);
        }
        if (!enabled() || !$id || !current_user_can('edit_post', $id)) {
            wp_send_json_error(['message' => '无法查看这篇文章。'], 403);
        }
        wp_send_json_success(Moderation::publication_state($id));
    }
    private static function native_view(string $kind, int $id, bool $render_row = false): array
    {
        if (
            !in_array($kind, ['comment', 'post'], true) ||
            !$id ||
            !current_user_can($kind === 'comment' ? 'edit_comment' : 'edit_post', $id)
        ) {
            throw new \RuntimeException('无法查看这条内容。');
        }
        $object = $kind === 'comment' ? get_comment($id) : get_post($id);
        if (!$object) {
            throw new \RuntimeException('原内容已不存在。');
        }
        ob_start();
        $task = false;
        self::native_review($kind, $id, $task);
        $summary = ob_get_clean();
        if ($task === false) {
            $task = Moderation::current_task($kind, $id);
        }
        $dialog = $task ? self::item_review($task, false) : '';
        if (!str_contains($dialog, '<dialog')) {
            $dialog =
                '<dialog id="jyc-native-pending" class="jyc-item-review"><div class="jyc-item-header"><h2>查看审核任务</h2><button type="button" class="jyc-item-close" data-jyc-close-item aria-label="关闭复核窗口">×</button></div>' .
                $summary .
                '<p>检查完成后可在此复核与处置。</p></dialog>';
        }
        $data = [
            'kind' => $kind,
            'object_id' => $id,
            'summary' => $summary,
            'dialog' => $dialog,
            'nonce' => wp_create_nonce('jyc_admin'),
        ];
        if ($kind === 'comment') {
            $data['comment_status'] = wp_get_comment_status($object);
            if ($render_row) {
                require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-comments-list-table.php';
                global $comment_status;
                $comment_status = sanitize_key($_POST['comments_listing'] ?? 'all');
                if (!in_array($comment_status, ['all', 'moderated', 'approved', 'spam', 'trash', 'mine'], true)) {
                    $comment_status = 'all';
                }
                $_REQUEST['p'] = absint($_POST['p'] ?? 0);
                $table = new \WP_Comments_List_Table(['screen' => 'edit-comments']);
                ob_start();
                $table->single_row($object);
                $data['row'] = ob_get_clean();
                $data['counts'] = wp_count_comments($_REQUEST['p']);
                $data['pending_total'] = (int) wp_count_comments()->moderated;
            }
        }
        return $data;
    }
    private static function authorize(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('无权执行此操作。', '权限不足', ['response' => 403]);
        }
        if (($_POST['_jyc_async'] ?? '') === '1') {
            if (!check_ajax_referer('jyc_admin', '_wpnonce', false)) {
                wp_send_json_error(['message' => '页面验证已过期，请刷新页面后重试。', 'type' => 'error'], 403);
            }
        } else {
            check_admin_referer('jyc_admin');
        }
    }
    public static function action(): void
    {
        self::authorize();
        $action = sanitize_key($_POST['operation'] ?? '');
        $message = '操作已完成。';
        $type = 'success';
        try {
            if (in_array($action, ['settings', 'refresh_url_reports'], true)) {
                $feedback = self::save_settings($_POST);
                if ($action === 'refresh_url_reports' && !isset($feedback['errors']['url_allowlist'])) {
                    $queued = UrlRules::refresh();
                    $feedback['message'] =
                        ($feedback['errors'] ? '有效设置已保存。' : '设置已保存。') .
                        ' ' .
                        ($queued['pending'] ? '报告更新已提交后台。' : UrlRules::status_text($queued));
                }
                set_transient('jyc_settings_feedback_' . get_current_user_id(), $feedback, 10 * MINUTE_IN_SECONDS);
                $message = $feedback['message'];
                $type = $feedback['errors'] ? 'warning' : 'success';
            } elseif ($action === 'scan') {
                $summary = [];
                // Large sites finish queueing in the background; see Moderation::scan_step().
                $total = Moderation::start_scan($summary, 20.0);
                if (!$summary['done']) {
                    $message =
                        '已开始扫描历史内容，已加入 ' . $total . ' 条，其余内容会在后台继续排队，进度显示在本页。';
                } else {
                    $message = $summary['created']
                        ? '已扫描 ' . $total . ' 条历史内容，新增 ' . $summary['created'] . ' 条检查任务。'
                        : '已扫描 ' . $total . ' 条历史内容，无新增任务。';
                    if ($summary['existing']) {
                        $message .= '已有 ' . $summary['existing'] . ' 条检查记录，继续保留。';
                    }
                }
            } elseif ($action === 'unlink') {
                $uid = absint($_POST['user_id'] ?? 0);
                $reason = sanitize_textarea_field(wp_unslash($_POST['reason'] ?? ''));
                if (!$uid || trim($reason) === '') {
                    throw new \RuntimeException('请选择账号并填写解绑原因。');
                }
                if (!current_user_can('edit_user', $uid)) {
                    throw new \RuntimeException('你没有管理这个账号的权限。');
                }
                Phone::delete_user($uid);
                Store::audit('phone_unlinked', 'user:' . $uid, ['reason' => $reason]);
                $message = '手机号绑定已移除。账号保留，后续评论需重新验证；原有管理员安全登录方式不变。';
            } elseif ($action === 'work') {
                if (setting('queue_paused', false)) {
                    throw new \RuntimeException('后台内容检查已暂停，请先在服务设置中恢复。');
                }
                $count = Moderation::work(15);
                $message = $count
                    ? '本次已处理 ' . $count . ' 条检查任务。'
                    : '当前没有可立即处理的任务，正在检查或等待重试的任务会继续运行。';
            } elseif ($action === 'retry') {
                global $wpdb;
                Moderation::skip_spam_tasks();
                $count = $wpdb->query(
                    'UPDATE ' . Store::table('tasks') . " SET state='queued',tries=0,available=0 WHERE state='error'",
                );
                if ($count === false) {
                    throw new \RuntimeException('未能重新安排任务，请稍后重试。');
                }
                $message = $count
                    ? '已重新安排 ' . $count . ' 条失败任务，请稍后查看检查结果。'
                    : '目前没有需要重试的失败任务。';
            } elseif ($action === 'bump_rules') {
                $options = get_option('jyc_settings', []);
                $options['rules_revision'] = (int) ($options['rules_revision'] ?? 1) + 1;
                update_option('jyc_settings', $options, false);
                $message = '策略版本已递增，可重新扫描；旧结果不会用于新版本。';
            } elseif ($action === 'review_item') {
                global $wpdb;
                $id = absint($_POST['task_id'] ?? 0);
                $task = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Store::table('tasks') . ' WHERE id=%d', $id));
                $fingerprint = is_string($_POST['fingerprint'] ?? null) ? wp_unslash($_POST['fingerprint']) : '';
                $image_review =
                    $task &&
                    wp_verify_nonce(
                        (string) ($_POST['image_review_ticket'] ?? ''),
                        'jyc_image_review:' . $id . ':' . $fingerprint,
                    );
                $intent = sanitize_key($_POST['intent'] ?? '');
                $reason = sanitize_textarea_field(wp_unslash($_POST['reason'] ?? ''));
                if (!$task || !hash_equals($task->fingerprint, $fingerprint)) {
                    throw new \RuntimeException('内容或检查结果已更新，请刷新后处理最新记录。');
                }
                if (!self::may_handle($task, $intent)) {
                    throw new \RuntimeException('你没有处理这条内容的权限。');
                }
                if (!$image_review && (string) ($_POST['image_review_ticket'] ?? '') !== '') {
                    throw new \RuntimeException('图片复核凭据无效，请重新打开窗口。');
                }
                if ($image_review && !in_array($intent, ['approve', 'acknowledge'], true)) {
                    throw new \RuntimeException('保存图片后的复核仅支持确认或人工通过。');
                }
                if (!in_array($intent, ['rename', 'retry', 'hide', 'restore', 'approve', 'acknowledge'], true)) {
                    throw new \RuntimeException('请选择这条内容的处理方式。');
                }
                if (!self::review_allowed($task, $intent)) {
                    throw new \RuntimeException(
                        $intent === 'rename'
                            ? '检查完成后才能修改名称，请稍后再试。'
                            : '这条内容的检查状态已变化，请刷新后处理最新记录。',
                    );
                }
                if ($intent === 'retry') {
                    Moderation::retry_task($task);
                    $message = '已重新安排检查，结果出来后会显示在这里。';
                } elseif ($intent === 'rename') {
                    if (!is_string($_POST['public_name'] ?? '')) {
                        throw new \RuntimeException('名称格式不正确。');
                    }
                    Moderation::rename($task, wp_unslash($_POST['public_name'] ?? ''), $reason);
                    $message = '名称已修改，已安排重新检查。公开状态保持不变。';
                } else {
                    Moderation::dispose($task, $intent, $reason);
                    $message = match ($intent) {
                        'hide' => '这条内容已隐藏。',
                        'restore' => '这条内容已恢复隐藏前的状态。',
                        'approve' => '这条内容已人工批准公开。',
                        default => '这条内容已标记为人工复核。',
                    };
                }
            } elseif ($action === 'dispose') {
                [$message, $type] = self::dispose_selected(
                    (array) ($_POST['task_ids'] ?? []),
                    sanitize_key($_POST['decision'] ?? ''),
                    sanitize_textarea_field(wp_unslash($_POST['reason'] ?? '')),
                );
            } else {
                throw new \RuntimeException('未知操作。');
            }
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $type = 'error';
        }
        $context = self::context($_POST);
        $context['tab'] = match ($action) {
            'settings', 'refresh_url_reports' => 'settings',
            'unlink' => 'phones',
            default => 'tasks',
        };
        if (in_array($action, ['scan', 'retry'], true)) {
            $context['tasks_page'] = 1;
            $context['status'] = 'all';
            $context['view'] = 'pending';
        }
        $url = add_query_arg(
            $context + ['page' => 'compliance', 'jyc_notice' => self::keep_notice($message, $type)],
            admin_url('admin.php'),
        );
        if (($_POST['_jyc_async'] ?? '') === '1') {
            nocache_headers();
            $_GET = $context;
            $data = [
                'message' => $message,
                'type' => $type,
                'url' => self::url(),
                'nonce' => wp_create_nonce('jyc_admin'),
            ];
            // Validation failures leave the user's form in place. Partial settings saves render their field errors.
            if ($type === 'error') {
                wp_send_json_error($data, 400);
            }
            if ($action === 'review_item' && ($_POST['_jyc_native'] ?? '') === '1') {
                // The action already succeeded; a view that cannot be rebuilt (the object was
                // deleted meanwhile) only needs a refresh.
                try {
                    $data['native'] = self::native_view($task->kind, (int) $task->object_id, true);
                } catch (\Throwable $e) {
                    $data['message'] .= ' 请刷新页面查看最新状态。';
                }
            } else {
                $data += self::view($context['tab']);
            }
            wp_send_json_success($data);
        }
        wp_safe_redirect($url);
        exit();
    }
    /**
     * What a person may do from the review dialog in each check state. Human decisions do not
     * wait for the machine: pending and failed checks can be reviewed too, and the machine
     * result is kept alongside when it arrives. Renaming waits for a finished check.
     */
    /** Keep an action's result for the page it redirects to; returns the key for the URL. */
    private static function keep_notice(string $message, string $type): string
    {
        $key = bin2hex(random_bytes(8));
        set_transient(
            'jyc_notice_' . get_current_user_id() . '_' . $key,
            ['message' => $message, 'type' => $type],
            10 * MINUTE_IN_SECONDS,
        );
        return $key;
    }
    /**
     * Whether the current user may act on this task's own object. manage_options alone does
     * not grant editing every post, comment or user (custom roles, multisite site admins).
     */
    public static function may_handle(object $task, string $intent): bool
    {
        $id = (int) $task->object_id;
        return match ($task->kind) {
            'comment' => current_user_can('edit_comment', $id),
            'profile' => current_user_can('edit_user', $id),
            'post' => current_user_can('edit_post', $id) &&
                ($intent !== 'approve' || current_user_can('publish_post', $id)),
            default => current_user_can('edit_post', $id),
        };
    }
    public static function review_allowed(object $task, string $intent): bool
    {
        return match ($intent) {
            'rename' => $task->state === 'done',
            'retry' => $task->state === 'error',
            'hide', 'restore', 'approve', 'acknowledge' => in_array(
                $task->state,
                ['done', 'queued', 'running', 'error'],
                true,
            ),
            default => false,
        };
    }
    /**
     * Apply one bulk decision to each selected report independently.
     * Items that cannot be processed are skipped and named, never hiding what already changed.
     *
     * @return array{0: string, 1: string} Feedback message and its type.
     */
    public static function dispose_selected(array $task_ids, string $decision, string $reason): array
    {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('absint', $task_ids))));
        if (count($ids) > 50) {
            throw new \RuntimeException('每次最多处理 50 条，请减少勾选数量，或将每页条数设为 50。');
        }
        if (!$ids) {
            throw new \RuntimeException('请选择报告条目。');
        }
        if (!in_array($decision, ['acknowledge', 'hide', 'restore', 'approve'], true)) {
            throw new \RuntimeException('请选择批量处理方式。');
        }

        $processed = 0;
        $failures = [];
        foreach ($ids as $id) {
            $task = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Store::table('tasks') . ' WHERE id=%d', $id));
            try {
                if (!$task || $task->state !== 'done') {
                    throw new \RuntimeException('还没有完成检查，请等待结果后再处理。');
                }
                if (!self::may_handle($task, $decision)) {
                    throw new \RuntimeException('你没有处理这条内容的权限。');
                }
                Moderation::dispose($task, $decision, $reason);
                ++$processed;
            } catch (\Throwable $e) {
                $title = $task ? Presentation::object($task->kind, (int) $task->object_id)['title'] : '已删除的记录';
                $failures[] = '“' . $title . '”' . preg_replace('/。$/u', '', $e->getMessage());
            }
        }

        if (!$failures) {
            return ['已处理选中的 ' . $processed . ' 条内容，可在操作记录中查看结果。', 'success'];
        }
        $shown = array_slice($failures, 0, 3);
        $more = count($failures) > 3 ? '等 ' . count($failures) . ' 条' : '';
        $reasons = implode('；', $shown) . $more;
        if (!$processed) {
            return ['选中的 ' . count($ids) . ' 条内容均未处理：' . $reasons, 'error'];
        }
        return [
            '已处理 ' .
            $processed .
            ' 条，' .
            count($failures) .
            ' 条未处理：' .
            $reasons .
            '。已处理的内容可在操作记录中查看。',
            'warning',
        ];
    }
    public static function snapshot(): void
    {
        nocache_headers();
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => '登录已过期或没有管理权限，请重新登录后重试。'], 403);
        }
        if (!check_ajax_referer('jyc_admin', '_wpnonce', false)) {
            wp_send_json_error(['message' => '页面验证已过期，请刷新页面后重试。'], 403);
        }
        $_GET = self::context($_POST);
        if ($_GET['tab'] === 'settings') {
            $status = UrlRules::status();
            wp_send_json_success([
                'url_rules' => $status,
                'message' => UrlRules::status_text($status),
                'nonce' => wp_create_nonce('jyc_admin'),
            ]);
        }
        $view = self::view($_GET['tab']);
        // The client already shows this version: answer without the page markup.
        if (hash_equals($view['version'], (string) ($_POST['version'] ?? ''))) {
            unset($view['html']);
        }
        wp_send_json_success($view + ['nonce' => wp_create_nonce('jyc_admin'), 'url' => self::url()]);
    }
    private static function tab(string $tab): void
    {
        echo '<section class="jyc-tab-content" aria-labelledby="jyc-tab-title" data-tab="' . esc_attr($tab) . '">';
        match ($tab) {
            'tasks' => self::tasks(),
            'phones' => self::phones(),
            'audit' => self::audit(),
            default => self::settings(),
        };
        echo '</section>';
    }
    private static function view(string $tab): array
    {
        ob_start();
        self::tab($tab);
        $html = ob_get_clean();
        return ['html' => $html, 'version' => hash('sha256', $html)];
    }
    private static function save_settings(array $input): array
    {
        if (!current_user_can('manage_options')) {
            throw new \RuntimeException('只有站点管理员可以修改服务设置。');
        }
        $old = get_option('jyc_settings', []);
        $old = is_array($old) ? $old : [];
        $options = $old;
        $errors = [];
        unset($options['cdn_enabled'], $options['cdn_domains'], $options['sms_scheme'], $options['login_page']);
        $options['queue_paused'] = isset($input['queue_paused']);
        foreach (['sms_sign' => 256, 'sms_template' => 128] as $field => $max) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if (!is_string($input[$field])) {
                $errors[$field] = '格式不正确，已保留原值。';
                continue;
            }
            $value = trim(wp_unslash($input[$field]));
            if (mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $errors[$field] = '请填写不超过 ' . $max . ' 个字符的单行内容，已保留原值。';
                continue;
            }
            $options[$field] = sanitize_text_field($value);
        }
        foreach (
            [
                'sms_daily_limit' => [1, 10000],
                'worker_parallelism' => [1, 6],
                'worker_interval' => [1, 60],
                'review_retry_limit' => [0, 10],
            ]
            as $field => [$min, $max]
        ) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = is_string($input[$field]) || is_int($input[$field]) ? trim((string) $input[$field]) : '';
            if (!preg_match('/^[0-9]+$/D', $value) || (int) $value < $min || (int) $value > $max) {
                $errors[$field] = '请输入 ' . $min . '–' . $max . ' 的整数，已保留原值。';
            } else {
                $options[$field] = (int) $value;
            }
        }
        if (array_key_exists('keywords', $input)) {
            if (!is_string($input['keywords'])) {
                $errors['keywords'] = '请按每行一个关键词填写，已保留原值。';
            } else {
                $options['keywords'] = sanitize_textarea_field(wp_unslash($input['keywords']));
            }
        }
        if (array_key_exists('url_allowlist', $input)) {
            try {
                if (!is_string($input['url_allowlist'])) {
                    throw new \RuntimeException('请每行填写一个域名或网址。');
                }
                $options['url_allowlist'] = UrlRules::validate(wp_unslash($input['url_allowlist']));
            } catch (\Throwable $e) {
                $errors['url_allowlist'] = $e->getMessage() . ' 已保留原值。';
            }
        }
        if (array_key_exists('ignore_admin_urls', $input)) {
            if (
                !is_scalar($input['ignore_admin_urls']) ||
                !in_array((string) $input['ignore_admin_urls'], ['0', '1'], true)
            ) {
                $errors['ignore_admin_urls'] = '请选择是否忽略管理员内容中的引流广告与常见误报，已保留原值。';
            } else {
                $options['ignore_admin_urls'] = (string) $input['ignore_admin_urls'] === '1';
            }
        }
        $options['rules_revision'] =
            (int) ($old['rules_revision'] ?? 1) + (int) (($options['keywords'] ?? '') !== ($old['keywords'] ?? ''));
        try {
            $prepared = Vault::prepare_partial($input);
            $errors += $prepared['errors'];
            try {
                Vault::commit($prepared);
            } catch (\Throwable $e) {
                wp_cache_delete(Vault::OPTION, 'options');
                $errors['aliyun_access_key_id'] = '密钥未保存：' . $e->getMessage() . ' 其他有效设置已保存。';
            }
        } catch (\Throwable $e) {
            $errors['aliyun_access_key_id'] = '密钥暂不可更新：' . $e->getMessage() . ' 其他有效设置已保存。';
        }
        $options['enabled'] = isset($input['enabled']);
        if ($options['enabled']) {
            $ready = true;
            try {
                foreach (
                    [
                        'aliyun_access_key_id' => 'JYC_ALIYUN_ACCESS_KEY_ID',
                        'aliyun_access_key_secret' => 'JYC_ALIYUN_ACCESS_KEY_SECRET',
                    ]
                    as $field => $name
                ) {
                    if (secret($name) === '') {
                        $errors[$field] ??= '请填写并保存此项后再启用服务。';
                        $ready = false;
                    }
                }
                Store::key();
            } catch (\Throwable $e) {
                $errors['phone_encryption_key'] ??= '密钥尚不可用，请检查后再启用服务。';
                $ready = false;
            }
            foreach (['sms_sign', 'sms_template'] as $field) {
                if (empty($options[$field])) {
                    $errors[$field] ??= '请填写此项后再启用服务。';
                    $ready = false;
                }
            }
            if (!get_privacy_policy_url()) {
                $errors['privacy_page'] = '请在 WordPress 隐私设置中指定已发布的隐私政策页面。';
                $ready = false;
            }
            if (!$ready) {
                $options['enabled'] = false;
                $errors['enabled'] = '启用条件尚未满足，服务保持关闭；其他有效配置已保存。';
            }
        }
        update_option('jyc_settings', $options, false);
        $url_changed =
            ($options['url_allowlist'] ?? '') !== ($old['url_allowlist'] ?? '') ||
            (bool) ($options['ignore_admin_urls'] ?? false) !== (bool) ($old['ignore_admin_urls'] ?? false);
        if ($url_changed) {
            UrlRules::schedule();
        }
        Store::audit('settings_changed', 'site', [
            'invalid_fields' => array_keys($errors),
            'service_enabled' => $options['enabled'],
        ]);
        return [
            'errors' => $errors,
            'message' => $errors
                ? '有效配置已保存。请检查标注的项目；未通过的配置保留原值。'
                : '设置已保存。' . ($url_changed ? ' 已有报告将在后台更新。' : ''),
        ];
    }
    private static function field_attrs(string $field, string $help = ''): string
    {
        $ids = $help !== '' ? [$help] : [];
        if (isset(self::$settings_errors[$field])) {
            $ids[] = 'jyc-error-' . $field;
        }
        return (isset(self::$settings_errors[$field]) ? ' aria-invalid="true"' : '') .
            ($ids ? ' aria-describedby="' . esc_attr(implode(' ', $ids)) . '"' : '');
    }
    private static function field_error(string $field): string
    {
        return isset(self::$settings_errors[$field])
            ? '<p class="jyc-field-error" id="jyc-error-' .
                    esc_attr($field) .
                    '">' .
                    esc_html(self::$settings_errors[$field]) .
                    '</p>'
            : '';
    }
    private static function error_target(string $field): string
    {
        if (isset(Vault::FIELDS[$field])) {
            return 'jyc-' . $field;
        }
        return match ($field) {
            'keywords' => 'jyc-keywords',
            'url_allowlist' => 'jyc-url-allowlist',
            'ignore_admin_urls' => 'jyc-ignore-admin-urls',
            'privacy_page' => 'jyc-privacy-page',
            default => $field,
        };
    }
    private static function secret_field(string $field, string $label, string $description): void
    {
        $configured = false;
        $unreadable = false;
        try {
            $configured = secret(Vault::FIELDS[$field]) !== '';
        } catch (\Throwable $e) {
            $unreadable = true;
        }
        $status = $unreadable ? '暂不可读取' : ($configured ? '已保存' : '未配置');
        $placeholder = $configured ? '已保存，留空不修改' : '填写后保存';
        echo '<tr><th><label for="jyc-' .
            esc_attr($field) .
            '">' .
            esc_html($label) .
            '</label></th><td><input id="jyc-' .
            esc_attr($field) .
            '" class="regular-text" type="password" name="' .
            esc_attr($field) .
            '" value="" autocomplete="new-password" spellcheck="false" placeholder="' .
            esc_attr($placeholder) .
            '" ' .
            self::field_attrs($field, 'jyc-' . $field . '-help') .
            '><span class="jyc-secret-status">' .
            esc_html($status) .
            '</span><p id="jyc-' .
            esc_attr($field) .
            '-help" class="description">' .
            esc_html($description) .
            '</p>' .
            self::field_error($field) .
            '</td></tr>';
    }
    private const TABS = [
        'tasks' => '审核任务',
        'phones' => '手机号绑定',
        'settings' => '服务设置',
        'audit' => '操作记录',
    ];
    private const VIEWS = [
        'issues' => '有问题的内容',
        'resolved' => '已处理',
        'clean' => '未发现风险',
        'pending' => '等待结果',
        'errors' => '检查失败',
        'all' => '全部记录',
    ];
    private const STATES = [
        'all' => '全部',
        'queued' => '等待检查',
        'running' => '正在检查',
        'done' => '检查完成',
        'error' => '检查失败',
        'stale' => '内容已更新',
        'removed' => '内容已删除',
        'skipped' => '已跳过',
    ];

    private static function context(array $input): array
    {
        $tab = sanitize_key($input['tab'] ?? 'tasks');
        $result = ['tab' => isset(self::TABS[$tab]) ? $tab : 'tasks'];
        foreach (['phones', 'tasks', 'audit'] as $name) {
            $result[$name . '_page'] = max(
                1,
                min(1000000, absint($input[$name . '_page'] ?? ($name === 'tasks' ? $input['paged'] ?? 1 : 1))),
            );
            $size = absint($input[$name . '_per_page'] ?? 20);
            $result[$name . '_per_page'] = in_array($size, [20, 50, 100], true) ? $size : 20;
        }
        $status = sanitize_key($input['status'] ?? 'all');
        $result['status'] = isset(self::STATES[$status]) ? $status : 'all';
        $view = sanitize_key($input['view'] ?? ($status === 'all' ? 'issues' : 'all'));
        $result['view'] = isset(self::VIEWS[$view]) ? $view : 'issues';
        return $result;
    }
    private static function url(array $overrides = []): string
    {
        return add_query_arg(
            array_merge(['page' => 'compliance'], self::context($_GET), $overrides),
            admin_url('admin.php'),
        );
    }
    private static function hidden(string $operation): void
    {
        echo '<input type="hidden" name="action" value="jyc_action"><input type="hidden" name="operation" value="' .
            esc_attr($operation) .
            '">';
        foreach (self::context($_GET) as $key => $value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
        }
        wp_nonce_field('jyc_admin');
    }
    private static function paging(string $tab, int $total): array
    {
        $context = self::context($_GET);
        $size = $context[$tab . '_per_page'];
        $pages = max(1, (int) ceil($total / $size));
        $page = min($context[$tab . '_page'], $pages);
        // Subsequent links and POST actions retain the clamped, visible position.
        $_GET[$tab . '_page'] = $page;
        return [$page, $size, ($page - 1) * $size];
    }
    private static function pagination(string $tab, int $total, int $page, int $size, string $position): void
    {
        $pages = max(1, (int) ceil($total / $size));
        $context = self::context($_GET);
        $page_key = $tab . '_page';
        $size_key = $tab . '_per_page';
        $id = $tab . '-' . $position;
        $from = $total ? ($page - 1) * $size + 1 : 0;
        $to = min($total, $page * $size);
        echo '<div class="jyc-pagination"><span class="jyc-count">共 ' .
            number_format_i18n($total) .
            ' 条' .
            ($total ? '，当前 ' . $from . '–' . $to . ' 条' : '') .
            '</span>';
        echo '<nav class="jyc-page-links" aria-label="' . esc_attr(self::TABS[$tab] . '分页') . '">';
        foreach ([['首页', 1, $page > 1], ['上一页', $page - 1, $page > 1]] as [$label, $target, $available]) {
            echo $available
                ? '<a class="button" href="' . esc_url(self::url([$page_key => $target])) . '">' . $label . '</a>'
                : '<span class="button disabled" aria-disabled="true">' . $label . '</span>';
        }
        echo '<span class="jyc-page-position" aria-current="page">第 ' . $page . ' / ' . $pages . ' 页</span>';
        foreach (
            [['下一页', $page + 1, $page < $pages], ['末页', $pages, $page < $pages]]
            as [$label, $target, $available]
        ) {
            echo $available
                ? '<a class="button" href="' . esc_url(self::url([$page_key => $target])) . '">' . $label . '</a>'
                : '<span class="button disabled" aria-disabled="true">' . $label . '</span>';
        }
        echo '</nav><form method="get" action="' .
            esc_url(admin_url('admin.php')) .
            '" class="jyc-page-form"><input type="hidden" name="page" value="compliance">';
        foreach ($context as $key => $value) {
            if (!in_array($key, [$page_key, $size_key], true)) {
                echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
            }
        }
        echo '<label for="' .
            esc_attr($id . '-size') .
            '">每页</label><select id="' .
            esc_attr($id . '-size') .
            '" name="' .
            esc_attr($size_key) .
            '">';
        foreach ([20, 50, 100] as $n) {
            echo '<option value="' . $n . '" ' . selected($n, $size, false) . '>' . $n . ' 条</option>';
        }
        echo '</select><label for="' .
            esc_attr($id . '-page') .
            '">跳至</label><input id="' .
            esc_attr($id . '-page') .
            '" class="small-text" type="number" min="1" max="' .
            $pages .
            '" name="' .
            esc_attr($page_key) .
            '" value="' .
            $page .
            '" aria-label="' .
            esc_attr(self::TABS[$tab] . '页码') .
            '">页 <button class="button">应用</button></form></div>';
    }
    private static function empty_row(int $columns, string $message): void
    {
        echo '<tr><td colspan="' . $columns . '" class="jyc-empty">' . esc_html($message) . '</td></tr>';
    }
    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $tab = self::context($_GET)['tab'];
        echo '<div class="wrap jyc-admin"><h1>手机号认证与内容审核</h1><hr class="wp-header-end">';
        self::notices(true);
        $feedback = $tab === 'settings' ? get_transient('jyc_settings_feedback_' . get_current_user_id()) : false;
        // The notice text comes from this user's own action, never from the URL.
        $key = 'jyc_notice_' . get_current_user_id() . '_' . sanitize_key($_GET['jyc_notice'] ?? '');
        $notice = isset($_GET['jyc_notice']) ? get_transient($key) : false;
        delete_transient($key);
        $message = is_array($notice) ? (string) ($notice['message'] ?? '') : '';
        $type =
            is_array($notice) && in_array($notice['type'] ?? '', ['success', 'warning', 'error', 'info'], true)
                ? $notice['type']
                : 'info';
        if (
            $message !== '' &&
            !(is_array($feedback) && !empty($feedback['errors']) && $message === ($feedback['message'] ?? ''))
        ) {
            echo '<div class="notice notice-' .
                $type .
                ' inline is-dismissible" role="status"><p>' .
                esc_html($message) .
                '</p></div>';
        }
        echo '<div class="jyc-feedback" role="status" aria-live="polite" tabindex="-1" hidden></div>';
        echo '<nav class="nav-tab-wrapper" aria-label="认证与审核页面">';
        foreach (self::TABS as $key => $label) {
            echo '<a class="nav-tab' .
                ($key === $tab ? ' nav-tab-active' : '') .
                '" href="' .
                esc_url(self::url(['tab' => $key])) .
                '"' .
                ($key === $tab ? ' aria-current="page"' : '') .
                '>' .
                esc_html($label) .
                '</a>';
        }
        echo '</nav>';
        self::tab($tab);
        echo '</div>';
    }
    private static function settings(): void
    {
        $feedback = get_transient('jyc_settings_feedback_' . get_current_user_id());
        self::$settings_errors = is_array($feedback) ? $feedback['errors'] ?? [] : [];
        unset(self::$settings_errors['sms_scheme'], self::$settings_errors['login_page']);
        echo '<h2 id="jyc-tab-title">服务设置</h2><p class="description">配置手机号认证和内容审核规则。设置完成后再启用服务。</p>';
        try {
            Vault::ensure();
        } catch (\Throwable $e) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($e->getMessage()) . '</p></div>';
        }
        if (self::$settings_errors) {
            echo '<div class="notice notice-warning inline jyc-settings-errors" role="status"><p><strong>有效配置已保存。</strong>请检查以下项目，错误不会影响其他配置保存。</p><ul>';
            foreach (self::$settings_errors as $field => $error) {
                echo '<li><a href="#' .
                    esc_attr(self::error_target($field)) .
                    '">' .
                    esc_html(self::SETTINGS_LABELS[$field] ?? '配置') .
                    '</a>：' .
                    esc_html($error) .
                    '</li>';
            }
            echo '</ul></div>';
        }

        echo '<form method="post" novalidate action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden('settings');
        echo '<h3>服务状态</h3>';
        foreach (['enabled' => '启用认证与发布审核', 'queue_paused' => '暂停后台内容检查'] as $key => $label) {
            echo '<p><label><input type="checkbox" id="' .
                esc_attr($key) .
                '" name="' .
                esc_attr($key) .
                '" ' .
                checked((bool) setting($key, false), true, false) .
                self::field_attrs($key) .
                '>' .
                esc_html($label) .
                '</label>' .
                self::field_error($key) .
                '</p>';
        }
        echo '<h3>后台检查速度</h3><table class="form-table" role="presentation">';
        foreach (
            [
                'worker_parallelism' => ['同时检查数', 3, 6, '建议 3，同时处理多条内容；新配置在后续任务生效。'],
                'worker_interval' => ['批间隔（秒）', 5, 60, '一批结束后等待多久再继续，有任务时自动运行。'],
                'review_retry_limit' => [
                    '自动重试次数',
                    5,
                    10,
                    '失败后按 1 分钟、5 分钟、15 分钟、30 分钟、1 小时间隔重试，保留已检查进度；0 为关闭自动重试。',
                ],
            ]
            as $key => [$label, $default, $max, $help]
        ) {
            echo '<tr><th><label for="' .
                esc_attr($key) .
                '">' .
                esc_html($label) .
                '</label></th><td><input type="number" class="small-text" id="' .
                esc_attr($key) .
                '" name="' .
                esc_attr($key) .
                '" min="' .
                ($key === 'review_retry_limit' ? 0 : 1) .
                '" max="' .
                $max .
                '" value="' .
                esc_attr((string) setting($key, $default)) .
                '"' .
                self::field_attrs($key) .
                '><p class="description">' .
                esc_html($help) .
                '</p>' .
                self::field_error($key) .
                '</td></tr>';
        }
        echo '</table>';
        echo '<h3>阿里云访问凭据</h3><p class="description">保存后不回显密钥。留空会保留原值，需要更换时填写新值即可。</p><table class="form-table" role="presentation">';
        self::secret_field('aliyun_access_key_id', 'AccessKey ID', '用于访问号码认证和内容审核服务。');
        self::secret_field(
            'aliyun_access_key_secret',
            'AccessKey Secret',
            '与 AccessKey ID 配套使用，请使用专用 RAM 账号凭据。',
        );
        echo '</table><details class="jyc-help"' .
            (isset(self::$settings_errors['aliyun_security_token']) ||
            isset(self::$settings_errors['phone_encryption_key'])
                ? ' open'
                : '') .
            '><summary>临时凭据与数据加密</summary><table class="form-table" role="presentation">';
        self::secret_field(
            'aliyun_security_token',
            '临时令牌（可选）',
            '仅使用 STS 临时凭据时填写；普通 AccessKey 无需填写。',
        );
        echo '<tr><th>清除临时令牌</th><td><label><input type="checkbox" name="clear_security_token" value="1">清除已保存的临时令牌，改用普通 AccessKey</label></td></tr>';
        self::secret_field(
            'phone_encryption_key',
            '手机号数据加密密钥',
            '由系统自动配置，通常无需填写。留空保留原值；已有手机号绑定时不能直接更换。',
        );
        echo '</table></details><h3>手机号认证</h3><p class="description">使用阿里云号码认证服务（PNVS）。请填写<a href="https://dypns.console.aliyun.com/" target="_blank" rel="noopener noreferrer">号码认证控制台</a>中的赠送签名和模板编号。</p><table class="form-table" role="presentation">';
        foreach (
            [
                'sms_sign' => ['短信签名', ''],
                'sms_template' => ['短信模板编号', ''],
                'sms_daily_limit' => ['全站每日短信上限', 100],
            ]
            as $key => [$label, $default]
        ) {
            echo '<tr><th><label for="' .
                esc_attr($key) .
                '">' .
                esc_html($label) .
                '</label></th><td><input class="regular-text" id="' .
                esc_attr($key) .
                '" name="' .
                esc_attr($key) .
                '" type="' .
                ($key === 'sms_daily_limit' ? 'number' : 'text') .
                '" ' .
                ($key === 'sms_daily_limit' ? 'min="1" max="10000"' : '') .
                ' value="' .
                esc_attr((string) setting($key, $default)) .
                '"' .
                self::field_attrs($key) .
                '>' .
                self::field_error($key) .
                '</td></tr>';
        }
        echo '<tr><th><span id="jyc-privacy-page" tabindex="-1">隐私政策页面</span></th><td><p>' .
            (get_privacy_policy_url() ? '已指定已发布的隐私政策页面。' : '尚未指定已发布的隐私政策页面。') .
            ' <a href="' .
            esc_url(admin_url('options-privacy.php')) .
            '" target="_blank" rel="noopener">前往隐私设置</a></p>' .
            self::field_error('privacy_page') .
            '</td></tr></table>';
        echo '<h3>阿里云内容审核</h3><p class="description">文章、评论、昵称、图片及图中文字使用阿里云内容安全增强版审核。下方关键词仅作补充，留空也会进行云端审核。</p><table class="form-table" role="presentation"><tr><th><label for="jyc-keywords">补充审核关键词（选填）</label></th><td><textarea class="large-text" id="jyc-keywords" name="keywords" rows="5"' .
            self::field_attrs('keywords') .
            '>' .
            esc_textarea(setting('keywords', '')) .
            '</textarea><p class="description">每行一项，命中后转人工复核。</p>' .
            self::field_error('keywords') .
            '</td></tr></table>';
        $url_status = UrlRules::status();
        echo '<h3>审核忽略规则</h3><table class="form-table" role="presentation"><tr><th>管理员内容</th><td><input type="hidden" name="ignore_admin_urls" value="0"><label><input type="checkbox" id="jyc-ignore-admin-urls" name="ignore_admin_urls" value="1" ' .
            checked((bool) setting('ignore_admin_urls', false), true, false) .
            self::field_attrs('ignore_admin_urls') .
            '>忽略管理员内容中的引流广告与常见误报</label><p class="description">按文章作者、图片上传者和评论所属账号识别管理员；仅署名相同的访客不适用。忽略网址、联系方式、二维码、商标水印和广告用语等引流广告提示，以及烟酒、亲吻、地标、钱币、口头语等常见误报。涉政、色情低俗、暴恐、违禁、未成年人、隐私、宗教、辱骂和迷信内容仍需复核，昵称照常检查。</p>' .
            self::field_error('ignore_admin_urls') .
            '</td></tr><tr><th><label for="jyc-url-allowlist">网址白名单</label></th><td><textarea class="large-text" id="jyc-url-allowlist" name="url_allowlist" rows="5" placeholder="example.com&#10;https://github.com/你的用户名"' .
            self::field_attrs('url_allowlist') .
            '>' .
            esc_textarea(setting('url_allowlist', '')) .
            '</textarea><p class="description">每行一个域名或网址。忽略该网址及其下级路径引起的网址／联系方式提示；子域名需单独填写。其他文字和图片风险仍会提示。</p><p class="description">保存后在后台更新已有报告；移除白名单后恢复原提示。内容是否公开仍由你决定。</p>' .
            self::field_error('url_allowlist') .
            '</td></tr></table>';
        echo '<div class="jyc-settings-actions">';
        submit_button('保存设置', 'primary', 'jyc-save', false);
        echo '<button class="button" type="submit" name="operation" value="refresh_url_reports">保存并更新已有报告</button></div><p class="jyc-feedback" data-jyc-settings-feedback role="status" aria-live="polite" tabindex="-1" hidden></p><p class="description" data-jyc-url-status data-pending="' .
            (int) $url_status['pending'] .
            '" role="status" aria-live="polite">' .
            esc_html(UrlRules::status_text($url_status)) .
            '</p><p class="description">按当前网址忽略规则在后台重新核对已有报告，不重复调用阿里云；原内容与人工处理记录保留。</p></form>';
    }
    private static function phones(): void
    {
        global $wpdb;
        $table = Store::table('phones');
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        [$page, $size, $offset] = self::paging('phones', $total);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id,user_id,phone_cipher,verified_at FROM $table ORDER BY id DESC LIMIT %d OFFSET %d",
                $size,
                $offset,
            ),
        );
        echo '<h2 id="jyc-tab-title">手机号绑定</h2><p class="description">查看账号已验证的手机号。核实账号归属后，可解除错误或过期绑定。</p>';
        self::pagination('phones', $total, $page, $size, 'top');
        echo '<div class="jyc-table-scroll"><table class="widefat striped jyc-table" aria-label="手机号绑定列表"><thead><tr><th scope="col">账号</th><th scope="col">手机号</th><th scope="col">验证时间（北京时间）</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            try {
                $phone = Store::decrypt($row->phone_cipher);
                $row->display_phone = preg_match('/^1[3-9][0-9]{9}$/D', $phone) ? $phone : '号码暂不可读';
            } catch (\Throwable $e) {
                $row->display_phone = '号码暂不可读，请检查加密密钥';
            }
            echo '<tr data-row-id="' .
                (int) $row->id .
                '"><td>' .
                Presentation::object_html('profile', (int) $row->user_id) .
                '</td><td>' .
                esc_html($row->display_phone) .
                '</td><td>' .
                esc_html(Presentation::time($row->verified_at)) .
                '</td></tr>';
        }
        if (!$rows) {
            self::empty_row(3, '暂无手机号绑定。用户完成手机号验证后，会出现在这里。');
        }
        echo '</tbody></table></div>';
        self::pagination('phones', $total, $page, $size, 'bottom');
        echo '<details class="jyc-help"><summary>解除手机号绑定</summary><p>账号会保留，后续评论需重新验证；管理员原有安全登录方式不变。</p><form method="post" action="' .
            esc_url(admin_url('admin-post.php')) .
            '" class="jyc-inline-form">';
        self::hidden('unlink');
        echo '<label for="jyc-unlink-user">选择账号</label><select id="jyc-unlink-user" name="user_id" required><option value="">请选择本页中的账号</option>';
        foreach ($rows as $row) {
            $user = Presentation::user((int) $row->user_id);
            echo '<option value="' .
                (int) $row->user_id .
                '">' .
                esc_html($user['title'] . '（' . $row->display_phone . '）') .
                '</option>';
        }
        echo '</select><label>解绑原因 <input type="text" name="reason" required class="regular-text" placeholder="例如：用户申请更换手机号"></label><button class="button">解除选中账号的绑定</button></form></details>';
    }
    /** Latest check per item, outside WordPress spam: what the review views divide between them. */
    private static function current_scope(): string
    {
        // Each item is listed once, by its latest check, in exactly one view. Earlier checks and
        // superseded, skipped and removed records are history, listed under 全部记录 only.
        return 'id IN (SELECT MAX(id) FROM ' .
            Store::table('tasks') .
            " WHERE state IN ('done','queued','running','error') GROUP BY kind,object_id) AND NOT (kind='comment' AND EXISTS (SELECT 1 FROM " .
            $GLOBALS['wpdb']->comments .
            " c WHERE c.comment_ID=object_id AND c.comment_approved='spam'))";
    }
    /** What puts a current check in each review view; review_risk and review_resolved are generated columns. */
    private const VIEW_CONDITIONS = [
        'issues' => "state='done' AND review_risk<>'none' AND review_resolved=0",
        // Items a person has already handled are listed under 已处理 only.
        'resolved' => 'review_resolved=1',
        'clean' => "state='done' AND review_risk='none' AND review_resolved=0",
        'pending' => "state IN ('queued','running') AND review_resolved=0",
        'errors' => "state='error' AND review_resolved=0",
    ];
    private static function view_scope(string $view): string
    {
        return isset(self::VIEW_CONDITIONS[$view])
            ? self::VIEW_CONDITIONS[$view] . ' AND ' . self::current_scope()
            : '1=1';
    }
    private static function tasks(): void
    {
        global $wpdb;
        $table = Store::table('tasks');
        $context = self::context($_GET);
        $filter = $context['status'];
        $view = $context['view'];
        $scope = self::view_scope($view);
        $counts = ['all' => 0];
        foreach ($wpdb->get_results("SELECT state,COUNT(*) AS n FROM $table GROUP BY state") as $stat) {
            $counts[$stat->state] = (int) $stat->n;
            $counts['all'] += (int) $stat->n;
        }
        // All five view counts in one pass over the current checks.
        $sums = [];
        foreach (self::VIEW_CONDITIONS as $key => $condition) {
            $sums[] = "COALESCE(SUM($condition),0) AS `$key`";
        }
        $view_counts = array_map(
            'intval',
            (array) $wpdb->get_row(
                'SELECT ' . implode(',', $sums) . " FROM $table WHERE " . self::current_scope(),
                ARRAY_A,
            ),
        ) + ['all' => $counts['all']];
        // State filters are shown for 全部记录 and 等待结果 only.
        $scoped = $view === 'all' ? $counts : ['all' => $view_counts[$view]];
        if ($view === 'pending') {
            foreach (
                $wpdb->get_results("SELECT state,COUNT(*) AS n FROM $table WHERE $scope GROUP BY state")
                as $stat
            ) {
                $scoped[$stat->state] = (int) $stat->n;
            }
        }
        $where = ' WHERE (' . $scope . ')' . ($filter === 'all' ? '' : $wpdb->prepare(' AND state=%s', $filter));
        $total = $filter === 'all' ? $view_counts[$view] : (int) $wpdb->get_var("SELECT COUNT(*) FROM $table" . $where);
        [$page, $size, $offset] = self::paging('tasks', $total);
        $rows = $wpdb->get_results(
            "SELECT * FROM $table" . $where . $wpdb->prepare(' ORDER BY id DESC LIMIT %d OFFSET %d', $size, $offset),
        );
        echo '<h2 id="jyc-tab-title">审核任务</h2><p class="description">这里显示网站内容的检查进度和处理建议。历史内容不会自动下架，请查看原因后再决定如何处理。</p><div class="jyc-task-controls"><div class="jyc-toolbar">';
        foreach (['scan' => '扫描历史内容', 'work' => '立即检查一批', 'retry' => '重试失败检查'] as $op => $label) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::hidden($op);
            submit_button($label, $op === 'scan' ? 'primary' : 'secondary', 'jyc-' . $op, false);
            echo '</form>';
        }
        echo '</div>';
        echo '<div class="jyc-progress-controls"><span class="jyc-refresh-status" role="status" aria-live="polite" hidden></span><button type="button" class="button" data-jyc-refresh hidden>刷新进度</button></div><p class="description jyc-queue-summary">' .
            esc_html(self::queue_summary($counts)) .
            '</p></div>';
        echo '<nav class="jyc-statuses jyc-result-views" aria-label="按检查结果分类">';
        foreach (self::VIEWS as $key => $label) {
            echo '<a href="' .
                esc_url(self::url(['view' => $key, 'status' => 'all', 'tasks_page' => 1])) .
                '"' .
                ($view === $key ? ' aria-current="page" class="current"' : '') .
                '>' .
                esc_html($label) .
                ' <span class="count">(' .
                $view_counts[$key] .
                ')</span></a>';
        }
        echo '</nav><p class="description">' .
            esc_html(
                match ($view) {
                    'issues' => '仅列出仍需处理的风险提示；已完成人工复核或处置的内容移至“已处理”。',
                    'resolved'
                        => '保留已完成人工复核、批准或处置的记录及原始审核结果。临时隐藏、等待复核的内容仍列在“有问题的内容”。',
                    'clean' => '仅列出自动检查未发现风险的内容；评论仍按 WordPress 的人工审核流程处理。',
                    'pending' => '列出等待检查和正在检查的内容。',
                    'errors'
                        => '检查失败不代表发现风险。可重试的问题会自动重新排队，需调整内容或达到重试上限的记录保留在这里。',
                    default => '全部检查及历史记录。',
                },
            ) .
            '</p>';
        if (in_array($view, ['all', 'pending'], true)) {
            echo '<nav class="jyc-statuses" aria-label="任务状态筛选">';
            foreach (self::STATES as $state => $label) {
                if ($view === 'pending' && !in_array($state, ['all', 'queued', 'running'], true)) {
                    continue;
                }
                echo '<a href="' .
                    esc_url(self::url(['status' => $state, 'tasks_page' => 1])) .
                    '"' .
                    ($filter === $state ? ' aria-current="page" class="current"' : '') .
                    '>' .
                    esc_html($label) .
                    ' <span class="count">(' .
                    ($scoped[$state] ?? 0) .
                    ')</span></a>';
            }
            echo '</nav>';
        }
        self::pagination('tasks', $total, $page, $size, 'top');
        // Load this page's comments, posts and users in a few queries instead of one per row.
        $object_ids = static fn(array $kinds): array => array_values(
            array_unique(
                array_map(
                    static fn($row) => (int) $row->object_id,
                    array_filter($rows, static fn($row) => in_array($row->kind, $kinds, true)),
                ),
            ),
        );
        $comment_ids = $object_ids(['comment']);
        _prime_comment_caches($comment_ids, false);
        _prime_post_caches(
            array_merge(
                $object_ids(['post', 'attachment']),
                array_map(static fn($id) => (int) get_comment($id)?->comment_post_ID, $comment_ids),
            ),
            false,
            false,
        );
        cache_users($object_ids(['profile']));
        $spam = $comment_ids
            ? array_flip(
                array_map(
                    'intval',
                    $wpdb->get_col(
                        "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved='spam' AND comment_ID IN (" .
                            implode(',', $comment_ids) .
                            ')',
                    ),
                ),
            )
            : [];
        $selectable = static fn($row): bool => $row->state === 'done' &&
            !($row->kind === 'comment' && isset($spam[(int) $row->object_id]));
        $has_selectable = (bool) array_filter($rows, $selectable);
        echo '<div class="jyc-table-scroll"><table class="widefat striped jyc-table" aria-label="审核任务列表"><thead><tr><th scope="col" class="check-column"><input type="checkbox" data-jyc-select-all aria-label="全选本页" ' .
            disabled(!$has_selectable, true, false) .
            '></th><th scope="col">检查内容</th><th scope="col">检查进度</th><th scope="col">处理建议</th><th scope="col">更新时间（北京时间）</th><th scope="col" class="jyc-action-cell">操作</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $object = Presentation::object($row->kind, (int) $row->object_id);
            echo '<tr data-row-id="' .
                (int) $row->id .
                '"><th scope="row" class="check-column"><input type="checkbox" name="task_ids[]" form="jyc-bulk-form" aria-label="选择' .
                esc_attr($object['title']) .
                '" value="' .
                (int) $row->id .
                '" ' .
                disabled(!$selectable($row), true, false) .
                '></th><td class="jyc-content-cell">' .
                Presentation::object_html($row->kind, (int) $row->object_id) .
                Presentation::publication($row) .
                '</td><td>' .
                esc_html(self::STATES[$row->state] ?? '状态待确认') .
                '<div class="description">' .
                esc_html($row->mode === 'report' ? '历史内容检查' : '发布或修改后检查') .
                '</div></td><td class="jyc-result-cell">' .
                Presentation::result($row) .
                '</td><td class="jyc-time-cell">' .
                esc_html(Presentation::time($row->updated_at)) .
                '</td><td class="jyc-action-cell">' .
                self::item_review($row) .
                '</td></tr>';
        }
        if (!$rows) {
            self::empty_row(
                6,
                match ($view) {
                    'issues' => '暂无有问题的检查结果，可在“等待结果”中查看进度。',
                    'resolved' => '暂无已处理的记录。完成人工复核或处置后会出现在这里。',
                    'clean' => '暂无未发现风险的结果，检查完成后会出现在这里。',
                    'pending' => '暂无等待中的检查任务。',
                    'errors' => '暂无检查失败的内容。',
                    default => $filter === 'all'
                        ? '暂无审核任务。可点击“扫描历史内容”生成报告。'
                        : '此状态下没有任务，请切换其他状态。',
                },
            );
        }
        echo '</tbody></table></div>';
        if ($rows) {
            echo '<form id="jyc-bulk-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::hidden('dispose');
            echo '<div class="jyc-bulk"><label for="jyc-decision">批量处理</label><select id="jyc-decision" name="decision"><option value="acknowledge">标记为已复核</option><option value="hide">隐藏选中内容</option><option value="restore">恢复上次隐藏的内容</option><option value="approve">批准选中内容发布</option></select><label for="jyc-reason">原因（选填）</label><input type="text" id="jyc-reason" name="reason" class="regular-text" placeholder="填写你的复核结论或处理原因"><button class="button">应用到选中内容</button><span class="description" data-jyc-selection-count role="status" aria-live="polite">已选 0 条</span><span class="description">每次最多 50 条</span></div></form>';
        }
        self::pagination('tasks', $total, $page, $size, 'bottom');
        echo '<details class="jyc-help"><summary>队列运行与审核说明</summary><p>系统调度器会按设置持续领取任务，暂停、同时检查数和批间隔可在服务设置中调整。系统调度器离线时由 WordPress 定时任务后备执行。手动处理可运行 <code>wp compliance work</code>；历史扫描使用 <code>wp compliance scan</code>。</p><p>云端规则更新后，应递增策略版本并重新扫描。机器判断须结合人工复核；隐藏附件页面不等于撤下 OSS 原件和 CDN 缓存。</p><form method="post" action="' .
            esc_url(admin_url('admin-post.php')) .
            '">';
        self::hidden('bump_rules');
        submit_button('更新审核策略版本', 'secondary', 'jyc-bump-rules', false);
        echo '</form></details>';
    }
    /** Progress note and, for a failed check, a retry button at the top of the review dialog. */
    private static function item_progress(object $task, array $result): string
    {
        if ($task->state === 'done') {
            return '';
        }
        if ($task->state !== 'error') {
            return '<p class="jyc-item-progress">检查尚未完成。你可以先人工处理；之后的机器检查结果会保留在详情中。</p>';
        }
        if (($result['retry_stopped'] ?? '') === 'input') {
            return '<p class="jyc-item-progress">检查未能完成，这类问题（如动图、格式或尺寸不支持）重新检查也无法自动完成，请直接人工处理。</p>';
        }
        ob_start();
        echo '<form method="post" action="' .
            esc_url(admin_url('admin-post.php')) .
            '" class="jyc-item-form jyc-item-retry">';
        self::hidden('review_item');
        echo '<input type="hidden" name="task_id" value="' .
            (int) $task->id .
            '"><input type="hidden" name="fingerprint" value="' .
            esc_attr($task->fingerprint) .
            '"><input type="hidden" name="intent" value="retry"><p class="jyc-item-progress">检查未能完成。可以重新检查，也可以直接人工处理。</p><button class="button" type="submit">重新检查</button></form>';
        return ob_get_clean();
    }
    private static function item_review(object $task, bool $opener = true): string
    {
        if (
            !in_array($task->state, ['done', 'queued', 'running', 'error'], true) ||
            ($task->kind === 'comment' && Moderation::is_spam_comment((int) $task->object_id))
        ) {
            return '';
        }
        $snapshot = in_array($task->kind, ['comment', 'profile'], true)
            ? Moderation::snapshot($task->kind, (int) $task->object_id)
            : null;
        if (
            in_array($task->kind, ['comment', 'profile'], true) &&
            (!$snapshot || Moderation::fingerprint($snapshot) !== $task->fingerprint)
        ) {
            return '<p class="description">原内容已更新，请查看最新检查记录。</p>';
        }
        $result = Presentation::display_result($task);
        $dialog = 'jyc-item-' . (int) $task->id;
        $image_attributes = Images::review_attributes($task);
        ob_start();
        if ($opener) {
            echo '<button type="button" class="button jyc-item-open" data-jyc-open-item="' .
                $dialog .
                '" aria-haspopup="dialog">处理这条内容</button>';
        }
        echo '<dialog id="' .
            $dialog .
            '" class="jyc-item-review' .
            ($image_attributes !== '' ? ' jyc-has-image-editor' : '') .
            '" aria-labelledby="' .
            $dialog .
            '-title"><div class="jyc-item-header"><h2 id="' .
            $dialog .
            '-title">' .
            ($task->kind === 'comment' ? '复核这条评论' : '复核这条内容') .
            '</h2><button type="button" class="jyc-item-close" data-jyc-close-item aria-label="关闭复核窗口">×</button></div><p class="jyc-item-feedback" role="status" aria-live="polite" tabindex="-1" hidden></p>' .
            Presentation::publication($task) .
            Presentation::issue_fields($result) .
            Presentation::review_reasons($result) .
            self::item_progress($task, $result) .
            '<div class="jyc-item-panel">';
        if ($task->kind === 'comment') {
            echo '<div class="jyc-review-preview"><strong>当前署名</strong><p>' .
                esc_html($snapshot['fields']['name']) .
                '</p><strong>评论正文</strong><div class="jyc-review-body">' .
                nl2br(esc_html(wp_strip_all_tags($snapshot['fields']['content']))) .
                '</div></div>';
        }
        $object = Presentation::object($task->kind, (int) $task->object_id);
        if ($object['url']) {
            echo '<p><a href="' . esc_url($object['url']) . '">打开原编辑器</a></p>';
        }
        echo Images::inline_editor($task);
        $name_kind = in_array($task->kind, ['comment', 'profile'], true);
        $id = (int) $task->id;
        $can_publish = in_array($task->kind, ['comment', 'post'], true);
        $published =
            $can_publish &&
            ($task->kind === 'comment'
                ? (string) get_comment($task->object_id)->comment_approved === '1'
                : in_array(get_post_status($task->object_id), ['publish', 'future'], true));
        $pass = $can_publish && !$published;
        echo '<form method="post" action="' .
            esc_url(admin_url('admin-post.php')) .
            '" class="jyc-item-form jyc-review-pass">';
        self::hidden('review_item');
        echo '<input type="hidden" name="task_id" value="' .
            $id .
            '"><input type="hidden" name="fingerprint" value="' .
            esc_attr($task->fingerprint) .
            '"><input type="hidden" name="intent" value="' .
            ($pass ? 'approve' : 'acknowledge') .
            '"><label for="jyc-pass-reason-' .
            $id .
            '">复核备注（选填）</label><input type="text" id="jyc-pass-reason-' .
            $id .
            '" name="reason" maxlength="500" placeholder="可说明误判或通过原因"><button class="button button-primary" type="submit">' .
            ($pass ? '手动通过并公开' : '确认已复核') .
            '</button><p class="description">' .
            ($pass
                ? '通过后将公开这条' . ($task->kind === 'comment' ? '评论' : '内容') . '，并保留原审核提示和操作记录。'
                : '保留当前公开状态、原审核提示和操作记录。') .
            '</p></form>';
        $name_issue = false;
        foreach ($result['findings'] ?? [] as $finding) {
            if (in_array($finding['field'] ?? '', ['name', 'nickname'], true)) {
                $name_issue = true;
                break;
            }
        }

        if ($name_kind && self::review_allowed($task, 'rename')) {
            echo '<details class="jyc-name-tools"' .
                ($name_issue ? ' open' : '') .
                '><summary>' .
                ($name_issue ? '处理昵称问题' : '修改署名（可选）') .
                '</summary>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="jyc-item-form">';
            self::hidden('review_item');
            echo '<input type="hidden" name="task_id" value="' .
                $id .
                '"><input type="hidden" name="fingerprint" value="' .
                esc_attr($task->fingerprint) .
                '"><input type="hidden" name="intent" value="rename">';
            echo '<label for="jyc-name-' .
                $id .
                '">' .
                ($task->kind === 'comment' ? '这条评论的署名' : '账号公开名称') .
                '</label><input id="jyc-name-' .
                $id .
                '" type="text" name="public_name" value="' .
                esc_attr($snapshot['fields']['name']) .
                '" maxlength="100" required><p class="description">' .
                ($task->kind === 'comment'
                    ? '只修改本条评论的名字，不修改账号或其他评论。'
                    : '同步修改显示名和昵称，不修改登录账号或历史评论署名。') .
                '</p>';
            echo '<label for="jyc-name-reason-' .
                $id .
                '">修改原因（选填）</label><input id="jyc-name-reason-' .
                $id .
                '" type="text" name="reason" maxlength="500" placeholder="例如：署名不合适，改为中性名称"><div class="jyc-item-buttons"><button class="button button-primary" type="submit">改名并重新检查</button><button class="button" type="button" data-jyc-generate-name>生成新昵称</button></div><p class="description">保留原名字和操作记录；修改后不会自动公开隐藏的内容。</p></form></details>';
        }
        echo '<details class="jyc-item-more"><summary>其他处置方式</summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="jyc-item-form">';
        self::hidden('review_item');
        echo '<input type="hidden" name="task_id" value="' .
            $id .
            '"><input type="hidden" name="fingerprint" value="' .
            esc_attr($task->fingerprint) .
            '">';
        echo '<label for="jyc-item-intent-' .
            $id .
            '">处理方式</label><select id="jyc-item-intent-' .
            $id .
            '" name="intent"><option value="acknowledge">标记为已复核</option>';
        if ($can_publish) {
            if ($published) {
                echo '<option value="hide">隐藏这条' . ($task->kind === 'comment' ? '评论' : '内容') . '</option>';
            } else {
                if (Moderation::hidden_state($task) !== null) {
                    echo '<option value="restore">恢复隐藏前状态</option>';
                }
                echo '<option value="approve">人工批准公开</option>';
            }
        }
        echo '</select><label for="jyc-item-reason-' .
            $id .
            '">复核原因（选填）</label><input type="text" id="jyc-item-reason-' .
            $id .
            '" name="reason" maxlength="500" placeholder="填写你的复核结论"><button class="button" type="submit">仅处理这条</button></form>';
        echo '</details>';
        if ($task->kind === 'attachment') {
            echo '<p class="description">附件请在原编辑器修改说明或替换引用；资源直链保持现状。</p>';
        }
        echo '</div></dialog>';
        return ob_get_clean();
    }
    private static function queue_summary(array $counts): string
    {
        $queued = $counts['queued'] ?? 0;
        $running = $counts['running'] ?? 0;
        $done = $counts['done'] ?? 0;
        $failed = $counts['error'] ?? 0;
        $skipped = $counts['skipped'] ?? 0;
        $status = setting('queue_paused', false)
            ? '后台检查已暂停。'
            : ($running
                ? '后台正在检查。'
                : ($queued
                    ? '检查任务已排队。'
                    : '当前没有等待中的检查任务。'));
        $config = Worker::config();
        $driver = Worker::dispatcher_alive() ? '持续调度' : '定时调度';
        $scan = Moderation::scan_state();
        if (($scan['status'] ?? '') === 'running') {
            $phase =
                ['posts' => '文章、页面和媒体', 'comments' => '评论', 'users' => '用户资料'][$scan['phase']] ?? '内容';
            $status =
                '历史内容正在后台排队：已加入 ' . (int) $scan['objects'] . ' 条，正在处理' . $phase . '。' . $status;
        }
        return $status .
            '等待 ' .
            $queued .
            ' 条，正在检查 ' .
            $running .
            ' 条，已完成 ' .
            $done .
            ' 条，失败 ' .
            $failed .
            ' 条，已跳过 ' .
            $skipped .
            ' 条。' .
            $driver .
            '，' .
            $config['parallelism'] .
            ' 路并行，批间隔 ' .
            $config['interval'] .
            ' 秒。';
    }
    private static function audit(): void
    {
        global $wpdb;
        $table = Store::table('audit');
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        [$page, $size, $offset] = self::paging('audit', $total);
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM $table ORDER BY id DESC LIMIT %d OFFSET %d", $size, $offset),
        );
        echo '<h2 id="jyc-tab-title">操作记录</h2><p class="description">查看谁在什么时候完成了认证、复核或内容处理。时间均为北京时间。</p>';
        self::pagination('audit', $total, $page, $size, 'top');
        echo '<div class="jyc-table-scroll"><table class="widefat striped jyc-table" aria-label="操作记录列表"><thead><tr><th scope="col">时间（北京时间）</th><th scope="col">操作</th><th scope="col">相关内容</th><th scope="col">操作者</th><th scope="col">详情</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $event = Presentation::event($row);
            echo '<tr data-row-id="' .
                (int) $row->id .
                '"><td class="jyc-time-cell">' .
                esc_html(Presentation::time($row->created_at)) .
                '</td><td><strong>' .
                esc_html($event['title']) .
                '</strong><p class="description">' .
                esc_html($event['summary']) .
                '</p></td><td class="jyc-content-cell">' .
                $event['object'] .
                '</td><td>' .
                $event['actor'] .
                '</td><td>' .
                $event['technical'] .
                '</td></tr>';
        }
        if (!$rows) {
            self::empty_row(5, '暂无操作记录。认证和审核操作会记录在这里。');
        }
        echo '</tbody></table></div>';
        self::pagination('audit', $total, $page, $size, 'bottom');
    }
}
