<?php

declare(strict_types=1);

namespace Drupal\content_translate\Agent;

use Drupal\content_translate\AI\LanguageDetectorInterface;
use Drupal\content_translate\TranslationApiException;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Determines the source language of a content item.
 *
 * Drupal's language metadata is the primary signal: the entity's original
 * language (or the language the editor picked) decides which translation
 * object the text is read from. When the provider supports it, the actual
 * text is also checked, which catches the common case of content entered
 * in the wrong language (e.g. French text saved on an English node).
 */
class LanguageDetectionService {

  /**
   * Constructs the service.
   */
  public function __construct(
    protected LanguageManagerInterface $languageManager,
    protected AgentProviderResolver $providerResolver,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Resolves the langcode to translate from.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $requested
   *   A langcode, or 'auto' for the entity's original language.
   *
   * @return string|null
   *   The source langcode, or NULL when the entity has no version in the
   *   requested language (the classic batch silently translated the
   *   default-language text in that case, labelled as the wrong language).
   */
  public function resolveSourceLangcode(ContentEntityInterface $entity, string $requested): ?string {
    if ($requested === '' || $requested === 'auto') {
      return $entity->getUntranslated()->language()->getId();
    }
    return $entity->hasTranslation($requested) ? $requested : NULL;
  }

  /**
   * Checks which language the source segments are actually written in.
   *
   * @param array $segments
   *   Segments from SegmentExtractor::extract().
   *
   * @return array{langcode: string|null, confidence: float, method: string}
   *   'method' is 'ai' when the provider analysed the text, 'none' otherwise.
   */
  public function detect(array $segments): array {
    $provider = $this->providerResolver->getProvider();
    if (!$provider instanceof LanguageDetectorInterface) {
      return ['langcode' => NULL, 'confidence' => 0.0, 'method' => 'none'];
    }

    $sample = '';
    foreach ($segments as $segment) {
      $sample .= ' ' . trim(html_entity_decode(strip_tags($segment['text']), ENT_QUOTES | ENT_HTML5));
      if (mb_strlen($sample) > 1500) {
        break;
      }
    }
    $sample = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $sample), 0, 1500));
    if (mb_strlen($sample) < 20) {
      return ['langcode' => NULL, 'confidence' => 0.0, 'method' => 'none'];
    }

    try {
      $result = $provider->detectLanguage($sample, array_keys($this->languageManager->getLanguages()));
      return [
        'langcode' => $result['langcode'] ?? NULL,
        'confidence' => (float) ($result['confidence'] ?? 0),
        'method' => 'ai',
      ];
    }
    catch (TranslationApiException $e) {
      $this->logger->warning('Language detection failed: @message', ['@message' => $e->getMessage()]);
      return ['langcode' => NULL, 'confidence' => 0.0, 'method' => 'none'];
    }
  }

}
