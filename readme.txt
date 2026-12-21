=== G2RD Connector ===
Contributors: sebg2rd
Tags: management, monitoring, multisite, dashboard, agency
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.19.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects this WordPress site to the centralized G2RD WP Manager dashboard (https://wp-manager.g2rd.fr) for inventory, telemetry, events and remote commands.

== Description ==

**G2RD Connector** is the agent-side counterpart of the [G2RD WP Manager](https://wp-manager.g2rd.fr) SaaS dashboard. Once enrolled, it lets your agency centrally manage this site alongside any number of other WordPress installs: inventory of plugins/themes, update status, security findings, real-time event stream, and remote maintenance commands.

= Features =

* **Inventory snapshot** — secure REST endpoint exposing WordPress core, plugins, themes and server info to the manager.
* **Hourly heartbeat** — light telemetry payload (disk usage, active plugin count, user count) sent to your manager instance via WP-Cron. Enabled by default once the site is enrolled; can be turned off in the plugin settings ("Signe de vie horaire").
* **Event stream** — push real-time notifications (user logins, login failures, plugin activations, core/plugin/theme updates, auto-update failures) to the manager. Login failures are sent with a 2-second cap instead of 15, at most 30 per minute. Enabled by default once the site is enrolled; can be turned off in the plugin settings ("Événements en temps réel").
* **Remote commands** — let the manager trigger cache clearing, update checks, core/plugin/theme updates and database maintenance (delete spam comments, delete post revisions, empty trash, delete expired transients, optimize database) remotely, and, since 1.18, read the release notes of a plugin or theme update the way WordPress' "View version details" link does, and protect a WordPress update (health check, then automatic return to the previous version, downloaded again from wordpress.org, when the update breaks the site and did not change the database; that previous version can also be put back on request for a limited time; after such a return, WordPress' automatic updates do not reinstall the removed version until a newer one is released). Enabled by default once the site is enrolled; can be turned off in the plugin settings ("Commandes à distance").
* **Direct login from the manager** — the manager can open this site's dashboard without a password, through a signed one-time link valid for one minute, for staff whose manager account uses two-factor authentication. On by default; can be turned off in the plugin settings ("Allow direct login from G2RD").
* **Optional PHP error monitoring** — when turned on for this site (off by default), PHP fatal errors raised after the plugin has loaded are kept 7 days, with their message filtered on the site, and sent to the manager with the inventory. Turned on or off by a signed command from the manager, or with the "Relevé des erreurs PHP" setting of the plugin.
* **Theme integration** — when the parent theme is the optional companion theme `g2rd-theme` (>= 1.19, child themes included), the plugin registers itself as a "Manager G2RD" tab of the theme's options console (*Appearance → G2RD Options* up to theme 1.40, top-level *G2RD* menu from theme 1.41) instead of adding a top-level menu, for a tidy admin UX. Its own settings page stays reachable outside the menu, as a fallback, at `wp-admin/admin.php?page=g2rd-connector`.

= External service =

This plugin relies on the **G2RD WP Manager** service operated by G2RD Agence Web (France). It is not required to install the plugin, but **no feature works without enrolling the site** to a manager instance.

* Service URL: https://wp-manager.g2rd.fr
* Terms of Service: https://wp-manager.g2rd.fr/cgu
* Privacy Policy: https://wp-manager.g2rd.fr/privacy

**What is sent, when, and only after explicit enrollment:**

* On enrollment (a one-shot action you trigger with an invitation token): the site address and name, the administration email address (`admin_email`), and the WordPress, PHP and connector versions.
* On every manager-initiated `/snapshot` call: the site name, address, administration email address (`admin_email`), language, time zone, whether it is a multisite network, icon address and the connector version; the WordPress version (installed, latest, update available); every installed plugin and theme (file or folder, slug, name, installed and latest versions, active or not, update available, plugin or theme URI, author); translations (installed languages, site language, available translation updates: type, slug, language, version and date); the server: PHP, WordPress and MySQL versions, web server software, PHP memory limit, maximum execution time and maximum upload size; the database health, computed at most once a day (number of spam comments, post revisions, trashed posts and expired transients, size of autoloaded options and table overhead, and its date); the freshness of the update discovery (date of the last capture, late or not, whether WP-Cron is disabled, next run); what the plugin can do (capabilities); the plugin restore points kept on the site (id, plugin file, version, kind, SHA-256, size, creation and expiry dates, kept on hold or not; their number, total size and whether their folder is writable) and the outcome of protected updates that were interrupted and recovered (plugin file, restore point, step, outcome, explanation or error message if any, whether the plugin was reactivated, date).
* On every hourly heartbeat (if enabled): WordPress/PHP/connector version, free disk space, active plugin count, registered user count.
* Every hour, if remote commands are enabled (since 1.15, even with the heartbeat disabled): the plugin asks the manager for its pending commands; this request sends no site data. It then reports to the manager the outcome of each command it ran or refused (status, result of the command and error message, if any).
* On every webhook event (if enabled): the event type and a small context payload — for a login (`user.login`), the user id, login and roles; for a failed login (`user.login_failed`, at most 30 per minute), the login that was tried and the visitor's IP address; for a plugin activation or deactivation, the plugin file name; for a core, plugin or theme update, the updated items and who ran it (user id, login, email address and roles, or `cron` for a scheduled update); for automatic updates, the number of items and of failed items per type.
* Since 1.13, the `/snapshot` answer also contains the login page address, the state of the "Allow direct login from G2RD" setting and the site's administrators (up to 50: user id, login, email, registration date), so the manager can offer direct login with the account chosen by the agency.
* Since 1.13, a `direct_login` event (WordPress login and user id, manager user id) is sent after each direct login, if events are enabled.
* Since 1.15, the `/snapshot` answer also describes the server environment: which PHP extensions are present (sodium, openssl, zip, zlib, mysqli) and the libsodium version, the PHP execution mode (SAPI), whether the PHP `exec` function is available (only read, never called), the memory and execution time limits, the free and total space of the disk that holds `wp-content`, and the total sizes of `wp-content`, of the media library and of the database, measured at most once a day in the background (with the date, status and duration of that measurement and the number of files counted). Only totals and flags are sent: no file name and no path.
* Since 1.15, when the manager reads a command run in the background (signed `GET /command-runs/<id>`, if remote commands are enabled): its state, dates, current step of a protected update, the command result (same content as the `/command` answer) and, after an interruption, its cause (for a PHP fatal error: the error message, the file and the line number; since 1.16 the file path is relative to WordPress, the call stack of an uncaught exception (with the arguments of the calls) is removed from the message, and server paths, email addresses, IP addresses, passwords and tokens are removed from it, by the same filter as the PHP errors below) and the plugin recovery result already reported in the `/snapshot` answer. These records are only readable through that signed route.
* Since 1.16, only if PHP error monitoring is turned on for this site (off by default): the `/snapshot` answer contains the PHP fatal errors that occurred on the site during the last 7 days, grouped by error (at most 50 groups and 16 KB): level, component (plugin, theme, WordPress core, must-use plugin or unknown, with its slug and version), file path relative to WordPress (only the file name for a file outside WordPress), line, filtered message (server paths, database names, users and connection strings, email addresses, IP addresses, passwords, tokens and SQL queries with their values are removed on the site, before anything is stored), first and last time seen, number of occurrences recorded (at most one per error and per minute) and a fingerprint of the error (SHA-256 of its level, component, file and message), with the date of the reading, the sources in use and whether some errors were left out. When monitoring is off, the answer only says so: no error is sent, not even those kept earlier. If the manager also turns on log reading, the same information is taken from the end of the PHP error log (warnings, deprecations and notices included), only when that log file is inside the WordPress folder and, on a multisite network, only by the main site (the log is shared by the whole network). The filter removes the data listed above, but an error message is written by the plugin or theme that raised it: it may still contain other free text chosen by its author (for example a product name or an order number). Errors are kept on the site 7 days at most while the plugin is active, also after the site is disconnected from the manager, and removed when the plugin is uninstalled. The recording at PHP shutdown does not see the errors raised before this plugin loads (plugins loaded earlier, must-use plugins, WordPress start-up), nor those after which PHP is stopped before its turn: by a custom `wp-content/php-error.php` error page that ends with `exit` (or `die`), by a plugin that asks PHP to stop when the error is displayed (`wp_php_error_args` filter), or, during a recovery mode session (in the browser that opened the link of the recovery email), by WordPress itself, which pauses the faulty plugin or theme and reloads the page. Nor does it see a fatal error followed, during PHP shutdown, by a warning, notice or deprecation (for example raised by another plugin's `shutdown` action): PHP then only reports that last message. If PHP writes these errors to its error log, only log reading, when it is turned on, can find them there.
* Since 1.16, the `/snapshot` answer also describes how PHP and WordPress log errors (`log_errors`, `display_errors`, `WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY`), where the PHP error log is (not set, inside or outside the WordPress folder, missing, refused, or shared by a multisite network) and, when it is inside and checked, whether it is readable and its size. No path is sent.
* Since 1.17 (off by default): when encrypted backups are enabled in the connector settings, the site sends its database and files, encrypted on the server before leaving it (AES-256-GCM, a new key for each segment of about 64 MiB, sealed for the G2RD key service), to the storage URLs that G2RD WP Manager provides for each backup (S3-compatible object storage, Scaleway, Paris region). Nothing is sent while the setting is off. The `/snapshot` answer then also reports the public signing key of the site, the state of the current backup and the outcome of the last one; never a secret key, never a file name.
* Since 1.18, the `/snapshot` answer also says, for every plugin and theme, where its updates come from: `wporg` (wordpress.org), `vendor` (its vendor's own update server) or nothing when WordPress does not know. It is read from WordPress' last update check, without any extra request.
* Since 1.18, when the manager asks for the release notes of a plugin or theme (signed `get_release_notes` command, only if remote commands are enabled), the site makes the request WordPress makes for its "View version details" link. For a plugin or theme from wordpress.org, WordPress asks api.wordpress.org and sends the slug, the WordPress version, the site language and the site address (in its User-Agent header); on some hosts, such as Hostinger, the request goes through the host's proxy. Otherwise, the vendor's own update code asks its server and sends what it usually sends, often the site address and the license key. A plugin or theme that does not come from wordpress.org is never looked up there. Requests made during the command stop after 15 seconds in total, redirects included (at most 3 per request; non-public addresses as WordPress defines them (private, loopback, link-local…) and ports other than 80, 443 and 8080 are refused), and each answer is limited to 8 MB. The site then sends to the manager the changelog section (at most 256 KB), the announced version and the homepage address (https only, without its query string). The command's own code writes nothing; WordPress, the connector's update module (its cached GitHub release information, when the notes asked for are the connector's own) and the vendor's update code may refresh their own caches, as they do when an administrator opens that link.
* Since 1.18, the result of a protected WordPress update or of a WordPress rollback, sent to the manager with the command result: versions before and after, health check results, database version numbers (`db_version`) before and after, rollback deadline, language of the reinstalled package and, when a rollback was not possible, its reason.
* Since 1.19, the `/snapshot` answer also contains a `response_proof` block: the number of answers the site could not sign since the previous `/snapshot` call because their headers had already been sent. When the manager asks for it, the answer carries an `X-G2RD-Response-Signature` header (HMAC-SHA256 computed with a key derived from the site token, over the request's timestamp and nonce and the answer body); the token itself is never sent.
* Since 1.19, the `/snapshot` answer also describes the protected plugin update in progress on the site, if any: plugin file, current step, seconds since its last step and since it started, whether it is still running and whether a recovery already ran. A protected WordPress update in progress is described the same way, with an empty plugin file. Its internal identifier, its recovery token and its context (previous version, activation state) are never sent. The `/snapshot` answer is sent with WordPress' no-cache headers, so that a cache or CDN does not serve an outdated inventory.
* Since 1.19 (off by default): installation by address. Only when the box "Installation par adresse" is ticked in the connector settings (and the `G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL` constant is not set), the manager can send a signed `install_plugin_url` or `install_theme_url` command: the site then downloads a ZIP archive from the HTTPS address given in the command (by default only github.com and its download hosts; a site can change this list with a filter), checks its SHA-256 fingerprint and installs it. That download is a plain request to the address given, made from the site: the server that hosts the archive sees the site's IP address, and nothing else from the site is added to the request. The site then reports the outcome to the manager with the command result: type, slug, plugin file, installed version, whether activation was requested and done, the SHA-256 and the size of the archive, or the reason of a refusal. While the box is off, the site refuses these commands and does not announce the `install_from_url` capability. The downloaded archive is deleted after the installation.

**Nothing is sent before enrollment.** Enrollment is a manual one-shot action that requires an invitation token obtained from your manager admin.

= External service: GitHub (update checks) =

To provide update notifications, the plugin queries the **public GitHub Releases API** at https://api.github.com/repos/SebG2RD/g2rd-connector during WordPress' normal update checks. This request is read-only and unauthenticated: it sends no site data and only retrieves the latest published version number and its download URL.

* Service: GitHub REST API (https://docs.github.com)
* Terms of Service: https://docs.github.com/site-policy/github-terms/github-terms-of-service
* Privacy Policy: https://docs.github.com/site-policy/privacy-policies/github-privacy-statement

= External service: WordPress.org (WordPress rollback) =

Since 1.18, when G2RD WP Manager protects a WordPress update and that update stops while copying files or leaves the site unable to respond normally, or when the manager asks to go back to the previous version, the plugin fetches that previous version from WordPress.org: the SHA-1 checksum and the package of that version (https://downloads.wordpress.org/release/), and the list of WordPress file checksums (https://api.wordpress.org/core/checksums/1.0/). These requests send the WordPress version and the language of the package in their address and, like every request WordPress makes, the WordPress version and the site address in their User-Agent header. WordPress then installs the package itself and, as for every core update, reports the attempt to WordPress.org (its usual update statistics). Nothing is kept: the package is a temporary file, deleted once installed. On some hosts, such as Hostinger, requests to api.wordpress.org go through the host's proxy.

* Service: WordPress.org (https://wordpress.org)
* Privacy Policy: https://wordpress.org/about/privacy/

== Installation ==

1. Upload the `g2rd-connector` folder to `/wp-content/plugins/`, or install the ZIP from this directory.
2. Activate the plugin in WordPress *Plugins* page.
3. Go to the top-level *G2RD Connector* menu (or, if the `g2rd-theme` companion is your theme or its parent theme, to the *Manager G2RD* tab of its console: *Appearance → G2RD Options* up to theme 1.40, top-level *G2RD* menu from theme 1.41).
4. Paste your manager URL and invitation token, then click **Enroll site**.

== Frequently Asked Questions ==

= Does the plugin work without the G2RD WP Manager service? =

No. The plugin is purpose-built to bridge a WordPress site with a G2RD WP Manager instance. Without enrollment, it exposes a public `/wp-json/g2rd/v1/health` endpoint and nothing else.

= Can I self-host the manager? =

Not yet. The manager is currently SaaS-only, operated at https://wp-manager.g2rd.fr. A self-hosted version is on the long-term roadmap.

= How do I revoke a site? =

Disconnect from the plugin settings (button **Disconnect from manager**), or revoke the site token from the manager admin. The plugin will then refuse any further authenticated request.

= What happens on uninstall? =

All plugin options (`g2rd_connector_settings`, restore point index, signature state) are removed, as are the records of the commands run in the background (`g2rd_cmdrun_*` options, finished or not, on every site of a multisite network) and the PHP errors kept for the manager (`g2rd_php_errors`, `g2rd_php_errors_log_cursor`, on every site of a multisite network), as is the fingerprint of the connector's files kept to spare OPcache (`g2rd_connector_opcache_files`); the cron jobs are unscheduled, the restore point archives the plugin created in `wp-content/g2rd-snapshots/` are deleted (nothing else in that folder is touched), the encrypted backup settings, state and keys of the site (`g2rd_backup_*`) are removed together with the files the plugin prepared in `wp-content/g2rd-backups/` (again, nothing else in that folder is touched), and the site stops sending anything. A reinstalled plugin creates a new signing key, which must be approved again in the manager. The manager-side record is preserved until you delete it from the dashboard.

= Who can turn on encrypted backups on a multisite network? =

Since 1.17, only a network super administrator, from the main site of the network. A backup covers the whole installation (the database tables of every site of the network and the WordPress files), so a site administrator who is not a super administrator cannot change these settings, and on any other site of the network the setting has no effect: the two boxes are shown unchecked and disabled with an explanation, they are not saved from either connector settings screen, the site does not offer backups to the manager, every backup command is refused without changing anything, and the `/snapshot` answer reports backups as off (no signing key is created there, and nothing about the network's backups is sent).

= Where are backups prepared? =

Backups are prepared in wp-content/g2rd-backups, inside a folder whose name is derived from the secret keys of wp-config.php, so it cannot be guessed; on nginx, which ignores .htaccess, this name is the protection. The database is copied in several short steps: if the site writes between two steps, two tables may reflect slightly different moments.

== Screenshots ==

1. Standalone settings page with manager URL, invitation token and feature toggles.
2. Theme-integrated "Manager G2RD" tab in the G2RD theme console (requires `g2rd-theme` >= 1.19 as the theme or its parent theme).

== Changelog ==

= 1.19.0 =

* **New: installation of a plugin or theme by address (off by default).** The manager can send signed `install_plugin_url` / `install_theme_url` commands: the site downloads a ZIP archive from an HTTPS address, checks its SHA-256 fingerprint and installs it. Nothing happens until the box "Installation par adresse" is ticked in the connector settings; the `G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL` constant in `wp-config.php` blocks it for good. On a multisite network, only the main site accepts it and only a super administrator can tick the box (the box is greyed out with an explanation for anyone else; the saved value stays applied). A download address that contains a backslash, a space or a control character is refused.
* **New: signed `/snapshot` answer.** When the manager asks for it, the answer carries an `X-G2RD-Response-Signature` header (`response_signature` capability), so the manager can check that the inventory was not altered on the way. No data is added.
* **New: description of the protected update in progress (`update_txn` block).** The `/snapshot` answer says which protected update is running (step, time since the last step, recovery already done or not) and is sent with no-cache headers so that a CDN does not serve an outdated inventory.

= 1.18.1 =

* **Fix: a visitor's value can no longer keep part of an SQL error readable.** This applies to every
  error text that leaves the site: PHP error monitoring, and the details of failed updates,
  rollbacks and commands, which are always sent. MySQL copies between quotes the piece of the query
  or the value it rejects (a syntax error's "near '…' at line N", a duplicate entry, an incorrect
  value). Such a value chooses its own quotes, its own closing, the keywords it writes and where the
  message is cut (a line break before "Stack trace:" or before a new log line), so the earlier
  rules, built around "near '…' at line N", "for query" and "made by", each left a variant readable,
  for example a phone number. One rule now replaces them: once a message contains an SQL error
  marker ("SQL syntax", "SQLSTATE[", "database error", "syntax error" other than PHP's own "syntax
  error, unexpected …", "Duplicate entry", "Incorrect … value", "Truncated incorrect", "Data too
  long", or "near" followed by a quote), everything from the first quote, double quote or backtick
  after the first marker that is not inside a word ("can't" does not count) is removed, up to the
  end of the message. These errors write a marker before the value, so no cut chosen by the value
  can remove it. The text before the marker and MySQL's own text up to that quote stay readable, for
  example "You have an error in your SQL syntax; … near [sql]" or "Duplicate entry [sql]". Lost on
  purpose: "at line N", "for key '…'", "for column '…'", "at row N", the table or column named after
  the quote, WordPress' "for query … made by …", and the quoted text after "near" in a message that
  is not an SQL error. Quotes written as HTML entities ("&#039;", "&quot;"), as in an exception
  raised with esc_html( $wpdb->last_error ) or the error that wpdb prints in HTML, are decoded
  first and count as quotes. When such a value also writes "in <file>:<line>" then a line break,
  the line of PHP's error log ends inside it: for an SQL error read from the log, the line is now
  always sent as 0, and the file is kept only when it exists on the site, otherwise it is sent as
  "[path]/unknown". A file that goes up a folder ("..") or is longer than PHP allows is never
  checked on disk, and is also sent as "[path]/unknown": with open_basedir, PHP would write in the
  log a warning that copies that path, read back on the next pass. The marker is looked for in the
  whole message of the log line, not only in the 500 characters that are sent: a long message, for
  example one wrapped by a plugin, is covered too. The line of an SQL error caught as a fatal error
  by PHP itself is kept. A marker alone is not enough to read a log line as an SQL error: it must
  be followed by a quote (or by the [sql] mask), so "Uncaught JsonException: Syntax error" keeps its
  file and line. Known limit: a value that writes a whole new log line (a line break, then a date
  and "PHP Warning:  …") has that line read as a separate, non-SQL error, so it is not removed.

= 1.18.0 =

Stable release of the 1.18 line, piloted on one site since 20 November as 1.18.0-rc.1 (details in
the entry below). Without a request from G2RD WP Manager, updates run exactly as before.

* **New: where each update comes from.** The inventory sent to G2RD WP Manager says, for every
  plugin and theme, whether its updates come from wordpress.org (`update_source`: `wporg`), from its
  vendor (`vendor`) or from an unknown source (`null`), read from WordPress' last update check
  without any network request. Nothing is removed from the inventory.
* **New: release notes read by the site (`get_release_notes`).** On a signed request from the
  manager (remote commands must be enabled), the site returns the release notes that a plugin's or
  theme's update source gives WordPress for its "View version details" link, with strict limits on
  size, redirects and duration. The inventory announces the new `release_notes` capability, and the
  "Remote commands" help text mentions it.
* **New: protected WordPress updates and WordPress rollback (`rollback_core`).** When the manager
  asks for it (`snapshot: true` on `update_core`), the site checks that it responds normally before
  and after the update and, if the update fails, reinstalls the previous version (checked against the
  checksums published by wordpress.org) provided the database version did not change. The new signed
  command `rollback_core` puts the previous version back on request. The inventory announces the
  `core_rollback` capability. Without `snapshot: true`, `update_core` is unchanged.
* **Fix: database queries in PHP error messages are hidden whole**, whatever their kind and even
  when a value contains a semicolon, an escaped quote, more than 1,000 characters or ends with a
  backslash.
* **Fix: error texts from WordPress or other plugins are filtered before they are sent** (server
  paths, e-mail addresses, IP addresses, tokens and database queries removed, 500 characters at most),
  for failed commands, updates, restore points, rollbacks, health checks and stray output.
* **Readme fix:** the hourly heartbeat, the event stream and remote commands are enabled by default
  once the site is enrolled; the plugin's behaviour does not change.

= 1.18.0-rc.1 =

Pre-release of the 1.18 line, piloted on one site before it is offered to every site.

* **New: where each update comes from.** The inventory sent to G2RD WP Manager now says, for every
  plugin and theme, whether its updates come from wordpress.org (`update_source`: `wporg`), from its
  vendor (`vendor`), or from an unknown source (`null`). It is read from WordPress' last update
  check, without any network request. An update entry that claims to come from wordpress.org but
  whose package or page is elsewhere counts as `vendor`. Nothing is removed from the inventory.
* **New: release notes read by the site (`get_release_notes`).** On a signed request from the
  manager (remote commands must be enabled), the site returns the release notes that a plugin's or
  theme's update source gives WordPress for its "View version details" link: the changelog section
  (at most 256 KB, with a flag when it was cut), the announced version and the homepage address
  (https only, without its query string). Requests made during the command stop after 15 seconds in
  total, redirects included (at most 3 per request), and each answer is limited to 8 MB. A plugin
  or theme that does not come from wordpress.org is never looked up on wordpress.org when its
  vendor gives no answer. The command's own code writes nothing; WordPress, the connector's update
  module and the vendor's update code may refresh their own caches, as on the Plugins screen. The
  command is refused through the command queue and the background route. G2RD WP Manager will use
  it in a later version.
* The inventory announces the new `release_notes` capability.
* **New: protected WordPress updates and WordPress rollback (`rollback_core`).** When G2RD WP Manager
  asks for it (`snapshot: true` on `update_core`), the site notes the installed WordPress version, the
  language of its package and the database version (`db_version`), checks that it responds normally
  before and after the update and, if the update stopped while copying files or the site no longer
  responds normally, reinstalls the previous version downloaded again from downloads.wordpress.org,
  provided the database version did not change (otherwise it changes nothing and says why). Nothing is
  copied or stored on the site: only the previous version, its language and the database version are
  kept, until the date sent by the manager, in a non-autoloaded option (`g2rd_core_rollback`, removed on
  uninstall). The new signed command `rollback_core` (also accepted in the background) puts that
  previous version back on request, with stable refusal codes. The downloaded package must match the
  SHA-1 checksum published by downloads.wordpress.org, and the reinstalled files the checksums published
  by api.wordpress.org (WordPress itself no longer verifies core package signatures since 6.6). Without
  `snapshot: true`, `update_core` is unchanged. After such a return, automatic or requested,
  WordPress' own automatic updates no longer reinstall the removed version (same guard as for plugins,
  `auto_update_core` filter) until a newer version is offered. The inventory announces the new
  `core_rollback` capability when the site can use it (direct file system access and zip support, as
  for plugin restore points).
* The "Remote commands" setting's help text now mentions release notes and the requests they make.
* **Readme fix:** the hourly heartbeat, the event stream and remote commands are enabled by default
  once the site is enrolled (the readme said they were disabled until you opt in, and called them
  optional); the plugin's behaviour does not change.
* **Fix: database queries in PHP error messages are hidden whole.** When PHP error monitoring is on,
  a database query quoted in an error message ("WordPress database error … for query … made by …")
  is now removed entirely on the site, whatever its kind (`SHOW`, `CALL`, a trigger, a long column
  list included) and even when one of its values contains a semicolon, an escaped quote (`\'`) or
  more than 1,000 characters, or ends with a backslash; before, such a query, or the end of such a
  value (for example a visitor's name or phone number), could be left readable. Everything between
  "for query" and WordPress' "made by" list is part of the query.
* **Fix: error texts from WordPress or other plugins are filtered before they are sent.** The text of
  an error raised by WordPress, by another plugin or by a library it uses (PclZip, cURL) that the
  connector reports to G2RD WP Manager now goes through the same filter as PHP error messages, once:
  server paths, e-mail addresses, IP addresses, tokens and database queries are removed, and it is
  limited to 500 characters, followed in full by the connector's explanation of what happened and
  what to do. This covers failed remote commands (background ones included), failed plugin, theme,
  translation and WordPress updates (`detail` included), the error reported with an update that went
  on (`upgrade_error`), restore points that could not be created, plugin rollbacks (requested or
  automatic) and their recovery, the download of a rollback archive, the site health checks made
  around an update, the type of an unexpected error during a WordPress rollback, and what
  third-party code or a PHP notice writes while a command runs (`stray_output`). An error
  without text is reported by its code or type. Before, that text was sent as it was.

= 1.17.0 =

Stable release of the 1.17 line, piloted on one site since 16 November as 1.17.0-rc.2 (details in
the entries below). Encrypted backups stay off by default and the manager does not start backups
yet: with the option off, nothing is sent and updates run exactly as before.

* **New: encrypted backups (site side), off by default**, with the `G2RD_CONNECTOR_DISABLE_BACKUP`
  constant, the "IPv4 vers le stockage des sauvegardes" option and multisite support (1.17.0-rc.1),
  hardened in 1.17.0-rc.2 (links never followed in the backup folders, the last full backup
  re-checked during an incremental, optional `error_detail` on refusals).
* **Admin screen: the backup switch locked by `G2RD_CONNECTOR_DISABLE_BACKUP` no longer looks like a
  switch that is simply off.** The row shows "Bloqué par wp-config.php" with a lock icon (and is
  greyed out in the standalone panel); the note is attached to the switch for screen readers.
  Behaviour is unchanged.
* npm packages updated; the WordPress packages stay provided by WordPress itself.

= 1.17.0-rc.2 =

Second pre-release of the 1.17 line: hardening of the encrypted backups, which stay off by default
(the manager does not start backups yet), plus the changes of 1.16.0 and 1.16.1 (entries below).

* **Backups: links are never followed in the backup folders.** A symbolic link or a Windows
  junction found in `wp-content/g2rd-backups/`, or in its place, stops the backup with a message
  that names it and says what to do; nothing is read, written or removed through it. Each file is
  opened without following links at the moment it is opened, and the state files are written to a
  new file, then moved into place.
* **Incremental backups: the record of the last full backup is re-checked during the backup.** If
  it disappears or changes (size, date or inode) while an incremental runs, the incremental stops
  as failed instead of reporting success with missing deletions. A file rewritten with the same
  size in the same second as the start of the full backup is no longer taken as unchanged, and
  that start is the earlier of the PHP clock and the disk clock.
* **Refusals carry an optional `error_detail`** for `backup_work_dir_unavailable` (`link`,
  `work_dir_link`, `baseline_lost`, `baseline_state`), so the manager can show the real cause
  instead of a message about folder permissions.
* Temporary files left by a killed PHP process are removed on the next run, and a backup start
  refused after its folder was created no longer leaves that folder behind.

= 1.17.0-rc.1 =

* **New: encrypted backups, off by default.** With the "Sauvegardes chiffrées" option on, G2RD WP
  Manager can back up the site's database and files; they are encrypted on the site before they
  leave the server. Off, nothing is sent and updates run exactly as before. This pre-release ships
  the site side only: the manager does not start backups yet.
* **New: the `G2RD_CONNECTOR_DISABLE_BACKUP` constant** in `wp-config.php` turns backups off and
  locks the option, with a message that says why and what to do.
* **New: "IPv4 vers le stockage des sauvegardes" option**, for hosts that block outgoing IPv6: only
  the upload of backups to the storage goes through IPv4.
* **Multisite: backups are set on the main site by a super administrator**, since a backup covers the
  whole network.
* Uninstalling the plugin now also removes the encrypted backup options and the files it prepared in
  `wp-content/g2rd-backups/`; see "What is sent, when" in the External service section.

= 1.16.1 =

* **Performance: the site inventory no longer invalidates the connector's OPcache files on every
  sync.** With `opcache.validate_timestamps` on, OPcache already notices modified files, so nothing
  is invalidated any more. Each invalidation left about 1 MB of wasted OPcache memory, and that
  memory is shared with the other sites served by the same PHP/OPcache instance. It also forced a
  recompilation on the next request. With it off, the files are invalidated, all together, only
  when they changed since the last invalidation on that server, or when the version in the plugin
  header differs from the code OPcache holds.
* **Fix: no more PHP warning on every sync when `opcache.restrict_api` forbids the call.** The
  plugin checks beforehand whether the script may use the OPcache API, and invalidates nothing
  otherwise.
* **Storage: the option `g2rd_connector_opcache_files` is not autoloaded.** It holds one
  fingerprint of the connector's files per PHP server (8 servers at most), each server identified
  by a short hash of the machine name, the SAPI and the PHP version: no machine name is stored.
  It is a single row per network on a multisite, and is removed when the plugin is deleted.

= 1.16.0 =

Stable release of the 1.16 line, piloted on one site for a week (as 1.16.0-rc.1, 1.16.0-rc.2,
then with the same code inside the 1.17.0-rc.1 pre-release; details in the entries below). No
code change since 1.16.0-rc.2.

* **New: PHP error monitoring (`php_errors`), off by default.** When it is turned on for a site
  (signed command `set_php_errors_capture` from the manager, or the "Relevé des erreurs PHP"
  setting), the plugin records the PHP fatal errors raised after it has loaded, filters their
  message on the site, groups them and keeps them 7 days; the `/snapshot` answer carries them.
  Optional reading of the end of the PHP error log, off by default.
* **New: how PHP and WordPress log errors, in the inventory (`php_logging` block)**, without
  any path.
* **Security: the cause of an interrupted background command no longer contains server paths
  nor the call stack, and the PHP error filter also masks the database password by its value.**
* **Fix: this readme lists every data sent to the manager.**
* **Fix: a background command acceptance resent by the host's CDN is recognised only for the
  exact method and route.**
* **Performance: purging background command records reads only the start of each record, and
  a site failing on every request no longer pays for the component version lookup and the lock
  before the one-write-per-minute rule applies.**

= 1.16.0-rc.2 =

* **Security: the cause of an interrupted background command no longer carries the call stack**,
  which could contain call arguments; the message is still filtered as before.
* **Security: the PHP error filter now also masks the database password by its value**, like the
  database name, user and host.
* **Performance: with PHP error monitoring on, a site that fails on every request no longer pays
  for the component version lookup and the lock** before the one-write-per-minute rule applies.
* **Fix: reading the end of the PHP error log can no longer stay on while PHP error monitoring is
  off.**
* **Settings: the "Relevé des erreurs PHP" option has a short label, its explanation as grey help
  text, and says how to turn it off.**

= 1.16.0-rc.1 =

* **New: PHP error monitoring (`php_errors`), off by default.** When it is turned on for a site
  (signed command `set_php_errors_capture` from the manager, or the new "Relevé des erreurs PHP"
  setting), the plugin records the PHP fatal errors raised after it has loaded, filters their
  message on the site (server paths, database names and users, email addresses, IP addresses,
  passwords, tokens and SQL queries removed), groups them and keeps them 7 days (at most 50
  groups and 32 KB, option not autoloaded, at most one write per error and per minute). The
  `/snapshot` answer carries them (`php_errors` block, version 1, 16 KB at most) and announces
  the `php_errors` capability. Errors raised before the plugin loads (plugins loaded earlier,
  must-use plugins, WordPress start-up) are not seen by this recording, and the block says so
  (`coverage`); the readme lists the other cases it cannot see. Optional reading of the end of
  the PHP error log, off by default, only for a log inside the WordPress folder (256 KB and 2
  seconds at most, on the twice-daily task). Until it is turned on for a site, nothing is
  recorded and the block only says that monitoring is off.
* **New: how PHP and WordPress log errors, in the inventory (`php_logging` block)**, without
  any path.
* **New signed command `set_php_errors_capture`**: a valid signature is always required.
* **Security: the cause of an interrupted background command no longer contains server paths**;
  the file path is relative to WordPress and the message is filtered.
* **Fix: this readme lists every data sent to the manager**: what is sent on enrollment, the
  whole content of the inventory (site language, time zone, icon and multisite flag, plugin and
  theme authors and addresses, translations, server software and limits, database health,
  update discovery, capabilities, restore points and recovery outcomes were missing) and the
  personal data (administration email address, login and roles of a user who logs in, email
  address and roles of who ran an update, login tried and IP address of a failed login).
* **Fix: a background command acceptance resent by the host's CDN is recognised only for the
  exact method and route** (no more case-insensitive comparison).
* **Performance: purging background command records reads only the start of each record**
  (up to 12.8 MB were read and decoded on each acceptance on a busy site).

= 1.15.0 =

Stable release of the 1.15 line, piloted as 1.15.0-rc.1 on one site for five days (details in
the entry below).

* **New: long commands can run in the background (`async_commands`)**, so a command resent by
  the host's CDN after about 60 seconds never runs twice. Two signed routes, announced only
  when the server can finish a response early. Nothing changes for a site until the platform
  turns the mode on: `/command` and the heartbeat queue are unchanged.
* **New: server environment in the inventory (`environment` block):** PHP extensions and
  limits, disk space, and the total sizes of `wp-content`, the media library and the database,
  measured in the background with bounds (reported as `partial`, a minimum, when a bound is
  reached). Only totals and flags are sent: no file name and no path.
* **Fix: pending commands are fetched when the heartbeat is off but remote commands are on,
  and the hourly task is rescheduled at startup if it disappeared.**

= 1.15.0-rc.1 =

* **New: long commands can run in the background (`async_commands`).** The host's CDN resends a
  request left about 60 seconds without an answer, so a long update could run twice. Two new
  routes, `POST /wp-json/g2rd/v1/command-runs` and `GET /wp-json/g2rd/v1/command-runs/<id>`,
  are registered under the same condition as `/command` (remote commands allowed). Both require
  the token AND a valid signature, whatever the site's signature policy. The platform hands a
  long command (updates, plugin rollback, database cleanups) to the site under an ID it chose;
  the site answers "received" within a second or two, finishes the response
  (`litespeed_finish_request()` or `fastcgi_finish_request()`), then runs the command in the
  same process, through the same code as `/command`. The platform reads the result with short
  signed requests. A resend of the same ID only gets the state back: the command never runs
  twice. Two sends of the same ID arriving at the same moment start it once; the second one
  waits briefly (1.5 s at most) for the first to record it, then gets the state back too. A
  site runs one background command at a time (another one is refused as busy, with
  nothing run). The inventory announces the
  `async_commands` capability only when the server can finish a response early and the
  `G2RD_CONNECTOR_DISABLE_ASYNC_COMMANDS` constant is not set in `wp-config.php`; otherwise the
  platform keeps using `/command`, as before. Run records are kept 7 days, 200 at most
  (options `g2rd_cmdrun_*`, not autoloaded, removed on uninstall). A diagnostic command,
  `async_probe`, stays off unless `G2RD_CONNECTOR_ASYNC_PROBE` is set in `wp-config.php`.
  `/command` and the heartbeat queue are unchanged by this mode; nothing changes for a site
  until the platform turns the mode on. What the manager reads through the new route is listed
  under "What is sent, when" (External service section).
* **New: server environment in the inventory (`environment` block).** The `/snapshot` answer
  describes what the server allows: PHP extensions present (sodium, openssl, zip, zlib, mysqli)
  and the libsodium version, PHP execution mode (SAPI), whether `exec` is available (only read,
  never called), memory and execution time limits, free and total space of the disk that holds
  `wp-content`. The total sizes of `wp-content`, of the media library and of the database are
  measured in the background on the existing twice-daily task, at most once every 20 hours,
  under a lock and bounded (5 seconds and 100,000 entries by default, filters
  `g2rd_connector_environment_scan_seconds` and `g2rd_connector_environment_scan_entries`); the
  snapshot only reads the last measurement, with its date and status (`partial` when a bound
  was reached). Only totals and flags are sent: no file name and no path. The measurement is
  kept in the network option `g2rd_connector_environment` (not autoloaded, removed on
  uninstall). No new scheduled task.
* **Fix: the hourly task also fetches pending commands when the heartbeat is off but remote
  commands are on.** Until now, the hourly task was only hooked when the heartbeat was
  enabled, so such a site never fetched its command queue. It now fetches it without sending
  a heartbeat. On a site in that case, commands left pending on the manager will be fetched
  at the first hourly run after the update (the manager hands out 10 at most per run).
* **Fix: the hourly heartbeat is rescheduled at startup if it disappeared.** Deactivating then
  reactivating the plugin removed it for good (no heartbeat and no command queue until a new
  enrollment). It is now restored at the next startup of an enrolled site where the heartbeat
  or remote commands are enabled, at a minute drawn at random in the hour, so sites updated
  together do not all restart at the same minute. A heartbeat already scheduled keeps its date.

= 1.14.0 =

Stable release of the 1.14 line, piloted as 1.14.0-rc.1 to rc.3 (details in the entries below).

* **Performance: lighter on shared hosting.** The connector's scheduled tasks run at a minute
  drawn at random on each site instead of all at the same time, and the inventory sent to the
  manager no longer empties the WordPress update caches at each call: wordpress.org is asked
  again only when its last answer is more than 3 hours old, also on hosts that serve those
  answers through a proxy (Hostinger).
* **New: real origin of each theme and true date of the database counters** in the inventory,
  so the manager no longer presents a premium or child theme as coming from wordpress.org nor
  shows day-old counters as just measured.
* **New: the connector is a tab of the G2RD theme console** (parent theme 1.19 or later, child
  theme included), with its settings reorganised in four sections and French labels; its own
  settings page stays reachable as a fallback.
* **Fix: checked boxes are visible again on the settings page under WordPress 7.x.**
* **Build: `@wordpress/element` 9.0.0** for the build tools only; the compiled admin panel is
  identical to 1.14.0-rc.3 (React comes from WordPress).

= 1.14.0-rc.3 =

* **Fix: checked boxes are visible again on the standalone settings page (WordPress 7.x).**
  WordPress 7.x draws the check mark in white on the admin accent color; an admin stylesheet
  that gives every checkbox a white background (seen with the G2RD theme) made the mark
  invisible, so enabled settings looked unchecked. On WordPress 7.x only, the settings page now
  restores the accent background of checked boxes (WordPress 6.x draws a colored mark on a
  white box and is left as is). The display bug itself never changed a setting; if a box that
  looked empty was clicked and the page saved, review the settings once.
* **Fix: with a child theme, the connector appears as a tab of the G2RD theme console.** The
  connector chose between the console tab and its own "G2RD Connector" menu from the version
  of the active theme. With a child theme (such as `g2rd-child` 1.0.0 on top of `g2rd-theme`
  1.39.0), it read the child's version, found it older than 1.19 and showed its own menu
  instead of the tab. It now reads the version of the parent theme, the one that provides the
  console: a G2RD parent theme (`g2rd-theme`, or its former folder name `g2rd`) 1.19 or later
  gives the tab, child theme or not; an older G2RD theme, a missing parent theme or any other
  theme keep the "G2RD Connector" menu.
* **Feature: in tab mode, the connector settings page stays reachable as a fallback.** When
  the connector is a tab of the G2RD theme console, its own settings page is no longer in the
  admin menu but still opens at `wp-admin/admin.php?page=g2rd-connector` (WordPress used to
  refuse that address in tab mode), with the same PHP form as on sites without the G2RD theme
  and the checked-box fix above. It is there in case the console does not show the tab
  (modified theme, JavaScript error). The page is attached to `options.php` (WordPress' "All
  options" screen, which is not a top-level menu): this keeps it out of the menu without the
  deprecation notices (PHP 8.1 and later) that an empty or null parent page would cause.
* **Fix: the "Manager G2RD" tab of the G2RD theme console shows its cloud icon.** The tab
  declared its icon as a dashicons class (`dashicons-cloud`): the theme console 1.39 turned it
  into an unknown class (no icon at all) and 1.41 replaces any unknown name with its generic
  plug icon. It now declares `cloud`, a name of the console's icon set. Its description now
  reads "Connexion au tableau de bord centralisé G2RD WP Manager.".
* **Fix: leaving the tab no longer leaves an orphaned copy of the connector panel in memory.**
  The `mount` function given to the theme console now returns its cleanup function: the
  panel's React root is unmounted when another tab is opened.
* **Fix: coming back to the "Manager G2RD" tab shows the last saved settings.** Each time the
  tab was opened again, the panel started over from the values the page was loaded with:
  after a save, an enrollment or a disconnection, going to another tab and back showed the
  earlier values ("Site non enrôlé" after an enrollment), and saving again from there
  silently sent them back, security settings included (signature required, direct login,
  remote commands). The panel now starts from the last answer of the server, including one
  that arrived after the tab was left; if the tab was opened again before that answer
  arrived, the panel is refreshed with it. Reloading the page was not affected.
* **Change: the connector panel is reorganised in four sections, with French labels.** The
  connector has no translation yet: its labels show in French whatever the site language.
  "Connexion au manager": state badge (connected; no sign of life; enrolled; connection
  interrupted, with its cause when the connection token is unreadable or refused; not enrolled
  yet; see below), site number, last sign of
  life, manager address, invitation token, and the test, enrol or disconnect, and save
  buttons. "Échanges avec le manager": one row per setting, with an icon, a switch and a
  short description of what it really does (hourly sign of life, formerly "Heartbeat
  horaire"; real-time events, formerly "Webhook events"; remote commands; IPv4 to the
  manager; direct login from G2RD). "Sécurité des commandes": signed commands required, number
  and date of the signature check failures, and the last one explained in a plain sentence.
  "Diagnostic": connector version, restore points (count, size, writable folder or not), last
  capture of third-party updates. In a G2RD theme console that publishes its interface
  contract (`window.G2RDOptions.console.version` 2 or more, theme 1.41.0 and later), the
  panel uses the console's own classes and looks like the other tabs; with an older console
  (theme 1.19 to 1.40) it draws the same layout with its own styles, limited to the panel and
  based on the WordPress admin colours, where each switch takes a click over 44 pixels of
  height. Settings, REST routes and stored data are unchanged (the enrolment error now carries
  two extra fields, see below).
* **Change: clearer action messages in the connector panel.** The result of the last action
  (save, enrolment, disconnection, test) appears under the buttons of "Connexion au manager"
  and is announced by screen readers. Failure messages now give the probable cause and what
  to do, and the test says what it checks: the connector answers on this site from the
  browser, which does not prove that the manager reaches the site. When the connection token
  is unreadable or refused, the panel gives the same explanation as the admin notice,
  probable cause included.
* **Change: unsaved changes are flagged in the connector panel.** A switch turned on or off
  looks active at once, but only "Enregistrer" applies it, and leaving the tab loses it. As
  long as a setting differs from the saved one, "Modifications non enregistrées" now shows
  under the last setting, announced by screen readers, with a second "Enregistrer" button;
  the result of that save shows next to it. During an action the buttons stay focusable, so
  the keyboard focus no longer falls back to the page, and hiding a message brings the focus
  back to the button that started the action.
* **Fix: the "Manager G2RD" tab loads in the console of G2RD theme 1.41 and later.** Theme
  1.41 moved its console from Appearance → G2RD Options to a top-level "G2RD" menu and
  redirects the old address there, but the connector loaded its script only on the old page:
  with theme 1.41.x the tab was listed but stayed empty, and the settings page is hidden from
  the menu in tab mode, so the connector had no visible settings at all. The script now loads
  on the console page of both theme generations (1.19 to 1.40, and 1.41 and later), and on no
  other admin page.
* **Fix: the connector panel no longer loads without the WordPress scripts it needs.** The
  compiled panel reads `react-jsx-runtime`, which WordPress registers from version 6.6 only,
  while its script declared a fixed list without it: under WordPress 6.4 or 6.5 the tab stayed
  empty with a JavaScript error. The script now declares the dependencies written by the build
  (`index.asset.php`) on top of the previous list; when one of them is not registered, the
  panel is not loaded and the theme console shows a notice: "Ce panneau demande WordPress 6.6
  ou plus récent", with a link to the PHP settings page, or the missing scripts and their
  probable cause on a recent WordPress. The PHP settings page is unchanged.
* **Change: the connection badge shows the real state of the link with the manager.**
  "Connecté" (connected) used to appear as soon as the site was enrolled with a readable token,
  even while the manager had been unreachable for days. It now needs a successful exchange
  less than two hours old: a sign of life accepted by the manager, the manager reading the
  site, or the enrolment itself. With the hourly sign of life on and no exchange for two
  hours, the badge reads "Pas de signe de vie depuis …" (no sign of life for …) and the panel
  explains the probable causes (WP-Cron not triggered for lack of visits, outgoing calls to
  the manager blocked, e.g. IPv6) and what to do (reload the page a minute later, turn on "IPv4
  vers le manager" and save, check WP-Cron). With the sign of life off and no recent exchange,
  the badge is a neutral "Enrôlé" (enrolled) and the last sign of life says it is off.
* **Change: an enrolment failure now gives its own probable cause and action.** The manager
  did not answer, or a CDN or firewall refused the request on the way (HTTP 403 with no answer
  from the manager, as with the IPv6 refusals of September): turn on "IPv4 vers le manager",
  save, then retry with the same invitation; a new invitation would be blocked the same way.
  The manager refused the invitation (HTTP 403 from the manager itself: expired, already used,
  or site address different from the one recorded): generate a new invitation. Any other
  refusal from the manager (for example HTTP 422 for a site address in http://) points to the
  manager's own message, shown in brackets, without guessing a cause. Expired WordPress
  session, invalid address, wrong address (HTTP 404) and too many attempts have their own
  message too. The error
  returned by the enrolment endpoint now says whether the manager itself answered
  (`manager_answered`) and carries the settings saved before the attempt (`boot`): after a
  failed enrolment, the panel and the theme tab keep the address and switches as saved,
  instead of showing the previous ones again and sending them back on the next save.
* **Change: the settings page speaks like the panel.** The PHP settings page (sites without
  the G2RD theme, and the fallback page in tab mode) now uses the panel's labels and
  descriptions: "Adresse du manager", "Jeton d'invitation", "Signe de vie horaire" (formerly
  "Heartbeat horaire"), "Événements en temps réel" (formerly "Webhook events"), "Commandes à
  distance" (formerly "Commandes distantes"), "IPv4 vers le manager", "Connexion directe
  depuis G2RD". Its enrolled banner no longer claims "Connecté à …", which nothing on that page
  checks, and reads "Manager : … — site n° …", in a neutral (blue) notice instead of a green
  one, since that page does not check the exchanges with the manager. An unusable connection
  token is shown as a warning, as in the panel. Each checkbox is named by the title of its
  row, its description becoming its help text. Form field names are unchanged. The PHP
  settings pages now load only the connector stylesheet, no longer the panel script, React
  and the panel data, which they do not use.
* **Change: smaller wording fixes in the panel.** Each signature check failure now ends with
  what to do (for a replayed request: refused when signed commands are required, possibly run
  twice otherwise; contact G2RD support if it repeats). The remote commands switch says that
  queued commands are picked up with the hourly sign of life, and the restore points line
  says when the folder is writable.

= 1.14.0-rc.2 =

* **Fix: update check answers served through a hosting proxy are now noted (Hostinger).** On
  Hostinger, the `hostinger-auto-updates.php` must-use plugin re-sends every request to
  api.wordpress.org to its own proxy (wpapi.hostinger.io by default) from the
  `pre_http_request` filter, and returns the proxy's answer to WordPress. WordPress uses that
  value as is, without the `http_api_debug` action for the original address, so 1.14.0-rc.1
  never noted an answer on these sites and the inventory refreshed the three update checks at
  every sync (as in 1.13: heavier, never wrong). The connector now also reads the final value
  of `pre_http_request` (filter hooked last, value always returned unchanged), the one
  WordPress uses: when the original address is exactly one of the three update checks, that
  value counts as the answer, whatever host served it, with the same rules as before (a 200
  whose JSON body carries the check's data, kept pending until WordPress writes the cached
  answer that carries it, one write per successful check). The nested request to the proxy is
  not counted. The status code must now be exactly the integer 200, as WordPress itself
  requires: a "200" string returned by a filter makes WordPress stop without writing anything.

= 1.14.0-rc.1 =

* **Performance: the connector's scheduled tasks no longer all run at the same minute.** The
  update discovery and the restore point purge were scheduled at a fixed delay after the first
  page load following a connector update, and WordPress keeps that phase from one run to the
  next: on a shared server, every site updated together ran them at the same minute (purge at
  :33, discovery at 02:05 and 14:05 UTC). Their first run is now drawn at random within their
  12-hour interval, and the tasks already scheduled are moved once to a random time within their
  interval (option `g2rd_connector_cron_phase`, removed on uninstall). A move WordPress refuses
  leaves the task where it was, never twice. The hourly heartbeat is unchanged: it is scheduled
  at enrollment, whose time already differs from one site to another.
* **Performance: lighter inventory, same data.** Each `/snapshot` call used to empty the whole
  object cache of the site (`wp_cache_flush()`), force three calls to WordPress.org (core,
  plugin and theme update checks, after deleting the cached answers) and run five database
  queries, including a `SHOW TABLE STATUS`. Now:
  * only what the inventory reads is invalidated: the plugin list, the theme cache and the
    autoloaded options (active plugins, active theme);
  * an update check is kept, with no call, only when it was checked AND actually answered by
    WordPress.org less than 3 hours ago, and covers the installed plugins and themes (each one
    listed in `checked` with the same version: a plugin copied or updated outside WordPress
    makes it stale, as in `wp_update_plugins()`). The core check must also have been made for
    the installed version. Otherwise, or when it is missing, it is refreshed. `last_checked`
    alone is not enough: WordPress writes it into the cached answer BEFORE calling
    WordPress.org and leaves it there when the call fails, so old data would pass for fresh.
    The connector therefore notes the time of each 200 answer from api.wordpress.org to the
    three update checks (`http_api_debug` action, network option
    `g2rd_connector_wporg_answers`, not autoloaded, one write per successful check, removed on
    uninstall), when its body is JSON carrying the data of that check (`offers`, `plugins` or
    `themes`): after a 200 with an HTML body (a CDN challenge page), WordPress writes an empty
    cached answer, which must not pass for fresh. The answer is kept pending in memory and
    noted only when WordPress then writes the cached answer that carries it, in the same PHP
    request (`set_site_transient_{$transient}` action, or an identical rewrite): a 200 that
    WordPress does not write (turned into something else by an `http_response` filter, or an
    update-check call made by another plugin) does not count, and the `last_checked` write made
    before the call never notes anything. A request short-circuited by `pre_http_request` is
    never noted. With no answer noted (connector just updated, WordPress.org blocked), the
    inventory refreshes every time, as before. The platform's "Check updates" command
    (`check_updates`) still forces it. Trade-off: a version released on WordPress.org within
    the 3 hours before a sync, after the last answered check, may only show up at the next
    sync, up to one sync interval (about 7 hours) later than before; worst case, about 10 hours
    after its release instead of about 7. "Check updates" still forces the refresh. Updates announced by third-party updaters that do not
    run in REST requests are still reported. A failed core check now keeps the last known
    answer instead of an empty one;
  * `db_health` is computed at most once a day (option `g2rd_connector_db_health`, not
    autoloaded, forgotten after each database cleanup command, removed on uninstall, on every
    site of a multisite network); its `collected_at` field gives the date of that computation.
    A computation with a failed query is not kept. **Platform: G2RD WP Manager 1.60.0 or
    later** to show the real date of the counters: it reads `collected_at` (ISO 8601 date capped
    at now, falling back to the sync time). An older platform ignores that field and dates the
    counters with the sync time ("Measured … ago"): it would show "measured 2 minutes ago" for
    counters up to almost 24 hours old;
  * OPcache is invalidated for the connector's own files only: plugin and theme versions are
    read from the files themselves, which OPcache never serves.
  The JSON fields are unchanged.
* **New: real origin of each theme in the inventory.** Each theme of `/snapshot` now carries
  `wporg`: true only when WordPress.org knows the theme, read from its last answer stored in the
  `update_themes` transient (entries `response` or `no_update` whose page and package are on
  wordpress.org or one of its subdomains; an entry added by a third-party updater does not
  count). Child, premium and custom themes are false. No extra network call. The field is left
  out when that transient holds no answer from WordPress.org; the manager then keeps its former
  computation.

= 1.13.0 =

Stable release of the 1.13 line, piloted as 1.13.0-rc.1 to rc.3 (details in the entries below).

* **Feature: direct login from G2RD WP Manager.** A signed, single-use ticket opens a WordPress
  session for the account chosen in the manager, with six checks and a setting to turn it off.
* **Fix: safer automatic and manual rollbacks.** In case of doubt the plugin stays deactivated
  and the site keeps running; a failed manual rollback puts back the files that were running
  before the command; a recovery or rollback that fails keeps its restore point; on a multisite
  network a network-active plugin is reactivated network-wide.
* **Fix: a protected update recovers a dead one first, never crosses another one, and keeps its
  health check** even when WordPress throws an exception after copying the files.
* **Performance: lighter on shared hosting.** WP-Cron is no longer restarted at almost every
  sync, a failed login holds a page 2 seconds at most, the local purge runs twice a day, and the
  settings option is autoloaded (one SQL query less per page view).
* **Fix: a command closes every output buffer it opened**, so nothing can precede its JSON reply.

= 1.13.0-rc.3 =

* **Fix: a failed automatic rollback leaves the plugin deactivated.** The request that runs the
  update had loaded the plugin when it started (it was active), so the WordPress activation
  sandbox would not load it again: it would activate whatever the failed restore left on disk
  without testing it. After a failed restore, a plugin whose main file is already loaded by the
  request is no longer reactivated (automatic rollback, shutdown handler of the update request,
  manual rollback): it stays deactivated, and the error sent to the platform says so, with the
  same error code ("the plugin was left inactive: … which could not be checked because its code
  was already loaded earlier in this request…"). A restore now deactivates the plugin only once
  its folder has been set aside: a refusal before that (`version_drift`, integrity) leaves the
  plugin active and untouched instead of deactivated. Exception for a manual rollback (below):
  when the folder it started with was put back unchanged, the plugin is reactivated as before.
* **Fix: a failed manual rollback puts the plugin back as it was before the command.** When a
  manual rollback (`rollback_plugin`, local restore point or downloaded archive) fails once the
  plugin folder has been set aside (disk full while extracting, for instance), the folder that
  was running when the command started is put back unchanged, and the plugin, active before, is
  now reactivated. It used to stay deactivated: a WooCommerce shop whose rollback failed stayed
  down although it worked before. The error says so, with the same error code ("the plugin was
  put back as it was before this rollback… retry the rollback from the platform"). If
  reactivating it fails, the error says the previous files are in place but the plugin is
  inactive ("…but reactivating it failed, so it is inactive; reactivate it from the Plugins
  screen of WordPress…"). If that folder could not be put back, nothing changes: the plugin is
  reactivated only if it loads, otherwise it stays deactivated and the error says so. Automatic
  rollbacks and recoveries are not affected: the folder they put back is the new version found
  broken, or half-copied files.
* **Fix: a manual rollback from a downloaded archive follows the same path as one from a local
  restore point.** The plugin is now deactivated while its files are extracted (it stayed active
  while they were replaced), a refusal before its folder is set aside leaves it untouched, and a
  failure is handled as above (state before the command restored, or reactivation only if it
  loads, and the error says what became of the plugin).
* **Fix: a failed manual rollback from a local restore point keeps that point.** The point is now
  held (`hold_max_seconds`, 7 days by default) instead of keeping its expiry date, so the purge no
  longer deletes it: it stays available to try again.
* **Fix: a protected update never reactivates its plugin after a recovery run by another
  process.** When a step lasts more than 10 minutes, a recovery started by the cron takes the
  transaction over, restores the plugin and alone decides whether it is reactivated. If that
  restore failed and left the plugin inactive (it does not load), the update request, still
  running, used to force it active once the recovery had closed the transaction (nominal
  reactivation or shutdown handler), taking every page down with a critical error. The update
  request now reactivates the plugin only while the transaction is still its own, or after it
  closed it itself; its shutdown handler no longer reactivates a plugin that a recovery closed
  without reactivating.
* **Fix: the shutdown handler of a plugin update reactivates the plugin only if the WordPress
  upgrade returned.** This covers every `update_plugin`, with or without a restore point, the
  connector included. After a fatal error or a time limit hit while WordPress was replacing the
  files, the handler used to force the plugin active: its main file, already loaded by the
  request, was not loaded again and `active_plugins` was written anyway, so half-copied files
  could take every page down with a critical error. The plugin now stays deactivated, the
  connector included (the platform will see it unreachable). An exception thrown during the
  upgrade after WordPress deactivated the plugin also leaves it deactivated, and the error says
  so ("the plugin was left inactive: the update stopped while WordPress was replacing it…"). An
  upgrade that returns an error (WordPress put the previous files back) is unchanged: the
  plugin is reactivated.
* **Fix: once WordPress has finished copying the new files, a plugin update counts as returned.**
  WordPress still runs `upgrader_process_complete` before the upgrade returns (translation
  downloads, plugin hooks, the connector's own included). A fatal error or a time limit hit there
  used to leave the plugin deactivated, the connector included (site unreachable by the
  platform), although its files were complete. Copy completion is now detected
  (`upgrader_post_install`, without error, for this plugin) and the shutdown handler reactivates
  the plugin. An exception thrown there reactivates it at once, and the error says the new
  version was already installed ("WordPress had already installed the new version when this
  error occurred (its files are complete), so the plugin was reactivated…") instead of the
  wrong "left inactive… files may be incomplete".
* **Fix: a protected update no longer skips its health check when WordPress throws an exception
  once the new files are copied.** It used to stop there, with the new version reactivated but
  never checked: a version that broke the site stayed in place, every page down with a critical
  error, and no automatic rollback. The exception no longer stops a protected update: it carries
  on as after a successful copy (reactivation, health check, automatic rollback if the site is
  broken), and its result (`updated`, `auto_rolled_back`…) carries the error in a new
  `upgrade_error` field ("…so the protected update did not stop on it and went on as after a
  successful copy…"). If a recovery took its transaction over meanwhile, it stops like any update
  taken over, and its error repeats this one ("WordPress had also raised an error once the new
  version was installed…"). Simple updates and the connector's own update are unchanged (see
  above).
* **Fix: on a multisite network, an automatic rollback reactivates a network-active plugin
  network-wide.** It was reactivated for the current site only: the network state was read from
  a key that the update result never contains.
* **Fix: a recovery whose restore fails keeps its restore point.** The point is now held (up
  to 7 days, like after a failed automatic rollback) instead of keeping its expiry date, so the
  purge no longer deletes it: it stays available to put the previous version back by hand. A
  recovery whose restore succeeds is no longer reported `recovery_failed` when holding the point
  fails afterwards.
* **Fix: every `recovery_failed` result says what became of the plugin.** New `reactivation`
  field: `reactivated`, `left_inactive_load_error` (it raised an error while loading),
  `left_inactive_already_loaded` (its code was already loaded in the request, so loading could
  not be checked), `left_inactive_invalid` (WordPress refused to activate it) or
  `left_inactive_as_before` (inactive before the update). When a recovery gives up (3 unfinished
  recoveries), the detail, written before the reactivation attempt (it only said "reactivated
  only if it loads without error"), is completed after it with the exact cause and what to do. A
  failed recovery of a plugin that was inactive before the update now says so too ("the plugin
  was inactive before the update and stays inactive…"). After any failed restore, a plugin that
  the activation sandbox turned back on is no longer reported with the bare error: the error
  says it was reactivated, that its files may not be those of the restore point, and what to do
  ("the plugin was reactivated: it loads without error, but…"). A plugin that WordPress refused
  to activate before loading it (main file missing, plugin header unreadable, requirements not
  met) is no longer reported as failing to load ("WordPress refused to activate it before
  loading it…").
* **Fix: a command closes every output buffer it opened, even after an exception.** An
  exception raised by `upgrader_process_complete` skips the footer of the silent upgrader skin,
  whose output buffer stayed open. The command closed only one buffer level: it took the skin's
  buffer for its own and left its own buffer open, flushed at the end of the request, so text
  written there by third-party code could come before the JSON response. Every level opened
  during the command is now closed (never one opened before it), and their content is returned
  in `stray_output`, in the order it was written.

= 1.13.0-rc.2 =

Lighter on the server: fewer WordPress boots and fewer calls to the manager, same features.

* **Performance: the snapshot no longer restarts WP-Cron at almost every sync.** Update
  discovery runs twice a day. The snapshot used to wake WP-Cron (`spawn_cron()`: a second
  WordPress boot and a full update check) whenever the last capture was older than 6 hours,
  which was nearly every sync since the manager syncs about every 7 hours. The threshold is now
  13 hours: WP-Cron is woken only when the scheduled discovery is late (WP-Cron disabled or
  stuck, site without visits). With no capture at all, nothing changes.
* **Performance: a failed login holds a WordPress page 2 seconds at most.** The
  `user.login_failed` event is sent with a 2-second cap instead of 15, response not read (same
  address, headers and body), and at most 30 of them are sent per minute and per site, counted
  in a transient that expires by itself. Beyond that, attempts are neither sent nor counted (no
  database write), and sending resumes the next minute. No summary event is sent: the existing
  event format has none, and adding one needs a change on the manager side. Other events
  (successful logins, plugins, updates) are unchanged.
* **Performance: the local purge of restore points and used direct-login tickets runs twice a
  day instead of hourly.** The hourly schedule is migrated once, on load and on activation,
  keeping its next run time. Ticket validation does not depend on the purge: expiry is checked
  before single use, so an expired ticket is refused whether or not it was purged (covered by
  tests). A protected update whose request was killed without reaching the shutdown handler is
  now recovered by a one-off check of its own (`g2rd_connector_update_recovery_check`),
  scheduled 11 minutes after such an update starts and again while it stays open, so this
  recovery happens sooner than with the hourly run. That check only recovers: it never purges
  restore points or tickets. The purge itself is skipped while a protected update is running,
  so the restore point and archive of an update in progress are never deleted under it. The
  update refreshes its transaction after each long step (health measures, restore), so a check
  does not take a live update for a dead one unless a single step lasts more than 10 minutes.
  A request still running does not recreate a transaction that a check has closed (it re-reads
  the transaction, bypassing the options cache, before each refresh), except in a window of a
  few milliseconds with a persistent object cache. A dead update is recovered once: if its
  transaction cannot be removed, the check is not scheduled again (never at a past date), the
  plugin is not restored again, and the attempt is recorded in the
  `g2rd_update_txn_recovery` option. Expired restore points may stay on disk up to 12 hours
  longer (24 hours if an update was running at purge time), still within the per-plugin cap
  and the disk budget. Deactivation and uninstall also remove a pending one-off check;
  uninstall also removes the recovery record.
* **Fix: a new protected update recovers a dead one first instead of overwriting it.** An update
  killed mid-way (plugin deactivated, files half replaced) and not yet recovered is restored once
  before the new update opens; the recovery reserves the transaction (`recovering` step) before
  restoring, so a check running at the same time does not restore again and a protected update
  requested meanwhile is refused with the existing message ("another protected update is still
  running on this site…", now ending with "retry in a few minutes"). Closing and the shutdown
  handler only touch the transaction of their own process, an update whose transaction was taken
  over during a step longer than 10 minutes stops before updating the plugin with an explicit
  error, and a lost recovery check is scheduled again right before the plugin files change
  instead of waiting up to 12 hours for the purge.
* **Fix: recoveries, protected updates and manual rollbacks no longer cross each other.** A
  recovery run by the cron arms the shutdown handler and keeps a one-off check pending before it
  restores anything: a recovery killed mid-way is taken over in about 11 minutes instead of
  waiting up to 12 hours for the purge. Right before WordPress replaces the plugin files
  (`upgrader_pre_install` filter, before the plugin is deactivated), a protected update refreshes
  its transaction; if a recovery took it over during a download or transient refresh longer than
  10 minutes, the update stops there with an explicit error ("protected update stopped before
  replacing the plugin files… the plugin was not updated, retry in a few minutes"): the new
  version is never copied after the recovery put the previous one back, nor while it is still
  restoring. A protected update whose transaction was taken over while the files were being
  replaced stops right after the update with an explicit error: no health measure, no second
  restore at the same time, no `updated` or `not_updated` result (the recovery restores the
  previous version and reports its own result); if the update itself fails after such a takeover,
  its error says so ("its transaction was taken over by a recovery, which reports its own
  result"). Taken over during the health check, it does not roll back without its transaction: it
  fails with an explicit error and keeps the restore point for a rollback from the platform (known
  limit: it takes a health measure longer than 10 minutes). A recovery that died while restoring
  is no longer retried forever: after 3 recovery attempts that did not finish (a fatal error
  replayed each time), the next one does not restore, reports `recovery_failed` with an explicit
  detail and keeps the restore point, instead of leaving the plugin deactivated with no result for
  the platform. If the plugin was active, it is reactivated only if it loads without error
  (otherwise it stays inactive): its files are then at their most doubtful (maybe half
  extracted), and `active_plugins` is never written directly, which would take every page of the
  site down with a critical error. A protected update stopped because a recovery took over its
  transaction no longer reactivates the plugin while that recovery is still restoring it (the
  recovery reactivates it itself once done). A manual rollback (`rollback_plugin`)
  is refused with the same "another protected update is still running on this site… retry in a
  few minutes" message while a protected update or a recovery is running; a dead transaction
  does not block it. A recovery that outlived its reservation no longer marks the next recovery
  as done. The transaction is re-read even when it was read as missing earlier in the request
  (WordPress `notoptions` cache), and the `g2rd_update_txn_recovery` record is removed along
  with its transaction.
* **Fix: a restore that fails no longer forces the plugin active.** After a failed restore
  (automatic rollback, recovery of an interrupted update or manual rollback), the plugin is
  reactivated only through the WordPress activation sandbox, never by writing `active_plugins`
  directly (its folder may be half replaced, which would take every page of the site down with
  a critical error), and if it does not load there it stays inactive and the error sent to the
  platform says so ("the plugin was left inactive…").
* **Uninstall also removes the failed-login counter** (`g2rd_connector_login_failed_window`
  transient), on every site of a multisite network.
* **Performance: one SQL query less per page view.** The `g2rd_connector_settings` option
  (about 0.5 KB) is now autoloaded. Existing installs are switched once with
  `wp_set_option_autoload()`, without rewriting the value.

= 1.13.0-rc.1 =

Pre-release for the pilot: sites do not update to it automatically.

* **Feature: direct login from G2RD WP Manager.** A new `admin-ajax.php?action=g2rd_login` entry
  point opens the dashboard of this site from the manager, without a password. It only accepts a
  ticket signed with the site token, bound to this site and to one administrator account, valid
  for 60 seconds and usable once. Any refusal shows a plain 403 page that says what happened,
  the likely cause and what to do. The page links to the login page only when the ticket is
  genuine (valid signature); with no ticket, or a malformed or wrongly signed one, no link is
  shown, so a hidden login address (WPS Hide Login, Solid Security...) is never disclosed to
  an anonymous visitor.
* **Security: six checks, in this order.** Format and signature (constant-time comparison, with
  a key derived from the site token in a context distinct from command signatures), site,
  expiry (30 s clock tolerance, at most 90 s ahead), single use, the "Allow direct login from
  G2RD" setting, and that the account still has the `manage_options` capability.
* **Setting: "Allow direct login from G2RD"**, checked by default, in the settings page and in
  the admin panel. Unchecking it refuses every ticket at once. The setting is kept by the
  settings sanitizer (lesson of 1.12.0-rc.4).
* **Snapshot: new `site` fields** `login_url` (as filtered by plugins that move the login page),
  `direct_login_enabled` and `admins` (up to 50 administrators who really hold the
  `manage_options` capability: id, login, email, registration date), plus the `direct_login`
  capability.
* **Event: `direct_login`** (WordPress login and user id, manager user id) is sent after each
  direct login when events are enabled, once the response has been sent to the browser.
* **The session is opened without firing the `wp_login` hook**, so a direct login is not
  reported as a regular `user.login` event and a site-side two-factor plugin does not cancel it
  (two-factor authentication is required on the manager side instead).
* **Security: a ticket is consumed by a single atomic database insert**, so two simultaneous
  requests carrying the same ticket cannot both open a session. Consumed tickets are purged
  hourly after 10 minutes, and all removed on uninstall (on every blog of a multisite).
* **Tests: shared ticket vectors.** The ticket vectors are produced by the manager and replayed
  here byte for byte.

= 1.12.0 =

Stable release of the 1.12 line, piloted as 1.12.0-rc.1 to rc.5 (details in the entries below).

* **Feature: protected updates with automatic rollback.** Before a plugin update the connector
  takes a restore point; if the site stops answering correctly afterwards, the previous version
  is put back automatically. A restore point can also be used on demand from the manager.
* **Security: signed commands.** Commands sent by the manager carry an HMAC signature bound to
  the site, the command, a timestamp and a nonce (replay protection). Sensitive commands require
  a valid signature, from the REST route and from the command queue alike.
* **Security: the site token can be encrypted at rest with authenticated encryption** (read by
  default, written only when enabled), and the anti-replay registry is bounded by time.
* **Feature: two network fallbacks** for restrictive hosts: the token can travel in the
  `X-G2RD-Token` header, and outbound calls to the manager can be forced over IPv4.
* **Fix: the connector loads again on PHP 8.1**, the minimum version this plugin declares.

= 1.12.0-rc.5 =

* **Security: commands that require a signature now require it from the command queue too.**
  `rollback_plugin`, `delete_restore_point` and `set_signature_policy` already required a valid
  signature on the REST route, whatever the signature policy. The hourly cron, which pulls
  commands from the manager's queue, executed them without any check: a single unsigned queue
  entry could switch a site from `required` back to `report`, or delete every restore point.
  They are now executed from the queue only with a valid signed envelope (same key, same v1
  scheme, bound to the site and to the command, ±300 s window, replay protection); otherwise
  the site answers `failed` with an explicit, translatable message and counts the failure. The
  manager never puts these commands in the queue today, so no current traffic is refused; the
  historical queue commands (cache, updates, cleanup) run exactly as before. When the stored
  site token cannot be used (unreadable, or refused by the strict mode below), no signature is
  ever accepted, from the queue or anywhere else (`token_unavailable`): the key derived from an
  empty token could be computed by anyone. These commands are then refused with a message asking
  to re-enrol the site; historical commands keep their path.
* **Security: the anti-replay registry is now bounded by time, not by volume.** It used to keep
  at most 500 nonces and evicted the oldest ones even while they could still be replayed:
  500 signed requests within ten minutes were enough to make an earlier request replayable.
  A nonce is now kept for as long as it can be replayed (two ±300 s windows plus one minute).
  A memory guard of 5,000 live nonces remains; when it is reached, the new request's nonce is
  refused (`nonce_store_full`, counted in the signature diagnostics) instead of evicting a live
  one. In the default `report` policy the request is still accepted; it is refused only under
  the `required` policy or for commands that always require a signature, with an explicit,
  translatable message. The registry is now written under a MySQL advisory lock, so two
  simultaneous requests can no longer erase each other's nonce; if the host does not allow
  the lock, the plugin works exactly as before. Storage format unchanged: no migration.
* **Security: wordpress.org rollback archives can now be verified against a SHA-256 sent by the
  platform.** When a restore point is gone, `rollback_plugin` falls back to the archive on
  `downloads.wordpress.org`; its content was checked by nothing but the version header. The
  command now accepts a new `source_sha256` key (64 hexadecimal characters): the downloaded
  archive must match it, otherwise the site answers `rollback_failed_integrity` before touching
  anything (plugin neither moved nor deactivated, temporary file removed). A malformed value is
  refused before downloading. `expected_sha256` keeps its meaning (the local restore point only)
  and is never applied to the downloaded archive. Without `source_sha256`, which is the case of
  every current manager, behaviour is unchanged; the unverified download is recorded (counter and
  last case in the non-autoloaded `g2rd_connector_unverified_downloads` option, the
  `g2rd_connector_rollback_source_unverified` action) and the result now reports
  `source_integrity` and the computed `source_sha256_actual`. Integrity failures also report
  `via` (`restore_point` or `download`). No setting, signature policy or existing key changes.
* **Security: the site token can now be encrypted at rest with authenticated encryption,
  delivered in two steps.** Since 1.6.7 it was stored as AES-256-CBC without any integrity check
  (`enc:v1:`): a value altered in the database decrypted, without any error, into a modified
  token. This version can **read** a new `enc:v2:` format, `enc:v2:sb:` (libsodium secretbox,
  XSalsa20-Poly1305) or `enc:v2:gcm:` (AES-256-GCM), the algorithm being written in the value;
  the keys are still derived from the wp-config.php salts (no new secret). An altered `v2` value
  gives no token at all instead of a wrong one. **Writing** `v2` is off by default: sites keep
  writing the `v1` format 1.12.0-rc.4 reads, because the connector cannot be downgraded from the
  manager and a rollback release built on code unable to read `v2` would cut every migrated site
  off. It is enabled by the new `G2RD_CONNECTOR_TOKEN_V2` wp-config.php constant (or the
  `g2rd_connector_token_v2` filter); removing it again is a real switch: a `v2` token (or a `v1`
  value wrapping a `v2` one) is rewritten as plain `v1` on the next settings write, after a
  successful round trip (never rewritten as plaintext on a host without openssl). Release rule:
  no published version may drop the `v2` reader; a test checks it. With `v2` writing enabled, a
  `v1` or plaintext token is rewritten as `v2` on the next settings write (in practice the next
  accepted heartbeat), never at boot, after a successful round trip; its `v1` value is then kept
  in the non-autoloaded `g2rd_connector_site_token_v1` option (removed on uninstall; no copy is
  possible on a host without openssl). That copy follows the current token: regenerated on every
  new enrolment, emptied (never deleted) on "Disconnect from the manager". **Limit:** only `v2`
  values are protected against tampering. For compatibility, `v1` values and the historical
  plaintext token are still accepted by default, so someone with write access to the database
  can still replace the token with an old-format value (including the backup copy, or a
  plaintext token of their choice); with `v2` writing enabled, such a value is reported as
  `tokenState: legacy` in the admin page data. The new `G2RD_CONNECTOR_REQUIRE_AUTHENTICATED_TOKEN`
  wp-config.php constant (or the `g2rd_connector_require_authenticated_token` filter), off by
  default, refuses a `v1`-only or plaintext token once the site itself writes authenticated
  values (`tokenState: refused`, with an explicit admin notice); a `v1` value wrapping a `v2` one
  stays accepted. Existing values keep working byte for byte: a historical plaintext token is
  encrypted at boot as `v1`, as before (left as is without openssl). An unreadable token is never
  overwritten, and administrators now see an explicit notice instead of a silent disconnection
  (altered value or changed salts) telling them to disconnect then re-enrol the site; the
  standalone connector page shows that state instead of the green "enrolled" banner. The
  `g2rd_connector_token_cipher` filter (`sb`, `gcm`, `v1`) chooses among the algorithms the host
  and the `v2` option allow, `v1` also bringing a `v2` token back to `v1`. Nothing changes on the
  wire: same Bearer token, same signature key, no re-enrolment. Before downgrading the connector
  by hand to 1.12.0-rc.4 or older after a `v2` migration, remove the `v2` option and wait for a
  heartbeat; otherwise copy `g2rd_connector_site_token_v1` back into the `site_token` key of
  `g2rd_connector_settings`, or simply update the connector again (the value written by the
  older version is repaired on read).
* **Fix: the connector loads again on PHP 8.1.** Since 0.1.0, two methods of the outbound client
  (heartbeat and real-time events) declared the `true|WP_Error` return type; the standalone `true`
  type only exists from PHP 8.2. On PHP 8.1, the minimum version this plugin declares, merely
  loading that class was a fatal error, so the hourly heartbeat and every event sent to the
  manager crashed the request. The return type is now `bool|WP_Error` (accepted since PHP 8.0);
  the methods still only ever return `true` or a `WP_Error`, and nothing changes for callers or
  on the wire. A new test reads every PHP file of the plugin and refuses the syntaxes PHP 8.1
  does not know (standalone `true`, `false` or `null` types, DNF types, `readonly` classes, typed
  class constants), and runs `php -l` on each file with the interpreter running the tests, so the
  "PHP 8.1" CI job also catches what the reader does not.
* **Fix: a signed-only queue command without an envelope now blames the right cause when the site
  token is unusable.** If the stored site token cannot be read (or is refused by the strict
  mode), such a command is now refused with `token_unavailable` and the message asking to
  disconnect then re-enrol the site, instead of `signature_missing` and a message suggesting the
  platform predates signed commands.
* **Maintenance:** the `source_sha256` value of `rollback_plugin` is trimmed with an explicit
  character list, so its behaviour does not depend on the PHP version (PHP 8.6 widens the default
  list of `trim()`); the value is still validated as 64 hexadecimal characters. Admin screen
  build: `@wordpress/scripts` 36 and `@wordpress/element` 8.8 (the latter is provided by
  WordPress at runtime, not bundled); one line of the admin screen source reformatted for the
  new code style. No change to the shipped behaviour.

= 1.12.0-rc.4 =

* **Fix: the "Force IPv4 to the manager" option can now be saved.** In rc.3 the box could be
  ticked and saved, but it was unticked again on reload: the settings sanitizer, which
  WordPress runs on every write of the option, did not know the new key and dropped it. The
  option is now kept, from the settings page and from the admin panel alike. A new test
  checks that every boolean setting declared in the defaults survives a save, so a future
  option cannot be silently dropped the same way.

= 1.12.0-rc.3 =

* **The site token can travel in an `X-G2RD-Token` header.** Some shared-hosting firewalls
  reject any REST request carrying `Authorization`, from any origin, before WordPress even
  sees it. The fallback header is read only when `Authorization` is absent or unusable; same
  token, same comparison, same signature policy afterwards. Two tests guard the precedence.
* **"Force IPv4 to the manager" option** (off by default). On 2026-09-25 the host's CDN
  returned 403 to the server's outgoing IPv6 for every domain: heartbeats, events and
  enrollment died on the way while the site served its visitors normally. When enabled, the
  connector pins cURL to IPv4 for requests whose host is the manager's -- and only those.
  Replaces the hand-placed mu-plugin that did not follow plugin updates.

= 1.12.0-rc.2 =

* **A plugin is never left deactivated after a restore.** `activate_plugin()` includes the plugin's
  main file and lets third-party code run, all of it BEFORE `active_plugins` is written. A fatal
  error there used to leave the plugin switched off with no recourse. The fallback path, which runs
  no third-party code, now takes over. Reactivation is also attempted when the restore itself fails:
  the operation is transactional -- the original directory is put back -- so switching the plugin
  back on is always the right move.
* **`$wp_filesystem` is initialised before touching any files.** The connector does not need it
  (extraction goes through ZipArchive), but a lot of third-party code assumes it is available as
  soon as a plugin moves. That assumption holds in wp-admin and fails in a REST request.

= 1.12.0-rc.1 =

* **Plugin rollback with restore points.** When the manager asks for it, `update_plugin` now takes a
  health baseline, zips the plugin into `wp-content/g2rd-snapshots/`, updates, checks the site again
  (home page + admin-ajax) and rolls back automatically if the site regressed. Manual rollback,
  wordpress.org fallback, disk budget, grace period and a local hourly purge cron. The connector
  never rolls itself back.
* **Signed manager requests.** HMAC-SHA256 signature verified next to the Bearer, report-only by
  default (nothing is refused; the result is reported to the manager). New commands always require
  a valid signature. A toggle in the admin page switches to strict mode.
* **Auto-update guard.** After a rollback, WordPress will not silently reinstall the removed version.
* **Tests.** PHPUnit + Brain Monkey suite (unit tests without WordPress), excluded from the shipped zip.

= 1.11.8 =

* **Security** — closes the two remaining Dependabot alerts on the build tooling. `@wordpress/scripts`
  moves to 35.0, whose `@puppeteer/browsers` 3.x no longer depends on `extract-zip` (flagged for
  every published version, no fix available), and `adm-zip` is bumped to 0.6.1. `npm audit` is
  back to zero. None of this ships in the released plugin, which contains only PHP and the
  pre-built admin bundle.

= 1.11.7 =

* **Fix** — the self-updater now caches the GitHub "latest release" answer for six hours.
  It used to call the GitHub API on every rebuild of the `update_plugins` transient: core
  update checks, admin screen visits, and every synchronisation from the manager. The
  unauthenticated API allows 60 requests per hour per IP, and sites on shared hosting share
  that IP, so the ceiling was reachable across a fleet.
* **Safety** — the cache is flushed whenever the manager refreshes update data, before a
  synchronisation and before an upgrade. Without that, the connector updating itself could
  read a stale release and do nothing, silently. A failed GitHub call is remembered for only
  fifteen minutes so an outage is not retried on every request, yet never hides a release for
  six hours.

= 1.11.6 =

* **Security** — closes the `minimatch` ReDoS advisory. A single vulnerable copy (3.0.8) sat
  under `markdownlint-cli`; the override is scoped to that one parent, so the rest of the tree
  keeps the v9 and v10 copies its consumers expect. Also pins `qs` to 6.16.0, which clears
  three advisories reached through `express`.
* **Note** — one advisory remains and cannot be fixed from here: `extract-zip` is flagged for
  every published version, so no upgrade closes it. It is pulled in by `puppeteer`, which
  `@wordpress/scripts` ships for its end-to-end and performance commands. Escaping it would
  mean forcing `@puppeteer/browsers` 3.x, which requires Node 22.12 or newer while this
  project still builds on Node 20. None of it is part of the released plugin, which contains
  only PHP and the pre-built admin bundle.

= 1.11.5 =

* **Fix** — the settings panel stylesheet was never loaded. The plugin enqueued
  `assets/admin/build/index.css`, but `wp-scripts` emits `style-index.css`; a `file_exists()`
  guard meant the mismatch failed silently rather than raising an error, and it had been that
  way since the panel was written. The panel now picks up its intended styling: a 720 px
  column, spaced action buttons, and the version string in grey monospace.
* **Added** — right-to-left locales now get `style-index-rtl.css`, which was already built and
  shipped but had no way of being used.

= 1.11.4 =

* **Fix** — the dependency overrides introduced in 1.11.3 were too broad. Pinning `minimatch`
  to the v3 branch globally also downgraded the copies used by `typescript-estree`,
  `test-exclude` and `@sentry/node`, which expect v9 or v10; forcing `@opentelemetry/core` v2
  into `@sentry/node` made that package throw on load. Both overrides are now scoped so only
  the vulnerable copies are replaced, and the lockfile was regenerated so that `npm ci` and
  `npm install` build the same tree. Development toolchain only — the shipped plugin was never
  affected.
* **Fix** — the overrides now use plain package keys instead of the version-range selector
  (`"markdown-it@<14.2.0"`), which npm 10 does not interpret. The lockfile is generated with
  npm 10 and `npm ci` was verified under npm 10.8.2, 10.9.4 and 11.16.0, so the CI runners and
  a local machine build the same tree.
* **Note** — the release archive no longer ships the `docs/` folder, which held internal design
  notes.

= 1.11.3 =

* **Maintenance** — the admin build toolchain moved from `@wordpress/scripts` 28 to 34, and
  every known vulnerability in the development dependencies is now closed: `npm audit` reports
  zero. No PHP logic changed in this release, only the version header and constant.
* **Note** — the admin panel bundle was rebuilt by the newer toolchain. It exposes the same REST
  routes, requests the same WordPress script handles (`wp-element`, `wp-components`,
  `wp-api-fetch`, `react-jsx-runtime`) and ships identical styles.
* **Compatibility** — declared as tested up to WordPress 7.1.

= 1.11.2 =

* **Fix** — WordPress core updates were reported as failures even though they applied
  correctly. `Core_Upgrader` was the only upgrader built without a skin, so the default
  `WP_Upgrader_Skin` echoed its progress HTML (`show_message()` = `echo` + `flush()`) into
  the REST response body, ahead of the JSON. The manager could not decode that body and
  marked every site of the fleet as failed. Core updates now use `Automatic_Upgrader_Skin`,
  like plugin, theme and translation updates already did.
* **Hardening** — command output is buffered: anything a third-party plugin or a PHP notice
  writes while a command runs is captured and returned as `stray_output` instead of
  corrupting the JSON response.

= 1.11.1 =

* **Fix** — on sites running a persistent object cache (LiteSpeed Object Cache, Redis…), the
  capture written by the discovery job was wiped on every sync. WordPress stores transients **in
  the object cache** rather than the database when one is present, and the snapshot deliberately
  calls `wp_cache_flush()` to defeat stale `get_plugins()` data — thereby erasing our own capture.
  Measured across the fleet right after the 1.11.0 rollout: capture lost on both sites with an
  external object cache, intact on the four without. The capture is now stored in an option, with
  its own expiry check, so it survives the flush.

= 1.11.0 =

* **Fix** — third-party plugin updates are now discovered **without anyone opening the site's
  wp-admin**, which is the whole point of a fleet console. 1.10.0 relied on two sources that both
  failed in practice: the admin capture only happens if a human browses the site, and the
  "preserve before destroying" path never preserved anything. The snapshot called
  `wp_clean_plugins_cache()` / `wp_clean_themes_cache()` **without arguments** two lines earlier,
  and both core functions delete the update transients unless passed `false` — so the bridge
  always read an already-erased transient. Measured on a client site: forcing a privileged
  re-check put SEOPress PRO 10.1 in the database, the very next snapshot reported
  `has_update: false` and destroyed the entry.
* **New** — a dedicated WP-Cron job (`g2rd_connector_refresh_updates`, twice daily) forces a real
  re-check and captures the result. WP-Cron is one of the three contexts third-party updaters
  accept — SEOPress tests `DOING_CRON` explicitly — and it is the context WordPress itself uses
  for automatic updates. No privilege elevation, no admin visit. The schedule self-heals on boot,
  so existing installs get it on upgrade without replaying the activation hook.
* **New** — the snapshot exposes `updates_discovery` (`captured_at`, `stale`, `cron_disabled`,
  `next_run`). A site whose WP-Cron is disabled used to silently claim everything was up to date;
  the manager can now tell "nothing to update" from "I could not look". When the capture is stale,
  the snapshot also wakes WP-Cron up (`spawn_cron()`, non-blocking), so low-traffic sites refresh
  within one sync cycle.
* **Fix** — applying an update no longer wipes the pending updates of *other* premium plugins:
  the two post-upgrade cache clears also pass `false`.

= 1.10.0 =

* **Fix** — updates announced by third-party updaters that do not register in the REST
  context are now detected and reported to the manager. Measured on a production site:
  `SEOPRESS_Updater::check_update` hooks `pre_set_site_transient_update_plugins` and is
  active in wp-admin and WP-CLI, but not during a REST request. The snapshot deleted the
  `update_plugins` transient and rebuilt it without that entry, so the plugin was always
  reported as up to date. Not all premium plugins were affected — those whose updater
  registers unconditionally (Elementor Pro, Astra Pro, Fluent*) always worked.
* **Fix** — such updates can now actually be installed from the manager. `Plugin_Upgrader`
  reads the same transient to find the `package` URL; without the entry the upgrade
  "succeeded" without changing the installed version.
* **New** — update entries are captured from an admin screen (Plugins, Updates, Dashboard)
  into a 7-day cache, then replayed through the `site_transient_update_plugins` /
  `site_transient_update_themes` read filters. Replaying through a read filter avoids
  re-triggering the updaters already present (and their network calls) on every sync, and
  never writes reconstructed entries to the database.
* **New** — the settings screen (both the standalone page and the React tab) shows when the
  last capture happened and how many entries it holds.

= 1.9.4 =

* **Fix** — publisher name corrected to **G2RD Agence Web** (plugin `Author` header, update
  info modal and readme). No functional change.

= 1.9.3 =

* **Fix** — `update_plugin` / `update_theme` now report `updated: false` when the installed
  version did not actually change after the upgrade (e.g. a premium plugin/theme without a
  valid license "succeeds" in WordPress but stays on the same version). A `reason` field
  (`version_unchanged` | `upgrade_failed`) is added. Prevents false-positive maintenance
  records on the manager side.

= 1.9.2 =

Traçage de la mise à jour du cœur WordPress :

* **Nouveauté** — la commande `update_core` renvoie désormais la version installée
  **avant** et **après** la mise à jour (`version_before` / `version_after`). Le
  tableau de bord G2RD peut ainsi tracer précisément le changement de version du
  cœur (ex. « WordPress mis à jour · 6.4 → 6.5 ») dans la maintenance du site et le
  portail client, au lieu d'un simple « à jour ».

= 1.9.1 =

Fiabilité de l'optimisation de la base de données :

* **Correctif** — `optimize_database` ne lance désormais `OPTIMIZE TABLE` que sur
  les tables réellement fragmentées (overhead > 0), au lieu de toutes les tables du
  préfixe WP. La durée de l'opération chute fortement sur les gros sites, ce qui
  évite de dépasser le délai d'attente du tableau de bord (faux « échec »). Le
  résultat renvoie l'overhead avant/après et le nombre de tables optimisées.

= 1.9.0 =

Enrôlement depuis l'onglet « Manager G2RD » :

* **Nouveauté** — l'onglet React « Manager G2RD » (Apparence → Options G2RD)
  permet désormais d'enrôler le site directement : champ *Token d'invitation* et
  boutons *Enrôler le site* / *Enregistrer* / *Déconnecter du manager*, via un
  point de terminaison REST d'administration locale (`g2rd/v1/admin`) gardé par
  la capacité `manage_options` et un nonce.
* **Correctif** — l'enrôlement était impossible lorsque le thème G2RD (>= 1.19)
  était actif : seul l'onglet React s'affichait, sans champ token ni bouton
  d'enrôlement. Le formulaire PHP autonome reste le repli pour les autres thèmes.

= 1.8.0 =

Maintenance & santé de la base (façon ManageWP) :

* **Snapshot enrichi** — le point de terminaison `/snapshot` renvoie désormais un
  bloc `db_health` : compteurs de commentaires indésirables, révisions d'articles,
  articles à la corbeille, transients expirés, taille des options autoloadées et
  overhead de la base (Mo). Lecture seule ; le manager affiche ces compteurs.
* **Deux nouvelles commandes distantes** — `empty_trashed_posts` (vide la
  corbeille, suppression définitive) et `delete_expired_transients` (purge les
  transients expirés). La purge des transients d'`optimize_database` a été
  factorisée et réutilisée.

= 1.7.1 =

Correctif critique — réactivation après mise à jour :

* **Le connecteur se réactive désormais « quoi qu'il arrive » après une commande
  `update_plugin`**, y compris lorsqu'il se met à jour LUI-MÊME. WordPress
  désactive silencieusement un plugin actif pendant l'upgrade
  (`deactivate_plugin_before_upgrade`) sans le réactiver en contexte REST/cron.
  Si la requête mourait (erreur fatale ou dépassement de `max_execution_time`)
  entre cette désactivation et la réactivation — ou si l'upgrade renvoyait une
  `WP_Error` qui interrompait le flux avant la réactivation — le plugin restait
  éteint. Étant éteint, plus aucun cron ne tournait pour le rétablir : le site
  devenait injoignable par le manager, irrécupérable à distance. La réactivation
  est désormais (1) protégée par un filet `register_shutdown_function` qui
  s'exécute aussi en cas d'arrêt anormal, et (2) idempotente, avec écriture
  directe de l'option `active_plugins` en dernier recours si `activate_plugin()`
  échoue.

= 1.7.0 =

Nouveautés (pilotées par le manager) :

* **Commande `update_translations`** — met à jour les packs de langue du cœur,
  des plugins et des thèmes via `Language_Pack_Upgrader` (mode silencieux,
  contexte REST/cron). Renvoie le nombre de packs mis à jour / en échec.
* **`site_icon_url` dans le snapshot** — expose le vrai favicon (Site Icon réglé
  dans l'admin WP, via `get_site_icon_url()`) pour que le manager l'affiche dans
  ses pages de gestion (repli sur l'icône générique si absent).

= 1.6.7 =

Durcissement suite à l'audit sécurité du 2026-06-21 (3 findings LOW) :

* **`/health` (public) minimal (anti-fingerprinting)** — ne divulgue plus
  `wp_version` / `php_version` / le statut d'enrôlement à un appelant anonyme ;
  ne renvoie que `ok` + `connector_version`.
* **`site_token` chiffré au repos** (AES-256-CBC, clé dérivée des sels WP, hors
  DB) : un dump SQL seul ne l'expose plus. Migration auto des installs legacy
  au démarrage.
* **Vérification SHA-256 des mises à jour** — le `GitHubUpdater` contrôle le
  hash publié (asset `.sha256`) du ZIP avant installation ; toute divergence
  avorte l'installation.

= 1.6.6 =

* **Fix (root cause): the `/snapshot` REST response is no longer cached by
  LiteSpeed / LSCWP**. The endpoint is authenticated with a Bearer SiteToken, so
  to a page cache it looks like a cacheable anonymous GET. LiteSpeed was serving
  a **frozen** snapshot to the manager — the connector PHP (and all its internal
  cache-busting, including the 1.6.4/1.6.5 fixes) never even ran on a cache HIT,
  so updated plugins kept showing as "update available" no matter how many times
  the manager resynced (`x-litespeed-cache: hit` on `/snapshot`). The connector
  now opts every `g2rd/v1` REST response out of caching via the official
  `litespeed_control_set_nocache` action plus `X-LiteSpeed-Cache-Control` /
  `Cache-Control: no-cache` headers (hooked on `rest_pre_dispatch`). This is the
  real fix for the recurring phantom-update reports; 1.6.4/1.6.5 addressed the
  object-cache and realpath/stat-cache layers, which only mattered on cache
  MISSes.

= 1.6.5 =

* **Fix: a plugin/theme updated through the manager (or auto-updated) is no
  longer reported as still needing that update**. Follow-up to 1.6.4, which
  fixed the *object cache* layer but left a second one untouched: the
  per-worker **realpath/stat cache**. When a plugin is updated its directory is
  replaced (new inode); a long-lived PHP-FPM/lsphp worker can keep the old inode
  cached, so `get_plugin_data()` re-reads the pre-update `Version:` header (e.g.
  `3.1.0`) for a file that is already `3.1.5` on disk — a phantom "update
  available" that survived every resync. Reproduced on Hostinger with FluentCRM
  Pro (`fluentcampaign-pro`). The `/snapshot` endpoint now calls
  `clearstatcache( true )` before reading plugin/theme versions, plus a targeted
  `clearstatcache( true, $path )` per file (the `true` flag also flushes the
  realpath cache — the no-argument form does not).
* **Hardening: the connector now invalidates its own compiled bytecode too**.
  The defensive OPcache pre-invalidation only globbed `wp-content/plugins/*/*.php`,
  which covers a plugin's root file but not nested classes
  (`includes/Rest/…`, `includes/Commands/…`). Under
  `opcache.validate_timestamps=0` a stale compiled `SnapshotController` could keep
  running after the connector itself was updated. It now recursively invalidates
  `G2RD_CONNECTOR_DIR/includes` and the main plugin file.

= 1.6.4 =

* **Fix: a plugin/theme that is already up to date is no longer reported as
  needing an update**. The `/snapshot` endpoint read `version_installed` from
  `get_plugins()`, which caches the whole plugin list in the `plugins` object
  cache group. On hosts with a persistent object cache (LiteSpeed / Redis on
  Hostinger), that cache could survive `wp_cache_flush()` /
  `wp_clean_plugins_cache()` between REST requests and return the pre-update
  `Version:` header (e.g. `2.5.0`) even though `wp-admin → Plugins` and the disk
  already showed `2.6.0`. The manager then kept proposing an update that was
  already applied. The `wp_cache_flush()` added in 1.6.2 was not enough on these
  hosts. The endpoint now reads the installed version **fresh from each file**
  via `get_plugin_data()` / `get_file_data()` (a direct file read, bypassing the
  object cache entirely) for both plugins and themes — exactly what the
  `wp-admin` Plugins screen does.

= 1.6.3 =

* **Fix: an active plugin is no longer deactivated by `update_plugin`**.
  `Plugin_Upgrader::upgrade()` silently deactivates an active plugin before the
  file swap (core's `deactivate_plugin_before_upgrade`) and does not reactivate
  it in a REST/cron context. The command now records the activation state before
  the upgrade and silently reactivates the plugin afterwards (network-aware).
  The command response gains `was_active` and `reactivated` booleans.

= 1.6.2 =

* **Snapshot freshness defense in depth** : `wp_cache_flush()` is now
  called inside the `/snapshot` REST endpoint BEFORE
  `wp_clean_plugins_cache` / `wp_clean_themes_cache`. On hosts that ship
  a persistent object cache (Redis, Memcached, LiteSpeed Object Cache,
  Hostinger AI Assistant cache wrapper, etc.), `get_plugins()` could
  otherwise return a stale cached `Version:` header for a plugin that
  was just updated. The site's `wp-admin → Plugins` page would correctly
  show the new version (1.6.1) but the manager would still see and
  report the old one (1.5.1). This flush guarantees the snapshot always
  reads fresh data from disk, at the cost of one extra cache rebuild
  per sync (~50-300 ms depending on the cache backend). Pattern aligned
  with the `clear_cache` command which already does it.
* Also pre-invalidates OPcache for `wp-content/plugins/*.php` and
  `wp-content/themes/*/{style.css,functions.php}` defensively, in case
  the host runs with `opcache.validate_timestamps=0` (some PHP-FPM
  pools on shared hosting).

= 1.6.1 =

* **Plugin Check conformance**: exception messages in the `update_plugin` /
  `update_theme` commands are now escaped with `esc_html()`
  (`WordPress.Security.EscapeOutput.ExceptionNotEscaped`). No behaviour change.

= 1.6.0 =

* **2 new commands : `update_plugin` and `update_theme`**. The manager can
  now trigger a real WordPress update on a specific plugin or theme via
  `POST /wp-json/g2rd/v1/command` with a `payload` carrying the file path
  (`{file: "akismet/akismet.php"}`) or stylesheet
  (`{stylesheet: "twentytwentyfour"}`). Backed by `Plugin_Upgrader` and
  `Theme_Upgrader` with an `Automatic_Upgrader_Skin` (no output).
* **Defensive whitelist**: both commands check that the target is
  actually installed via `get_plugins()` / `wp_get_themes()` before
  invoking the upgrader. Arbitrary path injection (e.g.
  `../../wp-config.php`) is rejected with a clear error message.
* **Forced transient refresh before upgrade**: `delete_site_transient()`
  on `update_plugins` / `update_themes` is called inside the upgrade
  command itself, so custom GitHub Updaters re-evaluate against their
  remote API right before the upgrade fires.
* **`payload` parameter on `POST /command`**: the REST endpoint now
  accepts an optional `payload` object alongside `command`. Legacy
  commands (clear_cache, update_core, etc.) ignore it silently.
* **HeartbeatJob drains payloads too**: when the manager queues an
  `update_plugin` / `update_theme` command, the cron drain reads the
  `payload` from the response and passes it to
  `CommandExecutor::run()`.
* **`CommandExecutor::run()` signature extended** with an optional
  second `$payload` parameter. Backwards compatible with v1.5.x
  callers that only pass the command name.

= 1.5.2 =

* **WordPress.org Plugin Check conformance** (hardening, no behaviour change):
  * `/snapshot`: `$_SERVER['SERVER_SOFTWARE']` is now unslashed and sanitized.
  * `register_setting()` now declares a `sanitize_callback` (`Settings::sanitize()`).
  * `includes/autoload.php` now blocks direct file access (`ABSPATH` guard).
  * Direct maintenance DB queries (OPTIMIZE TABLE, transient cleanup) annotated.
  * readme.txt: disclosed the GitHub Releases API as an external service and
    bumped "Tested up to" to 7.0.
* CI: added an automated WordPress Plugin Check workflow on every push/PR.

= 1.5.1 =

* **Test release**: no functional change versus 0.1.5 — validates the GitHub self-update notification flow end-to-end (now-public repo → `releases/latest` → "update available" notice on installed sites).

= 0.1.5 =

* **Real-time update detection regardless of WP cache**: the `/snapshot`
  endpoint now explicitly clears the `update_core`, `update_themes` and
  `update_plugins` site transients before re-running `wp_version_check()`,
  `wp_update_themes()` and `wp_update_plugins()`. Without this, WordPress'
  internal 12h cooldown ("minimum_period") could silently skip the refresh
  and return a stale snapshot — so a theme or plugin with a newly published
  GitHub release would still show "up to date" in the manager until the
  next cron run.
* This is a defense-in-depth fix on top of the v0.1.2 sanity check: we now
  both **force the transient refresh** AND **verify `version_compare(candidate,
  installed, '>')`** before flagging `has_update=true`. Net result: the manager
  dashboard reflects the real upstream state at every sync, no matter when
  the last cache refresh happened.
* Additional CI hardening: PHPCS alignment rules (DoubleArrowNotAligned,
  MultipleStatementAlignment) explicitly excluded — they were cosmetic and
  caused churn on every variable rename. Pattern adopted by Yoast / ACF /
  WooCommerce. All structural and security sniffs remain active.

= 0.1.4 =

* **3 new maintenance commands** the manager can trigger remotely (extends the
  Phase 3 command queue):
  * `delete_spam_comments` — purge all comments marked as spam in one batch
    via `wp_delete_comment(force_delete=true)`. Returns deleted count.
  * `delete_post_revisions` — drop all rows of `post_type='revision'` to
    reclaim DB space. Uses `wp_delete_post_revision()` (no trash bin).
  * `optimize_database` — `OPTIMIZE TABLE` on every wp-prefixed table,
    purge of expired transients (`_transient_timeout_*` < now), and cleanup
    of orphaned transient timeout options.
* **Upgrade events now include actor**: `Events\Listener::on_upgrader_complete()`
  now captures the WP user that triggered a core/plugin/theme/translation
  update (`wp_get_current_user()`). If the event comes from the WP cron auto-
  update, actor is `cron`. Sent to the manager for proper audit attribution.
* **Translations inventory in the snapshot**: new `translations` section in
  `GET /wp-json/g2rd/v1/snapshot` payload listing installed languages,
  current locale, and available `.mo`/`.po` updates (with type/slug/language/
  version). The manager can now display and act on translation updates the
  same way it handles plugin/theme updates.

= 0.1.3 =

* GitHub Updater: every site running this plugin now receives automatic update
  notifications when a new release is published on
  https://github.com/SebG2RD/g2rd-connector/releases. WordPress detects the
  release in **Plugins → Updates** and lets the admin install it with one click,
  exactly like a plugin from the official directory. Mirrors the pattern already
  in use for the companion theme `g2rd-theme`.
* Hooks: `pre_set_site_transient_update_plugins`, `plugins_api`,
  `upgrader_source_selection`. Falls back gracefully if api.github.com is
  unreachable. Normalizes the extracted ZIP folder to `g2rd-connector/`
  regardless of GitHub's auto-generated zipball naming.

= 0.1.2 =

* Fix "phantom update" bug: snapshot endpoint now forces refresh of WordPress
  caches (`wp_clean_themes_cache`, `wp_clean_plugins_cache`, `wp_update_themes`,
  `wp_update_plugins`, `wp_version_check`) before reading inventory. Without
  this, a theme or plugin updated via a custom updater (GitHub updater, FTP,
  WP-CLI) could keep reporting "update available" in the manager dashboard
  even after the actual update was applied.
* Strict `version_compare` sanity check on every `has_update` flag: only
  reports an update when the candidate version is strictly newer than the
  installed one. Defends against stale `update_themes` / `update_plugins`
  transients.

= 0.1.1 =

* Remote command queue: hourly draining of pending manager commands (opt-in `remote_commands_enabled`).
* Shared `CommandExecutor` between the REST endpoint and the cron poller.

= 0.1.0 =

* Initial release.
* REST: `GET /wp-json/g2rd/v1/snapshot` (Bearer SiteToken).
* REST: `GET /wp-json/g2rd/v1/health` (public).
* REST: `POST /wp-json/g2rd/v1/command` (Bearer SiteToken) — `clear_cache`, `check_updates`, `update_core`.
* Outbound: enrollment, hourly heartbeat, real-time event push to the manager.
* Adaptive admin UI: tab inside *Appearance → G2RD Options* if `g2rd-theme` >= 1.19 is active, otherwise top-level menu.
* Compatible with WordPress 6.4+ and PHP 8.1+.

== Upgrade Notice ==

= 0.1.0 =

First public release. No upgrade path yet.
