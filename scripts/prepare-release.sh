#!/usr/bin/env bash

set -Eeuo pipefail
umask 077

usage() {
    cat <<'EOF'
Usage:
  scripts/prepare-release.sh VERSION_TAG /absolute/output/path/release.zip

Runs the release security checks against a clean, tagged source commit. On
success, writes the source ZIP and a secret-free .checks.txt evidence file.
The caller signs the ZIP separately with the detached signature process in
docs/security/release-deployment-and-recovery.md.
EOF
}

fail() {
    printf 'prepare-release: %s\n' "$1" >&2
    exit 1
}

need_command() {
    command -v "$1" >/dev/null 2>&1 || fail "required command is missing: $1"
}

run_check() {
    local label="$1" result
    shift
    if "$@"; then
        printf '%s: PASS\n' "$label" | tee -a "$evidence_tmp"
    else
        result=$?
        printf '%s: FAIL (exit %s)\n' "$label" "$result" | tee -a "$evidence_tmp"
        return "$result"
    fi
}

finish_evidence() {
    local result="$1"
    printf 'Overall result: %s\n' "$result" >> "$evidence_tmp"
    mv -- "$evidence_tmp" "$evidence_path" || fail 'cannot write check evidence'
    evidence_tmp=''
}

if [[ $# -eq 1 && ( "$1" == --help || "$1" == -h ) ]]; then
    usage
    exit 0
fi
[[ $# -eq 2 ]] || { usage >&2; exit 2; }

release_tag="$1"
output_input="$2"
[[ "$release_tag" =~ ^v[0-9][A-Za-z0-9.+-]*$ ]] || fail 'version tag must start with v and contain only version characters'
[[ "$output_input" == /* && "$output_input" == *.zip ]] || fail 'output ZIP path must be absolute and end in .zip'

for command_name in composer date git gitleaks mktemp mv node npm php realpath sha256sum tar unzip; do
    need_command "$command_name"
done

repo_root="$(git rev-parse --show-toplevel)" || fail 'run this command inside a Git checkout'
repo_root="$(realpath -e -- "$repo_root")" || fail 'cannot resolve the Git checkout'
cd "$repo_root" || fail 'cannot enter the Git checkout'
output_parent="$(dirname -- "$output_input")"
output_name="$(basename -- "$output_input")"
[[ -d "$output_parent" && ! -L "$output_parent" ]] || fail 'output parent must be an existing ordinary directory'
output_parent_resolved="$(realpath -e -- "$output_parent")" || fail 'cannot resolve output directory'
[[ "$output_parent_resolved" == "$output_parent" ]] || fail 'output directory must be canonical'
output_path="$output_parent_resolved/$output_name"
case "$output_path" in "$repo_root"/*) fail 'release output must be outside the Git checkout' ;; esac
evidence_path="${output_path%.zip}.checks.txt"
[[ ! -e "$output_path" && ! -L "$output_path" ]] || fail 'release ZIP already exists'
[[ ! -e "$evidence_path" && ! -L "$evidence_path" ]] || fail 'evidence file already exists'

[[ "$(git rev-parse --is-shallow-repository)" == false ]] || fail 'secret history scan requires a complete, non-shallow Git checkout'
gitleaks_version="$(gitleaks version 2>&1)" || fail 'cannot read Gitleaks version'
[[ "$gitleaks_version" == *8.30.1* ]] || fail 'install Gitleaks 8.30.1 before preparing a release'
tag_commit="$(git rev-parse --verify "refs/tags/${release_tag}^{commit}")" || fail "version tag does not exist: $release_tag"
head_commit="$(git rev-parse HEAD)" || fail 'cannot identify the checkout commit'
[[ "$tag_commit" == "$head_commit" ]] || fail 'version tag must point to the checked-out commit'
[[ -z "$(git status --porcelain --untracked-files=all)" ]] || fail 'Git checkout must be clean before preparing a release'
[[ -f composer.lock && -f package-lock.json && -d vendor && -d node_modules ]] || fail 'install both locked dependency sets before preparing a release'

scratch="$(mktemp -d "${output_parent_resolved}/.${output_name}.XXXXXX")" || fail 'cannot create private temporary directory'
evidence_tmp="$scratch/checks.txt"
archive_tmp="$scratch/$output_name"
scan_root="$scratch/source"
mkdir -m 0700 -- "$scan_root" || fail 'cannot create private scan directory'
trap '[[ -z "${scratch:-}" ]] || rm -rf -- "$scratch"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

app_key="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
[[ "${#app_key}" -eq 51 ]] || fail 'cannot generate a valid ephemeral application key'
test_database="$scratch/testing.sqlite"
touch -- "$test_database" || fail 'cannot create the isolated SQLite database'
test_environment=(
    APP_ENV=testing
    APP_DEBUG=false
    APP_CONFIG_CACHE="$scratch/config.php"
    APP_KEY="$app_key"
    APP_NAME=Laravel
    APP_URL=http://localhost
    DB_URL=
    DB_CONNECTION=sqlite
    DB_DATABASE="$test_database"
    CACHE_STORE=array
    SESSION_DRIVER=array
    QUEUE_CONNECTION=sync
    MAIL_MAILER=array
    SANCTUM_STATEFUL_DOMAINS=localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1
)

{
    printf 'Release tag: %s\n' "$release_tag"
    printf 'Commit: %s\n' "$head_commit"
    printf 'Started at (UTC): %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'PHP: %s\n' "$(php --version | head -n 1)"
    printf 'Composer: %s\n' "$(composer --version --no-ansi)"
    printf 'Node: %s\n' "$(node --version)"
    printf 'npm: %s\n' "$(npm --version)"
    printf 'Gitleaks: %s\n' "${gitleaks_version%%$'\n'*}"
    printf '\nChecks:\n'
} > "$evidence_tmp"

if run_check 'Prepare synthetic SQLite test database' env "${test_environment[@]}" php artisan migrate --force; then :; else finish_evidence FAILED; fail "security check failed; see $evidence_path"; fi
if run_check 'Application regression suite and frontend build' env "${test_environment[@]}" composer test; then :; else finish_evidence FAILED; fail "security check failed; see $evidence_path"; fi

if run_check 'Composer dependency audit' composer audit --locked; then :; else finish_evidence FAILED; fail "security check failed; see $evidence_path"; fi
if run_check 'npm dependency audit (high and critical)' npm audit --audit-level=high; then :; else finish_evidence FAILED; fail "security check failed; see $evidence_path"; fi

git archive --format=tar "$head_commit" | tar -xf - -C "$scan_root" || fail 'cannot prepare the tracked source tree for secret scanning'
if run_check 'Tracked source secret scan (redacted)' gitleaks dir "$scan_root" --redact --no-banner --no-color; then :; else finish_evidence FAILED; fail "security check failed; see $evidence_path"; fi
if run_check 'Git history secret scan (redacted)' gitleaks git . --redact --no-banner --no-color; then :; else finish_evidence FAILED; fail "security check failed; see $evidence_path"; fi

repo_name="$(basename -- "$repo_root")"
archive_root="$repo_name-$release_tag/"
git archive --format=zip --prefix="$archive_root" --output="$archive_tmp" "$head_commit" -- . ':(exclude)storage' \
    || fail 'cannot create release archive'
archive_listing="$(unzip -Z1 "$archive_tmp")" || fail 'cannot inspect release archive layout'
[[ -n "$archive_listing" ]] || fail 'release archive is empty'
composer_manifest_found=false
composer_lock_found=false
while IFS= read -r archive_entry; do
    [[ "$archive_entry" == "$archive_root"* ]] || fail 'release archive contains an entry outside its application root'
    archive_relative="${archive_entry#"$archive_root"}"
    [[ -n "$archive_relative" ]] || continue
    case "$archive_relative" in
        storage|storage/*) fail 'release archive must exclude the shared storage directory' ;;
        ../*|*/../*|*/..) fail 'release archive contains a parent-directory entry' ;;
    esac
    [[ "$archive_relative" != composer.json ]] || composer_manifest_found=true
    [[ "$archive_relative" != composer.lock ]] || composer_lock_found=true
done <<< "$archive_listing"
[[ "$composer_manifest_found" == true && "$composer_lock_found" == true ]] \
    || fail 'release archive is missing composer.json or composer.lock'
archive_digest="$(sha256sum "$archive_tmp")" || fail 'cannot calculate release archive digest'
archive_digest="${archive_digest%% *}"
printf 'Archive SHA-256: %s\n' "$archive_digest" >> "$evidence_tmp"
printf 'Completed at (UTC): %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$evidence_tmp"
finish_evidence PASSED
mv -- "$archive_tmp" "$output_path" || fail 'cannot move release archive into place'

echo "Release checks passed for $release_tag."
echo "Archive: $output_path"
echo "Evidence: $evidence_path"
