#!/bin/bash
#
# The other half of docker/backup/backup.sh: list what exists, fetch one back
# from the offsite remote, and load one into a database.
#
# This lives inside the finuoso-backup image rather than on the deploy host
# because the hosting operator's runbook makes the observation that decides it — "a restore
# command is only ever read during an emergency." A command that is only ever
# read is a command nobody has run; a script that ships with the image is one
# the weekly drill and the quarterly key drill both exercise, and it needs no
# repo clone on the host and no fourth host-side file to keep in step.
#
# Read docs/backup-rules.md before changing the guards below.

set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/backups}"
BACKUP_REMOTE="${BACKUP_REMOTE:-}"

DB_CONNECTION="${DB_CONNECTION:-mysql}"
DB_HOST="${DB_HOST:-mysql}"
DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="${DB_DATABASE:-}"
DB_ROOT_PASSWORD="${DB_ROOT_PASSWORD:-}"

IDENTITY=""
TARGET=""
OVERWRITE_LIVE=0

usage() {
    cat <<'USAGE'
Usage:
  restore.sh --list
  restore.sh --fetch <name>
  restore.sh --into <database> [--identity <file>] [--yes-overwrite-live] <artifact>

  --list                 Local artifacts, and the offsite ones when a remote is set.
  --fetch <name>         Copy one artifact back from the remote into the local directory.
  --into <database>      Where to load it. Required; never defaulted. A database
                         name on MySQL; an absolute file path on SQLite.
  --identity <file>      The age identity. Required for a .age artifact, which is
                         every artifact an encrypting deployment produces. Mount it
                         read-only for the life of one command and never leave it
                         on this host:
                           docker compose run --rm --entrypoint bash \
                               -v /path/to/identity.txt:/identity:ro backup \
                               /restore.sh --identity /identity --into <target> <artifact>
                         (--entrypoint bash because the image's own entrypoint
                         is backup.sh, which would take /restore.sh as its
                         argument and refuse it.)
  --yes-overwrite-live   Required, and only then, when --into names the live database.

<artifact> is a bare filename inside the backup directory, or an absolute path.

SQLite: restoring over the live file needs the application stopped first —
  docker compose stop app queue scheduler
then --into the path DB_DATABASE names, then `docker compose start app queue
scheduler`. A copy restored anywhere else (/backups/check.sqlite, say) can be
inspected with sqlite3 while the application keeps running.
USAGE
}

die() { echo "error: $*" >&2; exit 1; }

# MYSQL_PWD rather than -p, for the reason backup.sh records: the flag prints a
# warning on every invocation, and the output of a restore is the one output an
# operator reads line by line.
mysql_root() {
    [ -n "$DB_ROOT_PASSWORD" ] || die "DB_ROOT_PASSWORD is not set; a restore needs it"
    MYSQL_PWD="$DB_ROOT_PASSWORD" mysql -h "$DB_HOST" -P "$DB_PORT" -u root "$@"
}

# A bare name is resolved inside the backup directory; an absolute path is
# taken as given. Anything that would climb out of the directory is refused,
# because this script is reached through `docker compose run` with arguments an
# operator types at 3am from a half-remembered filename.
resolve_artifact() {
    local name="$1"

    case "$name" in
        */*) [ "${name:0:1}" = "/" ] || die "give a bare filename or an absolute path, not '${name}'" ;;
    esac

    case "$name" in *..*) die "'..' is not allowed in an artifact name" ;; esac

    case "$name" in
        /*) echo "$name" ;;
        *)  echo "${BACKUP_DIR}/${name}" ;;
    esac
}

do_list() {
    echo "Local (${BACKUP_DIR}):"
    find "$BACKUP_DIR" -maxdepth 1 -type f \( -name '*.sql.gz*' -o -name '*.sqlite.gz*' \) \
        -printf '  %TY-%Tm-%Td %TH:%TM  %10s  %f\n' 2>/dev/null | sort || true

    if [ -z "$BACKUP_REMOTE" ]; then
        echo
        echo "Offsite: no BACKUP_REMOTE is configured for this environment."
        return 0
    fi

    echo
    echo "Offsite (${BACKUP_REMOTE}):"
    rclone lsl "${BACKUP_REMOTE}/daily/" 2>/dev/null | sed 's/^/  /' || echo "  (unreachable)"
    echo "  -- monthly --"
    rclone lsl "${BACKUP_REMOTE}/monthly/" 2>/dev/null | sed 's/^/  /' || echo "  (unreachable)"
}

do_fetch() {
    local name="$1"
    [ -n "$BACKUP_REMOTE" ] || die "no BACKUP_REMOTE is configured"

    # daily first, then monthly: the dailies are what a recent recovery wants,
    # and a name that exists in both is the same file.
    if rclone copyto "${BACKUP_REMOTE}/daily/${name}" "${BACKUP_DIR}/${name}" 2>/dev/null; then
        echo "==> Fetched ${name} from daily/"
    elif rclone copyto "${BACKUP_REMOTE}/monthly/${name}" "${BACKUP_DIR}/${name}"; then
        echo "==> Fetched ${name} from monthly/"
    else
        die "no artifact named '${name}' at the remote"
    fi

    ls -l "${BACKUP_DIR}/${name}"
}

# A SQLite restore is the file itself: decrypt and decompress beside the target,
# check it, then move it into place.
#
# Three things here are load-bearing. The old -wal and -shm files are deleted
# before the move, never after and never skipped: SQLite replays a -wal it
# finds beside a database, so a stale one left over from the file being
# replaced would be applied to the restored one — writing pages from the old
# database into the new one. The copy is checked BEFORE that, so a corrupt
# artifact leaves the live file and its WAL untouched. And the restored file
# takes the replaced file's owner and mode, because this runs as root and
# php-fpm writes as www-data: a root-owned database is one the application can
# read but never write.
restore_sqlite() {
    local artifact="$1" tmp result tables
    shift
    local -a stream=("$@")

    case "$TARGET" in
        /*) ;;
        *) die "--into must be an absolute file path for a SQLite artifact, got '${TARGET}'" ;;
    esac
    [ -d "$(dirname "$TARGET")" ] || die "no such directory: $(dirname "$TARGET")"
    command -v sqlite3 >/dev/null || die "sqlite3 is not in this image; use a finuoso-backup image from a release with SQLite backups"

    if [ "$TARGET" = "$DB_DATABASE" ]; then
        echo "==> Replacing the live database. app, queue and scheduler must already be stopped:" >&2
        echo "    a process still holding the old file open keeps writing to it, not to this one." >&2
    fi

    tmp="${TARGET}.restoring"
    echo "==> Restoring ${artifact} into ${TARGET}"
    if ! "${stream[@]}" | gunzip > "$tmp"; then
        rm_sqlite "$tmp"
        die "the artifact did not decrypt and decompress; nothing was changed"
    fi

    result="$(sqlite3 -readonly "$tmp" "PRAGMA integrity_check;" 2>&1)" || true
    if [ "$result" != "ok" ]; then
        rm_sqlite "$tmp"
        die "the restored copy failed SQLite's integrity check; nothing was changed: ${result}"
    fi
    # Counted here, from the scratch copy, and never from $TARGET afterwards: the
    # copy keeps the WAL flag in its header, so merely opening it leaves a -wal
    # file beside it, and this script runs as root. An open of the live file
    # after the move would plant a root-made file next to a database the
    # application's own user is about to start writing.
    tables="$(sqlite3 -readonly "$tmp" \
        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%';")"
    rm -f "${tmp}-wal" "${tmp}-shm"

    if [ -e "$TARGET" ]; then
        chown --reference="$TARGET" "$tmp"
        chmod --reference="$TARGET" "$tmp"
    else
        chown --reference="$(dirname "$TARGET")" "$tmp"
        chmod 0644 "$tmp"
    fi

    rm -f "${TARGET}-wal" "${TARGET}-shm" "${TARGET}-journal"
    mv "$tmp" "$TARGET"

    echo "==> Restored. Tables now in ${TARGET}:"
    echo "$tables"
}

# A SQLite file and every companion file SQLite may have made beside it.
rm_sqlite() { rm -f "$1" "${1}-wal" "${1}-shm" "${1}-journal"; }

do_restore() {
    local artifact="$1"
    local -a stream

    [ -n "$TARGET" ] || die "--into is required; there is no safe default"
    [ -f "$artifact" ] || die "no such artifact: ${artifact}"

    # The live database is a legitimate destination — it is the whole point on
    # the worst day — but it can never be reached by a typo or by a drill whose
    # variable went empty. the hosting operator's runbook used to carry this as an
    # instruction to "read the command twice"; a flag is the version that works
    # when nobody is reading.
    if [ "$TARGET" = "$DB_DATABASE" ] && [ "$OVERWRITE_LIVE" -ne 1 ]; then
        die "--into names the live database (${DB_DATABASE}). Pass --yes-overwrite-live if that is genuinely what you want."
    fi

    case "$artifact" in
        *.age)
            [ -n "$IDENTITY" ] || die "${artifact} is encrypted; pass --identity <file>"
            [ -r "$IDENTITY" ] || die "cannot read the identity file: ${IDENTITY}"
            stream=(age -d -i "$IDENTITY" "$artifact")
            ;;
        *.gz)
            # A plaintext artifact means BACKUP_AGE_RECIPIENTS was unset when it
            # was taken. backup.sh records that as an error for exactly this
            # reason; restoring one still works.
            echo "==> ${artifact} is not encrypted — it was taken before recipients were configured." >&2
            stream=(cat "$artifact")
            ;;
        *) die "unrecognized artifact: ${artifact}" ;;
    esac

    case "$artifact" in
        *.sqlite.gz|*.sqlite.gz.age) restore_sqlite "$artifact" "${stream[@]}"; return ;;
    esac

    echo "==> Restoring ${artifact} into ${TARGET}"
    mysql_root -e "CREATE DATABASE IF NOT EXISTS \`${TARGET}\`;"

    # pipefail is what makes this meaningful: without it a failed decrypt still
    # reports mysql's exit code, and an empty database looks like a success.
    set -o pipefail
    "${stream[@]}" | gunzip | mysql_root "$TARGET"

    echo "==> Restored. Tables now in ${TARGET}:"
    mysql_root -N -B -e \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${TARGET}';"
}

main() {
    [ $# -gt 0 ] || { usage; exit 2; }

    local action="" arg=""

    while [ $# -gt 0 ]; do
        case "$1" in
            --list) action="list" ;;
            --fetch) action="fetch"; arg="${2:-}"; shift ;;
            --into) TARGET="${2:-}"; shift ;;
            --identity) IDENTITY="${2:-}"; shift ;;
            --yes-overwrite-live) OVERWRITE_LIVE=1 ;;
            --help|-h) usage; exit 0 ;;
            -*) die "unknown option '$1'" ;;
            *) action="${action:-restore}"; arg="$1" ;;
        esac
        shift
    done

    case "$action" in
        list) do_list ;;
        fetch) [ -n "$arg" ] || die "--fetch needs a name"; do_fetch "$arg" ;;
        restore)
            # Resolved before the call, not inside its argument list: `die` in a
            # command substitution exits only that subshell, so an inline
            # "$(resolve_artifact ...)" prints its refusal and then hands
            # do_restore an empty string to complain about a second time.
            local artifact
            artifact="$(resolve_artifact "$arg")" || exit 1
            do_restore "$artifact"
            ;;
        *) usage; exit 2 ;;
    esac
}

main "$@"
