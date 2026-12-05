# Production Backup and Restore Runbook

Backups contain the active Laravel database and both media roots: `storage/app/public/media` and `storage/app/private/media`. The private local disk is the default and stores archives under `storage/app/private/<APP_NAME>` on the same host. Configure optional S3 storage for an off-site copy. The service owner must define recovery point and recovery time objectives.

## Setup

Before enabling backups, confirm these prerequisites:

- Use SQLite, MySQL, MariaDB, or PostgreSQL as Laravel's active connection; SQL Server is not supported by the locked dumper. Install `sqlite3`, `mysqldump`, or `pg_dump` for the selected engine.
- For restores, install `7z`, the matching database client, and provide encrypted scratch space for extracted files.
- Create both media directories, grant PHP read access and required upload write access, and confirm `public/storage` points to `storage/app/public`.
- In production, set `BACKUP_ARCHIVE_PASSWORD` and install PHP ZIP with AES-256 support. Keep the password in the deployment secret manager and available to authorized recovery operators for every retained archive.
- For SQLite, keep `DB_DATABASE` and any WAL/SHM files on persistent storage outside the immutable release directory. Configure the path explicitly so it is shared across releases.
- Set `BACKUP_MAIL_TO_ADDRESS` to an operator mailbox and verify mail delivery.

The database dump and local media copy are not one atomic snapshot. Pause uploads or coordinate database and storage snapshots when you need a consistent recovery point.

### Optional S3 destination

Leave `BACKUP_S3_ACCESS_KEY`, `BACKUP_S3_SECRET_KEY`, `BACKUP_S3_BUCKET`, `BACKUP_S3_ROOT`, and `BACKUP_S3_ENDPOINT` blank for local-only backups. To add an off-site copy, set the access key, secret key, bucket, unique root prefix, and a non-empty region (`us-east-1` by default). Set an endpoint only for an S3-compatible service and use HTTPS; enable path-style addressing only if the provider requires it. Install `league/flysystem-aws-s3-v3`.

Use credentials scoped to the configured prefix and block public access. The app enforces private object visibility. Partial S3 configuration fails preflight and reports missing settings. With complete settings, each backup writes locally first and then to S3; an S3 failure fails the command but preserves the local archive. Monitoring, backups, and retention use the same configured destinations. Align bucket lifecycle rules with application retention so they do not delete retained archives early.

Keep each archive password until all archives encrypted with it expire. Do not store it in source control, command history, ticket comments, or the archive destination. Successful backup mail is disabled; failures, cleanup errors, and unhealthy backups use the configured operator mailbox.

Set `BACKUP_SCHEDULE_TIMEZONE` to the timezone used for the daily schedule. The default is UTC. Set `BACKUP_MAX_STORAGE_MB` after measuring archive sizes and the expected retained history. Its current default is 5000 MB for both health monitoring and age-based cleanup; the package keeps the newest archive, but a low cap can remove older recovery points. The current retention tiers keep all archives for 7 days, one per day for 16 more days, one per week for 8 more weeks, one per month for 4 more months, and one per year for 2 more years.

After changing environment values, refresh Laravel's cached configuration and check it before enabling the scheduler:

```sh
php artisan config:clear
php artisan config:cache
php artisan list backup
php artisan backup:run-protected --help
```

These commands list the backup commands and options without starting a backup. Use the protected command for an actual run only after the database, required media roots, destination, and encryption settings are ready.

Run a manual protected backup with:

```sh
php artisan backup:run-protected
```

## First upgrade to protected backups

If your installed release lacks `backup:run-protected`, first create and verify a database and media backup with that release's documented method and keep it outside the host. Rehearse the upgrade on a copy, install compatible code and dependencies, configure and verify the protected command and encryption, then switch to the updated deploy script; later deployments keep the protected pre-deploy backup gate.

## Scheduler and alerts

Run Laravel's scheduler every minute on at least one application host:

```cron
* * * * * cd /var/www/application && php artisan schedule:run >> /var/log/application-scheduler.log 2>&1
```

Use the real release path and an operator-managed log destination. `php artisan schedule:list` must show the protected backup daily at 02:00 and health monitoring daily at 03:00 in `BACKUP_SCHEDULE_TIMEZONE`. The successful scheduled full backup runs retention cleanup immediately afterward under the same shared backup lock. Production hosts must share a lock-capable cache store, such as the configured shared database or Redis store. Create the cache and cache-lock tables before using the database cache driver.

Cleanup runs only after a successful scheduled full backup, after all selected destinations succeed. It uses the same destination list as backup creation and stays under the backup lock, so an overlapping manual or deploy run cannot start while either archive creation or cleanup is active. Failed, partial, manual, and deploy backups do not run scheduled cleanup. The package's backup and cleanup failure events send their configured single mail alerts. Scheduled preflight and lock failures send one actionable alert from the protected command. The package's direct `backup:run` command also checks readiness and locks in production; use `backup:run-protected` for manual runs. The deploy script runs the protected command before maintenance mode.

The Laravel scheduler cannot alert if the scheduler itself stops. The service owner must configure an external heartbeat or scheduler process check and alert an on-call operator when the heartbeat is late. The external check must not depend on Laravel mail or the Laravel scheduler.

## Release ordering

Before enabling production backups, verify database persistence, local storage capacity and permissions, encryption support, mail delivery, the external scheduler heartbeat, and the operator's archive-password access. If S3 is enabled, also verify bucket credentials and private object behavior. Run a disposable restore exercise first.

During deployment, keep `backup:run-protected` before maintenance mode and migration. Do not enable production backup scheduling with a SQLite file inside an immutable release directory. Deploy schema-compatible application code and media handling before relying on a new archive for recovery. An archive restores data; it does not restore the application release or its dependencies. See the [release deployment and recovery runbook](../../security/release-deployment-and-recovery.md) for staged code activation and rollback.

## Select and download an archive

Choose a known archive timestamp. Set `APP_NAME` to the application's configured backup name. For a local archive, find the file under that app name and copy it to encrypted scratch space:

```sh
find storage/app/private/"$APP_NAME" -maxdepth 1 -type f -name '*.zip' -print
cp -- storage/app/private/"$APP_NAME"/ARCHIVE.zip /encrypted-scratch/ARCHIVE.zip
```

When S3 is enabled, use an authorized recovery identity with read access only to the backup prefix. List objects and select a known archive timestamp:

```sh
aws s3 ls "s3://$BACKUP_S3_BUCKET/$BACKUP_S3_ROOT/$APP_NAME/" --recursive
aws s3 cp "s3://$BACKUP_S3_BUCKET/$BACKUP_S3_ROOT/$APP_NAME/ARCHIVE.zip" /encrypted-scratch/ARCHIVE.zip
```

For a compatible endpoint, add the endpoint URL from the secret manager to the AWS CLI command. Do not place credentials or archive passwords in shell arguments. Use an encrypted scratch filesystem with access limited to the recovery operator.

## Restore database and media

Create an empty database and ordinary empty media directories in a disposable or approved recovery environment that matches the archived application release. Create both media directories before starting; do not use symlinks for the recovery root or either media destination. Keep the instance offline and give the restore operator exclusive access until verification is complete. Never import over a live database or populated media directory. Record the archive timestamp, database engine, command outputs, elapsed time, and the hashes and row values used for verification.

Use a new scratch directory and a disposable recovery instance whose database and media targets are confirmed empty. Create a `.restore-target` marker in the recovery application root before continuing. Never point these commands at production. The tracked helper keeps extracted files private and checks the archive, marker, application, and both canonical empty media destinations before it prints the SQL dump path. `7z` prompts for the archive password:

```sh
ARCHIVE=/encrypted-scratch/ARCHIVE.zip
SCRATCH="$(mktemp -d /encrypted-scratch/restore.XXXXXX)"
RECOVERY_ROOT=/var/www/recovery
SQL_DUMP="$(scripts/restore-backup.sh prepare "$ARCHIVE" "$SCRATCH" "$RECOVERY_ROOT")" || { echo "Preparation failed; stop the restore." >&2; exit 1; }
printf 'Verified SQL dump: %s\n' "$SQL_DUMP"
```

Confirm the printed SQL dump path against the archive listing. Before importing, confirm that the selected recovery database is empty with the matching engine's inspection tool and that the connection points to the disposable recovery instance. A failed preparation must stop before import. Each import command exits the shell on failure, before `copy-media`; an import may leave partial data, so use a fresh disposable database for a retry.

```sh
# SQLite
sqlite3 -bail /var/lib/laravel/restore.sqlite < "$SQL_DUMP" || { echo "SQLite import failed; stop the restore." >&2; exit 1; }

# MySQL or MariaDB: create an empty database first; -p prompts for the password.
mysql -p --database=restore_database < "$SQL_DUMP" || { echo "MySQL import failed; stop the restore." >&2; exit 1; }

# PostgreSQL: create an empty database first, then let psql prompt for credentials.
psql -v ON_ERROR_STOP=1 --dbname=restore_database --file="$SQL_DUMP" || { echo "PostgreSQL import failed; stop the restore." >&2; exit 1; }
```

The commands above are templates, not proof that a restore has succeeded. After import, restore both media trees while preserving relative names. The `copy-media` command rechecks the archive paths, recovery marker, and both empty canonical destinations immediately before copying, then applies ownership and permissions. Set `APP_USER` and `APP_GROUP` to the recovery application's service account:

```sh
APP_USER=www-data
APP_GROUP=www-data
scripts/restore-backup.sh copy-media "$ARCHIVE" "$SCRATCH" "$RECOVERY_ROOT" "$APP_USER" "$APP_GROUP"
```

Adjust the public media group only if the web server needs read access. Recreate the `public/storage` symbolic link with `php artisan storage:link` if it is missing.

Point a matching release at the restored database and media roots. Verify the seeded record, its public and private media links, and file hashes through the restored application. Confirm an unauthenticated request cannot read private media and an authorized request can. Treat scratch contents as plaintext if a command fails; remove them under the host's secure deletion policy before retrying. Remove plaintext extracted files and database dumps after verification is complete.

## Restore exercise

The starter kit's encrypted off-site restore exercise remains open. Run it in disposable source and recovery apps with synthetic data and an isolated S3-compatible destination. Restore the database and both media roots, compare the seeded record and file hashes, and verify public access plus denied unauthenticated and successful authorized private access. Record the engine, archive timestamp, elapsed time, commands, results, and unresolved risks in the ticket before closing it.
