# Disposable integration check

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
