<?php

/**
 * @file
 * Deploy hooks, run by `drush deploy` after database updates and config import.
 */

use Drupal\Core\Cache\Cache;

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
