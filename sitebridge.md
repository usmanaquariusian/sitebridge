# SiteBridge project record

**6.0.0 · Full edition and WordPress.org candidate**

The reusable plugin lives under [plugin](plugin/). The [Linux recovery kit](recovery/) is a separate package. See the [workflow guide](sitebridgeworkflow.md) and [build instructions](README.md). This repository contains no WordPress installation, site credentials, private plugin update worker or customer database.

## Current status

The standalone edition handles selected WordPress content and media, environment comparisons, GitHub App authorization, code review and push, staging checks, workflow generation, health checks and guarded rollback. It has been exercised with Twenty Twenty-Five without Elementor or WooCommerce. App creation and staging delivery were verified using a separate private integration site. Workflow proposals, promotion and reversal used simulated GitHub responses. An end-to-end clean installation of the generic receiver and production promotion still need verification.

Open work includes migration rehearsal on large sites, simpler hosting setup, merging conflicts, expanding the PHP versions covered in CI, failure rehearsals and WordPress.org review. The ZIP download does not modify local code. Arbitrary database changes, live orders and credentials are outside content synchronization.

## Release history

### 6.0.0 development build

Advanced → Sites adds optional read-only monitoring. Host-specific keys stay outside the database. WP-CLI supports confirmed site-scoped backups and non-production content changes. The repository includes temporary Docker previews and read-only pipeline checks for GitLab and Bitbucket. See [verification](docs/testing-6.0.0.md).

### 5.9.0 development build

Security and collaboration. Production writes now require fresh WordPress Two-Factor authenticator verification. Host policy can restrict operations to named roles or administrator IDs. Team review, pseudonymous audit events, paired Git reservations and portable file checks are included. See [test coverage](docs/testing-5.9.0.md).

### 5.8.0 development build

GitHub activity, manual branch previews, optional second administrator review of code pushes, opt-in notices, guarded generated staging workflows and verification of the promoted managed file tree. See [test coverage](docs/testing-5.8.0.md).

### 5.7.0 development build

Standard content comparison now keeps paired field fingerprints after verified application. Review destination changes in the Inbox before approving replacement. Rolling back content also restores its previous comparison point. See [test scope](docs/testing-5.7.0.md). Standard also supports existing block menus and synced patterns, mapped block media and Elementor template references, and opt-in ACF fields. The Database screen sends one selected display value for signed review with a separate restore point. URL translation recalculates nested serialized string lengths.

### 5.6.0 development build

Added optional scheduled and pre-deployment backups, independently verified incremental restore points, retention and selected text or image recovery. See [verification](docs/testing-5.6.0.md).

### 5.5.0 development build

Verified a real GitHub push, conflict refusal, pull and local undo on separate Actions runners with job credentials. Corrected the browser submission URL for progress-enabled operations and streamed backups when WordPress supplies a hidden action field. Home adds a deployment path, scoped preview, content batch selection and a local timeline. See [verification](docs/testing-5.5.0.md).

### 5.4.0 · 2026-12-31

Added deployment order and rollback guidance, separate directory packaging and automated fresh restore, replacement and recovery tests. See [verification](docs/testing-5.4.0.md). No directory submission or website deployment.

### 5.3.2 review build - 2026-12-31

Disable multisite loading, bound duplicate pairing requests and omit administrator IDs from new diagnostics. Add suggested privacy text, contribution and reporting instructions, package checks and a repository license. See [verification](docs/testing-5.3.2.md). No site rollout or directory submission.

### 5.3.1 test build - 2026-12-31

Hardened archive transfers, file swaps and upload validation. Fixed rollback for WordPress 6.5 when file deletion returns no value. Both migration modes and undo passed on the Windows test matrix and isolated Linux Docker. A synthetic 5 GiB fresh migration passed with a 128 MiB PHP limit. GitHub and failed health checks were simulated. The [verification report](docs/testing-5.3.1.md) lists the environments, warnings and limitations.

Plugin Check 2.2.0 reported zero directory errors and 57 warnings as packaged. Removing the specific annotation for the atomic rename produced one error and 57 warnings. The directory eligibility of in-dashboard GitHub pulls needs clarification before submission. No publication or site rollout.

### 5.3.0 test build - 2026-12-31

Added guided setup and site-specific GitHub defaults. Existing connections take priority. No automatic pairing, configuration edits or deployment. The Plugins screen offers setup on first activation and a persistent guide link. GitHub registration uses the confirmed role for permission defaults. New installs retain the signed Standard approval step.

WordPress 7.2 integration tests passed on PHP 8.1 through 8.5 with MySQL 8.4 and MariaDB 11.4. The ZIP activation and simulated failure tests are documented in the [test report](docs/testing-5.3.0.md). Plugin Check 2.2.0 directory findings dropped from 109 errors and 102 warnings to 39 errors and 82 warnings after updates to SQL preparation, escaping, filesystem calls and input handling. The build is blocked for public submission. No production rollout. See the [illustrated guide](README.md).

### 5.2.1 test build - 2026-12-31

Only online content submission and offline content export rewrite URLs. Software notifications carry signed version data and optional Git references. The delivery fixture checks both paths before testing receipt and recovery. A 5.2.0 receiver accepts this notification. Match versions before content transfers.

### 5.2.0 test build - 2026-12-31 - feature/site-copy-and-pull

SiteBridge now has a top-level menu and separate Home, Export site, Import site, Changes, Notifications, Settings, Advanced and Rollback screens. Standard uses signed connection requests and administrator approval with sender verification. GitHub and Actions use separate app authorization on each host. New connections can map staging and live branches, including main. Existing mappings retain their previous names.

Software now distinguishes plugin updates from tracked content and database differences. The sender can publish version records to a private repository and send a signed request. A receiver administrator approves the exact WordPress.org release. A temporary ZIP supports file rollback. Tests used an isolated WordPress installer, synthetic plugin archive, simulated HTTP responses and temporary databases. The isolated installer test verified an activated update, a blocked later edit, manual recovery and automatic recovery after HTTP 500. The GitHub fixture checked version publishing and main branch mapping. A real website repository release, production promotion and plugin-specific database changes require separate verification.

### 5.1.5 test build - 2026-12-31 - feature/site-copy-and-pull

Single-process chunk tests on PHP 8.1 and 8.2 found stale path metadata. Verify size on the open stream. Regression tests truncate and complete the final chunk. Twelve disposable runs passed, covering fresh restore and populated replacement with rollback for each combination below. These used local Windows CLI, a custom prefix and test theme, a subdirectory source, a sample plugin, Unicode, empty files, nested serialized data, simulated HTTP checks and 256 MiB PHP memory. No Elementor or WooCommerce was required. See the workflow compatibility notes.

| WordPress on both ends | PHP | Source → destination |
| --- | --- | --- |
| 6.9.4 | 8.1.33 | MySQL → MySQL |
| 7.0 | 8.2.30 | MariaDB → MariaDB |
| 7.0.2 | 8.3.28 | MySQL → MariaDB |
| 7.1.5 | 8.4.15 | MariaDB → MySQL |
| 7.2 | 8.5.0 | MySQL → MySQL |
| 7.2 | 8.5.12 | MariaDB → MariaDB |

Database servers were MySQL 8.4.7 and MariaDB 11.4.9 with compatible utf8mb4 collations. This matrix does not validate every combination, web server limits, WordPress 6.5–6.8, arbitrary custom tables or external storage. Production and multisite restores remain blocked.

### 5.1.4 test build - 2026-12-30 - feature/site-copy-and-pull

Allow 45 seconds for restore probes with a single 15-second retry on transport timeout. Other probes retain 15 seconds. Probe the destination on the first replacement chunk. Report UTC time, HTTP status, common transport errors and restore stage without returning page content, redirect URLs or credentials. Report reversal only after cleanup completes. Disposable WordPress tests verified the simulated timeout retry, diagnostic categories, strict HTTP 500 rollback, fresh installation and populated replacement. Real staging restore requires separate verification.

### 5.1.3 test build - 2026-12-30 - feature/site-copy-and-pull

Attach the restore panel to the selected method. Group backup and key fields, show the destination and provide full-row confirmation controls. Existing verification and rollback requirements stay in effect. Chrome previews passed at 365 and 1070 pixels for both modes. Disposable WordPress tests covered fresh restore, replacement, conflicts and rollback. Staging restore remains pending.

### 5.1.2 test build - 2026-12-30 - feature/site-copy-and-pull

Run preflight before hashing files. Replacement authenticates generated Elementor CSS without installing it or journaling it for rollback. Include relative file paths in snapshot conflicts and clean up the current attempt's temporary file table on snapshot failure. Disposable tests passed with regenerated styles, genuine edits, failed snapshot cleanup and rollback. Full rehearsal with a 5.1.1 archive checked 76 tables and 19,676 files using simulated health checks and CSS regeneration. Real staging import remains unverified.

### 5.1.1 test build - 2026-12-30 - feature/site-copy-and-pull

Replacement preserves read-only MU source files up to 4 MiB when only LF and CRLF differ. Actual edits remain blocked. Transfer panels show progress, errors and a warning to keep the tab open. Browser save support determines download detail. A disposable restore and rollback checked 76 tables and 19,676 files with a simulated protected MU directory and mocked health. Chrome used simulated transfers. The 48 MiB streaming test passed. Real staging restore remains unverified.

### 5.1.0 test build - 2026-12-30 - feature/site-copy-and-pull

- Separate populated-site replacement from fresh restore. Accept 5.0.2 backups. Production and persistent object caches remain blocked. Require confirmation, preserved host configuration and an isolated receiver. Fixed the stale footer version.
- Stages rows in shadow tables and authenticates the archive before installing replacement files. Retains original tables and stores overwritten bytes as database chunks, with a signed recovery record. Automatic reversal on caught check failures and manual rollback from Site copy. Retains destination-only files. The independent server backup remains necessary.
- Verified on disposable installations with existing users and a destination-only table, changed files, interrupted uploads, health failure and later edit rejection. A full-size 5.0.2 local export restored 76 tables and 19,676 files on an isolated MySQL fixture with simulated homepage checks. Manual rollback passed. Peak memory 96 MiB. This does not establish a successful remote store migration.
- Test the deployment environment, authorization, cache isolation and independent recovery before applying. Do not enable on production. Stable tag remains v4.1.0.

### 5.0.2 test build - 2026-12-30 - feature/site-copy-and-pull

- Corrected a memory exhaustion during browser downloads that could leave a tiny PHP error response with an .sbc filename. Clear removable buffers, reject incompatible handlers, declare the full length and flush 512 KiB chunks.
- Re-export failed downloads. They contain no recoverable archive. Use matching builds at both ends. The nested-buffer test streamed 48 MiB under a 24 MiB limit on PHP 8.1 through 8.5. A full local admin-post HTTP download matched its declared 559,309,326 bytes and passed authenticated read-back. No staging import was performed.

### 5.0.1 test build - 2026-12-30 - feature/site-copy-and-pull

- Corrected a false positive for a quoted trigger enum label in an import history table. The actual schema and row data are preserved. Real database triggers remain unsupported.
- Added a round-trip enum fixture and rejection check for an unquoted trigger. Use this build on both endpoints. The disposable database round trip passed. A separate full-size local export and authenticated read-back verified 76 tables and 19,675 files. Real server import is still pending. Keep 4.1.0 as stable.

### 5.0.0 test build · 2026-12-30 · feature/site-copy-and-pull

- Added Home, Site copy, Content, GitHub, Recovery and Advanced navigation. Standard content review and the separate Actions pipeline remain available.
- Added encrypted single-site backup and fresh staging restore, URL mapping, separate identity, chunked uploads, shadow tables, collision checks and caught-error recovery. This is a first-copy tool. It includes sensitive site data. Do not enable live integrations on the clone.
- Added manual delivery roles, refresh-time updates, pinned commits, file conflict checks, restore points and read-only production app registration. No site is switched automatically. See the workflow guide for required permissions and safeguards.
- Tested on disposable WordPress 7.2 installations with PHP 8.5 and MySQL 8.4. Verified a custom binary table, nested URL replacement, multi-block upload, wrong key, truncation, offset mismatch, occupied destination, simulated failed health checks and restoration. Tested manual staging and production file replacement and undo using mock GitHub replies. Rechecked the previous advanced workflow mocks. Reviewed desktop and mobile views with WordPress CSS.
- Remaining checks include real separate GitHub installations, browser-to-server restore under a representative Docker host, a full store dataset, interruption recovery, PHP/database matrix, independent security and directory review. No existing customer site or live GitHub app was migrated. Keep v4.1.0 as stable.

### Unreleased · 2026-12-30

- Established the independent source repository, release tags, separate ZIP builds and read-only CI checks. No plugin runtime change or new release.
- Imported the seven archived standalone releases as sequential source snapshots. Tag dates reflect import time. PHP was preserved. A site-specific installation note in the first four readmes was generalized. Both 4.x snapshots include the corresponding Linux kit. Private helper packages are excluded.
- Verified every tagged PHP file against the archived source. Both rebuilt 4.1.0 packages matched the original file contents. Tested the rebuilt plugin in isolated WordPress with simulated GitHub registration, staging, rollback, stale requests and production gates.
- The first four snapshots used an earlier loader and readme naming convention. Use the current loader for a fresh install. Review upgrade paths for older activated plugin filenames. Keep a backup before replacing an installation.

### 4.1.0 · v4.1.0

Guided workflow previews and optional setup branch, clearer deployment dashboard, rollback navigation and ZIP downloads. Default deployments do not require workflow-writing access.

### 4.0.0 · v4.0.0

Private GitHub Apps, repository selection, short-lived installation tokens, reviewed code commits, workflow status, production promotion checks and guarded code reversal. Separated the generic recovery kit and private integrations.

### 3.0.0 · v3.0.0

Introduced support for deployment helper integration. Historical source for review only. No private worker or server credentials are included.

### 2.0.0 · v2.0.0

Added environment comparison, deployment ordering, update checks and recovery safeguards.

### 1.2.0 · v1.2.0

Separated local changes, submitted content and destination status.

### 1.1.0 · v1.1.0

Added selection in batches of 20 and up to 10 MiB of new media.

### 1.0.0 · v1.0.0

Initial signed content transfer, receiver review, diagnostics, recovery and signed release files.

## Maintaining this record

Add a dated entry with the reason, version, changed behavior, affected packages, setup and permission changes, tests, recovery instructions and remaining risks for each upgrade. Keep historical entries. Distinguish simulated tests from deployments. Update the workflow guide for user-facing changes.
