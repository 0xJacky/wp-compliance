<?php

namespace Compliance;

defined('ABSPATH') || exit();

final class Store
{
    /** Bump when a table definition changes; maybe_upgrade() then reapplies the schema. */
    public const SCHEMA_VERSION = 4;
    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'jyc_' . $name;
    }
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $schemas = [
            'phones' =>
                'id bigint unsigned NOT NULL AUTO_INCREMENT, user_id bigint unsigned NOT NULL, phone_hash char(64) NOT NULL, phone_cipher text NOT NULL, last4 char(4) NOT NULL, verified_at datetime NOT NULL, PRIMARY KEY  (id), UNIQUE KEY user_id (user_id), UNIQUE KEY phone_hash (phone_hash)',
            'challenges' =>
                'id char(64) NOT NULL, session_hash char(64) NOT NULL, phone_cipher text NOT NULL, phone_hash char(64) NOT NULL, user_id bigint unsigned NOT NULL DEFAULT 0, out_id varchar(64) NOT NULL, expires bigint unsigned NOT NULL, attempts int NOT NULL DEFAULT 0, state varchar(16) NOT NULL, PRIMARY KEY  (id), KEY expires (expires)',
            'limits' =>
                'bucket char(64) NOT NULL, hits int unsigned NOT NULL DEFAULT 0, expires bigint unsigned NOT NULL, PRIMARY KEY  (bucket), KEY expires (expires)',
            'tasks' =>
                'id bigint unsigned NOT NULL AUTO_INCREMENT, task_key char(64) NOT NULL, kind varchar(24) NOT NULL, object_id bigint unsigned NOT NULL, mode varchar(12) NOT NULL, fingerprint char(64) NOT NULL, state varchar(16) NOT NULL DEFAULT \'queued\', tries int NOT NULL DEFAULT 0, available bigint unsigned NOT NULL DEFAULT 0, lease_until bigint unsigned NOT NULL DEFAULT 0, claim_token varchar(64) NOT NULL DEFAULT \'\', result longtext NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, ' .
                self::review_columns() .
                ', PRIMARY KEY  (id), UNIQUE KEY task_key (task_key), KEY queue (state,available,lease_until), KEY claim (state,mode,id), KEY object_ref (kind,object_id), KEY review_view (state,review_risk,review_resolved,kind,object_id)',
            'audit' =>
                'id bigint unsigned NOT NULL AUTO_INCREMENT, actor bigint unsigned NOT NULL DEFAULT 0, event varchar(64) NOT NULL, object_ref varchar(128) NOT NULL, detail text NOT NULL, created_at datetime NOT NULL, PRIMARY KEY  (id), KEY created_at (created_at), KEY object_event (object_ref,event,id)',
        ];
        foreach ($schemas as $name => $schema) {
            $schema = str_replace(', ', ",\n", $schema);
            dbDelta('CREATE TABLE ' . self::table($name) . " (\n" . $schema . "\n) $collate;");
        }
        update_option('jyc_schema', (string) self::SCHEMA_VERSION, true);
    }
    /** A MySQL advisory lock name unique to this site's database and table prefix. */
    public static function lock_name(string $suffix): string
    {
        global $wpdb;
        return 'jyc:' . substr(hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 24) . ':' . $suffix;
    }
    /** Plugin updates replace files without reactivation, so apply schema changes on first use. */
    public static function maybe_upgrade(int $wait = 10): void
    {
        global $wpdb;
        if ((string) get_option('jyc_schema') === (string) self::SCHEMA_VERSION) {
            return;
        }
        // Admin pages and queue workers may arrive together right after an update.
        $lock = self::lock_name('schema');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $lock, $wait)) !== '1') {
            return;
        }
        try {
            $current = $wpdb->get_var(
                $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'jyc_schema'),
            );
            if ((string) $current !== (string) self::SCHEMA_VERSION) {
                self::install();
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    /**
     * Risk level and review status derived from the result JSON. MySQL keeps these stored
     * columns current on every write, so the review lists can count and filter through an
     * index instead of parsing every report. Written without ", ": install() splits on it.
     */
    private static function review_columns(): string
    {
        global $wpdb;
        $field = static fn(string $path): string => "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$path')),'')";
        $action = $field('$.manual.action');
        $flag = $field('$.manual.resolved');
        $temporary = $wpdb->prepare($field('$.manual.reason') . '=%s', Moderation::TEMPORARY_HIDE_REASON);
        $risk =
            "CASE WHEN JSON_VALID(result) THEN COALESCE(JSON_UNQUOTE(JSON_EXTRACT(result,'$.risk')),'unknown') ELSE 'unknown' END";
        $resolved = "CASE WHEN JSON_VALID(result) THEN ($action IN ('approve','acknowledge','hide','restore') AND ($flag='true' OR ($flag='' AND NOT ($action='hide' AND $temporary)))) ELSE FALSE END";
        return "review_risk varchar(32) GENERATED ALWAYS AS (LEFT($risk,32)) STORED, " .
            "review_resolved tinyint(1) GENERATED ALWAYS AS (COALESCE($resolved,0)) STORED";
    }
    public static function key(): string
    {
        $raw = base64_decode(secret('JYC_ENCRYPTION_KEY'), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('手机号加密设置不可用，请到“服务设置”检查密钥配置。');
        }
        return $raw;
    }
    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, self::key());
    }
    public static function encrypt(string $value): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, self::key()));
    }
    public static function decrypt(string $value): string
    {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 40) {
            throw new \RuntimeException('加密数据不可用。');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), self::key());
        if ($plain === false) {
            throw new \RuntimeException('密钥与现有加密数据不匹配。');
        }
        return $plain;
    }
    public static function limit(string $bucket, int $max, int $window): bool
    {
        global $wpdb;
        $table = self::table('limits');
        $key = self::hash($bucket);
        $now = time();
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO $table (bucket,hits,expires) VALUES (%s,1,%d) ON DUPLICATE KEY UPDATE hits=IF(expires<=%d,1,hits+1), expires=IF(expires<=%d,%d,expires)",
                $key,
                $now + $window,
                $now,
                $now,
                $now + $window,
            ),
        );
        if ($wpdb->last_error) {
            throw new \RuntimeException('频率限制存储不可用。');
        }
        return (int) $wpdb->get_var($wpdb->prepare("SELECT hits FROM $table WHERE bucket=%s", $key)) <= $max;
    }
    /**
     * Take one hit from each [bucket, max, window] limit, all or nothing: when any is
     * exceeded every hit taken here is given back and null is returned. On success the
     * buckets are returned so the caller can release them if the action then fails.
     */
    public static function take(array $limits): ?array
    {
        $taken = [];
        foreach ($limits as [$bucket, $max, $window]) {
            $allowed = self::limit($bucket, $max, $window);
            $taken[] = $bucket;
            if (!$allowed) {
                array_map([self::class, 'release'], $taken);
                return null;
            }
        }
        return $taken;
    }
    /** Give back one hit recorded by limit() when the limited action did not happen. */
    public static function release(string $bucket): void
    {
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . self::table('limits') . ' SET hits=hits-1 WHERE bucket=%s AND hits>0 AND expires>%d',
                self::hash($bucket),
                time(),
            ),
        );
    }
    public static function audit(string $event, string $ref, array $detail = []): void
    {
        global $wpdb;
        $wpdb->insert(self::table('audit'), [
            'actor' => get_current_user_id(),
            'event' => $event,
            'object_ref' => $ref,
            'detail' => wp_json_encode($detail),
            'created_at' => current_time('mysql', true),
        ]);
    }
    public static function cleanup(): void
    {
        global $wpdb;
        // Every worker batch calls this; the rows it removes are long expired, so once every
        // ten minutes is enough.
        if (time() - (int) get_option('jyc_cleanup_at', 0) < 600) {
            return;
        }
        update_option('jyc_cleanup_at', time(), false);
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table('challenges') . ' WHERE expires<%d', time() - 3600));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table('limits') . ' WHERE expires<%d', time() - 86400));
        // Preserve at least six calendar months of operational audit records.
        $cutoff = gmdate('Y-m-d H:i:s', strtotime('-7 months'));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table('audit') . ' WHERE created_at<%s', $cutoff));
    }
}
