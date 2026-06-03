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
     * Concatenates the text parts of a message. Non-text parts are skipped in
     * v1 (vision input is a planned follow-up).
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
