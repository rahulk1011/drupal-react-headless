<?php

declare(strict_types=1);

namespace Drupal\Tests\content_translate\Kernel;

use Drupal\content_translate\Agent\TranslationAgent;
use Drupal\content_translate\TranslationApiException;
use Drupal\field\Entity\FieldConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Tests the AI translation agent end to end with a fake provider.
 *
 * @group content_translate
 */
class TranslationAgentTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'language',
    'content_translation',
    'content_translate',
    'content_translate_test',
  ];

  /**
   * Source body used in tests.
   */
  protected const BODY = '<p>Read <a href="/node/99" data-entity-type="node" data-entity-uuid="aa-node-uuid">our story</a> on [site:name].</p><drupal-media data-entity-type="media" data-entity-uuid="3c1f-media-uuid" data-align="center"></drupal-media>';

  /**
   * The agent.
   */
  protected TranslationAgent $agent;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('content_translate', ['content_translate_agent_item']);
    $this->installConfig(['filter', 'node', 'language', 'content_translate']);

    ConfigurableLanguage::createFromLangcode('fr')->save();
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML'])->save();

    $type = NodeType::create(['type' => 'article', 'name' => 'Article']);
    $type->save();
    node_add_body_field($type);

    ContentLanguageSettings::loadByEntityTypeBundle('node', 'article')
      ->setLanguageAlterable(TRUE)
      ->setDefaultLangcode('en')
      ->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    FieldConfig::loadByName('node', 'article', 'body')->setTranslatable(TRUE)->save();

    // Enabling translation adds content translation base fields to nodes.
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $field_manager = $this->container->get('entity_field.manager');
    $field_manager->clearCachedFieldDefinitions();
    $storage_definitions = $field_manager->getFieldStorageDefinitions('node');
    $update_manager = $this->container->get('entity.definition_update_manager');
    foreach (['content_translation_source', 'content_translation_outdated'] as $name) {
      if (isset($storage_definitions[$name]) && !$update_manager->getFieldStorageDefinition($name, 'node')) {
        $update_manager->installFieldStorageDefinition($name, 'node', 'content_translation', $storage_definitions[$name]);
      }
    }

    $this->config('content_translate.agent_settings')
      ->set('provider', 'fake_ai')
      ->set('bundles', ['article'])
      ->set('verify_source_language', FALSE)
      ->set('repair_attempts', 1)
      ->save();

    $this->setUpCurrentUser([], [], TRUE);
    $this->agent = $this->container->get('content_translate.agent');
  }

  /**
   * New translations are unpublished drafts with markup and references kept.
   */
  public function testNewTranslationIsUnpublishedDraft(): void {
    $node = $this->createArticle();
    $item_id = $this->runItem($node);
    $this->agent->saveDraft($item_id);

    $node = $this->reload($node);
    $this->assertTrue($node->hasTranslation('fr'));
    $fr = $node->getTranslation('fr');
    $this->assertFalse($fr->isPublished(), 'The AI translation must not be published.');
    $this->assertTrue($node->getTranslation('en')->isPublished(), 'The source stays published.');

    $this->assertSame('HELLO WORLD', $fr->label());
    $body = $fr->get('body')->value;
    $this->assertStringContainsString('OUR STORY', $body);
    $this->assertStringContainsString('href="/node/99"', $body);
    $this->assertStringContainsString('data-entity-uuid="aa-node-uuid"', $body);
    $this->assertStringContainsString('data-entity-uuid="3c1f-media-uuid"', $body);
    $this->assertStringContainsString('[site:name]', $body);
    $this->assertSame('basic_html', $fr->get('body')->format);

    $metadata = $this->container->get('content_translation.manager')->getTranslationMetadata($fr);
    $this->assertSame('en', $metadata->getSource());
  }

  /**
   * Unchanged content is not sent to the provider again.
   */
  public function testUnchangedContentIsSkipped(): void {
    $node = $this->createArticle();
    $this->agent->saveDraft($this->runItem($node));
    $calls = count($this->container->get('state')->get('content_translate_test.calls', []));

    $created = $this->agent->createItems('node', [$node->id()], 'auto', ['fr'], [], FALSE)['created'];
    $this->assertSame('skipped', $this->agent->processItem($created[0]));
    $this->assertCount($calls, $this->container->get('state')->get('content_translate_test.calls', []), 'No provider call for unchanged content.');
  }

  /**
   * Only segments whose source changed are retranslated.
   */
  public function testOnlyChangedSegmentsAreRetranslated(): void {
    $node = $this->createArticle();
    $this->agent->saveDraft($this->runItem($node));

    $node = $this->reload($node);
    $node->set('body', ['value' => '<p>Completely new text.</p>', 'format' => 'basic_html']);
    $node->save();

    $analysis = $this->agent->analyze($this->reload($node), 'en', 'fr');
    $this->assertSame('partial', $analysis['status']);
    $this->assertSame(['body|0|value'], $analysis['to_translate']);
    $this->assertArrayHasKey('title|0|value', $analysis['reuse']);

    $this->runItem($node);
    $calls = $this->container->get('state')->get('content_translate_test.calls', []);
    $this->assertSame(['body|0|value'], end($calls));
  }

  /**
   * Translations that are copies of the source are detected.
   */
  public function testUntranslatedCopyIsDetected(): void {
    $node = $this->createArticle();
    $node->addTranslation('fr', [
      'title' => 'Hello world',
      'body' => ['value' => static::BODY, 'format' => 'basic_html'],
    ])->save();

    $analysis = $this->agent->analyze($this->reload($node), 'en', 'fr');
    $this->assertSame('outdated', $analysis['status']);
    $this->assertSame('untranslated copy of source', $analysis['reasons']['title|0|value']);
  }

  /**
   * A provider that loses protected values never reaches the entity.
   */
  public function testLostReferencesAreRejected(): void {
    $this->container->get('state')->set('content_translate_test.drop_markers', TRUE);
    $node = $this->createArticle();
    $created = $this->agent->createItems('node', [$node->id()], 'auto', ['fr'], [], FALSE)['created'];

    $this->assertSame('failed', $this->agent->processItem($created[0]));
    $item = $this->container->get('content_translate.agent.item_storage')->load($created[0]);
    $this->assertNotEmpty($item['data']['segments']['body|0|value']['errors']);
    $this->assertFalse($this->reload($node)->hasTranslation('fr'));

    $this->expectException(TranslationApiException::class);
    $this->agent->saveDraft($created[0]);
  }

  /**
   * Drafts are refused when the source changed after translation.
   */
  public function testStaleDraftIsRefused(): void {
    $node = $this->createArticle();
    $item_id = $this->runItem($node);

    $node = $this->reload($node);
    $node->setTitle('Changed title')->save();

    $this->expectException(TranslationApiException::class);
    $this->agent->saveDraft($item_id);
  }

  /**
   * Glossary rules are parsed per target language.
   */
  public function testGlossaryParsing(): void {
    $glossary = "# comment\nDrupal\nfr: checkout => paiement\nde: checkout => Kasse\nnewsletter => lettre d'information";
    $this->assertSame([
      ['source' => 'Drupal', 'target' => 'Drupal'],
      ['source' => 'checkout', 'target' => 'paiement'],
      ['source' => 'newsletter', 'target' => "lettre d'information"],
    ], $this->agent->parseGlossary($glossary, 'fr'));
  }

  /**
   * Creates a published English article.
   */
  protected function createArticle(): NodeInterface {
    $node = Node::create([
      'type' => 'article',
      'langcode' => 'en',
      'title' => 'Hello world',
      'body' => ['value' => static::BODY, 'format' => 'basic_html'],
      'status' => 1,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Creates and processes one item, asserting it is ready.
   */
  protected function runItem(NodeInterface $node): int {
    $created = $this->agent->createItems('node', [$node->id()], 'auto', ['fr'], [], FALSE)['created'];
    $this->assertCount(1, $created);
    $status = $this->agent->processItem($created[0]);
    $item = $this->container->get('content_translate.agent.item_storage')->load($created[0]);
    $this->assertSame('ready', $status, (string) $item['message']);
    return $created[0];
  }

  /**
   * Reloads a node from storage.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->load($node->id());
  }

}
