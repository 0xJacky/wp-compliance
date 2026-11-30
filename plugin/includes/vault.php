<?php

namespace Compliance;

defined('ABSPATH') || exit();

/** Credentials are encrypted with existing WordPress salts; no extra file key is required. */
final class Vault
{
    public const OPTION = 'jyc_secrets';
    public const FIELDS = [
        'aliyun_access_key_id' => 'JYC_ALIYUN_ACCESS_KEY_ID',
        'aliyun_access_key_secret' => 'JYC_ALIYUN_ACCESS_KEY_SECRET',
        'aliyun_security_token' => 'JYC_ALIYUN_SECURITY_TOKEN',
        'phone_encryption_key' => 'JYC_ENCRYPTION_KEY',
    ];

    public static function manages(string $name): bool
    {
        return in_array($name, self::FIELDS, true);
    }
    private static function legacy(string $name): string
    {
        return defined($name) ? (string) constant($name) : (string) getenv($name);
    }
    private static function wrapping_key(): string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new \RuntimeException('服务器需要启用 PHP Sodium 扩展，才能保存密钥。');
        }
        return hash_hkdf(
            'sha256',
            wp_salt('auth') . "\0" . wp_salt('secure_auth'),
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            'compliance-vault-v2',
        );
    }
    private static function seal(array $values): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return [
            'version' => 2,
            'nonce' => base64_encode($nonce),
            'ciphertext' => base64_encode(
                sodium_crypto_secretbox(wp_json_encode($values), $nonce, self::wrapping_key()),
            ),
        ];
    }
    private static function open(mixed $sealed): array
    {
        if (!is_array($sealed) || ($sealed['version'] ?? 0) !== 2) {
            throw new \RuntimeException('保存的密钥无法读取，请从站点备份恢复密钥配置。');
        }
        $nonce = base64_decode((string) ($sealed['nonce'] ?? ''), true);
        $cipher = base64_decode((string) ($sealed['ciphertext'] ?? ''), true);
        if (
            $nonce === false ||
            strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ||
            $cipher === false ||
            strlen($cipher) < SODIUM_CRYPTO_SECRETBOX_MACBYTES
        ) {
            throw new \RuntimeException('保存的密钥数据不完整，请从站点备份恢复。');
        }
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::wrapping_key());
        if ($plain === false) {
            throw new \RuntimeException('保存的密钥无法解密，请恢复此站点原有的 WordPress 安全盐和密钥备份。');
        }
        $values = json_decode($plain, true);
        if (!is_array($values)) {
            throw new \RuntimeException('保存的密钥数据无法解析。');
        }
        foreach (self::FIELDS as $name) {
            if (!isset($values[$name]) || !is_string($values[$name])) {
                throw new \RuntimeException('保存的密钥配置不完整。');
            }
        }
        return $values;
    }
    public static function ensure(): void
    {
        $sealed = get_option(self::OPTION, null);
        if ($sealed !== null) {
            self::open($sealed);
            return;
        }
        $values = [];
        foreach (self::FIELDS as $name) {
            $values[$name] = self::legacy($name);
        }
        if ($values['JYC_ENCRYPTION_KEY'] === '') {
            $values['JYC_ENCRYPTION_KEY'] = base64_encode(random_bytes(32));
        }
        $raw = base64_decode($values['JYC_ENCRYPTION_KEY'], true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException('现有手机号加密密钥无效。请先恢复原密钥，避免已有绑定无法读取。');
        }
        // add_option is atomic: concurrent initializers must use the winning key.
        if (!add_option(self::OPTION, self::seal($values), '', false)) {
            wp_cache_delete(self::OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
            self::open(get_option(self::OPTION, null));
        }
    }
    public static function get(string $name): string
    {
        $sealed = get_option(self::OPTION, null);
        if ($sealed === null) {
            return self::legacy($name);
        }
        return self::open($sealed)[$name] ?? '';
    }
    /** Build a candidate without persisting submitted values. Empty fields preserve saved values. */
    public static function prepare(array $input): array
    {
        if (!current_user_can('manage_options')) {
            throw new \RuntimeException('只有站点管理员可以修改密钥。');
        }
        self::ensure();
        $sealed = get_option(self::OPTION);
        $old = self::open($sealed);
        $next = $old;
        foreach (self::FIELDS as $field => $name) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if (!is_string($input[$field])) {
                throw new \RuntimeException('密钥格式不正确，请重新填写。');
            }
            $value = trim(wp_unslash($input[$field]));
            if ($value === '') {
                continue;
            }
            if (strlen($value) > 16384 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new \RuntimeException('密钥包含不支持的字符或长度过长，请重新复制。');
            }
            $next[$name] = $value;
        }
        if (!empty($input['clear_security_token'])) {
            $next['JYC_ALIYUN_SECURITY_TOKEN'] = '';
        }
        $raw = base64_decode($next['JYC_ENCRYPTION_KEY'], true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException('手机号加密密钥应为 32 字节随机数据的 Base64。通常无需填写，系统会自动配置。');
        }
        if (!hash_equals($old['JYC_ENCRYPTION_KEY'], $next['JYC_ENCRYPTION_KEY'])) {
            global $wpdb;
            $bound = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Store::table('phones'));
            $active = (int) $wpdb->get_var(
                $wpdb->prepare('SELECT COUNT(*) FROM ' . Store::table('challenges') . ' WHERE expires>=%d', time()),
            );
            if ($bound || $active) {
                throw new \RuntimeException(
                    '已有手机号绑定或正在使用的验证码，不能直接更换数据加密密钥。请留空保留原值。',
                );
            }
        }
        return ['values' => $next, 'previous' => $old, 'sealed' => $sealed];
    }
    /** Keep valid fields even when another submitted field is invalid. Never retain raw input. */
    public static function prepare_partial(array $input): array
    {
        $prepared = self::prepare([]);
        $errors = [];
        foreach (self::FIELDS as $field => $name) {
            $candidate = [];
            if (array_key_exists($field, $input)) {
                $candidate[$field] = $input[$field];
            }
            if ($field === 'aliyun_security_token' && !empty($input['clear_security_token'])) {
                $candidate['clear_security_token'] = 1;
            }
            if (!$candidate) {
                continue;
            }
            try {
                $validated = self::prepare($candidate);
                $prepared['values'][$name] = $validated['values'][$name];
            } catch (\Throwable $e) {
                $errors[$field] = $e->getMessage();
            }
        }
        return $prepared + ['errors' => $errors];
    }
    public static function commit(array $prepared): void
    {
        if (!current_user_can('manage_options')) {
            throw new \RuntimeException('只有站点管理员可以修改密钥。');
        }
        if ($prepared['values'] === $prepared['previous']) {
            return;
        }
        global $wpdb;
        $new = self::seal($prepared['values']);
        $changed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value=%s,autoload='off' WHERE option_name=%s AND option_value=%s",
                maybe_serialize($new),
                self::OPTION,
                maybe_serialize($prepared['sealed']),
            ),
        );
        if ($changed !== 1) {
            throw new \RuntimeException('密钥设置刚被其他管理员更新，请刷新页面后重新保存。');
        }
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
    }
}
