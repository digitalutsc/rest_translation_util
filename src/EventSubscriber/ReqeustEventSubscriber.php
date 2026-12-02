<?php

namespace Drupal\rest_translation_util\EventSubscriber;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Event Subscriber Transaltion.
 */
class ReqeustEventSubscriber implements EventSubscriberInterface {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The Drupal Logger Factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The language manager.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * Constructs a new event subscriber object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The Drupal Logger Factory.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(EntityTypeManagerInterface $entityTypeManager, LoggerChannelFactoryInterface $loggerFactory, LanguageManagerInterface $languageManager, AccountInterface $currentUser) {
    $this->entityTypeManager = $entityTypeManager;
    $this->loggerFactory = $loggerFactory;
    $this->languageManager = $languageManager;
    $this->currentUser = $currentUser;
  }

  /**
   * Code that should be triggered on event specified.
   */
  public function onRequest(RequestEvent $event) {

    // Only preload on json/api requests.
    if ($event->getRequest()->getRequestFormat() == 'json' && $event->getRequest()->getMethod() == 'PATCH') {
      // Short paths have fewer parts: pad them to avoid undefined keys.
      [, $language, $bundle, $path_part_3, $path_part_4] = array_pad(explode('/', $event->getRequest()->getPathInfo()), 5, NULL);

      // Create translation only if POST request contains language param, and
      // it is a language of the site that entities can be translated to.
      $site_language = empty($language) ? NULL : $this->languageManager->getLanguage($language);
      if ($site_language && !$site_language->isLocked()) {

        // Need to load node and taxonomy term differently.
        if ($bundle == "node") {
          $nid = $path_part_3;
          // A missing node is left to the REST resource (a 404), and so is a
          // node the user may not edit (a 403).
          $node = empty($nid) ? NULL : $this->entityTypeManager->getStorage('node')->load($nid);
          if ($node && !$node->hasTranslation($language) && $node->access('update', $this->currentUser)) {
            $this->loggerFactory->get('rest_translation_util')->debug(
              "Node with ID @id has no '@lang' translation: create it!", [
                '@id' => $nid,
                '@lang' => $language,
              ]);
            $node->addTranslation($language, ['title' => $node->label()])->save();
          }
        }
        elseif ($bundle == "taxonomy") {
          $tid = $path_part_4;
          $term = empty($tid) ? NULL : $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);
          if ($term && !$term->hasTranslation($language) && $term->access('update', $this->currentUser)) {
            $this->loggerFactory->get('rest_translation_util')->debug(
              "Term with ID @id has no '@lang' translation: create it!", [
                '@id' => $tid,
                '@lang' => $language,
              ]);
            $term->addTranslation($language, ['name' => $term->label()])->save();
          }
        }

      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    // Run before routing (32), which loads the translation the request
    // updates, and after authentication (300), so that the user is known.
    $events[KernelEvents::REQUEST][] = ['onRequest', 100];
    return $events;
  }

}
