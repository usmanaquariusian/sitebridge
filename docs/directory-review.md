# WordPress.org eligibility questions

Original inquiry for the [WordPress Plugins Team](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/). The maintainer sent this inquiry. The 5.4.0 candidate now excludes manual GitHub code pulls. Await guidance on remaining questions before submission.

**Subject** — SiteBridge Deployment Manager and guideline 8

Hello Plugins Team,

We are preparing a GPL-licensed WordPress deployment plugin. We would appreciate clarification on guideline 8 before we submit it.

SiteBridge supports administrator-approved content transfer and encrypted site backups. An administrator can restore a trusted archive containing the database, themes and plugins on an isolated non-production site. For individual plugin updates, the sender requests a version and the receiver checks its own WordPress.org update metadata before using the WordPress installer. The sender cannot specify a package URL.

The optional GitHub integration has two delivery methods.

1. In manual mode, a receiving administrator reviews a commit from their own private website repository. On explicit approval, SiteBridge downloads and replaces supported, already tracked theme and must-use plugin files, including PHP. This occurs in the WordPress dashboard.
2. In automatic mode, a reviewed push can trigger a GitHub Actions workflow. An independently configured server receiver installs the website files and checks the public site. The external receiver is separate from the plugin ZIP.

Would the directory permit either delivery method? If the manual pull must be omitted, may the directory package retain change comparisons and workflow status? Are there separate restrictions on restoring executable files from a user-provided full-site backup?

We also use one documented native rename for same-directory file replacement. The WordPress direct move implementation can delete the current file before a replacement is available. Is a line-specific exception appropriate for this operation?

Thank you for your guidance.
