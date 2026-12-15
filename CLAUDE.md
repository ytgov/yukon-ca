# yukon-ca

Drupal 11 site for Yukon.ca. Local dev via ddev (`ddev composer`, `ddev drush`, etc.).

## Layout

- Custom modules: `docroot/modules/custom/` (`yukon_base`, `yukon_department`, `yukon_hss_job_listings`, `yukon_moderation`, `yukon_sso`, `yukon_taxonomy`, `yukon_w3_custom`, `goy_wildfire_low_bandwidth`)
- Custom theme: `docroot/themes/custom/yukonca_glider`
- Drupal core is pinned to an exact version in `composer.json`, deliberately, so `composer update` can't silently move it. Why and how to bump: [docs/security-updates.md](docs/security-updates.md).

## Branches

- `main`: production. All PRs target `main`, whatever the type.
- `staging` (UAT) and `staging-test` (TEST server): deployment branches, never PR targets. Merge approved branches into them manually (no PR), one at a time or grouped, with the issue number in the merge commit message. They exist to test all pending PR work together, so resolve conflicts by combining both sides, never dropping one, and check the result for unintended removals.
- Release branches are only for large batches: create `kellett-release-mmm-yy` from `main`, retarget the approved PRs to it, merge them with merge commits, then merge it into `main` with a merge commit (never squash) at deployment. Small releases go straight to `main`. The deployment log ([#975](https://github.com/ytgov/yukon-ca/issues/975)) plus the merge commits document what shipped.

## Deployments

Whenever work is deployed, or made ready to deploy (e.g. merged into `staging`/`staging-test`), remind the user to:

- Log the deployment as a comment on #975.
- For TEST or UAT: explicitly tell the client it's ready for review (email, the PR's source issue, or similar).

Post to #975 only when asked, after the user has seen the text. Format (server is TEST, UAT or PROD; list the PRs, not their issues):

```text
YYYY-MM-DD Deployed to UAT:

- #1234
```

After PROD, the Unison check result is a separate comment: `YYYY-MM-DD Unison log checked after PROD deployment: no errors for yukon.ca (yukon-ca-d10).`, with any errors quoted.

## Coding conventions

- PHP follows Drupal coding standards (`ddev exec vendor/bin/phpcs --standard=phpcs.xml.dist <files>`). E.g. no inline fully-namespaced class references (`\Drupal\Core\Form\FormStateInterface`); add a `use` statement.
- FontAwesome uses `method: webfonts` (`config/default/fontawesome.settings.yml`): render icons as `<i class="fas fa-icon-name" aria-hidden="true"></i>`, never inline `<svg>`, which silently loses its sizing CSS.
- Deploy with `drush deploy` unless a release needs the steps run separately. Put post-config-import data changes in deploy hooks (`MODULE.deploy.php`).

## Pull requests

- Never use closing keywords (`closes`, `fixes`, `resolves`) in PR bodies, titles or commit messages, only `refs #NNN`. Issues are closed manually after UAT sign-off.
- Routine fixes/features: title `Kellett - refs #NNN: short description`, body with `## What's Included` and `## Deployment Steps` (see recent merged PRs).
- Drupal core/contrib security updates: branch `security-updates`, follow [docs/security-updates.md](docs/security-updates.md), and use [docs/security-update-pr-template.md](docs/security-update-pr-template.md) for the PR body (full package update list and raw `composer audit` output).
- Every PR's `## Deployment Steps` must end with the PROD-only Unison sync check (the security template includes it), since a deploy can break sync between `cms-prd-web01` and `-web02`: after the day's PROD deployments, run `sudo tail -f /var/www/.unison/unison.log` on a prod web server. Expect an entry every minute ending `Synchronization complete at HH:MM:SS  (N items transferred, 0 skipped, 0 failed)`; if there are errors or many `failed`, tell Lee O'Mara or Dave Rogers.
