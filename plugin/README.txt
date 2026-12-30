SiteBridge Deployment Manager 1.1.0

Installation
Install the ZIP under Plugins > Add New > Upload Plugin and activate it on both sites. Do not install a second copy alongside a must-use installation. Use WordPress 6.5 or newer, supported PHP 8.1+ with sodium, MySQL-compatible named locks and HTTPS at the destination. Use matching plugin versions, ACF field definitions, templates and page slugs on both sites. Only trusted administrators with unrestricted HTML and page editing capabilities can use the screens.

Pairing
Under Tools > Deployment Manager > Connections, enter the public HTTPS home URL of the destination on the source. Verify the displayed source URL and public key directly with the source administrator, then save them on the destination. Only one incoming source and one outgoing target are configured at a time. Disconnect the source to revoke access. Changing a site's home URL or WordPress authentication salts requires fresh pairing. Pair staging as the source on production only when the production migration is ready.

Review
Select up to 20 items in Send changes. Select 20 picks the first matching batch. Next replaces the selection with the following batch. Use Skip already sent to exclude previously submitted, unchanged items. Preview compares destination permalinks and media hashes. Send for approval queues a release for up to 24 hours. Sent indicates submission, not acceptance. To use a manual transfer, select the items, download a signed .sbd file and upload it under Inbox at the destination within 24 hours. Keep these files private and delete them when done. Signed files are not encrypted. You can discard pending content without applying it.

Review the current and incoming values in Inbox, including scripts, embeds, links, form recipients, hidden tokens and shortcodes. Trusting a sender allows them to propose unrestricted content. Do not approve unreviewed changes. Back up and apply updates selected existing content in place, including published items. New posts and pages are drafts. Existing items are matched by type and unique slug. Duplicate slugs, renamed slugs, nested pages and translated content need manual review. Keep a full database and media backup before release. Avoid concurrent editing.

Coverage
Transfers post titles, body, excerpt, featured image, selected Elementor data, page template and settings. Existing WooCommerce products can receive descriptive content. Existing Elementor templates and popups require a matching slug and type. Display rules, global kits, ACF field definitions and values, taxonomies, custom tables, users, order records, prices, stock and plugin configuration are outside the transfer. Dynamic ACF tags retain the destination data. Embedded references such as menu, template, shortcode and product IDs may need matching IDs. Check rendered content after each release. SiteBridge does not deploy PHP, replace the database or run shell commands.

Media
Supports common year/month uploads with standard filenames. Existing files require matching checksums. New files are limited to 10 MiB total per release, 20 MiB including the signed JSON and up to 250 media references. Smaller host limits can apply. Copy larger files separately to the same relative upload path first. SVG must already be present and trusted. WordPress normally generates image sizes on import. Verify external CDN URLs, block references and media in custom fields manually.

Recovery and diagnostics
History keeps five incoming release snapshots, newest first. Restore refuses changed content. New drafts go to trash, and uploads are retained. If an update is interrupted check Diagnostics and History before retrying. Snapshots are content copies inside the destination database and do not replace full site backups. Disconnection removes pending reviews. Expired pending data is replaced or discarded in Inbox.
Diagnostics records the last 100 events. One-hour mode captures additional warnings and deprecated API notices during manager requests. If PHP cannot load the plugin, consult the server PHP error log or WordPress recovery mode. Keep errors hidden on public pages. Clear logs from Diagnostics. Options remain after deactivation for recovery. Keep database and backup access restricted.
