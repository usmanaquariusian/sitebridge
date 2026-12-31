# SiteBridge 5.3.0 verification

Private test build, 2026-12-31. This is a test report, not WordPress.org approval or a security certification.

## Disposable WordPress tests

WordPress 7.2 on Windows. Each combination below used separate generated databases and temporary content paths. Both fresh import and existing-site replacement ran per combination. See [test instructions](../tests/README.md).

| PHP | MySQL 8.4.7 | MariaDB 11.4.9 |
|---|---|---|
| 8.1.33 | Pass | Pass |
| 8.2.30 | Pass | Pass |
| 8.3.28 | Pass | Pass |
| 8.4.15 | Pass | Pass |
| 8.5.0 | Pass | Pass |

- Covered URL and serialized data handling, backup authentication, interruption, fresh restore, existing-site replacement, full replacement undo and refusal to overwrite later edits. Verified failure recovery with simulated homepage responses. A 48 MiB synthetic download passed under a 24 MiB PHP limit.
- Tested all eight supported setup combinations, invalid choices, anonymous access rejection, existing GitHub role conflicts and permission defaults. A separate install extracted the actual ZIP and called WordPress activation on PHP 8.5.0. Verified the one-time welcome, Plugins link, nonce-protected POST and redirect.
- Exercised GitHub roles, branch checks, changed files, manual pulls, confirmation and file restoration against mocked GitHub responses. No new app or production release was created.
- Verified signed pairing, software notifications, a synthetic plugin upgrade, rejection of mismatched releases, manual rollback and automatic recovery after simulated HTTP 500 on PHP 8.5.0 with MySQL and PHP 8.1.33 with MariaDB. Metadata and download were fixtures.
- Rendered 12 demo views with WordPress admin styles at widths 360, 768 and 1180 in headless Chrome. Checked document overflow. Captures show plugin panels, with transient inputs and the export key removed or replaced. These checks do not exercise every browser or every network interaction.
- The external receiver unit tests exercise package matching, deployment, automatic restore and handling a newer edit with temporary files and simulated health. Linux service setup, locking, cron, SSH and real host failures still require an end-to-end rehearsal.

## WordPress.org readiness

Used WordPress Plugin Check 2.2.0 in new-submission mode with its bundled runner on a disposable installation. Outgoing WordPress HTTP requests were blocked. No AI review or uploads. Results reflect the local checker and offline environment. Online directory metadata and name availability require separate verification.

| Pass | Errors | Warnings |
|---|---:|---:|
| Plugin repo, 5.2.1 baseline | 109 | 102 |
| Plugin repo, 5.3.0 | 39 | 82 |
| All standard categories including five runtime checks, 5.3.0 | 39 | 83 |

**Submission blocked.** Counts in the two 5.3.0 rows overlap. See the [grouped local results](plugin-check-5.3.0.md). No checker rules were suppressed. The release still needs work on the following items.

1. File operations account for 31 errors including streamed reads, exclusive writes and same-directory replacement. Preserve bounded memory, private temporary files, protection against concurrent edits and rollback. Never delete the previous file before the replacement has been verified.
2. Five errors cover direct MySQLi operations during migration. Evaluate a bounded database abstraction that preserves binary data and transaction handling.
3. Three errors cover the exact bytes of encrypted and signed attachment responses. HTML escaping those bytes would corrupt downloads. Review with the Plugins Team.
4. Review warnings covering nonces, input validation, diagnostics, time limits and uncached database access. Check each call path, including the admin-post handler, chunk upload and GitHub state validation.
5. Obtain guidance on [directory guideline 8](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) before offering in-dashboard executable code delivery from private repositories. Review service disclosures, licensing, slug, readme and translation coverage. Run the current checker again with network metadata before [submission](https://wordpress.org/plugins/developers/add/).

Still open: the minimum declared WordPress release, real hosting providers, large stores, nonstandard schemas, third-party plugin migrations and real staging-to-production promotion. Keep independent backups. The PHP 8.5.0 CLI also emitted an unrelated warning about a local Xdebug DLL for 8.4. The test processes completed without that debugger.
