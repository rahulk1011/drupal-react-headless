<?php

declare(strict_types=1);

namespace Drupal\content_translate\Plugin\ContentTranslateTranslator;

use Drupal\content_translate\AI\AiTranslatorPluginBase;
use Drupal\content_translate\RateLimitException;
use Drupal\content_translate\TranslationApiException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Google Gemini provider (Gemini API, generateContent).
 *
 * Context-aware like the Claude provider: one request per content item with
 * the shared translation prompt, and schema-constrained JSON output
 * (generationConfig.responseSchema). Uses the stateless generateContent
 * endpoint on purpose: Google's newer Interactions API stores interactions
 * server-side by default, which is not wanted for unpublished site content.
 *
 * API key resolution order (first non-empty wins):
 * 1. $settings['content_translate_gemini_api_key'] in settings.php.
 * 2. The GEMINI_API_KEY environment variable.
 * 3. The key stored in content_translate.settings.
 *
 * @ContentTranslateTranslator(
 *   id = "gemini",
 *   label = @Translation("Google Gemini"),
 *   description = @Translation("AI translation with document context, glossary support and markup preservation, using the Google Gemini API.")
 * )
 */
class GeminiTranslator extends AiTranslatorPluginBase {

  public const DEFAULT_ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta';
  public const DEFAULT_MODEL = 'gemini-3.8-flash';

  /**
   * Finish reasons that mean the model completed normally.
   */
  protected const OK_FINISH_REASONS = ['STOP', 'FINISH_REASON_UNSPECIFIED', ''];

  /**
   * {@inheritdoc}
   */
  protected function getApiKeySettingName(): string {
    return 'content_translate_gemini_api_key';
  }

  /**
   * {@inheritdoc}
   */
  protected function getApiKeyEnvironmentVariable(): string {
    return 'GEMINI_API_KEY';
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, array $current_config) {
    $form['api_key'] = $this->buildApiKeyElement($current_config, (string) $this->t('Gemini API key'), 'https://aistudio.google.com/apikey');
    $form['model'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Model'),
      '#description' => $this->t('Gemini model ID, e.g. %flash (balanced, default), %lite (fastest, lowest cost) or %argon (flagship reasoning model). Google adds and retires models often; check the <a href=":url" target="_blank" rel="noopener">Gemini models list</a> for current IDs.', [
        '%flash' => 'gemini-3.8-flash',
        '%lite' => 'gemini-3.5-flash-lite',
        '%argon' => 'gemini-4-argon',
        ':url' => 'https://ai.google.dev/gemini-api/docs/models',
      ]),
      '#default_value' => $current_config['model'] ?? static::DEFAULT_MODEL,
      '#required' => TRUE,
    ];
    $form['thinking_level'] = [
      '#type' => 'select',
      '#title' => $this->t('Thinking level'),
      '#description' => $this->t('How much the model reasons before answering. Leave at the model default unless you have compared quality and cost; "low" is usually enough for translation. Not every model accepts every level.'),
      '#options' => [
        '' => $this->t('Model default'),
        'low' => $this->t('Low'),
        'high' => $this->t('High'),
      ],
      '#default_value' => $current_config['thinking_level'] ?? '',
    ];
    $form['max_tokens'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum output tokens per request'),
      '#description' => $this->t('Limit on the response (maxOutputTokens), which can include model thinking. Raise it if long pages fail with a "truncated" error, or lower the characters-per-request setting of the agent.'),
      '#min' => 1024,
      '#max' => 1000000,
      '#default_value' => $current_config['max_tokens'] ?? 16000,
      '#required' => TRUE,
    ];
    $form['endpoint'] = [
      '#type' => 'url',
      '#title' => $this->t('API base URL'),
      '#description' => $this->t('The request goes to <em>base URL</em>/models/<em>model</em>:generateContent.'),
      '#default_value' => $current_config['endpoint'] ?? static::DEFAULT_ENDPOINT,
      '#required' => TRUE,
    ];
    $form['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Request timeout (seconds)'),
      '#min' => 10,
      '#max' => 600,
      '#default_value' => $current_config['timeout'] ?? 120,
    ];
    $form['max_retries'] = [
      '#type' => 'number',
      '#title' => $this->t('Retries on overload or rate limit'),
      '#min' => 0,
      '#max' => 6,
      '#default_value' => $current_config['max_retries'] ?? 3,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function requestJson(string $system, string $user_message, array $schema, ?int $max_tokens = NULL): array {
    $config = $this->getProviderConfig();

    $generation_config = [
      'responseMimeType' => 'application/json',
      'responseSchema' => static::toGeminiSchema($schema),
      'maxOutputTokens' => $max_tokens ?? (int) ($config['max_tokens'] ?? 16000),
    ];
    if (!empty($config['thinking_level'])) {
      $generation_config['thinkingConfig'] = ['thinkingLevel' => $config['thinking_level']];
    }

    $body = [
      'systemInstruction' => [
        'parts' => [['text' => $system]],
      ],
      'contents' => [
        ['role' => 'user', 'parts' => [['text' => $user_message]]],
      ],
      'generationConfig' => $generation_config,
    ];

    $response = $this->request($body, $config);

    if (!empty($response['promptFeedback']['blockReason'])) {
      throw new TranslationApiException(sprintf('Gemini blocked the request (%s).', $response['promptFeedback']['blockReason']));
    }
    $candidate = $response['candidates'][0] ?? NULL;
    if (!is_array($candidate)) {
      throw new TranslationApiException('Gemini returned no candidates.');
    }

    $finish_reason = (string) ($candidate['finishReason'] ?? '');
    if ($finish_reason === 'MAX_TOKENS') {
      throw new TranslationApiException('Gemini response was truncated (max tokens reached). Increase "Maximum output tokens" or lower "Characters per request".');
    }
    if (!in_array($finish_reason, static::OK_FINISH_REASONS, TRUE)) {
      throw new TranslationApiException(sprintf('Gemini stopped without a usable answer (finish reason %s).', $finish_reason));
    }

    $text = '';
    foreach ($candidate['content']['parts'] ?? [] as $part) {
      // Skip thought summaries; only the answer parts hold the JSON.
      if (!empty($part['thought']) || !isset($part['text'])) {
        continue;
      }
      $text .= $part['text'];
    }
    return $this->decodeModelJson($text);
  }

  /**
   * Converts the shared JSON Schema to Gemini's responseSchema format.
   *
   * Gemini's responseSchema uses OpenAPI-style upper-case type names and
   * does not take additionalProperties.
   */
  public static function toGeminiSchema(array $schema): array {
    $out = [];
    foreach ($schema as $key => $value) {
      switch ($key) {
        case 'type':
          $out['type'] = strtoupper((string) $value);
          break;

        case 'properties':
          $out['properties'] = [];
          foreach ($value as $name => $property) {
            $out['properties'][$name] = static::toGeminiSchema($property);
          }
          break;

        case 'items':
          $out['items'] = static::toGeminiSchema($value);
          break;

        case 'additionalProperties':
          break;

        default:
          $out[$key] = $value;
      }
    }
    return $out;
  }

  /**
   * Performs the HTTP request with retries and backoff.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   */
  protected function request(array $body, array $config): array {
    $api_key = $this->getApiKey($config);
    if ($api_key === '') {
      throw new TranslationApiException('No Gemini API key is configured.');
    }

    $base = rtrim(!empty($config['endpoint']) ? (string) $config['endpoint'] : static::DEFAULT_ENDPOINT, '/');
    $model = preg_replace('#^models/#', '', (string) ($config['model'] ?? static::DEFAULT_MODEL));
    $url = $base . '/models/' . rawurlencode((string) $model) . ':generateContent';
    $max_retries = (int) ($config['max_retries'] ?? 3);
    $timeout = (int) ($config['timeout'] ?? 120);

    for ($attempt = 0; ; $attempt++) {
      try {
        $response = $this->httpClient->request('POST', $url, [
          'headers' => [
            'x-goog-api-key' => $api_key,
            'content-type' => 'application/json',
            'accept' => 'application/json',
          ],
          'json' => $body,
          'timeout' => $timeout,
          'http_errors' => FALSE,
        ]);
      }
      catch (GuzzleException $e) {
        if ($attempt < $max_retries) {
          $this->backoff($attempt);
          continue;
        }
        throw new TranslationApiException('Gemini request failed: ' . $e->getMessage(), 0, $e);
      }

      $status = $response->getStatusCode();
      if ($status === 200) {
        $decoded = json_decode((string) $response->getBody(), TRUE);
        if (!is_array($decoded)) {
          throw new TranslationApiException('Gemini returned an unreadable response.');
        }
        return $decoded;
      }

      $retry_after = $this->retryAfter($response);
      if (in_array($status, static::RETRYABLE_STATUS, TRUE) && $attempt < $max_retries) {
        $this->backoff($attempt, $retry_after);
        continue;
      }

      $message = $this->errorMessage($response);
      if ($status === 429 || $status === 503) {
        throw new RateLimitException(sprintf('Gemini API is rate limited or overloaded (HTTP %d): %s', $status, $message), $retry_after);
      }
      throw new TranslationApiException(sprintf('Gemini API error (HTTP %d): %s', $status, $message));
    }
  }

  /**
   * {@inheritdoc}
   *
   * Gemini reports the wait time in error.details[].retryDelay ("30s")
   * rather than (or in addition to) a Retry-After header.
   */
  protected function retryAfter(ResponseInterface $response): int {
    $header = parent::retryAfter($response);
    if ($header > 0) {
      return $header;
    }
    $data = json_decode((string) $response->getBody(), TRUE);
    foreach ($data['error']['details'] ?? [] as $detail) {
      if (isset($detail['retryDelay']) && preg_match('/^(\d+)(?:\.\d+)?s$/', (string) $detail['retryDelay'], $m)) {
        return (int) $m[1];
      }
    }
    return 0;
  }

}
