<?php

namespace Drupal\Tests\rest_translation_util\Kernel;

use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Tests the request subscriber that adds the translation a PATCH targets.
 *
 * @group rest_translation_util
 */
#[RunTestsInSeparateProcesses]
class TranslationSubscriberTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'language',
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
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    // User 1 has every permission: use it up.
    $this->createUser();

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
  }

  /**
   * Dispatches a request to the subscriber.
   *
   * @param string $path
   *   The request path.
   * @param string $method
   *   The HTTP method.
   * @param string $format
   *   The request format.
   *
   * @return string[]
   *   The PHP warnings and notices raised.
   */
  protected function request(string $path, string $method = 'PATCH', string $format = 'json'): array {
    $request = Request::create($path, $method);
    $request->setRequestFormat($format);
    $event = new RequestEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST);
    $errors = [];
    set_error_handler(function ($errno, $errstr) use (&$errors) {
      $errors[] = $errstr;
      return TRUE;
    });
    try {
      $this->container->get('rest_translation_util.translationsubscriber')->onRequest($event);
    }
    finally {
      restore_error_handler();
    }
    return $errors;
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
   * A PATCH to a node in a new language adds the translation.
   */
  public function testNodeTranslation(): void {
    $this->setCurrentUser($this->createUser(['access content', 'edit any article content']));
    $this->assertSame([], $this->request('/fr/node/' . $this->node->id()));
    $node = $this->reload('node', $this->node->id());
    $this->assertTrue($node->hasTranslation('fr'));
    $this->assertSame('Hello', $node->getTranslation('fr')->label());
    $this->assertSame('Hello', $node->getTranslation('en')->label());

    // An existing translation is left as it is.
    $node->getTranslation('fr')->setTitle('Bonjour')->save();
    $this->assertSame([], $this->request('/fr/node/' . $this->node->id()));
    $this->assertSame('Bonjour', $this->reload('node', $this->node->id())->getTranslation('fr')->label());
  }

  /**
   * A PATCH to a term in a new language adds the translation.
   */
  public function testTermTranslation(): void {
    $this->setCurrentUser($this->createUser(['edit terms in tags']));
    $this->assertSame([], $this->request('/fr/taxonomy/term/' . $this->term->id()));
    $term = $this->reload('taxonomy_term', $this->term->id());
    $this->assertTrue($term->hasTranslation('fr'));
    $this->assertSame('Tag', $term->getTranslation('fr')->label());
  }

  /**
   * The entity's own language needs no translation.
   */
  public function testOriginalLanguage(): void {
    $this->setCurrentUser($this->createUser(['access content', 'edit any article content']));
    $this->assertSame([], $this->request('/en/node/' . $this->node->id()));
    $this->assertSame(['en'], array_keys($this->reload('node', $this->node->id())->getTranslationLanguages()));
  }

  /**
   * Only JSON PATCH requests add translations.
   */
  public function testOtherRequests(): void {
    $this->setCurrentUser($this->createUser(['access content', 'edit any article content']));
    $path = '/fr/node/' . $this->node->id();
    $this->assertSame([], $this->request($path, 'GET'));
    $this->assertSame([], $this->request($path, 'POST'));
    $this->assertSame([], $this->request($path, 'PATCH', 'html'));
    $this->assertSame([], $this->request($path, 'PATCH', 'xml'));
    // Paths without a language prefix, or of other entity types.
    $this->assertSame([], $this->request('/node/' . $this->node->id()));
    $this->assertSame([], $this->request('/fr/user/1'));
    $this->assertFalse($this->reload('node', $this->node->id())->hasTranslation('fr'));
  }

  /**
   * Short paths raise no warnings.
   */
  public function testShortPaths(): void {
    foreach (['/', '/fr', '/fr/node', '/fr/node/', '/fr/taxonomy/term'] as $path) {
      $this->assertSame([], $this->request($path), $path);
    }
  }

  /**
   * Entities that don't exist are left to the REST resource (a 404).
   */
  public function testMissingEntity(): void {
    $this->setCurrentUser($this->createUser(['access content', 'edit any article content']));
    $this->assertSame([], $this->request('/fr/node/999'));
    $this->assertSame([], $this->request('/fr/node/abc'));
    $this->assertSame([], $this->request('/fr/taxonomy/term/999'));
  }

  /**
   * Languages the site doesn't have are left to the REST resource.
   */
  public function testUnknownLanguage(): void {
    $this->setCurrentUser($this->createUser(['access content', 'edit any article content']));
    foreach (['de', 'und', 'zxx', 'api'] as $langcode) {
      $this->assertSame([], $this->request("/$langcode/node/" . $this->node->id()), $langcode);
    }
    $this->assertSame(['en'], array_keys($this->reload('node', $this->node->id())->getTranslationLanguages()));
  }

  /**
   * Users who may not edit the entity add no translation.
   */
  public function testAccess(): void {
    // Anonymous.
    $this->assertSame([], $this->request('/fr/node/' . $this->node->id()));
    $this->assertSame([], $this->request('/fr/taxonomy/term/' . $this->term->id()));
    // Users who may view but not edit.
    $this->setCurrentUser($this->createUser(['access content']));
    $this->assertSame([], $this->request('/fr/node/' . $this->node->id()));
    $this->setCurrentUser($this->createUser(['access content', 'edit any article content']));
    $this->assertSame([], $this->request('/fr/taxonomy/term/' . $this->term->id()));

    $this->assertFalse($this->reload('node', $this->node->id())->hasTranslation('fr'));
    $this->assertFalse($this->reload('taxonomy_term', $this->term->id())->hasTranslation('fr'));
  }

  /**
   * The subscriber runs after authentication and before routing.
   */
  public function testPriority(): void {
    $class = get_class($this->container->get('rest_translation_util.translationsubscriber'));
    [$method, $priority] = $class::getSubscribedEvents()[KernelEvents::REQUEST][0];
    $this->assertSame('onRequest', $method);
    // AuthenticationSubscriber::onKernelRequestAuthenticate() runs at 300,
    // the router at 32.
    $this->assertLessThan(300, $priority);
    $this->assertGreaterThan(32, $priority);
  }

  /**
   * The module's help page text.
   */
  public function testHelp(): void {
    $route_match = new RouteMatch('help.page.rest_translation_util', new Route('/admin/help/rest_translation_util'));
    $help = (string) rest_translation_util_help('help.page.rest_translation_util', $route_match);
    $this->assertStringContainsString('<h3>About</h3>', $help);
    $this->assertStringContainsString('REST Translation Util', $help);
    $this->assertNull(rest_translation_util_help('system.admin', $route_match));
  }

}
