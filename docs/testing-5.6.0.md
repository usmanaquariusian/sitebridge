# SiteBridge 5.6.0 verification

## Coverage

- Both plugin packages and the standalone recovery kit were exercised on disposable WordPress 6.5 installations. The local matrix used MySQL 8.4 with PHP 8.5 and MariaDB 11.4 with PHP 8.4. The PHP 8.5 CLI reports an unrelated Xdebug binary mismatch and runs without that debugger.
- The integration fixture exercises the schedule without an authenticated user, manual creation, deduplication, independent points, wrong-key rejection, missing or truncated blocks, preview conflicts, post text and image recovery, retention and verification after older points expire. The original compatibility, migration, deployment, privacy, streaming, multisite and recovery checks remain in place.
- A separate PHP process used the packaged recovery kit with no WordPress bootstrap. It verified a point, exported a portable archive with matching row and file counts and extracted the exact fixture image.
- Two independent local HTTPS sites were exercised through Chrome. The receiver created and verified a named point and created another point before each content application. A forced HTTP 500 restored the original page. A retry succeeded, rollback protected a newer edit and the approved rollback restored the original. The Backups screen fit 360, 768 and 1200 CSS pixel widths.
- Plugin Check 2.2.0 on the directory candidate found zero errors, 57 directory warnings and 58 warnings in the broader run. These counts overlap and match 5.5.0.
- The offsite workflow test uses an isolated rclone local remote. It checks copy, retry, rejection of incomplete input, immutable destination conflicts and rejection of symbolic links.

## Limits

A fresh database and full file scan are required for each point. Incremental savings apply to local file storage. Shared blocks are vulnerable to damage on the same disk. Verify separate copies. WP-Cron timing depends on the host. The tests do not cover live Google Drive or Amazon S3 accounts, real production data, every filesystem, power loss, or full emergency traffic cutover. The offline tool never applies a database directly to a live server.

No website deployment, tagged release or directory submission is included.
