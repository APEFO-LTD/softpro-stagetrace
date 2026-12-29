# Contributing

Use the PHP and WordPress minimum versions in readme.txt. Keep runtime code readable, GPL-compatible and independent of Composer. Submit a small change with synthetic fixtures and run the checks in README.md. For a regression, demonstrate the old result and the corrected result. Include the WordPress, database and PHP versions and document observable changes to the report or CLI exit code.

Use only disposable sites for integration tests. Never commit production content, credentials, private extensions or customer reports. Check git archive against the intended installable file list. Follow SECURITY.md for sensitive issues.

## Code map

Admin/Request validates permissions, nonce and submitted data. Admin/Page and Admin/Export render evidence. Profile defines the scope and fingerprint. Jobs advances local checks, database chunks and opt-in HTTP work. Store owns state, locking, expiry and history. Traces handles the table allowlist and matching. Routing inspects saved rules and route samples. Network handles origin checks and response parsing. RedirectMap parses and validates redirect plans. Cli/Command implements the terminal interface.

Extension callbacks are trusted local PHP. The softpro_stagetrace_profile filter receives the normalised scope and submitted fields. The softpro_stagetrace_document filter receives facts, DOMXPath, links, URL and any checks. The softpro_stagetrace_page_review filter takes job, URL and facts. The softpro_stagetrace_seo_finish filter takes the job. Keep callbacks bounded and local. Return the updated first argument. These internal contracts may change before 1.0.
