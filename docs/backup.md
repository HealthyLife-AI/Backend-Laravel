# Encrypted database backup

`php artisan db:backup` runs daily at 03:15 (Asia/Hebron). It dumps the whole database with a pure-PHP dumper
(`ifsnop/mysqldump-php`, no `mysqldump` binary needed), gzips it, encrypts it with AES-256-GCM and sends it to a
Telegram chat as `healthylife-YYYYMMDD-HHMM.sql.gz.enc`. The caption holds only the date, compressed size, table
count and the SHA-256 of the encrypted file. Nothing unencrypted leaves the server.

It needs the real cron entry (`php artisan schedule:run` every minute, already in `app.json`): unlike the other
jobs it is not self-triggered from API requests.

## Settings (Dokku config)

| Variable | Meaning |
|---|---|
| `BACKUP_PASSPHRASE` | At least 16 characters. **Not** `APP_KEY`. Keep a copy in a password manager away from the server; without it a backup cannot be opened. |
| `BACKUP_TELEGRAM_BOT_TOKEN` | Bot token from @BotFather. |
| `BACKUP_TELEGRAM_CHAT_ID` | Chat (or channel) the bot is a member of. |

**Store with the passphrase (BE-06).** Keep `APP_KEY` and `JWT_SECRET` in the same password-manager entry as
`BACKUP_PASSPHRASE`. A restored database is not enough without them: `APP_KEY` decrypts the encrypted columns
(for example a report's storage `path`) and every medical report file; without `JWT_SECRET` every app and
dashboard session is signed out.

If any is missing the command exits non-zero and dumps and sends nothing. The last outcome is visible under
`jobs.backup` in `GET /api/v1/system/scheduler-status`; failures are also reported to Sentry (stage only, no data).
Telegram refuses bot uploads above 50 MB: the command fails clearly before that (the database is about 7 MB today).

## Restore

1. Download the `.sql.gz.enc` file from the Telegram chat. Optionally check `sha256sum file.enc` against the caption.
2. Decrypt (any machine with this repo and PHP; the passphrase is prompted if `BACKUP_PASSPHRASE` is not set):

   ```
   php artisan db:backup-decrypt healthylife-20261029-0315.sql.gz.enc --out=backup.sql.gz
   ```

   A wrong passphrase or a damaged file fails with an error and writes nothing.
3. Unzip: `gunzip backup.sql.gz` (gives `backup.sql`).
4. Import into a **fresh** MySQL 8 database:

   ```
   mysql -u root -p -e "CREATE DATABASE healthylife_restore CHARACTER SET utf8mb4"
   mysql -u root -p --default-character-set=utf8mb4 healthylife_restore < backup.sql
   ```

5. Point a local copy of the app at it (`DB_DATABASE=healthylife_restore`) and run `php artisan migrate:status`:
   every migration should show `Ran`. Run `php artisan migrate` only if the backup predates a newer deploy.
6. Spot-check row counts (`users`, `subscribers`, `meal_plans`) against production before relying on it.

## Medical report files (`reports:backup`)

The database dump holds the report rows, not the files. `php artisan reports:backup` runs daily at 03:45
(Asia/Hebron) with the same three settings and sends each report file not yet sent, one Telegram document per file,
named `report-{id}.enc`. The file is sent as stored (already encrypted with `APP_KEY`) and encrypted again with
`BACKUP_PASSPHRASE` in the format below, so opening it needs both. The caption holds only the id and the SHA-256.
A sent report gets `patient_reports.backed_up_at`, so each file is sent once; a failed upload stops the run and the
rest are sent the next night. Purged files are skipped. It does nothing while `MEDICAL_REPORTS_ENABLED` is off.
The last outcome is under `jobs.reports_backup` in `GET /api/v1/system/scheduler-status`.

Copies in the chat are not removed when a patient deletes a report or their account, the same as the database
backups: delete them from the chat by hand when that matters.

## File format (to decrypt without this app)

`"HLBK"` (4) | version `1` (1) | PBKDF2 iterations, big-endian uint32 (4) | salt (16) | IV (12) | GCM tag (16) | ciphertext.
Key: PBKDF2-HMAC-SHA256(passphrase, salt, iterations, 32 bytes). Cipher: AES-256-GCM; the first 37 bytes
(magic through IV) are the additional authenticated data. The plaintext is a gzip of the SQL dump.

## Restoring medical report files (`reports:restore`)

After the database is restored (with the same `APP_KEY`):

1. Download the `report-{id}.enc` documents from the backup chat into one folder.
2. Run `php artisan reports:restore /path/to/folder` (the passphrase is prompted if `BACKUP_PASSPHRASE` is not set).

Each file is written to its report's path only if it decrypts with the passphrase, opens with the current `APP_KEY`
and matches the report's SHA-256. Files already on the disk are kept unless `--force` is passed; ids with no report
row, or whose file was purged, are skipped. The command prints the counts and exits non-zero if any file failed.

## Tests

`tests/Feature/Backup/DatabaseBackupTest.php`; report files: `tests/Feature/Backup/ReportFilesBackupTest.php` and `tests/Feature/Backup/ReportFilesRestoreTest.php`. The dump-to-restore round trip needs a real MySQL/MariaDB and is
skipped unless `BACKUP_TEST_MYSQL=host:port:user:password` is set (the user must be able to create databases).
