# Release deployment and recovery

This runbook is for operators deploying this Laravel application with `deploy.sh`. It stages releases, keeps code and dependencies together, and switches the active release only after preparation succeeds.

## Before deployment

### Confirm the host can run the deploy script

The host needs a shell-capable environment, such as SSH, a hosting Terminal, or a deployment runner. SSH itself is not required if another approved shell runner is available.

- [ ] Confirm Bash, PHP CLI, Composer, Node/npm, OpenSSL, `sha256sum`, `unzip`, and `flock` are available to that runner.
- [ ] Confirm the deployment user can create symlinks and rename files under the release root.
- [ ] Set the web server document root to `RELEASE_ROOT/current/public` and confirm it can read release files and write shared Laravel storage.

File Manager alone cannot run this script. Prebuilding dependencies and assets elsewhere does not remove its Composer, npm, PHP CLI, and shell requirements. Use a separate, rehearsed deployment process for file-upload-only hosts; manual file replacement does not provide this script's staged activation and rollback behavior.

If the host does not allow the required document root or symlinks, stop and choose a compatible deployment design before changing a live installation.

### Prepare and sign the release artifact

- [ ] Build the ZIP from a reviewed commit with the committed `composer.lock` and `package-lock.json`.
- [ ] Put the application source under exactly one top-level directory.
- [ ] Exclude `.env`, runtime `storage`, `vendor`, and `node_modules`; the script installs locked dependencies and builds assets in the staged release.
- [ ] Keep the signing private key off the application host and out of CI logs.
- [ ] Deliver the ZIP, detached signature, and trusted public key through separately controlled channels. Install the public key where the application operator cannot replace it.

The detached signature authenticates the exact ZIP bytes. Create its SHA-256 signature on the release-building system:

```sh
openssl dgst -sha256 -sign /secure/release-private.pem -out release.zip.sig release.zip
```

### Initialize the release layout

- [ ] For a new installation, create the release root with `shared/.env` and `shared/storage`, preserving appropriate ownership and permissions. For a flat-install conversion, populate those shared paths by following the ordered steps below instead of creating empty replacements.
- [ ] Keep `DB_DATABASE` and any SQLite WAL/SHM files on persistent storage outside `releases/` so they survive deployments.
- [ ] For an existing flat installation, rehearse the conversion on a disposable copy before scheduling production maintenance.

Convert a flat installation in this order. Put `RELEASE_ROOT` outside the legacy application directory so the move does not put the release tree inside itself:

1. Schedule maintenance and make and verify a protected backup.
2. Create `RELEASE_ROOT/shared/` and `RELEASE_ROOT/releases/`.
3. Move the existing `.env` to `RELEASE_ROOT/shared/.env`, then move the entire existing `storage/` tree—including public and private media—to `RELEASE_ROOT/shared/storage/`. Preserve contents, ownership, and permissions; do not replace populated shared directories.
4. Move the remaining application into `RELEASE_ROOT/releases/legacy/`. Create relative symlinks from `releases/legacy/.env` to `../../shared/.env` and from `releases/legacy/storage` to `../../shared/storage`.
5. From `releases/legacy/`, remove the old cached configuration before running Artisan so Laravel does not load paths from the flat installation. Then clear the remaining optimized caches:

   ```sh
   rm -f bootstrap/cache/config.php
   php artisan config:clear
   php artisan event:clear
   php artisan route:clear
   php artisan view:clear
   ```

   Stop if any command fails. Do not run `storage:link` while the old configuration cache remains.
6. From `releases/legacy/`, remove `public/storage` only if it is an existing symlink, then regenerate it with `php artisan storage:link`. If the path is an ordinary file or directory, stop and reconcile its contents before changing it.
7. Rebuild optimized caches from the permanent release path with `php artisan optimize`. Stop if the command fails.
8. Create `RELEASE_ROOT/current` as a relative symlink to `releases/legacy`, then point the web server document root to `current/public`.
9. Verify `.env` and storage resolve to the shared paths, public storage resolves to `shared/storage/app/public`, existing public and private media are present, and ownership and permissions are correct. Confirm public access and private-media authorization before ending maintenance.

The script does not convert a flat installation automatically. The first successful deployment creates the `previous` symlink.

### Review database changes

- [ ] Confirm every migration is compatible with the currently active release, which remains active while migrations run.
- [ ] Use an expand-and-contract sequence: add compatible schema, deploy code that supports both forms, migrate data, then remove old schema in a later release after rollback is no longer needed.
- [ ] Set the explicit migration opt-in only after this review; the script requires it for every deployment.

## Deploy

- [ ] Set `RELEASE_PUBLIC_KEY` and `RELEASE_ROOT` to the trusted public key and initialized release root.
- [ ] Set the migration opt-in only after completing the compatibility review.

```sh
RELEASE_PUBLIC_KEY=/etc/application/release-public.pem \
RELEASE_ROOT=/srv/application \
ALLOW_BACKWARD_COMPATIBLE_MIGRATIONS=1 \
bash ./deploy.sh /secure/incoming/release.zip /secure/incoming/release.zip.sig
```

The script verifies the signature before extraction, validates the archive and lockfiles, installs dependencies, and builds assets in private staging. It moves the release to its permanent path before generating Laravel's storage link and caches, then verifies those paths resolve to the new release and shared storage. Only after preparation succeeds does it run the protected pre-deployment backup, enable maintenance mode, apply migrations, and atomically switch `current`. A failure before activation leaves the active release in place. Each release keeps its own `vendor/` and built assets; `.env` and `storage` are shared.

## If deployment fails

- **Signature, dependency, or asset-build failure:** The active release stays in place. Review the error and retry only after correcting the artifact or environment.
- **Migration failure:** The old release stays active and maintenance mode remains enabled. Earlier migrations may have applied, so inspect migration status and schema before retrying. Repair the database forward or restore a verified backup if data recovery is needed. Do not assume code rollback reverses database changes; restoring an older database can discard later writes. Follow the [backup restore runbook](../docs/operations/backups.md) in a disposable recovery environment first.
- **Application failure after activation:** Confirm the previous release is compatible with the current schema, then switch to its code and matching dependencies:

  ```sh
  RELEASE_ROOT=/srv/application bash ./deploy.sh rollback
  ```

  Rollback changes the active release pointer; it does not reverse migrations or restore database contents. Keep the failed release and logs until recovery is verified and the incident review is complete.

## After deployment

- [ ] Confirm `current` points to the intended release.
- [ ] Confirm the application responds, maintenance mode is off, assets load, and database and media behavior is correct.
- [ ] Record the release digest and operational issues in the deployment record.

Before adopting the workflow on a host, rehearse it in a disposable environment with synthetic data and a test signing key:

- [ ] A valid artifact activates.
- [ ] An altered ZIP is rejected without changing `current`.
- [ ] A staging failure preserves the active release.
- [ ] A failed migration leaves the application recoverable.
- [ ] Rollback restores matching code and dependencies.
- [ ] Record commands, tool versions, results, and unresolved risks.

A synthetic shell exercise alone does not prove database compatibility or target-host behavior.
