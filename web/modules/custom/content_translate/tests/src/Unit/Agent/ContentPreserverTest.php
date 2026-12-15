<?php

declare(strict_types=1);

namespace Drupal\Tests\content_translate\Unit\Agent;

use Drupal\content_translate\Agent\ContentPreserver;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\content_translate\Agent\ContentPreserver
 * @group content_translate
 */
class ContentPreserverTest extends UnitTestCase {

  /**
   * The preserver under test.
   */
  protected ContentPreserver $preserver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->preserver = new ContentPreserver();
  }

  /**
   * Protecting then restoring without translation is lossless.
   *
   * @dataProvider providerSamples
   * @covers ::protect
   * @covers ::restore
   */
  public function testRoundTrip(string $text, bool $is_html): void {
    $protected = $this->preserver->protect($text, $is_html);
    $this->assertSame($text, $this->preserver->restore($protected->text, $protected));
  }

  /**
   * Non-translatable values are hidden from the provider.
   *
   * @dataProvider providerHiddenValues
   * @covers ::protect
   */
  public function testValuesAreHidden(string $text, bool $is_html, array $hidden, array $visible): void {
    $protected = $this->preserver->protect($text, $is_html);
    foreach ($hidden as $value) {
      $this->assertStringNotContainsString($value, $protected->text, "'$value' must be protected.");
      $this->assertSame($text, $this->preserver->restore($protected->text, $protected));
    }
    foreach ($visible as $value) {
      $this->assertStringContainsString($value, $protected->text, "'$value' must stay translatable.");
    }
  }

  /**
   * Provider output with sloppy marker spacing is normalized.
   *
   * @covers ::normalizeMarkers
   * @covers ::restore
   */
  public function testMarkerNormalization(): void {
    $protected = $this->preserver->protect('Visit https://example.com today', FALSE);
    $translated = str_replace('⟦CT:0⟧', '⟦ CT : 0 ⟧', 'Besuchen Sie ⟦CT:0⟧ heute');
    $this->assertSame('Besuchen Sie https://example.com heute', $this->preserver->restore($translated, $protected));
  }

  /**
   * Sample texts.
   */
  public static function providerSamples(): array {
    return [
      'media embed' => ['<p>Intro</p><drupal-media data-entity-type="media" data-entity-uuid="1f2e-33" data-align="center" data-caption="A lake"></drupal-media>', TRUE],
      'linkit link' => ['<p>Read <a href="/node/12" data-entity-type="node" data-entity-uuid="abc" data-entity-substitution="canonical" title="More info">our story</a>.</p>', TRUE],
      'tokens and twig' => ['<p>Welcome to [site:name], {{ user.name }}! You have {count} items.</p>', TRUE],
      'code block' => ['<p>Run</p><pre><code>drush cr &amp;&amp; echo "hi"</code></pre>', TRUE],
      'comment' => ['<p>Text</p><!-- do not translate -->', TRUE],
      'plain placeholders' => ['Hello @name, see :url or %title at https://example.com/a?b=c', FALSE],
      'email' => ['Write to info@example.org.', FALSE],
      'single quotes' => ["<img src='/files/a.jpg' alt='A red bike'>", TRUE],
      'unicode' => ['<p>Ünïcødé — naïve café ⟨ok⟩</p>', TRUE],
    ];
  }

  /**
   * Values to hide and keep visible.
   */
  public static function providerHiddenValues(): array {
    return [
      'media' => [
        '<drupal-media data-entity-type="media" data-entity-uuid="1f2e-33" data-caption="A lake"></drupal-media>',
        TRUE,
        ['1f2e-33', 'data-entity-type="media"'],
        ['A lake', '<drupal-media', '</drupal-media>', 'data-entity-type="⟦CT:'],
      ],
      'link' => [
        '<a href="https://example.com/x" class="btn" title="Read more">Go</a>',
        TRUE,
        ['https://example.com/x', 'btn'],
        ['Read more', 'Go'],
      ],
      'token in alt' => [
        '<img src="/a.png" alt="Logo of [site:name]">',
        TRUE,
        ['/a.png', '[site:name]'],
        ['Logo of'],
      ],
      'code' => [
        '<p>Use <code>$entity->save()</code> now</p>',
        TRUE,
        ['$entity->save()'],
        ['Use', 'now'],
      ],
      'plain' => [
        'Hi @name, {{ x }} [node:title] {count} %pct :url',
        FALSE,
        ['@name', '{{ x }}', '[node:title]', '{count}', '%pct', ':url'],
        ['Hi'],
      ],
    ];
  }

}
