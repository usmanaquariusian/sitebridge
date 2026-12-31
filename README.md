# SiteBridge Deployment Manager

Move a WordPress site to staging, review changes and approve selected releases. A trusted administrator can send a landing page without copying the store database. A developer can review theme changes through a private GitHub repository.

**6.0.0 development build** · Single-site WordPress · PHP 8.1+ · Use isolated sites with independent backups. [Test results and open directory findings](docs/testing-6.0.0.md) · [Detailed workflow and recovery](sitebridgeworkflow.md) · [Release history](sitebridge.md)

![SiteBridge Home with first-run setup and the deployment path](docs/screenshots/overview.png)

## Monitor sites or try a preview

Open **Advanced → Sites** to see recovery alerts, pending work and available content rollback points. Each administrator sees only the remote sites assigned to their account. [Set up monitoring, WP-CLI and CI checks](sitebridgeworkflow.md#developer-tools).

![Advanced Sites local overview and remote connection instructions](docs/screenshots/sites.png)

From a trusted checkout with Docker Compose and Python 3.10+, run `python tools/preview.py --minutes 30` to try SiteBridge on a fresh local WordPress installation. Keep the terminal open until cleanup. The preview starts with sample content.

## Before deploying to production

Upgrade paired sites together. Check **Advanced → Security and audit**. Production writes and production Git promotions require HTTPS and a fresh authenticator code from [WordPress Two-Factor](https://wordpress.org/plugins/two-factor/). Install a compatible provider version on each approving host and enable Authenticator App in your WordPress profile. Test recovery access before going live.

Hosts can restrict deployment permissions, appoint a review team and set audit retention. [Configure production security and recovery](sitebridgeworkflow.md#590-security-and-collaboration).

<details>
<summary>View the permissions and audit screen on a test site</summary>

![Deployment permissions and local activity history](docs/screenshots/security.png)

</details>

## Set up code delivery

1. In **Settings → GitHub**, pick manual pulls or Advanced delivery for a website repository. For manual branch changes choose **Preview branches** and check the commit IDs before saving.
2. For Advanced, follow **Settings → CI/CD**. Review the generated workflow in GitHub. After the external receiver and staging environment are ready, set the staging environment variable `SITEBRIDGE_AUTO_STAGING` to `true`. This gate applies to newly generated staging workflows.
3. Open **Changes → GitHub** to review the branch and tracked files. A designated second administrator can review code requests in **Notifications**. Production promotion requires the tested staging version and explicit confirmation.

[Configure signed GitHub events, optional reviewer approval and alerts](sitebridgeworkflow.md#580-github-automation).

## Review changes on both sites

After the first approved transfer, open **Changes → Content** to see which fields changed on each site. Select the record and choose **Preview changes**. In the receiving **Inbox**, inspect the current and incoming values. A destination edit needs an explicit choice before SiteBridge can replace the record. To keep both edits, discard the batch, reconcile the page and preview again. [Read the conflict and rollback guide](sitebridgeworkflow.md#570-content-conflicts).

### What can I send?

- **Changes → Content** supports existing block navigation menus, synced patterns, linked media, Elementor Template widgets and [opt-in ACF fields](sitebridgeworkflow.md#linked-records-and-media). Create matching linked records on the destination first.
- **Changes → Database** sends one selected [display setting or Text widget](sitebridgeworkflow.md#display-changes) for approval. The receiver can undo its latest display change independently of content rollback.
- Use **Import site** only for deliberate whole-site replacement on isolated sites. It can replace orders, users and payment records.

## Choose an edition

| ZIP | Use |
|---|---|
| `sitebridge-deployment-manager-6.0.0.zip` | Full edition with manual GitHub code delivery. Update it from a trusted build. |
| `sitebridge-deployment-manager-directory-6.0.0.zip` | WordPress.org review candidate. Includes Standard, backups and external Actions support. The manual GitHub file installer is omitted. This candidate has not been submitted. |
| `sitebridge-recovery-kit-6.0.0.zip` | Separate server tools for an administrator. Keep outside WordPress. |

Both plugin ZIPs use the same plugin folder. Install one edition. Before switching away from manual delivery, complete pending recoveries and review your restore point before disconnecting. Follow manual pull instructions below only with the full edition.

## Set up backups

1. Open **SiteBridge → Backups**. One-time encrypted exports still work without configuring a schedule.
2. Ask the host administrator to provision the [private folder and key](sitebridgeworkflow.md#560-backups). Save an offline copy of the key.
3. Name a point and click **Back up and verify**. Expand it to verify it again or download a portable copy. Each download has a separate key.
4. Choose daily or weekly backups and a retention count from 2 to 30. Enable the pre-deployment check separately on each receiver that should stop if a backup fails.
5. For a single recovery, preview a regular page or post ID, or an image path relative to uploads. Confirm the reviewed item. Keep an independent copy off the server.

The [separate recovery kit](recovery/README.txt) can verify and export a point without loading WordPress. Its optional rclone helper supports administrator-configured remotes such as Google Drive and Amazon S3. The plugin holds no cloud credentials.

## Preview your next deployment

1. Open **SiteBridge → Home** and check the address and direction under **Deployment path**. Expand **Connections** to manage a connection. Only direct connections are visible.
2. Read **Release preview**. If the destination is offline, refresh after reconnecting. Compare conflicting records in **All content** before proceeding.
3. Review the files and confirm a staging push, or send one eligible plugin version for approval. Check the receiving site, finish any native upgrades and refresh Home. **Preview content batch** selects up to 20 eligible changes for review. You can choose individual records in **Changes → Content**.
4. Open **Notifications** on the receiving site and inspect the changes before applying. Check **Deployment timeline** on that site. A commit confirms a branch update. A sent request still needs approval.
5. If a response is lost, inspect both sites before retrying. Use **Review rollback** when a matching record remains. Keep a separate host backup.

Home lists the deployment order. Check code first, then software and native database updates. Resolve blockers before previewing content. Select **Review rollback options** to see the scope of existing records on this site.

## Choose a workflow

| Goal | Start here | What moves |
|---|---|---|
| Create a staging copy | [Export and import](#make-a-staging-copy) | Encrypted website archive including users and orders |
| Edit a landing page | [Standard](#send-one-page) | Selected fields and supported media |
| Update a WordPress.org plugin | [Software](#update-a-plugin) | A version request that the receiver approves |
| Review code before deployment | [GitHub](#review-code-with-github) | Supported tracked theme and MU plugin files |
| Automate code delivery | [Advanced](#automate-code-delivery) | A reviewed workflow and external server receiver |
| Recover a release | [Rollback](#recover-a-release) | The available recovery point for that operation |

## Install and start

1. Use a single WordPress installation per environment with separate databases. The plugin declares WordPress 6.5 or later. See the test report for the versions actually exercised. Enable OpenSSL, Sodium, zlib and MySQLi. Plugin updates also require ZipArchive and direct file access. Use HTTPS outside localhost and stable WordPress salts.
2. Obtain the built **sitebridge-deployment-manager-6.0.0.zip** from a trusted build or [build it](#build-and-test). In **Plugins → Add Plugin → Upload Plugin**, install the ZIP and activate. Keep the separate recovery kit off the web root. Remove any duplicate MU edition before activation.
3. As a trusted administrator, select **Start SiteBridge setup** on Plugins or **SiteBridge → Setup guide**. Confirm the role of this installation. WordPress can report production on an unconfigured host. The guide never edits the host environment.
4. Choose **Standard** for a first content transfer. Choose **GitHub** for manual code review or **Advanced CI/CD** on an outgoing site with an external server operator. Select **Show my checklist**. Return to the guide after each step and use **Refresh checks**.

![Setup guide with Local, Staging and Production roles and three delivery methods](docs/screenshots/guide.png)

The guide recommends permissions and branches. It does not grant trust, create a repository or change a live site. Existing GitHub connections constrain the choices. A saved incoming trust identifies a previously approved sender. Test the outgoing connection on that sender before deploying.

<details><summary>Example staging checklist</summary>

![Staging tasks for backup, trust, GitHub and verification](docs/screenshots/checklist.png)

</details>

## Make a staging copy

Skip this section when both installations already match. Work during a quiet period and back up the destination independently.

1. On the source open **Export site**. Store the 64-character key separately in a password manager, confirm it is saved, and download the encrypted `.sbc` archive. Keep the tab open until the browser finishes. Test a restore before relying on the copy.
2. Prepare a private destination with the same WordPress and SiteBridge versions and table prefix. Set the actual host environment to staging, local or development. Disable external object cache and isolate scheduled jobs, email, payments and webhooks. Allow HTTPS loopback checks. Ensure enough disk space and database permissions.
3. Open **Import site**. Choose fresh for a clean installation with only SiteBridge active. For an occupied test site, choose **Replace existing website**, verify isolation, type the exact destination URL and `REPLACE`. This replaces users, records and files. Never do this over a working store.
4. Select the archive, enter its key and confirm. Stay on the page. Sign in with the source administrator after the switch. Check URLs, media, permalinks, plugins, forms and checkout with sandbox payment methods. Review credentials copied inside third-party settings before reconnecting integrations.

![Encrypted export and example recovery key placeholder](docs/screenshots/export.png)
![Import method and archive selection](docs/screenshots/copy.png)

The archive includes prefixed database tables, plugins, themes, MU plugins, languages and uploads. WordPress core, server configuration, SiteBridge credentials and selected cache, hidden and backup files stay separate. Review custom database objects, symlinks and external media storage before migrating. A signed offline content file (`.sbd`) is a different format and is **not encrypted**.

## Pair two sites

1. On local open **Settings → Standard**, enter the staging home URL, for example `https://staging.example.com`, and click **Request connection**. Leave off `/wp-admin`.
2. Open **Notifications** on staging. Verify the sender address and compare the code with the local screen. Enter the code and approve within 30 minutes. Decline an unfamiliar request.
3. Refresh Home on local and inspect **Advanced → Environment**. For a later production release, repeat the process from staging to production. Configure the outgoing destination before authorizing an outgoing repository.

![Standard settings and destination URL](docs/screenshots/connections.png)

## Send one page

For example, edit a headline and featured image on a test landing page, save in WordPress or Elementor and open **Changes**.

1. Resolve required code and plugin version differences first. Check **Database** for version markers, selected settings and schema differences. Run each plugin’s native updater where necessary. Never edit its version marker to clear a warning.
2. Open **Content**, select the page and click **Preview changes**. Check the slug, fields, destination and media. A batch supports up to 20 items and 10 MiB of new media. **All content** includes unchanged records. **Sent** identifies versions awaiting review.
3. Send for approval. On the receiver open **Notifications**, compare the fields, confirm the destination and click **Back up and apply**. Check the page on desktop and mobile. New posts and pages arrive as drafts. Publish only after review.
4. Match existing pages by type and slug. Products and Elementor templates must already exist on the receiver. Check references, shortcodes and menu IDs. Standard skips orders, payments, stock, customer accounts and arbitrary database changes.

![Changes separates one plugin update from unchanged content](docs/screenshots/changes.png)

## Update a plugin

Update the plugin on local, then open **Changes → Software**. Confirm the old and new versions and select **Send update for approval** or **Push to staging**. A connected sender can commit the requested version to GitHub. This can start existing workflows. The receiving administrator still approves the installation.

![Sender reviewing a sample plugin release](docs/screenshots/plugins.png)

On staging, open **Notifications**, verify an independent backup, then choose **Pull and update**. The plugin must be active on both sites and WordPress.org must offer that exact update. A newer release or private package may require another review. Use vendor installers for premium plugins. Update SiteBridge itself separately. Check native migrations and repeat the comparison before sending content.

![Receiver approving a sample update](docs/screenshots/inbox.png)

## Review code with GitHub

Use a private repository for the **website**. Put supported tracked files under `wp-content`. Prepare two protected branches from the matching installed files. Avoid committing configuration, secrets, exports and customer data. Choose a single delivery method per destination. Disable competing automatic deployment workflows before using manual pulls.

| Install | GitHub access | Example branch flow |
|---|---|---|
| Local | Read/write | Push to `staging` |
| Staging | Read/write | Pull `staging`, test, promote to `main` |
| Production | Read only | Pull the approved `main` release |

1. Under **Settings → GitHub**, create a separate private app per site. On GitHub install on **Only select repositories** and select just the website repository. Confirm the role and both branch names on return. Branches must already exist. Connect receivers before changing files.
2. Edit a tracked stylesheet locally. Open **Changes → GitHub** and inspect the diff before pushing. Staging checks the branch on refresh. Review the incoming commit and pull on staging. Resolve any unexpected edits separately.
3. Test staging and confirm the reviewed commit still matches. Approve promotion from staging, then review and confirm the production pull on live. Type `production` when prompted. The production app cannot push.
4. Verify the deployed site. Git pulls cover supported tracked text files in the active theme and top-level MU PHP files. New paths, deletions and binary assets need separate review. Limits are 4 MiB per file and 6 MiB per staging commit. Send content separately through Standard.

![GitHub registration for the selected role](docs/screenshots/gitsettings.png)

## Automate code delivery

Select **Advanced CI/CD** on the sender. Under **Settings → GitHub** choose the outgoing route and enter the actual branch and workflow names. Review the workflow proposal in **Settings → CI/CD**. A server administrator must configure the restricted deployment account, backup directory, file allowlist, HTTPS health check, watchdog and GitHub environment secrets. Follow the [receiver instructions](recovery/README.txt) and [full workflow](sitebridgeworkflow.md) before enabling pushes. Verify the Actions result and the deployed page. A successful Git push alone does not prove the receiver deployed it.

## Recover a release

![Rollback guidance on a new installation](docs/screenshots/history.png)

Open **Rollback** on the installation that performed the change. Stop new writes and check for later edits first.

| Operation | Recovery |
|---|---|
| Content | Restore the latest snapshot first. Up to five are kept. Uploaded files remain. |
| Plugin update | Restore the previous files while the temporary recovery point is available. Database migrations may require a separate compatible backup. |
| Manual code pull | Restore previous files locally. Revert the branch separately, or the release can appear again. |
| Git push | A reversal commit can trigger Actions. Verify that the branch has no intervening changes. |
| Existing-site replacement | If a recovery point is available, verify the address and type `ROLL BACK`. Later changes will be lost. |

If WordPress cannot start, use the host backup or a previously configured independent receiver. A dashboard button cannot run while WordPress is down. Preserve newer live orders before database recovery.

## Troubleshooting and privacy

- **No content changes after a plugin update** — check Software. A dash means comparison is unavailable. Check trust and HTTPS from the sender.
- **Git updated but notification failed** — verify the existing branch record and retry the same version. An identical record is reused. Reissue expired software requests after 24 hours.
- **Failed health check** — inspect HTTPS, redirects, firewall rules, PHP logs and loopback access. Use **Advanced → Diagnostics** for temporary logging. Resolve a pending recovery before trying again.
- **Changing hosts or uninstalling** — disconnect integrations first, revoke the GitHub App on GitHub and protect retained backups. Deactivation retains settings, history and diagnostics. See [data shared with GitHub and paired sites](plugin/readme.txt).

Screenshots use a disposable WordPress installation, example domains and simulated plugin releases. The recovery key is a placeholder. No customer data is shown.


## Build and test

Use Python 3.10+ and PHP CLI 8.1+ with PHP available on PATH or set PHP_BIN to the executable. Run `python build.py` in this directory. Upload one plugin ZIP from dist. The automated tests unpack both editions and exercise migrations on disposable MySQL and MariaDB servers. See [test instructions](tests/README.md).

The build checks release metadata, source lists, PHP and Python syntax, example JSON and ZIP integrity. GitHub Actions runs the same checks on main, feature branches, pull requests and future version tags. It stores build artifacts for review. It has no site credentials or deployment job.

Use a clean WordPress test environment or an isolated loader with the existing MU edition disabled. Never activate both copies. Test the site-specific edition separately after reviewing the common-code changes. Keep the private updater in the site project.

## Contribute

Fork the plugin repository, branch from main and follow [CONTRIBUTING.md](CONTRIBUTING.md). See the [security policy](SECURITY.md) for private reporting. This project uses [GPL-2.0-or-later](LICENSE). Keep real website repositories and backups private.

## Release process

1. Branch from main, update the standalone sources and both documents as appropriate. Review new dependencies and paths.
2. Update the loader version, manager VER constant and readme stable tag together. Add release notes and record actual testing in sitebridge.md.
3. Build and test the ZIP. Verify the receiver on disposable infrastructure when it changes. Review the pull request and merge after checks pass.
4. Tag the tested commit with an annotated vMAJOR.MINOR.PATCH tag and push that tag. Preserve published tags. Test package installation separately from website code deployment.

Historical v1.0.0 through v4.1.0 tags point to imported source snapshots. The build script and CI were added after these tags. See [release history](sitebridge.md) for provenance. No publication to WordPress.org or automatic rollout occurs here.
