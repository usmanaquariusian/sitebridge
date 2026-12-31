# Security and collaboration checks

- Integration fixtures cover role and user restrictions, production branch detection, restricted exports, audit minimization and expiry, matching reservation ownership, interrupted actions, team membership and self-approval refusal.
- A separate local WordPress 7.2 fixture with MySQL 8.4, PHP 8.4 and the official WordPress Two-Factor 0.17.0 plugin verified the production confirmation flow. Missing enrollment and missing codes failed. A fresh provider-generated code succeeded once. Reuse failed. The retry limit blocked further attempts.
- A disposable two-site HTTPS browser rehearsal covered Standard pairing, settings transfer, conflicts, failed health checks, recovery, undo and streamed export.

- The browser rehearsal also confirmed a signed reservation and release around a temporary callback. The receiving site reported busy during the callback and available afterward. The audit screen fit widths of 360, 768 and 1270 pixels.
- Both ZIPs were exercised on WordPress 6.5. A local Plugin Check 2.2.0 run reported zero errors and 57 directory warnings. The broader scan reported zero errors and 58 warnings with overlap. Review the outstanding warnings before submission.

## Scope

No live credentials, commercial sites, production releases or real notifications were used. Test each host's access policy, Two-Factor version, recovery path and external deployment locks before rollout. Credential checks are heuristic. This branch has no WordPress.org approval.
