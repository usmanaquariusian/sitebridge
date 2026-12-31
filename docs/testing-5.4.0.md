# SiteBridge 5.4.0 verification

Both editions share the same WordPress plugin slug. The directory ZIP omits the manual code module, turns off its loader and refuses manual connection, apply and undo actions. The tests check those refusals as well as the active setup options. The full build exercises manual code delivery and undo using simulated GitHub responses.

## Local tests

- WordPress 6.5 with PHP 8.4 on Windows. Both ZIPs were tested against disposable MySQL 8.4 and MariaDB 11.4 servers. Cases cover fresh migration, existing-site replacement, interrupted writes, rejection of concurrent changes and recovery.
- WordPress 7.2 and PHP 8.5 with MySQL 8.4. The full edition passed the integration fixture.
- Home and Rollback were rendered from synthetic WordPress data in Chrome at 360, 768 and 1180 CSS pixels. No horizontal overflow was detected.
- Package privacy patterns, PHP syntax, multisite loader protection, signed and encrypted stream checks and the portable receiver suite passed.
- Plugin Check 2.2.0 on the directory ZIP returned zero errors and 57 warnings for the directory category. The broader run including runtime checks returned zero errors and 58 warnings. These overlap. The specific atomic rename exception remains. See the [prior assessment](testing-5.3.1.md).

## Limits

The checks simulate health requests and remote responses. No real production promotion, paid plugin deployment or independent security audit was performed. The directory candidate still handles executable archive restoration and external GitHub Actions. WordPress.org eligibility remains subject to review. No directory submission is part of this release.
