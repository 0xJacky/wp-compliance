<?php
// Review details and actions follow the permission on each post, comment or user, not only
// manage_options: list columns show nothing for items the viewer cannot edit, technical
// details are for site administrators, and actions refuse objects the user cannot edit.

$_SERVER['HTTP_HOST'] = 'localhost:18082';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use Compliance\{Admin, Moderation, Presentation, Store};

if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
    exit(1);
}

global $wpdb;
$checks = [];
$table = Store::table('tasks');

function op_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}

function op_column(int $post): string
{
    $method = new ReflectionMethod(Admin::class, 'native_review');
    ob_start();
    $method->invoke(null, 'post', $post);
    return ob_get_clean();
}

$wpdb->query('START TRANSACTION');
try {
    $options = get_option('jyc_settings');
    $options['enabled'] = true;
    $options['queue_paused'] = true;
    update_option('jyc_settings', $options, false);

    $author = wp_insert_user(['user_login' => 'op_a_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(20), 'role' => 'author']);
    $other = wp_insert_user(['user_login' => 'op_b_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(20), 'role' => 'author']);
    $result = wp_json_encode(['risk' => 'high', 'findings' => [['field' => 'content', 'offset' => 0, 'risk' => 'high', 'labels' => [['label' => 'fixture_risk', 'words' => '机密词']]]]]);
    $post = static function (int $owner) use ($wpdb, $table, $result): array {
        $id = wp_insert_post(['post_title' => '权限测试', 'post_content' => '正文', 'post_status' => 'draft', 'post_author' => $owner]);
        $task = Moderation::enqueue('post', $id, 'report');
        $wpdb->update($table, ['state' => 'done', 'result' => $result], ['id' => $task]);
        return [$id, $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $task))];
    };
    [$own, $own_task] = $post($author);
    [$theirs, $their_task] = $post($other);

    wp_set_current_user($author);
    op_check(op_column($theirs) === '', 'the post list shows nothing about a post the viewer cannot edit');
    $column = op_column($own);
    op_check($column !== '' && !str_contains($column, '技术详情'), 'an author sees the review of their own post without technical details');
    op_check(!Admin::may_handle($their_task, 'acknowledge') && Admin::may_handle($own_task, 'acknowledge'), 'actions follow edit permission on the post');

    // A role with manage_options but without editing others' posts cannot act on them.
    add_role('jyc_settings_only', '设置管理员', ['read' => true, 'manage_options' => true, 'edit_posts' => true]);
    $manager = wp_insert_user(['user_login' => 'op_m_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(20), 'role' => 'jyc_settings_only']);
    wp_set_current_user($manager);
    [$message, $type] = Admin::dispose_selected([(int) $their_task->id], 'acknowledge', '');
    op_check($type === 'error' && str_contains($message, '没有处理这条内容的权限'), 'bulk handling refuses items the user cannot edit');
    op_check(!Admin::may_handle((object) ['kind' => 'profile', 'object_id' => 1], 'rename'), 'renaming another user needs edit_user on that user');

    wp_set_current_user(1);
    op_check(str_contains(Presentation::result($own_task), '技术详情'), 'site administrators still see technical details');

    echo wp_json_encode(['passed' => count($checks), 'tests' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} finally {
    $wpdb->query('ROLLBACK');
    remove_role('jyc_settings_only');
    wp_cache_flush();
    wp_set_current_user(0);
}
