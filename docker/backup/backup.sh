#!/bin/bash
#
# Nightly database backup for a deployed stack: dump, verify, encrypt, replicate
# offsite, and say so out loud when any of that stops happening. Baked into the
# finuoso-backup image (docker/Dockerfile.prod) and run as its entrypoint.
#
# Two sources, picked by DB_CONNECTION exactly as the application picks them:
# MySQL (mysqldump, compose.mysql.yaml) and SQLite (sqlite3's online backup of
# the file on the `database` volume, compose.yaml's default). Only taking the
# copy, the empty-copy check and the drill differ; encryption, the offsite copy,
# the heartbeat and the timer are one path. See "SQLite mode" in
# docs/backup-rules.md.
#
# Read docs/backup-rules.md before changing anything here. Every branch below
# records a failure mode that was either live in production or one deploy away;
# the previous version of this file was twelve lines and lost data silently.
#
# bash, not sh. The previous version ran under `sh` and depended on this image's
# /bin/sh being a symlink to bash for `set -o pipefail` — true today, and true
# by accident. Naming bash outright also lets `--self-test` run on a Debian dev
# box and in CI, where /bin/sh is dash and pipefail does not exist at all.

set -euo pipefail

# The shape of backup-status.json. App\Services\BackupInspector refuses a schema
# it does not know rather than reading the fields it recognizes, because
# production is pinned to an image tag and can roll back underneath this
# sidecar. Additive optional keys do NOT bump this; a key whose meaning changes
# does.
readonly STATE_SCHEMA=1

# How much of a shell error message reaches the status page and the operator's
# inbox. The PHP side truncates too — this is the first of the two, so a
# runaway mysqldump error never fills the state file either.
readonly ERROR_LIMIT=500

BACKUP_DIR="${BACKUP_DIR:-/backups}"
STATE_DIR="${BACKUP_STATE_DIR:-/var/backup-state}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
BACKUP_AT="${BACKUP_AT:-08:30}"
BACKUP_VERIFY_DAY="${BACKUP_VERIFY_DAY:-7}"
BACKUP_ATTEMPTS="${BACKUP_ATTEMPTS:-3}"
BACKUP_AGE_RECIPIENTS="${BACKUP_AGE_RECIPIENTS:-}"
BACKUP_REMOTE="${BACKUP_REMOTE:-}"
BACKUP_HEALTHCHECK_URL="${BACKUP_HEALTHCHECK_URL:-}"

# mysql when unset: every deployment that predates SQLite mode ran this
# sidecar against MySQL and never passed it a connection.
DB_CONNECTION="${DB_CONNECTION:-mysql}"
DB_HOST="${DB_HOST:-mysql}"
DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="${DB_DATABASE:-}"
DB_USERNAME="${DB_USERNAME:-}"
DB_PASSWORD="${DB_PASSWORD:-}"
DB_ROOT_PASSWORD="${DB_ROOT_PASSWORD:-}"

STATE_FILE="${STATE_DIR}/backup-status.json"
STATE_ENV="${STATE_DIR}/state.env"
LOCK_DIR="${BACKUP_DIR}/.backup.lock"

# Carried across runs, and re-read from STATE_ENV at start so a container
# restart does not reset the history to "never succeeded" — which would read on
# the status page as a backup that has stopped.
LAST_SUCCESS_AT=""
LAST_ERROR=""
LAST_ERROR_AT=""
CONSECUTIVE_FAILURES=0
OFFSITE_LAST_SUCCESS_AT=""
OFFSITE_LAST_ERROR=""
VERIFY_LAST_RUN_AT=""
VERIFY_LAST_SUCCESS_AT=""
VERIFY_LAST_ERROR=""
VERIFY_TABLES=""
VERIFY_ROWS_SAMPLED=""

# What this deployment's artifacts are called; set by init_names once the
# environment has been checked.
ARTIFACT_STEM=""
ARTIFACT_EXT=".sql.gz"

# Reset per run.
RUN_LOG=""
RUN_SECONDS=""
RUN_ATTEMPT_AT=""
DUMP_BYTES=""
REMOTE_COPIES=""

now_utc() { date -u +%Y-%m-%dT%H:%M:%S+00:00; }

log() {
    local line
    line="$(date -u +%H:%M:%S) $*"
    echo "$line"
    RUN_LOG="${RUN_LOG}${line}"$'\n'
}

# ---------------------------------------------------------------------------
# Pure helpers. Everything in this block is exercised by --self-test, which is
# why none of them touch MySQL, the network or the clock except through an
# argument.
# ---------------------------------------------------------------------------

# Minimal JSON string escaping. jq is not in this image and installing it would
# add a package to the deploy path for one function; this covers the five
# characters JSON requires plus a blanket strip of the control range, which is
# what a shell error message actually contains when it contains anything
# surprising.
json_escape() {
    printf '%s' "$1" \
        | tr -d '\000-\010\013\014\016-\037\177' \
        | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g' -e 's/\t/\\t/g' \
        | awk 'BEGIN { ORS = "" } { if (NR > 1) print "\\n"; print }'
}

# A JSON value: the quoted, escaped string, or a bare null when empty. Callers
# never write `"last_error": ""` — the PHP side would have to decide whether an
# empty string is an error, and the answer differs by field.
json_str() {
    if [ -z "${1:-}" ]; then printf 'null'; else printf '"%s"' "$(json_escape "$1")"; fi
}

json_num() {
    if [ -z "${1:-}" ]; then printf 'null'; else printf '%s' "$1"; fi
}

# Trim a message to something a status page and an email can carry.
clip() {
    printf '%s' "$1" | tr -s '[:space:]' ' ' | cut -c "1-${ERROR_LIMIT}"
}

# Seconds from $2 (epoch, defaults to now) until the next occurrence of $1
# (HH:MM, UTC). Replaces `sleep 86400`, which re-anchored the whole cycle on
# every container restart — so a midday deploy moved the nightly dump to
# midday, and routes/console.php's comment about dodging the mysqldump
# was describing a time nothing actually ran at.
seconds_until() {
    local at="$1" now="${2:-$(date -u +%s)}" today target
    today="$(date -u -d "@${now}" +%Y-%m-%d)"
    target="$(date -u -d "${today} ${at}:00 UTC" +%s)"
    if [ "$target" -le "$now" ]; then
        target=$((target + 86400))
    fi
    echo $((target - now))
}

# The scratch database a restore drill loads into. the hosting operator's runbook warns a
# reader to "read the command twice and never point it at $DB_DATABASE"; this
# is that warning made structural, because the drill runs unattended and there
# is no reader.
drill_target() {
    local db="$1" target="${1}_drill"
    if [ -z "$db" ] || [ "$target" = "$db" ]; then
        echo "refusing to drill: target would be the live database" >&2
        return 1
    fi
    echo "$target"
}

# Whether today is the weekly drill day. 1..7, Monday..Sunday, matching
# `date +%u` so the setting reads the same as the thing it configures.
is_verify_day() {
    local want="${1:-$BACKUP_VERIFY_DAY}" today="${2:-$(date -u +%u)}"
    [ "$want" = "$today" ]
}

# What an artifact is called: "<stem>-<timestamp><ext>". For MySQL the stem is
# the database name, as it always was. For SQLite DB_DATABASE is a path, so the
# stem is the file's own name without its extension — `database` for the
# default /var/www/html/database/data/database.sqlite.
artifact_stem() {
    local connection="$1" database="$2" name
    if [ "$connection" = "sqlite" ]; then
        name="$(basename "$database")"
        name="${name%.sqlite}"
        name="${name%.db}"
        echo "$name"
    else
        echo "$database"
    fi
}

# A SQLite artifact is the database file itself, gzipped — not SQL text — so it
# says so in its name, and restore.sh reads the name to know which it holds.
artifact_ext() {
    if [ "$1" = "sqlite" ]; then echo ".sqlite.gz"; else echo ".sql.gz"; fi
}

# Whether a gzipped dump carries at least one CREATE TABLE.
#
# grep -c, not grep -q, and that is the whole function. `grep -q` exits at the
# first match — a few lines in — and once the rest of the dump outgrows the
# pipe buffer gunzip dies of SIGPIPE (141), which pipefail reports as the
# pipeline failing: the check called every real database empty. The 449-byte
# test dump that motivated it was too small to ever fill the buffer, and 0.2.0's
# first production run was the first dump that did. Reading to the end costs
# one decompression of a file the drill decompresses anyway.
dump_has_tables() {
    local n
    n="$(gunzip -c "$1" | grep -c 'CREATE TABLE')" || true
    [ "${n:-0}" -gt 0 ]
}

# ---------------------------------------------------------------------------
# Persisted state
# ---------------------------------------------------------------------------

# Read back what previous runs recorded. Parsed against a whitelist rather than
# sourced: this file is written by this script into a volume only this
# container can write, so the risk is small, but `source` on a file that some
# future thing also writes is a shell-injection seam for no benefit at all.
load_state() {
    [ -r "$STATE_ENV" ] || return 0

    local line key value
    while IFS= read -r line; do
        key="${line%%=*}"
        value="${line#*=}"
        case "$key" in
            LAST_SUCCESS_AT|LAST_ERROR|LAST_ERROR_AT|CONSECUTIVE_FAILURES|\
            OFFSITE_LAST_SUCCESS_AT|OFFSITE_LAST_ERROR|VERIFY_LAST_RUN_AT|\
            VERIFY_LAST_SUCCESS_AT|VERIFY_LAST_ERROR|VERIFY_TABLES|VERIFY_ROWS_SAMPLED)
                printf -v "$key" '%s' "$value"
                ;;
        esac
    done < "$STATE_ENV"
}

save_state_env() {
    local tmp="${STATE_ENV}.tmp"
    {
        printf 'LAST_SUCCESS_AT=%s\n' "$LAST_SUCCESS_AT"
        printf 'LAST_ERROR=%s\n' "$(clip "$LAST_ERROR")"
        printf 'LAST_ERROR_AT=%s\n' "$LAST_ERROR_AT"
        printf 'CONSECUTIVE_FAILURES=%s\n' "$CONSECUTIVE_FAILURES"
        printf 'OFFSITE_LAST_SUCCESS_AT=%s\n' "$OFFSITE_LAST_SUCCESS_AT"
        printf 'OFFSITE_LAST_ERROR=%s\n' "$(clip "$OFFSITE_LAST_ERROR")"
        printf 'VERIFY_LAST_RUN_AT=%s\n' "$VERIFY_LAST_RUN_AT"
        printf 'VERIFY_LAST_SUCCESS_AT=%s\n' "$VERIFY_LAST_SUCCESS_AT"
        printf 'VERIFY_LAST_ERROR=%s\n' "$(clip "$VERIFY_LAST_ERROR")"
        printf 'VERIFY_TABLES=%s\n' "$VERIFY_TABLES"
        printf 'VERIFY_ROWS_SAMPLED=%s\n' "$VERIFY_ROWS_SAMPLED"
    } > "$tmp"
    mv "$tmp" "$STATE_ENV"
    chmod 0600 "$STATE_ENV"
}

# The heartbeat App\Services\BackupInspector reads.
#
# Written temp-then-mv because the status page reads it on every load and the
# digest reads it nightly: a non-atomic rewrite would hand a reader half a file
# once a night, at exactly the hour the operator is least likely to be looking.
#
# 0644, not the 0600 that state.env gets. This sidecar writes as root and
# php-fpm reads as www-data through a read-only mount, so a tighter mode here
# reports a perfectly healthy backup as unreadable — the single most likely way
# this feature ships broken.
write_state_json() {
    local attempt_at="$1" tmp="${STATE_FILE}.tmp" local_copies local_bytes

    mkdir -p "$STATE_DIR"

    local_copies="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name "*${ARTIFACT_EXT}*" 2>/dev/null | wc -l | tr -d ' ')"
    local_bytes="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name "*${ARTIFACT_EXT}*" -printf '%s\n' 2>/dev/null \
        | awk '{ total += $1 } END { print total + 0 }')"

    cat > "$tmp" <<JSON
{
  "schema": ${STATE_SCHEMA},
  "generated_at": "$(now_utc)",
  "last_attempt_at": $(json_str "$attempt_at"),
  "last_success_at": $(json_str "$LAST_SUCCESS_AT"),
  "last_error": $(json_str "$(clip "$LAST_ERROR")"),
  "last_error_at": $(json_str "$LAST_ERROR_AT"),
  "consecutive_failures": $(json_num "${CONSECUTIVE_FAILURES:-0}"),
  "run_seconds": $(json_num "$RUN_SECONDS"),
  "dump_bytes": $(json_num "$DUMP_BYTES"),
  "encrypted": $( [ -n "$BACKUP_AGE_RECIPIENTS" ] && echo true || echo false ),
  "local_copies": $(json_num "$local_copies"),
  "local_bytes": $(json_num "$local_bytes"),
  "offsite": {
    "enabled": $( [ -n "$BACKUP_REMOTE" ] && echo true || echo false ),
    "last_success_at": $(json_str "$OFFSITE_LAST_SUCCESS_AT"),
    "last_error": $(json_str "$(clip "$OFFSITE_LAST_ERROR")"),
    "remote_copies": $(json_num "$REMOTE_COPIES")
  },
  "verify": {
    "enabled": $( verify_possible >/dev/null 2>&1 && echo true || echo false ),
    "last_run_at": $(json_str "$VERIFY_LAST_RUN_AT"),
    "last_success_at": $(json_str "$VERIFY_LAST_SUCCESS_AT"),
    "last_error": $(json_str "$(clip "$VERIFY_LAST_ERROR")"),
    "tables": $(json_num "$VERIFY_TABLES"),
    "rows_sampled": $(json_num "$VERIFY_ROWS_SAMPLED")
  }
}
JSON

    mv "$tmp" "$STATE_FILE"
    chmod 0644 "$STATE_FILE"
    save_state_env
}

# ---------------------------------------------------------------------------
# Healthchecks.io — the only layer that survives this host being gone
# ---------------------------------------------------------------------------
#
# Unset means no ping and never an error, the convention every operator-shaped
# setting in this app follows (ALERT_EMAIL, STATUS_DIGEST, ANNOUNCE_RELEASES).
hc_ping() {
    local suffix="${1:-}" body="${2:-}"
    [ -n "$BACKUP_HEALTHCHECK_URL" ] || return 0

    curl -fsS -m 15 --retry 3 --retry-delay 2 \
        --data-raw "$body" \
        "${BACKUP_HEALTHCHECK_URL}${suffix}" >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------------------
# The work
# ---------------------------------------------------------------------------

# MYSQL_PWD rather than -p: the flag makes the client print "Using a password
# on the command line interface can be insecure" on every single invocation,
# which lands in the container log AND in the run log this script posts to
# Healthchecks — so the one place an operator reads a backup failure would be
# mostly that warning. It is also one less place the password is visible in the
# container's process list.
mysql_root() {
    MYSQL_PWD="$DB_ROOT_PASSWORD" mysql -h "$DB_HOST" -P "$DB_PORT" -u root "$@"
}

# Whether a restore drill can run at all. Root is what CREATE/DROP DATABASE
# needs and the app user does not have it; a deployment that has not passed
# DB_ROOT_PASSWORD gets no drill rather than a nightly error about one.
#
# SQLite needs neither: its drill opens a scratch copy of the file, so every
# SQLite deployment can drill.
verify_possible() {
    sqlite_mode && return 0
    [ -n "$DB_ROOT_PASSWORD" ] || return 1
    drill_target "$DB_DATABASE" >/dev/null 2>&1 || return 1
    return 0
}

sqlite_mode() { [ "$DB_CONNECTION" = "sqlite" ]; }

dump_tool() { if sqlite_mode; then echo "sqlite3"; else echo "mysqldump"; fi; }

dump_to() {
    if sqlite_mode; then sqlite_dump_to "$@"; else mysql_dump_to "$@"; fi
}

# A consistent copy of the live SQLite file, gzipped to $1.
#
# `.backup` is SQLite's online backup API, not a file copy. The application
# runs this file in WAL mode (compose.yaml), so the copy is taken inside one
# read transaction: it sees one committed state, and app, queue and scheduler
# keep writing beside it. A `cp` or `tar` of the file — what the README used to
# tell people to do with the app stopped — can catch a page mid-write, and
# misses whatever still lives in the -wal file.
#
# The timeout is for the one moment a reader can be refused: taking its read
# lock while a checkpoint holds the WAL index. Thirty seconds is far longer
# than any checkpoint of a household database takes.
sqlite_dump_to() {
    local out="$1" stderr="$2" copy="${1}.db"

    [ -r "$DB_DATABASE" ] || { echo "no SQLite database at ${DB_DATABASE}" > "$stderr"; return 1; }

    # Explicit `|| return`: the caller reaches this through `if dump_to`, which
    # turns set -e off for the whole body (see docs/backup-rules.md).
    if ! sqlite3 -bail -cmd ".timeout 30000" "$DB_DATABASE" ".backup '${copy}'" 2> "$stderr"; then
        rm_sqlite "$copy"
        return 1
    fi
    if ! gzip -c "$copy" > "$out"; then
        rm_sqlite "$copy"
        return 1
    fi
    rm_sqlite "$copy"
}

# A SQLite file and every companion file SQLite may have made beside it. The
# copy `.backup` writes keeps the WAL flag in its header, so merely opening one
# can leave a -shm behind; without this the scratch files would accumulate in
# the backup volume a night at a time.
rm_sqlite() { rm -f "$1" "${1}-wal" "${1}-shm" "${1}-journal"; }

# Tables in a plain (uncompressed) SQLite file, not counting SQLite's own.
sqlite_table_count() {
    sqlite3 -readonly "$1" \
        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%';"
}

# The SQLite counterpart of the empty-dump rule. A copy is a database file, so
# ask it rather than grepping it: decompress to scratch and count its tables.
sqlite_has_tables() {
    local plain="$1" scratch n
    scratch="$(mktemp -p "$BACKUP_DIR" .tables-XXXXXX)"
    if ! gunzip -c "$plain" > "$scratch"; then
        rm_sqlite "$scratch"
        return 1
    fi
    n="$(sqlite_table_count "$scratch" 2>/dev/null)" || n=0
    rm_sqlite "$scratch"
    [ "${n:-0}" -gt 0 ]
}

mysql_dump_to() {
    local out="$1" stderr="$2"
    # --no-tablespaces: the app DB user has no PROCESS privilege, so the default
    # tablespace-metadata dump fails; mysqldump treats that as non-fatal and
    # still exits 0, but it prints a scary "Error: ... PROCESS privilege" line
    # that would false-positive any log-based alerting on every single run.
    #
    # pipefail is what makes the exit code here mean anything: without it
    # `mysqldump | gzip` reports gzip's success even when mysqldump died, and a
    # truncated dump gets promoted to the artifact that is kept.
    MYSQL_PWD="$DB_PASSWORD" mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" \
        --single-transaction --quick --no-tablespaces "$DB_DATABASE" 2> "$stderr" \
        | gzip > "$out"
}

# Restore the run's own plaintext dump into a scratch database, count what
# arrived, and drop it.
#
# This runs on the PLAINTEXT temp file, before encryption, and that is the
# whole design rather than a shortcut: the artifacts this script keeps are
# encrypted to a public key whose identity is escrowed off this host, so a
# drill that read one back would need the private key here and would undo the
# property that makes the offsite copy worth having. See docs/backup-rules.md.
verify_dump() {
    if sqlite_mode; then sqlite_verify_dump "$@"; else mysql_verify_dump "$@"; fi
}

# The SQLite drill: decompress the run's own plaintext copy into a scratch file,
# run SQLite's full integrity check, count what arrived, delete the scratch.
# This IS a restore — a SQLite restore is exactly "decompress the file" — so
# unlike MySQL's it needs no second server, no root password and no scratch
# database, which is why it runs every night rather than on BACKUP_VERIFY_DAY.
sqlite_verify_dump() {
    local plain="$1" scratch result tables rows table count

    VERIFY_LAST_RUN_AT="$(now_utc)"
    log "==> Restore drill into a scratch copy"

    local need free
    need=$(( $(stat -c %s "$plain") * 10 / 1024 ))
    free="$(df -Pk "$BACKUP_DIR" | awk 'NR == 2 { print $4 }')"
    if [ "$free" -lt "$need" ]; then
        VERIFY_LAST_ERROR="skipped: ${free}K free, wanted ${need}K"
        log "==> ${VERIFY_LAST_ERROR}"
        return 0
    fi

    scratch="$(mktemp -p "$BACKUP_DIR" .drill-XXXXXX)"
    if ! gunzip -c "$plain" > "$scratch"; then
        rm_sqlite "$scratch"
        VERIFY_LAST_ERROR="the copy did not decompress"
        return 1
    fi

    # integrity_check answers the single word "ok", or a list of what is wrong.
    result="$(sqlite3 -readonly "$scratch" "PRAGMA integrity_check;" 2>&1)" || result="${result:-sqlite3 could not open the copy}"
    if [ "$result" != "ok" ]; then
        rm_sqlite "$scratch"
        VERIFY_LAST_ERROR="integrity check failed: $(clip "$result")"
        return 1
    fi

    tables="$(sqlite_table_count "$scratch" 2>/dev/null)" || tables=0
    rows=0
    # Exact counts, not an estimate: a household database counts in well under
    # a second, and SQLite keeps no row estimate to read instead.
    while IFS= read -r table; do
        [ -n "$table" ] || continue
        count="$(sqlite3 -readonly "$scratch" "SELECT COUNT(*) FROM \"${table//\"/\"\"}\";" 2>/dev/null)" || count=0
        rows=$(( rows + ${count:-0} ))
    done < <(sqlite3 -readonly "$scratch" \
        "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%';" 2>/dev/null)

    rm_sqlite "$scratch"

    if [ "${tables:-0}" -lt 1 ]; then
        VERIFY_LAST_ERROR="the copy opened but carried no tables"
        return 1
    fi

    VERIFY_TABLES="$tables"
    VERIFY_ROWS_SAMPLED="$rows"
    VERIFY_LAST_ERROR=""
    VERIFY_LAST_SUCCESS_AT="$(now_utc)"
    log "==> Drill restored ${tables} tables, ${rows} rows"
}

mysql_verify_dump() {
    local plain="$1" target tables rows
    target="$(drill_target "$DB_DATABASE")"

    VERIFY_LAST_RUN_AT="$(now_utc)"
    log "==> Restore drill into ${target}"

    # A second copy of the database has to fit beside the live one. Ten times
    # the *compressed* dump is a deliberately crude over-estimate — SQL gzips
    # at roughly 5:1 and InnoDB then adds its indexes back — because the point
    # is to skip a drill that would fill the disk out from under production's
    # mysqld, not to predict InnoDB's appetite exactly.
    local need free
    need=$(( $(stat -c %s "$plain") * 10 / 1024 ))
    free="$(df -Pk "$BACKUP_DIR" | awk 'NR == 2 { print $4 }')"
    if [ "$free" -lt "$need" ]; then
        VERIFY_LAST_ERROR="skipped: ${free}K free, wanted ${need}K"
        log "==> ${VERIFY_LAST_ERROR}"
        return 0
    fi

    # Explicit `|| return`, for the same reason replicate() carries them: every
    # caller reaches this through `verify_dump ... || log`, which turns set -e
    # off for the whole body.
    if ! mysql_root -e "DROP DATABASE IF EXISTS \`${target}\`; CREATE DATABASE \`${target}\`;"; then
        VERIFY_LAST_ERROR="could not create the scratch database"
        return 1
    fi

    if ! gunzip -c "$plain" | mysql_root "$target"; then
        VERIFY_LAST_ERROR="the dump did not load"
        mysql_root -e "DROP DATABASE IF EXISTS \`${target}\`;" || true
        return 1
    fi

    tables="$(mysql_root -N -B -e \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${target}';" || echo 0)"
    rows="$(mysql_root -N -B -e \
        "SELECT IFNULL(SUM(table_rows), 0) FROM information_schema.tables WHERE table_schema = '${target}';" || echo 0)"

    mysql_root -e "DROP DATABASE IF EXISTS \`${target}\`;"

    if [ "$tables" -lt 1 ]; then
        VERIFY_LAST_ERROR="the dump loaded but carried no tables"
        return 1
    fi

    VERIFY_TABLES="$tables"
    VERIFY_ROWS_SAMPLED="$rows"
    VERIFY_LAST_ERROR=""
    VERIFY_LAST_SUCCESS_AT="$(now_utc)"
    log "==> Drill restored ${tables} tables, ~${rows} rows"
}

# Encrypt to every configured recipient. Comma-separated so a break-glass
# second key can be added without re-encrypting anything that already exists.
encrypt_to() {
    local plain="$1" out="$2" recipient
    local -a args=()

    # Trim per recipient, never across the whole list: a global `tr -d
    # [:space:]` deletes the newlines the split has just created, leaving one
    # unterminated line that `read` reports as end-of-input — so the loop runs
    # zero times, age is called with no -r at all, and the run fails at the
    # last possible moment with "missing recipients".
    while IFS= read -r recipient; do
        recipient="${recipient//[[:space:]]/}"
        [ -n "$recipient" ] && args+=(-r "$recipient")
    done < <(printf '%s\n' "$BACKUP_AGE_RECIPIENTS" | tr ',' '\n')

    if [ "${#args[@]}" -eq 0 ]; then
        echo "no usable recipient in BACKUP_AGE_RECIPIENTS" >&2
        return 1
    fi

    age "${args[@]}" -o "$out" "$plain"
}

# Push one artifact offsite. Nothing is ever deleted from the remote here: the
# B2 application key this runs with deliberately lacks deleteFiles, so a
# compromised host cannot hard-delete the offsite history, and retention is a
# bucket lifecycle rule instead. The key can still hide or overwrite a file;
# the lifecycle rule's hidden-version window is what bounds that. See
# docs/backup-rules.md.
replicate() {
    local artifact="$1" name
    name="$(basename "$artifact")"

    # Explicit `|| return`, not set -e. Every caller reaches this through
    # `if ! replicate`, which disables set -e for the entire function body — so
    # without these a failed upload would fall through to the lines below and
    # record an offsite success that never happened.
    rclone copyto --checksum "$artifact" "${BACKUP_REMOTE}/daily/${name}" || return 1

    # A monthly line kept far longer than the dailies, so a corruption noticed
    # in March is still recoverable from January.
    if [ "$(date -u +%d)" = "01" ]; then
        rclone copyto --checksum "$artifact" "${BACKUP_REMOTE}/monthly/${name}" || return 1
    fi

    REMOTE_COPIES="$(rclone lsf "${BACKUP_REMOTE}/daily/" 2>/dev/null | wc -l | tr -d ' ')"
    OFFSITE_LAST_SUCCESS_AT="$(now_utc)"
    OFFSITE_LAST_ERROR=""
}

# One complete cycle. Returns non-zero when the dump itself failed; a failed
# upload or a failed drill is recorded and does not fail the run, because the
# dump on local disk is still a backup and reporting otherwise would train the
# reader to ignore the alert.
run_once() {
    local started ts plain out encrypted stderr
    RUN_ATTEMPT_AT="$(now_utc)"
    started="$(date -u +%s)"
    stderr="$(mktemp)"
    RUN_LOG=""
    RUN_SECONDS=""
    DUMP_BYTES=""

    # last_attempt_at is written BEFORE the work, so a container killed
    # mid-dump reads as a run in progress rather than as a success that never
    # happened. App\Support\BackupHealth::runInProgress() is the other half.
    write_state_json "$RUN_ATTEMPT_AT"

    hc_ping "/start" ""

    ts="$(date -u +%Y%m%d-%H%M%S)"
    plain="${BACKUP_DIR}/${ARTIFACT_STEM}-${ts}${ARTIFACT_EXT}.tmp"
    out="${BACKUP_DIR}/${ARTIFACT_STEM}-${ts}${ARTIFACT_EXT}"

    local attempt=1 ok=0
    while [ "$attempt" -le "$BACKUP_ATTEMPTS" ]; do
        log "==> Dumping ${DB_DATABASE} with $(dump_tool) (attempt ${attempt}/${BACKUP_ATTEMPTS})"
        if dump_to "$plain" "$stderr"; then ok=1; break; fi
        # The client's own message — "Access denied for user 'app'@..." or
        # "Can't connect" — is the whole diagnosis, and it is the one thing a
        # bare exit code does not carry to the status page or the inbox.
        log "    $(clip "$(tail -c 400 "$stderr")")"
        rm -f "$plain"
        attempt=$((attempt + 1))
        [ "$attempt" -le "$BACKUP_ATTEMPTS" ] && sleep $((attempt * 30))
    done

    if [ "$ok" -ne 1 ]; then
        fail "$(dump_tool) failed after ${BACKUP_ATTEMPTS} attempts: $(clip "$(tail -c 300 "$stderr")")"
        rm -f "$stderr"
        return 1
    fi
    rm -f "$stderr"

    if ! gzip -t "$plain" 2>/dev/null; then
        rm -f "$plain"
        fail "the dump did not survive its own integrity check"
        return 1
    fi

    DUMP_BYTES="$(stat -c %s "$plain")"
    log "==> Dumped $(( DUMP_BYTES / 1024 ))K"

    # mysqldump exits 0 for a database it could reach but had no rights to read,
    # producing a well-formed file with a header and nothing else. That file
    # gzips, encrypts and uploads perfectly, and is worth nothing. Checking for
    # at least one CREATE TABLE is what stops a privilege change turning into
    # fourteen days of valid-looking empty backups.
    #
    # SQLite has no privileges to lose, but the same check still catches a copy
    # of the wrong file — a DB_DATABASE pointing at a fresh empty database — which
    # would otherwise back up nothing perfectly every night.
    if sqlite_mode; then
        if ! sqlite_has_tables "$plain"; then
            rm -f "$plain"
            fail "the copy of ${DB_DATABASE} contains no tables — is DB_DATABASE the application's database?"
            return 1
        fi
    elif ! dump_has_tables "$plain"; then
        rm -f "$plain"
        fail "the dump contains no tables — check the backup user's privileges"
        return 1
    fi

    # MySQL drills weekly (it loads a second copy into the server); SQLite
    # drills every run, because its drill is a decompress and a PRAGMA.
    if { sqlite_mode || is_verify_day; } && verify_possible; then
        verify_dump "$plain" || log "==> Drill failed: ${VERIFY_LAST_ERROR}"
    fi

    if [ -n "$BACKUP_AGE_RECIPIENTS" ]; then
        encrypted="${out}.age"
        # Explicit, because with_lock calls this function as `"$@" || status=$?`
        # and an `||` context disables set -e for the whole call tree. Relying
        # on errexit here once already produced a run that failed to encrypt,
        # failed to move the file, and then recorded a success.
        if ! encrypt_to "$plain" "${encrypted}.tmp" || ! mv "${encrypted}.tmp" "$encrypted"; then
            rm -f "$plain" "${encrypted}.tmp"
            fail "the dump could not be encrypted; nothing was kept"
            return 1
        fi
        rm -f "$plain"
        out="$encrypted"
        LAST_ERROR=""
    else
        # No recipients configured. Keeping the plaintext dump is the lesser of
        # the two failures — a backup that does not run is worse than one that
        # is readable by anyone who already has the MySQL volume sitting beside
        # it — but it must never leave this host, so replication is skipped and
        # the state file says why until somebody fixes it.
        mv "$plain" "$out"
        LAST_ERROR="BACKUP_AGE_RECIPIENTS is not set: this dump is unencrypted and was not replicated offsite"
        LAST_ERROR_AT="$(now_utc)"
        log "==> ${LAST_ERROR}"
    fi

    if [ -n "$BACKUP_REMOTE" ] && [ -n "$BACKUP_AGE_RECIPIENTS" ]; then
        log "==> Replicating to ${BACKUP_REMOTE}"
        if ! replicate "$out"; then
            OFFSITE_LAST_ERROR="rclone could not reach the remote"
            log "==> ${OFFSITE_LAST_ERROR}"
        fi
    fi

    # Pruned only after a successful run, so a week of failures never deletes
    # the last dump that worked.
    find "$BACKUP_DIR" -maxdepth 1 -type f -name "${ARTIFACT_STEM}-*${ARTIFACT_EXT}*" \
        -mtime "+${RETENTION_DAYS}" -delete

    LAST_SUCCESS_AT="$(now_utc)"
    CONSECUTIVE_FAILURES=0
    RUN_SECONDS=$(( $(date -u +%s) - started ))

    write_state_json "$RUN_ATTEMPT_AT"
    hc_ping "" "$RUN_LOG"
    log "==> Done in ${RUN_SECONDS}s"
}

fail() {
    LAST_ERROR="$1"
    LAST_ERROR_AT="$(now_utc)"
    CONSECUTIVE_FAILURES=$((CONSECUTIVE_FAILURES + 1))
    RUN_SECONDS=""
    log "==> FAILED: ${LAST_ERROR}"
    # The attempt's own start time, not now: last_attempt_at answers "when did
    # this last try", and overwriting it with the moment of failure loses how
    # long the run had been going.
    write_state_json "${RUN_ATTEMPT_AT:-$LAST_ERROR_AT}"
    hc_ping "/fail" "${RUN_LOG}${LAST_ERROR}"
}

# A manual `--once` must not collide with the timer's own run. mkdir is the
# atomic primitive here because flock is not in this image (util-linux-core is
# partial) and installing a package for one lock is not worth the deploy path.
with_lock() {
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        echo "error: another backup run holds ${LOCK_DIR}" >&2
        return 1
    fi

    # Both halves are needed. The trap covers the container being killed
    # mid-run, which would otherwise leave a lock nothing ever releases; the
    # explicit rmdir covers the ordinary return, because an EXIT trap does not
    # fire when a *function* returns and the timer loop calls this every night.
    trap 'rmdir "$LOCK_DIR" 2>/dev/null || true' EXIT

    local status=0
    "$@" || status=$?

    rmdir "$LOCK_DIR" 2>/dev/null || true
    trap - EXIT

    return "$status"
}

require_env() {
    local missing=""
    [ -n "$DB_DATABASE" ] || missing="${missing} DB_DATABASE"

    case "$DB_CONNECTION" in
        mysql) ;;
        sqlite)
            # A path, and nothing else: there is no server to log in to. The file
            # not existing yet is a run-time failure, not a configuration one —
            # `release` creates it, and the first run reports it if it has not.
            if [ -n "$missing" ]; then
                echo "error: missing required environment:${missing}" >&2
                exit 2
            fi
            case "$DB_DATABASE" in
                /*) ;;
                *) echo "error: DB_DATABASE must be an absolute path in SQLite mode, got '${DB_DATABASE}'" >&2; exit 2 ;;
            esac
            return 0
            ;;
        *) echo "error: DB_CONNECTION must be mysql or sqlite, got '${DB_CONNECTION}'" >&2; exit 2 ;;
    esac

    [ -n "$DB_USERNAME" ] || missing="${missing} DB_USERNAME"
    [ -n "$DB_PASSWORD" ] || missing="${missing} DB_PASSWORD"
    if [ -n "$missing" ]; then
        echo "error: missing required environment:${missing}" >&2
        exit 2
    fi
}

# ---------------------------------------------------------------------------
# --self-test: every pure helper above, against fixtures, with no MySQL, no
# network and no clock. Mirrors .claude/hooks/test-invocation.sh --self-test;
# .github/workflows/tests.yml runs it.
# ---------------------------------------------------------------------------

self_test() {
    local failures=0

    check() {
        local name="$1" expected="$2" actual="$3"
        if [ "$expected" = "$actual" ]; then
            printf '  ok   %s\n' "$name"
        else
            printf '  FAIL %s\n       expected: %s\n       actual:   %s\n' "$name" "$expected" "$actual"
            failures=$((failures + 1))
        fi
    }

    echo "json_escape"
    check "plain text is unchanged" 'all good' "$(json_escape 'all good')"
    check "quotes are escaped" 'he said \"no\"' "$(json_escape 'he said "no"')"
    check "backslashes are escaped" 'C:\\tmp' "$(json_escape 'C:\tmp')"
    check "newlines become \\n" 'one\ntwo' "$(json_escape "$(printf 'one\ntwo')")"
    check "control characters are dropped" 'ab' "$(json_escape "$(printf 'a\001b')")"

    echo "json_str / json_num"
    check "an empty string is null, not \"\"" 'null' "$(json_str '')"
    check "a value is quoted" '"x"' "$(json_str 'x')"
    check "an empty number is null, not 0" 'null' "$(json_num '')"
    check "a number is bare" '42' "$(json_num 42)"

    echo "clip"
    local long
    long="$(clip "$(head -c 2000 /dev/zero | tr '\0' 'x')")"
    check "long messages are cut to the limit" "$ERROR_LIMIT" "${#long}"
    check "whitespace is collapsed" 'a b' "$(clip "$(printf 'a  \n b')")"

    echo "seconds_until"
    # 2026-09-13T00:00:00Z is epoch 1789603200.
    check "later today" "$((9000))" "$(seconds_until 02:30 1789603200)"
    check "already past rolls to tomorrow" "$((86400))" "$(seconds_until 00:00 1789603200)"
    check "one minute before" "60" "$(seconds_until 02:30 $((1789603200 + 8940)))"

    echo "drill_target"
    check "appends a suffix" 'finuoso_drill' "$(drill_target finuoso)"
    check "refuses an empty database" 'refused' "$(drill_target '' 2>/dev/null || echo refused)"

    echo "is_verify_day"
    check "matches" 'yes' "$(is_verify_day 7 7 && echo yes || echo no)"
    check "does not match" 'no' "$(is_verify_day 7 3 && echo yes || echo no)"

    echo "artifact_stem / artifact_ext"
    check "mysql keeps the database name" 'finuoso' "$(artifact_stem mysql finuoso)"
    check "sqlite drops the directory and .sqlite" 'database' \
        "$(artifact_stem sqlite /var/www/html/database/data/database.sqlite)"
    check "sqlite drops .db too" 'money' "$(artifact_stem sqlite /data/money.db)"
    check "mysql artifacts are SQL" '.sql.gz' "$(artifact_ext mysql)"
    check "sqlite artifacts are the file" '.sqlite.gz' "$(artifact_ext sqlite)"

    echo "dump_has_tables"
    local fixtures
    fixtures="$(mktemp -d)"
    printf -- '-- MySQL dump\n' | gzip > "${fixtures}/empty.gz"
    { echo 'CREATE TABLE a (x int);'; seq 1 10; } | gzip > "${fixtures}/small.gz"
    # Several pipe buffers past the match: the shape that SIGPIPEd grep -q.
    { echo 'CREATE TABLE a (x int);'; seq 1 200000; } | gzip > "${fixtures}/large.gz"
    check "a header-only dump has none" 'no' "$(dump_has_tables "${fixtures}/empty.gz" && echo yes || echo no)"
    check "a small dump has one" 'yes' "$(dump_has_tables "${fixtures}/small.gz" && echo yes || echo no)"
    check "a dump larger than a pipe buffer has one" 'yes' "$(dump_has_tables "${fixtures}/large.gz" && echo yes || echo no)"
    rm -rf "$fixtures"

    echo
    if [ "$failures" -eq 0 ]; then
        echo "self-test: all checks passed"
        return 0
    fi
    echo "self-test: ${failures} check(s) failed"
    return 1
}

# ---------------------------------------------------------------------------

init_names() {
    ARTIFACT_STEM="$(artifact_stem "$DB_CONNECTION" "$DB_DATABASE")"
    ARTIFACT_EXT="$(artifact_ext "$DB_CONNECTION")"
}

main() {
    case "${1:-}" in
        --self-test) self_test; exit $? ;;
        --once)
            require_env
            init_names
            mkdir -p "$BACKUP_DIR" "$STATE_DIR"
            load_state
            with_lock run_once
            exit $?
            ;;
        --help|-h)
            sed -n '2,20p' "$0"
            exit 0
            ;;
        '') ;;
        *) echo "error: unknown argument '$1'" >&2; exit 2 ;;
    esac

    require_env
    init_names
    mkdir -p "$BACKUP_DIR" "$STATE_DIR"
    load_state

    log "==> Backing up ${DB_DATABASE} (${DB_CONNECTION}) daily at ${BACKUP_AT} UTC"
    while true; do
        local wait
        wait="$(seconds_until "$BACKUP_AT")"
        log "==> Next run in $(( wait / 3600 ))h $(( (wait % 3600) / 60 ))m"
        sleep "$wait"
        with_lock run_once || true
    done
}

main "$@"
