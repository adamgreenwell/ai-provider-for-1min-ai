<?php

declare(strict_types=1);

namespace OneMinAi\Provider;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use OneMinAi\Availability\OneMinAiKeyPresenceAvailability;
use OneMinAi\Metadata\OneMinAiModelMetadataDirectory;
use OneMinAi\Models\OneMinAiImageGenerationModel;
use OneMinAi\Models\OneMinAiTextGenerationModel;
use OneMinAi\Models\OneMinAiVideoGenerationModel;

/**
 * Provider for 1min.ai.
 *
 * 1min.ai is not OpenAI-compatible at the wire level (no models endpoint,
 * conversation flattened to a single prompt string, API-KEY header instead of
 * Bearer), so this provider keeps the AbstractApiProvider shell but supplies
 * fully custom model classes and a hardcoded model metadata directory.
 *
 * @since 0.1.0
 */
class OneMinAiProvider extends AbstractApiProvider
{
    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function baseUrl(): string
    {
        return 'https://api.1min.ai/api';
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createModel(
        ModelMetadata $modelMetadata,
        ProviderMetadata $providerMetadata
    ): ModelInterface {
        foreach ($modelMetadata->getSupportedCapabilities() as $capability) {
            if ($capability->isTextGeneration()) {
                return new OneMinAiTextGenerationModel($modelMetadata, $providerMetadata);
            }
            if ($capability->isImageGeneration()) {
                return new OneMinAiImageGenerationModel($modelMetadata, $providerMetadata);
            }
            if ($capability->isVideoGeneration()) {
                return new OneMinAiVideoGenerationModel($modelMetadata, $providerMetadata);
            }
        }

        throw new RuntimeException(
            esc_html(sprintf('Unsupported 1min.ai model capabilities for model "%s".', $modelMetadata->getId()))
        );
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createProviderMetadata(): ProviderMetadata
    {
        $args = [
            '1min-ai',
            '1min.ai',
            ProviderTypeEnum::cloud(),
            'https://app.1min.ai/api',
            RequestAuthenticationMethod::apiKey(),
        ];

        // Provider description support was added in AI Client 1.2.0.
        if (version_compare(AiClient::VERSION, '1.2.0', '>=')) {
            $args[] = function_exists('__')
                ? __('Multi-model text and image generation via your 1min.ai plan.', 'ai-provider-for-1min-ai')
                : 'Multi-model text and image generation via your 1min.ai plan.';
        }

        // Provider logoPath support was added in AI Client 1.3.0.
        if (version_compare(AiClient::VERSION, '1.3.0', '>=')) {
            $args[] = dirname(__DIR__, 2) . '/assets/images/1min-ai.png';
        }

        return new ProviderMetadata(...$args);
    }

    /**
     * {@inheritDoc}
     *
     * Availability is a local key-presence check: 1min.ai has no models
     * endpoint and a live probe would spend credits on every check.
     *
     * @since 0.1.0
     */
    protected static function createProviderAvailability(): ProviderAvailabilityInterface
    {
        return new OneMinAiKeyPresenceAvailability();
    }

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface
    {
        return new OneMinAiModelMetadataDirectory();
    }
}
