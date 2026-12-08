#!/usr/bin/env bash
set -euo pipefail
umask 077

usage() {
    cat <<'EOF'
Usage:
  restore-backup.sh prepare ARCHIVE.zip SCRATCH_DIR RECOVERY_ROOT
  restore-backup.sh copy-media ARCHIVE.zip SCRATCH_DIR RECOVERY_ROOT APP_USER APP_GROUP

prepare extracts an encrypted archive into a new private scratch directory,
validates the SQL dump and both recovery media destinations, then prints the
verified SQL dump path. 7z prompts for the archive password.

copy-media revalidates the extracted media and both recovery destinations,
then copies the media trees and applies the supplied owner and group.

RECOVERY_ROOT must be a disposable recovery application with .restore-target,
artisan, and ordinary empty media directories. SCRATCH_DIR must be an absolute,
canonical path; an existing directory must be private and empty for prepare.
EOF
}

fail() {
    printf 'restore-backup: %s\n' "$1" >&2
    exit 1
}

need_command() {
    command -v "$1" >/dev/null 2>&1 || fail "required command is missing: $1"
}

resolve_archive() {
    local value="$1"
    [[ -f "$value" && -r "$value" ]] || fail "archive is not a readable file: $value"
    realpath -e -- "$value" || fail "cannot resolve archive: $value"
}

validate_private_scratch() {
    local value="$1"
    [[ -d "$value" && ! -L "$value" ]] || fail "scratch path must be an existing ordinary directory: $value"
    local resolved
    resolved="$(realpath -e -- "$value")" || fail "cannot resolve scratch directory: $value"
    [[ "$resolved" == "$value" ]] || fail "scratch path must be canonical: $value resolves to $resolved"
    local mode
    mode="$(stat -c '%a' -- "$resolved")" || fail "cannot inspect scratch permissions: $resolved"
    (( (8#$mode & 077) == 0 )) || fail "scratch directory must have no group or other permissions: $resolved (mode $mode)"
    printf '%s\n' "$resolved"
}

resolve_scratch() {
    local value="$1"
    local resolved
    if [[ -e "$value" || -L "$value" ]]; then
        resolved="$(validate_private_scratch "$value")"
    else
        [[ "$value" == /* ]] || fail "new scratch path must be absolute: $value"
        local parent name resolved_parent
        parent="$(dirname -- "$value")"
        name="$(basename -- "$value")"
        [[ "$name" != . && "$name" != .. && -n "$name" ]] || fail "invalid scratch directory name: $value"
        [[ -d "$parent" && ! -L "$parent" ]] || fail "scratch parent must be an existing ordinary directory: $parent"
        resolved_parent="$(realpath -e -- "$parent")" || fail "cannot resolve scratch parent: $parent"
        [[ "$resolved_parent" == "$parent" ]] || fail "scratch parent must be canonical: $parent resolves to $resolved_parent"
        mkdir -m 0700 -- "$value" || fail "cannot create private scratch directory: $value"
        resolved="$(validate_private_scratch "$value")"
    fi
    local entries
    entries="$(find -P "$resolved" -mindepth 1 -maxdepth 1 -print -quit)" || fail "cannot inspect scratch directory: $resolved"
    if [[ -n "$entries" ]]; then
        fail "scratch directory must be empty: $resolved"
    fi
    printf '%s\n' "$resolved"
}

resolve_recovery_root() {
    local input="$1"
    [[ -d "$input" && ! -L "$input" ]] || fail "recovery root must be an ordinary directory: $input"
    local resolved
    resolved="$(realpath -e -- "$input")" || fail "cannot resolve recovery root: $input"
    [[ "$resolved" == "$input" ]] || fail "recovery root must be canonical: $input resolves to $resolved"
    [[ -f "$resolved/.restore-target" ]] || fail "recovery marker is missing: $resolved/.restore-target"
    [[ -f "$resolved/artisan" ]] || fail "recovery application file is missing: $resolved/artisan"
    printf '%s\n' "$resolved"
}

validate_empty_media_target() {
    local expected="$1"
    [[ ! -L "$expected" ]] || fail "media destination must not be a symlink: $expected"
    [[ -d "$expected" ]] || fail "media destination is missing: $expected"
    local resolved
    resolved="$(realpath -e -- "$expected")" || fail "cannot resolve media destination: $expected"
    [[ "$resolved" == "$expected" ]] || fail "media destination does not resolve to its approved path: $expected resolves to $resolved"
    local entries
    entries="$(find -P "$resolved" -mindepth 1 -maxdepth 1 -print -quit)" || fail "cannot inspect media destination: $resolved"
    [[ -z "$entries" ]] || fail "media destination is not empty: $resolved"
    printf '%s\n' "$resolved"
}

archive_listing() {
    local archive="$1"
    local listing="$2"
    7z l -slt "$archive" > "$listing" || fail "cannot list archive; check the archive and password"
}

discover_media() {
    local scratch="$1"
    local kind="$2"
    local relative="storage/app/$kind/media"
    local found
    found="$(find -P "$scratch" -type d -path "*/$relative" -print -quit)" || fail "cannot inspect extracted $kind media"
    if [[ -n "$found" ]]; then
        local resolved
        resolved="$(realpath -e -- "$found")" || fail "cannot resolve extracted $kind media: $found"
        case "$resolved" in "$scratch"/*) printf '%s\n' "$resolved" ;; *) fail "extracted $kind media is outside scratch space" ;; esac
        return
    fi

    local listing="$scratch/.restore-archive-list.txt"
    archive_listing "${ARCHIVE_PATH:?}" "$listing"
    if grep -E -q "^Path = .*/?${relative}(/|$)" "$listing"; then
        fail "$kind media exists in the archive but extraction did not produce its directory"
    fi
    local empty="$scratch/.restore-empty-$kind/$relative"
    mkdir -p -- "$empty" || fail "cannot create empty placeholder for archived $kind media"
    printf '%s\n' "$empty"
}

prepare() {
    [[ $# -eq 3 ]] || { usage >&2; exit 2; }
    need_command realpath
    need_command find
    need_command 7z
    need_command grep
    need_command sha256sum
    need_command stat
    local archive scratch root listing sql public private archive_digest
    archive="$(resolve_archive "$1")"
    scratch="$(resolve_scratch "$2")"
    root="$(resolve_recovery_root "$3")"
    listing="$scratch/.restore-archive-list.txt"
    ARCHIVE_PATH="$archive" archive_listing "$archive" "$listing"
    7z x -p "-o$scratch" "$archive" >/dev/null || fail "archive extraction failed; scratch may contain partial plaintext"
    sql="$(find -P "$scratch" -type f -path '*/db-dumps/*.sql' -print -quit)" || fail "cannot inspect extracted SQL dumps"
    [[ -n "$sql" && -r "$sql" ]] || fail "archive did not produce a readable SQL dump under db-dumps"
    sql="$(realpath -e -- "$sql")" || fail "cannot resolve SQL dump"
    case "$sql" in "$scratch"/*) ;; *) fail "SQL dump is outside scratch space" ;; esac
    public="$(ARCHIVE_PATH="$archive" discover_media "$scratch" public)"
    private="$(ARCHIVE_PATH="$archive" discover_media "$scratch" private)"
    validate_empty_media_target "$root/storage/app/public/media" >/dev/null
    validate_empty_media_target "$root/storage/app/private/media" >/dev/null
    archive_digest="$(sha256sum "$archive")" || fail "cannot fingerprint archive"
    archive_digest="${archive_digest%% *}"
    printf '%s\n%s\n' "$archive_digest" "$root" > "$scratch/.restore-prepared" || fail "cannot record validated restore inputs"
    printf '%s\n' "$sql"
}

copy_media() {
    [[ $# -eq 5 ]] || { usage >&2; exit 2; }
    need_command realpath
    need_command find
    need_command 7z
    need_command grep
    need_command cp
    need_command chown
    need_command sha256sum
    need_command stat
    local archive scratch root user group listing public private public_target private_target archive_digest prepared_digest prepared_root
    local -a prepared
    archive="$(resolve_archive "$1")"
    scratch="$(validate_private_scratch "$2")"
    root="$(resolve_recovery_root "$3")"
    user="$4"
    group="$5"
    [[ -n "$user" && -n "$group" ]] || fail "application user and group must be non-empty"
    listing="$scratch/.restore-archive-list.txt"
    [[ -f "$scratch/.restore-prepared" && -r "$scratch/.restore-prepared" ]] || fail "scratch directory has no successful prepare record"
    mapfile -t prepared < "$scratch/.restore-prepared" || fail "cannot read prepare record"
    [[ "${#prepared[@]}" -eq 2 ]] || fail "prepare record is incomplete"
    prepared_digest="${prepared[0]}"
    prepared_root="${prepared[1]}"
    archive_digest="$(sha256sum "$archive")" || fail "cannot fingerprint archive"
    archive_digest="${archive_digest%% *}"
    [[ "$archive_digest" == "$prepared_digest" ]] || fail "archive does not match the successful prepare run"
    [[ "$root" == "$prepared_root" ]] || fail "recovery root does not match the successful prepare run"
    archive_listing "$archive" "$listing"
    local sql
    sql="$(find -P "$scratch" -type f -path '*/db-dumps/*.sql' -print -quit)" || fail "cannot inspect extracted SQL dumps"
    [[ -n "$sql" && -r "$sql" ]] || fail "scratch does not contain a readable SQL dump under db-dumps"
    public="$(ARCHIVE_PATH="$archive" discover_media "$scratch" public)"
    private="$(ARCHIVE_PATH="$archive" discover_media "$scratch" private)"
    public_target="$(validate_empty_media_target "$root/storage/app/public/media")"
    private_target="$(validate_empty_media_target "$root/storage/app/private/media")"
    cp -a -- "$public/." "$public_target/" || fail "cannot copy public media"
    cp -a -- "$private/." "$private_target/" || fail "cannot copy private media"
    chown -R -- "$user:$group" "$public_target" "$private_target" || fail "cannot set media ownership"
    find -P "$public_target" "$private_target" -type d -exec chmod 0750 {} + || fail "cannot set media directory permissions"
    find -P "$public_target" "$private_target" -type f -exec chmod 0640 {} + || fail "cannot set media file permissions"
}

if [[ $# -eq 0 || "$1" == --help || "$1" == -h ]]; then
    usage
    exit 0
fi

command_name="$1"
shift
case "$command_name" in
    prepare) prepare "$@" ;;
    copy-media) copy_media "$@" ;;
    *) usage >&2; exit 2 ;;
esac
