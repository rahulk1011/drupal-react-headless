<?php

declare(strict_types=1);

namespace Drupal\content_translate\Plugin\ContentTranslateTranslator;

use Drupal\content_translate\AI\AiTranslatorPluginBase;
use Drupal\content_translate\RateLimitException;
use Drupal\content_translate\TranslationApiException;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Anthropic Claude provider (Messages API).
 *
 * Context-aware: receives every segment of a content item in one request,
 * with title, content type, glossary and style instructions (prompt shared
 * with other LLM providers in AiTranslatorPluginBase), and returns
 * schema-constrained JSON (structured outputs). Also usable as the classic
 * batch's active provider through translate().
 *
 * API key resolution order (first non-empty wins), so keys can stay out of
 * exported configuration:
 * 1. $settings['content_translate_claude_api_key'] in settings.php.
 * 2. The ANTHROPIC_API_KEY environment variable.
 * 3. The key stored in content_translate.settings.
 *
 * @ContentTranslateTranslator(
 *   id = "claude",
 *   label = @Translation("Anthropic Claude"),
 *   description = @Translation("AI translation with document context, glossary support and markup preservation, using the Anthropic Messages API.")
 * )
 */
class ClaudeTranslator extends AiTranslatorPluginBase {

  public const DEFAULT_ENDPOINT = 'https://api.anthropic.com/v1/messages';
  public const DEFAULT_MODEL = 'claude-sonnet-5-5';
  public const API_VERSION = '2023-06-01';

  /**
   * {@inheritdoc}
   */
  protected function getApiKeySettingName(): string {
    return 'content_translate_claude_api_key';
  }

  /**
   * {@inheritdoc}
   */
  protected function getApiKeyEnvironmentVariable(): string {
    return 'ANTHROPIC_API_KEY';
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, array $current_config) {
    $form['api_key'] = $this->buildApiKeyElement($current_config, (string) $this->t('Anthropic API key'), 'https://platform.claude.com/');
    $form['model'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Model'),
      '#description' => $this->t('Claude model ID, e.g. %sonnet (balanced, default), %haiku (fastest, lowest cost) or %opus (highest quality). See the <a href=":url" target="_blank" rel="noopener">models overview</a>.', [
        '%sonnet' => 'claude-sonnet-5-5',
        '%haiku' => 'claude-haiku-5-5',
        '%opus' => 'claude-opus-5-5',
        ':url' => 'https://platform.claude.com/docs/en/models/overview',
      ]),
      '#default_value' => $current_config['model'] ?? static::DEFAULT_MODEL,
      '#required' => TRUE,
    ];
    $form['effort'] = [
      '#type' => 'select',
      '#title' => $this->t('Effort'),
      '#description' => $this->t('How much reasoning the model spends. Lower effort is faster and cheaper; translation usually works well at low or medium.'),
      '#options' => [
        '' => $this->t('Model default'),
        'low' => $this->t('Low'),
        'medium' => $this->t('Medium'),
        'high' => $this->t('High'),
      ],
      '#default_value' => $current_config['effort'] ?? 'medium',
    ];
    $form['max_tokens'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum output tokens per request'),
      '#description' => $this->t('Hard limit on the response, including any model reasoning. Raise it if long pages fail with a "truncated" error, or lower the characters-per-request setting of the agent.'),
      '#min' => 1024,
      '#max' => 128000,
      '#default_value' => $current_config['max_tokens'] ?? 16000,
      '#required' => TRUE,
    ];
    $form['endpoint'] = [
      '#type' => 'url',
      '#title' => $this->t('API endpoint'),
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
   *
   * Uses the Messages API with structured outputs (output_config.format).
   */
  protected function requestJson(string $system, string $user_message, array $schema, ?int $max_tokens = NULL): array {
    $config = $this->getProviderConfig();

    $body = [
      'model' => $config['model'] ?? static::DEFAULT_MODEL,
      'max_tokens' => $max_tokens ?? (int) ($config['max_tokens'] ?? 16000),
      'system' => $system,
      'messages' => [
        ['role' => 'user', 'content' => $user_message],
      ],
      'output_config' => [
        'format' => [
          'type' => 'json_schema',
          'schema' => $schema,
        ],
      ],
    ];
    if (!empty($config['effort'])) {
      $body['output_config']['effort'] = $config['effort'];
    }

    $response = $this->request($body, $config);

    $stop_reason = $response['stop_reason'] ?? '';
    if ($stop_reason === 'max_tokens') {
      throw new TranslationApiException('Claude response was truncated (max tokens reached). Increase "Maximum output tokens" or lower "Characters per request".');
    }
    if ($stop_reason === 'refusal') {
      throw new TranslationApiException('Claude declined to translate this content.');
    }

    $text = '';
    foreach ($response['content'] ?? [] as $block) {
      if (($block['type'] ?? '') === 'text') {
        $text .= $block['text'];
      }
    }
    return $this->decodeModelJson($text);
  }

  /**
   * Performs the HTTP request with retries and backoff.
   *
   * @throws \Drupal\content_translate\TranslationApiException
   */
  protected function request(array $body, array $config): array {
    $api_key = $this->getApiKey($config);
    if ($api_key === '') {
      throw new TranslationApiException('No Anthropic API key is configured.');
    }

    $endpoint = !empty($config['endpoint']) ? $config['endpoint'] : static::DEFAULT_ENDPOINT;
    $max_retries = (int) ($config['max_retries'] ?? 3);
    $timeout = (int) ($config['timeout'] ?? 120);

    for ($attempt = 0; ; $attempt++) {
      try {
        $response = $this->httpClient->request('POST', $endpoint, [
          'headers' => [
            'x-api-key' => $api_key,
            'anthropic-version' => static::API_VERSION,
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
        throw new TranslationApiException('Claude request failed: ' . $e->getMessage(), 0, $e);
      }

      $status = $response->getStatusCode();
      if ($status === 200) {
        $decoded = json_decode((string) $response->getBody(), TRUE);
        if (!is_array($decoded)) {
          throw new TranslationApiException('Claude returned an unreadable response.');
        }
        return $decoded;
      }

      $retry_after = $this->retryAfter($response);
      if (in_array($status, static::RETRYABLE_STATUS, TRUE) && $attempt < $max_retries) {
        $this->backoff($attempt, $retry_after);
        continue;
      }

      $message = $this->errorMessage($response);
      if ($status === 429 || $status === 529) {
        throw new RateLimitException(sprintf('Claude API is rate limited or overloaded (HTTP %d): %s', $status, $message), $retry_after);
      }
      throw new TranslationApiException(sprintf('Claude API error (HTTP %d): %s', $status, $message));
    }
  }

}
