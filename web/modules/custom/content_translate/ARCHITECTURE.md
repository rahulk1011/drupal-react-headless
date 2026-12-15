# Content Translate: AI Translation Agent

This document covers the analysis of the existing module, the design of the
AI translation agent, the module structure, services, implementation steps,
configuration and testing. The agent is purely additive: the existing
"Settings" and "Translate content" pages, the four classic providers and the
classic batch behave exactly as before.

## 1. Analysis of the existing module

The module is a clean, plugin-based design. `TranslatorPluginManager`
discovers `@ContentTranslateTranslator` plugins; `TranslatorPluginBase`
injects Guzzle and config; `ContentTranslatorService::translateEntity()`
loops over fields returned by `TranslatableFieldHelper` and calls the active
provider one string at a time; `TranslateBatchForm` collects nodes/blocks and
runs `ContentTranslateBatch::processEntity()` through the Batch API. Provider
settings live in `content_translate.settings:translators.<plugin_id>` with a
dynamic schema type, so new providers only need a schema entry.

Reused as-is: the plugin type and manager, `TranslatorInterface`,
`TranslatorPluginBase`, `TranslationApiException`, the provider settings
storage and schema pattern, `TranslatableFieldHelper::getBundles()`, both
permissions, and the batch pattern.

Findings in the classic path (left unchanged to avoid behaviour changes;
fixed inside the agent path, and recommended as follow-up patches):

| # | Finding | Impact | Agent behaviour |
|---|---------|--------|-----------------|
| 1 | `addTranslation($lang, $entity->toArray())` copies every translatable value from the source, including `status`, author, created date and `path` | New translations of published nodes are **published immediately**; the source alias may be reused for the translation | Seeds only translatable content fields; always unpublished; sets translation source, author and created time through content_translation metadata |
| 2 | Existing translations are overwritten in place, no new revision | Live translated content (including human edits) is replaced without history | New revision; pending revision when a published translation exists; content moderation draft state when moderated |
| 3 | If the node has no version in the chosen source language, the default-language text is sent but labelled as the chosen source | Wrong-language requests, poor output | Item is skipped with a clear message; "auto" uses the original language |
| 4 | On API failure the source text is saved into the translation | Translations silently contain untranslated copies, and "skip existing" then never fixes them | Nothing is saved on failure; copies of the source are detected and retranslated |
| 5 | "Skip existing" is all-or-nothing; no change detection | Either nothing is updated or everything is retranslated (cost) | Per-segment hashes: only new, changed, empty or untranslated segments are sent |
| 6 | One API call per field value, no document context | Inconsistent terminology across title/body/summary; slow | One request per content item (chunked), with title, content type, glossary and style |
| 7 | HTML sent raw to providers | `href`, `data-entity-uuid`, `<drupal-media>`, tokens and placeholders can be altered | Protected by markers and verified before saving |
| 8 | Synchronous Batch API only | Browser must stay open; rate limits hit the request | Queue API worker on cron/drush with rate-limit back-off; batch kept for "Translate now" |
| 9 | API keys stored in plain config and shown in text fields | Keys end up in config exports/Git | Claude key read from settings.php or env first; password field; requirements warning |
| 10 | Multi-value `string` fields: only delta 0 is translated | Data loss on multi-value plain text fields | Every delta handled |

## 2. Architecture

```
            Admin UI                                  Background
 ┌──────────────────────────────┐            ┌──────────────────────────┐
 │ AgentTranslateForm           │  queue     │ AgentTranslationWorker   │
 │  Analyze | Queue | Translate ├───────────►│ (QueueWorker, cron/drush)│
 │ AgentReviewController (list) │  batch     │ AgentBatch (Translate now)│
 │ AgentReviewItemForm (preview,│◄─────┐     └────────────┬─────────────┘
 │  save draft/retranslate)     │      │                  │
 │ AgentSettingsForm            │      │   processItem()  ▼
 └──────────────┬───────────────┘      │     ┌──────────────────────────┐
                │ saveDraft()          └─────┤ TranslationAgent         │
                └───────────────────────────►│ (orchestrator)           │
                                             └──┬────┬────┬────┬────┬───┘
     ┌───────────────────┬──────────────────────┘    │    │    │    │
     ▼                   ▼                 ▼         ▼    ▼    ▼    ▼
 LanguageDetection  SegmentExtractor  ContentPreserver  Validator  ItemStorage
 (source language,  (fields ⇄         (protect/restore  (markers,  (DB table:
  AI verification)   segments)         markup, refs)     HTML)      preview,
     │                                                              history)
     ▼                                     ▼
 AgentProviderResolver ──► TranslatorPluginManager (existing)
                           ├── AiTranslatorPluginBase (shared LLM prompt, schema, keys, retries)
                           │    ├── ClaudeTranslator (Anthropic Messages API)
                           │    └── GeminiTranslator (Google Gemini generateContent)
                           ├── DeepL / Google / Azure / LibreTranslate (existing)
                           └── any future plugin
                                           │
                    DraftTranslationWriter ◄┘ (Entity Translation API,
                    content_translation metadata, revisions,
                    optional content_moderation; never publishes)
```

Job lifecycle for one entity and target language:

```
queued ─► processing ─► ready ──(Save as draft)──► saved
                │          │ └──(Discard)──► discarded
                │          └──(Retranslate)──► processing
                ├─► skipped  (up to date, no source version, language mismatch)
                └─► failed   (API error, or validation still failing after repair)
```

Key design decisions:

- **Provider abstraction.** "Configurable AI providers" builds on the
  existing plugin type. Two optional interfaces add capabilities without
  touching existing plugins: `ContextAwareTranslatorInterface`
  (`translateSegments()` for whole-document requests) and
  `LanguageDetectorInterface`. Classic providers still work with the agent,
  one string at a time, and still benefit from protection and validation.
  The agent's provider is a separate setting from the classic batch's
  `active_translator`. LLM providers extend `AiTranslatorPluginBase`, which
  holds the translation prompt, the response schema, language detection,
  API key resolution and retry helpers; each vendor plugin only implements
  the HTTP call (`requestJson()`) and its settings form. Claude and Gemini
  ship with the module.
- **Segments.** A segment is one translatable property of one field item:
  `body|0|value`, `body|0|summary`, `field_link|2|title`,
  `field_image|0|alt`. Non-text properties (format, uri, target_id, width)
  are always copied from the source item, which is how entity references,
  media and links survive.
- **Protection.** `ContentPreserver` swaps every non-translatable value for
  a marker such as `⟦CT:4⟧`: non-translatable attribute values (href, src,
  data-entity-*, class...), `<code>/<pre>/<script>` content, comments, URLs,
  e-mail addresses, Drupal tokens, Twig, `{placeholders}` and
  `@/%/:` placeholders. Human-readable attributes (alt, title, aria-label,
  data-caption) stay translatable.
- **Validation.** `TranslationValidator` rejects output where any marker is
  missing, duplicated or invented, where the HTML tag inventory changed, or
  where markup appeared in plain text. Rejected segments go back to the
  provider with the error list (repair pass). Output that still fails is
  never written.
- **No unnecessary retranslation.** Each saved job stores a SHA-256 of every
  source segment. Next time, a segment is retranslated only if it is new,
  empty in the target, its source hash changed, or it is an unchanged copy
  of the source. Segments whose source did not change keep the current
  target value, including human edits made after the draft was saved.
- **Never publish.** All writes go through `DraftTranslationWriter`, which
  only produces unpublished translations, pending revisions or moderation
  drafts, validates the entity (including workflow transition rules) and
  refuses stale previews whose source changed since translation.

## 3. Module structure

```
content_translate/
├── ARCHITECTURE.md                         (new)
├── README.md                               (extended)
├── content_translate.info.yml              (+ configure route)
├── content_translate.install               (+ hook_schema, updates 10001-10003, AI key requirement)
├── content_translate.module                (+ help, "AI translate" operation, cleanup hooks)
├── content_translate.links.menu.yml        (+ agent link)
├── content_translate.links.task.yml        (+ agent tab and sub-tabs)
├── content_translate.permissions.yml       (unchanged, reused)
├── content_translate.routing.yml           (+ 4 routes)
├── content_translate.services.yml          (+ 9 services)
├── config/
│   ├── install/content_translate.settings.yml        (+ claude defaults)
│   ├── install/content_translate.agent_settings.yml  (new)
│   └── schema/content_translate.schema.yml           (+ claude, agent_settings)
├── src/
│   ├── AI/AiTranslatorPluginBase.php                 (new, shared by LLM providers)
│   ├── AI/ContextAwareTranslatorInterface.php        (new)
│   ├── AI/LanguageDetectorInterface.php              (new)
│   ├── Agent/AgentProviderResolver.php               (new)
│   ├── Agent/ContentPreserver.php                    (new)
│   ├── Agent/DraftTranslationWriter.php              (new)
│   ├── Agent/LanguageDetectionService.php            (new)
│   ├── Agent/ProtectedText.php                       (new)
│   ├── Agent/SegmentExtractor.php                    (new)
│   ├── Agent/TranslationAgent.php                    (new)
│   ├── Agent/TranslationItemStorage.php              (new)
│   ├── Agent/TranslationValidator.php                (new)
│   ├── Batch/AgentBatch.php                          (new)
│   ├── Batch/ContentTranslateBatch.php               (unchanged)
│   ├── Controller/AgentReviewController.php          (new)
│   ├── Form/AgentReviewItemForm.php                  (new)
│   ├── Form/AgentSettingsForm.php                    (new)
│   ├── Form/AgentTranslateForm.php                   (new)
│   ├── Form/SettingsForm.php                         (keeps stored secrets on blank password)
│   ├── Form/TranslateBatchForm.php                   (unchanged)
│   ├── Plugin/ContentTranslateTranslator/ClaudeTranslator.php (new)
│   ├── Plugin/ContentTranslateTranslator/GeminiTranslator.php (new)
│   ├── Plugin/ContentTranslateTranslator/*.php       (unchanged)
│   ├── Plugin/QueueWorker/AgentTranslationWorker.php (new)
│   ├── RateLimitException.php                        (new, extends TranslationApiException)
│   ├── SecretAwareTranslatorInterface.php            (new)
│   ├── TranslatableFieldHelper.php                   (+ getAgentFieldMap())
│   └── ContentTranslatorService.php, Translator*.php (unchanged)
└── tests/
    ├── modules/content_translate_test/               (fake AI provider)
    └── src/
        ├── Kernel/TranslationAgentTest.php
        ├── Unit/Agent/{ContentPreserverTest,TranslationValidatorTest}.php
        └── Unit/Plugin/GeminiTranslatorTest.php
```

## 4. Services

| Service ID | Class | Responsibility |
|---|---|---|
| `content_translate.agent` | `Agent\TranslationAgent` | Orchestrates analyze → translate → validate → store → save draft |
| `content_translate.agent.provider_resolver` | `Agent\AgentProviderResolver` | Picks the agent's provider plugin, capability checks, secret merging |
| `content_translate.agent.language_detector` | `Agent\LanguageDetectionService` | Resolves the source language; optional AI verification |
| `content_translate.agent.segment_extractor` | `Agent\SegmentExtractor` | Entity fields ⇄ segments |
| `content_translate.agent.preserver` | `Agent\ContentPreserver` | Protect/restore markup, references, URLs, tokens |
| `content_translate.agent.validator` | `Agent\TranslationValidator` | Integrity checks on provider output |
| `content_translate.agent.item_storage` | `Agent\TranslationItemStorage` | Job table: preview data, history hashes, status |
| `content_translate.agent.draft_writer` | `Agent\DraftTranslationWriter` | Entity Translation API writes, revisions, moderation, metadata |
| `logger.channel.content_translate` | core logger channel | Logging |
| `plugin.manager.content_translate_translator` | existing | Provider discovery (reused) |
| `content_translate.field_helper` | existing | Bundles and field discovery (reused, extended) |

Core services used: `entity_type.manager`, `language_manager`,
`content_translation.manager`, `queue`, `account_switcher`, `database`,
`config.factory`, `http_client`, and optionally
`content_moderation.moderation_information`.

## 5. Implementation steps

1. Deploy the code and run `drush updb` (creates the
   `content_translate_agent_item` table and installs
   `content_translate.agent_settings` and Claude defaults on existing sites),
   then `drush cr`.
2. Put the API key outside configuration, in `settings.php`:
   `$settings['content_translate_claude_api_key'] = getenv('ANTHROPIC_API_KEY');`
   or set the `ANTHROPIC_API_KEY` environment variable.
3. Enable translation for the content types and mark the fields translatable
   at `/admin/config/regional/content-language`.
4. Recommended: enable `content_moderation` and attach the editorial
   workflow to the content types, so AI drafts become moderation drafts.
5. Configure the agent at
   `/admin/config/regional/content-translate/agent/settings`: provider and
   model, default languages, content types, fields per type, glossary and
   style instructions.
6. Run a pilot at `/admin/config/regional/content-translate/agent`: use
   **Analyze** first (no AI calls), then **Translate now** for a handful of
   nodes, review them on the **Review** tab, and **Save as draft**.
7. For larger volumes, use **Queue for background translation** and let cron
   or `drush queue:run content_translate_agent` process them.
8. Editors publish reviewed drafts with the normal node edit form or
   moderation workflow.

## 6. Configuration reference

`content_translate.agent_settings`:

```yaml
provider: claude                 # claude, gemini, or any other provider plugin ID
default_source_langcode: auto    # 'auto' = each item's original language
default_target_langcodes: [fr, de]
bundles: [article, page]
fields:                          # omit a bundle to translate all eligible fields
  article: [title, body, field_teaser]
verify_source_language: true     # one small AI call per item
language_mismatch: warn          # or 'skip'
retranslate_outdated: false      # for translations without agent history
auto_save_draft: false           # queued results go straight to drafts
draft_moderation_state: draft
max_chars_per_request: 12000     # chunk size for long content
repair_attempts: 1
batch_limit: 50                  # max content items per run
glossary: |
  Drupal
  fr: checkout => paiement
instructions: 'Use formal address. Audience: B2B buyers.'
```

`content_translate.settings:translators.claude`:

```yaml
api_key: ''                      # prefer settings.php / env
endpoint: 'https://api.anthropic.com/v1/messages'
model: claude-sonnet-5-5         # or claude-haiku-5-5 / claude-opus-5-5
effort: medium                   # '', low, medium, high
max_tokens: 16000
timeout: 120
max_retries: 3
```

`content_translate.settings:translators.gemini`:

```yaml
api_key: ''                      # prefer settings.php / env (GEMINI_API_KEY)
endpoint: 'https://generativelanguage.googleapis.com/v1beta'
model: gemini-3.8-flash          # or gemini-3.5-flash-lite / gemini-4-argon
thinking_level: ''               # '', low, high
max_tokens: 16000                # generationConfig.maxOutputTokens
timeout: 120
max_retries: 3
```

The Gemini provider calls `models/{model}:generateContent` with
`systemInstruction`, `generationConfig.responseMimeType: application/json`
and a `responseSchema` converted from the shared JSON Schema. It skips
thought parts, treats `MAX_TOKENS` and safety finish reasons as errors, and
reads Gemini's `retryDelay` on 429 responses. It deliberately uses the
stateless `generateContent` endpoint rather than the newer Interactions API,
which stores interactions server-side by default.

The Claude provider sends `output_config.format` with a JSON schema
(structured outputs), so responses are always parseable, and
`output_config.effort` to control cost and latency. It retries 408/429/5xx/529
with `Retry-After` or exponential back-off; persistent rate limiting raises
`RateLimitException`, which suspends the queue until the next cron run.

## 7. Testing approach

Automated (run with `phpunit -c core modules/custom/content_translate`):

- **Unit**: `ContentPreserverTest` (lossless round trip for media embeds,
  linkit links, tokens, Twig, code, comments, placeholders, Unicode; values
  hidden vs. visible) and `TranslationValidatorTest` (missing, duplicated
  markers, changed markup, empty output, markup in plain text).
- **Kernel** (`TranslationAgentTest`, with the `fake_ai` provider from the
  test module, no network): new translation is an unpublished draft while
  the source stays published; links, entity UUIDs, media embeds, tokens and
  text format preserved; translation metadata source set; unchanged content
  causes no provider call; only changed segments are retranslated;
  untranslated copies are detected; a provider that loses references never
  writes to the entity; stale previews are refused; glossary parsing.

Recommended additions:

- Kernel test with `content_moderation` and the editorial workflow: the AI
  draft is a pending revision and the published French revision stays live.
- Functional (BrowserTestBase) tests for the three admin pages, access with
  and without the two permissions, and that "Save as draft" is hidden
  without translation access.
- `GeminiTranslatorTest` (unit, Guzzle `MockHandler`): request URL,
  `x-goog-api-key` header, system instruction, response schema and
  generation config; thought parts skipped; missing segments, `MAX_TOKENS`
  and 429 with `retryDelay`; language detection limited to allowed codes;
  schema conversion; API key precedence. Included.
- Contract test for `ClaudeTranslator` along the same lines as the Gemini
  one, using Guzzle's `MockHandler`:
  request headers and body, schema parsing, `max_tokens` and `refusal` stop
  reasons, 429 with `Retry-After`, 529 retries.

Manual / quality:

- A golden set of 20–30 representative nodes per language (long bodies,
  tables, embedded media, linkit links, tokens, summaries) reviewed by a
  native speaker; compare effort levels and models on that set.
- Check `/admin/reports/status` for the API key requirement and
  `/admin/reports/dblog` (channel `content_translate`) during pilots.
- Load test the queue with rate limits: confirm items return to the queue
  and are processed on the next cron run.
