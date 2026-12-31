# SiteBridge Deployment Manager

Private development repository for the reusable WordPress plugin. This branch contains the **5.2.1 test build**. Version 4.1.0 remains stable. Read the [site copy and pull guide](sitebridgeworkflow.md) before trying the new features. Use disposable sites only. The site running integration tests is managed in a separate repository.

- [Project status and release history](sitebridge.md)
- [Setup, deployment and recovery guide](sitebridgeworkflow.md)
- [WordPress plugin](plugin/) and [standalone readme](plugin/readme.txt)
- [External Linux recovery kit](recovery/README.txt)

## Build and test

Use Python 3.10+ and PHP CLI 8.1+ with PHP available on PATH or set PHP_BIN to the executable. Run `python build.py` in this directory. Upload only the plugin ZIP from dist to WordPress. The second ZIP is for a server administrator. Keep it outside WordPress.

The build checks release metadata, source lists, PHP and Python syntax, example JSON and ZIP integrity. GitHub Actions runs the same checks on main, feature branches, pull requests and future version tags. It stores build artifacts for review. It has no site credentials or deployment job.

Use a clean WordPress test environment or an isolated loader with the existing MU edition disabled. Never activate both copies. Test the site-specific edition separately after reviewing the common-code changes. Keep the private updater in the site project.

## Release process

1. Branch from main, update the standalone sources and both documents as appropriate. Review new dependencies and paths.
2. Update the loader version, manager VER constant and readme stable tag together. Add release notes and record actual testing in sitebridge.md.
3. Build and test the ZIP. Verify the receiver on disposable infrastructure when it changes. Review the pull request and merge after checks pass.
4. Tag the tested commit with an annotated vMAJOR.MINOR.PATCH tag and push that tag. Preserve published tags. Test package installation separately from website code deployment.

Historical v1.0.0 through v4.1.0 tags point to imported source snapshots. The build script and CI were added after these tags. See [release history](sitebridge.md) for provenance. No publication to WordPress.org or automatic rollout occurs here.
