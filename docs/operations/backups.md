# Backups and restore

Backups contain the active database and both media directories: `storage/app/public/media` and `storage/app/private/media`. By default, archives stay on the app host in `storage/app/private/<APP_NAME>`. Decide how much data loss and downtime you can accept before relying on them.

The database dump and media copy are separate operations. Pause uploads or coordinate snapshots when you need a consistent recovery point.

## Setup

Before enabling backups:

- Use SQLite, MySQL, MariaDB, or PostgreSQL. Install its dump tool (`sqlite3`, `mysqldump`, or `pg_dump`). SQL Server is not supported.
- For restores, install `7z` and the matching database client. Prepare encrypted scratch space.
- Create both media directories, grant PHP the required access, and confirm `public/storage` points to `storage/app/public`.
- Set `BACKUP_ARCHIVE_PASSWORD` in the production secret manager. Install PHP ZIP with AES-256 support and give recovery operators access to the password for every retained archive.
- For SQLite, keep the database and WAL/SHM files on persistent storage outside the release directory.
- Set `BACKUP_MAIL_TO_ADDRESS` and confirm mail delivery.

### Optional S3 copy

To keep backups local, leave the S3 settings blank. To add S3, set `BACKUP_S3_ACCESS_KEY`, `BACKUP_S3_SECRET_KEY`, `BACKUP_S3_BUCKET`, `BACKUP_S3_ROOT`, and a region (`us-east-1` by default). A region alone does not enable S3. Install `league/flysystem-aws-s3-v3`. Use an HTTPS endpoint only for an S3-compatible service; enable path-style addressing only if the provider requires it.

Use credentials limited to the backup prefix and block public access. Incomplete settings stop preflight. Backups write locally first; if S3 fails, the command fails but leaves the local archive. Align bucket lifecycle rules with app retention so they do not delete archives early.

Keep each archive password until all archives using it expire. Never put it in source control, shell history, tickets, or the archive destination. The app emails on backup failures and unhealthy storage, not on success.

### Schedule and retention

The schedule uses UTC unless `BACKUP_SCHEDULE_TIMEZONE` is set. Set `BACKUP_MAX_STORAGE_MB` based on archive size and the history you need. Its default is 5000 MB; a low limit can remove older recovery points. Retention keeps all archives for 7 days, then daily, weekly, monthly, and yearly copies for about 2.5 years.

After changing settings, refresh and inspect configuration:

```sh
php artisan config:clear
php artisan config:cache
php artisan list backup
php artisan backup:run-protected --help
```

Run a manual backup with `php artisan backup:run-protected` after the database, media, destination, and encryption settings are ready.

If your current release lacks `backup:run-protected`, make and verify a backup using that release's method and store it off-host. Rehearse the upgrade on a copy, then configure and verify protected backups before using the updated deploy script.

## Scheduler and alerts

Run Laravel's scheduler every minute on at least one app host:

```cron
* * * * * cd /var/www/application && php artisan schedule:run >> /var/log/application-scheduler.log 2>&1
```

Use your release path and an operator-managed log. `php artisan schedule:list` should show backup at 02:00 and health checks at 03:00 in the configured timezone. Hosts must share a lock-capable cache store. Create cache and lock tables if using the database cache driver.

Scheduled cleanup runs only after a full backup succeeds at every destination. Failed, partial, manual, and deploy backups do not trigger it. Backups and cleanup share a lock; overlapping runs cannot start. Configure external heartbeat monitoring too, since Laravel cannot report that its own scheduler has stopped.

`backup:run-protected` is the manual command. In production, `backup:run` also checks readiness and locks. The deploy script runs a protected backup before maintenance mode.

## Restore an archive

Practice first in a disposable environment with synthetic data. Never import into a live database or populated media directory.

### Get the archive

- In the recovery shell, set `APP_NAME` to the configured backup name. Laravel's `.env` does not automatically populate shell variables:

  ```sh
  export APP_NAME='configured application name'
  ```

- For S3 retrieval, set the configured bucket and root prefix too. The commands append `APP_NAME` to that prefix:

  ```sh
  export BACKUP_S3_BUCKET='configured bucket name'
  export BACKUP_S3_ROOT='configured root prefix'
  ```

- For an S3-compatible destination, set its configured endpoint and add `--endpoint-url "$BACKUP_S3_ENDPOINT"` to both AWS CLI commands:

  ```sh
  export BACKUP_S3_ENDPOINT='https://configured-endpoint'
  ```

- For a local copy, locate an archive under the app name and copy it to encrypted scratch space:

  ```sh
  find storage/app/private/"$APP_NAME" -maxdepth 1 -type f -name '*.zip' -print
  cp -- storage/app/private/"$APP_NAME"/ARCHIVE.zip /encrypted-scratch/ARCHIVE.zip
  ```

- For S3, use a recovery identity with read access only to the backup prefix:

  ```sh
  aws s3 ls "s3://$BACKUP_S3_BUCKET/$BACKUP_S3_ROOT/$APP_NAME/" --recursive
  aws s3 cp "s3://$BACKUP_S3_BUCKET/$BACKUP_S3_ROOT/$APP_NAME/ARCHIVE.zip" /encrypted-scratch/ARCHIVE.zip
  ```

- Keep credentials and archive passwords out of command arguments. Limit scratch access to the recovery operator.

### Prepare an empty recovery environment

Use the archived app release, an empty database, and empty media directories. Keep the app offline and limit access to the recovery operator. Do not use symlinks for the recovery root or media destinations.

Create `.restore-target` in the recovery app root. The helper checks the marker, archive, app, and empty media directories before printing the SQL dump path. It extracts files privately; `7z` prompts for the archive password:

```sh
ARCHIVE=/encrypted-scratch/ARCHIVE.zip
SCRATCH="$(mktemp -d /encrypted-scratch/restore.XXXXXX)"
RECOVERY_ROOT=/var/www/recovery
SQL_DUMP="$(scripts/restore-backup.sh prepare "$ARCHIVE" "$SCRATCH" "$RECOVERY_ROOT")" || { echo "Preparation failed; stop the restore." >&2; exit 1; }
printf 'Verified SQL dump: %s\n' "$SQL_DUMP"
```

Check the dump path against the archive listing. Confirm the recovery database is empty and the connection targets the disposable instance before importing. Use a new empty database for each retry; a failed import may leave partial data.

### Import the database and media

Choose the command for the database engine:

```sh
# SQLite
sqlite3 -bail /var/lib/laravel/restore.sqlite < "$SQL_DUMP" || { echo "SQLite import failed; stop the restore." >&2; exit 1; }

# MySQL or MariaDB (create an empty database first; -p prompts for the password)
mysql -p --database=restore_database < "$SQL_DUMP" || { echo "MySQL import failed; stop the restore." >&2; exit 1; }

# PostgreSQL (create an empty database first; psql prompts for credentials)
psql -v ON_ERROR_STOP=1 --dbname=restore_database --file="$SQL_DUMP" || { echo "PostgreSQL import failed; stop the restore." >&2; exit 1; }
```

After import, restore both media trees. The helper rechecks the archive, marker, and empty media destinations, then applies ownership and permissions. Set `APP_USER` and `APP_GROUP` to the app's service account:

```sh
APP_USER=www-data
APP_GROUP=www-data
scripts/restore-backup.sh copy-media "$ARCHIVE" "$SCRATCH" "$RECOVERY_ROOT" "$APP_USER" "$APP_GROUP"
```

- In the recovery app, create `public/storage` if it is missing, then verify that it resolves to `storage/app/public`. Do not replace an existing non-symlink path:

  ```sh
  cd "$RECOVERY_ROOT" || exit 1
  if [[ ! -L public/storage ]]; then
      if [[ -e public/storage ]]; then
          echo 'public/storage exists but is not a symlink; inspect it before continuing.' >&2
          exit 1
      fi
      php artisan storage:link || { echo 'Could not create the public storage link.' >&2; exit 1; }
  fi
  EXPECTED_PUBLIC_TARGET="$(realpath storage/app/public)" || exit 1
  ACTUAL_PUBLIC_TARGET="$(readlink -f public/storage)" || exit 1
  [[ "$ACTUAL_PUBLIC_TARGET" == "$EXPECTED_PUBLIC_TARGET" ]] || {
      echo 'public/storage points to the wrong target; stop before testing public access.' >&2
      exit 1
  }
  printf 'Public storage link verified: %s\n' "$ACTUAL_PUBLIC_TARGET"
  ```

- Point the archived app release at the restored database and media.
- Verify the seeded database record and the public and private media hashes.
- Test public media access only after confirming the `public/storage` target.
- Confirm private media is denied to unauthenticated requests and available to an authorized user.
- After verification, remove plaintext dumps and extracted files under the host's secure deletion policy. If a command fails, treat scratch files as plaintext before retrying.

## Restore exercise

The encrypted off-site restore exercise remains open. In disposable apps with synthetic data, retrieve an encrypted archive from the isolated off-site destination and use that downloaded copy for the restore. Verify the restored database record and media file hashes. Confirm private media is denied to unauthenticated requests and available to an authorized user. Record the database engine, archive timestamp, elapsed time, commands, results, and unresolved risks before closing the exercise.
