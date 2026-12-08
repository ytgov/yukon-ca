<?php

namespace Drupal\yukon_moderation\Plugin\Action;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\StateTransitionValidationInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Action\ActionBase;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bulk moves content to a moderation state, following the workflow.
 *
 * The target state comes from the "state" setting of each system.action config.
 * The stock publish action cannot be used because Content Moderation forbids
 * editing the "status" field of moderated content.
 */
#[Action(
  id: 'yukon_moderation_set_state',
  label: new TranslatableMarkup('Set moderation state'),
  type: 'node'
)]
class SetModerationState extends ActionBase implements ContainerFactoryPluginInterface {

  /**
   * Roles allowed to bulk publish. Narrower than the "publish" transition.
   */
  const BULK_PUBLISH_ROLES = ['publisher', 'site_administrator', 'administrator'];

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityRepositoryInterface $entityRepository,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateTransitionValidationInterface $transitionValidation,
    protected TimeInterface $time,
    protected AccountInterface $currentUser,
    protected LanguageManagerInterface $languageManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity.repository'),
      $container->get('entity_type.manager'),
      $container->get('content_moderation.state_transition_validation'),
      $container->get('datetime.time'),
      $container->get('current_user'),
      $container->get('language_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $account ??= $this->currentUser;
    $revision = $this->prepare($object, $account);
    $allowed = $revision instanceof NodeInterface;
    // The bulk form only says "No access", so give the editor the reason.
    if (!$allowed) {
      $this->skipped($object, $revision);
    }
    $result = AccessResult::allowedIf($allowed)->setCacheMaxAge(0);
    return $return_as_object ? $result : $allowed;
  }

  /**
   * {@inheritdoc}
   */
  public function execute($entity = NULL) {
    // Prepared again: publishing an earlier row may have changed this one.
    $revision = $this->prepare($entity, $this->currentUser);
    if (!$revision instanceof NodeInterface) {
      $this->skipped($entity, $revision);
      return;
    }

    $revision->setRevisionCreationTime($this->time->getRequestTime());
    $revision->setRevisionUserId($this->currentUser->id());
    $revision->setRevisionLogMessage('Bulk moderation action.');
    $revision->save();

    if ($this->configuration['state'] === 'published' && $revision->isDefaultTranslation()) {
      $this->reportUnpublishedTranslations($revision);
    }
  }

  /**
   * Builds the new revision, or returns why the page has to be skipped.
   */
  protected function prepare(NodeInterface $node, AccountInterface $account): NodeInterface|TranslatableMarkup {
    $target = $this->configuration['state'];
    $langcode = $node->language()->getId();
    // The bulk form passes the listed revision, which can be older than a
    // pending draft. Use the revision the edit form would load. getActive()
    // falls back to another language if the user cannot view this one, so ask
    // for the row's translation explicitly.
    $latest = $this->entityRepository
      ->getActive('node', $node->id(), ['langcode' => $langcode])
      ->getTranslation($langcode);

    if ($target === 'published' && !array_intersect(self::BULK_PUBLISH_ROLES, $account->getRoles())) {
      return $this->t('only publishers can bulk publish');
    }
    if (!$latest->access('update', $account)) {
      return $this->t('you cannot edit this page');
    }
    if ($target === 'ready_for_coordinated_publication' && $latest->isDefaultTranslation()) {
      return $this->t('this state only applies to translations');
    }
    if (!$latest->hasField('moderation_state')) {
      return $this->t('this content type has no workflow');
    }
    $current = $latest->get('moderation_state')->value;
    if ($current === $target) {
      return $this->t('it is already in that state');
    }
    $targets = array_map(
      fn($transition) => $transition->to()->id(),
      $this->transitionValidation->getValidTransitions($latest, $account)
    );
    if (!in_array($target, $targets, TRUE)) {
      return $this->t('you cannot move it there from "@state"', ['@state' => $current]);
    }

    // Same steps as core's single page moderation form.
    $revision = $this->entityTypeManager->getStorage('node')
      ->createRevision($latest, $latest->isDefaultRevision());
    $revision->set('moderation_state', $target);

    $violations = $revision->validate();
    if ($violations->count()) {
      return $this->t('@field: @message', [
        '@field' => $violations[0]->getPropertyPath(),
        '@message' => strip_tags((string) $violations[0]->getMessage()),
      ]);
    }
    return $revision;
  }

  /**
   * Tells the editor a page was skipped.
   */
  protected function skipped(NodeInterface $node, TranslatableMarkup $reason): void {
    $this->messenger()->addWarning($this->t('Skipped "@title" (@lang): @reason.', [
      '@title' => $node->label(),
      '@lang' => $node->language()->getName(),
      '@reason' => $reason,
    ]));
  }

  /**
   * Warns about translations that did not go live with the default one.
   */
  protected function reportUnpublishedTranslations(NodeInterface $node): void {
    $storage = $this->entityTypeManager->getStorage('node');
    // Check every language: a translation that only exists in a pending
    // revision is not part of the revision that was just published.
    foreach ($this->languageManager->getLanguages() as $langcode => $language) {
      $vid = $langcode === $node->language()->getId()
        ? NULL
        : $storage->getLatestTranslationAffectedRevisionId($node->id(), $langcode);
      if ($vid && $storage->loadRevision($vid)->getTranslation($langcode)->get('moderation_state')->value !== 'published') {
        $this->messenger()->addWarning($this->t('The @lang version of "@title" was not published.', [
          '@lang' => $language->getName(),
          '@title' => $node->label(),
        ]));
      }
    }
  }

}
