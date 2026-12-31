# 5.7.0 database synchronization review

## Local checks

- Built both editions and the recovery kit. Package privacy scans, streamed downloads, receiver checks and multisite guard passed.
- WordPress 6.5 disposable installations with PHP 8.4 and MariaDB 11.4 plus PHP 8.5 and MySQL 8.4 passed both editions, including fresh import, replacement, undo, recovery kit and backups.
- The synchronization fixture checks first comparisons, mapped image IDs, separate edits, converging values, stale decisions, destination deletion and restoring an empty comparison point. Run it with the [integration runner](../tests/README.md).
- In Chrome on two temporary HTTPS WordPress sites, pair, preview and approve a page. Force a failed health check and verify recovery. Retry, edit the page on both sites and check the warning. Submit without the required conflict decision and verify server refusal. Approve explicitly, check the public page, undo and check the previous comparison. These steps passed with the full edition, including a second undo and streamed export. The same session sent, approved and reversed a posts-per-page change.
- Fixture tests cover block navigation, synced patterns, attachment IDs, static Elementor template JSON, an ACF field stub, nested serialized URLs, widget preservation, stale settings and a failed display health check followed by retry.
- On a disposable WordPress 7.2 installation with PHP 8.4, MySQL 8.4 and WooCommerce 11.4.2, a post update hook placed a test order during a product content write. After content rollback the test verified the order total, payment reference, customer ID and stock decrease. This exercises an interleaved write in one request. No real checkout, processor or load test was involved.
- Plugin Check 2.2.0 on a development candidate reported zero errors and 57 directory warnings. The broader run reported zero errors and 58 warnings, including overlapping findings. Review warnings before any directory submission.

## Limits

The comparison covers the seven standard content groups and an optional approved ACF group. Confirmation replaces the supported record as a whole. It does not merge individual fields. An initial transfer has no shared baseline. Approve only after reviewing the full record. The transfer excludes arbitrary tables, classic menus, unsupported widgets, unapproved fields and WooCommerce transactions. The builder fixtures do not exercise real Elementor or ACF editor sessions. A live store under concurrent load remains untested.

This development build has not been submitted for review.
