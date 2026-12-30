=== SoftPro Stagetrace ===
Contributors: softprodigital
Tags: staging, migration, release, redirects, seo
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compare a WordPress release with a saved baseline. Check staging links, routes, indexing, cached pages and WooCommerce webhook status.

== Description ==

Record a baseline before changing your site. After deployment, run Verify release to see what changed and which checks could not finish. Use Quick check for a stand-alone inspection. A quick check cannot confirm a deployment.

* Search selected content fields for staging hosts in resumable batches.
* Compare internal route samples, rewrite behaviour, WordPress indexing settings and local robots rules.
* Find copies from before the release in the WP Rocket cache and, for the key URLs, at a CDN or proxy that sends an Age header.
* Read the stored state of WooCommerce webhooks. Their delivery requires separate testing.
* Optionally check public key URLs for status, redirects, canonical links and robots directives.
* Review, acknowledge and revoke supported findings. Export redacted JSON or CSV.
* Use WP-CLI to gate releases or validate a redirect CSV offline.

No registration or remote service is required. Checks do not edit site content, flush caches, deliver webhooks or place orders. The plugin writes its own settings, evidence, schedule and job state. Use single-site WordPress with MySQL or MariaDB supporting connection locks. Multisite is unsupported.

= Scope and privacy =

The local scan checks selected fields in posts, post metadata, options, terms, term metadata and supported plugin tables. It excludes many sensitive keys, users, orders and arbitrary tables by default. Fields with a protected name (for example a password or token) are never read into the report: if one of them holds a staging host, only the row numbers are shown and you check it by hand. It cannot certify the entire database. Explicitly added fields must contain non-sensitive public content. A staging host in more than 512 KiB of text is shown by its row number, and you check it by hand. An unsupported schema can produce a not-verified result.

Reports may contain site addresses, public paths, numeric identifiers, software versions, administrator references and acknowledgement reasons. Never enter secrets or personal data. Only administrators with manage_options should have access. Exports reduce detail. Review them before sharing. CLI output is intended for private logs.

Local mode makes no external verification requests. Enabling HTTP or running a network map sends GET requests with the server IP and plugin user agent to the configured origins. A network map may probe a generated missing path. Use only sites you control, public read-only paths and exact origins. Exclude all private, transactional and signed URLs. The remote operator may log requests. HTTP requires supported DNS, cURL and DOM. Up to 2 MiB of a page are read. A refused or incomplete request cannot confirm a page.

The latest ten runs are normally retained for up to 30 days by default. Adjust retention in Settings. Up to 15 additional recent profile baselines may be retained within the same time limit. A paused or failed check can be resumed for one hour, after that start it again. Daily cleanup requires working WP-Cron. Reset clears plugin data. Deactivation pauses work. Deleting the plugin removes its own data.

== Installation ==

1. Upload the ZIP under Plugins > Add Plugin and activate it on a disposable test copy first.
2. Open Tools > SoftPro Stagetrace > Settings. Select the intended environment and enter the staging hosts to find, without schemes or paths.
3. Save settings, record a baseline and inspect Coverage. Verify after the release using the same scope.
4. Review evidence, fix the underlying site issue and repeat the check. Keep the report page open to advance the worker or use WP-Cron or WP-CLI.

== Frequently Asked Questions ==

= How do I check a release from the terminal? =

Run `wp stagetrace baseline --environment=production --staging-host=stage.example.org` and then `wp stagetrace verify --environment=production --staging-host=stage.example.org --format=json`. Replace the example hostname. Alternatively, save the scope in Settings and omit the two scope flags. The default gate fails on a blocker or missing evidence. Use `wp help stagetrace` for additional commands.

= Can I check a redirect spreadsheet without making requests? =

Use `wp stagetrace map redirects.csv --offline` with the columns `old_url,expected_url,expected_status`. Omit `--offline` only when authorised to make HTTP requests.

= My site has a page cache. What do I need to know? =

Purge every page cache as the last step of a release and verify after that. While WP Rocket, a CDN or a proxy still holds an older copy of a key URL, that page is not verified. The files of other page caches cannot be read. If one is on, you get a warning: purge it, repeat the check and accept the finding. Record the baseline shortly before the release, because a copy made between the two looks new.

= Can I reuse an older baseline? =

Record a fresh baseline after every plugin upgrade. The scope and evidence format have changed.

= Where can I get help? =

Ask in the support forum of this plugin on WordPress.org. Do not post passwords, exports or personal data there.

== Screenshots ==

1. A release that must not go out yet: lost addresses, a site closed to search engines and a link to staging.
2. The same release after the fixes, with the coverage of each check.
3. The scope: environment, staging hosts and the public pages to request.
4. Saved runs and their verdicts.
5. The report on a phone.

== Changelog ==

= 0.3.1 =
* Do not verify a key URL while WP Rocket, a CDN or a proxy still holds a copy from before the release. Warn when a page cache is on that cannot be read.
* Report a page that breaks off before its end, for example after a PHP error.
* Do not verify a page when the HTML parser stops before its end. A byte that is not UTF-8 no longer cuts a page short.
* Read pages of up to 2 MiB. Say why a page could not be read and report its status, its redirect and a noindex header all the same.
* Report a database row with more than 512 KiB of text only when it holds a staging host.
* Compare all files of the WP Rocket cache, not only 5,000. A quick check knows no release time and no longer asks for one.
* Find a noindex tag that a PHP notice or other stray output has pushed out of the page head.
* Compare the query of a canonical link and accept the canonical of a site with plain permalinks.
* Count a redirect outside the confirmed scope as an answer, not as a refusal. It no longer stops the remaining checks.
* Accept release labels of up to 100 characters in any alphabet and addresses with invalid bytes in a header.
* Name the database field of a staging link in exports.
* Add FILE ONLY to the verdict of a redirect map that was checked without requests.
* Say at once when a new baseline cannot be used because it ends with a blocker or an unverified check.
* Say in WP-CLI why a resumed check did not finish and why no baseline fits.

= 0.3.0 =
* Report staging hosts in fields with a protected name, in excluded core tables and in the canonical URL. Report tables that disappeared after the baseline.
* Do not finish a check with evidence older than an hour. Keep the baseline in use and the acceptances of content findings.
* Read robots rules only for all crawlers and for Google. Accept an empty WP Rocket cache folder.
* Wait for a busy worker in WP-CLI and in the open report page. Do more work per cron event.
* Say in a redirect map report when no request was sent or when rows of an interrupted run were reused.
* Add an explicit environment option for WP-CLI. Use 200 for a status-only policy.
* Detect escaped staging links, stop repeated refused requests and protect saved reports on index write failure.
* Mark configured pages as unverified when public requests are disabled. Keep local-only profiles free of key URLs.
* Add saved scope, checkpointed scans, release history, exports and opt-in key page verification.
* Treat missing release evidence as not verified and limit database access to selected fields.

= 0.2.0 =
* Pilot release checks and WP-CLI redirect maps.
