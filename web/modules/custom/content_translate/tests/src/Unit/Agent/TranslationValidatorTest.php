<?php

declare(strict_types=1);

namespace Drupal\Tests\content_translate\Unit\Agent;

use Drupal\content_translate\Agent\ContentPreserver;
use Drupal\content_translate\Agent\TranslationValidator;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\content_translate\Agent\TranslationValidator
 * @group content_translate
 */
class TranslationValidatorTest extends UnitTestCase {

  /**
   * Sample source.
   */
  protected const SOURCE = '<p>Read <a href="/node/1">our story</a> on [site:name].</p>';

  /**
   * @covers ::validate
   */
  public function testValidTranslationPasses(): void {
    $p = (new ContentPreserver())->protect(static::SOURCE, TRUE);
    // Markers: 0 = /node/1, 1 = [site:name].
    $result = (new TranslationValidator())->validate($p, '<p>Lisez <a href="⟦CT:0⟧">notre histoire</a> sur ⟦CT:1⟧.</p>');
    $this->assertSame([], $result['errors']);
  }

  /**
   * @covers ::validate
   */
  public function testMissingMarkerFails(): void {
    $p = (new ContentPreserver())->protect(static::SOURCE, TRUE);
    $result = (new TranslationValidator())->validate($p, '<p>Lisez <a href="⟦CT:0⟧">notre histoire</a>.</p>');
    $this->assertNotEmpty($result['errors']);
    $this->assertStringContainsString('[site:name]', implode(' ', $result['errors']));
  }

  /**
   * @covers ::validate
   */
  public function testDuplicatedMarkerFails(): void {
    $p = (new ContentPreserver())->protect(static::SOURCE, TRUE);
    $result = (new TranslationValidator())->validate($p, '<p>⟦CT:1⟧ <a href="⟦CT:0⟧">x</a> ⟦CT:1⟧</p>');
    $this->assertNotEmpty($result['errors']);
  }

  /**
   * @covers ::validate
   */
  public function testChangedMarkupFails(): void {
    $p = (new ContentPreserver())->protect(static::SOURCE, TRUE);
    $result = (new TranslationValidator())->validate($p, '<p>Lisez <strong><a href="⟦CT:0⟧">notre histoire</a></strong> sur ⟦CT:1⟧.</p>');
    $this->assertNotEmpty($result['errors']);
  }

  /**
   * @covers ::validate
   */
  public function testEmptyTranslationFails(): void {
    $p = (new ContentPreserver())->protect('Hello world', FALSE);
    $result = (new TranslationValidator())->validate($p, '   ');
    $this->assertNotEmpty($result['errors']);
  }

  /**
   * @covers ::validate
   */
  public function testMarkupInPlainTextFails(): void {
    $p = (new ContentPreserver())->protect('Hello world', FALSE);
    $result = (new TranslationValidator())->validate($p, '<b>Bonjour</b> le monde');
    $this->assertNotEmpty($result['errors']);
  }

}
