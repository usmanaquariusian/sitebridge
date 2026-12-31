=== SiteBridge Deployment Manager ===
Tags: deployment, staging, github, backups
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 6.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Review tracked theme code, send selected WordPress content, check GitHub Actions and restore recent content or code releases.

== Description ==

SiteBridge connects each sending WordPress installation to its own private GitHub App. It can also compare and send content between explicitly paired WordPress sites. Elementor and WooCommerce are optional. The dashboard is available to trusted single-site administrators in the main SiteBridge menu below Settings.

Restore a trusted encrypted backup onto a fresh installation or replace an isolated existing staging site. Use Standard for selected content, GitHub for reviewed manual pulls, or Advanced for an independent Actions receiver. Manual pulls can replace executable website code. Only trust protected repositories and administrators.

== Private backups ==

Open Backups. Configure SITEBRIDGE_BACKUP_DIR as a private absolute directory outside all web roots and SITEBRIDGE_BACKUP_KEY as 64 random lowercase hex characters. Store a separate copy of the key offline. One-time exports work without this setup.

Create and verify a named point before enabling daily or weekly WP-Cron events. Set retention from 2 to 30 points. On receiving sites, optionally require a verified point before supported content applications, code pulls where available and plugin installs. Unchanged file blocks may share disk space. Keep separate offsite copies. Selected recovery covers existing regular page or post text and existing JPEG, PNG or WebP uploads up to 8 MiB.

== Plugin updates ==

Both sites need SiteBridge 5.2 or later and a Standard connection. Choose Changes > Software. Sending through GitHub commits the version record to the private repository and may start Actions. The receiver still approves installation in Notifications. WordPress.org must offer the exact update for the installed active plugin. Direct filesystem access, ZipArchive and private temporary storage are required. SiteBridge retains one temporary plugin backup. Keep independent backups of files and database. File recovery cannot undo database migrations.

== Installation ==

Open SiteBridge > Setup guide after activation. Confirm this site’s role and select a delivery method. The checklist links to each step. It does not change your hosting configuration or approve a connection. Return here on each site after copying it.


1. Install the standalone ZIP on each single site with PHP 8.1+, OpenSSL, Sodium, zlib and a MySQL-compatible database with named locks. Keep HTTPS, stable salts and independent backups. Never load two editions simultaneously.
2. Isolate staging with a matching WordPress version and database prefix. Version 6.0.0 accepts SiteBridge 5.0.2, 5.1.0 through 5.1.5, 5.2.0, 5.2.1, 5.3.0 through 5.3.2, 5.4.0, 5.5.0, 5.6.0, 5.7.0, 5.8.0, 5.9.0 and 6.0.0 backups. Set WP_ENVIRONMENT_TYPE to staging, disable public access, external object cache, outbound mail, scheduled processing and payments. Fresh requires only SiteBridge active. On a populated staging site, choose Replace existing website after taking an independent backup. Leave loopback health checks available.
3. Open Export site and save the private key separately from your encrypted backup. Restore only trusted archives on a disposable destination. Sign in with the source administrator afterwards. Check vendor secrets and integrations. Never restore onto a working store.
4. Use Settings > Standard to request a connection. In Notifications on the HTTPS receiver, verify the sender code and approve. Open Changes > Software for exact WordPress.org plugin releases. See Rollback for recent recovery points.
5. Optionally authorize a separate GitHub App per site. Pick one private website repository. Connect receivers to matching tracked files on staging and production before editing. Choose read-only registration on live. Push from local, pull on staging, test, promote from staging and pull on live.
6. Alternatively, use Advanced for an external deployment workflow. Never use automatic delivery and manual pulls together on one destination.

== Backup scope ==

Site copy includes prefixed database tables, users, orders, settings, plugins, MU plugins, themes, uploads and languages. Keep backups private. Excludes core, configuration, SiteBridge itself and its connection state, hidden files, links, selected caches and backups. Custom database structures, nonstandard paths and external storage require separate review. Large jobs depend on server timeouts, disk space and database permissions. Interrupted restores may require rebuilding the fresh destination. The original database tables are retained after a successful cutover.

== Deployment scope ==

Git compares supported UTF-8 files in the active theme and top-level must-use PHP files already tracked under wp-content. Supported extensions include PHP, CSS, JavaScript, HTML, Twig, JSON, SCSS and text. Custom paths can be added using the sitebridge_code_files filter for trusted managed files. Review binary assets, new files, deletions, symlinks, executable files, unrelated repository files and custom build systems separately. Limits include 4 MiB per file and 6 MiB per staging commit. A deployment branch containing unsupported tracked WordPress files can require separate review. Inspect all changes for confidential data before approving, especially in public repositories.

Changes filters supported post fields. Preview up to 20 items with up to 10 MiB of new media per release. Confirm the destination Inbox and compare all content, embeds, scripts, identifiers and links before approval. New pages and posts are drafts. Match existing items by type and slug. Transfers include title, body, excerpt, featured image and supported Elementor fields. Products and templates must exist on the receiver. Standard content transfer does not copy orders, customers, payments, stock, arbitrary settings, custom tables, every builder field or complete databases. Existing block menus, synced patterns, static Elementor template references and selected block media can be mapped. Check classic menus and shortcodes manually. Approved ACF fields on pages and posts require a developer allowlist. Changes > Database can send one display format, posts-per-page count or existing Text widget for review. Rollback retains the previous display value. Complete native database migrations and plugin updates separately. Signed offline files are not encrypted. Protect and delete them after use.

== Recovery ==

History on the sending site can restore the previous Git tree for the latest SiteBridge release if no newer commit intervened. It creates a new commit on the same branch and triggers your workflow. History on a receiving site keeps five content snapshots. Restore newest first. Uploads are retained. Caught write or health failures trigger an attempted content restore. Check Diagnostics and History if an update is interrupted.

A PHP plugin cannot run during a WordPress boot failure. Use an independent release receiver with rollback and a server watchdog. Keep a verified external backup of files, database and uploads. Avoid restoring an entire live database over newer orders. Network, database and server failures can still cause downtime.

== Production security ==

Use HTTPS and install a compatible version of https://wordpress.org/plugins/two-factor/ on approving sites. Enable Authenticator App in your WordPress profile. Production changes and production Git publication require a fresh code. Upgrade paired sites together. Advanced > Security and audit shows local access and a restricted history of up to 500 pseudonymous events, retained for 30 days by default. Configure optional SITEBRIDGE_ACCESS, SITEBRIDGE_REVIEWERS and SITEBRIDGE_AUDIT_DAYS in host settings. Review interrupted reservations under Rollback. Credential screening is limited. Always keep exports and backup keys private.

== External services ==

Optional GitHub repository webhooks require HTTPS and a unique SITEBRIDGE_WEBHOOK_SECRET on the host. SiteBridge stores up to 100 delivery summaries with fingerprints. Webhooks cannot authorize deployment. New generated staging workflows require SITEBRIDGE_AUTO_STAGING set to true in GitHub after receiver setup. Protect production with a required GitHub environment reviewer.

Optional release notices use WP-Cron and WordPress mail or Slack incoming webhooks. Enabling Slack requires SITEBRIDGE_SLACK_WEBHOOK on the host and administrator consent in Settings > GitHub. Notices send the environment, operation, result and sometimes a short commit ID to the selected channel. Slack terms https://slack.com/terms-of-service and privacy https://slack.com/privacy-policy apply. Disable notices in Settings > GitHub.

GitHub is optional. Clicking Connect GitHub sends site and callback URLs, the requested permissions and a random state to GitHub. On approval SiteBridge exchanges the one-time registration code over HTTPS. It stores the app signing key encrypted using site-specific key material derived from WordPress salts. Keep salts separate from backups and restrict server access. Site administrators and code running on your server must be trusted. GitHub receives signed app requests, repository identifiers and API queries when you configure or open connected deployment screens. Approved staging releases send the reviewed code and commit metadata to GitHub. Production promotions use repository object IDs. Read-only production registration requests Contents read. Sender GitHub permissions include repository contents read/write, metadata and Actions read. The plugin does not need Windows Credential Manager or a personal access token. Disconnect locally and delete or uninstall the app on GitHub to revoke access. Reconnect after moving the site or changing its salts.
GitHub Terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
GitHub Privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

Your chosen WordPress destination receives signed comparison requests containing configuration fingerprints, plugin and version details, content identifiers and field hashes. Approved transfers include selected records and media. These requests use your configured domain. Check its privacy policy before connecting. No central SiteBridge service is used. Deactivating the plugin retains configuration, recovery history and diagnostics. Disconnect integrations before uninstalling.

== Privacy and retention ==

Full backups can contain customer records, password hashes, form submissions and third-party secrets. Limit access, keep keys separate and delete obsolete copies. The last 100 diagnostic events may include filenames and content IDs. Clear old logs in Advanced > Diagnostics. Review stored snapshots and copied data when handling privacy requests. Deleting a record on one site does not remove copies elsewhere. Review the suggested text under Settings > Privacy before publishing your policy.

== Workflow setup ==

For Advanced automation, open Settings > CI/CD to generate a workflow using the existing release branch. The optional review branch requires temporary Workflows write access. Grant it only during setup, approve the installation change and revoke it afterwards. Copying the preview into GitHub avoids granting this permission. Review existing CI triggers before creating any branch. Merging can deploy immediately. Use the separate SiteBridge recovery kit for this SSH workflow or configure your own pipeline. The Download ZIP button downloads a snapshot from GitHub to your browser. It does not update your checkout.

== Changelog ==

= 6.0.0 =
* Monitor independent sites with optional read-only status keys. Run guarded content operations with WP-CLI.

= 5.9.0 =
* Require production authenticator confirmation. Add host access rules, team review, audit records, paired Git reservations and credential checks.

= 5.8.0 =
* Add signed GitHub events, manual branch previews, reviewer requests, deployment notices and production file verification.

= 5.7.0 =
* Map selected block and Elementor references and opt-in ACF values. Send display settings and Text widgets for approval and rollback.
* Review field differences since the last successful content apply. Confirm destination edits individually before replacement.

= 5.6.0 =
* Schedule and verify private restore points, reuse unchanged file blocks and recover selected content or images.

= 5.5.0 =
* Preview release scope, inspect conflicts and follow deployment progress and local history on Home.

= 5.4.0 =
* Show the next deployment step, connection issues and recovery choices on Home. Explain rollback scope and limitations for each type of change.

= 5.3.2 =
* Disable deployment on multisite. Reject duplicate pending requests from the same site and signing key.
* Remove actor IDs from diagnostics and suggest privacy policy text for administrators.

= 5.3.1 =
* Hardened file transfers, streaming backups and restore validation. Earlier supported archives remain readable.

= 5.3.0 =
* New role-based Setup guide with pairing checks and GitHub permission defaults.

= 5.2.1 =
* Fixed plugin notifications after a successful Git push and when using Standard alone.

= 5.2.0 =
* Dedicated SiteBridge menu, connection requests, separate export and import, software notifications and plugin file rollback.

= 5.1.5 =
* Verify the uploaded size on the open file to avoid stale chunk sizes on PHP 8.1 and 8.2.

= 5.1.4 =
* Allow 45 seconds and one 15-second retry for a timed-out restore check. Check homepage access on the first replacement chunk. Show the failure stage, response type, UTC time and completed rollback.

= 5.1.3 =
* Attach the restore panel to the selected method and group file, key and confirmation fields.

= 5.1.2 =
* Run the homepage check before scanning. Leave generated Elementor CSS to the destination during replacement and identify conflicting files.

= 5.1.1 =
* Show backup transfer progress and warnings. Preserve protected MU text files with only checkout line ending differences.

= 5.1.0 =
* Replace populated staging databases and matching files with a recovery point. Keep the destination address, configuration and verified incoming connection. Files absent from the backup remain on disk.
* Existing administrator accounts and transactions are replaced. Use only on isolated test sites. The old tables and overwritten file bytes remain in your database. Review disk space and restrict access to recovery data.

= 5.0.2 =
* Stream encrypted backups without accumulating the entire response in PHP page buffers.

= 5.0.1 =
* Test build accepts the quoted trigger enum label in import history tables. Databases with triggers still need separate migration.

= 5.0.0 =
* Test build with site copies, guided navigation and manual GitHub delivery.

= 4.1.0 =
* Added guided setup, workflow previews and review branches, snapshot downloads and a release dashboard.

= 4.0.0 =
* Added site-specific private GitHub App registration, release previews, staging promotion and code rollback.
* Kept GitHub authorization independent of the operating system and hosting account.
