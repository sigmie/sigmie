<?php

declare(strict_types=1);

namespace Sigmie\Helpers;

use Exception;
use finfo;
use GdImage;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\StreamInterface;
use Throwable;

class ImageHelper
{
    /**
     * Maximum dimension for resized images
     */
    private const MAX_DIMENSION = 224; // Standard CLIP input size

    /**
     * Hard upper bound on downloaded or read image payloads (10 MiB).
     */
    public const MAX_IMAGE_BYTES = 10_485_760;

    private const MAX_REDIRECTS = 5;

    private static ?Client $httpClient = null;

    /**
     * Fetch image content from an untrusted source (HTTP(S) URL or base64 image).
     * Local filesystem paths are never read automatically; use {@see fetchFromTrustedPath()}.
     */
    public static function fetchImageContent(string $source): string
    {
        // Check if it's a base64 image
        if (self::isBase64($source)) {
            return self::extractBase64Content($source);
        }

        // Check if it's an HTTP(S) URL
        if (self::isUrl($source)) {
            return self::fetchFromUrl($source);
        }

        throw new Exception(sprintf('Invalid image source: %s. Must be an HTTP(S) URL or base64 string.', $source));
    }

    /**
     * Fetch image content from a local file path explicitly selected by trusted application code.
     */
    public static function fetchFromTrustedPath(string $path): string
    {
        return self::fetchFromFile($path);
    }

    /**
     * Read a trusted local image file and return it as a canonical data URI.
     */
    public static function dataUriFromTrustedPath(string $path): string
    {
        $content = self::fetchFromFile($path);
        $mimeType = self::detectImageMimeType($content);

        if ($mimeType === null) {
            throw new Exception('File is not a valid image: '.$path);
        }

        return 'data:'.$mimeType.';base64,'.self::toBase64($content);
    }

    /**
     * Process a trusted local image file for embedding: read, resize, and convert to base64.
     */
    public static function processTrustedPathForEmbedding(string $path, int $maxDimension = self::MAX_DIMENSION): string
    {
        return self::encodeResizedForEmbedding(self::fetchFromTrustedPath($path), $maxDimension);
    }

    /**
     * Resize image to maximum dimension of 1024px while maintaining aspect ratio
     */
    public static function resizeImage(string $imageContent, int $maxDimension = self::MAX_DIMENSION): string
    {
        // Create image from string
        $image = @imagecreatefromstring($imageContent);
        if ($image === false) {
            throw new Exception('Failed to create image from content');
        }

        // Get current dimensions
        $width = imagesx($image);
        $height = imagesy($image);

        // Calculate new dimensions maintaining aspect ratio
        try {
            [$newWidth, $newHeight] = [$width, $height];
            if ($width > $maxDimension || $height > $maxDimension) {
                // A 1px side scaled by (int) becomes 0. GD rejects a 0 dimension.
                if ($width > $height) {
                    $newWidth = $maxDimension;
                    $newHeight = max(1, (int) ($height * ($maxDimension / $width)));
                } else {
                    $newHeight = $maxDimension;
                    $newWidth = max(1, (int) ($width * ($maxDimension / $height)));
                }
            }

            // JPEG has no alpha channel. Blend transparent PNG/GIF pixels onto white,
            // or their hidden color (often black) becomes the background.
            $resized = imagecreatetruecolor($newWidth, $newHeight);
            imagefilledrectangle($resized, 0, 0, $newWidth, $newHeight, imagecolorallocate($resized, 255, 255, 255));
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

            $imageContent = self::jpegBytes($resized);
        } finally {
            if (isset($resized) && $resized instanceof GdImage) {
                imagedestroy($resized);
            }

            imagedestroy($image);
        }

        return $imageContent;
    }

    /**
     * JPEG refuses a side above 65500 and then writes nothing.
     */
    private static function jpegBytes(GdImage $image): string
    {
        ob_start();
        $wrote = @imagejpeg($image, null, 60);
        $bytes = ob_get_clean();

        if (! $wrote || ! is_string($bytes) || $bytes === '') {
            throw new Exception('Failed to create image from content');
        }

        return $bytes;
    }

    /**
     * Convert image content to base64
     */
    public static function toBase64(string $imageContent): string
    {
        return base64_encode($imageContent);
    }

    /**
     * Check if string is an HTTP or HTTPS URL.
     */
    public static function isUrl(string $source): bool
    {
        if (preg_match('/\Ahttps?:\/\//i', $source) !== 1) {
            return false;
        }

        // FILTER_VALIDATE_URL accepts ASCII only. A non-ASCII character is valid wherever a letter is.
        $ascii = preg_replace('/[^\x00-\x7F]+/', 'x', $source);
        if (! is_string($ascii) || filter_var($ascii, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($ascii, PHP_URL_SCHEME);
        $host = parse_url($ascii, PHP_URL_HOST);

        return is_string($scheme)
            && in_array(strtolower($scheme), ['http', 'https'], true)
            && is_string($host)
            && $host !== '';
    }

    /**
     * Check if string is base64 encoded image
     */
    public static function isBase64(string $source): bool
    {
        return self::base64ImageMimeType($source) !== null;
    }

    public static function base64ImageUri(string $source): ?string
    {
        $mime = self::base64ImageMimeType($source);
        if ($mime === null) {
            return null;
        }

        $header = strncasecmp($source, 'data:', 5) === 0
            ? substr($source, 0, strpos($source, ',') + 1)
            : 'data:'.$mime.';base64,';

        return $header.self::base64ImagePayload($source);
    }

    public static function base64ImageMimeType(string $source): ?string
    {
        $payload = self::base64ImagePayload($source);

        if ($payload === null) {
            return null;
        }

        $decoded = base64_decode($payload, true);

        if ($decoded === false || $decoded === '') {
            return null;
        }

        return self::detectImageMimeType($decoded);
    }

    /**
     * Check if string is a file path
     */
    public static function isFilePath(string $source): bool
    {
        // Check if it's not a URL and not base64
        if (! self::isUrl($source) && ! self::isBase64($source)) {
            // Check if file exists
            return file_exists($source) && is_file($source);
        }

        return false;
    }

    /**
     * Extract base64 content from data URL
     */
    private static function extractBase64Content(string $source): string
    {
        $decoded = base64_decode(self::base64ImagePayload($source) ?? '', true);

        return $decoded === false ? '' : $decoded;
    }

    private static function base64ImagePayload(string $source): ?string
    {
        if (preg_match('/^data:image\/[a-z0-9.+-]+(?:;[^;,]*)*;base64,(.*)$/is', $source, $matches) === 1) {
            $source = rawurldecode($matches[1]);
        }

        $source = preg_replace('/\s+/', '', $source) ?? '';

        if ($source === '' || preg_match('/^[a-zA-Z0-9\/+]+={0,2}$/', $source) !== 1) {
            return null;
        }

        return $source;
    }

    private static function detectImageMimeType(string $bytes): ?string
    {
        if ($bytes === '') {
            return null;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = @$finfo->buffer($bytes);

        return is_string($mimeType) && str_starts_with($mimeType, 'image/') ? $mimeType : null;
    }

    /**
     * Fetch image from an HTTP(S) URL with SSRF, redirect, and byte-limit guards.
     */
    private static function fetchFromUrl(string $url, int $maxBytes = self::MAX_IMAGE_BYTES): string
    {
        $client = self::$httpClient ?? new Client;
        $currentUrl = $url;

        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            [$host, $port, $ips] = self::assertSafeUrl($currentUrl, $url);

            $options = [
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::STREAM => true,
                RequestOptions::TIMEOUT => 30,
                RequestOptions::CONNECT_TIMEOUT => 10,
                RequestOptions::VERIFY => true,
                RequestOptions::HEADERS => [
                    'User-Agent' => 'Sigmie/1.0',
                ],
            ];

            $curlOptions = [];
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                $curlOptions[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                $curlOptions[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if (filter_var($host, FILTER_VALIDATE_IP) === false && defined('CURLOPT_RESOLVE')) {
                $formattedIps = array_map(
                    static fn (string $ip): string => str_contains($ip, ':') ? '['.$ip.']' : $ip,
                    $ips,
                );
                $curlOptions[CURLOPT_RESOLVE] = [sprintf('%s:%d:%s', $host, $port, implode(',', $formattedIps))];
            }
            if ($curlOptions !== []) {
                $options['curl'] = $curlOptions;
            }

            try {
                $response = $client->request('GET', $currentUrl, $options);
            } catch (Throwable) {
                throw new Exception('Failed to fetch image from URL: '.$url);
            }

            $status = $response->getStatusCode();
            $body = $response->getBody();

            if ($status >= 300 && $status < 400) {
                $location = trim($response->getHeaderLine('Location'));
                $body->close();

                if ($location === '' || $redirect === self::MAX_REDIRECTS) {
                    throw new Exception('Failed to fetch image from URL: '.$url);
                }

                try {
                    $currentUrl = (string) UriResolver::resolve(new Uri($currentUrl), new Uri($location));
                } catch (Throwable) {
                    throw new Exception('Failed to fetch image from URL: '.$url);
                }

                continue;
            }

            if ($status < 200 || $status >= 300) {
                $body->close();

                throw new Exception('Failed to fetch image from URL: '.$url);
            }

            $contentLength = trim($response->getHeaderLine('Content-Length'));
            if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
                $body->close();

                throw new Exception(sprintf('Failed to fetch image from URL: %s (exceeds maximum size of %d bytes)', $url, $maxBytes));
            }

            $content = self::readStreamWithLimit($body, $maxBytes, $url);

            if (self::detectImageMimeType($content) === null) {
                throw new Exception('URL does not point to a valid image: '.$url);
            }

            return $content;
        }

        throw new Exception('Failed to fetch image from URL: '.$url);
    }

    private static function readStreamWithLimit(StreamInterface $body, int $maxBytes, string $url): string
    {
        $content = '';

        try {
            while (! $body->eof()) {
                $chunk = $body->read(8192);
                if ($chunk === '') {
                    break;
                }

                $content .= $chunk;

                if (strlen($content) > $maxBytes) {
                    throw new Exception(sprintf('Failed to fetch image from URL: %s (exceeds maximum size of %d bytes)', $url, $maxBytes));
                }
            }
        } finally {
            $body->close();
        }

        return $content;
    }

    /**
     * Validate that a URL uses http/https and resolves exclusively to public IP addresses.
     *
     * @return array{0: string, 1: int, 2: non-empty-list<string>}
     */
    private static function assertSafeUrl(string $url, string $originalUrl): array
    {
        if (! self::isUrl($url)) {
            throw new Exception('Failed to fetch image from URL: '.$originalUrl);
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';
        $rawHost = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : '';
        $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        if ($rawHost === '' || ! in_array($scheme, ['http', 'https'], true)) {
            throw new Exception('Failed to fetch image from URL: '.$originalUrl);
        }

        $host = trim($rawHost, '[]');
        if (preg_match('/[^\x00-\x7F]/', $host) === 1 && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false || $ascii === '') {
                throw new Exception('Failed to fetch image from URL: '.$originalUrl);
            }
            $host = $ascii;
        }

        $host = strtolower(rtrim($host, '.'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new Exception('Failed to fetch image from URL: '.$originalUrl.' (host resolves to a non-public IP address)');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicIp($host)) {
                throw new Exception('Failed to fetch image from URL: '.$originalUrl.' (host resolves to a non-public IP address)');
            }

            return [$host, $port, [$host]];
        }

        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            throw new Exception('Failed to fetch image from URL: '.$originalUrl);
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new Exception('Failed to fetch image from URL: '.$originalUrl.' (host resolves to a non-public IP address)');
            }
        }

        return [$host, $port, $ips];
    }

    /**
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        $ipv4 = [];
        $ipv6 = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (is_string($record['ip'] ?? null) && $record['ip'] !== '') {
                    $ipv4[] = $record['ip'];
                }
                if (is_string($record['ipv6'] ?? null) && $record['ipv6'] !== '') {
                    $ipv6[] = $record['ipv6'];
                }
            }
        }

        if ($ipv4 === [] && $ipv6 === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                foreach ($fallback as $ip) {
                    if (is_string($ip) && $ip !== '') {
                        $ipv4[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique([...$ipv4, ...$ipv6]));
    }

    private static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            $prefix = substr($packed, 0, 12);

            // IPv4-mapped (::ffff:0:0/96) or NAT64 (64:ff9b::/96): validate the embedded IPv4 address.
            if ($prefix === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
                || $prefix === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
                $embedded = inet_ntop(substr($packed, 12));

                return is_string($embedded) && self::isPublicIp($embedded);
            }

            // Unspecified, loopback, and deprecated IPv4-compatible addresses (::/96), plus multicast (ff00::/8).
            if ($prefix === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00" || ord($packed[0]) === 0xFF) {
                return false;
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);

        // Block CGNAT (100.64.0.0/10) and multicast (224.0.0.0/4) in addition to PHP's private/reserved ranges.
        if (($b0 === 100 && ($b1 & 0xC0) === 64) || ($b0 & 0xF0) === 224) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Fetch image from file path
     */
    private static function fetchFromFile(string $path, int $maxBytes = self::MAX_IMAGE_BYTES): string
    {
        if (! file_exists($path)) {
            throw new Exception('File does not exist: '.$path);
        }

        // @codeCoverageIgnoreStart
        if (! is_readable($path)) {
            throw new Exception('File is not readable: '.$path);
        }

        $content = @file_get_contents($path, false, null, 0, $maxBytes + 1);

        if ($content === false) {
            throw new Exception('Failed to read file: '.$path);
        }

        if (strlen($content) > $maxBytes) {
            throw new Exception(sprintf('File exceeds maximum image size of %d bytes: %s', $maxBytes, $path));
        }

        // @codeCoverageIgnoreEnd

        if (self::detectImageMimeType($content) === null) {
            throw new Exception('File is not a valid image: '.$path);
        }

        return $content;
    }

    /**
     * Process an image for embedding: fetch, resize, and convert to base64
     */
    public static function processImageForEmbedding(string $source, int $maxDimension = self::MAX_DIMENSION): string
    {
        return self::encodeResizedForEmbedding(self::fetchImageContent($source), $maxDimension);
    }

    private static function encodeResizedForEmbedding(string $imageContent, int $maxDimension): string
    {
        $resizedContent = self::resizeImage($imageContent, $maxDimension);
        $base64 = self::toBase64($resizedContent);

        // Ensure the base64 string isn't too large for the API
        // @codeCoverageIgnoreStart
        if (strlen($base64) > 100000) {
            // If still too large, resize even smaller
            $resizedContent = self::resizeImage($imageContent, 128);
            $base64 = self::toBase64($resizedContent);
        }

        // @codeCoverageIgnoreEnd

        return $base64;
    }
}
