=== SiteBridge Deployment Manager ===
Tags: deployment, staging, github, backups
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 4.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Review tracked theme code, send selected WordPress content, check GitHub Actions and restore recent content or code releases.

== Description ==

SiteBridge connects each sending WordPress installation to its own private GitHub App. It can also compare and send content between explicitly paired WordPress sites. Elementor and WooCommerce are optional. The dashboard is available to trusted single-site administrators under Tools > Deployment Manager.

A Git commit starts your own pipeline. Configure server deployment, health checks and backups independently. This plugin does not store SSH keys, run Git on your machine, install third-party plugin packages, provision hosting or execute code downloaded from GitHub.

== Installation ==

1. Install and activate on each site. Never activate a second copy when the must-use edition is already installed. Use OpenSSL, Sodium, stable WordPress salts, MySQL-compatible named locks and HTTPS. Localhost development can use HTTP. Back up first.
2. Pair content in Connections first. Changing the target requires confirming your GitHub connection again. Configure a repository with existing staging and production branches, screen branch permissions, protect workflow changes and configure the matching Actions workflows. Keep SSH secrets in separate GitHub environments. Require production approval. Include only reviewed code in the repository.
3. On local, open Tools > Deployment Manager > GitHub. Click Connect GitHub. Create the suggested private app using your GitHub account, install on Only select repositories and select one repository. Return and choose Local to staging and the workflow filename. Each app needs a repository owned by the GitHub account creating it. Organization-owned repositories may require a separate owner registration.
4. Review changed files in Overview and approve Push to Staging. Verify the Actions result and the actual staging site. The GitHub API commits directly to the remote repository. Synchronize any separate Git checkout before using Git manually again.
5. Configure a separate private app on staging. Select Staging to production only after the production workflow and backup receiver are in place. Push to Production requires the latest staging run to succeed and the managed files to match. SiteBridge copies matching Git blobs to the production tree. It does not merge workflow changes. Check approval rules, health checks and branch protections independently.
6. For content, enter the outgoing HTTPS home URL under Connections. Verify the sending address and public key with the other administrator before trusting them on the receiver. Configure this before GitHub or reconfirm the repository when the target changes. A single site can have one source and one destination. Never pair an untrusted sender. The handshake permits proposing unrestricted post content for review.

== Deployment scope ==

Git compares supported UTF-8 files in the active theme and top-level must-use PHP files already tracked under wp-content. Supported extensions include PHP, CSS, JavaScript, HTML, Twig, JSON, SCSS and text. Custom paths can be added using the sitebridge_code_files filter for trusted managed files. Review binary assets, new files, deletions, symlinks, executable files, unrelated repository files and custom build systems separately. Limits include 4 MiB per file and 6 MiB per staging commit. A deployment branch containing unsupported tracked WordPress files can require separate review. Inspect all changes for confidential data before approving, especially in public repositories.

Changes filters supported post fields. Preview up to 20 items with up to 10 MiB of new media per release. Confirm the destination Inbox and compare all content, embeds, scripts, identifiers and links before approval. New pages and posts are drafts. Match existing items by type and slug. Transfers include title, body, excerpt, featured image and supported Elementor fields. Products and templates must exist on the receiver. SiteBridge does not copy orders, customers, payments, stock, arbitrary settings, custom tables, every builder field or complete databases. Menus, shortcodes, template references and other IDs may need manual reconciliation. Settings and schema checks are advisory. Complete native database migrations and plugin updates separately. Signed offline files are not encrypted. Protect and delete them after use.

== Recovery ==

History on the sending site can restore the previous Git tree for the latest SiteBridge release if no newer commit intervened. It creates a new commit on the same branch and triggers your workflow. History on a receiving site keeps five content snapshots. Restore newest first. Uploads are retained. Caught write or health failures trigger an attempted content restore. Check Diagnostics and History if an update is interrupted.

A PHP plugin cannot run during a WordPress boot failure. Use an independent release receiver with rollback and a server watchdog. Keep a verified external backup of files, database and uploads. Avoid restoring an entire live database over newer orders. Network, database and server failures can still cause downtime.

== External services ==

GitHub is optional. Clicking Connect GitHub sends site and callback URLs, the requested permissions and a random state to GitHub. On approval SiteBridge exchanges the one-time registration code over HTTPS. It stores the app signing key encrypted using site-specific key material derived from WordPress salts. Keep salts separate from backups and restrict server access. Site administrators and code running on your server must be trusted. GitHub receives signed app requests, repository identifiers and API queries when you configure or open connected deployment screens. Approved staging releases send the reviewed code and commit metadata to GitHub. Production promotions use repository object IDs. GitHub permissions include repository contents read/write, metadata and Actions read. The plugin does not need Windows Credential Manager or a personal access token. Disconnect locally and delete or uninstall the app on GitHub to revoke access. Reconnect after moving the site or changing its salts.
GitHub Terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
GitHub Privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

Your chosen WordPress destination receives signed comparison requests containing configuration fingerprints, plugin and version details, content identifiers and field hashes. Approved transfers include selected records and media. These requests use your configured domain. Check its privacy policy before connecting. No central SiteBridge service is used. Deactivating the plugin retains configuration, recovery history and diagnostics. Disconnect integrations before uninstalling.

== Workflow setup ==

After GitHub authorization, open Setup to generate a workflow using the existing release branch. The optional review branch requires temporary Workflows write access. Grant it only during setup, approve the installation change and revoke it afterwards. Copying the preview into GitHub avoids granting this permission. Review existing CI triggers before creating any branch. Merging can deploy immediately. Use the separate SiteBridge recovery kit for this SSH workflow or configure your own pipeline. The Pull ZIP button downloads a snapshot from GitHub to your browser. It does not update your checkout.

== Changelog ==

= 4.1.0 =
* Added guided setup, workflow previews and review branches, snapshot downloads and a release dashboard.

= 4.0.0 =
* Added site-specific private GitHub App registration, release previews, staging promotion and code rollback.
* Kept GitHub authorization independent of the operating system and hosting account.
