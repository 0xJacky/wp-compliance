<?php

namespace Compliance;

defined('ABSPATH') || exit();

final class Provider
{
    /** Longest side and pixel count the image service takes as one image. */
    private const IMAGE_SIDE = 16384;
    private const IMAGE_PIXELS = 167000000;
    /** Long images are checked as overlapping slices of this length. */
    private const SLICE = 4096;
    private const SLICE_OVERLAP = 128;
    /** Animated GIFs: every frame up to this many, otherwise this many evenly spaced. */
    private const GIF_FRAMES = 10;
    /** Most pixels (all frames together) decoded locally, and most frames in an animation. */
    private const DECODE_PIXELS = 268435456;
    private const GIF_FRAME_LIMIT = 1000;
    /** RPC OpenAPI signing avoids loading a second copy of the Aliyun SDK into WordPress. */
    public static function rpc(string $product, string $action, array $params): array
    {
        $id = secret('JYC_ALIYUN_ACCESS_KEY_ID');
        $key = secret('JYC_ALIYUN_ACCESS_KEY_SECRET');
        if (!$id || !$key) {
            throw new \RuntimeException('阿里云凭据未配置。');
        }
        $host = match ($product) {
            'pnvs' => 'dypnsapi.aliyuncs.com',
            'green' => 'green-cip.cn-shanghai.aliyuncs.com',
            default => throw new \RuntimeException('不支持的云产品。'),
        };
        $version = match ($product) {
            'pnvs' => '2017-05-25',
            'green' => '2022-03-02',
        };
        $params += [
            'Action' => $action,
            'Version' => $version,
            'Format' => 'JSON',
            'AccessKeyId' => $id,
            'SignatureMethod' => 'HMAC-SHA1',
            'SignatureVersion' => '1.0',
            'SignatureNonce' => bin2hex(random_bytes(16)),
            'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        if (secret('JYC_ALIYUN_SECURITY_TOKEN')) {
            $params['SecurityToken'] = secret('JYC_ALIYUN_SECURITY_TOKEN');
        }
        foreach ($params as &$value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
        }
        unset($value);
        ksort($params);
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $params['Signature'] = base64_encode(hash_hmac('sha1', 'POST&%2F&' . rawurlencode($query), $key . '&', true));
        $res = wp_remote_post('https://' . $host . '/', [
            'timeout' => 18,
            'redirection' => 0,
            'sslverify' => true,
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
        ]);
        if (is_wp_error($res)) {
            throw new \RuntimeException('阿里云请求失败，请稍后重试。');
        }
        $body = json_decode(wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200 || !is_array($body)) {
            throw new \RuntimeException('阿里云返回异常，内容未放行。');
        }
        $success = match ($product) {
            'pnvs' => ($body['Code'] ?? '') === 'OK' && ($body['Success'] ?? false) === true,
            'green' => (int) ($body['Code'] ?? 0) === 200,
        };
        if (!$success) {
            throw new \RuntimeException(
                '阿里云业务请求未成功（' . sanitize_key((string) ($body['Code'] ?? 'unknown')) . '）。',
            );
        }
        return $body;
    }
    public static function sms_send(string $phone, string $out): void
    {
        self::rpc('pnvs', 'SendSmsVerifyCode', [
            'CountryCode' => '86',
            'PhoneNumber' => $phone,
            'SignName' => setting('sms_sign', ''),
            'TemplateCode' => setting('sms_template', ''),
            'TemplateParam' => wp_json_encode(['code' => '##code##', 'min' => '5']),
            'CodeLength' => 6,
            'CodeType' => 1,
            'ValidTime' => 300,
            'Interval' => 60,
            'DuplicatePolicy' => 1,
            'ReturnVerifyCode' => false,
            'OutId' => $out,
        ]);
    }
    public static function sms_check(string $phone, string $code, string $out): bool
    {
        $data = self::rpc('pnvs', 'CheckSmsVerifyCode', [
            'CountryCode' => '86',
            'PhoneNumber' => $phone,
            'VerifyCode' => $code,
            'OutId' => $out,
        ]);
        return ($data['Model']['VerifyResult'] ?? '') === 'PASS';
    }
    public static function text(string $text, string $service, string $data_id): array
    {
        $body = self::rpc('green', 'TextModerationPlus', [
            'Service' => $service,
            'ServiceParameters' => wp_json_encode(['content' => $text, 'dataId' => $data_id]),
        ]);
        $data = $body['Data'] ?? [];
        if (!isset($data['RiskLevel']) || !in_array($data['RiskLevel'], ['none', 'low', 'medium', 'high'], true)) {
            throw new \RuntimeException('文本审核结果不完整。');
        }
        return [
            'risk' => $data['RiskLevel'],
            'labels' => array_map(
                static fn($item) => [
                    'label' => (string) ($item['Label'] ?? ''),
                    'confidence' => (float) ($item['Confidence'] ?? 0),
                    'words' => (string) ($item['RiskWords'] ?? ''),
                ],
                $data['Result'] ?? [],
            ),
            'request_id' => (string) ($body['RequestId'] ?? ''),
        ];
    }
    /**
     * Whether an address is on the public internet. PHP's own filter misses shared address
     * space (100.64.0.0/10, which holds Aliyun's metadata service), benchmarking and NAT64
     * ranges, and IPv4 addresses wrapped in IPv6.
     */
    private static function public_ip(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return self::public_ip((string) inet_ntop(substr($packed, 12)));
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        foreach (['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '64:ff9b::/96', '64:ff9b:1::/48'] as $range) {
            [$network, $bits] = explode('/', $range);
            $base = (string) inet_pton($network);
            if (strlen($base) !== strlen($packed)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            $mask = $rest ? chr((0xff << 8 - $rest) & 0xff) : '';
            if (
                substr($packed, 0, $bytes) === substr($base, 0, $bytes) &&
                ($mask === '' || ($packed[$bytes] & $mask) === ($base[$bytes] & $mask))
            ) {
                return false;
            }
        }
        return true;
    }
    /**
     * One request to a URL found in content, refusing hosts that resolve to private or reserved
     * addresses. WordPress checks only the first IPv4 address and resolves again when it
     * connects; here every A and AAAA record is checked and the connection is pinned to the
     * checked address, so DNS rebinding and IPv6-only internal records cannot slip through.
     */
    private static function fetch_public(string $url, string $file): array|\WP_Error
    {
        $not_public = new \RuntimeException('图片地址不是可访问的公网 HTTP(S) 地址。');
        if (!wp_http_validate_url($url)) {
            throw $not_public;
        }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $pin = null;
        // The site's own host keeps WordPress's exemption (it may resolve to a local address).
        if ($host !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) {
            $literal = trim($host, '[]');
            $addresses = filter_var($literal, FILTER_VALIDATE_IP)
                ? [$literal]
                : array_merge(
                    array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
                    array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
                );
            foreach ($addresses as $address) {
                if (!self::public_ip($address)) {
                    throw $not_public;
                }
            }
            if (!$addresses) {
                throw $not_public;
            }
            $port =
                (int) (wp_parse_url($url, PHP_URL_PORT) ?: (wp_parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80));
            $address = $addresses[0];
            $pin = static function ($handle) use ($host, $port, $address): void {
                curl_setopt($handle, CURLOPT_RESOLVE, [
                    $host . ':' . $port . ':' . (str_contains($address, ':') ? '[' . $address . ']' : $address),
                ]);
            };
            add_action('http_api_curl', $pin);
        }
        try {
            return wp_safe_remote_get($url, [
                'timeout' => 15,
                'redirection' => 0,
                'stream' => true,
                'filename' => $file,
                'limit_response_size' => 20971521,
            ]);
        } finally {
            if ($pin) {
                remove_action('http_api_curl', $pin);
            }
        }
    }
    public static function image(string $url, string $data_id): array
    {
        if (!wp_http_validate_url($url)) {
            throw new \RuntimeException('图片地址不是可访问的公网 HTTP(S) 地址。');
        }
        $tmp = wp_tempnam('jyc-image');
        if (!$tmp) {
            throw new \RuntimeException('无法创建图片检测临时文件。');
        }
        try {
            // Redirects are followed here, so every hop gets the same address check.
            for ($hop = 0; ; ++$hop) {
                $response = self::fetch_public($url, $tmp);
                $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
                $location =
                    $code >= 300 && $code < 400 ? (string) wp_remote_retrieve_header($response, 'location') : '';
                if ($location === '' || $hop >= 3) {
                    break;
                }
                $url = \WP_Http::make_absolute_url($location, $url);
            }
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                throw new \RuntimeException('图片下载失败，不能视为审核通过。');
            }
            // A CDN may answer a missing or blocked file with an HTML page and status 200.
            $type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
            if (!str_starts_with($type, 'image/') && !@getimagesize($tmp)) {
                throw new \RuntimeException('图片地址返回的不是图片，可能已失效或被拦截，需人工处理。');
            }
            return self::image_file($tmp, $data_id);
        } finally {
            wp_delete_file($tmp);
        }
    }
    public static function image_file(string $file, string $data_id): array
    {
        clearstatcache(true, $file);
        if (!is_readable($file) || filesize($file) > 20971520 || filesize($file) === 0) {
            throw new \RuntimeException('图片不可读或超过 20 MB。');
        }
        $info = @getimagesize($file);
        if (
            $info &&
            ($info['mime'] ?? '') !== 'image/gif' &&
            max($info[0], $info[1]) <= self::IMAGE_SIDE &&
            $info[0] * $info[1] <= self::IMAGE_PIXELS
        ) {
            return self::image_part($file, $data_id);
        }

        // Otherwise check the parts the provider can take, and combine their results.
        [$parts, $coverage] = self::image_parts($file, $info ?: null);
        try {
            $results = [];
            foreach ($parts as $n => $part) {
                $results[] = self::image_part($part, $data_id . '-' . ($n + 1));
            }
        } finally {
            array_map('wp_delete_file', $parts);
        }
        $risk = 'none';
        $labels = [];
        foreach ($results as $n => $result) {
            $risk = max_risk($risk, $result['risk']);
            foreach ($result['labels'] as $label) {
                // Clean parts answer nonLabel; only labels with a risk belong to the finding.
                if (
                    is_array($label) &&
                    ($label['Label'] ?? '') !== 'nonLabel' &&
                    ($label['RiskLevel'] ?? '') !== 'none'
                ) {
                    $labels[] = $label + ['Part' => $n + 1];
                }
            }
        }
        return [
            'risk' => $risk,
            'labels' => $labels,
            'request_id' => $results[0]['request_id'] ?? '',
            'ocr' => implode("\n", array_unique(array_filter(array_column($results, 'ocr')))),
            'digest' => hash_file('sha256', $file),
            'parts' => $coverage,
        ];
    }
    /**
     * Turn an image the provider cannot take as it is into parts it can: HEIC/HEIF/AVIF is
     * converted to JPEG, an image longer than the provider limit is cut into overlapping
     * slices, and an animated GIF is checked frame by frame (evenly sampled beyond
     * GIF_FRAMES frames). Other formats, such as SVG, still need a person.
     *
     * @return array{0: string[], 1: array} The part files and what they cover.
     */
    private static function image_parts(string $file, ?array $info): array
    {
        $unsupported = static fn() => new \RuntimeException('图片格式／尺寸不支持自动审核，需人工处理。');
        if (!class_exists('\Imagick')) {
            throw $unsupported();
        }
        // Decide the format from the file itself and name the decoder explicitly, so no other
        // ImageMagick coder (SVG, MSL, ...) ever reads untrusted input.
        if ($info) {
            $coder =
                ['image/gif' => 'gif', 'image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/webp' => 'webp'][
                    $info['mime'] ?? ''
                ] ?? '';
        } else {
            $head = (string) file_get_contents($file, false, null, 0, 12);
            $brand = substr($head, 4, 4) === 'ftyp' ? substr($head, 8, 4) : '';
            $coder = in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'], true)
                ? 'heic'
                : ($brand === 'avif'
                    ? 'avif'
                    : '');
        }
        if ($coder === '') {
            throw $unsupported();
        }
        // Size the image up from its header before decoding: a few MB of compressed data can
        // expand to gigabytes of pixels (a decompression bomb).
        $probe = new \Imagick();
        try {
            $probe->pingImage($coder . ':' . $file . ($coder === 'gif' ? '' : '[0]'));
            $frames = $probe->getNumberImages();
            $page = $probe->getImagePage();
            $width = max($probe->getImageWidth(), (int) ($page['width'] ?? 0));
            $height = max($probe->getImageHeight(), (int) ($page['height'] ?? 0));
        } catch (\ImagickException $e) {
            throw $unsupported();
        } finally {
            $probe->clear();
        }
        if (
            min($width, $height) > self::IMAGE_SIDE ||
            $width * $height > self::DECODE_PIXELS ||
            $frames > self::GIF_FRAME_LIMIT ||
            $frames * $width * $height > self::DECODE_PIXELS
        ) {
            throw $unsupported();
        }
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 268435456);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 536870912);
        // A hard ceiling on pixel cache spilled to disk, in case a header lies. (ImageMagick's
        // time limit counts the whole process, so it would break long-running workers.)
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_DISK, 2147483648);
        $parts = [];
        $write = static function (\Imagick $image, string $format) use (&$parts): void {
            $path = wp_tempnam('jyc-image-part');
            // No timestamps or metadata: identical parts give identical files, so the result
            // cache answers repeats (blank slices, still frames) without another request.
            $image->stripImage();
            $image->setOption('png:exclude-chunk', 'date,time');
            $image->setImageFormat($format);
            if ($format === 'jpeg') {
                $image->setImageCompressionQuality(90);
            }
            $image->writeImage($format . ':' . $path);
            $parts[] = $path;
        };
        $image = new \Imagick();
        try {
            try {
                // Only the primary image of HEIC/AVIF; every frame of a GIF.
                $image->readImage($coder . ':' . $file . ($coder === 'gif' ? '' : '[0]'));
            } catch (\ImagickException $e) {
                throw $unsupported();
            }
            if ($coder === 'gif') {
                $frames = $image->coalesceImages();
                try {
                    $total = $frames->getNumberImages();
                    $picked =
                        $total <= self::GIF_FRAMES
                            ? range(0, $total - 1)
                            : array_values(
                                array_unique(
                                    array_map(
                                        static fn($k) => (int) round(($k * ($total - 1)) / (self::GIF_FRAMES - 1)),
                                        range(0, self::GIF_FRAMES - 1),
                                    ),
                                ),
                            );
                    foreach ($picked as $n) {
                        $frames->setIteratorIndex($n);
                        $frame = $frames->getImage();
                        if (max($frame->getImageWidth(), $frame->getImageHeight()) > self::IMAGE_SIDE) {
                            throw $unsupported();
                        }
                        $write($frame, 'png');
                        $frame->clear();
                    }
                } finally {
                    $frames->clear();
                }
                return [$parts, ['kind' => 'gif', 'checked' => count($picked), 'total' => $total]];
            }

            $image->autoOrient();
            $image->stripImage();
            $image->setImagePage(0, 0, 0, 0);
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $format = has_transparency($image) ? 'png' : 'jpeg';
            if (max($width, $height) <= self::IMAGE_SIDE && $width * $height <= self::IMAGE_PIXELS) {
                $write($image, $format);
                return [$parts, ['kind' => 'converted', 'from' => strtoupper($coder)]];
            }
            // Long screenshots: overlapping slices along the long side, so a line of text cut
            // at one boundary is whole in the next slice.
            $tall = $height >= $width;
            if (($tall ? $width : $height) > self::IMAGE_SIDE) {
                throw $unsupported();
            }
            $long = $tall ? $height : $width;
            for ($at = 0; ; $at += self::SLICE - self::SLICE_OVERLAP) {
                $length = min(self::SLICE, $long - $at);
                $slice = $tall
                    ? $image->getImageRegion($width, $length, 0, $at)
                    : $image->getImageRegion($length, $height, $at, 0);
                $slice->setImagePage(0, 0, 0, 0);
                $write($slice, $format);
                $slice->clear();
                if ($at + $length >= $long) {
                    break;
                }
            }
            return [$parts, ['kind' => 'slices', 'checked' => count($parts), 'total' => count($parts)]];
        } catch (\Throwable $e) {
            array_map('wp_delete_file', $parts);
            // A file the decoder rejects or that hits a resource limit will not do better on a retry.
            throw $e instanceof \ImagickException ? $unsupported() : $e;
        } finally {
            $image->clear();
        }
    }
    /** One image the provider takes as it is: picture check plus OCR. */
    private static function image_part(string $file, string $data_id): array
    {
        $digest = hash_file('sha256', $file);
        $cache = 'jyc_img_' . hash('sha256', $digest . '|' . setting('rules_revision', 1));
        $cached = get_transient($cache);
        if (is_array($cached)) {
            return $cached;
        }
        $token = self::rpc('green', 'DescribeUploadToken', [])['Data'] ?? [];
        foreach (
            ['AccessKeyId', 'AccessKeySecret', 'SecurityToken', 'FileNamePrefix', 'OssInternetEndPoint', 'BucketName']
            as $key
        ) {
            if (empty($token[$key])) {
                throw new \RuntimeException('图片审核临时上传凭据不完整。');
            }
        }
        $host = wp_parse_url($token['OssInternetEndPoint'], PHP_URL_HOST);
        if (
            !is_string($host) ||
            !preg_match('/^oss-[a-z0-9-]+\.aliyuncs\.com$/D', $host) ||
            !preg_match('/^[a-z0-9-]+$/D', $token['BucketName'])
        ) {
            throw new \RuntimeException('临时上传地址不受信任。');
        }
        $object = $token['FileNamePrefix'] . bin2hex(random_bytes(16));
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $type = 'application/octet-stream';
        $sign =
            "PUT\n\n$type\n$date\nx-oss-security-token:" .
            $token['SecurityToken'] .
            "\n/" .
            $token['BucketName'] .
            '/' .
            $object;
        $signature = base64_encode(hash_hmac('sha1', $sign, $token['AccessKeySecret'], true));
        $upload = wp_remote_request(
            'https://' . $token['BucketName'] . '.' . $host . '/' . str_replace('%2F', '/', rawurlencode($object)),
            [
                'method' => 'PUT',
                'timeout' => 25,
                'redirection' => 0,
                'headers' => [
                    'Date' => $date,
                    'Content-Type' => $type,
                    'x-oss-security-token' => $token['SecurityToken'],
                    'Authorization' => 'OSS ' . $token['AccessKeyId'] . ':' . $signature,
                ],
                'body' => file_get_contents($file),
            ],
        );
        if (is_wp_error($upload) || wp_remote_retrieve_response_code($upload) !== 200) {
            throw new \RuntimeException('审核专用临时上传失败。');
        }
        $source = [
            'ossBucketName' => $token['BucketName'],
            'ossObjectName' => $object,
            'ossRegionId' => 'cn-shanghai',
            'dataId' => $data_id,
        ];
        $body = self::rpc('green', 'ImageModeration', [
            'Service' => 'postImageCheck',
            'ServiceParameters' => wp_json_encode($source),
        ]);
        $data = $body['Data'] ?? [];
        if (!isset($data['RiskLevel']) || !in_array($data['RiskLevel'], ['none', 'low', 'medium', 'high'], true)) {
            throw new \RuntimeException('图片审核结果不完整。');
        }
        $result = [
            'risk' => $data['RiskLevel'],
            'labels' => $data['Result'] ?? [],
            'request_id' => (string) ($body['RequestId'] ?? ''),
        ];
        // OCR is a separate service: extract all text, then apply the same text moderation policy.
        $source['dataId'] = $data_id . '-ocr';
        $ocr = self::rpc('green', 'ImageModeration', [
            'Service' => 'generalOcr',
            'ServiceParameters' => wp_json_encode($source),
        ]);
        $data = $ocr['Data'] ?? [];
        // An image without text comes back as RiskLevel none with only nonLabel and no Ext.
        // Anything else missing Ext is incomplete and must not pass.
        $no_text =
            ($data['RiskLevel'] ?? '') === 'none' && array_column($data['Result'] ?? [], 'Label') === ['nonLabel'];
        if (!array_key_exists('Ext', $data) && !$no_text) {
            throw new \RuntimeException('图片 OCR 结果不完整。');
        }
        $result['ocr'] = array_key_exists('Ext', $data) ? self::ocr_text($data) : '';
        $result['digest'] = $digest;
        set_transient($cache, $result, HOUR_IN_SECONDS);
        return $result;
    }
    private static function ocr_text(array $data): string
    {
        $found = [];
        array_walk_recursive($data, static function ($value, $key) use (&$found) {
            if (is_string($value) && in_array(strtolower((string) $key), ['text', 'content'], true) && $value !== '') {
                $found[] = $value;
            }
        });
        return implode("\n", array_unique($found));
    }
}
