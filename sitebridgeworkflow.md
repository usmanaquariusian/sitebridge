# SiteBridge workflow and recovery guide

**6.0.0**. Open **SiteBridge** below Settings. See [sitebridge.md](sitebridge.md) for evidence and limitations.

## Developer tools

### Monitor independent WordPress sites

Open **Advanced → Sites**. The local card works immediately. Each refresh checks up to six remote sites visible to the signed-in administrator. The dashboard reports the SiteBridge version, environment, recovery flags, reservation, pending inbox and availability of a content rollback point. It cannot prove that a homepage works. Sign in to the selected site to change it.

1. On a trusted machine, generate a fresh random 32-byte value for each destination. For example, run `openssl rand -hex 32` privately. Keep the 64 lowercase hex characters in a secret manager. Compute the SHA-256 hex digest of those **characters**, without a newline, using `php -r 'echo hash("sha256", trim(fgets(STDIN))), PHP_EOL;'` with the key on standard input.
2. On the monitored site, inject the digest as the environment variable `SB_STATUS_HASH`. Put the following line in its wp-config.php before WordPress boots. Remove the definition to revoke access. Replace the digest and the client secret together to rotate.

```php
define('SITEBRIDGE_STATUS_HASH', getenv('SB_STATUS_HASH'));
```

3. On the dashboard host, inject the original key as `SB_STORE_KEY`. Configure trusted HTTPS WordPress home URLs without a trailing slash, query or port. Use the actual dashboard administrator IDs as integers. Keep secrets and site configuration out of Git, exports, HTTP debug logs and build output.

```php
define('SITEBRIDGE_SITES', [
    'Store staging' => [
        'url' => 'https://staging.example.org',
        'key' => getenv('SB_STORE_KEY'),
        'users' => [42],
    ],
]);
```

4. If using SITEBRIDGE_ACCESS, grant the `monitor` group for the current environment. Each remote card also requires a matching users entry. A remote host needs HTTPS detected inside WordPress, public DNS reachability and pretty REST URLs. No redirects are followed. Each request has a three-second timeout. A denied or malformed reply shows Unavailable.

### Status checks from CI

POST an empty body to `/wp-json/sitebridge/v1/status` over HTTPS with the key in `X-SiteBridge-Status`. Exclude this route from caching and header logging. The key grants read-only status access. One active key per monitored installation means all clients with that key share its rotation schedule. A successful response looks like this.

```json
{"version":"6.0.0","environment":"staging","attention":false,"reserved":false,"pending":false,"rollback":true}
```

Copy [tools/status.py](tools/status.py) into the trusted website repository. Merge [GitLab CI](tools/gitlab-ci.yml) into .gitlab-ci.yml or the [Bitbucket example](tools/bitbucket-pipelines.yml) into bitbucket-pipelines.yml. Set SB_URL, SB_ENV (staging or production) and secured SB_STATUS_KEY in the runner. Restrict secrets to trusted protected branches and deployment environments. Never expose secrets to pull request code. GitLab checks protected pushes. In Bitbucket, restrict the staging deployment to trusted branches before running the custom sitebridge-status pipeline.

The check fails on a wrong environment, redirect, authentication failure, pending work, reservation or recovery alert. A passing result provides no deployment lock. These examples support status checks only. Repository authorization, push, pull and promotion remain GitHub features.

### WP-CLI

Run from the WordPress root as a trusted operator. Select an administrator allowed by monitor and the relevant operation policy. Replace the example URL and user. Use the exact home URL without a trailing slash.

```sh
wp sitebridge status --user=42
wp sitebridge backup --user=42 --confirm=https://staging.example.org
wp sitebridge apply --user=42 --confirm=https://staging.example.org --id=REVIEWED_APPLY_ID
wp sitebridge rollback --user=42 --confirm=https://staging.example.org --id=REVIEWED_ROLLBACK_ID
```

Configure private backup storage first. Review Notifications and compare the pending content in WordPress. Copy the current apply_id from status. For rollback, inspect the latest content point under Rollback and copy rollback_id from a fresh status query. Stop and review again if either ID changes. WP-CLI uses the normal deployment lock, access policy, recovery and audit. Resolve conflicts, display settings and environment review in WordPress. Production content writes require the browser confirmation flow. For an unavailable WordPress host use the independent recovery kit.

### Temporary preview

On a trusted development computer with Docker Compose and Python 3.10+, run `python tools/preview.py --minutes 30` from a reviewed checkout. It downloads official container images, creates a fresh single-site database and mounts the plugin source read-only. The URL and temporary administrator credentials appear in your terminal. Use a private terminal and synthetic content. Local processes and Docker administrators can access the preview. Images use moving tags.

Choose an available loopback port with --port. The default is 18761. The foreground process removes its generated Compose project and volumes after 1–120 minutes or Ctrl+C. Keep it running. A crash, forced termination or Docker outage can interrupt cleanup. Inspect the printed project name with Docker Desktop and remove only that preview's resources after verifying ownership. Use --smoke for an installation, WP-CLI and homepage check followed by immediate cleanup. Hosted clones and WordPress Multisite remain outside this workflow.

## 5.9.0 security and collaboration

### Upgrade and production confirmation

Update both ends of a Standard connection before publishing Git changes. Confirm WP_ENVIRONMENT_TYPE on every host. WordPress defaults to production when the environment is unspecified. Changing the setup guide role does not change the host environment. Use HTTPS on the approving site. Install a compatible version of [WordPress Two-Factor](https://wordpress.org/plugins/two-factor/), enable Authenticator App in your profile, and keep an independent host recovery path. SiteBridge uses the enabled provider for verification and does not enroll the user or store the authenticator secret.

Enter a fresh six-digit code on each production content apply, display change, software install, manual pull, selective restore, recovery, unlock or rollback. A push to the production branch and publication of a production plugin pin require confirmation on the sending site. A code already used for login will fail. Five failed confirmations within ten minutes temporarily block further attempts for that account. Ensure that another qualified administrator can recover the site in an emergency. GitHub, external receivers and direct server operations need their own controls.

### Permissions and review teams

SiteBridge narrows existing administrative privileges. It cannot grant a subscriber permission to deploy. These optional constants belong in host configuration before WordPress starts. Example IDs are placeholders. Replace them with administrator IDs on that installation. Verify policies on disposable sites first.

```php
define('SITEBRIDGE_ACCESS', [
    '*' => ['*' => ['administrator']],
    'production' => [
        'request' => [11, 12, 13],
        'code' => [12, 13],
        'content' => [12, 13],
        'software' => [12, 13],
        'restore' => [12, 13],
        'audit' => [13],
        'settings' => [13],
    ],
]);
define('SITEBRIDGE_REVIEWERS', [12, 13]);
define('SITEBRIDGE_AUDIT_DAYS', 30);
```

An environment selects its own policy or falls back to the wildcard. Within it, an operation group selects its own list or the wildcard list. Omitted groups without a wildcard are denied. Use integer IDs or role slugs. The supported groups are content, software, request, code, restore, export, backup, import, audit and settings. The example denies production backup, export and import through the dashboard. Scheduled jobs retain their existing host configuration. Git pushes, code requests, software pins and Git reversals use their configured destination environment. Other operations use the local environment, with additional protection for manual production receivers.

For code pushes the reviewer list supersedes SITEBRIDGE_REVIEWER_ID. A separate eligible administrator must approve the exact preview within an hour. A requester on the team cannot approve their own request. The reviewer needs code permissions, the requester needs request permissions and both must retain their underlying administrator capabilities. This is a one-of-team decision. External repository branch protections remain essential.

### Audit and reservations

Open **Advanced → Security and audit** to see access and, with audit permission, the latest 500 local operation entries. Entries include UTC time, a site-specific pseudonym, environment, action and result. The default window is 30 days. Configure 1–365 days. Expired entries are filtered on read and pruned on writes or by WP-Cron. Clearing entries leaves a clearance record. This local log can be changed by a database administrator and does not cover direct server actions. Diagnostics and GitHub history are separate.

Paired Git publication reserves the receiving site through a signed Standard request while updating the Git reference. Only the matching reservation can release it normally. The local database lock protects active work. An interrupted action or abandoned reservation appears under **Rollback**. Check both sites and GitHub before clearing the marker. An abandoned remote reservation requires a three-minute wait. Clearing does not apply or reverse files. Inspect separate recovery journals before retrying. These locks cover SiteBridge operations and the reference update. Keep GitHub Actions concurrency and the external receiver lock for later asynchronous deployment. They do not freeze WordPress editors, transactions or direct server writes.

### Credential screening

SiteBridge excludes additional private file names during site copy and checks likely credentials in managed Git files, selected content, display text and supported text files during direct portable export. Move secrets outside the site tree and rotate exposed values before retrying. Checks use patterns and can miss credentials or flag examples. Recovery snapshots and downloads of existing points can still contain sensitive values. Databases, binary files, user metadata, two-factor settings and archives must be kept private.

## 5.8.0 GitHub automation

### Select one delivery path

Use a private website repository and separate staging and live branches. For manual delivery, open Settings → GitHub → Switch manual branches. Choose existing branches and preview. Check the displayed commit IDs and file differences. The preview expires after ten minutes. A receiving branch must match the site's verified baseline. Undoing an older pull restores its previous mapping. Switching changes the local mapping only.

Advanced uses Settings → GitHub → Change branches or workflow. Check that the selected active workflow actually listens on the chosen branch. Pair both sites on this version before using Advanced with a Standard destination. SiteBridge checks the paired receiver for manual delivery. Manual mode blocks standard release workflow names such as staging.yml and production.yaml on the respective managed branches. Inspect other workflow names, external services and unpaired destinations yourself. Never run two delivery systems against the same files.

### Enable staging on push

1. Configure the external receiver and independent recovery first. Protect the GitHub environment, branch, workflows and deployment secrets. Require production approval in GitHub and restrict the production environment to its intended branch.
2. Preview under Settings → CI/CD. Verify every path, environment name, receiver address and health check. A reviewed setup branch requires temporary Contents and Workflows write access from the app installation. The plugin checks the requested token permissions before writing. You can copy the YAML manually. Remove additional workflow access after setup.
3. Merge the reviewed file through GitHub. The new staging workflow stops before checkout if the variable `SITEBRIDGE_AUTO_STAGING` is absent or differs from `true`. Define it in the staging environment only, with no inherited repository or organization setting. Existing workflows retain their existing triggers. Disable automation in GitHub before changing delivery method.
4. Push a small reviewed change. Check the actual workflow run and site. GitHub settings and credentials stay on the appropriate host. SiteBridge never installs an SSH receiver via a webhook.
5. When promoting, inspect the staging commit and type `production`. Advanced checks for a successful push workflow on that exact staging head. Manual promotion checks the verified pulled staging head. Both compare the proposed production wp-content paths and Git blob IDs against staging. The production commit preserves production-specific files outside wp-content and has its own commit ID. The generated workflow archives its fixed file list. Re-review both file lists whenever tracked paths change.

### Require a second code reviewer

On the sending site, the host may define `SITEBRIDGE_REVIEWER_ID` as the numeric ID of a separate administrator with installation and update permissions. An administrator opens Changes → GitHub and requests approval. Only the designated administrator can approve that exact preview, within one hour. Review in Notifications, then open the live preview and confirm. A stale preview must be cancelled and requested again. Either participant can cancel. This covers SiteBridge code pushes. Plugin version requests, rollback, direct GitHub writes and content approvals keep their separate controls. Enforce organization policy independently in GitHub.

### Optional events and notifications

- On a reachable HTTPS site configure a unique random `SITEBRIDGE_WEBHOOK_SECRET` with at least 32 characters in host configuration. Use a separate secret for each site. In the repository webhook settings, enter the URL shown under Settings → GitHub, select JSON, turn on TLS verification and subscribe to push and workflow run events. Follow [GitHub delivery validation](https://docs.github.com/en/webhooks/using-webhooks/validating-webhook-deliveries). Do not expose a private development site to receive events.
- Notifications lists signed branch pushes and completed matching Advanced push runs. The endpoint accepts up to 2 MiB. It stores the latest 100 event summaries, including delivery and body fingerprints for duplicate checks. It discards the raw request. Redeliver a busy response from GitHub. A duplicate outside this window can reappear. Always refresh the actual branch before acting.
- Optional alerts use WP-Cron. Email goes to the designated reviewer or the administrator who enabled it. To enable Slack, configure `SITEBRIDGE_SLACK_WEBHOOK` with a dedicated incoming webhook on the host. Treat it as a password. Select channels under Settings → GitHub. Messages include environment, operation and result, sometimes a short commit ID. Alerts are best effort. No messages are sent by default. Clear the checkboxes to disable them. Rotate exposed secrets at the provider.

## 5.7.0 content conflicts

Upgrade both endpoints and discard old previews before starting. Under Changes, select a record and preview its differing fields. The first transfer has no shared reference point. Compare incoming and current values in the destination Inbox. Only a successful apply establishes the comparison point. Submitting or discarding a transfer leaves it unchanged.

After that, SiteBridge compares seven standard groups and an optional ACF group on each side against their last applied versions. Fingerprints are scoped to the source pairing, destination, content type and slug. The receiver stores these hashes and its local record ID in a non-autoloaded option per applied record. Changed destination fields that differ from incoming values require a separate confirmation for each affected record, including a deleted or replaced destination page. Expand the record to review. To keep destination edits, discard the batch, reconcile the source manually and preview again. Choosing incoming applies the supported record as a whole, even if different fields were edited on each site. Rollback restores the prior comparison point.

This is a source-driven comparison. It cannot discover destination-only records or propagate source deletions. Changing a slug starts a separate comparison. Full site Import replaces the database, including users and store transactions. Keep it separate from routine content transfers.

### Linked records and media

Use **Changes → Content** for existing block navigation menus and synced patterns. Match by type and unique slug. First create matching records on the receiver. Publish linked pages first. WordPress navigation links to posts and pages use destination permalinks. Core block and navigation references use destination IDs. Image, video, audio, file, cover and media-text blocks use the media map. Elementor Template widgets map their static template ID. Check dynamic tags, galleries, custom links, taxonomies, third-party blocks and shortcodes manually. Classic menus and placement in theme locations remain local.

ACF is off by default. A developer can explicitly select public field keys using the same trusted code on each site. For example, replace the example key with your actual ACF key in a site plugin.

```php
add_filter('sitebridge_acf_fields', static function ($keys, $id) {
    return get_post_type($id) === 'page' ? ['field_example'] : [];
}, 10, 2);
```

Save the fields on both existing records. Both sides must have matching field keys, names and types. Text, textarea, URL, image and file values are supported on pages and posts. File references must satisfy the existing media restrictions. Exclude personal data, secrets and internal fields. Approved values appear in signed transfers, snapshots and the local Inbox. Nested arrays and ordinary PHP serialized string values can carry portable URLs. Verify embedded scripts, opaque encodings and custom serialization separately.

### Display changes

1. Open **Changes → Database** with Standard connected. Expand one value and review the destination. Send the posts-per-page count, date or time format, or the title and supported HTML of one existing Text widget.
2. Review **Notifications** on the receiving site. Compare current and incoming values before approval. Text widgets match by instance number. Placement, formatting flags and other widgets stay local. Discard if the slots serve different purposes.
3. Applying checks the environment, optional backup policy and homepage. A failed health check attempts to restore the previous value. **Rollback → Latest display change** keeps one previous value independently of content history. Newer edits stop restoration. An interrupted write can be reviewed in Rollback.

## 5.6.0 backups

**Host setup.** Use a new dedicated folder per installation outside every served directory, application checkout, WordPress tree and content root. Grant only the PHP service account access. Use mode 0700 on Unix and a private ACL on Windows. Confirm the host does not expose the folder through another site or alias. Plan room for the database, file blocks, temporary downloads and an extra point during rotation.

Generate 32 random bytes as lowercase hex, for example with `openssl rand -hex 32`. Keep a separate offline copy. Set the two values through the host environment for PHP and cron. In wp-config.php before WordPress starts, reference them without committing a secret.

```php
define('SITEBRIDGE_BACKUP_DIR', getenv('SITEBRIDGE_BACKUP_DIR'));
define('SITEBRIDGE_BACKUP_KEY', getenv('SITEBRIDGE_BACKUP_KEY'));
```

Use a canonical absolute path. Changing the site URL, path or key breaks the stored binding. Keep the original configuration for recovery. Do not reset it to work around a failure. A lost key makes the points unusable. A server compromise could expose both files and the active key. Keep separate host backups.

**Create and verify.** Open Backups and give a point a short name without customer details. Each run exports a fresh database and reads all eligible files using the same exclusions and size limits as Export site. Keep writes quiet. A scan is not a transactional snapshot across database and files. Budget for a full read and verification, especially on shared hosting.

Each private directory has an encrypted index and independently encrypted file blocks up to 1 MiB. Matching data can share physical storage via hard links. If links are unavailable, the plugin writes new blocks. Each point contains all of its directory entries and survives removal of older points. Never edit blocks in place. Physical damage to a shared block can affect more than one point. Choose **Write all file blocks again** to make a new baseline from a healthy site. Verification checks the authenticated index, each referenced block, lengths, tables and record counts. It cannot establish application compatibility or a successful future restore.

**Schedule and retention.** Scheduling defaults to off. The first job is due in five minutes and subsequent runs use WordPress daily or weekly events. Low traffic can delay WP-Cron. Configure the host scheduler when needed. Deactivation unschedules the event and retains settings and archives. The newest verified point is published before pruning. Retention includes named, automatic and recovery points. A cleanup warning requires a storage review. Interrupted processes can leave incomplete directories. Check for active jobs before manual cleanup. A missing ready marker excludes a point from offsite transfer.

**Deployment checks.** On each receiving site, enable the option to require a local point before applying content, a manual GitHub pull or a supported plugin installation. The same deployment lock serializes these backups with transfers. An unsuccessful required backup prevents that write. Sending, external workflows, full-site imports, manual administrator changes and rollback use their existing safeguards. They are outside this setting. Always keep a separate host recovery plan for those operations.

**Selective recovery.** Expand a point and choose the ID of an existing unlocked regular post or page with the same slug, or an existing JPEG, PNG or WebP path such as `2026/01/photo.jpg` under uploads. Preview expires after ten minutes and is bound to the administrator, point, selected item and reviewed state. Confirming creates a safety point first. The restore checks for newer edits. Only title, excerpt and body are written for text. Elementor layouts, orders, customer data, settings and other metadata remain separate. Only the chosen image bytes change. The archived image must be at most 8 MiB and match the current format. Review thumbnails and caches separately. Test on staging first.

**Complete recovery.** Use the point's download key for its portable .sbc file. Import on another isolated URL with matching WordPress version and database prefix. If WordPress cannot start, see the [offline recovery instructions](recovery/README.txt). The folder is sufficient for the kit even if the original options table is unavailable. Replacing a database can remove the dashboard catalog, settings and schedule. Record the point ID and location externally.

## 5.5.0 deployment experience

Home displays the role from the configured repository, saved guide or a local or staging environment hint. If no role can be inferred, choose one in Setup guide. Roles label the expected route. Always verify the actual URLs. Incoming trust proves prior approval only. A successful outgoing inventory check stores the UTC time for this source and destination in a transient for up to 30 days. A missing timestamp means unknown. A third site beyond the paired destination cannot be checked here.

### Choose the next action

1. Resolve any interrupted recovery or pending approval. Review drift, missing paths and local edits. The code count compares managed site files and the GitHub branch separately and displays the larger count. It is not a sum. Untracked files are excluded.
2. For a clean outgoing staging comparison, confirm the listed tracked files and use **Push to staging**. The server checks the preview again. Use **Changes → GitHub** for production promotion. Verify external Actions separately or review and pull on the receiver.
3. Home offers the same approval form as Software for one eligible update. Multiple differences need individual review. A request carries a version and optional GitHub pin. The receiving administrator must approve the exact WordPress.org package. Vendor packages require their own installer.
4. Run native database upgrades on the appropriate site. Compare version markers, schema and supported settings. SiteBridge does not apply arbitrary database patches. Independent backup status is unverified.
5. **Preview content batch** preselects up to 20 eligible changed records. This only builds a preview. Confirm the destination and media total before sending. Review incoming content in **Notifications**. A blocked lookup, a newer pending revision or a different destination with an unchanged sender pauses the batch shortcut. These checks cannot detect every simultaneous edit. Use individual comparison and review both copies.

### Track changes and recover

The progress and streamed download forms use the admin-post.php URL declared on the form. The hidden WordPress action field selects the handler. The normal admin POST still works without JavaScript. With JavaScript, supported forms submit once and poll a nonce-protected administrator endpoint for their own phase. Very fast runs may finish between polls. If a host cannot serve concurrent requests, check the timeline after completion. A lost response never triggers an automatic retry.

Home lists the five latest operations on this installation. Advanced → Diagnostics lists up to 25. Expand an entry for a local ID, UTC phase times, elapsed seconds, available counts and a suggested next action. A run with no new event for five minutes shows unknown status. Inspect recovery journals and the receiver before retrying. The timeline stores fixed labels, timestamps, counts, random identifiers and hashes. It excludes raw exceptions, payloads and approval tickets. **Clear log and timeline** removes both histories and leaves recovery data intact.

A reversal link opens Rollback for review when the current record matches the operation. Existing permission and freshness checks still apply. File rollback cannot undo a native database migration. Manual Git reversal can trigger a workflow. The timeline covers incremental operations handled by this dashboard. Full-site replacement, offline archives, external deployments and actions on other sites have separate status.

## 5.4.0 editions, Home and Rollback

Install one ZIP per site. The full edition uses a disabled WordPress.org update URI to prevent automatic replacement by the directory package. Apply its updates manually using verified full ZIPs. The directory candidate excludes pull.php and disables manual pairing, code installation and file undo even if a previous file remains. It retains signed Standard transfers, encrypted site migration, WordPress.org software updates and external Actions delivery. Production receivers use Standard and the independently configured server receiver. All manual code pull instructions in this guide apply only to the full build.

Before changing editions, finish recovery in the full build. Review your backups, then disconnect manual delivery only when the pull undo record is no longer needed. If you switched with an interrupted pull, return to the trusted full edition to recover it. Do not delete stored state to bypass checks.

Follow Home from Code through Software, Database and Content. Unknown counts require a fresh comparison. Rollback summarizes records on this installation. These records can become stale. Existing checks on permissions, current files, database state and branch head still apply. Keep independent backups for downtime and native database upgrades.

## 5.3.2 privacy and pairing

Use single-site WordPress. On multisite the plugin displays an administrator warning and registers no deployment handlers. A pending request cannot be renewed by the same sender and key until declined or expired. Use the original code in Settings or wait 30 minutes. Verify the sender over a separate trusted channel.

Review Settings → Privacy. Clear old diagnostics after upgrading. Logging a new event removes legacy actor IDs from the retained log. Delete obsolete archives, releases and keys on each host according to your retention policy. Keep the application source repository separate from private website repositories.

## 5.3.1 transfer and recovery checks

Use matching versions for ongoing content transfers. Version 5.3.1 accepts earlier supported backups. Keep sufficient private temporary disk space for the archive, upload fragments and replacement files. Upload fragments are verified against the original file size and the signed-in session. If a fragment fails or your session expires, start the import again. Never replay a final restore without first checking the active site and its recovery status.

Manual code pulls and existing-site restores use a verified same-directory file swap. Hosting must allow direct file operations and atomic replacement. Pause concurrent writes. If a file has changed, review it and take another backup before proceeding. Older WordPress versions may return no deletion status, so the receiver verifies removal before declaring rollback complete. See the [verification notes](docs/testing-5.3.1.md).

## Guided setup

Use SiteBridge → Setup guide. Confirm Local, Staging or Production, then select Standard, GitHub manual delivery or Advanced CI/CD on the sender. Refresh the checklist after approval. Local verifies outgoing trust, whereas a receiver shows saved incoming trust. This is separate from checking that a workflow ran. The guide stores preferences per site and leaves WordPress environment, existing credentials and restore protections alone. A site copy excludes those preferences. Revisit the guide after import. For screenshots see [the walkthrough](README.md).

## Retrying a 5.2.0 software push

Upgrade the sender to 5.2.1 if a plugin push reported an invalid or reserved source URL. Review the same version under Changes → Software and push again. An identical branch record is reused. Confirm the request in Notifications before updating. Match SiteBridge versions on both sites before transferring content.

## Start here

Home shows the configured connection types. Standard verifies the outgoing site with a signed scan. Incoming status means a source was approved. GitHub and CI/CD cards reflect saved authorization and delivery configuration. Check Actions for the actual deployment result. Home and Changes refresh comparisons. Notification counts cover requests and releases. Counts do not represent every database row.

1. Export site downloads an encrypted backup. Import site restores a fresh or isolated existing destination. Rollback groups site copies, approved content, GitHub commits, pulled files and the last temporary plugin snapshot.
2. Settings → Standard accepts a destination URL. Open Notifications there and verify the sender’s address and ten-character code from the source Settings before approving. The address is self-reported. Reject unknown requests. Requests expire in 30 minutes. Existing trust remains intact. Disconnecting a destination locally does not revoke its trust. Revoke on the receiver as well.
3. Settings → GitHub authorizes an independent GitHub App on each site. Choose one private repository. Map staging and live to existing protected branches, normally staging and main. Existing installations keep previous branch names. Choose manual delivery on all sites to push local code, open Changes → GitHub on staging to review and pull, then promote the reviewed staging commit and pull on the live site. Pair while files match. Review repository access separately from Standard.
4. Settings → CI/CD shows the connected Actions workflow. A push can immediately run workflows. Do not also enable manual code pulls on the same receiving branch. Configure protection, server secrets and an independent receiver. Existing workflow files must listen on the chosen branches. See Advanced → Environment and Diagnostics to troubleshoot.
5. Changes → Software compares versions and activation. Both sites need 5.2 or newer and Standard trust. For active WordPress.org plugins, send a version for approval. A connected private GitHub sender writes a version record under .sitebridge/plugins/ and sends a signed notification. Manual receivers verify the current branch record. Receivers without a manual repository rely on the signed notification. If delivery fails after the commit, retry notification from the sender. Committing a version does not install the plugin. Open Notifications within 24 hours on the receiver. Check the origin, backup and version, then choose Pull and update. The receiver requires direct filesystem access, a private temp directory, ZipArchive and that exact update in its WordPress.org feed. No vendor packages, new plugins, downgrades or SiteBridge self-update. Refresh Changes → Database after installation and complete native plugin migrations before sending content.
6. Changes → Content lists local edits. All content lists eligible items, including synchronized records. Send up to 20 for approval under Notifications. Database is a read-only comparison of selected settings, table structures and native version markers. It cannot copy raw row edits or undo database migrations.
7. File rollback needs the unmodified current version and an intact private temporary ZIP. Only the latest successful plugin update is retained. Host cleanup or container recreation can remove it. Keep independent backups. A failed health check attempts automatic file recovery. A fatal error, outage, inaccessible administrator or irreversible database upgrade may require host-level recovery. Reverting a branch does not undo an applied plugin or database change. Decline corresponding pending requests on the receiver.

## Migration compatibility in 5.3.2

Single-site only. Use separate databases, identical WordPress core versions and matching table prefixes. The 5.3.2 receiver accepts 5.0.2, 5.1.0 through 5.1.5, 5.2.0, 5.2.1, 5.3.0 through 5.3.2 backups. Choose staging, development or local for the destination. Keep production protected.

Check HTTPS admin access outside localhost, administrator installation rights, PHP 8.1 or later with mysqli, OpenSSL, Sodium and zlib, private temporary storage, writable content paths, working loopback, and enough time and space for both copies. Use compatible SQL engines, collations and table definitions. Views, triggers, foreign keys, generated columns and unusual table definitions can block migration. The encoded record limit is 16 MiB. Supply separate plans for offloaded media, custom content outside exported roots, configuration, licenses, core and server rules. Test third-party plugins and serialized data on an isolated copy.

## Health checks in 5.1.4

Restore checks wait up to 45 seconds and retry once for up to 15 seconds on a transport timeout only. A redirect, error response, malformed page or failed TLS check still blocks the operation. Existing-site replacement tests the homepage with the first upload chunk, before the database import and again after switching tables. Preflight failures leave the site in place. After a switch, wait for the rollback result. Compare the reported UTC time to the server logs. Do not disable HTTPS verification or bypass authentication. Previous backups through 5.1.3 remain supported.

## Restore panel in 5.1.3

Choose the method before selecting a file. Changing methods reloads the form. Verify the destination under the highlighted method. Choose the encrypted file and enter its original key. Review each confirmation, type the destination exactly and enter REPLACE for an existing site. Earlier 5.1.2 backups remain compatible.

## Recovery checks in 5.1.2

The preflight loads the homepage before recording file hashes. Replacement reads and verifies the entire archive, including earlier 5.0.2, 5.1.0 and 5.1.1 backups. It leaves uploads/elementor/css/*.css and uploads/elementor/design-system-sync/design-system-sync.css to Elementor. Its cache is cleared after switching and on rollback. Media, screenshots, fonts and source files keep their conflict checks. Fresh installs retain the original file handling.

If recovery reports a changed file, review the relative path, pause edits or background activity and retry. A conflict during snapshot creation precedes installation and the database switch. Do not delete earlier recovery tables manually.

## Replace an existing staging site

1. Keep staging private and stop outside writes. Take and verify an independent database and filesystem backup. Allow enough storage for the encrypted upload, staged files, old database and recovery records. Configure WP_ENVIRONMENT_TYPE as staging on the actual test host. Disable external object caching, real payments, emails, scheduled jobs and webhooks. Never relabel a live site.
2. Install standalone 5.3.2 on the receiver. It accepts the original 5.0.2 .sbc format with its matching private key. WordPress version and database prefix must match. The source URL must differ. Existing paired sites are supported. Resolve pending deployments first.
3. Open Site copy and choose Replace existing website. Verify the target, enter REPLACE and the full URL, select the backup and key, confirm isolation and submit. Keep this tab open. Sign back in with the source administrator. This replaces users, posts, settings, orders and other prefixed tables. It does not merge newer data. URLs are rewritten and destination configuration is retained. The matching incoming trust is retained. Reauthorize outbound connections separately.
4. The plugin reads the archive into staged tables and private temporary storage. Incoming matching paths are replaced when different. Files absent from the archive stay on disk, so review stale plugins, uploads and MU files. Linked or conflicting read-only paths block replacement. It keeps the old tables outside the active prefix and a separate table of prior file bytes. Secure these as sensitive data.
5. Check site health, accounts, content, assets and environment-specific integrations. To reverse, isolate writes again, open Rollback, expand Roll back website, enter the exact address and ROLL BACK and confirm. It switches back to the old users and database. Later transactions stop being live. Later file conflicts and schema changes may require host intervention. Retained tables are not automatically purged.
6. On a caught failure the importer attempts to reverse the cutover. After a process kill, outage, interrupted file replacement or inaccessible admin, keep the site isolated and use the independent host snapshot. Review recovery data before another restore. PHP, proxy and database limits still apply. Re-enable services only after verifying staging credentials and side effects.

## A. First copy to staging

1. Use a trusted single-site source and a new, disposable installation with matching WordPress version, SiteBridge version and database prefix. Install the standalone ZIP on both. Do not duplicate a must-use installation. Back up independently. Stop edits, jobs and checkout writes while exporting. This is a streaming copy, not a point-in-time transaction across all storage engines.
2. On the **new host only**, set WP_ENVIRONMENT_TYPE to staging, development or local. For staging the WordPress configuration line is `define('WP_ENVIRONMENT_TYPE', 'staging');`. Never relabel production. Keep staging private, block real mail, outbound webhooks, payment calls and scheduled processing outside the plugin. Allow the site's own homepage health check. Use the default upload layout, a clean database, one initial administrator, no additional active plugins, no external object cache and no existing SiteBridge connections. Leave WordPress core and wp-config.php in place.
3. In **Export site**, save the generated 64-character recovery key in a password manager before downloading. Keep it separate from the file. Refreshing the page generates a different key. Download the encrypted backup and let it finish. Since 5.0.2 the response streams in 512 KiB chunks and includes the archive length. If a download is unexpectedly small or interrupted, discard it and create a new backup with its own key. Exclude admin-post.php from page buffering and proxy compression if streaming is blocked. SiteBridge uses Sodium secretstream with compressed, authenticated blocks. Do not rename another migration tool's archive to .sbc.
4. On the receiving site open **Import site**, select the file, supply the original key, enter the exact home URL, review the replacement warning and restore. Only import your own trusted archive. A person holding the key could craft executable code or database definitions. The archive includes users, orders, password hashes, customer data and potentially live vendor secrets. Restrict and delete copies when no longer needed.
5. With JavaScript enabled the browser sends 4 MiB fragments with an upload limit of at least 8 MiB and 512 KiB otherwise. The recovery key is submitted separately at the end. A failed upload restarts from the beginning. Temporary encrypted fragments are removed after import or by a scheduled cleanup after 24 hours. If cron is disabled, check the private temporary directory for abandoned files. Without JavaScript, normal PHP POST and upload limits apply.
6. SiteBridge validates the environment, builds shadow tables, streams files and remaps home, site and upload addresses, including ordinary serialized strings. Existing differing files cause a conflict. The cutover uses a multi-table rename, flushes cache and probes the homepage. On a caught failure it attempts to switch back and remove newly created files. A timeout, power loss, fatal error or storage failure may leave partial files and tables. Rebuild the disposable destination or use host recovery if interrupted. Keep ample disk space for temporary files, database copies and uploads. The export and final restore each run in one server request. Server and proxy timeouts still apply.
7. Sign in with the **source administrator**. Original tables remain under the reported random prefix ending in _o followed by a number. Review before cleaning up via the database administrator. Save permalinks, regenerate derived assets and check themes, media, settings, accounts and rewritten URLs. Rotate sensitive integration credentials. Confirm external services are safe before removing isolation. Reconnect each site's own identity.

**Scope.** Copies prefixed base tables and regular files in themes, plugins, MU plugins, uploads and languages. Excludes core, server configuration, the standalone plugin itself, its pairing/options, user sessions and application passwords, transient caches, cron schedule, hidden files, linked directories, selected backup/cache folders, upload executables and selected private file extensions. Review custom MU integrations, domain-specific code, custom upload paths, object storage, drop-ins and scheduled jobs separately. Imported archives are not anonymized. A quoted trigger enum label is supported as of 5.0.1. Views, database triggers, foreign keys, generated columns, unusual SQL definitions, some serialized objects, nonstandard paths, records over 16 MiB encoded and multisite are outside the supported baseline. No .wpress compatibility.

## B. Standard content

Use **Settings → Standard** to pair local with staging and optionally staging with production. Do this before configuring GitHub. The site copy does not carry over SiteBridge trust. Use **Advanced → Environment** to review differences. Approve content only after the code and dependencies match. Sections 5–8 below describe comparisons, supported fields, diagnostics and recovery.

## C. Manual GitHub delivery

1. Use a private repository for the **website**, separate from this plugin repository. Prepare protected staging and production branches at the same initial files as the two receiving installations. Include only managed, supported paths under wp-content. Restrict branch writers and require appropriate reviews. Do not run an automatic deployment workflow on these branches. Switching SiteBridge modes does not turn off existing Actions.
2. Open **GitHub** on each installation and register a separate app. On local and staging select **Connect local or staging**. For live choose **Connect production · read only**. Install each app on only this site repository. Select the matching site role under manual delivery. Receivers verify existing file hashes before pairing. Pair before modifying the source. A destination mismatch requires review, not an automatic overwrite.
3. Change tracked theme or MU code locally. Review paths in **GitHub**, inspect diffs, then **Push to Staging**. The branch advances and waits for a pull. Refresh staging Home or open GitHub to see the current commit and files. Detection is on page load, not a background webhook.
4. On staging, inspect the commit comparison and select **Pull to Staging**. A changed branch, locally edited files or a managed file addition/deletion blocks application. Each file must be writable through its parent folder. SiteBridge checks Git blob IDs, PHP syntax, file contents, prior state and homepage health. It records the previous bytes before replacing individual files. No local Git executable is required.
5. Test staging. For promotion, the incoming staging head must match the verified staging baseline and the managed files must still match. If the production branch is missing, create it at the approved initial live files first. Confirm promotion by typing production. The staging app places reviewed code on the production branch. On live inspect the comparison and type production again to **Pull to Production**. Treat branch permissions as a security boundary. Anyone who can write that branch can propose executable code. A pull does not prove who approved a commit.
6. If a pull health check fails, the plugin attempts to reverse the file writes. **Rollback → Restore previous files** restores one local pull if no newer edits conflict. The branch stays unchanged, so the same update may be offered again. Use the sender's code rollback to publish a reversal commit separately. Disconnecting removes the local restore point. Maintain an external backup and recovery channel in case WordPress cannot boot.
7. Content still travels through Standard. Submit and approve the local-to-staging batch and then the staging-to-production batch separately. Do not restore a new site copy over existing business records.

## D. Advanced automatic delivery

The following workflow-based instructions apply only to Advanced. For manual delivery use section C instead. The automatic receiver is an alternative to the pull action.

## 1. Choose the right action

| What changed | What to do | How to confirm |
| --- | --- | --- |
| Tracked theme CSS, PHP, JS or supported MU code | On the sender choose GitHub → Push to Staging | Check the exact commit in Actions, confirm the deploy job ran, then visit the destination. |
| Elementor layout, post, page or supported product text | Choose Changes → select records → preview → send. Open Inbox on the receiver and approve. | Inspect the receiving page and refresh the sender. Publish new drafts separately. |
| Both code and content | Deploy code first. Match dependencies and complete native database upgrades. Refresh, then send content. | Resolve blockers and investigate warnings before approval. |
| Vendor plugin version | Use the vendor installer. | Compare installed versions, activation, native DB markers and site health. |
| Settings, menu, new product, arbitrary custom field or schema | Plan a separate reviewed migration or use the owning plugin's controls. | Verify the actual setting or data at the destination. |
| Need a copy of GitHub files | Use Download ZIP. Sign in to GitHub if prompted. | Inspect the downloaded archive. Local files, Git refs and database remain unchanged. |
| Need to undo a release | Use Recovery on the code sender or the content receiver. See section 8. | Recheck the site and latest commit or content state. |

**A GitHub push does not synchronize the WordPress database.** Sending content places a proposal in the destination Inbox. Approval applies only selected supported fields. A successful code run does not approve content.

## 2. Understand the connections

```text
Local WordPress
  ├─ private GitHub App → staging branch → GitHub Actions → staging SSH receiver
  └─ signed HTTPS request → staging WordPress Inbox → administrator approval

Staging WordPress, when production is configured
  ├─ separate GitHub App → production branch → separate Actions environment → live receiver
  └─ signed HTTPS request → production WordPress Inbox → administrator approval
```

Each sender has one outgoing WordPress destination and one configured GitHub release direction. A receiver can trust one sending site. Staging can receive from local and independently send to production.

GitHub repository authorization, server delivery and WordPress trust are separate. Connecting one does not configure the others. Code can be released without a content pairing. Content can be paired without GitHub. The branch label does not prove where a workflow deploys. Verify the workflow, environment and server before approving.

## 3. First installation on a new website

### Establish the baseline

1. Back up files and database and test restoration outside WordPress. Use separate databases, salts, credentials and upload storage for each environment. Disable real payment and email delivery on test copies as appropriate.
2. For a new Docker host, persist the WordPress files and database. Identify the host directory mounted at `/var/www/html`. The supplied Linux receiver needs filesystem access to managed files. A container-only path is insufficient.
3. Prepare matching theme files, required plugins, content, media and URL configuration. Use a reviewed migration for the initial copy. Reconcile existing orders and edits before replacing any data. Exclude copied SiteBridge trust, secrets and pending state. Establish each installation's own identity.
4. Install the standalone ZIP on each site. Avoid duplicate copies. The standalone package declares WordPress 6.5+ and PHP 8.1+. Enable Sodium, OpenSSL, HTTPS, outbound access and MySQL-compatible named locks. Keep clocks synchronized. Ensure proxies report HTTPS correctly and allow the signed REST route.
5. Use a trusted administrator with manage_options, unfiltered_html and edit_others_pages. Individual post permissions are checked separately. GitHub integration requires a single site and install_plugins and update_plugins rights. HTTP admin is restricted to loopback for GitHub setup. Receiving content requires HTTPS.

### Pair the WordPress sites

1. On local, open **Settings → Standard**. Enter the destination home URL and request a connection.
2. On staging, open **Notifications**, check the sender and type the verification code from its Settings. Only approve a source whose administrators you trust to publish unrestricted HTML.
3. Return to local Home and refresh the comparison. Disconnect on both sites to revoke trust.

4. Pair content before final GitHub configuration. Changing the outgoing destination invalidates the saved GitHub destination binding. Reconfirm the repository and direction.
5. For production later, repeat with staging as sender and live as receiver. Avoid trusting local directly on live.

### Prepare GitHub

1. Create an existing `staging` branch with reviewed files at their WordPress-relative paths. Prepare `main` or your selected live branch when needed. Keep only supported managed files under `wp-content`. Exclude WordPress core, SQL, uploads, credentials, caches and environment configuration. Use a private repository whenever code is confidential.
2. Protect release branches and workflow changes. Allow the approved app to perform only the intended updates. If repository rules require a pull request for every change, the direct push may be refused. Use the repository's review process.
3. On the sender choose **Settings → GitHub**. Create the private GitHub App in your account, return to WordPress and install it using **Only select repositories**. Select exactly one active repository. Use a separate app on each sender.
4. For an existing pipeline, review its trigger, deployment destination, backups and health checks. Skip generation if it is already correct. For a new pipeline, complete the next section before selecting **Connect repository**.

### Configure the server and generate a workflow

The generic recovery kit is separate from the plugin ZIP. Its README contains the restricted SSH entry and scheduled recovery examples. The supplied workflow targets a Linux SSH receiver. Hosts without compatible SSH or filesystem access need an alternative pipeline.

1. In **Advanced → Automation**, choose **Preview staging.yml**. The generator reads the selected branch head and tree. It needs 1–400 supported existing files under wp-content and rejects an existing workflow of the same name. Compare the list against the intended site. Copy the exact paths into the receiver configuration.
2. Install the kit's `receiver.py` and administrator-controlled configuration outside the webroot. Configure the real WordPress root, private state directory, HTTPS site and expected response markers. Include a dynamic probe that bypasses page caches. Give the deployment account write access only where required. The receiver expects existing regular files and rejects mismatched archives.
3. Configure a dedicated restricted SSH key with a forced receiver command. Keep the deployment user out of the Docker group. Schedule the kit's `--recover` check every minute as that user for interrupted jobs. Test permissions and failure handling.
4. In GitHub create a matching environment restricted to the release branch. Store `SITEBRIDGE_TARGET`, `SITEBRIDGE_KEY`, `SITEBRIDGE_KNOWN_HOSTS` and optional `SITEBRIDGE_PORT`. Verify host keys independently. Separate staging and production credentials and require a production reviewer.
5. Review the generated YAML. Either copy it into `.github/workflows/staging.yml` through GitHub review, or temporarily grant the app Workflows read/write, approve the installation update, confirm the preview and click **Create workflow for review**. The latter creates a new setup branch from the reviewed commit. It does not merge it. Existing CI may respond to new branches.
6. Open **Review setup branch on GitHub**, inspect the diff, remove temporary workflow permission and complete review. Merging into a release branch can deploy immediately. Confirm the workflow is registered on the default branch and present on the release branch. Keep the workflow paths and receiver allowlist aligned when files change.
7. In **GitHub**, choose **Local → staging**, enter `staging.yml` or your active workflow filename, verify the repository and click **Connect repository**. The plugin checks GitHub workflow state and branch existence. This does not test SSH delivery.
8. Rehearse a harmless staging change and rollback. For a future live setup repeat with **Staging → production**, both workflow names and independent production controls. A first deployment still needs a working baseline.

## 4. Normal code release

1. On the sender open **GitHub**. Check the repository, branch, commit, workflow result, changed paths and excluded files. Review actual file diffs separately if needed. The dashboard lists paths.
2. The plugin compares GitHub blob IDs with normalized UTF-8 text in the active theme and supported MU paths. Environment inventory normally checks top-level MU PHP plus active stylesheet and functions files, with site-specific additions. GitHub discovery also scans the active theme recursively. These lists can differ.
3. Untracked files are excluded. Add new files separately after review. Missing tracked files, unsupported paths, links or conflicting staged content can block release. Avoid automatic deletes. The local upload limit is 4 MiB per file and 6 MiB combined changed text.
4. Confirm the review and click **Push to Staging**. SiteBridge rechecks the reviewed state, source contents and remote head. It creates a Git tree and commit through the GitHub API and updates the branch without forcing it. A stale review must be repeated.
5. GitHub Actions runs in GitHub infrastructure. Open the run for that commit and verify validation **and deployment**. A queued commit or skipped deploy job does not prove a server update. Inspect the destination independently and refresh Home.
6. The API commit does not advance a separate local Git checkout. Before editing through Git again, inspect status and fetch the branch. Reconcile any worktree changes before fast-forwarding. Never force-push over newer work.
7. For future production promotion, verify staging first. The staging sender must match the tracked staging code, and the exact staging commit must have a successful push workflow. Type `production` to confirm. SiteBridge uses staged Git blobs to create a new production commit. It does not merge the entire staging branch. Confirm any GitHub environment approval and repeat verification.

## 5. Plugins, database checks and sequencing

Open **Home → Refresh status**. The signed scan compares core, SiteBridge, theme, plugin activation and versions, selected code fingerprints, runtime, database version markers, schema and settings.

- **Blockers** include code mismatch, core or theme mismatch, incompatible active plugins, reported native upgrade issues, pending review and unresolved recovery. Resolve the indicated cause and rescan.
- **Warnings** include runtime differences, inactive or explicitly environment-specific plugins, schema and selected settings differences. Verify the cause before checking the destination review box. A warning is not a migration.
- For mixed changes, deploy code first, align vendor dependencies, allow native migrations to finish, then send content. Never hand-edit version markers to remove a warning.

**Standalone plugin.** Install licensed updates with the vendor's supported tools on each environment. SiteBridge compares versions but does not distribute third-party plugin packages in this edition.

## 6. Content transfer from edit to approval

### Scope and limits

| Item | 4.1.0 behavior |
| --- | --- |
| Discovery | Editable published or draft pages, posts, products and Elementor library items with slugs. Password-protected items and global kits are excluded. |
| Identity | Post type plus slug, independent of numeric ID. Ambiguous slugs block transfer. Renaming a slug may create a new draft instead of updating an existing item. |
| Fields | Title, body, excerpt, featured image, page template and the Elementor fields in the PHP META constant. Existing publication status stays in place. |
| Creation | Missing posts and pages become drafts. Create matching products and Elementor templates first. Template types must match. |
| Exclusions | No whole-table copy, users, orders, stock, prices, coupons, form submissions, classic menus, arbitrary ACF fields, plugin settings, taxonomy synchronization or automatic deletion. Check template conditions, linked IDs and dynamic fields manually. |
| Batch | 1–20 items, at most 250 media entries, 10 MiB combined new media and 20 MiB signed message body including encoding overhead. PHP, proxy and hosting limits can be lower. |
| Media | JPEG, PNG, WebP, GIF and AVIF with matching MIME and up to 40 million pixels, plus MP4 with the expected header. New SVGs require separate review and upload. Existing relative paths must contain matching bytes. |

### Operator steps

1. Save the edit and open **Changes**. SiteBridge compares supported field fingerprints with the receiver in groups of 80 and tracks the last submission per destination. **All content** includes matching and destination-only differences. **Awaiting approval** separates pending records. An offline comparison shows local history only. “Last sent” does not mean “approved”.
2. Select up to 20 related items. Preview compares the environment, destination record hashes and existing media. The sender stores a per-user review ticket for 15 minutes. Preview does not write the destination content.
3. Review the target URL, selected records and new media total. Sending rechecks the ticket, source digest and destination state. URLs are translated for the destination home and uploads paths.
4. Send for approval. The receiver accepts one pending release at a time. It expires after 24 hours. The sender records the submission. If the destination changed or the ticket expired, inspect changes and preview again.
5. On the receiving site open **Inbox**. Review the source, records and environment differences. Approve only after resolving conflicts or discard the release. Approval rechecks trust, expiry, permissions, editor locks, dependencies, destination state and site health.
6. The plugin imports verified media, maps attachments, snapshots supported records, journals writes, saves through WordPress and verifies the result. It clears relevant Elementor caches and WP Fastest Cache when available, and fires `sitebridge_cache_purge` for other integrations.
7. Health checks cover the homepage and up to two distinct viewable published item URLs. Elementor library objects are skipped. The empty checkout redirect to cart is handled separately. Verify other affected pages, responsive layouts, links, forms, product data and checkout manually.
8. Publish newly created drafts when ready. Refresh the sender and check for **In sync**. For a future production transfer, repeat from staging after its code and content have been verified.

**Manual file route.** Export a signed `.sbd` release for the intended paired destination. Transfer privately, upload in the receiving Inbox within 24 hours, then review and approve. A signature verifies origin and integrity. The package is not encrypted. Protect it like an export of site content. Missing or oversized assets must be pre-staged at matching paths or split across batches.

## 7. Technical flow and security

| Component | Implementation |
| --- | --- |
| WordPress admin | `screen()` renders tabs. Forms submit to `admin_post_sbd_manage`. Capability and WordPress nonce checks precede operations. A database named lock serializes managed changes. |
| GitHub identity | Registration uses a session-bound single-use state with a 15-minute lifetime. The callback exchanges the temporary code. The app private key is encrypted using Sodium and a key tied to WordPress salts and site/admin URLs. |
| GitHub API | The app signs a short-lived JWT and obtains installation tokens. Standard access uses Contents read/write, Actions read and metadata. Normal reads request reduced permissions. Temporary workflow creation needs explicit additional permission. |
| WordPress identity | Sodium signing keys derive from a per-site seed, home URL and WordPress authentication salt. Receivers pin the source URL and public key. Changing salts, domains or admin URLs may require re-pairing and reconnecting GitHub. |
| Transport | Signed POST to the receiver's REST route `/sitebridge/v1/inbox`, normally under `/wp-json`. The receiver checks HTTPS, size, detached signature, protocol, expected sender and destination, time and replay nonce. Online clock tolerance is under 180 seconds. |
| Protocol | `scan` compares inventory, `status` compares content, `preview` checks destination state, `validate` supports checks, `submit` queues, and `file` handles manual uploads. |
| Storage | WordPress options use the `sbd_` prefix. Important groups include seed, target, trust, tracking, per-user reviews, pending, recovery, history, gh_app, gh_config, gh_proposal, gh_history, log and debug. Treat these options and database backups as sensitive. |
| Extension points | `sitebridge_code_files` adjusts scanned code, `sitebridge_environment_plugins` identifies reviewed environment-specific differences and `sitebridge_cache_purge` connects cache integrations. |

To disconnect GitHub, remove the stored connection in WordPress and separately revoke the installation or app on GitHub. Revoke WordPress source trust independently. Deactivation alone retains stored settings. Review pending releases and recovery state before rotating credentials or moving domains.

## 8. Recovery and troubleshooting

| Failure | First action | Recovery boundary |
| --- | --- | --- |
| Wrong code, latest SiteBridge commit | On the sender open Recovery, inspect the previous commit and confirm **Roll back code**. Watch the new Actions run. | Creates a new commit restoring the previous tree. Requires the same connection, latest matching head and expected parent. A newer commit or prior rollback requires separate Git review. Keeps up to 25 receipts. |
| Site unavailable after delivery | Check the Actions job and external receiver logs from outside WordPress. Verify the restored files and site. | The generic kit uses its configured private state directory and scheduled recovery. The branch can remain ahead of restored files. Reconcile before retrying. |
| Incorrect approved content | On the receiving site open Rollback → Restore latest. Check edit locks and newer changes. | Keeps five recent snapshots. Restores supported fields and trashes newly created drafts. Imported media, external side effects, orders and full plugin migrations are outside the snapshot. |
| Content write interrupted | Inspect receiving Recovery and Diagnostics. Use **Recover previous content** if offered after reviewing current values. | Caught errors attempt restoration. An unresolved recovery journal pauses incoming updates. Do not erase it to bypass a conflict. |
| WordPress or database cannot start | Use host access and tested backups. Check PHP-FPM, database and web server logs. | SiteBridge's admin interface cannot operate while WordPress is down. Reconcile newer transactions before any database restore. |

### Frequent issues

- **Missing workflow or failed GitHub connection.** Confirm one selected repository, existing release branches, active workflow registration and matching filenames. Recheck app permissions, clock, HTTPS and outbound access. Grant workflow permission only for the optional setup branch.
- **Actions succeeded but code looks unchanged.** Check the deploy job actually ran, the correct environment and host mount were used, and paths are managed. Check page cache, object cache, PHP OPcache and CDN separately.
- **Unexpected local changes or no Push button.** Verify the branch, file list, exclusions, GitHub permissions and any pending release. A ZIP download does not update the checkout. Refresh after manual Git edits.
- **Content blocked or comparison offline.** Verify the exact home URLs, HTTPS, key, clock, REST routing and firewall. Check version mismatches, native database upgrade queues, pending Inbox and recovery. Review destination-only changes before resending.
- **Media collision or upload rejection.** Rename a conflicting source file or pre-stage matching bytes. Split the batch and check web server and PHP request limits.
- **Unknown PHP or MySQL error.** In Advanced → Diagnostics enable detailed logging for one hour, reproduce once, record the time, PHP and DB versions, then disable it. The event list retains up to 100 entries. Check external logs for startup failures. Redact secrets and customer information before sharing.

## 9. Verify and document each upgrade

1. Review the previous [project record](sitebridge.md), back up files and database, and identify the affected editions, options, protocol and server components.
2. Test clean activation, update from the previous release, signed comparison, expired previews, unauthorized requests, concurrent edits, code push, failure recovery and manual rollback on a disposable site. Include a non-Elementor theme and a representative store. Use simulated services for unreleased production operations.
3. Verify package contents, version headers, readme, syntax and dependency requirements. Keep private workers and site-specific files out of the standalone ZIP. Update receiver files separately if needed.
4. Deploy to staging, verify the exact run and destination, compare supported records and record outstanding risks. Keep production disconnected until separately provisioned and approved.
5. Add a dated release entry to [sitebridge.md](sitebridge.md), refresh the status table and revise this guide for changed behavior. Include actual test outcomes and identify simulations. Never include credentials.
