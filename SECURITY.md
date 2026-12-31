# Security policy

Use the most recent reviewed build and read its test limitations. Earlier development snapshots are retained for reference. There is no independent security certification.

## Private reporting

Use **Security → Report a vulnerability** in this repository when available. If private reporting is unavailable, ask the maintainer to enable it without posting any technical details. Never put sensitive reports in a public issue, pull request or fork.

Include the affected version, PHP and WordPress versions, required permissions, impact and a minimal reproduction with synthetic data. Omit tokens, private keys, personal information, archives and real site URLs. Coordinate disclosure with the maintainer.

## Deployment boundaries

- Trust only administrators authorized to manage the entire installation. Use HTTPS and separate credentials and salts per site.
- Protect the private website repository and deployment branches. Review code, workflow changes and GitHub App permissions. A code pull or archive restore can install executable files.
- Keep staging isolated. Disable real payments and outbound messages. Keep a separately tested recovery path outside WordPress.
- Protect backups and rollback tables like the original database. Keep encryption keys separate. Signed offline content is readable.
- If access is compromised, pause deployments, revoke trust on the receiving site and revoke GitHub installations and exposed credentials. Review changes from a trusted host before restoring.
