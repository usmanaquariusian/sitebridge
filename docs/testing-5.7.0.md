# 5.7.0 database synchronization review

## Local checks

- Built both editions and the recovery kit. Package privacy scans, streamed downloads, receiver checks and multisite guard passed.
- WordPress 6.5 disposable installations with PHP 8.4 and MariaDB 11.4 plus PHP 8.5 and MySQL 8.4 passed both editions, including fresh import, replacement, undo, recovery kit and backups.
- The synchronization fixture checks first comparisons, mapped image IDs, separate edits, converging values, stale decisions, destination deletion and restoring an empty comparison point. Run it with the [integration runner](../tests/README.md).

- In Chrome on two temporary HTTPS WordPress sites, pair, preview and approve a page. Force a failed health check and verify recovery. Retry, edit the page on both sites and check the warning. Submit without the required conflict decision and verify server refusal. Approve explicitly, check the public page, undo and check the previous comparison. These steps passed with the full edition, including a second undo and streamed export.

## Limits

The comparison covers the seven existing Standard content groups. Confirmation replaces the supported record as a whole. It does not merge individual fields. An initial transfer has no shared baseline. Approve only after reviewing the full record. The transfer does not compare arbitrary tables, menu and widget settings, custom fields or WooCommerce transactions. A live store under concurrent load remains untested.

The [previous directory findings](testing-5.6.0.md) apply to the prior build. This development build has not been submitted for review.
