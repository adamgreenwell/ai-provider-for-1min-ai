<?php

declare(strict_types=1);

namespace OneMinAi\Models;

use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Files\Enums\MediaOrientationEnum;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use OneMinAi\Provider\OneMinAiProvider;
use OneMinAi\Support\UsesOneMinAiAssets;

/**
 * Image generation model for 1min.ai.
 *
 * Text-to-image posts to the `IMAGE_GENERATOR` feature. When the prompt
 * includes a reference image (image-to-image / refinement), a variation-capable
 * model instead posts to `IMAGE_VARIATOR` with the reference uploaded to the
 * asset endpoint. Either way the result is resolved via `aiRecord.temporaryUrl`
 * (a pre-signed, GET-only S3 URL) and downloaded inline so the image survives
 * the URL's 7-day expiry and HEAD-unfriendly signature.
 *
 * @since 0.1.0
 */
class OneMinAiImageGenerationModel extends AbstractApiBasedModel implements ImageGenerationModelInterface
{
    use UsesOneMinAiAssets;

    /**
     * Per-model text-to-image parameters (IMAGE_GENERATOR).
     *
     * - `count_param`: the field controlling image quantity. 1min.ai uses `n`
     *   for some models and `samples` for Stable Diffusion.
     * - `defaults`: fields the model documents as required, merged in unless the
     *   caller overrides them via custom options.
     * - `random_seed`: when true, a fresh random seed is sent per request so
     *   repeated generations vary (the documented `seed` default of 0 would
     *   otherwise risk identical images).
     *
     * Unlisted models fall back to `n` with no extra params.
     *
     * @var array<string, array{count_param: string, defaults: array<string, mixed>, random_seed?: bool}>
     */
    private const MODEL_PARAMS = [
        'black-forest-labs/flux-schnell' => [
            'count_param' => 'n',
            'defaults' => [],
        ],
        'stable-diffusion-xl-1024-v1-0' => [
            'count_param' => 'samples',
            'defaults' => ['cfg_scale' => 7, 'steps' => 30],
            'random_seed' => true,
        ],
    ];

    /**
     * Models that perform image-to-image variation via the IMAGE_VARIATOR
     * feature, used when the prompt includes a reference image. These advertise
     * image input in the metadata directory so the AI Client routes refinement
     * requests here rather than to the text-to-image models.
     *
     * @var array<string, bool>
     */
    private const VARIATION_MODELS = [
        'recraft' => true,
    ];

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     *
     * @param list<Message> $prompt The prompt messages.
     */
    public function generateImageResult(array $prompt): GenerativeAiResult
    {
        $config = $this->getConfig();
        $model = $this->metadata()->getId();

        $referencePath = $this->uploadReferenceImage($prompt);

        if ($referencePath !== null && isset(self::VARIATION_MODELS[$model])) {
            $body = $this->buildVariationBody($model, $prompt, $config, $referencePath);
        } else {
            $body = $this->buildGenerationBody($model, $prompt, $config);
        }

        $request = new Request(
            HttpMethodEnum::POST(),
            OneMinAiProvider::url('features?isStreaming=false'),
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
     * Builds the text-to-image request body (IMAGE_GENERATOR).
     *
     * @since 0.1.0
     *
     * @param string $model The model ID.
     * @param list<Message> $prompt The prompt messages.
     * @param ModelConfig $config The model config.
     * @return array<string, mixed> The request body.
     */
    private function buildGenerationBody(string $model, array $prompt, ModelConfig $config): array
    {
        $params = self::MODEL_PARAMS[$model] ?? ['count_param' => 'n', 'defaults' => []];

        $promptObject = [
            'prompt' => $this->extractPromptText($prompt),
            'size' => $this->resolveSize($config->getOutputMediaAspectRatio(), $config->getOutputMediaOrientation()),
        ];

        // 1min.ai returns only one signed (fetchable) image URL per request,
        // regardless of how many it generates, so this model produces a single
        // image and does not advertise candidateCount (see the metadata directory).
        $promptObject[$params['count_param']] = 1;

        foreach ($params['defaults'] as $key => $value) {
            $promptObject[$key] = $value;
        }

        if (!empty($params['random_seed'])) {
            $promptObject['seed'] = random_int(0, 2147483647);
        }

        // Caller-supplied options take precedence over the model defaults.
        foreach ($config->getCustomOptions() as $key => $value) {
            $promptObject[$key] = $value;
        }

        return [
            'type' => 'IMAGE_GENERATOR',
            'model' => $model,
            'promptObject' => $promptObject,
        ];
    }

    /**
     * Builds the image-to-image request body (IMAGE_VARIATOR) using a reference
     * image already uploaded to the asset endpoint.
     *
     * @since 0.1.0
     *
     * @param string $model The model ID.
     * @param list<Message> $prompt The prompt messages.
     * @param ModelConfig $config The model config.
     * @param string $referencePath The uploaded reference image asset path.
     * @return array<string, mixed> The request body.
     */
    private function buildVariationBody(string $model, array $prompt, ModelConfig $config, string $referencePath): array
    {
        $promptObject = [
            'prompt' => $this->extractPromptText($prompt),
            'imageUrl' => $referencePath,
            'size' => $this->resolveSize($config->getOutputMediaAspectRatio(), $config->getOutputMediaOrientation()),
        ];

        // Caller-supplied options take precedence.
        foreach ($config->getCustomOptions() as $key => $value) {
            $promptObject[$key] = $value;
        }

        return [
            'type' => 'IMAGE_VARIATOR',
            'model' => $model,
            'promptObject' => $promptObject,
        ];
    }

    /**
     * Finds the first image input part, uploads it to the 1min.ai asset
     * endpoint, and returns its path for use as a variation reference.
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages The prompt messages.
     * @return string|null The uploaded asset path, or null if there's no image.
     */
    private function uploadReferenceImage(array $messages): ?string
    {
        foreach ($messages as $message) {
            foreach ($message->getParts() as $part) {
                if (!$part->getType()->isFile()) {
                    continue;
                }
                $file = $part->getFile();
                if ($file === null || !$file->isImage()) {
                    continue;
                }
                $bytes = $this->readImageBytes($file);
                if ($bytes === null) {
                    continue;
                }

                return $this->uploadImageAsset($bytes, $file->getMimeType());
            }
        }

        return null;
    }

    /**
     * Concatenates the text parts of the prompt into the image description.
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages The prompt messages.
     * @return string The image prompt text.
     */
    private function extractPromptText(array $messages): string
    {
        $text = '';
        foreach ($messages as $message) {
            foreach ($message->getParts() as $part) {
                if ($part->getType()->isText()) {
                    $text .= $part->getText() . ' ';
                }
            }
        }

        return trim($text);
    }

    /**
     * Maps the requested aspect ratio / orientation to a 1min.ai size string.
     *
     * @since 0.1.0
     *
     * @param string|null $aspectRatio The requested aspect ratio.
     * @param MediaOrientationEnum|null $orientation The requested orientation.
     * @return string The size string (e.g. "1024x1024").
     */
    private function resolveSize(?string $aspectRatio, ?MediaOrientationEnum $orientation): string
    {
        $aspectRatioMap = [
            '1:1' => '1024x1024',
            '7:4' => '1792x1024',
            '4:7' => '1024x1792',
        ];
        if ($aspectRatio !== null && isset($aspectRatioMap[$aspectRatio])) {
            return $aspectRatioMap[$aspectRatio];
        }

        if ($orientation !== null) {
            if ($orientation->isLandscape()) {
                return '1792x1024';
            }
            if ($orientation->isPortrait()) {
                return '1024x1792';
            }
        }

        return '1024x1024';
    }

    /**
     * Parses the image response into a result containing an inline image file.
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

        $temporaryUrl = $record['temporaryUrl'] ?? null;
        $file = $this->buildImageFile(is_string($temporaryUrl) ? $temporaryUrl : '');

        $message = new Message(MessageRoleEnum::model(), [new MessagePart($file)]);
        $candidate = new Candidate($message, FinishReasonEnum::stop());

        $id = (string) ($record['uuid'] ?? '');

        return new GenerativeAiResult(
            $id,
            [$candidate],
            new TokenUsage(0, 0, 0),
            $this->providerMetadata(),
            $this->metadata(),
            []
        );
    }

    /**
     * Downloads the signed image and returns it as an inline File, falling back
     * to a remote File if the download is unavailable.
     *
     * @since 0.1.0
     *
     * @param string $temporaryUrl The pre-signed S3 GET URL.
     * @return File The image file.
     * @throws RuntimeException If no usable image URL is present.
     */
    private function buildImageFile(string $temporaryUrl): File
    {
        if ($temporaryUrl === '') {
            throw new RuntimeException('1min.ai image response contained no image URL.');
        }

        if (function_exists('wp_remote_get')) {
            $resp = wp_remote_get($temporaryUrl, ['timeout' => 30]);
            if (!is_wp_error($resp) && (int) wp_remote_retrieve_response_code($resp) === 200) {
                $bytes = wp_remote_retrieve_body($resp);
                if (is_string($bytes) && $bytes !== '') {
                    $mime = $this->sniffMime($bytes);
                    return new File('data:' . $mime . ';base64,' . base64_encode($bytes), $mime);
                }
            }
        }

        // Fallback: hand back the signed URL (GET-only, expires in ~7 days).
        return new File($temporaryUrl, 'image/png');
    }

    /**
     * Detects an image MIME type from raw bytes (the API filename suffix is
     * unreliable — it can be ".undefined" for WebP output).
     *
     * @since 0.1.0
     *
     * @param string $bytes The image bytes.
     * @return string The detected MIME type.
     */
    private function sniffMime(string $bytes): string
    {
        if (class_exists('finfo')) {
            $info = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $info->buffer($bytes);
            if (is_string($mime) && strpos($mime, 'image/') === 0) {
                return $mime;
            }
        }

        if (strncmp($bytes, "\x89PNG", 4) === 0) {
            return 'image/png';
        }
        if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) {
            return 'image/jpeg';
        }
        if (strncmp($bytes, 'GIF8', 4) === 0) {
            return 'image/gif';
        }
        if (strncmp($bytes, 'RIFF', 4) === 0 && strpos(substr($bytes, 0, 16), 'WEBP') !== false) {
            return 'image/webp';
        }

        return 'image/png';
    }
}
