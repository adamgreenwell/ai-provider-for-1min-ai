=== AI Provider for 1min.ai ===
Contributors: adamgreenwell
Tags: ai, 1min, multi-model, image-generation, video-generation
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds 1min.ai as a provider for the WordPress AI Client, giving every AI-aware plugin access to multiple models through one 1min.ai plan.

== Description ==

This plugin registers **1min.ai** as a provider for the WordPress AI Client (the PHP AI Client bundled with WordPress 7.0, or the "AI" plugin on WordPress 6.9). Once active and configured, any feature built on the AI Client can generate text, images, and video through 1min.ai's multi-model API, billed to your 1min.ai account.

**This is an independent, unofficial integration. It is not affiliated with, endorsed by, or sponsored by 1min.ai.** "1min.ai" is a trademark of its respective owner; it is used here only to describe compatibility.

**Features:**

* Text generation across the models your 1min.ai plan exposes (GPT, Gemini, DeepSeek, Mistral, Llama, and more), including image (vision) input
* Image generation (FLUX, Stable Diffusion XL) and image-to-image refinement (Recraft)
* Video generation (text-to-video, Hailuo) — a capability no other AI Client provider connector offers
* Hardcoded, filterable model catalog (no models endpoint exists upstream)

**Available models vary by 1min.ai plan.** Use the `1min_ai_models` filter to add or remove models for your account.

== External services ==

This plugin connects to the **1min.ai API** (`https://api.1min.ai`), a third-party service, to perform AI text, image, and video generation.

* **What is sent and when:** when a feature using the AI Client invokes 1min.ai, the prompt/conversation text (and, for image or video generation, the media description) you or your site submit is sent to 1min.ai, along with your API key for authentication. Any image you provide as a vision or reference input is uploaded to 1min.ai. For image and video results, the plugin also downloads the generated media from 1min.ai's storage.
* **Why:** to obtain the model's response.
* **Terms & privacy:** see the 1min.ai Terms of Service (https://1min.ai/terms) and Privacy Policy (https://1min.ai/privacy).

You must have a 1min.ai account and API key to use this plugin.

== Installation ==

1. Ensure the WordPress AI Client is available (WordPress 7.0+, or the "AI" plugin on 6.9).
2. Upload this plugin to `/wp-content/plugins/ai-provider-for-1min-ai/` and activate it.
3. Provide your 1min.ai API key as the constant `1MIN_AI_API_KEY` in `wp-config.php`:
   `define( '1MIN_AI_API_KEY', 'your-key-here' );`
   (Defining it as a constant is recommended; an environment variable of the same name also works.)

== Frequently Asked Questions ==

= Where do I get an API key? =

From your 1min.ai account dashboard at https://app.1min.ai/api.

= Why don't I see model X (e.g. Claude)? =

The plugin ships only models confirmed available via the API. Availability depends on your 1min.ai plan — some models (Claude, for example) may not be exposed to API access at all. Add ids your plan supports via the `1min_ai_models` filter.

== Changelog ==

= 0.1.0 =

* Initial release.
* Text generation across the models your 1min.ai plan exposes, with image (vision) input on capable models.
* Image generation (FLUX, Stable Diffusion XL) and image-to-image refinement (Recraft).
* Video generation (text-to-video, Hailuo).
* DB-backed credential via the WordPress Connectors UI, plus constant/environment-variable support.
* Filterable model catalog (`1min_ai_models`).
