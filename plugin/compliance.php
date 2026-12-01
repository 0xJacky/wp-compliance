<?php

/**
 * Plugin Name: Compliance
 * Plugin URI: https://github.com/0xJacky/wp-compliance
 * Description: 阿里云手机号认证、发布审核及可续跑的历史图文审查。
 * Version: 0.3.17
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * Author: Jacky
 * Author URI: https://jackyu.cn/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: compliance
 */

namespace Compliance;

defined('ABSPATH') || exit();
const VERSION = '0.3.17';
const FILE = __FILE__;
foreach (
    ['vault', 'store', 'provider', 'phone', 'url-rules', 'moderation', 'presentation', 'worker', 'images', 'admin']
    as $part
) {
    require_once __DIR__ . '/includes/' . $part . '.php';
}
function setting(string $key, mixed $default = null): mixed
{
    $options = get_option('jyc_settings', []);
    return $options[$key] ?? $default;
}
function secret(string $name): string
{
    if (Vault::manages($name)) {
        return Vault::get($name);
    }
    return defined($name) ? (string) constant($name) : (string) getenv($name);
}
/**
 * URL of a plugin asset, preferring the fingerprinted copy (name.<sha12>.ext) that
 * scripts/build-admin-assets.py writes: CDN configurations may ignore query parameters, so a
 * new filename avoids stale assets.
 */
function asset_url(string $name): string
{
    $dir = dirname(FILE) . '/assets/';
    $fingerprint =
        pathinfo($name, PATHINFO_FILENAME) .
        '.' .
        substr(hash_file('sha256', $dir . $name), 0, 12) .
        '.' .
        pathinfo($name, PATHINFO_EXTENSION);
    return plugins_url('assets/' . (is_file($dir . $fingerprint) ? $fingerprint : $name), FILE);
}
/** Whether an image has real transparency; screenshots often carry a fully opaque alpha channel. */
function has_transparency(\Imagick $image): bool
{
    return $image->getImageAlphaChannel() &&
        $image->getImageChannelRange(\Imagick::CHANNEL_ALPHA)['minima'] < \Imagick::getQuantum();
}
/** The higher of two risk levels; anything unrecognised ranks above high. */
function max_risk(string $a, string $b): string
{
    $order = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
    return ($order[$b] ?? 4) > ($order[$a] ?? 4) ? $b : $a;
}
function local_test(): bool
{
    return wp_get_environment_type() === 'local' && secret('JYC_LOCAL_TEST') === '1';
}
function enabled(): bool
{
    return (bool) setting('enabled', false);
}
register_activation_hook(__FILE__, function () {
    Store::install();
    Vault::ensure();
    if (!wp_next_scheduled('jyc_worker')) {
        wp_schedule_event(time() + 60, 'jyc_minute', 'jyc_worker');
    }
});
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('jyc_worker');
    wp_clear_scheduled_hook('jyc_url_rules_update');
});
add_filter('cron_schedules', function ($schedules) {
    $schedules['jyc_minute'] = ['interval' => 60, 'display' => '认证与审核：每分钟'];
    return $schedules;
});
add_action('plugins_loaded', function () {
    Phone::boot();
    Moderation::boot();
    Images::boot();
    Admin::boot();
});
// do_action('admin_init') passes an empty string; maybe_upgrade() takes an int wait.
add_action('admin_init', static fn() => Store::maybe_upgrade());
add_action('jyc_worker', [Worker::class, 'cron']);
add_action('jyc_url_rules_update', [UrlRules::class, 'background']);
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('compliance scan', function () {
        $objects = Moderation::start_scan();
        \WP_CLI::success('历史扫描已加入队列（只生成报告），共 ' . $objects . ' 条。');
    });
    \WP_CLI::add_command(
        'compliance work',
        function ($args, $assoc) {
            $slot = isset($assoc['slot']) ? (int) $assoc['slot'] : null;
            if ($slot !== null && ($slot < 1 || $slot > 6)) {
                \WP_CLI::error('worker 槽位必须为 1–6。');
            }
            \WP_CLI::success('完成 ' . Moderation::work(45, $slot) . ' 个任务。');
        },
        ['synopsis' => [['type' => 'assoc', 'name' => 'slot', 'optional' => true]]],
    );
    \WP_CLI::add_command(
        'compliance worker-config',
        function ($args, $assoc) {
            \WP_CLI::line(wp_json_encode(Worker::cli_config(isset($assoc['heartbeat']))));
        },
        ['synopsis' => [['type' => 'flag', 'name' => 'heartbeat', 'optional' => true]]],
    );
}
