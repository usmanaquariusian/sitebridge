# Disposable integration check

## Optional WooCommerce rehearsal

Use the same isolated CLI database setup below with a clean WordPress core supported by your WooCommerce package. Create a disposable database named after a new base matching `sbt_[a-f0-9]{12}` with suffix `_b`. Run `php tests/integration.php store-init BASE CORE_PATH REPO_PATH`. Copy the trusted WooCommerce plugin into the new system temporary folder `BASE_b/plugins/woocommerce`. Run the same command with `store-install`, then `store`, in separate PHP processes to load the newly installed roles and tables. The test creates synthetic products, customers and orders. Drop that database and remove only its disposable temporary folder when done. No store package is distributed here.

## Production confirmation fixture

Use the disposable database procedure below with a compatible WordPress core. Run `factor-init` instead of `store-init`, place the official Two-Factor plugin in `BASE_b/plugins/two-factor` and run `factor` in a fresh PHP process. The fixture enrolls a throwaway account and checks a fresh confirmation, rejection of reuse and the retry limit. Only use an isolated installation. The plugin ZIP does not include the provider.

## Automation

The disposable runner exercises GitHub events and mocked notifications on both editions. The full edition also uses simulated GitHub responses for branch switching, production checks and a second administrator. Run with SB_CHECK_WORKFLOWS=1 on a Linux host with Ruby, YAML and Bash to parse both generated workflows and check shell syntax. No deployment scripts are executed.

## Developer tools

Run `python tests/check-status.py` for the pipeline client and `python tools/preview.py --smoke` for an isolated Docker install, WP-CLI status and homepage test. The two-edition WordPress suite includes tests/developer.php for REST access, site isolation, stale IDs and content apply and rollback.

## Both 6.0.0 ZIPs

The backup fixture covers restricted access, scheduled execution without a logged-in user, incremental storage, corruption and wrong-key rejection, selective restore, newer edits, retention and independent snapshots. The ZIP runner extracts the recovery kit and invokes it without WordPress. For a local offsite test with rclone installed, run `python tests/check-offsite.py`. It uses a temporary local remote and no cloud account.

The reference fixture checks linked blocks, serialized URL lengths, an ACF field stub, rejected metadata changes, display values, widget preservation and automatic recovery after a failed probe.

The synchronization fixture exercises paired hashes, different featured image IDs, independent edits on both sites, stale and missing decisions, converging edits, deleted pages and clearing a first baseline.

The target fixture exercises Home, unavailable comparisons, conflict pauses, the content batch limit, timeline privacy, clearing and retention. Full-edition verification also tests simulated GitHub failures, successful pull, the matching restore point and undo. Run the separate software fixture for the plugin update and recovery timeline.

Build with `python build.py`. Download [WordPress 6.5](https://wordpress.org/wordpress-6.5.zip) for the isolated CLI fixture. The runner verifies a pinned SHA-256 before extraction. Select a disposable database server on loopback. Set SB_TEST_USER, SB_TEST_PORT and SB_TEST_PASSWORD in the environment. The account needs privileges to create and drop random test databases. Never point tests at application credentials or a production server.

Run `python tests/check-wordpress.py /path/to/wordpress-6.5.zip`. Each edition runs fresh restore and populated replacement with undo in separate pairs of random databases. The script removes its databases and temporary files. Actions repeats the suite on MySQL 8.4 and MariaDB 11.4 before the required build can pass.

For 5.3.2, run the standard matrix below with MySQL and MariaDB. Test the minimum declared WordPress core separately. The fixture checks uploaded-path rejection, invalid positions, write verification and protection of concurrent edits. Run the stream test with PHP 8.1 or newer to check both formats.

For the optional large test, provision at least 24 GiB of free temporary space and use a fresh random base and two disposable databases as below. Set SB_LARGE_TEST=1 and SB_MIGRATION_ONLY=1 for the entire run. Use PHP with a 128 MiB limit and run source, target, large and verify in that order. The test writes a synthetic 5 GiB file, uploads the encrypted archive in 4 MiB fragments and verifies the recovered file against its SHA-256. Remove only this fixture's files and databases. Clear both environment variables before standard tests. Do not use large mode on shared production storage.

See [5.3.1 verification](../docs/testing-5.3.1.md) for the packaged ZIP, multipart checks, and Plugin Check comparison.

For 5.3.0 and later, the target phase also includes guide.php. Run both the fresh and populated sequences with the selected PHP binary for MySQL and MariaDB. The tests use the source plugin from this repository. Test the built ZIP separately via Plugins → Upload Plugin and confirm the one-time setup link, saved checklist and selected GitHub scope.

Run python tests/check-receiver.py for portable receiver tests and python tests/check-stream.py for the download test. The former does not run a Linux server or contact a website.

For a directory check, install Plugin Check and activate the packaged SiteBridge build on a disposable single site. Under Tools → Plugin Check choose SiteBridge, select the Plugin Repo category and run it. Repeat with all standard categories. Capture the version, environment, counts and limitations. See [the 5.3.0 results](../docs/testing-5.3.0.md).


For the optional WordPress installer test use a new random base and an empty _b database. Copy only wp-admin, wp-includes and wp-settings.php into the local temporary directory named RANDOM_BASE_core. Never symlink these or use a running site as the root. Set SB_TEST_SOFTWARE=1 and invoke target with this disposable core path. The fixture uses a synthetic plugin, simulated WordPress.org metadata and a local ZIP. It verifies source approval, signed release receipt, version checks, install, automatic and manual file recovery. Clear the variable and remove the disposable test files and database afterwards.

Set SB_MIGRATION_ONLY=1 to stop after migration verification. SB_TEST_PORT can select a local database server per invocation. Use the same server for source and its _a database, and the destination server for all _b modes. Never use application databases for fixtures.

The expanded 5.1.5 compatibility matrix used a temporary variation of the fixture. Set the table prefix and literal SQL table references to shop7_, change the source URL to https://local.test/subdir and the theme slug to test-theme, and include a sample active plugin, a zero-byte media file and a nested serialized option with multilingual text. Check the active plugin file, empty file size, text and rewritten URL in both populated and verify modes. The release matrix is in sitebridge.md.

Run only on a dedicated local test server. The CLI fixture installs two throwaway WordPress sites. It creates temporary content under the system temp directory, simulates web requests, generates an ephemeral GitHub signing key and exercises file and database changes. It uses mocked GitHub and health responses. It does not authorize a real app or prove production delivery.

1. Supply WordPress core, PHP CLI with mysqli, OpenSSL, Sodium and zlib, and local MySQL. Use a dedicated database account with privileges limited to two empty test databases. Export SB_TEST_USER and SB_TEST_PASSWORD for the process. On Windows set OPENSSL_CONF to your OpenSSL configuration path if needed.
2. Pick a random base name of the form sbt_ followed by 12 lower-case hexadecimal characters. Create empty databases by appending _a and _b to that name. Do not reuse existing databases or directories.
3. For each mode in order (source, target, restore, verify), run the following from the repository root, replacing the three placeholder arguments.

```text
php tests/integration.php MODE RANDOM_BASE /absolute/path/to/wordpress /absolute/path/to/sitebridge
```

For the existing-site test use a second fresh pair of disposable databases. Run source, target, populated and undo in that order. This covers versioned recovery, destination-only tables, overwritten files and failure rollback.

4. Require a zero exit code for each invocation. Confirm the fixture rejects incorrect keys, interrupted uploads, occupied destinations, unapproved production pulls, unhealthy sites and changed files. Inspect the restored data and file rollback results. Remove only these throwaway databases and the matching temporary directories and .sbc file afterwards.
