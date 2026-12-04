<?php

/**
 * @file
 * Back-fills empty untranslatable boolean fields on translation-enabled nodes.
 *
 * Content created before a non-translatable boolean field was added has no
 * stored value for it. The edit form always submits the unchecked checkbox as
 * 0, which core treats as a change to a non-translatable field, so saving then
 * fails for pages that also have a translation (refs #1234).
 *
 * Runs from yukon_base_deploy_backfill_untranslatable_booleans(), or standalone
 * without a deployment:
 * drush php:script docroot/modules/custom/yukon_base/scripts/backfill-untranslatable-booleans.php
 * It is safe to run repeatedly: it only inserts rows that are missing.
 */

use Drupal\Core\Cache\Cache;

/**
 * Inserts a 0 value wherever an untranslatable boolean field has no row.
 *
 * @return int
 *   Number of rows inserted.
 */
function yukon_base_backfill_untranslatable_booleans(): int {
  $field_manager = \Drupal::service('entity_field.manager');
  $translation_manager = \Drupal::service('content_translation.manager');
  $database = \Drupal::database();
  $storage = \Drupal::entityTypeManager()->getStorage('node');
  $table_mapping = $storage->getTableMapping();

  // Collect the bundles each untranslatable boolean field applies to.
  $bundles_by_field = [];
  foreach (array_keys(\Drupal::service('entity_type.bundle.info')->getBundleInfo('node')) as $bundle) {
    if (!$translation_manager->isEnabled('node', $bundle)) {
      continue;
    }
    foreach ($field_manager->getFieldDefinitions('node', $bundle) as $name => $definition) {
      if (!$definition->getFieldStorageDefinition()->isBaseField() && $definition->getType() === 'boolean' && !$definition->isTranslatable() && !$definition->isComputed()) {
        $bundles_by_field[$name][] = $bundle;
      }
    }
  }

  $inserted = 0;
  foreach ($bundles_by_field as $name => $bundles) {
    $field_storage = $field_manager->getFieldStorageDefinitions('node')[$name];
    $column = $table_mapping->getFieldColumnName($field_storage, 'value');
    $data_table = $table_mapping->getDedicatedDataTableName($field_storage);
    $revision_table = $table_mapping->getDedicatedRevisionTableName($field_storage);
    // Untranslatable values are stored under the node's original language.
    $placeholders = [];
    foreach (array_values($bundles) as $i => $bundle) {
      $placeholders[":bundle$i"] = $bundle;
    }
    $in = implode(', ', array_keys($placeholders));
    $current = $database->prepareStatement("INSERT INTO {{$data_table}} (bundle, deleted, entity_id, revision_id, langcode, delta, $column)
      SELECT n.type, 0, n.nid, d.vid, n.langcode, 0, 0
      FROM {node} n
      INNER JOIN {node_field_data} d ON d.nid = n.nid AND d.langcode = n.langcode
      WHERE n.type IN ($in)
      AND NOT EXISTS (SELECT 1 FROM {{$data_table}} x WHERE x.entity_id = n.nid AND x.langcode = n.langcode)", [], TRUE);
    $revisions = $database->prepareStatement("INSERT INTO {{$revision_table}} (bundle, deleted, entity_id, revision_id, langcode, delta, $column)
      SELECT n.type, 0, r.nid, r.vid, n.langcode, 0, 0
      FROM {node_revision} r
      INNER JOIN {node} n ON n.nid = r.nid
      WHERE n.type IN ($in)
      AND NOT EXISTS (SELECT 1 FROM {{$revision_table}} x WHERE x.revision_id = r.vid AND x.langcode = n.langcode)", [], TRUE);
    foreach ([$current, $revisions] as $statement) {
      $statement->execute($placeholders);
      $inserted += $statement->rowCount();
    }
  }

  // Rows were written directly, so drop cached entities that lack them.
  \Drupal::cache('entity')->deleteAll();
  Cache::invalidateTags(['node_list']);
  $storage->resetCache();

  return $inserted;
}

// Run directly only when invoked as a standalone drush script; during a deploy
// the deploy hook calls the function itself.
if (!function_exists('yukon_base_deploy_backfill_untranslatable_booleans')) {
  echo 'Inserted ' . yukon_base_backfill_untranslatable_booleans() . " rows.\n";
}
