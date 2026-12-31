# SiteBridge 5.5.0 development verification

## Tested locally on Windows

- Both ZIPs passed the WordPress 6.5 integration fixture with PHP 8.5 and MySQL 8.4.7, and with PHP 8.4 and MariaDB 11.4.9. This covers fresh and populated imports, rejection of concurrent file edits, recovery, isolated identities, directory restrictions and the new dashboard tests.
- The full plugin passed the WordPress 7.2 fixture on PHP 8.5 and MySQL 8.4.7. An isolated plugin installer test rejected a changed version, installed the approved test release, protected a newer file edit, restored the prior version and recovered after an HTTP 500. The timeline recorded the five expected outcomes.
- Home tests cover unavailable comparisons, conflict pauses, a 20-item preview cap, failed preflight, omission of submitted tickets, clearing and the 25-run limit. Simulated GitHub tests cover staging pushes, approval checks, failed pulls with reversal, successful pull and expiry of the matching recovery link after undo.
- Synthetic WordPress Home markup rendered in Chrome at widths of 360, 768 and 1180 CSS pixels without horizontal overflow. Space opened Connections. A simulated delayed response displayed Verification, then a lost response displayed the unknown-result warning.
- PHP syntax, package privacy patterns, signed streams, the multisite guard and four standalone receiver tests passed.
- Plugin Check 2.2.0 found zero errors and 57 warnings in the directory category, and zero errors and 58 warnings in the broader run including runtime checks. The counts overlap and match 5.4.0. See [earlier findings](testing-5.3.1.md). The PHP 8.5 CLI also reported a local Xdebug extension built for another PHP version. Tests ran without that debugger.

## Two-site browser rehearsal

Two independent WordPress 6.5 installations ran on this machine with PHP 8.4, separate MySQL 8.4.7 databases and database users, separate signing identities, and HTTPS on distinct loopback ports. The temporary fixture allowed only the test ports for these requests and supplied a per-test certificate. Dedicated PHP workers handled admin, health and progress requests. The plugin ZIPs were extracted without changing their contents. The browser used an isolated Chrome profile.

The first run caught a browser bug. A hidden WordPress input named action shadows the form's action property. Progress submissions and streamed exports now use the declared action attribute. The integration fixture checks the rendered forms for both paths.

### Repeat the Standard test

1. Create a published page on each site with the same slug but different text. Request a connection from the sender and approve the displayed verification code on the receiver. The receiver rejected the pre-approval scan and accepted signed scans after approval.
2. From Home, preview the content batch, send for approval and review the changed page in Notifications. Delay the page save in the fixture to observe live authenticated progress.
3. In the receiver fixture, make the public health request return HTTP 500 only when the new text is present. Apply the release. The original page was visible again after the failed verification. Remove the fault and approve the pending release again.
4. Verify the new text on the public page, refresh the sender and confirm there is no remaining batch. Check the receiver timeline for Reverted and Completed. Use Rollback to restore the previous page. Check the public text and the Restored event.

Both editions passed this sequence. In the directory edition, a destination edit through the authenticated WordPress REST API blocked rollback and remained visible on the public page. After the fixture restored the reviewed revision, rollback succeeded. The streamed export wrote 11,493,808 bytes with the SBC1 header. The browser used a temporary file in its private storage in place of the operating system file picker. The separate migration tests cover archive restoration.

## Remaining validation

Both sites ran on the same machine. Verify routing, TLS, timeouts and recovery on separate hosts before a real release. GitHub tests still use simulated responses. A live GitHub App push and pull needs its own authorized test repository. Multiple administrators, constrained PHP workers and independent host backups remain outside this rehearsal.

No deployment to an existing website, public release, independent security audit or directory submission is included.
