<?php

declare(strict_types=1);

namespace OneMinAi\Models;

use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\VideoGeneration\Contracts\VideoGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use OneMinAi\Provider\OneMinAiProvider;
use OneMinAi\Support\UsesOneMinAiAssets;

/**
 * Video generation model for 1min.ai (text-to-video).
 *
 * Posts to the `TEXT_TO_VIDEO` feature, which blocks until the clip is rendered
 * (around 60-120s) and returns the result the same way image generation does:
 * a signed `aiRecord.temporaryUrl`. Because the call is synchronous from the
 * client's perspective, this implements the synchronous
 * VideoGenerationModelInterface rather than the async operation variant — it
 * just needs a generous request timeout.
 *
 * @since 0.1.0
 */
class OneMinAiVideoGenerationModel extends AbstractApiBasedModel implements VideoGenerationModelInterface
{
    use UsesOneMinAiAssets;

    /**
     * Seconds to wait for a clip to render before timing out.
     */
    private const TIMEOUT = 300;

    /**
     * Default promptObject parameters per model. Caller custom options override
     * these. Values are the model's documented required fields.
     *
     * @var array<string, array<string, mixed>>
     */
    private const MODEL_PARAMS = [
        'hailuo' => [
            'taskType' => 't2v-02',
            'duration' => 6,
            'resolution' => 768,
        ],
    ];

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     *
     * @param list<Message> $prompt The prompt messages.
     */
    public function generateVideoResult(array $prompt): GenerativeAiResult
    {
        $config = $this->getConfig();
        $model = $this->metadata()->getId();

        $promptObject = ['prompt' => $this->extractPromptText($prompt)];

        foreach (self::MODEL_PARAMS[$model] ?? [] as $key => $value) {
            $promptObject[$key] = $value;
        }

        // Caller-supplied options take precedence over the model defaults.
        foreach ($config->getCustomOptions() as $key => $value) {
            $promptObject[$key] = $value;
        }

        $body = [
            'type' => 'TEXT_TO_VIDEO',
            'model' => $model,
            'promptObject' => $promptObject,
        ];

        $request = new Request(
            HttpMethodEnum::POST(),
            OneMinAiProvider::url('features?isStreaming=false'),
            ['Content-Type' => 'application/json'],
            $body,
            $this->requestOptions()
        );
        $request = $this->withApiKeyHeader($request);

        $response = $this->getHttpTransporter()->send($request);
        ResponseUtil::throwIfNotSuccessful($response);

        return $this->parseResponseToResult($response);
    }

    /**
     * Request options with a timeout long enough for video rendering, preserving
     * a longer caller-provided timeout if there is one.
     *
     * @since 0.1.0
     *
     * @return RequestOptions The request options.
     */
    private function requestOptions(): RequestOptions
    {
        $options = $this->getRequestOptions() ?? new RequestOptions();
        if ($options->getTimeout() < self::TIMEOUT) {
            $options->setTimeout(self::TIMEOUT);
        }

        return $options;
    }

    /**
     * Concatenates the text parts of the prompt into the video description.
     *
     * @since 0.1.0
     *
     * @param list<Message> $messages The prompt messages.
     * @return string The video prompt text.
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
     * Parses the video response into a result containing an inline video file.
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
        if (!is_string($temporaryUrl) || $temporaryUrl === '') {
            throw new RuntimeException('1min.ai video response contained no video URL.');
        }

        // Return the signed URL as a remote file. Unlike images, videos are far
        // too large to inline as base64 (it can exhaust PHP memory), so the
        // result carries the URL and consumers sideload it promptly — it is
        // GET-only and expires in ~7 days.
        $file = new File($temporaryUrl, 'video/mp4');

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
}
