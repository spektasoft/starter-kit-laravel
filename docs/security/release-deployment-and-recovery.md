# Release deployment and recovery

Use this guide to deploy with `deploy.sh`. It prepares a signed release before switching the live `current` link.

## Before deployment

The host needs Bash, PHP CLI, Composer, Node/npm, OpenSSL, `sha256sum`, `unzip`, and `flock`. The deploy user must be able to create symlinks and rename files. Set the web root to `RELEASE_ROOT/current/public` and allow Laravel to write shared storage. A file manager alone cannot run this script.

Prepare the ZIP from a reviewed, clean version tag with the [release security gate](release-security-gate.md). Run it on a complete build checkout with locked Composer/npm dependencies installed:

```sh
scripts/prepare-release.sh v1.2.3 /secure/outgoing/application-v1.2.3.zip
```

Review the sibling `.checks.txt` evidence file. If any check fails, do not sign or deliver the archive. The command includes `composer.lock` and `package-lock.json` under one top-level application directory and excludes `.env`, `storage`, `vendor`, and `node_modules`. Keep the signing key on the protected build system, off the deployment host. Deliver the ZIP, signature, and trusted public key through separate channels, and install the public key where the app operator cannot replace it.

Sign the ZIP on the build system:

```sh
openssl dgst -sha256 -sign /secure/release-private.pem -out release.zip.sig release.zip
```

For a new install, create `RELEASE_ROOT/shared/.env`, `RELEASE_ROOT/shared/storage`, and `RELEASE_ROOT/releases/` with the right ownership. Keep SQLite and its WAL/SHM files outside `releases/` so they persist across deploys.

The first deploy needs a working release already linked as `current`. Install and prepare an initial release under `RELEASE_ROOT/releases/` with its dependencies, shared `.env` and `storage` links, Laravel storage link, and cached configuration. Point `current` to it, then run and confirm a protected backup before deploying:

```sh
RELEASE_ROOT=/srv/application
cd "$RELEASE_ROOT"
ln -s releases/initial current
cd current
php artisan backup:run-protected
```

Use the actual initial release directory name. Confirm the command succeeds and the archive is present in the configured destination.

### Convert an existing flat install

Rehearse on a disposable copy first. Set `RELEASE_ROOT` outside the old app directory. Then:

1. Enable maintenance mode. Run the protected backup and confirm it succeeds and the archive is present before moving files.
2. Create `shared/` and `releases/` under the release root.
3. Move the existing `.env` and complete `storage/` tree into `shared/`. Preserve files, ownership, and permissions; do not replace populated directories.
4. Move the remaining app to `releases/legacy/`. Link its `.env` and `storage` to `../../shared/.env` and `../../shared/storage`.
5. From `releases/legacy/`, clear the old cached configuration first, then clear other caches:

   ```sh
   rm -f bootstrap/cache/config.php
   php artisan config:clear
   php artisan event:clear
   php artisan route:clear
   php artisan view:clear
   ```

   Stop if a command fails. Do not run `storage:link` before clearing the old config.
6. Remove `public/storage` only if it is a symlink, then run `php artisan storage:link`. If it is a regular file or directory, stop and reconcile it first.
7. From the permanent release path, run `php artisan optimize`.
8. Point `current` to `releases/legacy` and set the web root to `current/public`.
9. Check that `.env` and `storage` resolve to shared paths, media is present, permissions are correct, and private media access is enforced. From `RELEASE_ROOT/current`, run `php artisan up`, then confirm the app and media access work. If verification fails, put the app back into maintenance mode while you recover.

The deploy script does not convert a flat install. Its first successful deploy creates the `previous` link.

## Check migrations

Migrations run while the current release is still active. Keep each migration compatible with that release: add new schema, deploy code that supports both forms, and migrate data. Before removing old schema, confirm every intended rollback release supports the contracted schema or retire those releases. Set the required migration opt-in on each deploy only after this review.

## Deploy

Set `RELEASE_PUBLIC_KEY` and `RELEASE_ROOT`. Set the migration opt-in only after reviewing compatibility:

```sh
RELEASE_PUBLIC_KEY=/etc/application/release-public.pem \
RELEASE_ROOT=/srv/application \
ALLOW_BACKWARD_COMPATIBLE_MIGRATIONS=1 \
bash ./deploy.sh /secure/incoming/release.zip /secure/incoming/release.zip.sig
```

The script verifies the signature, installs locked dependencies, and builds assets in private staging. It then moves the release into place and creates Laravel links and caches. After preparation succeeds, it runs the protected backup, enables maintenance mode, applies migrations, and switches `current`. If preparation fails, the active release stays in place. Each release has its own dependencies and assets; `.env` and `storage` are shared.

## If deployment fails

- **Signature, dependency, or asset failure:** Fix the artifact or host setup and retry. The active release stays in place.
- **Migration failure:** The old release stays active and maintenance mode stays on; some migrations may have run. Check migration status and schema before retrying. Repair forward or restore a verified backup. Code rollback does not undo migrations; an old database restore can discard newer writes. Rehearse restores in a disposable environment using the [backup runbook](../operations/backups.md).
- **App failure after activation:** If the previous release supports the current schema, switch back:

  ```sh
  RELEASE_ROOT=/srv/application bash ./deploy.sh rollback
  ```

  Rollback changes the active code only. Keep the failed release and logs until recovery is verified.

## After deployment

Check that `current` points to the intended release, the app responds, maintenance mode is off, and assets, database, and media work. Record the release digest and issues.

Before using this process on a host, rehearse it with synthetic data and a test signing key. Confirm a valid release activates, altered ZIPs and staging failures leave `current` unchanged, failed migrations can be recovered, and rollback restores compatible code. A shell rehearsal does not prove database compatibility or host behavior.
