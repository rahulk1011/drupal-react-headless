<?php

declare(strict_types=1);

namespace Drupal\Tests\content_translate\Unit\Plugin;

use Drupal\content_translate\Agent\ContentPreserver;
use Drupal\content_translate\Agent\TranslationValidator;
use Drupal\content_translate\AI\AiTranslatorPluginBase;
use Drupal\content_translate\Plugin\ContentTranslateTranslator\GeminiTranslator;
use Drupal\content_translate\RateLimitException;
use Drupal\content_translate\TranslationApiException;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Contract test for the Gemini provider, using a mocked HTTP client.
 *
 * @coversDefaultClass \Drupal\content_translate\Plugin\ContentTranslateTranslator\GeminiTranslator
 * @group content_translate
 */
class GeminiTranslatorTest extends UnitTestCase {

  /**
   * Requests captured by the history middleware.
   */
  protected array $history = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([]);
    putenv('GEMINI_API_KEY');
  }

  /**
   * Builds the plugin with queued HTTP responses.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   Responses to return in order.
   */
  protected function createPlugin(array $responses, array $config = []): GeminiTranslator {
    $this->history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->history));

    $container = new ContainerBuilder();
    $container->set('http_client', new Client(['handler' => $stack]));
    $container->set('config.factory', $this->getConfigFactoryStub([
      'content_translate.settings' => [
        'translators' => [
          'gemini' => $config + [
            'api_key' => 'test-key',
            'model' => 'gemini-3.8-flash',
            'max_tokens' => 8000,
            'max_retries' => 0,
          ],
        ],
      ],
    ]));
    $container->set('content_translate.agent.preserver', new ContentPreserver());
    $container->set('content_translate.agent.validator', new TranslationValidator());
    $container->set('language_manager', $this->createMock(LanguageManagerInterface::class));
    $container->set('string_translation', $this->getStringTranslationStub());

    return GeminiTranslator::create($container, [], 'gemini', ['label' => 'Google Gemini']);
  }

  /**
   * Builds a successful generateContent response.
   */
  protected function geminiResponse(array $json, string $finish_reason = 'STOP', bool $with_thought = TRUE): Response {
    $parts = [];
    if ($with_thought) {
      $parts[] = ['text' => 'Thinking about the translation...', 'thought' => TRUE];
    }
    $parts[] = ['text' => json_encode($json)];
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
      'candidates' => [
        [
          'content' => ['role' => 'model', 'parts' => $parts],
          'finishReason' => $finish_reason,
        ],
      ],
    ]));
  }

  /**
   * The request matches the generateContent contract and output is parsed.
   *
   * @covers ::translateSegments
   * @covers ::requestJson
   */
  public function testTranslateSegments(): void {
    $plugin = $this->createPlugin([
      $this->geminiResponse(['translations' => [
        ['id' => 'title|0|value', 'text' => 'Bonjour le monde'],
        ['id' => 'body|0|value', 'text' => '<p>Lisez ⟦CT:0⟧</p>'],
      ]]),
    ], ['thinking_level' => 'low']);

    $result = $plugin->translateSegments([
      'title|0|value' => ['text' => 'Hello world', 'is_html' => FALSE, 'label' => 'Title'],
      'body|0|value' => ['text' => '<p>Read ⟦CT:0⟧</p>', 'is_html' => TRUE, 'label' => 'Body'],
    ], 'en', 'fr', ['title' => 'Hello world']);

    $this->assertSame([
      'title|0|value' => 'Bonjour le monde',
      'body|0|value' => '<p>Lisez ⟦CT:0⟧</p>',
    ], $result);

    $request = $this->history[0]['request'];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('/v1beta/models/gemini-3.8-flash:generateContent', $request->getUri()->getPath());
    $this->assertSame('test-key', $request->getHeaderLine('x-goog-api-key'));

    $body = json_decode((string) $request->getBody(), TRUE);
    $this->assertStringContainsString('⟦CT:3⟧', $body['systemInstruction']['parts'][0]['text']);
    $this->assertStringContainsString('Hello world', $body['contents'][0]['parts'][0]['text']);
    $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
    $this->assertSame('OBJECT', $body['generationConfig']['responseSchema']['type']);
    $this->assertArrayNotHasKey('additionalProperties', $body['generationConfig']['responseSchema']);
    $this->assertSame(8000, $body['generationConfig']['maxOutputTokens']);
    $this->assertSame('low', $body['generationConfig']['thinkingConfig']['thinkingLevel']);
  }

  /**
   * A missing segment in the answer is an error.
   *
   * @covers ::translateSegments
   */
  public function testMissingSegmentFails(): void {
    $plugin = $this->createPlugin([
      $this->geminiResponse(['translations' => [['id' => 'a', 'text' => 'x']]]),
    ]);
    $this->expectException(TranslationApiException::class);
    $plugin->translateSegments([
      'a' => ['text' => 'One', 'is_html' => FALSE],
      'b' => ['text' => 'Two', 'is_html' => FALSE],
    ], 'en', 'fr');
  }

  /**
   * Truncated answers are reported, not parsed.
   *
   * @covers ::requestJson
   */
  public function testMaxTokensFails(): void {
    $plugin = $this->createPlugin([
      $this->geminiResponse(['translations' => []], 'MAX_TOKENS'),
    ]);
    $this->expectException(TranslationApiException::class);
    $this->expectExceptionMessage('truncated');
    $plugin->translateSegments(['a' => ['text' => 'One', 'is_html' => FALSE]], 'en', 'fr');
  }

  /**
   * Rate limits become RateLimitException with Gemini's retryDelay.
   *
   * @covers ::request
   * @covers ::retryAfter
   */
  public function testRateLimit(): void {
    $plugin = $this->createPlugin([
      new Response(429, [], json_encode([
        'error' => [
          'code' => 429,
          'status' => 'RESOURCE_EXHAUSTED',
          'message' => 'Quota exceeded.',
          'details' => [
            ['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '17s'],
          ],
        ],
      ])),
    ]);
    try {
      $plugin->translateSegments(['a' => ['text' => 'One', 'is_html' => FALSE]], 'en', 'fr');
      $this->fail('A RateLimitException was expected.');
    }
    catch (RateLimitException $e) {
      $this->assertSame(17, $e->getRetryAfter());
      $this->assertStringContainsString('Quota exceeded.', $e->getMessage());
    }
  }

  /**
   * Language detection only returns allowed codes.
   *
   * @covers ::detectLanguage
   */
  public function testDetectLanguage(): void {
    $plugin = $this->createPlugin([
      $this->geminiResponse(['langcode' => 'fr', 'confidence' => 0.93]),
      $this->geminiResponse(['langcode' => 'xx', 'confidence' => 2]),
    ]);
    $this->assertSame(['langcode' => 'fr', 'confidence' => 0.93], $plugin->detectLanguage('Bonjour tout le monde', ['en', 'fr']));
    $this->assertSame(['langcode' => 'und', 'confidence' => 1.0], $plugin->detectLanguage('???', ['en', 'fr']));
  }

  /**
   * The shared schema converts to Gemini's format.
   *
   * @covers ::toGeminiSchema
   */
  public function testSchemaConversion(): void {
    $schema = GeminiTranslator::toGeminiSchema(AiTranslatorPluginBase::translationSchema());
    $this->assertSame('OBJECT', $schema['type']);
    $this->assertSame('ARRAY', $schema['properties']['translations']['type']);
    $this->assertSame('STRING', $schema['properties']['translations']['items']['properties']['id']['type']);
    $this->assertSame(['id', 'text'], $schema['properties']['translations']['items']['required']);
    $this->assertArrayNotHasKey('additionalProperties', $schema['properties']['translations']['items']);
  }

  /**
   * The key from settings.php wins over configuration.
   *
   * @covers ::hasApiKey
   * @covers ::isApiKeyFromConfig
   */
  public function testApiKeyResolution(): void {
    $plugin = $this->createPlugin([]);
    $this->assertTrue($plugin->hasApiKey());
    $this->assertTrue($plugin->isApiKeyFromConfig());

    new Settings(['content_translate_gemini_api_key' => 'from-settings']);
    $this->assertFalse($plugin->isApiKeyFromConfig());
  }

}
