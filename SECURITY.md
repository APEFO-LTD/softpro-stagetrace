# Reporting a security issue

Please keep reports private. Use the repository's private vulnerability reporting option if enabled. Otherwise contact SoftPro Digital through its contact page and request a private reporting channel. Include the plugin, WordPress and PHP versions and a short description of the affected feature. Do not send production databases, passwords, private scan logs or customer content.

## Scope of verification

The plugin runs locally. Administrators with manage_options can see findings, public URLs and numeric identifiers. Keep access restricted. State and history reside in WordPress options and are included in site backups. Deleting the plugin does not erase backups or previously downloaded reports.

Only enable public HTTP checks for authorised, read-only destinations. A GET request can have side effects on some sites. The network policy requires approved origins and public addresses. Private addresses, authenticated staging, custom ports and JavaScript-only pages need separate testing. Do not weaken network controls to test those pages. Restrict HTTP further with the host's network policy where appropriate.

Never store secrets in labels, URLs, additional fields or acceptance reasons. Use a disposable copy for reproduction. Redaction reduces risk, but review each export before giving it to a third party. WP-CLI JSON is a private diagnostic format.
