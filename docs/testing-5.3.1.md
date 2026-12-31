# SiteBridge 5.3.1 · Verification and security review

Private test build, 31 December 2026. No staging or production deployment, WordPress.org submission or customer data was involved.

## What changed

The archive reader and writer now use file objects with bounded reads. Temporary streams spill to disk immediately. Both signed content and encrypted archives use the same binary download path with a length header and buffer checks. Export prepares table identifiers with WordPress and retains an unbuffered MySQLi cursor to avoid loading whole tables. Restore still needs direct database privileges and local file access.

Uploads validate PHP upload provenance, the completed size, numeric positions and request method. Code pulls and replacement restores share a verified, same-directory file swap. WordPress 6.5 did not return a success flag from wp_delete_file. Rollback now checks the filesystem directly.

## Compatibility results

Each Windows row passed both a fresh import and replacement with undo in independent, disposable databases. Checks include restored URLs and serialized options, binary database fields, authentication failures, interrupted uploads, competing writes, approval rules, setup roles and simulated GitHub delivery.

| WordPress | Host | PHP | Database | Outcome |
|---|---|---|---|---|
| 7.2 | Windows | 8.1.33, 8.2.30, 8.3.28, 8.4.15, 8.5.0 | MySQL 8.4.7 | 5 passed |
| 7.2 | Windows | same five versions | MariaDB 11.4.9 | 5 passed |
| 6.5 | Windows | 8.1.33 | MySQL 8.4.7 | Passed |
| 6.5 | Linux Docker | 8.5.13 | MySQL 8.4 | Passed |

- Downloaded the minimum WordPress core from WordPress.org and checked its files against the published en_US checksums. Linux used the local PHP FPM image in CLI mode, temporary inputs, an isolated database and no external network. These were integration fixtures, not tests of a public web server.
- Activated the ZIP through WordPress and verified its one-time welcome, setup link and authenticated save. PHP-CGI processed actual multipart uploads locally. A valid 4 MiB block and final fragment passed. The test rejected a wrong nonce, malformed offset and repeated block.
- Fresh migration of a synthetic **5 GiB file** passed on Windows, WordPress 7.2, PHP 8.5 and MySQL 8.4. One fifth was random and the rest zero-filled. The encrypted archive was 1,094,145,522 bytes. The upload and restore process peaked at 56,623,104 PHP-reported bytes under a 128 MiB limit. SHA-256 matched after restore. This measures CLI transfer logic, not browser upload speed or proxy timeouts.
- Verified both restore modes using an archive produced by the earlier 5.3.0 sender. Tested a short write and a concurrent edit before file swap. Both stopped without replacing the current content.
- Plugin installation and manual and automatic file recovery passed on PHP 8.1 with MariaDB and PHP 8.5 with MySQL. The installer used a synthetic plugin, simulated update metadata and health responses. GitHub responses were simulated. Server recovery unit tests do not test cron or SSH.
- The PHP 8.5.0 Windows CLI reported an incompatible local Xdebug DLL. The tests completed without the debugger. [Reproduction notes](../tests/README.md)

## Plugin Check 2.2.0

Ran in new-submission mode on WordPress 7.2 with external WordPress HTTP requests disabled. For the control run only, removed the single inline exception from a disposable copy. [Grouped findings](plugin-check-5.3.1.md)

| Check | Errors | Warnings |
|---|---:|---:|
| Previous 5.3.0 directory results | 39 | 82 |
| 5.3.1 directory, exception removed | 1 | 57 |
| 5.3.1 directory, as packaged | 0 | 57 |
| 5.3.1 all standard categories including runtime | 0 | 58 |

The one line-specific exception covers WordPress.WP.AlternativeFunctions.rename_rename. The [WordPress direct move implementation](https://developer.wordpress.org/reference/classes/wp_filesystem_direct/move/) can delete the destination before moving a replacement and fall back to copying. The plugin needs a same-directory swap after verifying hashes and permissions. It retains native rename and documents the decision at the exact call. This is one reviewed engineering exception, not removal of the underlying call. The [Plugin Check FAQ](https://wordpress.org/plugins/plugin-check/) discusses narrowly scoped annotations. Acceptance remains with the reviewers.

## Warning triage

| Findings | Disposition |
|---|---|
| 15 direct queries, 15 caching recommendations, 2 schema warnings | Live advisory locks, table definitions, inventory and restore checks require current database state. Review the remaining lookup queries separately before adding any caches. The schema warnings identify SHOW CREATE TABLE inspection. Restore also creates and exchanges actual tables. |
| 18 recommended nonce checks | Reviewed the grouped reads for navigation, display, workflow preview and GitHub registration. Read-only settings are separate from the authenticated save. GitHub callback checks its own expiring session state. Recheck callbacks during live authorization. |
| 3 input warnings | Two upload arrays pass through an upload validator. The web root is normalized and resolved for temporary storage exclusion. Do not replace a server filesystem path with a client filename. |
| 2 PHP configuration calls | Long administrator transfers request more execution time and the download handler disables PHP compression to preserve binary bytes. Host limits still apply. |
| 2 diagnostic warnings plus 1 additional runtime-category finding | The short-lived diagnostic handler reads the reporting mask, delegates to the previous handler and logs file basenames. It does not call error_reporting with a new mask. Review log retention and who can read database backups. |

## Security review scope

- Checked administrative permissions, POST and nonce checks, the separate signed receiver, invitation approval and software eligibility. An invitation is self-asserted until the administrator verifies the code. An approved sender is a trusted administrative system. Revoke incoming trust separately when disconnecting.
- Checked upload location, transfer state, symlink rejection, archive verification and failure recovery. Restores contain executable files and sensitive records. Use only trusted archives on isolated non-production sites. Never share a recovery key with the archive.
- Checked GitHub permission choices, branch changes, existing-file comparison and code restoration. A compromised repository writer can propose code. Protect the repository, require review and keep host recovery independent. Plugin file rollback cannot reverse a schema migration.
- Reviewed [directory guideline 8](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/). Administrator approval and private repositories do not guarantee eligibility for in-dashboard executable pulls. The [review questions](directory-review.md) are a draft. No contact has been made.

This is a focused engineering review. It does not establish independent security certification, directory approval, compatibility with every hosting provider or production recovery under every failure. Open work includes real licensed plugin migrations, public HTTPS and GitHub authorization, production promotion, a Linux receiver rehearsal on dedicated test infrastructure, and directory policy clarification. Repeat checks using the current official checker and online metadata before release.
