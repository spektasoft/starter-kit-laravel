#!/usr/bin/env bash

set -Eeuo pipefail
umask 027

usage() {
    cat <<'EOF'
Usage:
  RELEASE_ROOT=/srv/app \
  RELEASE_PUBLIC_KEY=/etc/app/release-public.pem \
  ALLOW_BACKWARD_COMPATIBLE_MIGRATIONS=1 \
    bash ./deploy.sh RELEASE.zip RELEASE.zip.sig
  RELEASE_ROOT=/srv/app bash ./deploy.sh rollback

RELEASE.zip.sig must be an OpenSSL SHA-256 detached signature of RELEASE.zip.
RELEASE_ROOT contains shared/, releases/, and the current symlink. Before the
first deployment, create shared/.env and shared/storage, then create the
current symlink to the existing application release. Each successful
deployment records the former current release in previous.

Migrations run against the current database before activation. Set the explicit
opt-in only when every migration in this artifact is backward-compatible with
the currently active code and the documented database recovery procedure is
available.
EOF
}

fail() {
    printf 'deploy: %s\n' "$1" >&2
    exit 1
}

rollback_release() {
    local root="${RELEASE_ROOT:-}" current previous releases active target next_link previous_link
    [[ -n "$root" && "$root" == /* && -d "$root" && ! -L "$root" ]] || fail 'RELEASE_ROOT must be an existing absolute directory'
    command -v php >/dev/null 2>&1 || fail 'required command is missing: php'
    command -v flock >/dev/null 2>&1 || fail 'required command is missing: flock'
    root="$(cd "$root" && pwd -P)"
    exec 9>"$root/.deploy.lock" || fail 'cannot open deployment lock'
    flock -n 9 || fail 'another deployment is already running'
    current="$root/current"
    previous="$root/previous"
    releases="$root/releases"
    [[ -d "$releases" && ! -L "$releases" ]] || fail 'releases directory is missing or invalid'
    [[ -L "$current" && -L "$previous" ]] || fail 'current and previous must both be release symlinks'
    active="$(readlink -f -- "$current")" || fail 'cannot resolve current release'
    target="$(readlink -f -- "$previous")" || fail 'cannot resolve previous release'
    case "$active" in "$releases"/*) ;; *) fail 'current points outside the releases directory' ;; esac
    case "$target" in "$releases"/*) ;; *) fail 'previous points outside the releases directory' ;; esac
    [[ -d "$active" && -f "$active/artisan" ]] || fail 'current release is missing or invalid'
    [[ -d "$target" && -f "$target/artisan" ]] || fail 'previous release is missing or invalid'
    [[ "$active" != "$target" ]] || fail 'previous already points to the current release; no rollback is available'
    echo "Enabling maintenance mode on $(basename "$active")..."
    (cd "$active" && php artisan down) || fail 'could not enable maintenance mode before rollback'
    next_link="$root/.current.rollback.$$"
    ln -s -- "releases/$(basename "$target")" "$next_link" || {
        (cd "$active" && php artisan up) || true
        fail 'cannot prepare rollback symlink'
    }
    if ! mv -Tf -- "$next_link" "$current"; then
        rm -f -- "$next_link"
        (cd "$active" && php artisan up) || true
        fail 'cannot switch to previous release; current release remains active'
    fi

    if ! (cd "$current" && php artisan up); then
        echo 'Rollback target could not leave maintenance mode; restoring the former release.' >&2
        next_link="$root/.current.restore.$$"
        if ln -s -- "releases/$(basename "$active")" "$next_link" && mv -Tf -- "$next_link" "$current"; then
            (cd "$current" && php artisan up) || printf 'deploy: former release could not leave maintenance mode\n' >&2
        else
            rm -f -- "$next_link"
            printf 'deploy: could not restore the former release; maintenance mode remains enabled\n' >&2
        fi
        fail 'rollback activation failed'
    fi

    previous_link="$root/.previous.next.$$"
    if ln -s -- "releases/$(basename "$active")" "$previous_link" && mv -Tf -- "$previous_link" "$previous"; then
        echo "Rolled back to $(basename "$target"); $(basename "$active") is now previous."
    else
        rm -f -- "$previous_link"
        echo "Rolled back to $(basename "$target"), but could not update the previous-release pointer." >&2
        return 1
    fi
}

if [[ $# -eq 1 && "$1" == rollback ]]; then
    rollback_release
    exit $?
fi

[[ $# -eq 2 ]] || { usage >&2; exit 2; }

incoming_archive="$1"
incoming_signature="$2"
release_root="${RELEASE_ROOT:-}"
public_key="${RELEASE_PUBLIC_KEY:-}"

[[ -n "$release_root" && "$release_root" == /* ]] || fail 'RELEASE_ROOT must be an absolute path'
[[ -n "$public_key" && -f "$public_key" && -r "$public_key" ]] || fail 'RELEASE_PUBLIC_KEY must name a readable PEM public key'
[[ -f "$incoming_archive" && -r "$incoming_archive" ]] || fail "release archive is not readable: $incoming_archive"
[[ -f "$incoming_signature" && -r "$incoming_signature" ]] || fail "release signature is not readable: $incoming_signature"
[[ "${ALLOW_BACKWARD_COMPATIBLE_MIGRATIONS:-}" == 1 ]] || fail 'set ALLOW_BACKWARD_COMPATIBLE_MIGRATIONS=1 after reviewing the migration compatibility requirement'

for command_name in openssl sha256sum unzip php composer npm flock basename cp date grep ln mkdir mktemp mv readlink rm; do
    command -v "$command_name" >/dev/null 2>&1 || fail "required command is missing: $command_name"
done

[[ -d "$release_root" && ! -L "$release_root" ]] || fail 'RELEASE_ROOT must be an existing ordinary directory'
release_root="$(cd "$release_root" && pwd -P)"
exec 9>"$release_root/.deploy.lock" || fail 'cannot open deployment lock'
flock -n 9 || fail 'another deployment is already running'
shared="$release_root/shared"
releases="$release_root/releases"
current="$release_root/current"
[[ -d "$shared" && ! -L "$shared" ]] || fail "shared directory is missing or invalid: $shared"
[[ -f "$shared/.env" && ! -L "$shared/.env" ]] || fail "shared environment file is missing or invalid: $shared/.env"
[[ -d "$shared/storage" && ! -L "$shared/storage" ]] || fail "shared storage directory is missing or invalid: $shared/storage"
mkdir -p -- "$releases" || fail "cannot create releases directory: $releases"

previous_release=''
if [[ -L "$current" ]]; then
    previous_release="$(readlink -f -- "$current")" || fail 'cannot resolve current release symlink'
    [[ -d "$previous_release" ]] || fail 'current symlink does not point to a release directory'
elif [[ -e "$current" ]]; then
    fail 'current exists but is not a symlink; convert the existing deployment to the releases layout first'
else
    fail 'current release symlink is missing; initialize a working release before deploying'
fi
case "$previous_release" in "$releases"/*) ;; *) fail 'current release points outside the releases directory' ;; esac
[[ -f "$previous_release/artisan" ]] || fail 'current release is missing artisan'
old_previous_release=''
if [[ -L "$release_root/previous" ]]; then
    old_previous_release="$(readlink -f -- "$release_root/previous")" || fail 'cannot resolve previous release symlink'
    case "$old_previous_release" in "$releases"/*) ;; *) fail 'previous release points outside the releases directory' ;; esac
    [[ -d "$old_previous_release" && -f "$old_previous_release/artisan" ]] || fail 'previous release is missing or invalid'
elif [[ -e "$release_root/previous" ]]; then
    fail 'previous exists but is not a symlink'
fi

scratch="$(mktemp -d "$releases/.deploy.XXXXXX")" || fail 'cannot create private release staging directory'
trap 'rm -rf -- "$scratch"' EXIT
archive="$scratch/release.zip"
signature="$scratch/release.zip.sig"
cp -- "$incoming_archive" "$archive" || fail 'cannot copy release archive into private staging'
cp -- "$incoming_signature" "$signature" || fail 'cannot copy release signature into private staging'
openssl dgst -sha256 -verify "$public_key" -signature "$signature" "$archive" >/dev/null \
    || fail 'release signature verification failed'

archive_digest="$(sha256sum "$archive")" || fail 'cannot calculate release archive digest'
archive_digest="${archive_digest%% *}"
release_id="$(date -u +%Y%m%dT%H%M%SZ)-${archive_digest:0:12}"
final_release="$releases/$release_id"
[[ ! -e "$final_release" && ! -L "$final_release" ]] || fail "release already exists: $release_id"

stage="$scratch/release"
mkdir -m 0750 -- "$stage" || fail 'cannot create release staging directory'
maintenance_enabled=0
migration_started=0
activated=0
release_finalized=0

cleanup() {
    local result=$?
    trap - EXIT INT TERM
    if (( result != 0 )); then
        if (( activated )); then
            printf 'deploy: activation failed; restoring previous release %s\n' "$previous_release" >&2
            local rollback_link="$release_root/.current.rollback.$$"
            if ln -s -- "${previous_release#"$release_root"/}" "$rollback_link" \
                && mv -Tf -- "$rollback_link" "$current"; then
                (cd "$current" && php artisan up) || printf 'deploy: could not clear maintenance mode after restoring the previous release\n' >&2
            else
                rm -f -- "$rollback_link"
                printf 'deploy: could not restore the previous current symlink; maintenance mode remains enabled\n' >&2
            fi
        elif (( maintenance_enabled && ! migration_started )); then
            (cd "$current" && php artisan up) || printf 'deploy: could not clear maintenance mode on the current release\n' >&2
        elif (( maintenance_enabled && migration_started )); then
            printf 'deploy: migration failed or was interrupted; maintenance mode remains enabled for recovery\n' >&2
        fi
        if [[ -n "$old_previous_release" ]]; then
            local restore_previous="$release_root/.previous.restore.$$"
            if ln -s -- "releases/$(basename "$old_previous_release")" "$restore_previous" \
                && mv -Tf -- "$restore_previous" "$release_root/previous"; then
                :
            else
                rm -f -- "$restore_previous"
                printf 'deploy: could not restore the prior previous-release pointer\n' >&2
            fi
        else
            rm -f -- "$release_root/previous"
        fi
        if (( release_finalized )) && [[ "$(readlink -f -- "$current" 2>/dev/null || true)" != "$final_release" ]]; then
            rm -rf -- "$final_release"
        fi
    fi
    if [[ -n "$scratch" ]]; then
        rm -rf -- "$scratch"
    fi
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Reject path traversal and archives that do not contain one application root.
archive_listing="$(unzip -Z1 -- "$archive")" || fail 'cannot list release archive'
mapfile -t archive_entries <<< "$archive_listing"
(( ${#archive_entries[@]} > 0 )) || fail 'release archive is empty'
app_root=''
for entry in "${archive_entries[@]}"; do
    [[ -n "$entry" && "$entry" != /* ]] || fail 'release archive contains an invalid path'
    clean_entry="${entry%/}"
    [[ -n "$clean_entry" ]] || fail 'release archive contains an invalid root entry'
    case "/$clean_entry/" in
        */../*) fail 'release archive contains a parent-directory path' ;;
    esac
    top="${clean_entry%%/*}"
    [[ "$top" != . && "$top" != .. ]] || fail 'release archive contains an invalid application root'
    if [[ -z "$app_root" ]]; then
        app_root="$top"
    elif [[ "$top" != "$app_root" ]]; then
        fail 'release archive must contain exactly one application root directory'
    fi
    [[ "$clean_entry" == "$top" || "$clean_entry" == "$top/"* ]] || fail 'release archive has files outside its application root'
done

unzip -q -- "$archive" -d "$scratch/extracted" || fail 'cannot extract verified release archive'
[[ -d "$scratch/extracted/$app_root" ]] || fail 'release archive root is not a directory'
cp -a -- "$scratch/extracted/$app_root/." "$stage/" || fail 'cannot stage release files'
[[ -f "$stage/composer.json" && -f "$stage/composer.lock" ]] || fail 'release must include composer.json and composer.lock'
if [[ -f "$stage/package.json" ]]; then
    [[ -f "$stage/package-lock.json" ]] || fail 'release with package.json must include package-lock.json'
fi

ln -s -- "$shared/.env" "$stage/.env" || fail 'cannot link shared environment file'
ln -s -- "$shared/storage" "$stage/storage" || fail 'cannot link shared storage'
mkdir -p -- "$shared/storage/app/public" "$shared/storage/framework/cache/data" \
    "$shared/storage/framework/sessions" "$shared/storage/framework/views" \
    "$shared/storage/logs" || fail 'cannot prepare shared Laravel storage directories'

(
    cd "$stage"
    composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
        || fail 'Composer dependency installation failed'
    if [[ -f package.json ]]; then
        npm ci --no-audit --no-fund || fail 'npm lockfile installation failed'
        npm run build || fail 'frontend asset build failed'
        npm prune --omit=dev --no-audit --no-fund || fail 'npm production dependency pruning failed'
    fi
)

final_release="$releases/$release_id"
mv -- "$stage" "$final_release" || fail 'cannot move staged release into its final path'
release_finalized=1

echo 'Generating Laravel links and caches at the final release path...'
(
    cd "$final_release"
    if [[ -e public/storage || -L public/storage ]]; then
        [[ -L public/storage ]] || fail 'public/storage exists and is not a symlink'
        rm -f -- public/storage || fail 'cannot remove the existing public storage symlink'
    fi
    php artisan storage:link || fail 'storage link setup failed'
    php artisan optimize || fail 'Laravel optimization failed'
)
expected_shared_env="$(readlink -f -- "$shared/.env")" || fail 'cannot resolve shared environment file'
actual_release_env="$(readlink -f -- "$final_release/.env")" || fail 'release environment link is missing or broken'
[[ "$actual_release_env" == "$expected_shared_env" ]] || fail 'release environment link does not resolve to shared configuration'
expected_shared_storage="$(readlink -f -- "$shared/storage")" || fail 'cannot resolve shared storage'
actual_release_storage="$(readlink -f -- "$final_release/storage")" || fail 'release storage link is missing or broken'
[[ "$actual_release_storage" == "$expected_shared_storage" ]] || fail 'release storage link does not resolve to shared storage'
expected_public_storage="$(readlink -f -- "$shared/storage/app/public")" || fail 'cannot resolve shared public storage'
actual_public_storage="$(readlink -f -- "$final_release/public/storage")" || fail 'public storage link is missing or broken'
[[ "$actual_public_storage" == "$expected_public_storage" ]] || fail 'public storage link does not resolve to shared storage'
[[ -d "$final_release/bootstrap/cache" ]] || fail 'Laravel cache directory is missing'
if grep -R -F -q -- "$scratch" "$final_release/bootstrap/cache"; then
    fail 'Laravel cache contains a path into temporary staging'
fi

echo 'Creating protected pre-release backup...'
(cd "$current" && php artisan backup:run-protected) || fail 'protected pre-release backup failed'

echo 'Enabling maintenance mode...'
(cd "$current" && php artisan down) || fail 'could not enable maintenance mode on the current release'
maintenance_enabled=1

echo 'Running backward-compatible database migrations...'
migration_started=1
(cd "$final_release" && php artisan migrate --force) || fail 'database migration failed; current release was retained in maintenance mode for recovery'
migration_started=0

rm -rf -- "$scratch"
scratch=''

next_link="$release_root/.current.next.$$"
ln -s -- "releases/$release_id" "$next_link" || fail 'cannot prepare activation symlink'
previous_link="$release_root/.previous.next.$$"
ln -s -- "releases/$(basename "$previous_release")" "$previous_link" \
    && mv -Tf -- "$previous_link" "$release_root/previous" \
    || fail 'cannot record the current release for rollback'
activated=1
mv -Tf -- "$next_link" "$current" || fail 'cannot atomically activate staged release'

echo 'Clearing maintenance mode on the new release...'
(cd "$current" && php artisan up) || fail 'new release could not leave maintenance mode'
maintenance_enabled=0
activated=0
echo "Activated release $release_id"
