# Release notes

## 0.3.1

First release. Corrections since the candidate 0.3.0:

- A page that a cache still holds from before the release is not verified. The release counts from the end of the baseline, because the requests of the baseline fill page caches too. Stagetrace reads the files of WP Rocket and, for key URLs, the `Age` header of a CDN or proxy. Any other page cache (`WP_CACHE`) gives a warning that can be accepted after a purge.
- A page without `</html>` is reported. If the page was complete in the baseline this is a blocker: a PHP error after the first output answers 200 and cuts the page off.
- A redirect map that was checked without requests has the verdict `PASS · FILE ONLY`. The value in JSON stays `pass`, with `mode` `offline`.
- A page counts as evidence only when the HTML parser has read it to its end. The parser of recent systems (libxml 2.13 and later) drops all text after a byte that is not UTF-8, every version stops at 256 nested elements, and the missing part used to be ignored without a word.
- Up to 2 MiB of a page are read. The limit used to be 512 KiB, which ordinary pages of a shop or a page builder exceed because of their inline styles. A page that cannot be read now has a reason: too large, incomplete, compressed, empty or no HTML. Its status, its redirect and a `noindex` in its header are reported all the same.
- A database row with more than 512 KiB of text is reported only when it holds a staging host. Before, one large row without any trace of staging, for example a cache of another plugin in the options, made every check "not verified".
- All files of the WP Rocket cache are compared, for up to ten seconds. Before, a cache with more than 5,000 files was "not verified".
- A quick check knows no release time, so it does not compare the cache of WP Rocket and says so in the coverage. Before, it could never pass on a site with that cache.
- A redirect to an address outside the confirmed scope is an answer. It is still not followed and still not verified, but three of them no longer stop a check or a redirect map as if the server had refused.
- A robots tag counts wherever the page has it. A PHP notice or a stray tag above the document pushes it out of the head, where Google still obeys it. Such a `noindex` used to be missed.
- A canonical with a query is no longer taken for the address without it. On a site with plain permalinks `/?page_id=2` is accepted as the right canonical. Reports show any other query as `?…`.
- A release label is cut after 100 characters, not in the middle of a letter. Such a label used to end in "Persistence failed.".
- A Location header or a canonical with bytes that are not UTF-8 no longer breaks a checkpoint.
- Exports name the table and column of a staging link, also for term data and custom fields. A message with invalid bytes does not stop an export.
- A baseline that ends with a blocker or an unverified check is never used. The page and `wp stagetrace baseline` say so at once. Before, only the next `verify` failed, after the release.
- `wp stagetrace resume` says why a check did not finish. The message about a missing baseline names everything that it depends on.

Record a new baseline after the update.

## 0.3.0 candidate

Record a baseline and verify the site after a release. Scans advance in small batches in the dashboard, scheduled worker or CLI. Configure the intended environment, staging hosts, approved key pages and retention. Incomplete evidence has its own verdict. JSON and CSV downloads omit raw evidence.

Since 0.3.0-beta.2, the scanner recognises more escaped staging URLs. Missing custom columns and configured but unrequested key pages are unverified. HTTP checks stop after repeated refusals. An unsuccessful report index write rolls back its item. Exports handle more address formats. The CLI accepts --environment and settings accept 200 for a status-only check.

Before upgrading, export any needed reports, back up the database and plugin folder and finish or cancel active jobs. After upgrading, review Settings and record a fresh baseline. To roll back, deactivate the plugin and restore the previous plugin folder and its compatible plugin data from the same backup on a test copy. Avoid overwriting unrelated live data. Uninstall deletes plugin data.

## 0.2.0

Initial pilot with local release checks and redirect-map commands.
