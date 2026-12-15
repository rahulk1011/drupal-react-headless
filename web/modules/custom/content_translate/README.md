# Content Translate

Batch-translate Drupal 10/11 **node** and **custom block** content into
other languages configured on your site, using an external translation
API. Ships with **LibreTranslate** (free / self-hostable) support, and
is built so additional providers (Google Cloud Translation, DeepL,
Azure Translator, etc.) can be added later as plugins with no changes
to the admin UI or batch logic.

## Requirements

- Drupal 10 or 11
- Core modules: `content_translation`, `language`, `locale` (declared
  as dependencies, will be enabled automatically)
- At least one additional language configured at
  `/admin/config/regional/language`
- Content types / custom block types you want to translate must have
  translation enabled at `/admin/config/regional/content-language`

## Installation

1. Copy this `content_translate` directory into `modules/custom/`.
2. Enable it: `drush en content_translate -y` (or via Extend UI).
3. Go to **Configuration > Regional and language > Content Translate**
   (`/admin/config/regional/content-translate`) and confirm/enter your
   LibreTranslate API URL and API key (the public instance at
   `https://libretranslate.com/translate` requires an API key for most
   usage; a self-hosted instance typically does not).
4. Go to the **Translate content** tab
   (`/admin/config/regional/content-translate/translate`) to run a
   batch job:
   - Choose **Content (nodes)** or **Custom blocks**.
   - Choose one or more content types / block types.
   - Choose the **source language** (defaults to the site's default
     language) and one or more **target languages** — both are
     populated from the languages configured on your site.
   - Optionally skip items that already have a translation, and
     restrict nodes to published only.
   - Click **Run batch translation**.

## What gets translated

Only text-bearing fields are sent to the translation API:

- Plain text fields (`string`, `string_long`) — e.g. node title
- Formatted text fields (`text`, `text_long`, `text_with_summary`) —
  e.g. body, with HTML markup preserved via LibreTranslate's `html`
  format mode

The following are **never** sent for translation: images, files,
entity reference fields (including taxonomy term references), the
block's admin **label** (`info`), and other structural/machine fields
(`uuid`, `nid`, `vid`, `uid`, `type`, `langcode`, `status`, `created`,
`changed`, etc).

## Permissions

- **Administer content translate** — configure the API provider
- **Translate content via content translate** — run batch translation
  jobs

## Translation providers included

- **LibreTranslate** — free / self-hostable, open source
- **Google Cloud Translation** (v2, API key auth) — free monthly quota, then billed
- **DeepL** (Free or Pro API) — free tier has a monthly character quota
- **Azure AI Translator** — free (F0) tier available

Pick the active provider and enter its credentials under **Configuration
> Regional and language > Content Translate**
(`/admin/config/regional/content-translate`). Only the active
provider's fields are billed/used; the others' settings are simply
stored until you switch to them. Always check each vendor's current
pricing/quota terms before relying on them, as these change over time.

## Adding another translation provider later

1. Create `src/Plugin/ContentTranslateTranslator/YourProvider.php`
   implementing `Drupal\content_translate\TranslatorInterface`
   (easiest: extend `TranslatorPluginBase`), annotated with
   `@ContentTranslateTranslator`.
2. Implement `translate()` to call the new API, and
   `buildConfigurationForm()` to expose its settings (API key, region,
   etc).
3. Clear caches. The new provider automatically appears in the
   **Translation API provider** dropdown on the settings page — no
   other code changes required.

## Notes / limitations

- Translation calls happen synchronously during the batch, one field
  value at a time. For very large content sets on a free/rate-limited
  API tier, expect the batch to take a while — this is expected and
  the batch API will show progress and can be safely left running.
- Failures for an individual field/entity are logged to
  `/admin/reports/dblog` and reported in the batch summary; the batch
  continues rather than aborting.
- This module translates **content values**, not field labels, menus,
  views, or configuration strings — use core's Interface Translation
  (`locale`) for UI strings.

## AI translation agent (Claude or Gemini)

An AI translation agent runs alongside the classic batch, without changing
it. It translates a whole content item per request with context (title,
content type, glossary, style instructions), preserves HTML, links, entity
and media references, tokens and placeholders, only translates what is new,
changed or still untranslated, and saves results **only as unpublished
drafts** after preview.

- Translate: `/admin/config/regional/content-translate/agent`
  (Analyze without AI calls, Queue for background, or Translate now)
- Review: `/admin/config/regional/content-translate/agent/review`
- Settings: `/admin/config/regional/content-translate/agent/settings`

Two AI providers are included: **Anthropic Claude** and **Google Gemini**.
Pick one under *Agent settings > AI provider*. Both use the same prompt,
markup protection and validation, so you can switch at any time.

After updating the code on an existing site, run `drush updb`. Keep API keys
out of configuration (settings.php or environment variables win over the
key field):

| Provider | settings.php key | Environment variable |
|---|---|---|
| Claude | `content_translate_claude_api_key` | `ANTHROPIC_API_KEY` |
| Gemini | `content_translate_gemini_api_key` | `GEMINI_API_KEY` |

```php
// settings.php
$settings['content_translate_claude_api_key'] = getenv('ANTHROPIC_API_KEY');
$settings['content_translate_gemini_api_key'] = getenv('GEMINI_API_KEY');
```

Gemini keys come from Google AI Studio. The default Gemini model is
`gemini-3.8-flash`; `gemini-3.5-flash-lite` is cheaper and `gemini-4-argon`
is Google's flagship. Google changes model IDs often, so check the Gemini
models list if a request fails with an unknown-model error.

To add another LLM provider, extend
`Drupal\content_translate\AI\AiTranslatorPluginBase` and implement
`requestJson()`, the two API key name methods and
`buildConfigurationForm()`.

Background jobs run on cron or with
`drush queue:run content_translate_agent`. Enabling `content_moderation`
is recommended so AI drafts follow the editorial workflow.

See ARCHITECTURE.md for the design, configuration reference and tests.
