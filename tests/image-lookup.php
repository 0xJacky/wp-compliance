<?php
// Image URLs are matched to attachments in one pass per snapshot. The result must equal the
// per-image lookup it replaced, because attachment ids are part of every review fingerprint.

namespace OSS\WP {
    if (!class_exists(Config::class)) {
        class Config
        {
            public static $staticHost = 'https://cdn.example.test';
            public static $safeStaticHost = 'https://fixture.oss-cn-hangzhou.aliyuncs.com';
            public static $storePath = '/blog';
            public static $exclude = null;
        }
    }
}

namespace {
    $_SERVER['HTTP_HOST'] = 'localhost:18082';
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['REQUEST_URI'] = '/';
    require '/var/www/html/wp-load.php';

    use Compliance\{Images, Moderation};

    if (wp_get_environment_type() !== 'local' || getenv('JYC_LOCAL_TEST') !== '1') {
        exit(1);
    }

    global $wpdb;
    $checks = [];
    $made = [];

    function il_check(bool $ok, string $label): void
    {
        global $checks;
        if (!$ok) {
            throw new RuntimeException($label);
        }
        $checks[] = $label;
    }

    /** The per-image lookup this replaced, kept as the reference. */
    function il_reference(string $url): int
    {
        global $wpdb;
        $id = attachment_url_to_postid($url);
        if ($id) {
            return $id;
        }
        $relatives = (new ReflectionMethod(Images::class, 'upload_relatives'))->invoke(null, $url);
        $exact = static fn($path) => (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value=%s LIMIT 1",
                $path,
            ),
        );
        foreach ($relatives as $relative) {
            if ($id = $exact($relative)) {
                return $id;
            }
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key='_jyc_image_aliases' AND meta_value LIKE %s",
                    '%' . $wpdb->esc_like($relative) . '%',
                ),
            );
            foreach ($rows as $row) {
                if (in_array($relative, (array) maybe_unserialize($row->meta_value), true)) {
                    return (int) $row->post_id;
                }
            }
            $stem = preg_replace('/-\d+x\d+(?=\.[^.]+$)/', '', $relative);
            if ($stem !== $relative && ($id = $exact($stem))) {
                return $id;
            }
        }
        return 0;
    }

    function il_attachment(string $path, array $aliases = []): int
    {
        global $made;
        $id = wp_insert_post([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_title' => 'lookup',
            'post_mime_type' => 'image/jpeg',
        ]);
        update_post_meta($id, '_wp_attached_file', $path);
        if ($aliases) {
            update_post_meta($id, '_jyc_image_aliases', $aliases);
        }
        return $made[] = $id;
    }

    try {
        $dir = wp_get_upload_dir();
        $local = $dir['baseurl'] . '/';
        $oss = 'https://cdn.example.test/blog/';
        $plain = il_attachment('lookup/plain.jpg');
        $alias = il_attachment('lookup/edited.jpg', ['lookup/before-edit.jpg']);
        $revised = il_attachment('lookup/revised.jpg');
        update_post_meta($revised, '_jyc_image_revision', 'abc');
        $case = il_attachment('lookup/Case.JPG');
        il_attachment('lookup/twice.jpg');
        il_attachment('lookup/twice.jpg');
        $number = il_attachment('12345');
        $chinese = il_attachment('lookup/中文 图.jpg');
        $urls = [
            $local . 'lookup/plain.jpg',
            str_replace('http://', 'https://', $local) . 'lookup/plain.jpg',
            $local . 'lookup/plain-300x200.jpg',
            $oss . 'lookup/plain.jpg',
            $oss . 'lookup/plain-300x200.jpg',
            $oss . 'lookup/plain.jpg?x-oss-process=image/resize,m_fill,h_205,w_300',
            'https://fixture.oss-cn-hangzhou.aliyuncs.com/blog/lookup/plain.jpg',
            $oss . 'lookup/before-edit.jpg',
            $oss . 'lookup/before-edit-300x200.jpg',
            $oss . 'lookup/revised.jpg',
            $oss . 'lookup/case.jpg',
            $oss . 'lookup/Case.JPG',
            $local . 'lookup/case.jpg',
            $oss . 'lookup/twice.jpg',
            $local . 'lookup/twice.jpg',
            $oss . '12345',
            $oss . 'lookup/' . rawurlencode('中文 图') . '.jpg',
            $oss . 'lookup/中文 图.jpg',
            $oss . "lookup/bad\xff.jpg",
            $oss . 'lookup/bad%ff.jpg',
            $oss . 'lookup/missing.jpg',
            $oss,
            'https://elsewhere.test/photo.jpg',
            '//cdn.example.test/blog/lookup/plain.jpg',
            'data:image/png;base64,AAAA',
            'http:///broken',
            '12345',
            'x',
            '',
        ];
        $found = Images::attachments_for($urls);
        foreach ($urls as $i => $url) {
            il_check($found[$url]['core'] === attachment_url_to_postid($url), "core result matches for case $i");
            il_check($found[$url]['id'] === il_reference($url), "full result matches for case $i");
            il_check(Images::attachments_for([$url])[$url] === $found[$url], "alone and in a list agree for case $i");
        }
        il_check($found[$oss . 'lookup/plain.jpg'] === ['core' => 0, 'id' => $plain], 'an OSS URL stays unknown to core');
        il_check($found[$oss . 'lookup/before-edit.jpg']['id'] === $alias, 'a replaced file name finds its image');
        il_check($found[$oss . 'lookup/case.jpg']['id'] === $case, 'a name differing in case is still found');
        il_check($found[$oss . 'lookup/中文 图.jpg']['id'] === $chinese, 'an encoded name is found');

        $override = static fn($id, $url) => str_contains($url, 'override') ? 77 : $id;
        add_filter('attachment_url_to_postid', $override, 10, 2);
        $filtered = Images::attachments_for([$oss . 'override.jpg', $local . 'lookup/plain.jpg']);
        remove_filter('attachment_url_to_postid', $override, 10);
        il_check($filtered[$oss . 'override.jpg']['core'] === 77, 'a filter on the core lookup still applies');
        il_check($filtered[$local . 'lookup/plain.jpg']['core'] === $plain, 'other URLs are unchanged by the filter');

        // A long article: the number of queries must not grow with its images.
        $content = '';
        for ($i = 0; $i < 130; $i++) {
            il_attachment("lookup/many-$i.jpg");
            $content .= '<img src="' . $oss . "lookup/many-$i.jpg\">";
        }
        $post = $made[] = wp_insert_post(['post_title' => 'many', 'post_status' => 'draft', 'post_content' => $content]);
        wp_cache_flush();
        $before = $wpdb->num_queries;
        $snapshot = Moderation::snapshot('post', $post);
        $spent = $wpdb->num_queries - $before;
        il_check(count($snapshot['images']) === 130, 'every image is in the snapshot');
        il_check($spent <= 10, "a 130-image snapshot takes a fixed number of queries (took $spent)");
        $old = array_map(
            static fn($image) => Images::decorate(array_diff_key($image, ['revision' => 1])),
            $snapshot['images'],
        );
        il_check($old === $snapshot['images'], 'the snapshot equals the per-image result');

        echo json_encode(['passed' => count($checks), 'queries_130_images' => $spent]), PHP_EOL;
    } finally {
        foreach ($made as $id) {
            wp_delete_post($id, true);
        }
    }
}
