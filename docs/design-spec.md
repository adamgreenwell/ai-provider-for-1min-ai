# AI Provider for 1min.ai — Design Spec

**Status:** Draft for review
**Author:** Adam Greenwell (with Claude)
**Date:** 2026-06-03
**Scope (v1):** Text generation + image generation
**Target:** A new WordPress plugin, `ai-provider-for-1min-ai`, that registers 1min.ai as a first-class provider in the WordPress AI Client (php-ai-client) so every AI-aware plugin on the site can route through your 1min.ai lifetime plan.

---

## 1. Goal & motivation

You hold a lifetime subscription to [1min.ai](https://1min.ai/), a multi-model gateway, but its web/native apps don't fit your workflow. It does expose an [HTTP API](https://docs.1min.ai/docs/api/intro). This site already runs the **AI Building Blocks** stack — the `ai` plugin bundling **php-ai-client `1.3.1`** (located at `wp-includes/php-ai-client`), plus official provider plugins for OpenAI, Anthropic, and Google.

Those provider plugins are thin shims that call `AiClient::defaultRegistry()->registerProvider(SomeProvider::class)`. A 1min.ai shim slots into the same extension point. **One integration → every AI Client consumer** (the `ai` admin UI, Rank Math AI, anything using `AiClient`) gains 1min.ai as a selectable provider, billed against credits you've already paid for.

---

## 2. The core constraint: 1min.ai is *not* OpenAI-compatible at the wire level

The OpenAI provider leans on two base classes — `AbstractOpenAiCompatibleModelMetadataDirectory` (auto-discovers models via `GET /v1/models`) and an OpenAI-shaped request/response. **1min.ai offers neither.** This is the single fact that shapes the whole design.

| Concern | OpenAI provider | 1min.ai reality | Consequence for us |
|---|---|---|---|
| **Model list** | `GET /v1/models` auto-discovered | No models endpoint exists | Ship a **hardcoded curated catalog** |
| **Request body** | `messages[]` with structured roles | `{ type, model, promptObject: { prompt } }` — conversation **flattened to one string** | Custom message→string serializer |
| **Response** | `output[].content[].text` | `aiRecord.aiRecordDetail.resultObject[...]` | Custom response parser |
| **Auth** | `Authorization: Bearer <key>` | **`API-KEY: <key>` header** — Bearer returns 401 | ❌ Built-in DTO sends Bearer → **custom header needed** (§3.4) |
| **Availability** | "can I list models?" | No models endpoint | Use key-presence check (preferred) or a 1-token probe |
| **Tools / functions / web search / JSON schema** | Native | Not expressible through a flat prompt string | **Advertise as unsupported** in v1 |

**Bottom line:** we keep the provider *shell* pattern (`AbstractApiProvider` + the four factory methods + `init` registration), but write the model classes and metadata directory from scratch against 1min's feature-style API. Estimated ~5 PHP files.

---

## 3. Wire format (what we send / receive)

> ✅ **Confirmed 2026-06-03** via live smoke test against the production API. PII-redacted response fixtures are in [`docs/1min-api-fixtures/`](1min-api-fixtures/) (`chat-response.json`, `image-response.json`). The values below are verified, not assumptions.

### 3.1 Base URL

```
https://api.1min.ai/api
```

So `OneMinAiProvider::url('features')` → `https://api.1min.ai/api/features`.

### 3.2 Chat / text generation

**Endpoint:** `POST https://api.1min.ai/api/chat-with-ai` (optional `?isStreaming=true` for SSE).

**Request body:**
```jsonc
{
  "type": "UNIFY_CHAT_WITH_AI",
  "model": "gpt-4o-mini",
  "promptObject": {
    "prompt": "System: You are helpful.\n\nUser: Hello\n\nAssistant: Hi!\n\nUser: ..."
  }
}
```

> `POST /api/features` with `type:"CHAT_WITH_AI"` is **rejected** ("Unsupported feature type") — chat lives on the dedicated `/api/chat-with-ai` endpoint; `/api/features` is for non-chat features like image generation (§3.3).

Key implication: **there is no `messages[]`**. We flatten the AI Client's `list<Message>` into a single `prompt` string (see §5.2 for the serializer). System instruction is prepended.

**Response** (fixture `chat-response.json`): assistant text is at
```
aiRecord.aiRecordDetail.resultObject   // a LIST of strings; take [0]
```
Also: `aiRecord.uuid` (→ result id), `aiRecord.status` (`"SUCCESS"`), and **`aiRecord.metadata`** with real token counts `inputToken` / `outputToken` / `totalToken` (→ `TokenUsage`) plus 1min credit units (`credit`, `inputCredit`, `outputCredit`). `aiRecordDetail` also echoes `promptObject` and carries a raw `responseObject`.

**Streaming:** `?isStreaming=true` returns SSE. **Out of scope for v1** — the AI Client text path is synchronous, matching the OpenAI provider's non-streaming Responses call.

### 3.3 Image generation

**Endpoint:** `POST https://api.1min.ai/api/features?isStreaming=false`

```jsonc
{
  "type": "IMAGE_GENERATOR",
  "model": "black-forest-labs/flux-schnell",   // provider-namespaced id (see §6)
  "promptObject": {
    "prompt": "A golf green at sunrise, photorealistic",
    "n": 1,
    "size": "1024x1024"
  }
}
```

**Confirmed behaviour:**
- Model ids are **provider-namespaced** (e.g. `black-forest-labs/flux-schnell`), not bare. Bare `dall-e-3` / `dall-e-2` / `flux-schnell` / `sdxl` returned `UNSUPPORTED_MODEL` on this plan; `black-forest-labs/flux-schnell` succeeded.
- Each image model has its **own required params**, enforced by a structured `MISSING_REQUIRED_FIELDS` error naming the missing field (`dall-e-3` → `quality`; `stable-diffusion-xl-1024-v1-0` → `samples`; `midjourney` → `mode`). The catalog encodes these per model.
- **Response** (fixture `image-response.json`): `aiRecord.aiRecordDetail.resultObject` is a list of relative asset keys (`images/…`), and **`aiRecord.temporaryUrl`** is the matching ready-to-use **pre-signed S3 URL** (`https://s3.us-east-1.amazonaws.com/asset.1min.ai/<key>?X-Amz-…`). Verified: **GET works** (returns the image — actually a **WebP**, regardless of the `.undefined` suffix); **HEAD → 403** (signature is GET-scoped, so don't HEAD-probe it); the unsigned bucket URL is private (403); the URL **expires in 7 days** (`X-Amz-Expires=604800`). Image responses carry no token `metadata`.

### 3.4 Auth — `API-KEY` header (NOT Bearer)

⚠️ **Design change from the original draft.** 1min authenticates via an **`API-KEY: <key>`** header. `Authorization: Bearer <key>` returns **401 "Missing API Key"**. The library's `ApiKeyRequestAuthentication::authenticateRequest()` adds `Authorization: Bearer …`, so it **cannot be used directly**.

**Approach:** keep `RequestAuthenticationMethod::apiKey()` as the provider's auth method (that's what makes the registry resolve `1MIN_AI_API_KEY` into an `ApiKeyRequestAuthentication`), but in each model's request builder set the header ourselves instead of calling `authenticateRequest()`:
```php
$auth = $this->getRequestAuthentication();
$key  = $auth instanceof ApiKeyRequestAuthentication ? $auth->getApiKey() : '';
$request = $request->withHeader('API-KEY', $key);   // NOT Authorization: Bearer
```
`ApiKeyRequestAuthentication` exposes a public `getApiKey()`, so no reflection is needed. (Alternative: a custom `RequestAuthenticationInterface` with the same `apiKey` schema — more plumbing, same result; deferred.)

---

## 4. Naming convention & the provider id

This plugin uses **`1min` / `1MIN` literally everywhere a string is allowed**, and the letter-leading prefix **`OneMinAi`** for PHP identifiers (which cannot start with a digit — a hard PHP grammar rule, not a style choice).

| Surface | Value | Notes |
|---|---|---|
| Provider id (string) | `1min-ai` | drives the env-var name below |
| API key env var / constant | `1MIN_AI_API_KEY` | derived automatically from the id |
| Display name | `1min.ai` | |
| Plugin slug / text domain | `ai-provider-for-1min-ai` | |
| Filter hook | `1min_ai_models` | string, leading digit fine |
| PHP namespace | `OneMinAi` | digit-leading namespaces are illegal |
| PHP classes | `OneMinAiProvider`, `OneMinAiTextGenerationModel`, … | |
| PHP functions | namespaced (`OneMinAi\register_provider`) | mirrors the OpenAI shim |

**How the key name is derived.** The library's `ProviderRegistry::getEnvVarName()` uppercases the provider id, converts `-`/camelCase to `_`, and appends the auth field (`apiKey` → `API_KEY`). With id `1min-ai` this yields **`1MIN_AI_API_KEY`** — exactly what we want, no custom code.

**Supplying the key:**
- PHP constant in `wp-config.php`: `define('1MIN_AI_API_KEY', '...');` — **recommended**, or
- environment variable `1MIN_AI_API_KEY`.

> Two harmless caveats of a digit-leading name: (1) the constant can only be *read* via `constant('1MIN_AI_API_KEY')`, never as a bare token — but the library accesses it only dynamically (`defined()`/`constant()`/`getenv()`), so this is invisible to us; (2) some shells reject `export 1MIN_AI_API_KEY=…` (non-standard POSIX), which is why the `wp-config.php` `define()` route is preferred.

(The `ai` plugin's admin UI may also offer to store/enter keys per provider; if so it'll appear there automatically once registered. To confirm during build.)

---

## 5. File-by-file design

```
wp-content/plugins/ai-provider-for-1min-ai/
├── plugin.php                                   # header + init registration
├── readme.txt                                   # WP.org-style readme
├── LICENSE                                       # GPL-2.0-or-later
├── assets/images/1min-ai.svg                    # provider logo (metadata, AiClient >= 1.3.0)
└── src/
    ├── autoload.php                             # PSR-4-ish autoloader (mirror OpenAI plugin)
    ├── Provider/OneMinAiProvider.php            # the 4 factory methods + baseUrl + availability
    ├── Models/OneMinAiTextGenerationModel.php     # messages → prompt string; parse resultObject
    ├── Models/OneMinAiImageGenerationModel.php    # type: IMAGE_GENERATOR; parse image URLs
    ├── Metadata/OneMinAiModelMetadataDirectory.php# hardcoded catalog (no /models endpoint)
    └── Availability/OneMinAiKeyPresenceAvailability.php  # cheap "is key set?" check
```

### 5.1 `plugin.php` (mirror of OpenAI shim)
```php
function register_provider(): void {
    if (!class_exists(AiClient::class)) return;
    $registry = AiClient::defaultRegistry();
    if ($registry->hasProvider(OneMinAiProvider::class)) return;
    $registry->registerProvider(OneMinAiProvider::class);
}
add_action('init', __NAMESPACE__ . '\\register_provider', 5);
```
Header: `Requires at least: 6.9`, `Requires PHP: 7.4`, declares dependency on the `ai` plugin / php-ai-client in the readme.

### 5.2 `OneMinAiProvider.php`
Extends `AbstractApiProvider`. Implements:
- `baseUrl()` → `'https://api.1min.ai/api'`
- `createProviderMetadata()` → `ProviderMetadata('1min-ai', '1min.ai', ProviderTypeEnum::cloud(), 'https://app.1min.ai/...api-keys', RequestAuthenticationMethod::apiKey(), 'Multi-model access (GPT, Claude, Gemini, …) via your 1min.ai plan.', <logo path>)`. (Description + logo args are gated on `AiClient::VERSION >= 1.2.0 / 1.3.0`; we're on 1.3.1, so include both — but keep the version guards for portability, matching the OpenAI plugin.)
- `createModel()` → dispatch on capability: `isTextGeneration()` → `OneMinAiTextGenerationModel`; `isImageGeneration()` → `OneMinAiImageGenerationModel`.
- `createModelMetadataDirectory()` → `new OneMinAiModelMetadataDirectory()`
- `createProviderAvailability()` → `new OneMinAiKeyPresenceAvailability()` (see §5.5)

### 5.3 `OneMinAiTextGenerationModel.php`
Extends `AbstractApiBasedModel implements TextGenerationModelInterface`. Core method `generateTextResult(array $prompt): GenerativeAiResult`:
1. **Serialize** `list<Message>` → prompt string. Roles map to labeled blocks (`System:` / `User:` / `Assistant:`); system instruction from `getConfig()->getSystemInstruction()` is prepended. Text parts concatenated; image parts (if model is vision-capable) pushed into `promptObject.imageList` — otherwise ignored with no error.
2. **Build** body `{ type, model: metadata()->getId(), promptObject: { prompt } }`.
3. **POST** to `OneMinAiProvider::url('chat-with-ai')`, `Content-Type: application/json`, then set the **`API-KEY`** header from the resolved auth's `getApiKey()` (§3.4) — **not** `authenticateRequest()` (which sends Bearer → 401).
4. **Send** via `getHttpTransporter()`, `ResponseUtil::throwIfNotSuccessful()`.
5. **Parse** `aiRecord.aiRecordDetail.resultObject` (a **list**; take `[0]`) → text. Wrap in a single `Candidate(Message(model, [MessagePart(text)]), FinishReasonEnum::stop())`.
6. **Token usage:** read `aiRecord.metadata` → `new TokenUsage(inputToken, outputToken, totalToken)` (present for chat; fall back to `0,0,0` if absent).

Honor `getConfig()` options where 1min supports them (`maxTokens`, `temperature` if accepted in `promptObject`; otherwise drop silently). `customOptions` merged into `promptObject` for power users.

### 5.4 `OneMinAiImageGenerationModel.php`
Extends `AbstractApiBasedModel implements ImageGenerationModelInterface`. POSTs to `url('features')` with `{ type: 'IMAGE_GENERATOR', model, promptObject: { prompt, n: candidateCount, size, …per-model required params } }`. `size` derived from config orientation/aspect ratio (square→`1024x1024`). Per-model required fields (`quality`/`samples`/`mode`/…) come from the catalog entry (§6). Auth via the `API-KEY` header (§3.4). For the result, take **`aiRecord.temporaryUrl`** (pre-signed S3 **GET** URL), **download the bytes inside the model**, sniff the real MIME (WebP/PNG/JPEG — don't trust the `.undefined` suffix), and return an **inline** image file part → `Candidate`s. Inline sidesteps the 7-day expiry and the HEAD-403 quirk; fall back to a remote-URL part only if the download fails. (For `n>1`, verify whether `temporaryUrl` becomes a list — our probe used `n=1`.)

### 5.5 `OneMinAiKeyPresenceAvailability.php`
Implements `ProviderAvailabilityInterface::isConfigured()`. Returns `getenv('1MIN_AI_API_KEY') !== false || defined('1MIN_AI_API_KEY')`.

> **Why not `GenerateTextApiBasedProviderAvailability`?** That library helper works (a `max_tokens:1` probe), and it actually proves the key is *valid*, not just *present*. But on 1min's credit model every probe spends credits, and availability is checked often by UIs. **Recommendation: key-presence for v1** (free, offline-safe). Easy to swap to the probe later if you'd rather validate keys. — *decision point, see §8.*

### 5.6 `OneMinAiModelMetadataDirectory.php`
Extends `AbstractApiBasedModelMetadataDirectory` and implements the one abstract method `sendListModelsRequest(): array<string, ModelMetadata>` by returning a **hardcoded map** — no HTTP call. The base class caches it 24h and provides `listModelMetadata()/hasModelMetadata()/getModelMetadata()` for free.

Each entry is a `ModelMetadata(id, displayName, capabilities[], supportedOptions[])`:
- **Text models:** `CapabilityEnum::textGeneration()` + `chatHistory()`; options limited to what the flat-prompt format honors (`systemInstruction`, `maxTokens`, `temperature`, `customOptions`, `inputModalities: [[text]]` or `[[text],[text,image]]` for vision models, `outputModalities: [[text]]`). **No** `functionDeclarations` / `webSearch` / `outputSchema`.
- **Image models:** `CapabilityEnum::imageGeneration()`; `inputModalities: [[text]]`, `outputModalities: [[image]]`, `candidateCount`, `outputMediaAspectRatio`.

---

## 6. Model catalog (enumerated live on this account, 2026-06-03)

No `/models` endpoint (404) → hardcoded catalog. Availability is plan-gated server-side. I probed ~65 candidate ids against the live account. **Headline finding: this lifetime plan's *API* exposes a SUBSET of 1min's roster — there is NO Claude (every `claude-*` id, every generation, returns `UNSUPPORTED_MODEL`), and Gemini only in the 2.5 series.** This is account-specific; another plan may differ — which is exactly why the `1min_ai_models` filter (below) matters for a distributed plugin.

**Chat — confirmed available (19):**
- **OpenAI:** `gpt-5`, `gpt-5-mini`, `gpt-5-nano`, `gpt-4.1`, `gpt-4.1-mini`, `gpt-4.1-nano`, `gpt-4o`, `gpt-4o-mini`, `gpt-4-turbo`, `gpt-3.5-turbo`, `o3-mini`, `o4-mini`
- **DeepSeek:** `deepseek-chat`, `deepseek-reasoner`
- **Mistral:** `mistral-large-latest`, `mistral-small-latest`
- **Meta:** `meta/meta-llama-3-70b-instruct`
- **Google:** `gemini-2.5-pro`, `gemini-2.5-flash`

**Vision-capable** (accept image input): `gpt-4o`, `gpt-4o-mini`, `gpt-4-turbo` (per relay; GPT-4.1/5 may also — verify if wiring vision).

**Confirmed NOT available** (exclude): all `claude-*`; `gpt-4`, `o1`/`o1-mini`/`o1-preview`, `chatgpt-4o-latest`; `gemini-1.x` / `gemini-2.0*` / `gemini-pro`; bare `mistral-nemo`/`open-mistral-7b`/`open-mixtral-8x22b`; Cohere `command*`; `grok-*`; `meta/llama-2-70b-chat`, `meta/meta-llama-3.1-405b-instruct`. **DALL·E is not in 1min's image set at all.**

**Image — confirmed available (2):**
- `black-forest-labs/flux-schnell` — params `prompt`,`n`,`size`; output **WebP**.
- `stable-diffusion-xl-1024-v1-0` — params `prompt`,`n`,`size`,**`samples`**; output **PNG**.

**Image — candidates to verify** (from the relay list; confirming requires a real generation): `stable-image`, `stable-diffusion-v1-6`, `clipdrop`, `midjourney`, `midjourney_6_1`, Leonardo UUID ids. (`esrgan-v1-x2plus` is an upscaler, not text-to-image.)

**Confirmed API mechanics:**
- Unknown id → immediate `UNSUPPORTED_MODEL`; known id with missing params → `MISSING_REQUIRED_FIELDS` (names the field); complete + enabled → `SUCCESS`. Note `MISSING_REQUIRED_FIELDS` is *not* an availability guarantee (a known-but-disabled model can reach it), so the catalog ships only ids that returned `SUCCESS`.
- Output filename extension varies by model (`.undefined`/WebP for flux, `.png` for sdxl) → **sniff MIME from bytes**, never trust the extension.

Each catalog entry carries: id, display name, capabilities, supported options, and (image) its required-param set. Expose a **`1min_ai_models`** filter so site owners on other plans can add/trim ids without editing the plugin.

---

## 7. Test / verification plan

1. **Smoke test (pre-code):** `curl` the chat + image endpoints with your key to lock `type` strings, endpoint paths, and response JSON shape. Capture real payloads into `docs/` as fixtures.
2. **Unit-ish:** serializer (messages→prompt) and response parser tested against captured fixtures, no network.
3. **Integration:** activate plugin → confirm `1min-ai` appears in `AiClient::defaultRegistry()` and in the `ai` plugin's provider UI; run a real text generation and a real image generation end-to-end.
4. **Regression:** confirm a tool-using consumer that asks for function calling degrades gracefully (capability advertised as unsupported, not a hard error).
5. **Credit sanity:** verify availability checks don't spend credits (key-presence path).

---

## 8. Open decisions to settle before/while building

1. **Availability strategy** — key-presence (free, recommended) vs. validating 1-token probe (spends credits, proves validity). *Lean: key-presence.*
2. ~~**Chat endpoint/type**~~ — **RESOLVED (smoke test):** `POST /api/chat-with-ai`, `type:"UNIFY_CHAT_WITH_AI"`.
3. ~~**Image asset base URL**~~ — **RESOLVED (smoke test):** use `aiRecord.temporaryUrl` (pre-signed S3 GET URL, 7-day expiry, WebP bytes); download inline in the model.
4. ~~**Vision input**~~ — **DONE:** image inputs upload to `POST /api/assets` (multipart) → `fileContent.path` → `promptObject.attachments.images`. Verified in WP with gpt-4o-mini.
5. **Model catalog source** — hardcode curated list (proposed) vs. expose a filter (`apply_filters('1min_ai_models', …)`) so you can edit without touching code. *Lean: hardcode + filter hook.*
6. ~~**Full catalog enumeration**~~ — **RESOLVED (smoke test):** 19 chat + 2 image ids confirmed; no Claude on this account (§6).
7. **Distribution** — **Decided:** this is a *public, reusable product*, not an internal plugin. Genesis is in the Athletic Turf repo, but it's built extraction-clean from day one for use across multiple sites, with the intent to **submit to the WordPress.org plugin directory** (and open-source it if that's declined). See §9 for what that requires.

---

## 9. Distribution & WordPress.org readiness

**Intent:** reuse across multiple sites → submit to the **WordPress.org plugin directory** → open-source publicly if the submission is declined. Development starts inside the Athletic Turf repo (`wp-content/plugins/ai-provider-for-1min-ai/`) but the package is kept **extraction-clean from day one**: no Athletic Turf coupling, its own `LICENSE`, `readme.txt`, `composer.json`, and coding-standards config, so it can be lifted into its own repo unchanged.

### 9.1 Naming & trademark (the main submission risk)
WordPress.org rule: a slug **cannot begin** with a trademarked term, and the display name can't lead with it — but **"[Function] for [Trademark]"** is the explicitly accepted pattern. The slug is auto-generated from the display name on submission.

- **Display name:** `AI Provider for 1min.ai` → **slug:** `ai-provider-for-1min-ai`. "1min" is never the first term. ✅ Same pattern as the official `ai-provider-for-openai`.
- **Mitigate residual risk:** (a) be ready for the review team to ask for permission — ideally get brief **written permission from 1min.ai** to use the name in a compatibility sense; (b) avoid implying endorsement — readme should state it's an **independent/unofficial** integration not affiliated with 1min.ai; (c) don't use 1min.ai logos in a way that implies official status (a plain provider icon is fine).

### 9.2 External-service disclosure (required)
The plugin sends user prompts/content to a third-party API (`api.1min.ai`). WordPress.org **requires** the `readme.txt` to disclose this: what data is sent, when, to whom, with links to 1min.ai's **Terms** and **Privacy Policy**. Non-negotiable for approval.

### 9.3 Dependency on the AI Client host
The plugin is useless without the php-ai-client. Declare it:
- `Requires Plugins: ai` header (WP 6.5+) so WP enforces the `ai` plugin is active. *(Confirm the host plugin's actual slug on .org during build — it may be the official `ai` plugin or the bundled WP 7.0 client.)*
- `Requires at least: 6.9`, `Requires PHP: 7.4`, and a readme note that WP 7.0 bundles the client while 6.9 needs the `ai` plugin / `wordpress/php-ai-client`.
- Guard every entry point with `if (!class_exists(AiClient::class)) return;` (already in §5.1) so a missing client degrades quietly, never fatals.

### 9.4 Code & repo hygiene for .org
- **GPL-2.0-or-later** throughout (already specified).
- **i18n:** text domain `ai-provider-for-1min-ai`; every user-facing string wrapped in `__()`/`esc_html__()`; rely on .org language packs (no need to ship `.mo` files).
- **WordPress Coding Standards:** ship `phpcs.xml.dist` + WPCS and pass it (the official provider plugins do). PHP 7.4 compatible.
- **Security:** sanitize/escape/nonce any admin UI; never log the API key; no `eval`; validate all API responses before use.
- **Tests:** PHPUnit suite (serializer + response parser against captured fixtures), mirroring the official providers' structure.
- **.org assets:** `assets/icon-256x256.png` and `assets/banner-772x250.png` live in the SVN `assets/` dir (separate from the plugin's runtime assets), plus `Stable tag`, `Tested up to`, and changelog in `readme.txt`.
- **Vendor namespace:** `OneMinAi` as the root namespace is unique enough to avoid collisions on a shared host; keep it (no `WordPress\` namespace — that's reserved for official team plugins and would (rightly) be rejected).

### 9.5 Multi-site reuse
"Multiple sites" here means several independent installs (not necessarily WP multisite). Requirements that follow: zero hardcoded site specifics, key via `1MIN_AI_API_KEY` constant/env **or** the AI Client's own per-provider key UI (confirm during build), and the `1min_ai_models` filter so each site can tune its catalog without editing the plugin.

---

## 10. Why this is the right shape

- **Leverage:** one provider lights up every AI Client consumer on the site.
- **Honesty:** advertising only the capabilities the flat-prompt API can actually deliver prevents silent breakage in tool-using plugins.
- **Low blast radius:** a self-contained plugin; deactivating it cleanly removes 1min.ai with zero effect on the OpenAI/Anthropic/Google providers.
- **Forward path:** streaming, TTS, and tool-emulation can be added later without reworking the shell.
