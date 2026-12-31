SiteBridge independent recovery kit

This kit is for an administrator configuring a Linux deployment target. It is separate from the WordPress plugin. Do not upload it to the webroot. A PHP plugin cannot repair a server when PHP or WordPress cannot start. Availability still depends on the host, database and network.

1. Back up each site and test recovery. Create separate unprivileged SSH deployment identities for staging and production. Use an administrator-controlled copy of receiver.py and a root-owned configuration file outside the document root. Give the deployment account write access only to managed code directories and its private backup directory. Create that directory with mode 0700. Never grant Docker, unrestricted sudo or a general login shell to the deployment key.
2. Edit config.example.json. Provide the real WordPress root, a private existing backup directory, canonical HTTPS site address, response markers and an explicit list of existing theme or must-use plugin files. Paths are relative to the WordPress root. Only use dedicated code directories. Avoid symlinks. Configure a dynamic URL that exercises WordPress and bypasses CDN caching. The sample wp-json marker only works if the REST index is public. Customize it for your environment.
3. Install a restricted SSH authorized_keys entry for the deployment public key. Replace the paths and key before installation.

restrict,command="/usr/bin/python3 -I /opt/sitebridge/receiver.py /etc/sitebridge/staging.json" ssh-ed25519 REPLACE_WITH_THE_DEPLOYMENT_PUBLIC_KEY

4. For automatic recovery from an interrupted process, run the following via cron every minute as the same unprivileged user. The lock prevents overlap. Watch errors and disk space. Retain backups according to your policy.

* * * * * /usr/bin/python3 -I /opt/sitebridge/receiver.py /etc/sitebridge/staging.json --recover

5. Create separate GitHub staging and production branches and their protected GitHub environments. Restrict deployments to the matching branch and require approval in production. Protect workflow changes. Copy the two workflow examples to .github/workflows in Git, edit the paths to match the server allowlist and ensure the workflow for each branch exists on the default branch as well. Store SITEBRIDGE_KEY, SITEBRIDGE_KNOWN_HOSTS, SITEBRIDGE_TARGET and optionally SITEBRIDGE_PORT as environment secrets on GitHub. Verify the SSH host key independently. Use separate credentials for each environment. WordPress never needs those keys. Deploy via an administrator-controlled branch with trusted contributors only.
6. Test on a disposable staging copy. The receiver checks the existing site, snapshots only changed files, atomically replaces individual files, then probes twice. If either check fails, it restores prior files and tests the site again. Automatic recovery refuses to overwrite newer edits. The receiver handles only existing allowlisted files, at most 32 MiB in the archive. Set the delay to exceed your PHP opcode cache revalidation interval. An external failure may still require an operator.
7. A failed deployment can leave the branch ahead of the server. Use History on the sending site to roll back the last SiteBridge code commit or review and revert it in GitHub. A rollback creates a new commit and must pass through the deployment pipeline. Backups do not include uploads or the database. Use a separate tested backup service for database and plugin migrations.

This setup handles release failures, not continuous uptime monitoring. For uninterrupted service use redundant hosts, load balancer health checks and a tested failover plan. Only restore a database after reconciling newer orders and other live writes.
5.6.0 private backup recovery

Use the built recovery ZIP, which includes backup-format.php. Keep the kit on a trusted administration host outside served directories. The offline commands need PHP 8.1 or later with Sodium and zlib. They do not load WordPress, run files from a backup or connect to MySQL.

Copy a complete point directory, preserving its 32-character name and every block. Use a private working directory and a protected key file containing the original site backup key. Never pass the key on a command line, publish it in logs or place it alongside the backup. Replace POINT with the actual path. Choose new output files in a private directory.

php recover.php POINT --verify < /private/site.key
php recover.php POINT /private/rescue.sbc < /private/site.key
php recover.php POINT /private/asset.bin uploads/2026/01/photo.jpg < /private/site.key

The second command rebuilds an encrypted archive using the site backup key. Only import it on a trusted isolated WordPress installation with matching core and table prefix at another URL. Do not distribute that key. The third command extracts one plaintext file to a new .bin path. Use themes, plugins, mu, uploads or languages followed by the relative path. Inspect extracted code before installation. Do not overwrite the active site's database or newer customer transactions. If the source installation is unavailable, recover into isolation and validate before switching traffic.

Optional offsite copies

An administrator can install rclone on a trusted host and configure a dedicated remote using rclone config. Use the Drive backend for Google Drive, the S3 backend for Amazon S3 or another supported remote. Keep credentials and rclone configuration outside WordPress. Scope access to the required destination. Use a private bucket or folder, object versioning where available and separate retention. The helper needs read and write permissions to verify the destination. It never syncs deletions.

python3 -I offsite.py --latest /private/site-points drive:site-backups
python3 -I offsite.py --latest /private/site-points s3:private-bucket/site-backups
python3 -I offsite.py POINT drive:site-backups

Schedule one command on the host after the expected local backup window. Use the same dedicated user with permission to read the private folder. Capture exit status and alert on failures. The helper selects the most recent completed point when --latest is specified. It copies the encrypted index and blocks with immutable writes and checks the remote bytes by downloading them. This can incur transfer fees. The ready marker is copied last. Each remote point is self-contained and may use full storage even when local blocks are shared. The transfer check confirms byte equality. Run recover.php --verify on a retrieved point to test the key and full chain. Test restores regularly.

Retrieve a specific point with rclone copy remote:prefix/POINT_ID /private/POINT_ID into an empty private directory. Verify the result offline. A failed copy can leave partial objects. Inspect failed transfers and use a fresh destination prefix after a conflict. Never treat an old job result or a ready marker alone as proof of a usable backup.
