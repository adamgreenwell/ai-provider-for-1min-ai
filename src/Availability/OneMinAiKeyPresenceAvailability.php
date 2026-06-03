<?php

declare(strict_types=1);

namespace OneMinAi\Availability;

use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;

/**
 * Availability check based on the presence of the 1min.ai API key.
 *
 * 1min.ai offers no models endpoint, and a text-generation probe would spend
 * credits on every availability check (these run often in admin UIs). So we
 * treat "the key is configured" as "available" and let the first real request
 * surface an invalid key. The key is read the same way the AI Client registry
 * resolves it: the `1MIN_AI_API_KEY` environment variable or PHP constant.
 *
 * @since 0.1.0
 */
class OneMinAiKeyPresenceAvailability implements ProviderAvailabilityInterface
{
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
        if (getenv(self::KEY_NAME) !== false) {
            return true;
        }

        // A constant whose name starts with a digit is legal via define() and
        // only readable through defined()/constant(), which is exactly how the
        // AI Client registry reads it too.
        return defined(self::KEY_NAME);
    }
}
