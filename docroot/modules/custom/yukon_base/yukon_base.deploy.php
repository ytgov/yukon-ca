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
  Cache::invalidateTags(['rendered']);

  return sprintf('Repaired %d opening and %d closing times.', $counts['field_opening_time'], $counts['field_closing_time']);
}
