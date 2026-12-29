# SoftPro Stagetrace

WordPress release verification for a single site. Save a reference state, deploy your change and compare the result. A quick check is also available for current-state triage. Review the release on a disposable copy before production use.

## First use

1. Install the Free plugin, then open Tools > SoftPro Stagetrace > Settings.
2. Select the intended environment and set the staging hosts to detect. Keep public requests off until you have a list of safe read-only destinations.
3. Record a clean baseline on the site to be checked. Never copy a baseline from a staging domain to production.
4. Verify against the same profile. Check the coverage, resolve findings at their source and repeat. Export reports before reducing retention or deleting the plugin.

### Command line

```sh
wp stagetrace baseline --environment=production --staging-host=stage.example.org
wp stagetrace verify --environment=production --staging-host=stage.example.org --format=json --fail-on=blocker,not-verified
wp stagetrace quick
wp stagetrace status
wp stagetrace map redirects.csv --offline
wp help stagetrace
```

Exit 0 means no selected failing level. Exit 1 indicates an execution or input problem, 2 a blocker, 3 a selected warning and 4 missing evidence. The default verify policy stops on blockers or missing evidence. Keep CLI JSON private. Use admin exports for redaction. Resume or cancel a stalled run with the corresponding CLI command.

## Data and scope

Read [readme.txt](readme.txt) before enabling HTTP. Checks sample content, internal routes, cached copies of key URLs and webhook states. They do not measure webhook delivery, search engine indexing or an entire CDN. Purge every page cache as the last step of a release, then verify. HTTP requires supported DNS, WordPress Requests with cURL, public IPv4 and approved origins. Only use non-sensitive public URLs you control.

The single-site worker stores its own non-autoloaded options. Checkpoints use a database advisory lock. The dashboard, WP-Cron and WP-CLI use the same release job. A settings change may require a new baseline. A 0.2 baseline does not provide the new evidence.

## Developer checks

```sh
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse --memory-limit=1G --no-progress
vendor/bin/phpcs --parallel=1
git archive --prefix=softpro-stagetrace/ --format=zip -o ../free.zip HEAD
```

Archive only from a reviewed commit. The Docker suite in tests/acceptance follows the 0.3 workflow. Use the disposable-site fixtures in tests/beta only with a fresh local WordPress, an admin user 1, sample content, working rewrites, indexing enabled, outgoing mail intercepted and external requests blocked. They reset Stagetrace and temporarily change test content and settings.

```sh
STAGETRACE_DISPOSABLE=YES wp eval-file tests/beta/acceptance.php
STAGETRACE_DISPOSABLE=YES wp eval-file tests/beta/regressions.php
STAGETRACE_DISPOSABLE=YES wp eval-file tests/beta/release.php
STAGETRACE_DISPOSABLE=YES wp eval-file tests/beta/scale.php
```

Runtime PHP 8.1+, WordPress 6.7+, single-site MySQL or MariaDB. Tested with PHP 8.1 to 8.4, WordPress 6.7 to 7.2 and WooCommerce 11.0 and 11.2. GPL-2.0-or-later.
