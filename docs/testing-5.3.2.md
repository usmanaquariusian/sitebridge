# SiteBridge 5.3.2 verification

31 December 2026 · Private main branch review build

## Reproduce the build

Run the commands in [CONTRIBUTING.md](../CONTRIBUTING.md). Compare SHA-256 against the built archives.

| Package | SHA-256 |
| --- | --- |
| sitebridge-deployment-manager-5.3.2.zip | bf2b1f89f37933244f5581346e7c49fa211a8bc29ec48f04ec92e417845f7045 |
| sitebridge-recovery-kit-5.3.2.zip | e7e694083144cfe300ce86ffb93af2d890b6448b8efad2fd7960ff036a1865d7 |

## Results

- Windows, WordPress 7.2, PHP 8.1.33, 8.2.30, 8.3.28, 8.4.15 and 8.5.0. Fresh and existing installation restore with recovery passed for each PHP version with both MySQL 8.4.7 and MariaDB 11.4.9.
- WordPress 6.5 and MySQL 8.4 passed the isolated Windows PHP 8.1 suite and Linux Docker PHP 8.5 rehearsal.
- WordPress activated the built ZIP. Suggested privacy text under admin_init, setup, a nonce-protected guide change and multipart CGI tests passed including invalid nonce, wrong position and replay rejection.
- The isolated delivery fixture exercised signed pairing, rejection of a second pending request with a different signed body, diagnostic actor removal, plugin installation and recovery. The multisite loader test confirmed deployment handlers stayed disabled.
- Four portable receiver tests, the signed attachment check and 48 MiB streaming under a 24 MiB PHP limit passed.
- Plugin Check 2.2.0 reported 0 errors and 57 warnings for the directory category and 0 errors and 58 warnings across standard and runtime checks. These overlap. See [grouped findings](plugin-check-5.3.2.md) and the [previous triage](testing-5.3.1.md). The specific annotation for one atomic file rename remains. The previous unannotated control had one error.

## Privacy and review limits

The plugin ZIP contains only the approved PHP and readme files. Pattern checks for emails, common token formats, private key headers, credential URLs, local profiles and non-loopback IPv4 addresses passed. A separate local review covered reachable text history and screenshot text. Git author and tag metadata are separate from the ZIP and will be visible in a public repository. Review the account profile, commit attribution, issues, Actions logs and artifacts before changing visibility. Enable private vulnerability reporting and require reviewed changes to main.

No application rollout, live promotion, external GitHub delivery or directory submission took place during these tests. GitHub responses were simulated. The previous 5 GiB test was on 5.3.1. These checks cannot guarantee absence of personal information, certify security or establish directory eligibility. Resolve the [directory questions](directory-review.md) and rehearse recovery on an isolated copy before release.
