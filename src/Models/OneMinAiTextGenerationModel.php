<?php

declare(strict_types=1);

namespace OneMinAi\Models;

use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use OneMinAi\Provider\OneMinAiProvider;

/**
 * Text generation model for 1min.ai.
 *
 * 1min.ai's chat endpoint takes a single flattened prompt string (no
 * structured messages array), so this model serialises the conversation into
 * labelled blocks and parses the assistant text back out of the
 * `aiRecord.aiRecordDetail.resultObject` list.
 *
 * @since 0.1.0
 */
class OneMinAiTextGenerationModel extends AbstractApiBasedModel implements TextGenerationModelInterface
{
    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     *
     * @param list<Message> $prompt The prompt messages.
     */
    public function generateTextResult(array $prompt): GenerativeAiResult
    {
        $config = $this->getConfig();

        $promptObject = ['prompt' => $this->serializeMessages($prompt, $config->getSystemInstruction())];

        // Pass through any provider-specific options the caller supplied.
        foreach ($config->getCustomOptions() as $key => $value) {
            $promptObject[$key] = $value;
        }

        // Upload any image inputs and reference them (vision-capable models only;
        // the catalog gates which models advertise image input).
        $imagePaths = $this->collectImageAssetPaths($prompt);
        if ($imagePaths !== []) {
            $promptObject['attachments'] = ['images' => $imagePaths];
        }

        $body = [
            'type' => 'UNIFY_CHAT_WITH_AI',
            'model' => $this->metadata()->getId(),
            'promptObject' => $promptObject,
        ];

        $request = new Request(
            HttpMethodEnum::POST(),
            OneMinAiProvider::url('chat-with-ai'),
            ['Content-Type' => 'application/json'],
            $body,
            $this->getRequestOptions()
        );
        $request = $this->withApiKeyHeader($request);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseResponseToResult($response);
    }

    /**
     * Flattens the message list into a single labelled prompt string.
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages The messages to serialise.
     * @param string|null $systemInstruction Optional system instruction to prepend.
     * @return string The flattened prompt.
     */
    private function serializeMessages(array $messages, ?string $systemInstruction): string
    {
        $blocks = [];

        if ($systemInstruction !== null && $systemInstruction !== '') {
            $blocks[] = 'System: ' . $systemInstruction;
        }

        foreach ($messages as $message) {
            $text = $this->extractText($message);
            if ($text === '') {
                continue;
            }
            $label = $message->getRole()->isModel() ? 'Assistant' : 'User';
            $blocks[] = $label . ': ' . $text;
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Concatenates the text parts of a message. Image parts are handled
     * separately via collectImageAssetPaths().
     *
     * @since 0.1.0
     *
     * @param Message $message The message to read.
     * @return string The concatenated text.
     */
    private function extractText(Message $message): string
    {
        $text = '';
        foreach ($message->getParts() as $part) {
            if ($part->getType()->isText()) {
                $text .= $part->getText();
            }
        }
        return trim($text);
    }

    /**
     * Uploads any image input parts to 1min.ai and returns their asset paths.
     *
     * 1min.ai vision works by referencing images previously uploaded to the
     * asset endpoint. Runs only in a WordPress runtime (uses the WP HTTP API).
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages The prompt messages.
     * @return list<string> The uploaded asset paths (empty if none/unavailable).
     */
    private function collectImageAssetPaths(array $messages): array
    {
        if (!function_exists('wp_remote_post')) {
            return [];
        }

        $paths = [];
        foreach ($messages as $message) {
            foreach ($message->getParts() as $part) {
                if (!$part->getType()->isFile()) {
                    continue;
                }
                $file = $part->getFile();
                if ($file === null || !$file->isImage()) {
                    continue;
                }
                $bytes = $this->readFileBytes($file);
                if ($bytes === null) {
                    continue;
                }
                $path = $this->uploadAsset($bytes, $file->getMimeType());
                if ($path !== null) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /**
     * Reads the raw bytes of an image file part (inline base64 or remote URL).
     *
     * @since 0.1.0
     *
     * @param \WordPress\AiClient\Files\DTO\File $file The image file.
     * @return string|null The raw bytes, or null if unreadable.
     */
    private function readFileBytes($file): ?string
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
     * reference in `promptObject.attachments.images`.
     *
     * @since 0.1.0
     *
     * @param string $bytes The image bytes.
     * @param string $mime The image MIME type.
     * @return string|null The asset path, or null on failure.
     */
    private function uploadAsset(string $bytes, string $mime): ?string
    {
        $auth = $this->getRequestAuthentication();
        $key = $auth instanceof ApiKeyRequestAuthentication ? $auth->getApiKey() : '';
        if ($key === '') {
            return null;
        }

        $boundary = wp_generate_password(24, false);
        $filename = 'upload.' . $this->mimeToExtension($mime);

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
    private function mimeToExtension(string $mime): string
    {
        $map = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        return $map[$mime] ?? 'png';
    }

    /**
     * Adds the 1min.ai `API-KEY` header (1min.ai rejects `Authorization: Bearer`).
     *
     * @since 0.1.0
     *
     * @param Request $request The request to authenticate.
     * @return Request The authenticated request.
     */
    private function withApiKeyHeader(Request $request): Request
    {
        $auth = $this->getRequestAuthentication();
        $key = $auth instanceof ApiKeyRequestAuthentication ? $auth->getApiKey() : '';

        return $request->withHeader('API-KEY', $key);
    }

    /**
     * Parses the 1min.ai chat response into a generative AI result.
     *
     * @since 0.1.0
     *
     * @param Response $response The HTTP response.
     * @return GenerativeAiResult The parsed result.
     */
    private function parseResponseToResult(Response $response): GenerativeAiResult
    {
        /** @var array<string, mixed> $data */
        $data = $response->getData();

        $record = is_array($data['aiRecord'] ?? null) ? $data['aiRecord'] : [];
        $detail = is_array($record['aiRecordDetail'] ?? null) ? $record['aiRecordDetail'] : [];

        $result = $detail['resultObject'] ?? '';
        $text = is_array($result) ? (string) ($result[0] ?? '') : (string) $result;

        $message = new Message(MessageRoleEnum::model(), [new MessagePart($text)]);
        $candidate = new Candidate($message, FinishReasonEnum::stop());

        $meta = is_array($record['metadata'] ?? null) ? $record['metadata'] : [];
        $input = (int) ($meta['inputToken'] ?? 0);
        $output = (int) ($meta['outputToken'] ?? 0);
        $total = (int) ($meta['totalToken'] ?? ($input + $output));
        $usage = new TokenUsage($input, $output, $total);

        $id = (string) ($record['uuid'] ?? '');

        return new GenerativeAiResult(
            $id,
            [$candidate],
            $usage,
            $this->providerMetadata(),
            $this->metadata(),
            []
        );
    }
}
