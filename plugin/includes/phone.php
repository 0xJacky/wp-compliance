<?php

namespace Compliance;

defined('ABSPATH') || exit();

final class Phone
{
    private static bool $assets_loaded = false;
    private static bool $modal_rendered = false;
    private static int $form_sequence = 0;
    public static function boot(): void
    {
        add_action('template_redirect', static function () {
            $post = get_post();
            if (
                enabled() &&
                $post &&
                array_filter(self::shortcode_tags(), static fn($tag) => has_shortcode($post->post_content, $tag))
            ) {
                if (!defined('DONOTCACHEPAGE')) {
                    define('DONOTCACHEPAGE', true);
                }
                nocache_headers();
                header('Vary: Cookie', false);
            }
        });
        add_action('rest_api_init', function () {
            $namespaces = array_merge(['compliance/v1'], (array) get_option('compliance_legacy_rest_namespaces', []));
            foreach (array_unique($namespaces) as $namespace) {
                if (!is_string($namespace) || !preg_match('~^[a-z0-9-]+/v[0-9]+$~D', $namespace)) {
                    continue;
                }
                register_rest_route($namespace, '/phone/session', [
                    'methods' => 'GET',
                    'callback' => [self::class, 'session'],
                    'permission_callback' => '__return_true',
                ]);
                foreach (['send', 'verify'] as $method) {
                    register_rest_route($namespace, '/phone/' . $method, [
                        'methods' => 'POST',
                        'callback' => [self::class, $method],
                        'permission_callback' => [self::class, 'allowed'],
                    ]);
                }
            }
        });
        foreach (self::shortcode_tags() as $tag) {
            add_shortcode($tag, [self::class, 'form']);
        }
        add_action('wp_enqueue_scripts', [self::class, 'assets']);
        add_action('login_enqueue_scripts', [self::class, 'assets']);
        add_action('wp_footer', [self::class, 'modal']);
        add_action('login_footer', [self::class, 'modal']);
        add_action('wp_ajax_jyc_phone_session', [self::class, 'ajax_session']);
        add_action('wp_ajax_nopriv_jyc_phone_session', [self::class, 'ajax_session']);
        add_action('login_form', static function () {
            if (enabled() && !self::fallback()) {
                echo '<p><a data-jyc-phone-open href="' .
                    esc_url(self::url(self::return_url())) .
                    '">手机号登录</a></p>';
            }
        });
        add_filter('login_message', static function ($message) {
            return enabled() && self::fallback() ? $message . self::form() : $message;
        });
        add_filter('login_body_class', static function ($classes) {
            if (enabled() && self::fallback()) {
                $classes[] = 'jyc-phone-fallback';
            }
            return $classes;
        });
        add_filter(
            'login_url',
            static function ($url, $redirect, $force) {
                if (
                    !enabled() ||
                    $force ||
                    is_admin() ||
                    basename($_SERVER['PHP_SELF'] ?? '') === 'wp-login.php' ||
                    str_starts_with((string) $redirect, admin_url())
                ) {
                    return $url;
                }
                return self::url($redirect ?: home_url('/'));
            },
            10,
            3,
        );
        add_filter('comment_form_defaults', static function ($defaults) {
            if (!enabled()) {
                return $defaults;
            }
            $target = (get_permalink() ?: home_url('/')) . '#respond';
            $url = esc_url(self::url($target));
            if (!is_user_logged_in()) {
                $defaults['must_log_in'] =
                    '<p class="must-log-in jyc-comment-auth">登录后即可发表评论。<a class="jyc-phone-trigger" data-jyc-phone-open href="' .
                    $url .
                    '">手机号登录</a></p>';
            } elseif (!self::can_comment(get_current_user_id())) {
                $defaults['logged_in_as'] =
                    '<p class="jyc-comment-auth">发表评论前请先 <a data-jyc-phone-open href="' .
                    $url .
                    '">验证手机号</a>。</p>';
            }
            return $defaults;
        });
        add_filter('preprocess_comment', [self::class, 'guard_comment'], 1);
        add_filter('registration_errors', [self::class, 'registration_errors'], 20, 3);
        // Core registers its flood filter inside this action, at priority 10.
        add_action('check_comment_flood', [self::class, 'replace_flood_check'], 11);
        add_filter(
            'rest_pre_insert_comment',
            function ($prepared, $request) {
                if (enabled() && !self::can_comment(get_current_user_id())) {
                    return new \WP_Error('jyc_phone_required', '请登录并验证手机号后再发表评论。', ['status' => 403]);
                }
                return $prepared;
            },
            1,
            2,
        );
        add_filter('pre_option_comment_registration', static fn($pre) => enabled() ? '1' : $pre);
        // Core REST checks name/email even for authenticated accounts. A phone-only
        // account has no email; never fabricate one or weaken guest validation.
        add_filter(
            'pre_option_require_name_email',
            static fn($pre) => enabled() &&
            defined('REST_REQUEST') &&
            REST_REQUEST &&
            self::can_comment(get_current_user_id())
                ? '0'
                : $pre,
        );
        add_filter('wp_privacy_personal_data_exporters', function ($items) {
            $items['compliance-phone'] = [
                'exporter_friendly_name' => '手机号认证',
                'callback' => [self::class, 'export'],
            ];
            return $items;
        });
        add_filter('wp_privacy_personal_data_erasers', function ($items) {
            $items['compliance-phone'] = ['eraser_friendly_name' => '手机号认证', 'callback' => [self::class, 'erase']];
            return $items;
        });
        add_action('delete_user', [self::class, 'delete_user']);
    }
    private static function shortcode_tags(): array
    {
        return array_values(
            array_unique(
                array_filter(
                    array_merge(['compliance_phone'], (array) get_option('compliance_legacy_shortcodes', [])),
                    static fn($tag) => is_string($tag) && preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $tag),
                ),
            ),
        );
    }
    public static function verified(int $uid): bool
    {
        if (!$uid) {
            return false;
        }
        global $wpdb;
        return (bool) $wpdb->get_var(
            $wpdb->prepare('SELECT id FROM ' . Store::table('phones') . ' WHERE user_id=%d', $uid),
        );
    }
    public static function phone_exempt(int $uid): bool
    {
        return $uid > 0 && user_can($uid, 'manage_options');
    }
    public static function can_comment(int $uid): bool
    {
        return $uid > 0 && (self::phone_exempt($uid) || self::verified($uid));
    }
    /**
     * New accounts per client IP and for the whole site. Only accounts actually created
     * count; existing accounts signing in are not limited here.
     */
    /**
     * The client for rate limits: the web server's REMOTE_ADDR (never a forwarded header), with
     * IPv6 reduced to its /64, since one subscriber line is usually given a whole /64.
     */
    private static function client(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $packed = @inet_pton($ip);
        return $packed !== false && strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) . '::/64' : $ip;
    }
    private static function take_registration(): ?array
    {
        $ip = self::client();
        return Store::take([
            ['register-ip-hour:' . $ip, 3, HOUR_IN_SECONDS],
            ['register-ip-day:' . $ip, 10, DAY_IN_SECONDS],
            ['register-site-day', 100, DAY_IN_SECONDS],
        ]);
    }
    /**
     * Native WordPress registration: check the username right away, since it becomes the
     * public display name and nickname, then apply the same registration limits.
     */
    public static function registration_errors(\WP_Error $errors, string $login, string $email): \WP_Error
    {
        if (!enabled() || $errors->has_errors()) {
            return $errors;
        }
        $verdict = Moderation::check_public_name($login);
        if ($verdict !== 'clean') {
            $errors->add(
                'jyc_register_name',
                $verdict === 'risk' ? '这个用户名需要人工复核，请换一个用户名。' : '暂时无法检查用户名，请稍后再试。',
            );
            return $errors;
        }
        if (self::take_registration() === null) {
            $errors->add('jyc_register_rate', '注册过于频繁，请稍后再试。');
        }
        return $errors;
    }
    public static function replace_flood_check(): void
    {
        if (remove_filter('wp_is_comment_flood', 'wp_check_comment_flood', 10)) {
            add_filter('wp_is_comment_flood', [self::class, 'comment_flood'], 10, 5);
        }
    }
    /**
     * Core matches recent comments by user OR author email. Phone-only accounts have no
     * email, so `comment_author_email = ''` would put every such reader in one shared
     * 15-second window. Match those accounts by user only; core handles everything else.
     */
    public static function comment_flood($is_flood, $ip, $email, $date, $avoid_die = false)
    {
        if ($email === '' && is_user_logged_in()) {
            // sanitize_email() empties this value, so no stored comment can match it.
            $email = '#no-email';
        }
        return wp_check_comment_flood($is_flood, $ip, $email, $date, $avoid_die);
    }
    public static function guard_comment(array $data): array
    {
        if (enabled() && !self::can_comment(get_current_user_id())) {
            wp_die('请登录并验证手机号后再发表评论。', '需要手机号验证', ['response' => 403]);
        }
        // Never trust a submitted user_ID, name or email to identify the authenticated author.
        if (enabled()) {
            $user = wp_get_current_user();
            $data['user_id'] = $user->ID;
            $data['user_ID'] = $user->ID;
            $data['comment_author'] = $user->display_name;
            $data['comment_author_email'] = $user->user_email;
            $data['comment_author_url'] = $user->user_url;
        }
        return $data;
    }
    private static function session_id(): string
    {
        return (string) ($_COOKIE['jyc_session'] ?? '');
    }
    public static function session(): \WP_REST_Response|\WP_Error
    {
        if (!enabled()) {
            return new \WP_Error('jyc_disabled', '手机号认证尚未启用。', ['status' => 503]);
        }
        $sid = self::session_id();
        if (!preg_match('/^[a-f0-9]{64}$/D', $sid)) {
            $sid = bin2hex(random_bytes(32));
            setcookie('jyc_session', $sid, [
                'expires' => time() + 3600,
                'path' => '/',
                'secure' => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE['jyc_session'] = $sid;
        }
        $response = new \WP_REST_Response([
            'csrf' => hash_hmac('sha256', $sid, wp_salt('nonce')),
            'logged_in' => is_user_logged_in(),
            'verified' => self::verified(get_current_user_id()),
            'phone_exempt' => self::phone_exempt(get_current_user_id()),
            'can_comment' => self::can_comment(get_current_user_id()),
            'mock' => local_test(),
        ]);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }
    /** Whether a URL has this site's scheme, host and port. */
    private static function same_origin(string $url): bool
    {
        $expected = wp_parse_url(home_url('/'));
        $given = wp_parse_url($url);
        foreach (['scheme', 'host', 'port'] as $part) {
            if (($expected[$part] ?? '') !== ($given[$part] ?? '')) {
                return false;
            }
        }
        return true;
    }
    public static function allowed(\WP_REST_Request $request): bool|\WP_Error
    {
        if (!enabled()) {
            return new \WP_Error('jyc_disabled', '手机号认证尚未启用。', ['status' => 503]);
        }
        if (!self::same_origin((string) ($request->get_header('origin') ?: $request->get_header('referer')))) {
            return new \WP_Error('jyc_origin', '请从本站页面提交验证。', ['status' => 403]);
        }
        $sid = self::session_id();
        if (
            !preg_match('/^[a-f0-9]{64}$/D', $sid) ||
            !hash_equals(hash_hmac('sha256', $sid, wp_salt('nonce')), (string) $request->get_header('x-jyc-csrf'))
        ) {
            return new \WP_Error('jyc_csrf', '验证会话已失效，请刷新页面。', ['status' => 403]);
        }
        if (wp_get_environment_type() === 'production' && !is_ssl()) {
            return new \WP_Error('jyc_https', '正式环境必须使用 HTTPS。', ['status' => 503]);
        }
        return true;
    }
    public static function send(\WP_REST_Request $req): \WP_REST_Response|\WP_Error
    {
        global $wpdb;
        $phone = preg_replace('/\s+/', '', (string) $req->get_param('phone'));
        if (!preg_match('/^1[3-9][0-9]{9}$/D', $phone)) {
            return new \WP_Error('jyc_phone', '请输入中国大陆 11 位手机号。', ['status' => 400]);
        }
        if ($req->get_param('consent') !== true) {
            return new \WP_Error('jyc_consent', '请先阅读并同意手机号认证说明及隐私政策。', ['status' => 400]);
        }
        // Only messages actually handed to the provider count against the limits.
        // PNVS enforces its own 60-second interval, so refunding a failed send cannot double-send.
        $counted = [];
        $id = '';
        $sent = false;
        $refund = static function () use (&$counted, &$id, $wpdb): void {
            foreach ($counted as $bucket) {
                Store::release($bucket);
            }
            if ($id !== '') {
                $wpdb->delete(Store::table('challenges'), ['id' => $id, 'state' => 'sending']);
            }
        };
        try {
            $phone_hash = Store::hash($phone);
            $counted = Store::take([
                ['sms-cooldown:' . $phone_hash, 1, 60],
                ['sms-phone:' . $phone_hash, 5, 86400],
                // Sessions are free to start, so this bounds a script that rotates numbers.
                ['sms-session:' . Store::hash(self::session_id()), 5, 3600],
                ['sms-ip:' . self::client(), 20, 3600],
                ['sms-site', max(1, (int) setting('sms_daily_limit', 100)), 86400],
            ]);
            if ($counted === null) {
                return new \WP_Error('jyc_rate', '发送过于频繁或已达今日额度，请稍后再试。', ['status' => 429]);
            }
            $id = bin2hex(random_bytes(32));
            $out = bin2hex(random_bytes(16));
            $ok = $wpdb->insert(Store::table('challenges'), [
                'id' => $id,
                'session_hash' => Store::hash(self::session_id()),
                'phone_cipher' => Store::encrypt($phone),
                'phone_hash' => $phone_hash,
                'user_id' => get_current_user_id(),
                'out_id' => $out,
                'expires' => time() + 300,
                'state' => 'sending',
            ]);
            if (!$ok) {
                throw new \RuntimeException('验证会话创建失败。');
            }
            Provider::sms_send($phone, $out);
            $sent = true;
            $wpdb->update(Store::table('challenges'), ['state' => 'ready'], ['id' => $id]);
            Store::audit('sms_sent', 'challenge:' . substr($id, 0, 12));
            return new \WP_REST_Response(['challenge' => $id, 'expires_in' => 300, 'retry_after' => 60], 200, [
                'Cache-Control' => 'no-store',
            ]);
        } catch (\Throwable $e) {
            if (!$sent) {
                $refund();
            }
            return new \WP_Error('jyc_send_failed', $e->getMessage(), ['status' => 503]);
        }
    }
    public static function verify(\WP_REST_Request $req): \WP_REST_Response|\WP_Error
    {
        global $wpdb;
        $id = (string) $req->get_param('challenge');
        $code = (string) $req->get_param('code');
        if (!preg_match('/^[a-f0-9]{64}$/D', $id) || !preg_match('/^[0-9]{6}$/D', $code)) {
            return new \WP_Error('jyc_code', '请输入六位验证码。', ['status' => 400]);
        }
        $table = Store::table('challenges');
        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%s", $id));
            if (
                !$row ||
                !hash_equals($row->session_hash, Store::hash(self::session_id())) ||
                (int) $row->user_id !== get_current_user_id() ||
                (int) $row->expires < time()
            ) {
                return new \WP_Error('jyc_expired', '验证码会话已过期，请重新获取。', ['status' => 400]);
            }
            $claimed = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET state='checking',attempts=attempts+1 WHERE id=%s AND state='ready' AND attempts<5 AND expires>=%d",
                    $id,
                    time(),
                ),
            );
            if ($claimed !== 1) {
                return new \WP_Error('jyc_consumed', '验证码不可用、正在验证或错误次数过多。', ['status' => 409]);
            }
            try {
                $pass = Provider::sms_check(Store::decrypt($row->phone_cipher), $code, $row->out_id);
            } catch (\Throwable $e) {
                $wpdb->update($table, ['state' => 'ready'], ['id' => $id]);
                throw $e;
            }
            if (!$pass) {
                $wpdb->update($table, ['state' => 'ready'], ['id' => $id]);
                return new \WP_Error('jyc_wrong_code', '验证码不正确。', ['status' => 400]);
            }
            // A passing proof is consumed before account operations. Any failure requires a new proof.
            $wpdb->update($table, ['state' => 'consumed'], ['id' => $id]);
            $lock = 'jyc-' . substr(hash('sha256', $wpdb->prefix . $row->phone_hash), 0, 50);
            if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)', $lock)) !== '1') {
                throw new \RuntimeException('账号绑定繁忙，请稍后重新获取验证码。');
            }
            try {
                $phones = Store::table('phones');
                $bound = $wpdb->get_row($wpdb->prepare("SELECT * FROM $phones WHERE phone_hash=%s", $row->phone_hash));
                $uid = get_current_user_id();
                if ($uid) {
                    if ($bound && (int) $bound->user_id !== $uid) {
                        return new \WP_Error('jyc_bound', '该手机号已绑定其他账号，请使用原账号。', ['status' => 409]);
                    }
                    $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM $phones WHERE user_id=%d", $uid));
                    if ($old && $old->phone_hash !== $row->phone_hash) {
                        return new \WP_Error('jyc_rebind', '更换已绑定手机号需要管理员通过受保护的账号恢复流程处理。', [
                            'status' => 409,
                        ]);
                    }
                } elseif ($bound) {
                    $uid = (int) $bound->user_id;
                    $user = get_user_by('id', $uid);
                    if (
                        !$user ||
                        $user->roles !== ['subscriber'] ||
                        user_can($uid, 'edit_posts') ||
                        user_can($uid, 'manage_options') ||
                        user_can($uid, 'edit_users')
                    ) {
                        return new \WP_Error('jyc_privileged', '该账号请使用原有账号或通行密钥登录。', [
                            'status' => 403,
                        ]);
                    }
                } else {
                    $registration = self::take_registration();
                    if ($registration === null) {
                        return new \WP_Error('jyc_register_rate', '注册过于频繁，请稍后再试。', ['status' => 429]);
                    }
                    $login = 'phone_' . bin2hex(random_bytes(10));
                    $uid = wp_insert_user([
                        'user_login' => $login,
                        'user_pass' => wp_generate_password(40, true, true),
                        'display_name' => '读者' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6)),
                        'role' => 'subscriber',
                    ]);
                    if (is_wp_error($uid)) {
                        array_map([Store::class, 'release'], $registration);
                        throw new \RuntimeException('账号创建失败，请重新获取验证码。');
                    }
                }
                if (!$bound) {
                    $phone = Store::decrypt($row->phone_cipher);
                    $saved = $wpdb->insert($phones, [
                        'user_id' => $uid,
                        'phone_hash' => $row->phone_hash,
                        'phone_cipher' => $row->phone_cipher,
                        'last4' => substr($phone, -4),
                        'verified_at' => current_time('mysql', true),
                    ]);
                    if (!$saved) {
                        // Uniqueness constraints fail closed under concurrent verification.
                        return new \WP_Error('jyc_binding_race', '绑定未完成，请重新登录后核实账号。', [
                            'status' => 409,
                        ]);
                    }
                }
                if (!is_user_logged_in()) {
                    wp_set_current_user($uid);
                    wp_set_auth_cookie($uid, false, is_ssl());
                    do_action('wp_login', get_userdata($uid)->user_login, get_userdata($uid));
                }
                Store::audit('phone_verified', 'user:' . $uid, [
                    'method' => 'aliyun_sms',
                    'request_ref' => $row->out_id,
                ]);
                $target = trim((string) $req->get_param('redirect_to'));
                return new \WP_REST_Response(
                    [
                        'verified' => true,
                        'redirect' => $target !== '' ? wp_validate_redirect($target, home_url('/')) : home_url('/'),
                    ],
                    200,
                    ['Cache-Control' => 'no-store'],
                );
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        } catch (\Throwable $e) {
            return new \WP_Error('jyc_verify_failed', $e->getMessage(), ['status' => 503]);
        }
    }
    private static function fallback(): bool
    {
        return isset($_GET['jyc_phone']) &&
            ($_SERVER['PHP_SELF'] ?? '') !== '' &&
            basename($_SERVER['PHP_SELF']) === 'wp-login.php';
    }
    public static function return_url(): string
    {
        $target = $_GET['redirect_to'] ?? '';
        $target = is_string($target) ? trim(wp_unslash($target)) : '';
        return $target !== '' ? wp_validate_redirect($target, home_url('/')) : home_url('/');
    }
    public static function url(string $redirect = ''): string
    {
        return add_query_arg(
            [
                'jyc_phone' => '1',
                'redirect_to' => rawurlencode(wp_validate_redirect($redirect ?: home_url('/'), home_url('/'))),
            ],
            site_url('wp-login.php', 'login'),
        );
    }
    public static function assets(): void
    {
        if (!enabled() || self::$assets_loaded) {
            return;
        }
        self::$assets_loaded = true;
        wp_enqueue_script('jyc-phone', asset_url('phone.js'), [], VERSION, true);
        wp_enqueue_style('jyc-phone', asset_url('phone.css'), [], VERSION);
        // No account nonce in cacheable article HTML. Fetch a fresh session on interaction.
        wp_localize_script('jyc-phone', 'JYC', [
            'api' => rest_url('compliance/v1/phone/'),
            'sessionUrl' => admin_url('admin-ajax.php?action=jyc_phone_session'),
            'nativeLogin' => site_url('wp-login.php', 'login'),
        ]);
    }
    public static function ajax_session(): void
    {
        nocache_headers();
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && !self::same_origin($origin)) {
            wp_send_json_error(['message' => '请从本站打开验证窗口。'], 403);
        }
        $response = self::session();
        if (is_wp_error($response)) {
            wp_send_json_error(
                ['code' => $response->get_error_code(), 'message' => $response->get_error_message()],
                503,
            );
        }
        $data = $response->get_data();
        $data['nonce'] = is_user_logged_in() ? wp_create_nonce('wp_rest') : '';
        wp_send_json_success($data);
    }
    public static function modal(): void
    {
        if (!enabled() || self::$modal_rendered || self::fallback()) {
            return;
        }
        self::$modal_rendered = true;
        self::assets();
        echo '<dialog id="jyc-phone-dialog" class="jyc-phone-dialog" aria-labelledby="jyc-phone-dialog-title">' .
            self::markup(true) .
            '</dialog>';
    }
    private static function markup(bool $modal = false): string
    {
        $id = 'jyc-phone-' . ++self::$form_sequence;
        $title_id = $modal ? 'jyc-phone-dialog-title' : $id . '-title';
        $privacy = get_privacy_policy_url();
        $account = add_query_arg('redirect_to', rawurlencode(self::return_url()), site_url('wp-login.php', 'login'));
        return '<div class="jyc-phone" data-jyc-auth>' .
            ($modal
                ? '<button type="button" class="jyc-dialog-close" data-jyc-close aria-label="关闭手机号登录">×</button>'
                : '') .
            '<h2 id="' .
            esc_attr($title_id) .
            '" data-jyc-title>手机号登录</h2><p class="jyc-phone-hint" data-jyc-hint>首次验证会自动创建账号，前台使用昵称。</p>' .
            (local_test() ? '<p class="jyc-test">本地模拟测试，验证码 654321，不发送真实短信。</p>' : '') .
            '<form class="jyc-phone-form" method="post" action="' .
            esc_url(self::url(self::return_url())) .
            '" data-jyc-phone-form novalidate><label for="' .
            $id .
            '-number">中国大陆手机号</label><input id="' .
            $id .
            '-number" type="tel" name="phone" inputmode="tel" autocomplete="tel-national" placeholder="请输入 11 位手机号" pattern="1[3-9][0-9]{9}" required maxlength="11"><label for="' .
            $id .
            '-code">短信验证码</label><div class="jyc-code-row"><input id="' .
            $id .
            '-code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="6 位验证码" pattern="[0-9]{6}" required maxlength="6"><button type="button" class="jyc-send" data-jyc-send disabled>获取验证码</button></div><label class="jyc-consent"><input type="checkbox" name="consent" required><span>我同意为账号认证处理手机号，并已阅读' .
            ($privacy
                ? '<a href="' . esc_url($privacy) . '" target="_blank" rel="noopener">隐私政策</a>'
                : '本站手机号认证隐私说明') .
            '。</span></label><input type="hidden" name="redirect_to" value="' .
            esc_attr(self::return_url()) .
            '"><button class="jyc-submit" type="submit" data-jyc-submit disabled>登录并继续</button><p class="jyc-phone-status" role="status" aria-live="polite" data-jyc-status></p></form><p data-jyc-verified hidden>你的账号已完成手机号验证，可以继续评论。</p><button class="jyc-submit" type="button" data-jyc-continue hidden>继续评论</button><p class="jyc-account-login"><a data-jyc-account href="' .
            esc_url($account) .
            '">使用原有账号登录</a></p><noscript><p>请启用 JavaScript 后使用手机号验证，或使用原有账号登录。</p></noscript></div>';
    }
    public static function form(): string
    {
        if (!enabled()) {
            return '<p>手机号认证暂未启用。</p>';
        }
        self::assets();
        if (self::phone_exempt(get_current_user_id())) {
            return '<p>管理员可直接发表评论，无需验证手机号。<a href="' .
                esc_url(self::return_url()) .
                '">返回原页面</a></p>';
        }
        if (self::verified(get_current_user_id())) {
            return '<p>你的账号已完成手机号验证。<a href="' . esc_url(self::return_url()) . '">返回原页面</a></p>';
        }
        return self::markup(false);
    }
    public static function export(string $email, int $page = 1): array
    {
        global $wpdb;
        $user = get_user_by('email', $email);
        $data = [];
        if ($user) {
            $row = $wpdb->get_row(
                $wpdb->prepare('SELECT * FROM ' . Store::table('phones') . ' WHERE user_id=%d', $user->ID),
            );
            if ($row) {
                $data[] = [
                    'group_id' => 'jyc-phone',
                    'group_label' => '手机号认证',
                    'item_id' => 'jyc-phone-' . $user->ID,
                    'data' => [
                        ['name' => '手机号', 'value' => Store::decrypt($row->phone_cipher)],
                        ['name' => '认证时间（UTC）', 'value' => $row->verified_at],
                    ],
                ];
            }
        }
        return ['data' => $data, 'done' => true];
    }
    public static function erase(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        if ($user) {
            self::delete_user($user->ID);
        }
        return [
            'items_removed' => (bool) $user,
            'items_retained' => false,
            'messages' => ['手机号绑定已移除，后续评论需重新验证。'],
            'done' => true,
        ];
    }
    public static function delete_user(int $uid): void
    {
        global $wpdb;
        $wpdb->delete(Store::table('phones'), ['user_id' => $uid]);
        $wpdb->delete(Store::table('challenges'), ['user_id' => $uid]);
    }
}
