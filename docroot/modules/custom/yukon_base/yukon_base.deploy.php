<?php

/**
 * @file
 * Deploy hooks, run by `drush deploy` after database updates and config import.
 */

/**
 * Back-fill empty untranslatable boolean fields (refs #1234).
 */
function yukon_base_deploy_backfill_untranslatable_booleans() {
  require_once __DIR__ . '/scripts/backfill-untranslatable-booleans.php';
  $inserted = yukon_base_backfill_untranslatable_booleans();
  return t('Inserted @count missing boolean field values.', ['@count' => $inserted]);
}
