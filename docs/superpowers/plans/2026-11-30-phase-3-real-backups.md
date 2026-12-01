# Phase 3: real backups

Gap report §7. Before this phase `RunBackupJob` marked a backup "completed" and invented a storage path
without dumping or uploading anything, and `RestoreBackupJob` only touched the row.

## Backup run (RunBackupJob → BackupRunner)
1. One bash script over SSH (`runScript`, root, removed afterwards; per-server lock), `set -euo pipefail`,
   `umask 077`, work dir under /var/backups/upentra removed by a trap:
   - database: `mysqldump --single-transaction --routines --triggers` or `pg_dump --clean --if-exists --no-owner`,
     piped to gzip; files: tar.gz of /etc/nginx, /etc/supervisor and /home/upentra/apps (node_modules excluded).
   - `gzip -t` integrity check.
   - Encryption (schedule option, on by default): `openssl enc -aes-256-cbc -pbkdf2 -iter 200000` with a random
     per-destination key stored encrypted (APP_KEY) on the destination row.
   - Upload with `curl --aws-sigv4` (S3, R2, B2 or custom S3 endpoint; credentials in a 0600 curl config file,
     never on the command line). Prints size, sha256 and md5.
2. The panel verifies independently: a signed HEAD request from the panel must find the object with the same size,
   and the same MD5 when the ETag is an MD5. Only then: status `completed`, `verified_at`, checksum stored.
   Anything else: `failed` with the reason.

## Restore (RestoreBackupJob → BackupRestorer)
Only verified backups. The server downloads the object, checks sha256, decrypts, `gzip -t`, then:
database → imports into the same database (mysql / psql ON_ERROR_STOP); files → extracts into
/var/backups/upentra/restores/<backup ulid>/ (never over live files) and reports the path.
Status and message stored on the backup.

## Retention
`RunScheduledBackups` deletes expired objects from the bucket (signed DELETE) before deleting the row; if the
delete fails the row stays and is retried next run.

## Destinations
- Endpoint rules: R2 and custom need an https endpoint, B2 needs an endpoint or region; endpoint hosts must
  resolve to public addresses only (no SSRF into private networks), checked on save and before each request.
- Saving a destination checks the credentials: PUT then DELETE of a small object under `upentra-check/`.

## Data fix
Rows that were marked completed by the old simulated job have no checksum; the migration marks them failed with
"Recorded before real backups existed; nothing was uploaded."

## Not in this phase
Backup-failure notifications, multipart upload for archives over 5 GB (S3 single PUT limit; the run fails
with a clear message), restore of files over live paths, download links.
