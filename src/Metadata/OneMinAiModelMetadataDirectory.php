<?php

declare(strict_types=1);

namespace OneMinAi\Metadata;

use WordPress\AiClient\Files\Enums\FileTypeEnum;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModelMetadataDirectory;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * Hardcoded model metadata directory for 1min.ai.
 *
 * 1min.ai exposes no models endpoint (a request to `/api/models` 404s), and
 * model availability is plan-gated server-side. This directory therefore ships
 * a curated list of ids confirmed working against a live account on
 * 2026-06-03. Site owners on a different plan can adjust the list via the
 * `1min_ai_models` filter rather than editing the plugin.
 *
 * @since 0.1.0
 */
class OneMinAiModelMetadataDirectory extends AbstractApiBasedModelMetadataDirectory
{
    /**
     * Chat/text model ids confirmed available, with display name and vision flag.
     *
     * @var array<int, array{0: string, 1: string, 2: bool}>
     */
    private const TEXT_MODELS = [
        ['gpt-5', 'GPT-5', false],
        ['gpt-5-mini', 'GPT-5 mini', false],
        ['gpt-5-nano', 'GPT-5 nano', false],
        ['gpt-4.1', 'GPT-4.1', false],
        ['gpt-4.1-mini', 'GPT-4.1 mini', false],
        ['gpt-4.1-nano', 'GPT-4.1 nano', false],
        ['gpt-4o', 'GPT-4o', true],
        ['gpt-4o-mini', 'GPT-4o mini', true],
        ['gpt-4-turbo', 'GPT-4 Turbo', true],
        ['gpt-3.5-turbo', 'GPT-3.5 Turbo', false],
        ['o3-mini', 'o3-mini', false],
        ['o4-mini', 'o4-mini', false],
        ['deepseek-chat', 'DeepSeek Chat', false],
        ['deepseek-reasoner', 'DeepSeek Reasoner', false],
        ['mistral-large-latest', 'Mistral Large', false],
        ['mistral-small-latest', 'Mistral Small', false],
        ['meta/meta-llama-3-70b-instruct', 'Llama 3 70B Instruct', false],
        ['gemini-2.5-pro', 'Gemini 2.5 Pro', false],
        ['gemini-2.5-flash', 'Gemini 2.5 Flash', false],
    ];

    /**
     * Image model ids confirmed available, with display name and a refinement
     * flag. Refinement models do image-to-image (accept a reference image input);
     * the others are text-to-image only.
     *
     * @var array<int, array{0: string, 1: string, 2: bool}>
     */
    private const IMAGE_MODELS = [
        ['black-forest-labs/flux-schnell', 'FLUX.1 [schnell]', false],
        ['stable-diffusion-xl-1024-v1-0', 'Stable Diffusion XL 1.0', false],
        ['recraft', 'Recraft (image-to-image)', true],
    ];

    /**
     * Text-to-video model ids confirmed available, with display name.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private const VIDEO_MODELS = [
        ['hailuo', 'Hailuo (MiniMax) text-to-video'],
    ];

    /**
     * {@inheritDoc}
     *
     * Returns the hardcoded catalog rather than calling the API. The base class
     * caches the result for 24h.
     *
     * @since 0.1.0
     *
     * @return array<string, ModelMetadata> Map of model ID to model metadata.
     */
    protected function sendListModelsRequest(): array
    {
        $models = [];

        foreach (self::TEXT_MODELS as $entry) {
            list($id, $name, $isVision) = $entry;
            $models[$id] = new ModelMetadata(
                $id,
                $name,
                [CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory()],
                $this->textOptions($isVision)
            );
        }

        foreach (self::IMAGE_MODELS as $entry) {
            list($id, $name, $isRefinement) = $entry;
            $models[$id] = new ModelMetadata(
                $id,
                $name,
                [CapabilityEnum::imageGeneration()],
                $this->imageOptions($isRefinement)
            );
        }

        foreach (self::VIDEO_MODELS as $entry) {
            list($id, $name) = $entry;
            $models[$id] = new ModelMetadata(
                $id,
                $name,
                [CapabilityEnum::videoGeneration()],
                $this->videoOptions()
            );
        }

        /**
         * Filters the 1min.ai model catalog.
         *
         * Allows adding or removing models without editing the plugin — useful
         * because available models vary by 1min.ai plan.
         *
         * @since 0.1.0
         *
         * @param array<string, ModelMetadata> $models Map of model ID to metadata.
         */
        if (function_exists('apply_filters')) {
            /** @var array<string, ModelMetadata> $models */
            $models = apply_filters('1min_ai_models', $models);
        }

        return $models;
    }

    /**
     * Builds the supported options for a text model.
     *
     * Only options the flat-prompt API can honour are advertised — no function
     * calling, web search, or structured JSON output.
     *
     * @since 0.1.0
     *
     * @param bool $isVision Whether the model accepts image input.
     * @return list<SupportedOption> The supported options.
     */
    private function textOptions(bool $isVision): array
    {
        $inputModalities = $isVision
            ? [[ModalityEnum::text()], [ModalityEnum::text(), ModalityEnum::image()]]
            : [[ModalityEnum::text()]];

        return [
            new SupportedOption(OptionEnum::systemInstruction()),
            new SupportedOption(OptionEnum::maxTokens()),
            new SupportedOption(OptionEnum::temperature()),
            new SupportedOption(OptionEnum::topP()),
            new SupportedOption(OptionEnum::customOptions()),
            new SupportedOption(OptionEnum::inputModalities(), $inputModalities),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::text()]]),
        ];
    }

    /**
     * Builds the supported options for an image model.
     *
     * @since 0.1.0
     *
     * @param bool $isRefinement Whether the model does image-to-image (accepts a
     *                           reference image input) rather than text-to-image.
     * @return list<SupportedOption> The supported options.
     */
    private function imageOptions(bool $isRefinement): array
    {
        // A refinement model REQUIRES an image input ([text, image]); a
        // text-to-image model accepts text only. This is what routes a
        // reference-image (image-to-image) request to the variation model and
        // keeps it out of plain text-to-image selection.
        $inputModalities = $isRefinement
            ? [[ModalityEnum::text(), ModalityEnum::image()]]
            : [[ModalityEnum::text()]];

        // candidateCount is intentionally omitted: 1min.ai returns only one
        // fetchable (signed) image URL per request, so we generate one image.
        //
        // outputFileType must be advertised (inline): consumers like the `ai`
        // plugin's featured-image feature call as_output_file_type(inline),
        // which makes it a model-matching requirement — without it the model is
        // filtered out and image generation fails with "unsupported_model".
        return [
            new SupportedOption(OptionEnum::inputModalities(), $inputModalities),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::image()]]),
            new SupportedOption(OptionEnum::outputFileType(), [FileTypeEnum::inline()]),
            new SupportedOption(OptionEnum::outputMediaAspectRatio(), ['1:1', '7:4', '4:7']),
            new SupportedOption(OptionEnum::customOptions()),
        ];
    }

    /**
     * Builds the supported options for a text-to-video model.
     *
     * @since 0.1.0
     *
     * @return list<SupportedOption> The supported options.
     */
    private function videoOptions(): array
    {
        // Videos are returned as a remote URL (not inline) because they are too
        // large to base64 in memory; consumers sideload the URL.
        return [
            new SupportedOption(OptionEnum::inputModalities(), [[ModalityEnum::text()]]),
            new SupportedOption(OptionEnum::outputModalities(), [[ModalityEnum::video()]]),
            new SupportedOption(OptionEnum::outputFileType(), [FileTypeEnum::remote()]),
            new SupportedOption(OptionEnum::customOptions()),
        ];
    }
}
