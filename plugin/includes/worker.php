<?php

namespace Compliance;

defined('ABSPATH') || exit();

/** All entry points share database-held worker slots; tasks keep their independent claim tokens. */
final class Worker
{
    private static ?int $slot = null;
    private static function settings(): array
    {
        global $wpdb;
        // CLI batches may outlive an administrator's save. Bypass the per-request option cache.
        $raw = $wpdb->get_var(
            $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'jyc_settings'),
        );
        $settings = maybe_unserialize($raw);
        return is_array($settings) ? $settings : [];
    }
    public static function config(): array
    {
        global $wpdb;
        // Both options in one query, past the per-request option cache (see settings()).
        $options = $wpdb->get_results(
            "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ('jyc_settings','active_plugins')",
            OBJECT_K,
        );
        $settings = maybe_unserialize($options['jyc_settings']->option_value ?? '');
        $settings = is_array($settings) ? $settings : [];
        $plugins = maybe_unserialize($options['active_plugins']->option_value ?? '');
        return [
            'parallelism' => max(1, min(6, (int) ($settings['worker_parallelism'] ?? 3))),
            'interval' => max(1, min(60, (int) ($settings['worker_interval'] ?? 5))),
            'paused' => (bool) ($settings['queue_paused'] ?? false),
            'active' => is_array($plugins) && in_array(plugin_basename(FILE), $plugins, true),
        ];
    }
    public static function name(int $slot): string
    {
        return Store::lock_name('worker:' . $slot);
    }
    public static function acquire(?int $preferred = null): ?int
    {
        global $wpdb;
        if (self::$slot !== null) {
            return null;
        }
        $config = self::config();
        if ($config['paused'] || !$config['active']) {
            return null;
        }
        $slots = $preferred === null ? range(1, $config['parallelism']) : [$preferred];
        foreach ($slots as $slot) {
            if ($slot < 1 || $slot > $config['parallelism']) {
                continue;
            }
            if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', self::name($slot))) === '1') {
                self::$slot = $slot;
                return $slot;
            }
        }
        return null;
    }
    public static function admitted(): bool
    {
        global $wpdb;
        if (self::$slot === null) {
            return false;
        }
        $config = self::config();
        return $config['active'] &&
            !$config['paused'] &&
            self::$slot <= $config['parallelism'] &&
            (string) $wpdb->get_var(
                $wpdb->prepare('SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', self::name(self::$slot)),
            ) === '1';
    }
    public static function release(): void
    {
        global $wpdb;
        if (self::$slot === null) {
            return;
        }
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::name(self::$slot)));
        self::$slot = null;
    }
    public static function occupied(): int
    {
        global $wpdb;
        $count = 0;
        for ($slot = 1; $slot <= 6; ++$slot) {
            if ($wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', self::name($slot))) !== null) {
                ++$count;
            }
        }
        return $count;
    }
    public static function dispatcher_alive(): bool
    {
        global $wpdb;
        $stamp = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",
                'jyc_dispatcher_heartbeat',
            ),
        );
        return $stamp > 0 && time() - $stamp < 90;
    }
    public static function cron(): void
    {
        if (!self::dispatcher_alive()) {
            Moderation::release_passed();
            Moderation::work(45);
        }
    }
    public static function cli_config(bool $heartbeat = false): array
    {
        global $wpdb;
        if ($heartbeat) {
            update_option('jyc_dispatcher_heartbeat', time(), false);
            UrlRules::normalize_if_due();
            if (self::config()['active']) {
                // Kept on every heartbeat: an older in-flight worker can still write legacy results.
                // Only reports written since the previous pass (with a margin for clock skew between
                // workers); the watermark moves on once a pass has seen everything it matched.
                $since = (int) get_option('jyc_website_scan_at', 0);
                $started = time();
                $pass = Moderation::normalize_website_results(1000, gmdate('Y-m-d H:i:s', max(0, $since - 300)));
                if ($pass['complete']) {
                    update_option('jyc_website_scan_at', $started, false);
                }
                Moderation::schedule_failed_retries();
                Moderation::release_passed();
            }
        }
        $table = Store::table('tasks');
        $now = time();
        return self::config() + [
            'site_url' => (string) get_option('home'),
            'ready' => (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM $table WHERE (state='queued' AND available<=%d) OR (state='running' AND lease_until<%d)",
                    $now,
                    $now,
                ),
            ),
        ];
    }
}
