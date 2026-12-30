# SiteBridge maintenance

Read sitebridge.md and sitebridgeworkflow.md before changing the plugin or recovery kit. Update sitebridge.md in every upgrade. Update sitebridgeworkflow.md when setup, behavior, security, limits or recovery changes. Keep previous release history intact.

Work on reusable sources here. Keep site-specific adapters, credentials, exports, customer data and private worker files outside this repository. Never activate the standalone copy alongside an existing must-use installation.

Run python build.py and relevant integration tests before release. Record test coverage and limitations. Publishing a package or deploying to an integration site is a separate operation from pushing this repository.
