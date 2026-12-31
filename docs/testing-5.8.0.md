# 5.8.0 automation checks

- WordPress 6.5 with MySQL 8.4 and MariaDB 11.4. Exercise both ZIPs through fresh import, replacement, recovery and database synchronization.
- Verify signed push and workflow messages, modified bodies, wrong repositories, wrong branches, duplicate delivery IDs and repeated signed bodies. Exercise email and Slack callbacks using local interceptors with no external delivery.
- In the full edition, use simulated GitHub installation, branch and tree responses. Check staging opt-in, missing installation permissions, branch drift, independent review, refusal of self-approval and rejection of changed previews. Reject unsuccessful runs, stale staging tips and mismatched production trees.
- CI parses generated staging and production YAML and checks Bash syntax without running SSH or uploading customer files.

Plugin Check 2.2.0 reported zero errors in the development candidate. The directory run reported 57 warnings. The broader scan reported 58 warnings with overlap. Review these before submitting.

## Remaining checks

Real website repository permissions, live webhook routing, external SSH delivery, real Slack/email delivery and production environment protection need separate host-specific rehearsal. This build has no WordPress.org approval.
