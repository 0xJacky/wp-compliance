<?php

namespace Compliance;

defined('ABSPATH') || exit();

/** Manual redaction keeps attachment paths and OSS keys stable. Originals live outside the web root. */
final class Images
{
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const MAX_BYTES = 20971520;
    /** Editor copies of originals and previews are kept this long after their last use. */
    private const CACHE_TTL = 21600;
    private static bool $dialog = false;
    private static bool $assets_loaded = false;
    private static bool $rendered = false;
    public static function boot(): void
    {
        foreach (['load', 'preview', 'save'] as $op) {
            add_action('wp_ajax_jyc_image_' . $op, [self::class, 'ajax_' . $op]);
            add_action('wp_ajax_nopriv_jyc_image_' . $op, static function () {
                wp_send_json_error(['message' => '登录已过期，请重新登录后再打开图片编辑器。'], 403);
            });
        }
        add_action('admin_enqueue_scripts', static function ($hook) {
            if (
                !current_user_can('manage_options') ||
                !in_array(
                    $hook,
                    [
                        'toplevel_page_compliance',
                        'edit-comments.php',
                        'comment.php',
                        'edit.php',
                        'post.php',
                        'post-new.php',
                        'upload.php',
                        'media-new.php',
                        'media.php',
                        'admin_page_jyc-image-editor',
                    ],
                    true,
                )
            ) {
                return;
            }
            self::assets();
        });
        add_action('wp_enqueue_media', static function () {
            if (is_admin() && current_user_can('manage_options')) {
                self::assets();
            }
        });
        add_action('admin_footer', [self::class, 'dialog']);
        add_filter(
            'attachment_fields_to_edit',
            static function ($fields, $post) {
                if (current_user_can('manage_options') && wp_attachment_is_image($post)) {
                    $fields['jyc_redact'] = [
                        'label' => '图片打码',
                        'input' => 'html',
                        'html' => self::button((int) $post->ID),
                    ];
                }
                return $fields;
            },
            10,
            2,
        );
        add_filter(
            'media_row_actions',
            static function ($actions, $post) {
                if (current_user_can('manage_options') && wp_attachment_is_image($post)) {
                    $actions['jyc_redact'] =
                        '<a href="' .
                        esc_url(admin_url('admin.php?page=jyc-image-editor&attachment_id=' . $post->ID)) .
                        '">打码（保留链接）</a>';
                }
                return $actions;
            },
            10,
            2,
        );
        add_filter(
            'admin_title',
            static fn($title) => ($_GET['page'] ?? '') === 'jyc-image-editor'
                ? '图片打码 ‹ ' . get_bloginfo('name') . ' — WordPress'
                : $title,
        );
        add_action('admin_menu', static function () {
            add_submenu_page(null, '图片打码', '图片打码', 'manage_options', 'jyc-image-editor', static function () {
                echo '<div class="wrap"><h1>图片打码</h1><p>框选需要遮挡的区域，保存后沿用原图片链接。</p>' .
                    self::button(absint($_GET['attachment_id'] ?? 0), true) .
                    '</div>';
            });
        });
    }
    public static function button(int $id, bool $auto = false): string
    {
        return '<button type="button" class="button" data-jyc-image-id="' .
            $id .
            '"' .
            ($auto ? ' data-jyc-image-auto' : '') .
            '>图片打码（保留链接）</button>';
    }
    public static function review_attributes(object $task): string
    {
        if ($task->kind === 'attachment' && wp_attachment_is_image($task->object_id)) {
            return ' data-jyc-image-id="' . (int) $task->object_id . '"';
        }
        foreach (Presentation::display_result($task)['findings'] ?? [] as $finding) {
            if (in_array($finding['field'] ?? '', ['image', 'image_ocr'], true)) {
                return ' data-jyc-image-task="' . (int) $task->id . '"';
            }
        }
        return '';
    }
    public static function inline_editor(object $task): string
    {
        $attributes = self::review_attributes($task);
        return $attributes !== ''
            ? '<section class="jyc-image-inline" data-jyc-inline-image' .
                    $attributes .
                    ' aria-label="图片编辑器"><h3>图片打码</h3><p data-image-loading role="status">正在准备图片编辑器…</p></section>'
            : '';
    }
    private static function assets(): void
    {
        if (self::$assets_loaded) {
            return;
        }
        self::$assets_loaded = true;
        wp_enqueue_style('jyc-images', asset_url('images.css'), [], VERSION);
        wp_enqueue_script('jyc-images', asset_url('images.js'), [], VERSION, true);
        wp_localize_script('jyc-images', 'jycImages', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('jyc_images'),
        ]);
        self::$dialog = true;
    }
    public static function dialog(): void
    {
        if (!self::$dialog || self::$rendered) {
            return;
        }
        self::$rendered = true;
        echo '<dialog id="jyc-image-editor" class="jyc-image-editor" aria-labelledby="jyc-image-title"><header><h2 id="jyc-image-title">图片打码</h2><button type="button" data-image-close autofocus aria-label="关闭图片编辑器">×</button></header><div class="jyc-image-surface"><p class="jyc-image-feedback" role="status" aria-live="polite" tabindex="-1"></p><div class="jyc-image-switcher" data-image-choices hidden role="group" aria-label="切换图片"><button type="button" class="button" data-image-prev aria-label="上一张图片">‹ 上一张</button><span data-image-position role="status" aria-live="polite" aria-atomic="true"></span><button type="button" class="button" data-image-next aria-label="下一张图片">下一张 ›</button></div><div data-image-workspace><p data-image-caption>正在读取图片信息…</p><div class="jyc-image-tools"><label>打码方式 <select data-image-mode><option value="solid">实色遮挡</option><option value="mosaic">马赛克</option><option value="gaussian">高斯模糊</option></select></label><button type="button" class="button" data-image-undo>撤销一处</button><button type="button" class="button" data-image-reset>清除框选</button><span data-image-count>尚未框选</span><span class="jyc-image-zoom" role="group" aria-label="缩放图片"><button type="button" class="button" data-image-zoom-out aria-label="缩小">−</button><span data-image-zoom-level aria-live="polite">适应窗口</span><button type="button" class="button" data-image-zoom-in aria-label="放大">+</button><button type="button" class="button" data-image-zoom-fit>适应窗口</button><button type="button" class="button" data-image-zoom-actual>100%</button></span></div><p>在图片上拖动框选，可添加多处；按住 Ctrl 或 ⌘ 滚动可缩放。实色遮挡适合姓名、证件号等需要完全遮住的内容。</p><div class="jyc-image-canvas"><p class="jyc-image-placeholder" data-image-placeholder>正在读取原图…</p><canvas hidden tabindex="0" aria-label="拖动框选需要打码的图片区域"></canvas></div><label class="jyc-image-reason">处理原因（选填） <input type="text" maxlength="500" data-image-reason placeholder="例如：遮挡图片中的个人信息"></label><p class="description">会同步原图、缩略图和已记录的编辑版本，原链接保持不变。备份保存在非公开目录；保存后重新检查，已隐藏内容不会自动公开。</p><footer><button type="button" class="button button-primary" data-image-save>保存打码并同步</button><button type="button" class="button" data-image-close>取消</button></footer></div></div></dialog>';
    }
    private static function authorize(string $action = 'jyc_images'): void
    {
        if (!current_user_can('manage_options') || !check_ajax_referer($action, 'nonce', false)) {
            wp_send_json_error(['message' => '没有权限或页面验证已过期，请刷新后重试。'], 403);
        }
    }
    private static function require_image(int $id): array
    {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)) {
            throw new \RuntimeException('无权编辑这张图片。');
        }
        if (!wp_attachment_is_image($id) || !in_array(get_post_mime_type($id), self::TYPES, true)) {
            throw new \RuntimeException('目前支持 JPEG、PNG 和静态 WebP；动图及其他格式请在原编辑器处理。');
        }
        wp_cache_delete($id, 'post_meta');
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        $meta = get_post_meta($id, '_wp_attachment_metadata', true);
        if (!is_array($meta) || !$relative) {
            throw new \RuntimeException('附件路径或元数据不完整，未修改图片。');
        }
        if (
            !is_array($meta['sizes'] ?? []) ||
            !is_array(get_post_meta($id, '_wp_attachment_backup_sizes', true) ?: [])
        ) {
            throw new \RuntimeException('附件尺寸记录异常，未修改图片。');
        }
        $path = self::local_path($relative);
        $remote = self::client($relative);
        return [
            'id' => $id,
            'relative' => $relative,
            'file' => $path,
            'meta' => $meta,
            'backups' => get_post_meta($id, '_wp_attachment_backup_sizes', true) ?: [],
            'client' => $remote,
            'bucket' => $remote ? \OSS\WP\Config::$bucket : '',
            'previous_revision' => get_post_meta($id, '_jyc_image_revision', true),
            'previous_aliases' => get_post_meta($id, '_jyc_image_aliases', true),
        ];
    }
    /** An upload-relative path with no traversal, absolute root, query or control characters. */
    private static function safe_relative(string $relative): bool
    {
        return $relative !== '' &&
            !str_starts_with($relative, '/') &&
            !preg_match('#(^|/)\.\.?(/|$)|[?\x00-\x1f\x7f\#]#', $relative);
    }
    private static function local_path(string $relative): string
    {
        $relative = wp_normalize_path($relative);
        if (!self::safe_relative($relative)) {
            throw new \RuntimeException('附件路径不安全，未修改图片。');
        }
        $root = realpath(wp_get_upload_dir()['basedir']);
        $path = $root . '/' . $relative;
        $parent = realpath(dirname($path));
        if (!$root || !$parent || ($parent !== $root && !str_starts_with($parent, $root . '/')) || is_link($path)) {
            throw new \RuntimeException('附件不在本站上传目录内，未修改图片。');
        }
        return $path;
    }
    private static function client(string $relative): mixed
    {
        if (!class_exists('\OSS\WP\Config')) {
            return null;
        }
        $c = \OSS\WP\Config::class;
        if ($c::$exclude && preg_match($c::$exclude, $relative)) {
            return null;
        }
        if ($c::$disableUpload || !$c::$accessKeyId || !$c::$accessKeySecret || !$c::$bucket) {
            throw new \RuntimeException('OSS 上传未启用或配置不完整，未修改原图。');
        }
        $client = $c::$ossClient ?: new \OSS\OssClient($c::$accessKeyId, $c::$accessKeySecret, $c::$endpoint);
        if (method_exists($client, 'setUseSSL')) {
            $client->setUseSSL(true);
        }
        if (method_exists($client, 'setConnectTimeout')) {
            $client->setConnectTimeout(8);
            $client->setTimeout(30);
            $client->setMaxTries(1);
        }
        return $client;
    }
    private static function key(string $relative): string
    {
        return trim(\OSS\WP\Config::$storePath, '/') . '/' . $relative;
    }
    private static function remote_meta(array $ctx, string $relative): ?array
    {
        try {
            return array_change_key_case(
                $ctx['client']->getObjectMeta($ctx['bucket'], ltrim(self::key($relative), '/')),
                CASE_LOWER,
            );
        } catch (\Throwable $e) {
            $code = method_exists($e, 'getErrorCode') ? (string) $e->getErrorCode() : '';
            $status = method_exists($e, 'getHTTPStatus') ? (int) $e->getHTTPStatus() : 0;
            // HEAD failures may have no XML error body, leaving the SDK code empty.
            if ($code === 'NoSuchKey' || ($e instanceof \OSS\Core\OssException && $status === 404 && $code === '')) {
                return null;
            }
            throw new \RuntimeException('无法读取 OSS 图片信息，原图未修改。', 0, $e);
        }
    }
    private static function download(array $ctx, string $relative, string $dest): void
    {
        $ctx['client']->getObject($ctx['bucket'], ltrim(self::key($relative), '/'), [
            \OSS\OssClient::OSS_FILE_DOWNLOAD => $dest,
        ]);
        if (!is_file($dest) || filesize($dest) > self::MAX_BYTES) {
            throw new \RuntimeException('图片文件过大或读取失败，未修改原图。');
        }
    }
    /** OSS metadata of the original, which must exist and fit the editor's size limit. */
    private static function oss_meta(array $ctx): array
    {
        $meta = self::remote_meta($ctx, $ctx['relative']);
        if (!$meta || (int) ($meta['content-length'] ?? 0) > self::MAX_BYTES) {
            throw new \RuntimeException('OSS 原图不存在或超过 20 MB，未修改图片。');
        }
        return $meta;
    }
    /** Download the original, refusing a copy if the object changed while it was read. */
    private static function download_unchanged(array $ctx, array $meta, string $dest): void
    {
        self::download($ctx, $ctx['relative'], $dest);
        $after = self::remote_meta($ctx, $ctx['relative']);
        if (($meta['etag'] ?? '') !== ($after['etag'] ?? '')) {
            throw new \RuntimeException('读取期间原图发生变化，请重新打开。');
        }
    }
    private static function assert_editable(string $file): void
    {
        $info = @getimagesize($file);
        if (!$info || !in_array($info['mime'] ?? '', self::TYPES, true) || $info[0] * $info[1] > 24000000) {
            throw new \RuntimeException('图片格式或尺寸不适合在线打码，未修改原图。');
        }
    }
    private static function source(array $ctx): string
    {
        $tmp = wp_tempnam('jyc-image-source');
        if (!$tmp) {
            throw new \RuntimeException('无法建立图片工作文件。');
        }
        try {
            if ($ctx['client']) {
                self::download_unchanged($ctx, self::oss_meta($ctx), $tmp);
            } elseif (!is_file($ctx['file']) || filesize($ctx['file']) > self::MAX_BYTES || !copy($ctx['file'], $tmp)) {
                throw new \RuntimeException('无法读取本地原图。');
            }
            self::assert_editable($tmp);
            return $tmp;
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }
    private static function revision(array $ctx, string $source): string
    {
        return self::revision_of($ctx, hash_file('sha256', $source));
    }
    private static function revision_of(array $ctx, string $sha256): string
    {
        return hash('sha256', serialize([$ctx['relative'], $ctx['meta'], $ctx['backups'], $sha256]));
    }
    /**
     * The original as a private cached copy, keyed by the stored version (OSS ETag, or the
     * local file's size and mtime), so opening and previewing an image downloads and hashes
     * it once. Saving still reads a fresh copy through source().
     *
     * @return array{path: string, sha256: string, width: int, height: int}
     */
    private static function cached_source(array $ctx): array
    {
        if ($ctx['client']) {
            $meta = self::oss_meta($ctx);
            $version =
                ($meta['etag'] ?? '') . '|' . ($meta['content-length'] ?? '') . '|' . ($meta['last-modified'] ?? '');
        } else {
            clearstatcache(true, $ctx['file']);
            $stat = is_file($ctx['file']) ? stat($ctx['file']) : false;
            if (!$stat || $stat['size'] > self::MAX_BYTES) {
                throw new \RuntimeException('无法读取本地原图。');
            }
            $version = $stat['size'] . '|' . $stat['mtime'] . '|' . $stat['ino'];
        }
        $dir = self::cache_dir();
        $path = $dir . '/src-' . hash('sha256', $ctx['relative'] . '|' . $version);
        $known =
            is_file($path) && is_file($path . '.json')
                ? json_decode((string) file_get_contents($path . '.json'), true)
                : null;
        if (is_array($known) && isset($known['sha256'], $known['width'], $known['height'])) {
            touch($path);
            return ['path' => $path] + $known;
        }

        $part = $path . '.part-' . bin2hex(random_bytes(6));
        try {
            if ($ctx['client']) {
                self::download_unchanged($ctx, $meta, $part);
            } elseif (!copy($ctx['file'], $part) || filesize($part) !== $stat['size']) {
                throw new \RuntimeException('无法读取本地原图。');
            }
            self::assert_editable($part);
            $known = ['sha256' => hash_file('sha256', $part)] + self::dimensions($part);
            chmod($part, 0600);
            file_put_contents($part . '.json', wp_json_encode($known));
            chmod($part . '.json', 0600);
            rename($part . '.json', $path . '.json');
            rename($part, $path);
        } finally {
            @unlink($part);
            @unlink($part . '.json');
        }
        self::prune_cache($dir);
        return ['path' => $path] + $known;
    }
    /** Displayed size after EXIF rotation, read from the header without decoding pixels. */
    private static function dimensions(string $file): array
    {
        if (!class_exists('\Imagick')) {
            throw new \RuntimeException('服务器缺少图片处理组件。');
        }
        $image = new \Imagick();
        try {
            $image->pingImage($file);
            if ($image->getNumberImages() !== 1) {
                throw new \RuntimeException('动图不能只处理第一帧，请使用静态图片。');
            }
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            // Orientations 5-8 turn the image a quarter, which autoOrient() applies on load.
            $turned = in_array($image->getImageOrientation(), [5, 6, 7, 8], true);
            return ['width' => $turned ? $height : $width, 'height' => $turned ? $width : $height];
        } finally {
            $image->clear();
        }
    }
    private static function cache_dir(): string
    {
        $dir = self::private_base() . '/cache';
        if (!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException('无法建立图片工作目录。');
        }
        if (!self::private_dir($dir)) {
            throw new \RuntimeException('图片工作目录的所有者或权限不安全。');
        }
        return $dir;
    }
    /** A real directory owned by this process's user (or any, when running as root), closed to others. */
    private static function private_dir(string $dir): bool
    {
        if (is_link($dir) || !is_dir($dir) || (fileperms($dir) & 0077) !== 0) {
            return false;
        }
        $user = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        return $user === 0 || fileowner($dir) === $user;
    }
    private static function prune_cache(string $dir): void
    {
        $cutoff = time() - self::CACHE_TTL;
        foreach (glob($dir . '/{src,pv}-*', GLOB_BRACE) ?: [] as $file) {
            if (@filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
    private static function raster(string $file): \Imagick
    {
        if (!class_exists('\Imagick')) {
            throw new \RuntimeException('服务器缺少图片处理组件。');
        }
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 134217728);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 268435456);
        $image = new \Imagick($file);
        if ($image->getNumberImages() !== 1) {
            $image->clear();
            throw new \RuntimeException('动图不能只处理第一帧，请使用静态图片。');
        }
        $image->autoOrient();
        $image->setImagePage(0, 0, 0, 0);
        $image->stripImage();
        return $image;
    }
    public static function ajax_load(): void
    {
        self::authorize();
        nocache_headers();
        try {
            $review = self::review_context(absint($_POST['review_task'] ?? 0));
            $id = absint($_POST['id'] ?? 0);
            if (!$id) {
                $choices = self::choices(absint($_POST['task'] ?? 0), $scope);
                if (!$choices) {
                    throw new \RuntimeException('没有找到可编辑的本站媒体图片。外部图片请在原编辑器替换引用。');
                }
                if (count($choices) > 1) {
                    wp_send_json_success(['choices' => $choices, 'scope' => $scope, 'review_context' => $review]);
                }
                $id = $choices[0]['id'];
            }
            $ctx = self::require_image($id);
            $source = self::cached_source($ctx);
            $revision = self::revision_of($ctx, $source['sha256']);
            $data = [
                'id' => $id,
                'title' => get_the_title($id),
                'revision' => $revision,
                'width' => $source['width'],
                'height' => $source['height'],
                'storage' => $ctx['client'] ? '阿里云 OSS' : '本地文件',
                'public_url' => esc_url_raw(wp_get_attachment_url($id)),
                'preview' => add_query_arg(
                    [
                        'action' => 'jyc_image_preview',
                        'id' => $id,
                        // Its own nonce: this URL can end up in logs and caches, and must not
                        // authorize anything but reading this preview.
                        'nonce' => wp_create_nonce('jyc_image_preview:' . $id),
                        'revision' => $revision,
                    ],
                    admin_url('admin-ajax.php'),
                ),
            ];
            $data['review_context'] = $review;
            if (isset($scope)) {
                $data['scope'] = $scope;
            }
            wp_send_json_success($data);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => self::friendly_error($e)], 400);
        }
    }
    public static function ajax_preview(): void
    {
        // GET: the preview URL from ajax_load. POST: a preview with boxes, using the page nonce.
        self::authorize(
            $_SERVER['REQUEST_METHOD'] === 'POST' ? 'jyc_images' : 'jyc_image_preview:' . absint($_GET['id'] ?? 0),
        );
        nocache_headers();
        $im = null;
        try {
            $input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
            $ctx = self::require_image(absint($input['id'] ?? 0));
            $source = self::cached_source($ctx);
            $revision = self::revision_of($ctx, $source['sha256']);
            if (!hash_equals($revision, (string) ($input['revision'] ?? ''))) {
                throw new \RuntimeException('图片已更新，请重新打开。');
            }
            if (array_key_exists('boxes', $input)) {
                $im = self::raster($source['path']);
                $boxes = json_decode(wp_unslash($input['boxes']), true);
                self::paint($im, self::boxes(is_array($boxes) ? $boxes : []));
                self::fit_preview($im);
                $im->setImageFormat('png');
                header('Content-Type: image/png');
                header('X-Content-Type-Options: nosniff');
                echo $im->getImageBlob();
                exit();
            }
            [$file, $type] = self::cached_preview($source['path'], $revision);
            // The URL names the revision, so this copy never changes; the browser may keep it.
            header_remove('Expires');
            header_remove('Pragma');
            header('Cache-Control: private, max-age=86400');
            header('Content-Type: ' . $type);
            header('Content-Length: ' . filesize($file));
            header('X-Content-Type-Options: nosniff');
            readfile($file);
        } catch (\Throwable $e) {
            status_header(409);
            header('Content-Type: text/plain; charset=utf-8');
            echo esc_html(self::friendly_error($e));
        } finally {
            if ($im instanceof \Imagick) {
                $im->clear();
            }
        }
        exit();
    }
    private static function fit_preview(\Imagick $im): void
    {
        if ($im->getImageWidth() > 1600 || $im->getImageHeight() > 1600) {
            // Box averaging: about six times faster than thumbnailImage() on a 20 MP photo,
            // and smooth enough for a downscaled preview.
            $im->scaleImage(1600, 1600, true);
        }
    }
    /**
     * Downscaled preview, encoded once per revision: JPEG, or PNG when the image has
     * transparency. JPEG is several times smaller than PNG and much faster to encode.
     *
     * @return array{0: string, 1: string} The file and its content type.
     */
    private static function cached_preview(string $source, string $revision): array
    {
        $dir = self::cache_dir();
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $ext => $type) {
            $file = $dir . '/pv-' . $revision . '.' . $ext;
            if (is_file($file)) {
                touch($file);
                return [$file, $type];
            }
        }
        $im = self::raster($source);
        try {
            self::fit_preview($im);
            $alpha = has_transparency($im);
            $ext = $alpha ? 'png' : 'jpg';
            if ($alpha) {
                $im->setImageFormat('png');
            } else {
                $im->setImageBackgroundColor('white');
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality(90);
            }
            $file = $dir . '/pv-' . $revision . '.' . $ext;
            $part = $file . '.part-' . bin2hex(random_bytes(6));
            try {
                $im->writeImage($part);
                chmod($part, 0600);
                rename($part, $file);
            } finally {
                @unlink($part);
            }
        } finally {
            $im->clear();
        }
        return [$file, $alpha ? 'image/png' : 'image/jpeg'];
    }
    public static function ajax_save(): void
    {
        self::authorize();
        nocache_headers();
        try {
            $id = absint($_POST['id'] ?? 0);
            $review = self::review_context(absint($_POST['review_task'] ?? 0));
            if ($review) {
                if (
                    !wp_verify_nonce(
                        (string) ($_POST['review_nonce'] ?? ''),
                        'jyc_image_context:' . $review['task_id'] . ':' . $review['fingerprint'],
                    ) ||
                    !hash_equals($review['fingerprint'], (string) ($_POST['review_fingerprint'] ?? ''))
                ) {
                    throw new \RuntimeException('内容在编辑期间已改变，请重新打开后核对，图片尚未修改。');
                }
                if (!in_array($id, array_column(self::choices($review['task_id']), 'id'), true)) {
                    throw new \RuntimeException('这张图片不属于当前复核内容，未修改图片。');
                }
                $before_review = self::review_shape(Moderation::snapshot($review['kind'], $review['object_id']), $id);
            }
            $boxes = json_decode(wp_unslash($_POST['boxes'] ?? ''), true);
            $out = self::redact(
                $id,
                (string) ($_POST['revision'] ?? ''),
                is_array($boxes) ? $boxes : [],
                sanitize_textarea_field(wp_unslash($_POST['reason'] ?? '')),
            );
            if ($review) {
                if (
                    $before_review !==
                    self::review_shape(Moderation::snapshot($review['kind'], $review['object_id']), $id)
                ) {
                    throw new \RuntimeException('图片已保存，但其他内容在保存期间发生变化，请重新打开后复核。');
                }
                $next = Moderation::enqueue($review['kind'], $review['object_id'], 'report');
                $context = self::review_context($next);
                if (!$context) {
                    throw new \RuntimeException('图片已保存，但复核记录暂不可用，请刷新核对。');
                }
                $out['review_context'] = $context;
                $out['review'] = [
                    'task_id' => $next,
                    'fingerprint' => $context['fingerprint'],
                    'ticket' => wp_create_nonce('jyc_image_review:' . $next . ':' . $context['fingerprint']),
                ];
            }
            wp_send_json_success($out);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => self::friendly_error($e)], 400);
        }
    }
    private static function review_shape(?array $snapshot, int $image_id): ?array
    {
        if (!$snapshot) {
            return null;
        }
        foreach ($snapshot['images'] as &$image) {
            $id = (int) ($image['attachment'] ?? 0) ?: self::attachment_id((string) ($image['url'] ?? ''));
            if ($id === $image_id) {
                $image = ['attachment' => $id, 'url' => $image['url'] ?? ''];
            }
        }
        return $snapshot;
    }
    private static function review_context(int $task_id): ?array
    {
        if (!$task_id) {
            return null;
        }
        global $wpdb;
        $task = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Store::table('tasks') . ' WHERE id=%d', $task_id));
        if (
            !$task ||
            !in_array($task->kind, ['attachment', 'post', 'comment'], true) ||
            !current_user_can($task->kind === 'comment' ? 'edit_comment' : 'edit_post', (int) $task->object_id)
        ) {
            throw new \RuntimeException('无法确认当前复核内容，请重新打开。');
        }
        $snapshot = Moderation::snapshot($task->kind, (int) $task->object_id);
        if (!$snapshot) {
            throw new \RuntimeException('复核内容已不存在。');
        }
        $fingerprint = Moderation::fingerprint($snapshot);
        return [
            'task_id' => $task_id,
            'kind' => $task->kind,
            'object_id' => (int) $task->object_id,
            'fingerprint' => $fingerprint,
            'nonce' => wp_create_nonce('jyc_image_context:' . $task_id . ':' . $fingerprint),
        ];
    }
    private static function friendly_error(\Throwable $e): string
    {
        // SDK errors may contain signed URLs or credentials; never return their raw text.
        return $e instanceof \RuntimeException && !str_starts_with(get_class($e), 'OSS\\')
            ? $e->getMessage()
            : '图片处理或 OSS 同步失败，原链接已保留；请检查服务权限后重试。';
    }
    public static function boxes(array $boxes): array
    {
        if (!$boxes || count($boxes) > 30) {
            throw new \RuntimeException('请框选 1–30 处需要打码的区域。');
        }
        foreach ($boxes as &$b) {
            if (!is_array($b) || !in_array($b['mode'] ?? '', ['solid', 'mosaic', 'gaussian'], true)) {
                throw new \RuntimeException('打码方式不正确。');
            }
            foreach (['x', 'y', 'w', 'h'] as $key) {
                if (!isset($b[$key]) || !is_numeric($b[$key]) || !is_finite((float) $b[$key])) {
                    throw new \RuntimeException('框选坐标不正确。');
                }
                $b[$key] = (float) $b[$key];
            }
            if (
                $b['x'] < 0 ||
                $b['y'] < 0 ||
                $b['w'] <= 0 ||
                $b['h'] <= 0 ||
                $b['x'] + $b['w'] > 1.000001 ||
                $b['y'] + $b['h'] > 1.000001
            ) {
                throw new \RuntimeException('框选超出图片边界。');
            }
            $b = array_intersect_key($b, array_flip(['x', 'y', 'w', 'h', 'mode']));
        }
        unset($b);
        $area = 0.0;
        foreach ($boxes as $b) {
            if ($b['mode'] === 'gaussian') {
                $area += $b['w'] * $b['h'];
            }
        }
        if ($area > 2.0) {
            throw new \RuntimeException('高斯模糊的总框选范围过大，请减少区域后再试。');
        }
        return $boxes;
    }
    /** Preview and saved images share the same full-resolution region renderer. */
    private static function paint(\Imagick $image, array $boxes): void
    {
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();
        foreach ($boxes as $b) {
            $x = max(0, (int) floor($b['x'] * $width));
            $y = max(0, (int) floor($b['y'] * $height));
            $w = max(1, min($width - $x, (int) ceil($b['w'] * $width)));
            $h = max(1, min($height - $y, (int) ceil($b['h'] * $height)));
            if ($b['mode'] === 'solid') {
                $draw = new \ImagickDraw();
                $draw->setFillColor('#1d2327');
                $draw->setStrokeColor('#1d2327');
                $draw->rectangle($x, $y, $x + $w - 1, $y + $h - 1);
                $image->drawImage($draw);
                $draw->clear();
                continue;
            }
            $tile = clone $image;
            try {
                $tile->cropImage($w, $h, $x, $y);
                $tile->setImagePage(0, 0, 0, 0);
                if ($b['mode'] === 'gaussian') {
                    $tile->setImageVirtualPixelMethod(\Imagick::VIRTUALPIXELMETHOD_EDGE);
                    $tile->gaussianBlurImage(
                        0,
                        max(4.0, min(24.0, min($width, $height) / 40.0)),
                        \Imagick::CHANNEL_ALL,
                    );
                } else {
                    $block = max(8, (int) round(min($width, $height) / 50));
                    $tile->scaleImage(max(1, (int) ceil($w / $block)), max(1, (int) ceil($h / $block)));
                    $tile->scaleImage($w, $h);
                }
                $image->compositeImage($tile, \Imagick::COMPOSITE_COPY, $x, $y);
            } finally {
                $tile->clear();
            }
        }
    }
    /** Private directory for backups and editor caches, outside the web root. */
    private static function private_base(): string
    {
        $base = '/var/lib/wp-compliance-images';
        if (!is_dir($base) || !is_writable($base)) {
            $base = rtrim(get_temp_dir(), '/') . '/jyc-private-images-' . substr(hash('sha256', ABSPATH), 0, 16);
        }
        if (!is_dir($base) && !mkdir($base, 0700, true)) {
            throw new \RuntimeException('无法建立非公开备份目录。');
        }
        // A directory someone else created (the fallback lives in a shared temporary
        // directory) could expose unredacted originals or swap files under us.
        if (!self::private_dir($base)) {
            throw new \RuntimeException('非公开备份目录的所有者或权限不安全，未修改图片。');
        }
        $real = realpath($base);
        $web = realpath(ABSPATH);
        if (!$real || ($web && ($real === $web || str_starts_with($real, $web . '/')))) {
            throw new \RuntimeException('备份目录不能位于网站公开目录内。');
        }
        return $real;
    }
    private static function backup_dir(): string
    {
        $dir = self::private_base() . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            throw new \RuntimeException('无法建立图片备份。');
        }
        return $dir;
    }
    private static function targets(array $ctx): array
    {
        $targets = [$ctx['relative'] => ['width' => 0, 'height' => 0]];
        $folder = dirname($ctx['relative']);
        $add = static function ($entry) use (&$targets, $folder) {
            if (!is_array($entry) || empty($entry['file'])) {
                return;
            }
            $file = (string) $entry['file'];
            if (str_contains($file, '?')) {
                return;
            } // OSS transformation URLs are not file/object keys.
            if (wp_basename($file) !== $file || !preg_match('/\.(?:jpe?g|png|webp)$/i', $file)) {
                throw new \RuntimeException('附件尺寸记录含有异常路径，未修改图片。');
            }
            $relative = ($folder === '.' ? '' : $folder . '/') . $file;
            if (!isset($targets[$relative])) {
                $targets[$relative] = [
                    'width' => (int) ($entry['width'] ?? 0),
                    'height' => (int) ($entry['height'] ?? 0),
                ];
            }
        };
        foreach ($ctx['meta']['sizes'] ?? [] as $entry) {
            $add($entry);
        }
        if (!empty($ctx['meta']['original_image'])) {
            $add(['file' => $ctx['meta']['original_image']]);
        }
        foreach ($ctx['backups'] as $entry) {
            $add($entry);
        }
        if (count($targets) > 64) {
            throw new \RuntimeException('这张图片的历史尺寸过多，请先在媒体库核对。');
        }
        return $targets;
    }
    private static function put(array $ctx, string $relative, string $file, array $headers, string $acl): void
    {
        $keep = [];
        foreach ($headers as $name => $value) {
            if (
                in_array(
                    strtolower($name),
                    [
                        'cache-control',
                        'expires',
                        'content-disposition',
                        'x-oss-server-side-encryption',
                        'x-oss-server-side-encryption-key-id',
                        'x-oss-storage-class',
                    ],
                    true,
                ) ||
                str_starts_with(strtolower($name), 'x-oss-meta-')
            ) {
                $keep[$name] = $value;
            }
        }
        $keep['x-oss-object-acl'] = $acl;
        $options = [
            \OSS\OssClient::OSS_HEADERS => $keep,
            \OSS\OssClient::OSS_CONTENT_TYPE => wp_get_image_mime($file) ?: 'application/octet-stream',
            \OSS\OssClient::OSS_CONTENT_MD5 => base64_encode(md5_file($file, true)),
        ];
        $ctx['client']->uploadFile($ctx['bucket'], ltrim(self::key($relative), '/'), $file, $options);
        $meta = self::remote_meta($ctx, $relative);
        $etag = trim((string) ($meta['etag'] ?? ''), '"');
        if (
            !$meta ||
            (int) ($meta['content-length'] ?? -1) !== filesize($file) ||
            (preg_match('/^[a-f0-9]{32}$/i', $etag) && strtolower($etag) !== md5_file($file))
        ) {
            throw new \RuntimeException('OSS 上传结果未通过校验。');
        }
    }
    private static function write_local(string $source, string $destination, int $mode = 0644): void
    {
        $temp = tempnam(dirname($destination), '.jyc-redact-');
        if (!$temp || !copy($source, $temp)) {
            if ($temp) {
                @unlink($temp);
            }
            throw new \RuntimeException('本地图片同步失败。');
        }
        chmod($temp, $mode);
        if (!rename($temp, $destination)) {
            @unlink($temp);
            throw new \RuntimeException('本地图片替换失败。');
        }
        clearstatcache(true, $destination);
    }
    public static function redact(int $id, string $revision, array $boxes, string $reason): array
    {
        global $wpdb;
        $boxes = self::boxes($boxes);
        $lock = 'jyc-image-' . substr(hash('sha256', ABSPATH . ':' . $id), 0, 40);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            throw new \RuntimeException('这张图片正在保存，请稍后重试。');
        }
        $source = '';
        $image = null;
        $ctx = [];
        $plan = [];
        $attempted = [];
        $local = [];
        $dir = '';
        $committed = false;
        $metadata_attempted = false;
        try {
            $ctx = self::require_image($id);
            $source = self::source($ctx);
            if (!hash_equals(self::revision($ctx, $source), $revision)) {
                throw new \RuntimeException('图片或尺寸记录已更新，请重新打开编辑器后再保存。');
            }
            $dir = self::backup_dir();
            $image = self::raster($source);
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            self::paint($image, $boxes);
            foreach (self::targets($ctx) as $relative => $size) {
                $n = count($plan);
                $shared = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value=%s AND post_id<>%d LIMIT 1",
                        $relative,
                        $id,
                    ),
                );
                if ($shared) {
                    throw new \RuntimeException(
                        '这张图片的某个文件被其他附件共用，已停止保存，避免改动其他图片。请先在媒体库核对源附件。',
                    );
                }
                $path = self::local_path($relative);
                if (!is_writable(dirname($path))) {
                    throw new \RuntimeException('图片目录不可写，未执行 OSS 覆盖。');
                }
                $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
                $new = $dir . '/new-' . $n . '.' . $ext;
                $remote = $ctx['client'] ? self::remote_meta($ctx, $relative) : null;
                $entry = [
                    'relative' => $relative,
                    'file' => $path,
                    'new' => $new,
                    'local_exists' => is_file($path),
                    'local_mode' => is_file($path) ? fileperms($path) & 0666 : 0644,
                    'remote_exists' => $remote !== null,
                    'headers' => $remote ?: [],
                    'acl' => 'default',
                ];
                if ($entry['local_exists']) {
                    $entry['local_backup'] = $dir . '/local-' . $n;
                    if (!copy($path, $entry['local_backup'])) {
                        throw new \RuntimeException('无法备份原图片，未执行覆盖。');
                    }
                }
                if ($remote) {
                    if ((int) ($remote['content-length'] ?? 0) > self::MAX_BYTES) {
                        throw new \RuntimeException('某个图片版本过大，未执行覆盖。');
                    }
                    $entry['remote_backup'] = $dir . '/remote-' . $n;
                    self::download($ctx, $relative, $entry['remote_backup']);
                    $entry['acl'] = $ctx['client']->getObjectAcl($ctx['bucket'], ltrim(self::key($relative), '/'));
                    if (!in_array($entry['acl'], ['default', 'private', 'public-read', 'public-read-write'], true)) {
                        throw new \RuntimeException('无法确定原图片访问权限，未执行覆盖。');
                    }
                } elseif ($ctx['client'] && $relative !== $ctx['relative'] && $plan) {
                    $entry['acl'] = $plan[0]['acl'];
                    $entry['headers'] = $plan[0]['headers'];
                }
                $variant = clone $image;
                if ($relative !== $ctx['relative']) {
                    $old = $entry['local_exists']
                        ? @getimagesize($path)
                        : (!empty($entry['remote_backup'])
                            ? @getimagesize($entry['remote_backup'])
                            : false);
                    $vw = $size['width'] ?: $old[0] ?? $width;
                    $vh = $size['height'] ?: $old[1] ?? $height;
                    if ($vw < 1 || $vh < 1 || $vw * $vh > 24000000) {
                        throw new \RuntimeException('图片尺寸记录异常，未执行覆盖。');
                    }
                    $variant->cropThumbnailImage($vw, $vh);
                }
                $variant->setImageFormat($ext === 'jpg' ? 'jpeg' : $ext);
                $variant->setImageCompressionQuality(92);
                $variant->stripImage();
                if (!$variant->writeImage($new)) {
                    throw new \RuntimeException('打码图片生成失败。');
                }
                $variant->clear();
                $plan[] = $entry;
            }
            $manifest = [
                'attachment' => $id,
                'metadata' => $ctx['meta'],
                'attached_file' => $ctx['relative'],
                'backup_sizes' => $ctx['backups'],
                'reason' => $reason,
                'rectangles' => $boxes,
                'files' => $plan,
                'state' => 'prepared',
            ];
            file_put_contents(
                $dir . '/manifest.json',
                wp_json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            );
            chmod($dir . '/manifest.json', 0600);
            $latest = self::require_image($id);
            $check = self::source($latest);
            try {
                if (!hash_equals($revision, self::revision($latest, $check))) {
                    throw new \RuntimeException('保存前原图发生变化，请重新打开后再处理。');
                }
            } finally {
                @unlink($check);
            }
            if ($ctx['client']) {
                foreach ($plan as $i => $entry) {
                    $current = self::remote_meta($ctx, $entry['relative']);
                    if (
                        ($entry['remote_exists'] &&
                            (!$current || ($current['etag'] ?? '') !== ($entry['headers']['etag'] ?? ''))) ||
                        (!$entry['remote_exists'] && $current)
                    ) {
                        throw new \RuntimeException('某个 OSS 图片版本已被其他操作修改，已停止覆盖。');
                    }
                    $attempted[] = $i;
                    self::put($ctx, $entry['relative'], $entry['new'], $entry['headers'], $entry['acl']);
                }
            }
            foreach ($plan as $i => $entry) {
                $local[] = $i;
                self::write_local($entry['new'], $entry['file'], $entry['local_mode']);
            }
            $newmeta = $ctx['meta'];
            $newmeta['width'] = $width;
            $newmeta['height'] = $height;
            $newmeta['filesize'] = filesize($plan[0]['new']);
            foreach ($newmeta['sizes'] ?? [] as $key => $size) {
                foreach ($plan as $entry) {
                    if (wp_basename($entry['relative']) === ($size['file'] ?? '')) {
                        $newmeta['sizes'][$key]['filesize'] = filesize($entry['new']);
                    }
                }
            }
            $fresh = self::require_image($id);
            if (
                $fresh['relative'] !== $ctx['relative'] ||
                $fresh['meta'] !== $ctx['meta'] ||
                $fresh['backups'] !== $ctx['backups']
            ) {
                throw new \RuntimeException('图片记录已被其他操作修改，已停止保存。');
            }
            $metadata_attempted = true;
            wp_update_attachment_metadata($id, $newmeta);
            if (
                get_post_meta($id, '_wp_attached_file', true) !== $ctx['relative'] ||
                get_post_meta($id, '_wp_attachment_metadata', true) !== $newmeta
            ) {
                throw new \RuntimeException('附件元数据核对失败。');
            }
            $new_revision = hash_file('sha256', $plan[0]['new']);
            update_post_meta($id, '_jyc_image_revision', $new_revision);
            if (get_post_meta($id, '_jyc_image_revision', true) !== $new_revision) {
                throw new \RuntimeException('图片版本记录未保存，正在恢复原图。');
            }
            $aliases = array_values(
                array_unique(
                    array_merge(
                        (array) get_post_meta($id, '_jyc_image_aliases', true),
                        array_column($plan, 'relative'),
                    ),
                ),
            );
            update_post_meta($id, '_jyc_image_aliases', $aliases);
            if (get_post_meta($id, '_jyc_image_aliases', true) !== $aliases) {
                throw new \RuntimeException('图片链接记录未保存，正在恢复原图。');
            }
            $committed = true;
            $manifest['state'] = 'committed';
            file_put_contents(
                $dir . '/manifest.json',
                wp_json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            );
            Store::audit('image_redacted', 'attachment:' . $id, [
                'reason' => $reason,
                'backup' => wp_basename($dir),
                'files' => count($plan),
                'rectangles' => $boxes,
                'previous_revision' => $revision,
                'revision' => get_post_meta($id, '_jyc_image_revision', true),
            ]);
            $queued = self::recheck($id, array_column($plan, 'relative'));
            $cdn = self::refresh($ctx, $plan);
            clean_post_cache($id);
            return [
                'type' => $cdn['warning'] ? 'warning' : 'success',
                'message' =>
                    '打码已保存' .
                    ($ctx['client'] ? '并同步到 OSS' : '') .
                    '，原链接保持不变；已安排 ' .
                    $queued .
                    ' 条关联内容重新检查。' .
                    ($cdn['submitted'] ?? false ? ' CDN 刷新已提交，节点生效需要一些时间。' : '') .
                    $cdn['warning'],
                'id' => $id,
                'files' => count($plan),
                'cdn' => $cdn,
            ];
        } catch (\Throwable $e) {
            if (!$committed && $plan) {
                $failed = false;
                foreach (array_reverse($attempted) as $i) {
                    try {
                        $entry = $plan[$i];
                        if ($entry['remote_exists']) {
                            self::put(
                                $ctx,
                                $entry['relative'],
                                $entry['remote_backup'],
                                $entry['headers'],
                                $entry['acl'],
                            );
                        } else {
                            $ctx['client']->deleteObject($ctx['bucket'], ltrim(self::key($entry['relative']), '/'));
                        }
                    } catch (\Throwable $rollback) {
                        $failed = true;
                    }
                }
                foreach (array_reverse($local) as $i) {
                    $entry = $plan[$i];
                    try {
                        if ($entry['local_exists']) {
                            self::write_local($entry['local_backup'], $entry['file'], $entry['local_mode']);
                        } elseif (is_file($entry['file'])) {
                            @unlink($entry['file']);
                        }
                    } catch (\Throwable $restore) {
                        $failed = true;
                    }
                }
                if ($ctx && $metadata_attempted) {
                    update_post_meta($id, '_wp_attachment_metadata', $ctx['meta']);
                    foreach (
                        ['_jyc_image_revision' => 'previous_revision', '_jyc_image_aliases' => 'previous_aliases']
                        as $meta_key => $backup_key
                    ) {
                        if ($ctx[$backup_key] === '') {
                            delete_post_meta($id, $meta_key);
                        } else {
                            update_post_meta($id, $meta_key, $ctx[$backup_key]);
                        }
                    }
                }
                Store::audit('image_redaction_failed', 'attachment:' . $id, [
                    'backup' => wp_basename($dir),
                    'rollback_complete' => !$failed,
                ]);
                if ($failed) {
                    throw new \RuntimeException(
                        '同步中断，部分版本未能自动恢复。原版备份已保留，请先核对 OSS 和操作记录后再重试。',
                    );
                }
            }
            if ($committed) {
                throw new \RuntimeException('打码已保存，原链接保留；后续重新检查或缓存刷新未完成，请刷新页面确认。');
            }
            throw $e;
        } finally {
            if ($image) {
                $image->clear();
            }
            if ($source) {
                @unlink($source);
            }
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    /**
     * Upload-relative paths a URL may point to: the upload directory, the OSS static host or
     * the OSS bucket host, each with the configured store path.
     */
    private static function upload_relatives(string $url): array
    {
        $u = wp_parse_url(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
        $prefixes = [wp_get_upload_dir()['baseurl']];
        if (class_exists('\OSS\WP\Config')) {
            $prefixes[] = rtrim(\OSS\WP\Config::$staticHost . \OSS\WP\Config::$storePath, '/');
            $prefixes[] = rtrim(\OSS\WP\Config::$safeStaticHost . \OSS\WP\Config::$storePath, '/');
        }
        $relatives = [];
        foreach ($prefixes as $prefix) {
            $p = wp_parse_url($prefix);
            $base = rtrim($p['path'] ?? '', '/') . '/';
            if (($u['host'] ?? '') !== ($p['host'] ?? '') || !str_starts_with($u['path'] ?? '', $base)) {
                continue;
            }
            $relatives[] = rawurldecode(substr($u['path'], strlen($base)));
        }
        return $relatives;
    }
    /**
     * The stored file behind a site image URL, read from the upload directory or directly from
     * OSS rather than downloaded again through the public CDN. Returns null when the URL is not
     * a site upload or the stored copy cannot be read; the caller then downloads the URL.
     * $temporary is true when the returned file is a download the caller must delete.
     */
    public static function stored_copy(string $url, ?bool &$temporary = null): ?string
    {
        $temporary = false;
        foreach (self::upload_relatives($url) as $relative) {
            $relative = wp_normalize_path($relative);
            // The local directory itself may not exist, so only the path rule is checked here.
            if (!self::safe_relative($relative)) {
                continue;
            }
            try {
                $path = self::local_path($relative);
                if (is_file($path)) {
                    return $path;
                }
            } catch (\Throwable $e) {
                // Not kept locally; read it from OSS.
            }
            try {
                $client = self::client($relative);
            } catch (\Throwable $e) {
                continue;
            }
            if (!$client) {
                continue;
            }
            $tmp = wp_tempnam('jyc-review-image');
            try {
                // Content may point an <img> at any stored object, such as a large video.
                $meta = array_change_key_case(
                    (array) $client->getObjectMeta(\OSS\WP\Config::$bucket, ltrim(self::key($relative), '/')),
                    CASE_LOWER,
                );
                if ((int) ($meta['content-length'] ?? 0) > self::MAX_BYTES) {
                    @unlink($tmp);
                    return null;
                }
                $client->getObject(\OSS\WP\Config::$bucket, ltrim(self::key($relative), '/'), [
                    \OSS\OssClient::OSS_FILE_DOWNLOAD => $tmp,
                ]);
                if (is_file($tmp) && filesize($tmp) > 0) {
                    $temporary = true;
                    return $tmp;
                }
            } catch (\Throwable $e) {
                // Fall through to the public URL.
            }
            @unlink($tmp);
        }
        return null;
    }
    public static function attachment_id(string $url): int
    {
        return self::attachments_for([$url])[$url]['id'];
    }
    /**
     * The attachments behind a list of image URLs, read in one pass: looking each image up on its
     * own scans every attachment path again, which made long articles and the post list slow.
     *
     * @param string[] $urls
     * @return array<string,array{core:int,id:int}> For each URL what attachment_url_to_postid()
     *         returns, and the attachment found when OSS, edited and resized files count too.
     */
    public static function attachments_for(array $urls): array
    {
        // A site or plugin that filters core's lookup keeps its say.
        $filtered = has_filter('pre_attachment_url_to_postid') || has_filter('attachment_url_to_postid');
        $plans = [];
        $paths = [];
        foreach (array_unique($urls) as $url) {
            $plan = ['url' => $url, 'core' => $filtered ? null : self::core_path($url), 'relatives' => []];
            if ($plan['core'] !== null) {
                $paths[] = $plan['core'];
            }
            foreach (self::upload_relatives($url) as $relative) {
                // Local resized URLs have a distinct key; raw metadata is authoritative, never filtered OSS URLs.
                $stem = preg_replace('/-\d+x\d+(?=\.[^.]+$)/', '', $relative);
                $plan['relatives'][] = [$relative, $stem];
                array_push($paths, $relative, $stem);
            }
            $plans[] = $plan;
        }
        $ids = self::attached_ids($paths);
        $aliases = null;
        $found = [];
        foreach ($plans as $plan) {
            $core =
                $plan['core'] === null ? attachment_url_to_postid($plan['url']) : $ids['p' . $plan['core']] ?? 0;
            $id = $core;
            foreach ($id ? [] : $plan['relatives'] as [$relative, $stem]) {
                $id = $ids['p' . $relative] ?? 0;
                if (!$id) {
                    $aliases ??= self::alias_rows();
                    foreach ($aliases as [$owner, $names]) {
                        if (in_array($relative, $names, true)) {
                            $id = $owner;
                            break;
                        }
                    }
                }
                $id = $id ?: $ids['p' . $stem] ?? 0;
                if ($id) {
                    break;
                }
            }
            $found[$plan['url']] = ['core' => $core, 'id' => $id];
        }
        $owners = array_filter(array_unique(array_column($found, 'id')));
        if ($owners) {
            update_meta_cache('post', array_values($owners));
        }
        return $found;
    }
    /** The path attachment_url_to_postid() looks up for a URL. */
    private static function core_path(string $url): string
    {
        $dir = wp_get_upload_dir();
        $scheme = wp_parse_url($dir['url'], PHP_URL_SCHEME);
        $given = parse_url($url, PHP_URL_SCHEME);
        if ($given && $given !== $scheme) {
            $url = str_replace($given, (string) $scheme, $url);
        }
        $base = $dir['baseurl'] . '/';
        return str_starts_with($url, $base) ? substr($url, strlen($base)) : $url;
    }
    /**
     * Attachment ids by stored path, keyed 'p' . path so numeric names stay strings. An exact match
     * wins; names that match only by the column's collation keep the per-path lookup.
     *
     * @param string[] $paths
     * @return array<string,int>
     */
    private static function attached_ids(array $paths): array
    {
        global $wpdb;
        $query = static function (array $paths, string $limit = '') use ($wpdb): ?array {
            $marks = implode(',', array_fill(0, count($paths), '%s'));
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value IN ($marks) ORDER BY meta_id$limit",
                    $paths,
                ),
            );
            return $wpdb->last_error ? null : $rows;
        };
        $ids = [];
        foreach (array_chunk(array_values(array_unique($paths)), 500) as $chunk) {
            $rows = $query($chunk);
            foreach ($rows ?? [] as $row) {
                $ids['p' . $row->meta_value] ??= (int) $row->post_id;
            }
            $left = array_values(array_filter($chunk, static fn($path) => !isset($ids['p' . $path])));
            // One unreadable path fails the whole query, so then each path is asked for alone.
            if ($rows === [] || !$left || ($rows && $query($left, ' LIMIT 1') === [])) {
                continue;
            }
            foreach ($left as $path) {
                $match = $query([$path], ' LIMIT 1');
                if ($match) {
                    $ids['p' . $path] = (int) $match[0]->post_id;
                }
            }
        }
        return $ids;
    }
    /** Edited images and the file names they replaced: [attachment id, names]. */
    private static function alias_rows(): array
    {
        global $wpdb;
        return array_map(
            static fn($row) => [(int) $row->post_id, (array) maybe_unserialize($row->meta_value)],
            $wpdb->get_results(
                "SELECT post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key='_jyc_image_aliases' ORDER BY meta_id",
            ),
        );
    }
    /** Digests by file and stat signature for this request. */
    private static array $digests = [];
    /**
     * sha256 of an image file, reused until the file changes. The cache key includes size,
     * mtime, ctime and inode; plugin writes replace files by rename, so every save gets a new key.
     * Files written in the last two seconds are always hashed: timestamps have one-second
     * resolution, so a same-size overwrite within that second would otherwise keep the key.
     */
    public static function digest(int $attachment_id, string $file): string
    {
        clearstatcache(true, $file);
        $stat = @stat($file);
        if (!$stat) {
            return '';
        }
        if (max($stat['mtime'], $stat['ctime']) >= time() - 2) {
            return (string) hash_file('sha256', $file);
        }
        $signature = implode(':', [$stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino']]);
        $key = $file . '|' . $signature;
        if (isset(self::$digests[$key])) {
            return self::$digests[$key];
        }
        $cached = $attachment_id ? get_post_meta($attachment_id, '_jyc_digest', true) : null;
        if (is_array($cached) && ($cached['file'] ?? '') === $file && ($cached['stat'] ?? '') === $signature) {
            return self::$digests[$key] = (string) $cached['sha256'];
        }
        $digest = (string) hash_file('sha256', $file);
        if ($attachment_id && $digest !== '') {
            update_post_meta($attachment_id, '_jyc_digest', [
                'file' => $file,
                'stat' => $signature,
                'sha256' => $digest,
            ]);
        }
        return self::$digests[$key] = $digest;
    }
    /** @param int|null $found The attachment attachments_for() found for the URL, when already looked up. */
    public static function decorate(array $image, ?int $found = null): array
    {
        $id = (int) ($image['attachment'] ?? 0) ?: $found ?? self::attachment_id((string) ($image['url'] ?? ''));
        $revision = $id ? (string) get_post_meta($id, '_jyc_image_revision', true) : '';
        if ($revision !== '') {
            $file = get_attached_file($id);
            $image['attachment'] = $id;
            $image['revision'] = $revision;
            $image['file'] = is_string($file) && is_file($file) ? $file : $image['file'] ?? '';
            if ($image['file']) {
                $image['digest'] = self::digest($id, $image['file']);
            }
        }
        return $image;
    }
    /**
     * Images the reviewer can edit for a task: only the flagged ones when the report records
     * which images they are, otherwise every image in the content.
     *
     * @param array|null $scope Set to ['flagged' => n|null, 'total' => n]; flagged is null
     *                          when an older report did not record its images.
     */
    private static function choices(int $task_id, ?array &$scope = null): array
    {
        global $wpdb;
        $scope = ['flagged' => null, 'total' => 0];
        $task = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Store::table('tasks') . ' WHERE id=%d', $task_id));
        if (!$task) {
            return [];
        }
        $flagged_urls = self::flagged_urls($task);
        $snapshot = Moderation::snapshot($task->kind, (int) $task->object_id);
        $all = [];
        $flagged = [];
        foreach ($snapshot['images'] ?? [] as $image) {
            $id = (int) ($image['attachment'] ?? 0) ?: self::attachment_id((string) ($image['url'] ?? ''));
            if (!$id || !wp_attachment_is_image($id)) {
                continue;
            }
            $all[$id] ??= ['id' => $id, 'title' => get_the_title($id) ?: '未命名图片', 'reasons' => []];
            $reasons = $flagged_urls[(string) ($image['url'] ?? '')] ?? null;
            if ($reasons !== null) {
                $flagged[$id] = $all[$id];
                $flagged[$id]['reasons'] = array_values(array_unique(array_merge($flagged[$id]['reasons'], $reasons)));
            }
        }
        // When the report does not say which image a finding belongs to (older reports), or the
        // flagged image is no longer in the content, every image is listed.
        if ($flagged_urls === null || ($flagged_urls && !$flagged)) {
            $scope = ['flagged' => null, 'total' => count($all)];
            return array_values($all);
        }
        $scope = ['flagged' => count($flagged), 'total' => count($all)];
        return array_values($flagged);
    }
    /**
     * Reasons by image URL for the images the report (as displayed) flags, or null when an
     * image finding does not say which image it belongs to (OCR findings recorded before 0.3.3).
     */
    private static function flagged_urls(object $task): ?array
    {
        $urls = [];
        foreach (Presentation::display_result($task)['findings'] ?? [] as $finding) {
            if (!is_array($finding) || !in_array($finding['field'] ?? '', ['image', 'image_ocr'], true)) {
                continue;
            }
            if (($finding['url'] ?? '') === '') {
                return null;
            }
            $urls[(string) $finding['url']] = array_merge(
                $urls[(string) $finding['url']] ?? [],
                Presentation::finding_reasons($finding) ?: ['图片内容需要人工复核'],
            );
        }
        return $urls;
    }
    private static function recheck(int $id, array $relatives): int
    {
        global $wpdb;
        $objects = ['attachment:' . $id => ['attachment', $id]];
        $patterns = [];
        foreach ($relatives as $relative) {
            $patterns[] = $relative;
        }
        foreach (
            $wpdb->get_results(
                "SELECT ID,post_content FROM {$wpdb->posts} WHERE post_type IN ('post','page') AND post_status<>'trash'",
            )
            as $p
        ) {
            $found =
                (int) get_post_thumbnail_id($p->ID) === $id ||
                preg_match('/\bwp-image-' . preg_quote((string) $id, '/') . '\b/', $p->post_content);
            foreach ($patterns as $pattern) {
                if (str_contains(rawurldecode($p->post_content), $pattern)) {
                    $found = true;
                    break;
                }
            }
            if ($found) {
                $objects['post:' . $p->ID] = ['post', (int) $p->ID];
            }
        }
        foreach (
            $wpdb->get_results(
                "SELECT comment_ID,comment_content FROM {$wpdb->comments} WHERE comment_approved NOT IN ('spam','trash')",
            )
            as $c
        ) {
            foreach ($patterns as $pattern) {
                if (str_contains(rawurldecode($c->comment_content), $pattern)) {
                    $objects['comment:' . $c->comment_ID] = ['comment', (int) $c->comment_ID];
                    break;
                }
            }
        }
        $count = 0;
        foreach ($objects as [$kind, $object_id]) {
            $snapshot = Moderation::snapshot($kind, $object_id);
            if (!$snapshot) {
                continue;
            }
            $fp = Moderation::fingerprint($snapshot);
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE ' .
                        Store::table('tasks') .
                        " SET state='stale',claim_token='',lease_until=0,updated_at=%s WHERE kind=%s AND object_id=%d AND fingerprint<>%s AND state IN ('done','queued','running','error')",
                    current_time('mysql', true),
                    $kind,
                    $object_id,
                    $fp,
                ),
            );
            if (Moderation::enqueue($kind, $object_id, 'report')) {
                $count++;
            }
        }
        return $count;
    }
    private static function refresh(array $ctx, array $plan): array
    {
        if (!$ctx['client']) {
            return ['warning' => ''];
        }
        $warning = '';
        try {
            if (!class_exists('\CDN\WP\Api') || !\CDN\WP\Config::is_configured()) {
                throw new \RuntimeException('not_configured');
            }
            $urls = [];
            foreach ($plan as $entry) {
                $urls[] =
                    rtrim(\OSS\WP\Config::$staticHost . \OSS\WP\Config::$storePath, '/') . '/' . $entry['relative'];
            }
            $urls[] = (string) wp_get_attachment_url($ctx['id']);
            foreach (array_keys($ctx['meta']['sizes'] ?? []) as $size) {
                $src = wp_get_attachment_image_src($ctx['id'], $size);
                if ($src) {
                    $urls[] = $src[0];
                }
            }
            foreach ($urls as $url) {
                if (str_starts_with($url, 'https://')) {
                    $urls[] = 'http://' . substr($url, 8);
                }
            }
            $urls = array_values(
                array_unique(
                    array_filter(
                        $urls,
                        static fn($url) => wp_parse_url($url, PHP_URL_HOST) ===
                            wp_parse_url(\OSS\WP\Config::$staticHost, PHP_URL_HOST),
                    ),
                ),
            );
            $result = \CDN\WP\Api::build_request('RefreshObjectCaches', [
                'ObjectPath' => implode("\n", $urls),
                'ObjectType' => 'File',
            ]);
            Store::audit('image_cache_refresh', 'attachment:' . $ctx['id'], [
                'request_id' => $result['RequestId'] ?? '',
                'refresh_task' => $result['RefreshTaskId'] ?? '',
            ]);
        } catch (\Throwable $e) {
            $warning = ' CDN 缓存未能自动刷新，访客可能暂时看到旧图，请在阿里云 CDN 中刷新该图片及处理参数链接。';
            Store::audit('image_cache_refresh_failed', 'attachment:' . $ctx['id']);
        }
        return ['warning' => $warning, 'submitted' => $warning === ''];
    }
}
