<?php

namespace Drupal\Tests\rest_translation_util\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\rest\RestResourceConfigInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests adding translations through core's REST PATCH, as clients do.
 *
 * @group rest_translation_util
 */
#[RunTestsInSeparateProcesses]
class RestTranslationTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected $profile = 'minimal';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'taxonomy',
    'language',
    'rest',
    'serialization',
    'basic_auth',
    'rest_translation_util',
  ];

  /**
   * A node in English.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected $node;

  /**
   * A term in English.
   *
   * @var \Drupal\taxonomy\TermInterface
   */
  protected $term;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->node = Node::create([
      'type' => 'article',
      'title' => 'Hello',
      'langcode' => 'en',
    ]);
    $this->node->save();
    $this->term = Term::create([
      'vid' => 'tags',
      'name' => 'Tag',
      'langcode' => 'en',
    ]);
    $this->term->save();
    // REST provides a node resource; replace it with one for basic_auth.
    foreach (['node', 'taxonomy_term'] as $entity_type_id) {
      RestResourceConfig::load('entity.' . $entity_type_id)?->delete();
      RestResourceConfig::create([
        'id' => 'entity.' . $entity_type_id,
        'plugin_id' => 'entity:' . $entity_type_id,
        'granularity' => RestResourceConfigInterface::RESOURCE_GRANULARITY,
        'configuration' => [
          'methods' => ['GET', 'PATCH'],
          'formats' => ['json'],
          'authentication' => ['basic_auth'],
        ],
      ])->save();
    }
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Sends a JSON PATCH request.
   *
   * @param string $path
   *   The path, with its language prefix.
   * @param array $body
   *   The entity fields to send.
   * @param \Drupal\user\UserInterface|null $account
   *   The user to authenticate as, or NULL for anonymous.
   *
   * @return int
   *   The response status code.
   */
  protected function patch(string $path, array $body, $account = NULL): int {
    $options = [
      RequestOptions::HEADERS => ['Content-Type' => 'application/json'],
      RequestOptions::BODY => Json::encode($body),
      RequestOptions::HTTP_ERRORS => FALSE,
    ];
    if ($account) {
      $options[RequestOptions::AUTH] = [$account->getAccountName(), $account->passRaw];
    }
    $url = Url::fromUri('base:' . $path, ['query' => ['_format' => 'json']]);
    return $this->getHttpClient()
      ->request('PATCH', $url->setAbsolute()->toString(), $options)
      ->getStatusCode();
  }

  /**
   * Reloads an entity from storage.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param int $id
   *   The entity ID.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The entity.
   */
  protected function reload(string $entity_type_id, $id) {
    $storage = $this->container->get('entity_type.manager')->getStorage($entity_type_id);
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

  /**
   * A PATCH in a new language creates and updates the node's translation.
   */
  public function testNodeTranslation(): void {
    $editor = $this->drupalCreateUser(['access content', 'edit any article content']);
    $body = [
      'type' => [['target_id' => 'article']],
      'title' => [['value' => 'Bonjour']],
    ];
    $this->assertSame(200, $this->patch('fr/node/' . $this->node->id(), $body, $editor));
    $node = $this->reload('node', $this->node->id());
    $this->assertTrue($node->hasTranslation('fr'));
    $this->assertSame('Bonjour', $node->getTranslation('fr')->label());
    $this->assertSame('Hello', $node->getTranslation('en')->label());

    // A second PATCH updates the same translation.
    $body['title'] = [['value' => 'Salut']];
    $this->assertSame(200, $this->patch('fr/node/' . $this->node->id(), $body, $editor));
    $node = $this->reload('node', $this->node->id());
    $this->assertSame('Salut', $node->getTranslation('fr')->label());
    $this->assertSame(['en', 'fr'], array_keys($node->getTranslationLanguages()));
  }

  /**
   * A PATCH in a new language creates and updates the term's translation.
   */
  public function testTermTranslation(): void {
    $editor = $this->drupalCreateUser(['edit terms in tags']);
    $body = [
      'vid' => [['target_id' => 'tags']],
      'name' => [['value' => 'Étiquette']],
    ];
    $this->assertSame(200, $this->patch('fr/taxonomy/term/' . $this->term->id(), $body, $editor));
    $term = $this->reload('taxonomy_term', $this->term->id());
    $this->assertSame('Étiquette', $term->getTranslation('fr')->label());
    $this->assertSame('Tag', $term->getTranslation('en')->label());
  }

  /**
   * Requests that are refused add no translation.
   */
  public function testRefused(): void {
    $body = [
      'type' => [['target_id' => 'article']],
      'title' => [['value' => 'Pirate']],
    ];
    $path = 'fr/node/' . $this->node->id();
    $this->assertContains($this->patch($path, $body), [401, 403]);
    $viewer = $this->drupalCreateUser(['access content']);
    $this->assertSame(403, $this->patch($path, $body, $viewer));
    $this->assertFalse($this->reload('node', $this->node->id())->hasTranslation('fr'));

    $term_body = [
      'vid' => [['target_id' => 'tags']],
      'name' => [['value' => 'Pirate']],
    ];
    $this->assertContains($this->patch('fr/taxonomy/term/' . $this->term->id(), $term_body), [401, 403]);
    $this->assertFalse($this->reload('taxonomy_term', $this->term->id())->hasTranslation('fr'));
  }

  /**
   * Missing entities and unknown languages get the REST resource's answer.
   */
  public function testNotFound(): void {
    $editor = $this->drupalCreateUser(['access content', 'edit any article content']);
    $body = [
      'type' => [['target_id' => 'article']],
      'title' => [['value' => 'Bonjour']],
    ];
    $this->assertSame(404, $this->patch('fr/node/999', $body, $editor));
    $this->assertSame(404, $this->patch('de/node/' . $this->node->id(), $body, $editor));
    $this->assertSame(['en'], array_keys($this->reload('node', $this->node->id())->getTranslationLanguages()));
  }

}
