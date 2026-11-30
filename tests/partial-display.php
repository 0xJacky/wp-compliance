<?php
// A check still in progress shows its partial findings with the ignore rules already
// applied, so findings the finished report will ignore never appear in the meantime.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';

use Compliance\{Moderation, Presentation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

wp_set_current_user(1);
global $wpdb;
$checks = [];
$table = Store::table('tasks');

function pd_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

/** A running post check whose saved progress holds one image-text finding. */
function pd_running(int $author, string $words, array $sources): object
{
    global $wpdb, $table;
    $post = wp_insert_post(['post_title' => '进行中 ' . wp_generate_uuid4(), 'post_content' => '正文', 'post_status' => 'draft', 'post_author' => $author]);
    $id = Moderation::enqueue('post', $post, 'report');
    $progress = [
        'risk' => 'medium', 'findings' => [['field' => 'image_ocr', 'offset' => 0, 'risk' => 'medium', 'source_urls' => $sources, 'labels' => [['label' => 'pt_to_contact', 'words' => $words]]]],
        'chunks' => 3, 'images' => 2, 'cursor' => 4,
    ];
    $wpdb->update($table, ['state' => 'running', 'result' => wp_json_encode($progress)], ['id' => $id]);
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $id));
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['ignore_admin_urls'] = true;
    $options['url_allowlist'] = 'blog.example';
    update_option('jyc_settings', $options, false);
    $reader = wp_insert_user(['user_login' => 'pd_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(20), 'role' => 'author']);

    $admin = pd_running(1, '加微信 abc123', []);
    pd_check(!str_contains(Presentation::result($admin), '疑似包含联系方式'), 'an administrator check in progress hides findings the setting ignores');

    $allowed = pd_running($reader, 'blog.example', ['https://blog.example/']);
    pd_check(!str_contains(Presentation::result($allowed), '疑似包含联系方式'), 'allowlisted URL evidence is hidden while a check is in progress');

    $other = pd_running($reader, '加微信 abc123', []);
    pd_check(str_contains(Presentation::result($other), '疑似包含联系方式'), 'other users\' contact findings still show while in progress');

    $stored = json_decode($wpdb->get_var($wpdb->prepare("SELECT result FROM $table WHERE id=%d", $admin->id)), true);
    pd_check(count($stored['findings']) === 1 && empty($stored['url_allowlist']), 'displaying does not change the saved progress');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
