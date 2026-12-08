<?php

/**
 * @file
 * Self-check for the bulk moderation actions. Local only: it creates content.
 *
 * Run: drush php:script modules/custom/yukon_moderation/scripts/check_bulk_moderation.php
 */

use Drupal\node\Entity\Node;
use Drupal\system\Entity\Action;
use Drupal\user\Entity\User;

$storage = \Drupal::entityTypeManager()->getStorage('node');
$switcher = \Drupal::service('account_switcher');
$messenger = \Drupal::messenger();
$cleanup = [];
$failed = 0;

$user = function (string $role) use (&$cleanup) {
  $account = User::create(['name' => "bulk_check_$role", 'status' => 1, 'roles' => [$role]]);
  $account->save();
  return $cleanup[] = $account;
};
$publisher = $user('publisher');
$translator = $user('translator');
$editor = $user('editor');

// Copy required field values from an existing page, so validation passes.
$required = [];
$ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'basic_page')
  ->condition('status', 1)->sort('changed', 'DESC')->range(0, 20)->execute();
foreach ($storage->loadMultiple($ids) as $existing) {
  $fields = array_filter($existing->getFieldDefinitions(), fn($field) => $field->isRequired() && str_starts_with($field->getName(), 'field_'));
  if (!array_filter(array_keys($fields), fn($name) => $existing->get($name)->isEmpty())) {
    foreach (array_keys($fields) as $name) {
      $required[$name] = $existing->get($name)->getValue();
    }
    break;
  }
}

// Workbench Access: put the test accounts on the page's editorial team.
$scheme = \Drupal::entityTypeManager()->getStorage('access_scheme')->load('team');
foreach ([$publisher, $translator, $editor] as $account) {
  \Drupal::service('workbench_access.user_section_storage')
    ->addUser($scheme, $account, [$required['field_yukon_editorial_team'][0]['target_id']]);
}

$page = function (string $title, string $state, ?string $fr_state = NULL) use ($storage, &$cleanup, $required) {
  $node = Node::create(['type' => 'basic_page', 'title' => $title, 'moderation_state' => $state] + $required);
  $node->save();
  $cleanup[] = $node;
  if ($fr_state) {
    $fr = $storage->createRevision($storage->load($node->id())->addTranslation('fr', ['title' => "$title FR"] + $node->toArray()), FALSE);
    $fr->set('title', "$title FR")->set('moderation_state', $fr_state);
    $fr->save();
  }
  return $node->id();
};

// Runs an action the way the bulk form does: with the listed (default) revision.
$run = function (string $action, $account, int|string $nid, string $langcode = 'en') use ($storage, $switcher, $messenger) {
  $storage->resetCache();
  $messenger->deleteAll();
  $switcher->switchTo($account);
  $plugin = Action::load("yukon_moderation_$action")->getPlugin();
  $row = $storage->load($nid)->getTranslation($langcode);
  if ($plugin->access($row, $account)) {
    $plugin->execute($row);
  }
  $switcher->switchBack();
  $storage->resetCache();
  return implode(' | ', array_map('strip_tags', array_map('strval', $messenger->all()['warning'] ?? [])));
};

$state = function ($nid, $langcode = 'en') use ($storage) {
  $storage->resetCache();
  $vid = $storage->getLatestTranslationAffectedRevisionId($nid, $langcode);
  return $storage->loadRevision($vid)->getTranslation($langcode)->get('moderation_state')->value;
};
$live = function ($nid, $langcode = 'en') use ($storage) {
  $storage->resetCache();
  $node = $storage->load($nid)->getTranslation($langcode);
  return [$node->isPublished(), $node->label()];
};
$check = function (string $label, bool $ok, string $detail = '') use (&$failed) {
  $failed += $ok ? 0 : 1;
  print ($ok ? 'PASS ' : 'FAIL ') . $label . ($detail ? "  [$detail]" : '') . "\n";
};

try {
  $nid = $page('Check ready', 'ready_to_publish');
  $msg = $run('publish', $editor, $nid);
  $check('editor cannot publish', $state($nid) === 'ready_to_publish', $msg);
  $msg = $run('publish', $translator, $nid);
  $check('translator cannot bulk publish', $state($nid) === 'ready_to_publish', $msg);
  $msg = $run('publish', $publisher, $nid);
  $check('publisher publishes', $live($nid)[0], $msg);
  $msg = $run('publish', $publisher, $nid);
  $check('already published is skipped', str_contains($msg, 'already'), $msg);

  $draft = $storage->createRevision($storage->load($nid), FALSE);
  $draft->set('title', 'Check ready NEW')->set('moderation_state', 'draft');
  $draft->save();
  $run('publish', $publisher, $nid);
  $check('newer draft goes live, not the old version', $live($nid) === [TRUE, 'Check ready NEW'], $live($nid)[1]);

  $nid = $page('Check both', 'draft', 'ready_for_coordinated_publication');
  $msg = $run('publish', $publisher, $nid);
  $check('English publishes', $live($nid)[0], $msg);
  $check('ready French publishes with it', $live($nid, 'fr')[0] && $state($nid, 'fr') === 'published', $state($nid, 'fr'));

  $run('archive', $publisher, $nid);
  $check('archive takes French too', $state($nid) === 'archived' && $state($nid, 'fr') === 'archived');

  $nid = $page('Check frdraft', 'draft', 'draft');
  $msg = $run('publish', $publisher, $nid);
  $check('French draft stays unpublished and is reported', $state($nid, 'fr') === 'draft' && str_contains($msg, 'was not published'), 'fr=' . $state($nid, 'fr') . ' ' . $msg);

  // Live page, new English draft, French added for the first time and marked ready.
  $nid = $page('Check states live', 'published');
  $draft = $storage->createRevision($storage->load($nid), FALSE);
  $draft->set('moderation_state', 'draft');
  $draft->save();
  $storage->resetCache();
  $fr = $storage->createRevision($storage->load($nid)->addTranslation('fr', $storage->load($nid)->toArray()), FALSE);
  $fr->set('title', 'Check live FR')->set('moderation_state', 'ready_for_coordinated_publication');
  $fr->save();
  $msg = $run('publish', $publisher, $nid);
  $storage->resetCache();
  // Existing behaviour, same as publishing one page: French that has never been
  // part of the live page is not picked up. It must at least be reported.
  $check('first-time French on a live page is reported', $state($nid, 'fr') === 'ready_for_coordinated_publication' && str_contains($msg, 'was not published'), $msg);

  // The yearly update case: both languages live, both get new text.
  $nid = $page('Check both live', 'draft', 'ready_for_coordinated_publication');
  $run('publish', $publisher, $nid);
  foreach (['en' => 'draft', 'fr' => 'ready_for_coordinated_publication'] as $langcode => $to) {
    $storage->resetCache();
    $new = $storage->createRevision($storage->load($nid)->getTranslation($langcode), FALSE);
    $new->set('title', "NEW $langcode")->set('moderation_state', $to);
    $new->save();
  }
  $run('publish', $publisher, $nid);
  $check('update to live page publishes both new versions', $live($nid) === [TRUE, 'NEW en'] && $live($nid, 'fr') === [TRUE, 'NEW fr'], $live($nid)[1] . ' / ' . $live($nid, 'fr')[1]);

  // Publishing "ready" French before English is live used to loop forever.
  $nid = $page('Check frrow first', 'draft', 'ready_for_coordinated_publication');
  $run('publish', $publisher, $nid, 'fr');
  $check('ready French row can publish before English', $state($nid, 'fr') === 'published' && $state($nid) === 'draft');
  $run('publish', $publisher, $nid);
  $check('English then publishes, French stays live', $live($nid)[0] && $live($nid, 'fr')[0]);

  // A French row must only ever change French.
  $nid = $page('Check frrow', 'draft', 'draft');
  $run('needs_review', $editor, $nid, 'fr');
  $check('French row changes French only', $state($nid, 'fr') === 'needs_review' && $state($nid) === 'draft', 'en=' . $state($nid) . ' fr=' . $state($nid, 'fr'));

  $nid = $page('Check states', 'draft');
  $msg = $run('coordinated', $publisher, $nid);
  $check('coordinated is refused on English', $state($nid) === 'draft', $msg);
  $run('needs_review', $editor, $nid);
  $check('submit for review', $state($nid) === 'needs_review');
  $run('ready_to_publish', $editor, $nid);
  $check('submit for publish', $state($nid) === 'ready_to_publish');
  $msg = $run('archive', $publisher, $nid);
  $check('cannot archive unpublished', $state($nid) === 'ready_to_publish', $msg);
}
finally {
  foreach (array_reverse($cleanup) as $entity) {
    $entity->delete();
  }
}

print $failed ? "$failed FAILED\n" : "All passed\n";
