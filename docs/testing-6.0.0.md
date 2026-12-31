# SiteBridge 6.0.0 verification

- Both ZIPs use the WordPress 6.5 fresh import, replacement and undo fixtures on MySQL 8.4 and MariaDB 11.4. Test data is synthetic.
- The REST test dispatches requests through WordPress with missing and valid keys and checks the HTTPS guard. A simulated remote checks transport settings, user-specific visibility and key omission. The CLI handler changes a real test page and restores it, and refuses missing confirmation and stale IDs.
- A local Docker smoke run installed WordPress, activated the mounted source, ran WP-CLI status with an administrator, checked the homepage and removed the project and volumes. The full timer and abrupt host failure were not simulated.
- Chrome on two temporary HTTPS sites exercised pairing, reservations, settings, an HTTP 500 with recovery, retry, conflicting edits, rollback and streamed export. Sites fit 360, 768 and 1270 pixel widths.
- Plugin Check 2.2.0 reported zero errors, 57 directory warnings and 58 broader warnings with overlap. These remain review items. The local PHP 8.5 CLI emitted a startup warning for an incompatible optional Xdebug extension.
- CI status tests use mocked HTTPS, including a redirect, an unexpected environment and busy states. Live GitLab and Bitbucket jobs, remote cross-host keys, full keyboard navigation and timed shutdown remain to rehearse. No hosted preview, remote writes or network-wide WordPress migration. Multisite activation remains guarded.
