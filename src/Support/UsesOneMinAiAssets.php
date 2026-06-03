<?php

declare(strict_types=1);

namespace OneMinAi\Support;

use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use OneMinAi\Provider\OneMinAiProvider;

/**
 * Shared helpers for 1min.ai models: the API-KEY auth header and image asset
 * uploads (used by both the text model's vision input and the image model's
 * image-to-image reference). Consuming classes extend AbstractApiBasedModel,
 * which provides getRequestAuthentication().
 *
 * @since 0.1.0
 */
trait UsesOneMinAiAssets
{
    /**
     * Adds the 1min.ai `API-KEY` header (1min.ai rejects `Authorization: Bearer`).
     *
     * @since 0.1.0
     *
     * @param Request $request The request to authenticate.
     * @return Request The authenticated request.
     */
    protected function withApiKeyHeader(Request $request): Request
    {
        return $request->withHeader('API-KEY', $this->resolveApiKey());
    }

    /**
     * Resolves the configured API key from the injected request authentication.
     *
     * @since 0.1.0
     *
     * @return string The API key, or an empty string if unavailable.
     */
    protected function resolveApiKey(): string
    {
        $auth = $this->getRequestAuthentication();

        return $auth instanceof ApiKeyRequestAuthentication ? $auth->getApiKey() : '';
    }

    /**
     * Reads the raw bytes of an image file part (inline base64 or remote URL).
     *
     * @since 0.1.0
     *
     * @param File $file The image file.
     * @return string|null The raw bytes, or null if unreadable.
     */
    protected function readImageBytes(File $file): ?string
    {
        if ($file->isInline()) {
            $decoded = base64_decode($file->getBase64Data(), true);

            return $decoded === false ? null : $decoded;
        }

        if ($file->isRemote() && function_exists('wp_remote_get')) {
            $resp = wp_remote_get((string) $file->getUrl(), ['timeout' => 30]);
            if (!is_wp_error($resp) && (int) wp_remote_retrieve_response_code($resp) === 200) {
                $body = wp_remote_retrieve_body($resp);

                return is_string($body) && $body !== '' ? $body : null;
            }
        }

        return null;
    }

    /**
     * Uploads image bytes to the 1min.ai asset endpoint, returning the path to
     * reference in a prompt (vision `attachments.images` or variation `imageUrl`).
     *
     * @since 0.1.0
     *
     * @param string $bytes The image bytes.
     * @param string $mime The image MIME type.
     * @return string|null The asset path, or null on failure.
     */
    protected function uploadImageAsset(string $bytes, string $mime): ?string
    {
        if (!function_exists('wp_remote_post')) {
            return null;
        }

        $key = $this->resolveApiKey();
        if ($key === '') {
            return null;
        }

        $boundary = wp_generate_password(24, false);
        $filename = 'upload.' . $this->imageMimeToExtension($mime);

        $payload = "--{$boundary}\r\n"
            . 'Content-Disposition: form-data; name="asset"; filename="' . $filename . '"' . "\r\n"
            . 'Content-Type: ' . $mime . "\r\n\r\n"
            . $bytes . "\r\n"
            . "--{$boundary}--\r\n";

        $resp = wp_remote_post(OneMinAiProvider::url('assets'), [
            'timeout' => 30,
            'headers' => [
                'API-KEY' => $key,
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body' => $payload,
        ]);

        $code = (int) wp_remote_retrieve_response_code($resp);
        if (is_wp_error($resp) || $code < 200 || $code >= 300) {
            return null;
        }

        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        $path = is_array($data) ? ($data['fileContent']['path'] ?? null) : null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Maps an image MIME type to a file extension.
     *
     * @since 0.1.0
     *
     * @param string $mime The MIME type.
     * @return string The extension (defaults to "png").
     */
    protected function imageMimeToExtension(string $mime): string
    {
        $map = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        return $map[$mime] ?? 'png';
    }
}
