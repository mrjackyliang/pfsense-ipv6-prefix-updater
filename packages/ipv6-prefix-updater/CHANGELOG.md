# pfsense-pkg-ipv6-prefix-updater

## 2.1.16 - 2027-01-02

### UPDATED
- Nova 0.71.2 and `@cbnventures/docusaurus-preset-nova` 0.71.2, and updated documentation UI and error-page translations across all 17 non-English locales.

### FIXED
- The CLI now reports localized usage errors (exit code 64) when `--migrate-legacy` is combined with `--dry-run`, `--accept-current-prefix`, or `--interface`, or when `--interface` is used without `--accept-current-prefix`.

## 2.1.15 - 2027-01-01

### UPDATED
- Nova 0.71.1 and `@cbnventures/docusaurus-preset-nova` 0.71.1.

## 2.1.14 - 2026-12-26

### UPDATED
- The documentation site now serves project-specific Privacy Policy (`/privacy/`) and Terms of Use (`/terms/`) addenda in the footer and cookie window, replacing `/website-privacy/` with a redirect to `/privacy/`.
- Nova 0.70.2 and `@cbnventures/docusaurus-preset-nova` 0.70.2.

## 2.1.13 - 2026-12-25

### UPDATED
- Nova 0.70.1 and `@cbnventures/docusaurus-preset-nova` 0.70.1, removing the hardcoded CookieGate privacy policy date so the documentation site reads it from the Website Privacy Addendum.
- Local Nova linking script (`scripts/link-nova.mjs`) and conventions now support `NOVA_SKIP_LINK=1` to test against published npm packages.

## 2.1.12 - 2026-12-22

### UPDATED
- Nova 0.70.0 and `@cbnventures/docusaurus-preset-nova` 0.70.0, so the documentation site serves its own fonts instead of loading them from Google Fonts, and GitHub workflows now stop with a clear error when a required secret or variable is empty.
- Tests now report code coverage with a 75% minimum and run once per check instead of twice, and the publish workflow writes a coverage badge.

### ADDED
- The cookie window on the documentation site now links to a Website Privacy Addendum that explains what the site collects and how to change your choice.

## 2.1.11 - 2026-12-17

### UPDATED
- Nova 0.66.0 and `@cbnventures/docusaurus-preset-nova` 0.66.0 for CookieGate 2.0.0 compatibility on the documentation site.

## 2.1.10 - 2026-12-17

### FIXED
- IPv6 Prefix Updater now removes update temp files that an interrupted save left behind for more than an hour.
- The About tab rechecks GitHub when the saved update check is more than an hour old, so Update to names the newest release. The recheck waits about 10 seconds at most, files no notice, and leaves the next scheduled check to announce the release. If the check is stopped after about 10 seconds, or another check or install is already running, the tab waits 15 minutes before checking again. If the request to GitHub fails, that error is saved as the latest check, so the tab waits an hour. The recheck runs only when the browser reports that the tab was opened from pfSense itself or from a typed address or bookmark, so a link or image on another site can't start it. Browsers that don't send this report skip the recheck; Check Now and the scheduled check still work there. Every GitHub release lookup, including the scheduled check, now gives up after 6 seconds instead of 20, so a slow GitHub answer is saved as a failed check before the About tab stops its recheck. Package downloads still allow 20 seconds.
- The About tab now shows a self-update that stopped partway, including one that stops while the tab is open, as "The update stopped before it finished." instead of a spinner and its last progress message, and stops checking for progress. It also no longer turns the update bar green or red while a self-update is still running, and a finished self-update now shows green even when an earlier update check failed.
- Update checks no longer delete the status of a self-update that is still running, so the About tab keeps showing its progress. A self-update that stopped partway, for example after a reboot, no longer hides Check Now, even when update checks are set to Never. Clicking Check Now, the next scheduled check, or the check when the About tab opens clears the stopped update. It counts as succeeded when pfSense already reports the new version, and as failed otherwise. After a failure, Update to is offered again so you can retry.

## 2.1.9 - 2026-12-16

### UPDATED
- Nova 0.65.0 and `@cbnventures/docusaurus-preset-nova` 0.65.0, refreshing the Docker health check conventions.

### ADDED
- The documentation site shows a CookieGate cookie consent banner, and its Google Analytics and Microsoft Clarity tracking follows the visitor's consent choices.

## 2.1.8 - 2026-12-12

### UPDATED
- Documentation dependency `glob` to 15.0.3.
- Nova 0.62.1 and `@cbnventures/docusaurus-preset-nova` 0.62.1, refreshing GitHub publish workflows, documentation conventions, and the 60-minute publish workflow timeout.

## 2.1.7 - 2026-12-09

### UPDATED
- Nova 0.61.1, which points the support request form at the `SPONSOR_EXEMPT` file and refreshes GitHub workflows, ignore rules, and repository conventions.

## 2.1.6 - 2026-11-27

### UPDATED
- The documentation site now loads Google Analytics and Microsoft Clarity directly instead of through Google Tag Manager and has its own fonts and colors, and the project uses Nova 0.54.0.

## 2.1.5 - 2026-11-21

### UPDATED
- Nova 0.49.0, which type-checks the package's scripts and tests without `skipLibCheck` and keeps error stack traces on one line in non-interactive output such as CI logs.
- Package Manager listing and package description, which now match the project's short and long descriptions.
- pfSense configuration, notice, and cron calls in the lifecycle hooks, CLI, update checks, and Fields tab, which now all go through the platform adapter, while GitHub release checks and downloads go through their own release-source and HTTP adapters. The package check fails when any other file makes those calls directly.

## 2.1.4 - 2026-11-19

### FIXED
- Check for Updates offers a new version only once its package, checksum, and signature are attached to the release, so Update never fails while a release is still being built.

## 2.1.3 - 2026-11-18

### UPDATED
- A manual Check for Updates on the About tab files no notice, since the About tab already shows the result, and later scheduled checks don't announce that version again.

### FIXED
- The configuration-restore recovery job calls system tools by full path, logs under ipv6-prefix-updater-restore-heal, keeps the About tab's verified update for offline reinstalls, and never starts a second run while one is still working.
- Check for Updates on the About tab works while a prefix update runs instead of failing with "Another package operation is already running", and an update installed from the About tab waits for that prefix update to finish.

## 2.1.2 - 2026-11-18

### UPDATED
- The About tab's tested releases include pfSense CE 2.9.1 and pfSense Plus 26.07.1, which both passed install, update, a prefix change, and removal end to end.

### FIXED
- A full configuration restore no longer leaves pfSense's false "has been removed" notice behind: on the same firewall IPv6 Prefix Updater replaces it with a notice that the package and its settings are unchanged, and on a new firewall it reinstalls itself within 15 minutes from its checksum-verified release.

## 2.1.1 - 2026-11-17

### FIXED
- An update installed from the About tab now shows as installed once pfSense reports the new version, instead of spinning on "Installing version" when the install replaced the package before the update could finish.

## 2.1.0 - 2026-11-17

### UPDATED
- The product name is now IPv6 Prefix Updater for pfSense, while the pfsense-ipv6-prefix-updater package and repository identifiers stay the same.
- Installation and updates use the same pkg add -f command, which replaces an installed release and still installs when the package is not present.

### FIXED
- The port's maintainer email address is corrected, and the package information now links to the project homepage.
- pfSense upgrades no longer remove the package, which is now marked vital so pfSense keeps it installed; remove it with pkg delete -f.
- Release packages now install on every supported pfSense release, including pfSense CE 2.9.0 and pfSense Plus 26.07, because one package is built for any FreeBSD version.

### ADDED
- An About tab with the package version, project links, the pfSense releases it was tested on, and ways to support the project.
- Update checks on a Daily, Weekly (default), Monthly or Never schedule that raise a pfSense notification, optionally sent through remote notification channels, and an Update button on the About tab that installs the latest release after checking its SHA-256 and, when the package carries a release signing key, its signature.

## 2.0.1 - 2026-11-02

### FIXED
- WebGUI icons no longer go missing on current pfSense releases, while pfSense 2.7.2 compatibility is retained.

## 2.0.0 - 2026-11-02

### ADDED
- A native installable pfSense IPv6 prefix updater package with binary host-bit preservation, updates for aliases, static interfaces, virtual IPs, IPsec, OpenVPN, and WireGuard, backup-aware writes, locking, state verification, targeted service reloads, notifications, dry runs, a settings and status WebGUI, and executable failure-path tests.
- Package-owned WebGUI, command, validation, status, notification, and runtime translations for all 18 pfSense language choices.
- Automatic migration from the version 1.x script on install, which turns its Cron entries into monitored interfaces, keeps its saved prefixes as baselines, imports its backups, and deletes its files, plus a Cleanup tab that lists every leftover with a Clean Up Now action.
- Several monitored interfaces in one settings form, checked together in one run with a single backed-up configuration write and a per-interface Last Run table on the Status tab.
- An Accept Current Prefix action on the Status tab that, after confirmation, records the active prefix as the new baseline without scanning or changing approved fields.
- A Backups tab that keeps the package's own root-only copies of config.xml from before each prefix update, with download and delete actions. The copies and the package state live in /cf/conf/ipv6-prefix-updater, so RAM-disk reboots and package removal keep them.
- Updates for DHCPv6 server ranges, static mappings, and DNS and NTP servers, router advertisement DNS servers and subnets, DNS Resolver and DNS Forwarder host overrides, firewall rule addresses, and port forward, outbound NAT, 1:1 NAT, and NPt addresses, each reloading only the service it belongs to.
- A Fields tab that lists every address inside the monitored prefixes with a checkbox per field group, single-field exceptions that follow their entry instead of its list position, search and filters, Auto-select and Clear All actions, and an Other Settings group for gateways, static routes, remote VPN values, descriptions, and every other address, which stays off until a field in it is ticked.
- Opt-in updates for other packages' settings, which apply the owning package's settings again after the verified write and report a section without an installed owner or a failed re-apply without undoing the change.
- Dry runs and command output show the exact old and new address of each field, and the Status tab's Last Run has Packages and Skipped Fields rows.

## 1.1.1 - 2026-04-21

### UPDATED
- Added a compatibility layer to `update.php` so the script runs on pfSense Plus 26.03-RELEASE and later, which use `config_read_file()`, and on pfSense CE and earlier pfSense Plus releases, which use `parse_config()`. The dependency check accepts either function, and the script calls whichever one exists.
- Added wblew to `SPONSOR_EXEMPT`, crediting the pull request #1 fix with an exemption from sponsor-gated support.

## 1.1.0 - 2026-01-18

### UPDATED
- Made prefix handling case-insensitive from end to end (scan, cache, search, replace, and base64), and normalized prefixes to lowercase when they are computed or read.
- Made base64-encoded values such as `custom_options` update too, with case-insensitive replacements and support for base64 blocks wrapped with whitespace.

### FIXED
- The interface scan no longer picks up temporary or deprecated global IPv6 addresses. It now skips them and keeps the first stable global address on each interface.

## 1.0.3 - 2026-01-17

### UPDATED
- Skipped excluded keys such as `revision` during updates, with a notice showing how many locations were skipped.

## 1.0.2 - 2026-01-17

### UPDATED
- Moved the backups and cache out of the script folder, to `/root/pfsense-ipv6-prefix-updater-backups` and `/root/pfsense-ipv6-prefix-updater-cache`, so updating the script keeps them.
- Changed the license from Apache 2.0 to MIT.

### FIXED
- Unique local addresses (ULAs) are no longer detected as global addresses. The interface scan now only accepts addresses in `2000::/3`.

## 1.0.1 - 2024-05-10

### REMOVED
- ANSI terminal coloring is gone from the script's log output.

## 1.0.0 - 2024-01-17

### ADDED
- The `update.php` script, which runs from a Cron package entry with an interface name and prefix length, compares the interface's IPv6 prefix with the cached one, and replaces the old prefix throughout the pfSense configuration, including firewall aliases, static IPs, and IPsec, OpenVPN, and WireGuard addresses.
- A backup of `config.xml` in `/root/pfsense-ipv6-prefix-updater/backups` before each change, a pfSense notification when the prefix changes, and a lock that lets only one copy of the script run at a time.
- An install script that downloads the updater into `/root/pfsense-ipv6-prefix-updater`.
