<?php

declare(strict_types=1);

namespace OneMinAi\Availability;

use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Http\Contracts\WithRequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\Traits\WithRequestAuthenticationTrait;

/**
 * Availability check based on the presence of the 1min.ai API key.
 *
 * 1min.ai offers no models endpoint, and a text-generation probe would spend
 * credits on every availability check (these run often in admin UIs). So we
 * treat "a key is configured" as "available" and let the first real request
 * surface an invalid key.
 *
 * Implementing WithRequestAuthenticationInterface lets the host inject the
 * credential it resolved, so this reflects the same sources the AI Client and
 * the WordPress Connectors UI use — environment variable, PHP constant, or the
 * `connectors_ai_1min_ai_api_key` database option. A direct env/constant check
 * is kept as a fallback for use outside that flow.
 *
 * @since 0.1.0
 */
class OneMinAiKeyPresenceAvailability implements ProviderAvailabilityInterface, WithRequestAuthenticationInterface
{
    use WithRequestAuthenticationTrait;

    /**
     * Name of the environment variable / constant holding the API key.
     */
    private const KEY_NAME = '1MIN_AI_API_KEY';

    /**
     * {@inheritDoc}
     *
     * @since 0.1.0
     */
    public function isConfigured(): bool
    {
        // Prefer the credential the host resolved and injected. This covers the
        // Connectors DB option in addition to an env var or PHP constant.
        try {
            $auth = $this->getRequestAuthentication();
            if ($auth instanceof ApiKeyRequestAuthentication) {
                return $auth->getApiKey() !== '';
            }
        } catch (\Throwable $e) {
            // No authentication injected yet; fall back to direct sources below.
        }

        if (getenv(self::KEY_NAME) !== false) {
            return true;
        }

        // A constant whose name starts with a digit is legal via define() and
        // only readable through defined()/constant() — exactly how the AI Client
        // registry reads it too.
        return defined(self::KEY_NAME);
    }
}
