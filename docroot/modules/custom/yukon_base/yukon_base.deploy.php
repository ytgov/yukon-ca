<?php

/**
 * @file
 * Post-deployment hooks, run by `drush deploy` after config import.
 */

use Drupal\Core\Cache\Cache;
use Drupal\paragraphs\Entity\Paragraph;

/**
 * Normalize Call to action link values (refs #1055).
 *
 * Changes the default (published) revision of each paragraph and, when it is
 * different, the newest revision (an unpublished draft), so a draft doesn't
 * bring the old values back when it is published. Older revisions are left.
 * - No scheme ("example.com"): prefix https://.
 * - Site path, with or without "internal:" and with or without an /en or /fr
 *   prefix (the editor workaround for the broken entity: links): when it
 *   resolves to a node, store entity:node/NID so it survives alias changes.
 *   Query string and fragment are kept.
 * - Anything else (external URLs, entity:, unresolvable paths) is left alone;
 *   unresolvable site paths are listed in the output for manual follow-up.
 */
function yukon_base_deploy_1055_normalize_cta_links() {
  $alias_manager = \Drupal::service('path_alias.manager');
  $ids = \Drupal::entityQuery('paragraph')
    ->accessCheck(FALSE)
    ->condition('type', 'call_to_action')
    ->execute();

  $fixed = [];
  $manual = [];
  $storage = \Drupal::entityTypeManager()->getStorage('paragraph');
  $revisions = [];
  foreach (Paragraph::loadMultiple($ids) as $paragraph) {
    $revisions[] = $paragraph;
    $latest_id = $storage->getLatestRevisionId($paragraph->id());
    if ($latest_id && $latest_id != $paragraph->getRevisionId()) {
      $revisions[] = $storage->loadRevision($latest_id);
    }
  }

  foreach ($revisions as $paragraph) {
    if ($paragraph->get('field_link')->isEmpty()) {
      continue;
    }
    $old = $paragraph->get('field_link')->uri;
    $new = $old;

    if (preg_match('~^(?:internal:)?(/[^?#]*)([?#].*)?$~', $old, $m)) {
      $path = $m[1];
      $suffix = $m[2] ?? '';
      $langcode = $paragraph->language()->getId();
      if (preg_match('~^/(en|fr)(/.*)?$~', $path, $lang_match)) {
        $langcode = $lang_match[1];
        $path = $lang_match[2] ?: '/';
      }
      $system_path = $alias_manager->getPathByAlias($path, $langcode);
      if (preg_match('~^/node/(\d+)$~', $system_path, $node_match)) {
        $new = 'entity:node/' . $node_match[1] . $suffix;
      }
      elseif ($path !== '/') {
        $manual[$paragraph->id() . ' ' . $old] = $paragraph->id() . ' ' . $old;
      }
    }
    elseif (!preg_match('~^[a-z][a-z0-9+.-]*:~i', $old) && !preg_match('~^[#?]~', $old)) {
      $new = 'https://' . $old;
    }

    if ($new !== $old) {
      $paragraph->get('field_link')->uri = $new;
      $paragraph->setNewRevision(FALSE);
      // Don't bump "changed" or run translation side effects.
      $paragraph->setSyncing(TRUE);
      $paragraph->save();
      $fixed[] = $paragraph->id() . ($paragraph->isDefaultRevision() ? '' : ' (draft)');
    }
  }

  return 'Updated ' . count($fixed) . ' Call to action links. Needs manual fix (no matching page): ' . ($manual ? implode('; ', $manual) : 'none');
}

/**
 * Back-fill empty untranslatable boolean fields (refs #1234).
 */
function yukon_base_deploy_backfill_untranslatable_booleans() {
  require_once __DIR__ . '/scripts/backfill-untranslatable-booleans.php';
  $inserted = yukon_base_backfill_untranslatable_booleans();
  return t('Inserted @count missing boolean field values.', ['@count' => $inserted]);
}

/**
 * Repair opening and closing times left unconverted by the migration.
 *
 * The data table holds seconds after midnight, but the revision table, which
 * pages load, can still hold the source HHMM value, 9 hours ahead. Only values
 * matching that conversion exactly are changed (refs #1221).
 */
function yukon_base_deploy_repair_opening_times() {
  $database = \Drupal::database();
  $counts = [];

  foreach (['field_opening_time', 'field_closing_time'] as $field) {
    $column = $field . '_value';
    $query = $database->select("paragraph_revision__$field", 'r');
    $query->join("paragraph__$field", 'd', 'd.entity_id = r.entity_id AND d.revision_id = r.revision_id AND d.langcode = r.langcode AND d.delta = r.delta');
    $query->fields('r', ['entity_id', 'revision_id', 'langcode', 'delta']);
    $query->addField('r', $column, 'old');
    $query->addField('d', $column, 'new');
    $query->where("r.$column <> d.$column");

    $counts[$field] = 0;
    foreach ($query->execute() as $row) {
      $seconds = intdiv($row->old, 100) * 3600 + ($row->old % 100) * 60;
      if ($row->old >= 2400 || $row->old % 100 >= 60 || ($seconds - 32400 + 86400) % 86400 !== (int) $row->new) {
        continue;
      }
      $counts[$field] += $database->update("paragraph_revision__$field")
        ->fields([$column => $row->new])
        ->condition('entity_id', $row->entity_id)
        ->condition('revision_id', $row->revision_id)
        ->condition('langcode', $row->langcode)
        ->condition('delta', $row->delta)
        ->execute();
    }
  }

  // Direct writes bypass the entity API, so clear what it would have cleared.
  \Drupal::entityTypeManager()->getStorage('paragraph')->resetCache();
  $french = _yukon_base_copy_english_times_to_french();
  Cache::invalidateTags(['rendered']);

  return sprintf('Repaired %d opening and %d closing times; copied English times to %d French rows.', $counts['field_opening_time'], $counts['field_closing_time'], $french);
}

/**
 * Replaces French times that were never converted with the English ones.
 *
 * French pages have their own paragraphs, so rows are paired by position, and
 * only where both languages list the same number of days.
 *
 * @return int
 *   The number of French rows changed.
 */
function _yukon_base_copy_english_times_to_french() {
  $etm = \Drupal::entityTypeManager();
  /** @var \Drupal\Core\Entity\RevisionableStorageInterface $storage */
  $storage = $etm->getStorage('paragraph');
  $fields = ['field_opening_time', 'field_closing_time'];
  // Unconverted values are small HHMM numbers; real times are 02:46 or later.
  $unconverted = fn($value) => $value > 0 && $value < 10000;
  $load = function ($item, string $langcode) use ($storage) {
    /** @var \Drupal\paragraphs\ParagraphInterface|null $paragraph */
    $paragraph = $item ? $storage->loadRevision($item->target_revision_id) : NULL;
    return $paragraph && $paragraph->hasTranslation($langcode) ? $paragraph->getTranslation($langcode) : $paragraph;
  };
  $changed = 0;

  foreach ($etm->getStorage('node')->loadByProperties(['type' => 'directory_records_places']) as $node) {
    /** @var \Drupal\node\NodeInterface $node */
    if (!$node->hasTranslation('fr')) {
      continue;
    }
    $english_days = $node->getUntranslated()->get('field_opening_times');
    $french_days = $node->getTranslation('fr')->get('field_opening_times');
    if (count($english_days) !== count($french_days)) {
      continue;
    }
    foreach ($french_days as $day => $french_item) {
      $french_day = $load($french_item, 'fr');
      $english_day = $load($english_days->get($day), 'en');
      // Other paragraph types in this field have no time rows.
      if (!$french_day?->hasField('field_opening_time_paragraph') || !$english_day?->hasField('field_opening_time_paragraph')) {
        continue;
      }
      foreach ($french_day->get('field_opening_time_paragraph') as $delta => $item) {
        $french = $load($item, 'fr');
        $english = $load($english_day->get('field_opening_time_paragraph')->get($delta), 'en');
        if (!$french || !$english || !array_filter($fields, fn($field) => $unconverted($french->get($field)->value))) {
          continue;
        }
        if (array_filter($fields, fn($field) => $english->get($field)->value === NULL || $unconverted($english->get($field)->value))) {
          continue;
        }
        foreach ($fields as $field) {
          $french->set($field, $english->get($field)->value);
        }
        $french->save();
        $changed++;
      }
    }
  }

  return $changed;
}

/**
 * Copy English image/video into existing French block translations (#1247).
 *
 * The media fields became translatable, so French translations that used to
 * inherit the English value would otherwise show nothing. Handles the default
 * revision and, when different, the newest revision (a draft). Translations
 * that already have a value are skipped, so it is safe to re-run.
 */
function yukon_base_deploy_1247_copy_media_to_french() {
  $fields = [
    'text_and_image' => 'field_image',
    'full_width_image' => 'field_image',
    'video' => 'field_video',
    'video_and_text' => 'field_video',
  ];
  $storage = \Drupal::entityTypeManager()->getStorage('paragraph');
  $copied = 0;
  foreach ($fields as $type => $field) {
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', $type)->execute();
    foreach ($storage->loadMultiple($ids) as $paragraph) {
      $revisions = [$paragraph];
      $latest_id = $storage->getLatestRevisionId($paragraph->id());
      if ($latest_id && $latest_id != $paragraph->getRevisionId()) {
        $revisions[] = $storage->loadRevision($latest_id);
      }
      foreach ($revisions as $revision) {
        if (!$revision->hasTranslation('fr')) {
          continue;
        }
        $source = $revision->getUntranslated();
        $french = $revision->getTranslation('fr');
        if ($source->get($field)->isEmpty() || !$french->get($field)->isEmpty()) {
          continue;
        }
        $french->set($field, $source->get($field)->getValue());
        $revision->setNewRevision(FALSE);
        // Don't bump "changed" or run translation side effects.
        $revision->setSyncing(TRUE);
        $revision->save();
        $copied++;
      }
    }
  }
  return 'Copied English media into ' . $copied . ' French block translation revisions.';
}

/**
 * Replace the missing wetkit_wysiwyg_text format on Quick facts (refs #1252).
 *
 * The format no longer exists, so any revision still using it renders empty.
 * Safe to re-run.
 */
function yukon_base_deploy_1252_fix_quick_facts_format() {
  $db = \Drupal::database();
  $total = 0;
  foreach (['paragraph__field_facts', 'paragraph_revision__field_facts'] as $table) {
    $total += $db->update($table)
      ->fields(['field_facts_format' => 'full_html'])
      ->condition('field_facts_format', 'wetkit_wysiwyg_text')
      ->execute();
  }
  Cache::invalidateTags(['paragraph_view']);
  return "Updated $total Quick facts rows to full_html.";
}
