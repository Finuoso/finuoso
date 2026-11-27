#!/usr/bin/env bash
#
# Deploy (or roll back) one environment to a published image tag.
#
#   ./deploy.sh sha-bfbbcf1        # deploy that build
#   ./deploy.sh v1.4.0             # deploy a release tag
#   ./deploy.sh sha-<previous>     # roll back
#   ./deploy.sh --check v1.4.0     # only ask whether it could deploy; changes nothing
#   ./deploy.sh --self-test        # exercise the pure helpers; needs no Docker
#
# Run it from the environment's own directory — the one holding .env and the
# compose files (e.g. /opt/finuoso, or a self-hosted checkout's root).
# Images are built in CI and only pulled here; nothing is built on this host.
#
# Which compose files make up the stack is COMPOSE_FILE's business, read from
# the environment or .env exactly as `docker compose` itself reads it — so this
# script and every ad-hoc compose command on the host agree on the stack. Unset,
# it is compose.yaml, or docker-compose.prod.yml on a host from before the
# layered files.
#
# THE ORDER IS THE DESIGN. Every image is checked against the registry, then
# pulled, then the script-version guard asks the pulled image, and only then is
# IMAGE_TAG written to .env. A tag that cannot be pulled therefore never touches
# .env, and the failure is named — never pushed, still building, credentials,
# network — rather than surfacing as Docker's bare "failed to resolve reference
# ... not found". Every compose command runs with IMAGE_TAG exported, which is
# also what stops a stale IMAGE_TAG in the operator's shell from silently
# overriding .env (a shell variable beats .env in compose interpolation).
#
# ROLLBACK ROLLS BACK CODE, NOT SCHEMA. Migrations have already run and are not
# reversed by pointing at an older image. If the deploy you are backing out of
# contained a destructive migration, an older image against the new schema is not
# a working system — that case needs a restore from backup (the hosting operator's runbook).
# Reversible migrations are the reason this is usually fine; write them that way.

set -euo pipefail

LEGACY_COMPOSE_FILE=docker-compose.prod.yml
ENV_FILE=.env
HISTORY_FILE=.deploy-history
LOCK_FILE=.deploy.lock
HEALTH_TIMEOUT=180
MIN_FREE_KB=$(( 2 * 1024 * 1024 ))

# This script lives on the host and is the one file a deploy cannot update for
# itself, so a release whose deploy needs a NEW step here will silently skip it
# against a stale copy. Bump this whenever a change to this file must be on the
# host before the release carrying it deploys, and the guard below refuses that
# deploy instead of half-performing it.
#
#   1  the finuoso:announce-release step
#   2  registry preflight that names why a pull would fail; .env written only
#      after the pull; deploy lock and .deploy-history
SCRIPT_VERSION=2

die() { echo "error: $*" >&2; exit 1; }

# ---------------------------------------------------------------------------
# Pure helpers. Everything in this block is exercised by --self-test, which
# needs no Docker, no registry and no .env.
# ---------------------------------------------------------------------------

# lint_tag TAG — prints nothing and returns 0 for a tag worth asking the
# registry about; otherwise prints why not (with the likely intended tag) and
# returns 1. Catches the typos that would otherwise come back as "not found".
lint_tag() {
    local tag=$1 hex
    case "$tag" in
        '') echo "empty tag"; return 1 ;;
        *[!A-Za-z0-9._-]*) echo "'$tag' is not a valid image tag"; return 1 ;;
    esac
    if [[ $tag =~ ^[Vv]?[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ && $tag != v* ]]; then
        echo "release images are tagged with a leading v: did you mean v${tag#V}?"
        return 1
    fi
    if [[ $tag == sha-* ]]; then
        hex=${tag#sha-}
        if ! [[ $hex =~ ^[0-9a-f]{7}$ ]]; then
            hex=${hex,,}
            if [[ $hex =~ ^[0-9a-f]{7}$ ]]; then
                echo "image tags are lowercase: did you mean sha-${hex}?"
            elif [[ $hex =~ ^[0-9a-f]{8,40}$ ]]; then
                echo "CI tags builds with a 7-character short sha: did you mean sha-${hex:0:7}?"
            else
                echo "a sha- tag is 'sha-' plus 7 lowercase hex characters, e.g. sha-bfbbcf1"
            fi
            return 1
        fi
    fi
    if [[ $tag =~ ^[0-9a-f]{7,40}$ ]]; then
        echo "CI builds are tagged sha-<short sha>: did you mean sha-${tag:0:7}?"
        return 1
    fi
    return 0
}

# tag_kind TAG — release | sha | other. Decides which explanation applies.
tag_kind() {
    case "$1" in
        v[0-9]*) echo release ;;
        sha-*) echo sha ;;
        *) echo other ;;
    esac
}

# classify_registry_error TEXT — one word for what a manifest inspect or a pull
# said: not_found | auth | rate_limit | network | unknown. Order matters: an
# auth refusal is checked before "not found", because GHCR answers an
# unauthenticated request with 401 whether or not the tag exists.
classify_registry_error() {
    local text=${1,,}
    case "$text" in
        *toomanyrequests*|*"too many requests"*|*"rate limit"*)
            echo rate_limit ;;
        *unauthorized*|*denied*|*"authentication required"*|*"failed to authorize"*|*" 401 "*|*" 403 "*|*forbidden*)
            echo auth ;;
        *"no such host"*|*"i/o timeout"*|*"tls handshake timeout"*|*"connection refused"*|*"connection reset"*|*"network is unreachable"*|*"request canceled"*|*"context deadline exceeded"*|*"temporary failure in name resolution"*|*"server misbehaving"*|*" 502 "*|*" 503 "*|*" 504 "*|*"bad gateway"*|*"service unavailable"*)
            echo network ;;
        *"manifest unknown"*|*"no such manifest"*|*"not found"*|*"name unknown"*)
            echo not_found ;;
        *)
            echo unknown ;;
    esac
}

# explain_failure TAG LINE... — each LINE is "<class> <image-ref>" for an image
# that could not be resolved, and TOTAL is the number of images in the stack
# (pass it first). Prints the diagnosis and the next command to run. The
# precedence is the classifier's: credentials first, since they make every
# other answer unknowable.
explain_failure() {
    local tag=$1 total=$2; shift 2
    local kind line class ref n_found=0 n_auth=0 n_net=0 n_rate=0 n_unknown=0 net_host=ghcr.io
    local missing=() auth_refs=() unknown_refs=()
    kind=$(tag_kind "$tag")
    for line in "$@"; do
        class=${line%% *}; ref=${line#* }
        case "$class" in
            not_found) n_found=$((n_found + 1)); missing+=("$ref") ;;
            auth) n_auth=$((n_auth + 1)); auth_refs+=("$ref") ;;
            network) n_net=$((n_net + 1)); [[ $ref == */* ]] && net_host=${ref%%/*} ;;
            rate_limit) n_rate=$((n_rate + 1)) ;;
            *) n_unknown=$((n_unknown + 1)); unknown_refs+=("$ref") ;;
        esac
    done

    if [ "$n_auth" -gt 0 ]; then
        echo "The registry refused this host's credentials for:"
        printf '    %s\n' "${auth_refs[@]}"
        echo ""
        echo "Whether ${tag} exists cannot be known until it accepts them: GHCR answers"
        echo "'unauthorized' for a missing tag and a present one alike when not logged in."
        echo "Usually the read:packages token in ~/.docker/config.json has expired or"
        echo "been revoked; 'denied' can also mean the owner in the image path is wrong"
        echo "(GHCR_OWNER in .env). Make a new classic token with only read:packages, then:"
        echo ""
        echo "    read -rs GHCR_TOKEN   # paste at the blank prompt"
        echo "    echo \"\$GHCR_TOKEN\" | docker login ghcr.io -u <github-user> --password-stdin"
        echo "    unset GHCR_TOKEN"
        echo ""
        echo "and run this again. (README.md, \"Installing\".)"
        return
    fi
    if [ "$n_rate" -gt 0 ]; then
        echo "The registry is rate-limiting this host. Wait a few minutes and run this again."
        return
    fi
    if [ "$n_net" -gt 0 ]; then
        echo "The registry could not be reached (DNS, network or an outage at ${net_host})."
        echo "Check 'curl -sI https://${net_host}/v2/' from this host and run this again."
        return
    fi
    if [ "$n_found" -gt 0 ] && [ "$n_found" -lt "$total" ]; then
        echo "${tag} exists for some images but not these:"
        printf '    %s\n' "${missing[@]}"
        echo ""
        echo "All images come from one Release images run, so one of its build legs"
        echo "failed (or is still running). Look at that run and re-run the failed leg:"
        echo ""
        echo "    gh run list --workflow=release.yml --branch $( [ "$kind" = release ] && echo "$tag" || echo master )"
        return
    fi
    if [ "$n_found" -gt 0 ]; then
        case "$kind" in
            release)
                echo "No image is tagged ${tag} on the registry. Either:"
                echo ""
                echo "  - the tag was never pushed (or not cut yet). From your checkout:"
                echo "        git ls-remote --tags origin ${tag}"
                echo "  - or its Release images build has not finished — it takes 2–4 minutes"
                echo "    after the tag is pushed — or it failed:"
                echo "        gh run list --workflow=release.yml --branch ${tag}"
                ;;
            sha)
                echo "No image is tagged ${tag} on the registry. sha- images exist only for"
                echo "the commit at the HEAD of each push to master, and not at all for a push"
                echo "that changed only docs (release.yml's paths-ignore). A commit pushed"
                echo "together with later ones never gets its own image. The newest that does:"
                echo ""
                echo "    gh run list --workflow=release.yml --branch master -L 5"
                echo ""
                echo "(Each run's summary names its exact deploy command.)"
                ;;
            *)
                echo "No image is tagged ${tag} on the registry. Images are tagged vX.Y.Z"
                echo "(release tags) or sha-<7 hex> (master builds)."
                ;;
        esac
        return
    fi
    echo "The registry check failed for a reason this script does not recognise:"
    printf '    %s\n' "${unknown_refs[@]}"
    echo "The registry's own words are above."
}

# rollback_target HISTORY_FILE TAG — the most recent tag that deployed
# healthily and is not TAG itself; empty when the history holds none.
rollback_target() {
    local file=$1 tag=$2
    [ -f "$file" ] || return 0
    awk -v tag="$tag" '$5 == "ok" && $4 != tag { last = $4 } END { if (last != "") print last }' "$file"
}

# write_image_tag FILE TAG — set IMAGE_TAG in place, preserving everything else
# and leaving FILE.bak; appended if the key is absent, so a first deploy against
# a template that predates IMAGE_TAG still works.
write_image_tag() {
    local file=$1 tag=$2
    if grep -qE '^IMAGE_TAG=' "$file"; then
        sed -i.bak -E "s|^IMAGE_TAG=.*|IMAGE_TAG=${tag}|" "$file"
    else
        cp "$file" "${file}.bak"
        printf '\nIMAGE_TAG=%s\n' "$tag" >> "$file"
    fi
}

# ---------------------------------------------------------------------------
# --self-test: every pure helper above, against fixtures. Real registry
# wording comes from docker manifest inspect and compose pull against GHCR.
# ---------------------------------------------------------------------------
self_test() {
    local fails=0 got tmp

    expect() { # expect NAME WANT GOT
        if [ "$2" != "$3" ]; then
            echo "FAIL: $1: want '$2', got '$3'" >&2
            fails=$((fails + 1))
        fi
    }
    expect_match() { # expect_match NAME NEEDLE HAYSTACK
        case "$3" in
            *"$2"*) ;;
            *) echo "FAIL: $1: '$2' not in output:" >&2; printf '    %s\n' "$3" >&2; fails=$((fails + 1)) ;;
        esac
    }

    # lint_tag
    local t
    for t in v0.3.0 v1.0.0-rc.1 sha-ea9a6d3 custom-build; do
        got=$(lint_tag "$t") || expect "lint accepts $t" "" "$got"
    done
    got=$(lint_tag 0.3.0) && expect "lint refuses bare semver" refused accepted
    expect_match "lint bare semver" "did you mean v0.3.0?" "$got"
    got=$(lint_tag V0.3.0) || true
    expect_match "lint capital V" "did you mean v0.3.0?" "$got"
    got=$(lint_tag sha-ea9a6d31) || true
    expect_match "lint long sha" "did you mean sha-ea9a6d3?" "$got"
    got=$(lint_tag sha-EA9A6D3) || true
    expect_match "lint upper sha" "lowercase: did you mean sha-ea9a6d3?" "$got"
    got=$(lint_tag sha-xyz) || true
    expect_match "lint junk sha" "7 lowercase hex" "$got"
    got=$(lint_tag ea9a6d3) || true
    expect_match "lint bare sha" "did you mean sha-ea9a6d3?" "$got"
    got=$(lint_tag 'v1;rm') || true
    expect_match "lint bad chars" "not a valid image tag" "$got"

    # tag_kind
    expect "kind release" release "$(tag_kind v0.3.0)"
    expect "kind sha" sha "$(tag_kind sha-ea9a6d3)"
    expect "kind other" other "$(tag_kind latest)"

    # classify_registry_error — compose pull (containerd) and docker manifest inspect wording
    expect "class compose not found" not_found "$(classify_registry_error \
        'failed to resolve reference "ghcr.io/finuoso/finuoso-app:v0.3.0": ghcr.io/finuoso/finuoso-app:v0.3.0: not found')"
    expect "class manifest unknown" not_found "$(classify_registry_error 'manifest unknown: manifest unknown')"
    expect "class no such manifest" not_found "$(classify_registry_error 'no such manifest: ghcr.io/finuoso/finuoso-app:v9.9.9')"
    expect "class unauthorized" auth "$(classify_registry_error \
        'Get "https://ghcr.io/v2/finuoso/finuoso-app/manifests/v0.2.7": unauthorized')"
    expect "class denied" auth "$(classify_registry_error \
        'Get "https://ghcr.io/v2/nosuchowner/finuoso-app/manifests/v0.2.7": denied')"
    expect "class compose auth" auth "$(classify_registry_error \
        'failed to resolve reference "ghcr.io/x/y:v1": failed to authorize: failed to fetch oauth token: unexpected status: 401 Unauthorized')"
    expect "class auth beats not found" auth "$(classify_registry_error 'unauthorized: authentication required ... not found')"
    expect "class dns" network "$(classify_registry_error \
        'Get "https://ghcr.io/v2/": dial tcp: lookup ghcr.io on 127.0.0.53:53: no such host')"
    expect "class timeout" network "$(classify_registry_error 'net/http: TLS handshake timeout')"
    expect "class 503" network "$(classify_registry_error 'unexpected status from HEAD request: 503 Service Unavailable')"
    expect "class rate" rate_limit "$(classify_registry_error 'toomanyrequests: retry later')"
    expect "class unknown" unknown "$(classify_registry_error 'something else entirely')"

    # explain_failure
    got=$(explain_failure v0.3.0 3 "not_found ghcr.io/o/finuoso-app:v0.3.0" \
        "not_found ghcr.io/o/finuoso-web:v0.3.0" "not_found ghcr.io/o/finuoso-backup:v0.3.0")
    expect_match "explain release missing" "git ls-remote --tags origin v0.3.0" "$got"
    expect_match "explain release building" "--branch v0.3.0" "$got"
    got=$(explain_failure sha-ea9a6d3 3 "not_found a" "not_found b" "not_found c")
    expect_match "explain sha head-of-push" "HEAD of each push to master" "$got"
    got=$(explain_failure v0.3.0 3 "not_found ghcr.io/o/finuoso-backup:v0.3.0")
    expect_match "explain partial" "build legs" "$got"
    expect_match "explain partial names image" "finuoso-backup:v0.3.0" "$got"
    got=$(explain_failure v0.3.0 3 "not_found a" "auth b")
    expect_match "explain auth first" "docker login ghcr.io" "$got"
    got=$(explain_failure v0.3.0 3 "network ghcr.io/o/finuoso-app:v0.3.0")
    expect_match "explain network" "https://ghcr.io/v2/" "$got"
    got=$(explain_failure v0.3.0 3 "unknown a")
    expect_match "explain unknown" "does not recognise" "$got"

    tmp=$(mktemp -d)

    # rollback_target
    expect "rollback none" "" "$(rollback_target "$tmp/missing" v0.3.0)"
    printf '%s\n' \
        "2026-11-01T00:00:00Z v0.2.5 -> v0.2.6 ok" \
        "2026-11-13T00:00:00Z v0.2.6 -> v0.2.7 ok" \
        "2026-11-20T00:00:00Z v0.2.7 -> v0.3.0 failed:health" > "$tmp/hist"
    expect "rollback last ok" v0.2.7 "$(rollback_target "$tmp/hist" v0.3.0)"
    expect "rollback skips self" v0.2.6 "$(rollback_target "$tmp/hist" v0.2.7)"

    # write_image_tag
    printf 'APP_KEY=x\nIMAGE_TAG=v0.2.7\nOTHER=y\n' > "$tmp/env"
    write_image_tag "$tmp/env" v0.3.0
    expect "env rewrite" "APP_KEY=x|IMAGE_TAG=v0.3.0|OTHER=y" "$(paste -sd'|' "$tmp/env")"
    expect "env backup" "APP_KEY=x|IMAGE_TAG=v0.2.7|OTHER=y" "$(paste -sd'|' "$tmp/env.bak")"
    printf 'APP_KEY=x\n' > "$tmp/env2"
    write_image_tag "$tmp/env2" v0.3.0
    expect "env append" "IMAGE_TAG=v0.3.0" "$(tail -1 "$tmp/env2")"
    expect "env append backup" "APP_KEY=x" "$(cat "$tmp/env2.bak")"

    rm -rf "$tmp"

    if [ "$fails" -gt 0 ]; then
        echo "self-test: $fails check(s) failed" >&2
        return 1
    fi
    echo "self-test: all checks passed"
}

# ---------------------------------------------------------------------------
# Arguments
# ---------------------------------------------------------------------------

CHECK_ONLY=0
case "${1:-}" in
    --self-test) [ $# -eq 1 ] || die "usage: $(basename "$0") --self-test"; self_test; exit $? ;;
    --check) CHECK_ONLY=1; shift ;;
esac

[ $# -eq 1 ] || die "usage: $(basename "$0") [--check] <image-tag>"
TAG=$1

if ! why=$(lint_tag "$TAG"); then
    die "refusing tag '$TAG': $why"
fi

# ---------------------------------------------------------------------------
# The environment
# ---------------------------------------------------------------------------

[ -f "$ENV_FILE" ] || die "no $ENV_FILE here. Run this from the environment directory."
if [ -z "${COMPOSE_FILE:-}" ]; then
    COMPOSE_FILE=$(grep -E '^COMPOSE_FILE=' "$ENV_FILE" | tail -1 | cut -d= -f2- | tr -d "\"'" || true)
fi
# Unset means the single default file. A self-hosted checkout has compose.yaml
# (and, until it is deleted, the legacy file beside it — which must never win);
# a hosted environment not yet cut over has only the legacy file.
if [ -z "$COMPOSE_FILE" ]; then
    if [ -f compose.yaml ]; then COMPOSE_FILE=compose.yaml; else COMPOSE_FILE=$LEGACY_COMPOSE_FILE; fi
fi
export COMPOSE_FILE

IFS=: read -ra compose_files <<< "$COMPOSE_FILE"
for f in "${compose_files[@]}"; do
    [ -f "$f" ] || die "no $f here (COMPOSE_FILE=$COMPOSE_FILE). Run this from the environment directory."
done

PREVIOUS=$(grep -E '^IMAGE_TAG=' "$ENV_FILE" | head -1 | cut -d= -f2- || true)
[ -n "$PREVIOUS" ] || PREVIOUS='(none)'

if [ -n "${IMAGE_TAG:-}" ] && [ "${IMAGE_TAG}" != "$PREVIOUS" ] && [ "${IMAGE_TAG}" != "$TAG" ]; then
    echo "==> note: this shell exports IMAGE_TAG=${IMAGE_TAG}, which overrides .env for every" >&2
    echo "    docker compose command run from it. This deploy ignores it; 'unset IMAGE_TAG'." >&2
fi

# Every compose command below resolves the TARGET stack. The shell variable wins
# over .env in interpolation, so .env can stay untouched until the very end.
export IMAGE_TAG=$TAG

compose() { docker compose "$@"; }

# One deploy per environment at a time: two interleaved runs would each restore
# the other's .env. flock is util-linux, present on any Debian-family host.
if command -v flock >/dev/null 2>&1; then
    exec 9>"$LOCK_FILE"
    flock -n 9 || die "another deploy is running in this directory ($LOCK_FILE is held)."
fi

record() { # record OUTCOME
    [ "$CHECK_ONLY" -eq 1 ] && return 0
    printf '%s %s -> %s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$PREVIOUS" "$TAG" "$1" >> "$HISTORY_FILE" || true
}

rollback_hint() {
    local target
    target=$(rollback_target "$HISTORY_FILE" "$TAG")
    [ -n "$target" ] || target=$PREVIOUS
    echo "$(basename "$0") $target"
}

echo "==> $PREVIOUS -> $TAG"

# ---------------------------------------------------------------------------
# Preflight: can every image in the target stack be resolved? Read-only.
# ---------------------------------------------------------------------------

mapfile -t IMAGES < <(compose config --images 2>/dev/null | sort -u)
if [ "${#IMAGES[@]}" -eq 0 ]; then
    echo "==> docker compose could not resolve the stack's images:" >&2
    compose config --images >&2 || true
    record failed:config
    die "fix the compose files or .env above, then run this again. Nothing has been changed."
fi

# Release images: anything carrying the target tag. Third-party images (mysql,
# caddy) are pulled too, but their tags are the compose files' business.
OURS=()
for img in "${IMAGES[@]}"; do
    [[ $img == *":${TAG}" ]] && OURS+=("$img")
done
if [ "${#OURS[@]}" -eq 0 ]; then
    record failed:config
    die "no image in $COMPOSE_FILE uses IMAGE_TAG (images: ${IMAGES[*]}). Is this the right directory?"
fi

# Free space, warning only: a pull that runs the disk out fails with an error
# that names neither the disk nor the image.
docker_root=$(docker info --format '{{.DockerRootDir}}' 2>/dev/null || true)
if [ -n "$docker_root" ]; then
    free_kb=$(df -Pk "$docker_root" 2>/dev/null | awk 'NR == 2 { print $4 }' || true)
    if [[ ${free_kb:-} =~ ^[0-9]+$ ]] && [ "$free_kb" -lt "$MIN_FREE_KB" ]; then
        echo "==> warning: only $(( free_kb / 1024 )) MB free under $docker_root;" \
             "'docker image prune' reclaims old layers" >&2
    fi
fi

HAVE_MANIFEST=0
docker manifest inspect --help >/dev/null 2>&1 && HAVE_MANIFEST=1

# probe_images MODE — ask the registry about each release image one at a time,
# filling FAILURES with "<class> <image>" and echoing a line per image.
# MODE=manifest reads only the manifest; MODE=pull pulls the image itself (the
# fallback where `docker manifest` is missing, and cheap when layers are cached).
# Per image, because compose pull stops at the first failure and marks the rest
# "Interrupted" — its own output cannot tell one missing image from all of them.
probe_images() {
    local mode=$1 img out class
    FAILURES=()
    for img in "${OURS[@]}"; do
        if [ "$mode" = manifest ]; then
            out=$(docker manifest inspect "$img" 2>&1 >/dev/null) && { echo "    ok         $img"; continue; }
        else
            out=$(docker pull -q "$img" 2>&1 >/dev/null) && { echo "    ok         $img"; continue; }
        fi
        class=$(classify_registry_error "$out")
        printf '    %-11s%s\n               %s\n' "$class" "$img" "$out" >&2
        FAILURES+=("$class $img")
    done
}

# Every failure is network-shaped (worth a retry, or an offline deploy).
failures_all_transient() {
    local line
    for line in "${FAILURES[@]}"; do
        case "${line%% *}" in network|rate_limit) ;; *) return 1 ;; esac
    done
}

# 0 every image resolves; 1 some do not (explained); 2 the registry is
# unreachable but every image is already on this host, so the pull is skipped
# and a rollback to a tag deployed before still works offline.
preflight() {
    local img offline_ok=1
    if [ "$HAVE_MANIFEST" -eq 0 ]; then
        echo "==> note: 'docker manifest' is unavailable; a failed pull will be diagnosed instead" >&2
        return 0
    fi
    echo "==> Checking ${#OURS[@]} image(s) on the registry"
    probe_images manifest
    [ "${#FAILURES[@]}" -eq 0 ] && return 0

    failures_all_transient || offline_ok=0
    for img in "${OURS[@]}"; do
        docker image inspect "$img" >/dev/null 2>&1 || offline_ok=0
    done
    if [ "$offline_ok" -eq 1 ]; then
        echo "==> warning: the registry cannot be reached, but every ${TAG} image is already" >&2
        echo "    on this host; deploying from those." >&2
        return 2
    fi
    echo "" >&2
    explain_failure "$TAG" "${#OURS[@]}" "${FAILURES[@]}" >&2
    echo "" >&2
    return 1
}

preflight_status=0
preflight || preflight_status=$?

if [ "$CHECK_ONLY" -eq 1 ]; then
    if [ "$preflight_status" -eq 1 ]; then
        echo "==> check: ${TAG} cannot be deployed here yet (reason above). Nothing was changed."
        exit 1
    fi
    if [ "$preflight_status" -eq 2 ]; then
        echo "==> check: ${TAG} is already on this host, though the registry cannot be reached. Nothing was changed."
        exit 0
    fi
    echo "==> check: ${TAG} can be pulled; './$(basename "$0") ${TAG}' should proceed. Nothing was changed."
    exit 0
fi

if [ "$preflight_status" -eq 1 ]; then
    record failed:preflight
    die "nothing has been changed; .env still says IMAGE_TAG=$PREVIOUS."
fi

# ---------------------------------------------------------------------------
# Pull, before .env is touched. Its output is left alone — captured, compose
# loses the terminal and prints every layer as its own line — and a failure is
# diagnosed afterwards by probing each image. Network trouble is retried.
# ---------------------------------------------------------------------------

if [ "$preflight_status" -eq 0 ]; then
    attempt=1
    while :; do
        if [ "$attempt" -eq 1 ]; then echo "==> Pulling images"; else echo "==> Pulling images (attempt $attempt)"; fi
        if compose pull; then
            break
        fi
        echo "" >&2
        echo "==> the pull failed; asking the registry about each ${TAG} image" >&2
        if [ "$HAVE_MANIFEST" -eq 1 ]; then probe_images manifest; else probe_images pull; fi
        if [ "${#FAILURES[@]}" -gt 0 ] && failures_all_transient && [ "$attempt" -lt 3 ]; then
            delay=$(( attempt * 10 ))
            echo "==> registry unreachable; retrying in ${delay}s" >&2
            sleep "$delay"
            attempt=$((attempt + 1))
            continue
        fi
        echo "" >&2
        if [ "${#FAILURES[@]}" -gt 0 ]; then
            explain_failure "$TAG" "${#OURS[@]}" "${FAILURES[@]}" >&2
        else
            # Every release image resolves, so the failure was a third-party
            # image (mysql, caddy) or something local, such as the disk.
            echo "Every ${TAG} image resolves, so the pull failed on something else: a" >&2
            echo "third-party image in the compose files, or this host (disk space, the" >&2
            echo "Docker daemon). The pull's own error is above." >&2
        fi
        echo "" >&2
        record failed:pull
        die "nothing has been changed; .env still says IMAGE_TAG=$PREVIOUS."
    done
fi

# ---------------------------------------------------------------------------
# Now that the image is here, ask it what version of this script it shipped with.
#
# Deliberately DIRECTIONAL: it refuses only when the image is NEWER than the copy
# on this host, which is the stale-host case. A rollback pulls an image whose
# script is older — or predates the marker entirely, reading as 0 — and must
# still deploy, so that case proceeds untouched. Plain file equality would have
# blocked the emergency path.
#
# It reports rather than repairs. A script that overwrites itself mid-run cannot
# affect the run doing the overwriting (bash reads it incrementally), so the
# missed step would be missed anyway; and copying it would mean this host
# executing whatever a pulled image contains, which is a trust boundary the whole
# point of keeping these files on the host is to hold.
# ---------------------------------------------------------------------------

image_script_version() {
    compose run --rm --no-deps -T --entrypoint cat app /var/www/html/docker/deploy.sh 2>/dev/null \
        | grep -m1 '^SCRIPT_VERSION=' | cut -d= -f2 || true
}

IMAGE_SCRIPT_VERSION=$(image_script_version)

# Anything unreadable — an image predating the marker, a daemon hiccup — reads as
# 0 and proceeds. This is a guard against a known mistake, not a lock, and
# failing a deploy over a diagnostic that did not answer is the worse trade.
case "$IMAGE_SCRIPT_VERSION" in
    ''|*[!0-9]*) IMAGE_SCRIPT_VERSION=0 ;;
esac

if [ "$IMAGE_SCRIPT_VERSION" -gt "$SCRIPT_VERSION" ]; then
    record refused:script-version
    echo "error: ${TAG} ships deploy.sh v${IMAGE_SCRIPT_VERSION}; this host has v${SCRIPT_VERSION}." >&2
    echo "       That release needs deploy steps this copy does not have, so it would" >&2
    echo "       deploy and skip them silently. Nothing has been changed." >&2
    echo "" >&2
    echo "       Take the new script out of the image you just pulled:" >&2
    echo "" >&2
    echo "         IMAGE_TAG=${TAG} COMPOSE_FILE=${COMPOSE_FILE} docker compose run --rm --no-deps -T \\" >&2
    echo "             --entrypoint cat app /var/www/html/docker/deploy.sh > deploy.sh.new" >&2
    echo "         mv deploy.sh.new deploy.sh && chmod +x deploy.sh" >&2
    echo "" >&2
    echo "       Read it, check the upgrade notes for any .env keys it needs, then run" >&2
    echo "       this again. (IMAGE_TAG= is needed because .env still names $PREVIOUS.)" >&2
    exit 1
fi

# ---------------------------------------------------------------------------
# Commit to the tag, then start it.
# ---------------------------------------------------------------------------

write_image_tag "$ENV_FILE" "$TAG"

restore_env() {
    if [ -f "${ENV_FILE}.bak" ]; then
        mv "${ENV_FILE}.bak" "$ENV_FILE"
        echo "==> restored $ENV_FILE to IMAGE_TAG=$PREVIOUS"
    fi
}

echo "==> Starting (release runs migrations first, then app/queue/nginx)"
if ! compose up -d --remove-orphans; then
    echo "" >&2
    echo "==> the stack did not start. The release container's last words (migrations):" >&2
    compose logs --tail=80 release >&2 || true
    compose ps >&2 || true
    restore_env
    record failed:up
    echo "" >&2
    echo "    Migrations may have run in part before the failure. Containers that did" >&2
    echo "    start are on ${TAG}." >&2
    die "deploy failed. Roll back with: $(rollback_hint)"
fi

# The health gate. nginx's healthcheck requests /up, which App\Listeners\
# VerifyDatabaseHealth extends to open a database connection — so this proves
# nginx -> php-fpm -> Laravel -> the database, not merely that a container is running.
health_failed() {
    compose ps >&2 || true
    compose logs --tail=50 release app nginx >&2 || true
    record failed:health
    die "deploy failed. Roll back with: $(rollback_hint)"
}

echo "==> Waiting for health (up to ${HEALTH_TIMEOUT}s)"
deadline=$(( $(date +%s) + HEALTH_TIMEOUT ))
while :; do
    status=$(compose ps --format '{{.Health}}' nginx 2>/dev/null | head -1 || true)

    case "$status" in
        healthy)
            break
            ;;
        unhealthy)
            echo "==> nginx reports unhealthy" >&2
            health_failed
            ;;
    esac

    if [ "$(date +%s)" -ge "$deadline" ]; then
        echo "==> timed out waiting for health (last status: ${status:-unknown})" >&2
        health_failed
    fi

    sleep 3
done

rm -f "${ENV_FILE}.bak"
record ok

# Release notes go out only from a deploy that is already serving traffic, which is
# why this sits below the health gate rather than beside the migration: an
# announcement is a consequence of a working release, and there is no unsending one.
#
# The command is idempotent (release_announcements.version is unique), so a redeploy
# of the same tag and a rollback to an older one both send nothing, and it is gated
# on ANNOUNCE_RELEASES so only production actually mails anyone.
#
# `|| echo` is load-bearing twice over: `set -e` is on, and rolling back to an image
# published before this command existed would otherwise turn a successful rollback
# into a reported failure. A missed announcement is never worth failing a deploy that
# is already up.
echo "==> Announcing release to users"
compose exec -T app php artisan finuoso:announce-release \
    || echo "==> warning: announcement step failed; the deploy itself is healthy" >&2

echo "==> Healthy. Running ${TAG}"
compose ps
