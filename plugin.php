<?php

/**
 * Plugin Name: AI Provider for 1min.ai
 * Plugin URI: https://github.com/adamgreenwell/ai-provider-for-1min-ai
 * Description: Routes the WordPress AI Client through the 1min.ai multi-model API. Independent, unofficial integration — not affiliated with 1min.ai.
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: ai
 * Version: 0.1.0
 * Author: Adam Greenwell
 * License: GPL-2.0-or-later
 * License URI: https://spdx.org/licenses/GPL-2.0-or-later.html
 * Text Domain: ai-provider-for-1min-ai
 *
 * @package OneMinAi
 */

declare(strict_types=1);

namespace OneMinAi;

use WordPress\AiClient\AiClient;
use OneMinAi\Provider\OneMinAiProvider;

if (!defined('ABSPATH')) {
    return;
}

require_once __DIR__ . '/src/autoload.php';

/**
 * Registers the AI Provider for 1min.ai with the AI Client.
 *
 * Registration is a no-op if the AI Client is unavailable, so a missing or
 * inactive host plugin degrades quietly rather than fataling.
 *
 * @since 0.1.0
 *
 * @return void
 */
function register_provider(): void
{
    if (!class_exists(AiClient::class)) {
        return;
    }

    $registry = AiClient::defaultRegistry();

    if ($registry->hasProvider(OneMinAiProvider::class)) {
        return;
    }

    $registry->registerProvider(OneMinAiProvider::class);
}

add_action('init', __NAMESPACE__ . '\\register_provider', 5);
