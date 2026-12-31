# Contributing to SiteBridge

Fork this plugin repository and clone your fork. Use synthetic sites with disposable databases. Website data, server configuration and deployment credentials belong outside this project.

1. Start from the latest upstream main and create a branch with `git switch -c fix/short-description`.
2. Read [the project record](sitebridge.md) and [operator guide](sitebridgeworkflow.md). Keep each pull request focused on one change. Add a regression test and explain the effect on existing installations, rollback and permissions.
3. Use Python 3.10+ and PHP CLI 8.1+. Set PHP_BIN if PHP is outside PATH. From the repository root run the checks below.
4. Follow [the integration guide](tests/README.md) for the affected workflows. Use fake domains and placeholder data. Redact paths, account names, tokens and IDs from output.
5. Update the release record and affected documentation. Leave version numbers, tags and releases to maintainers. Push to your fork and open a pull request against main.

```sh
python build.py
python tests/check-package.py
python tests/check-stream.py
python tests/check-receiver.py
php tests/multisite.php
```

Pull requests run with read-only repository access. Do not use real deployment credentials to test forks. Never include site exports, customer records, production URLs, keys, copies of paid plugins or real logs. Report security issues [privately](SECURITY.md).

By submitting changes you agree to license your contribution under GPL-2.0-or-later. Respect other contributors and give concrete, reproducible feedback.
