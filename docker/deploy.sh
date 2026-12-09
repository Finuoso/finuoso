#!/usr/bin/env bash
#
# Deploy (or roll back) one environment to a published image tag.
#
#   ./deploy.sh sha-bfbbcf1        # deploy that build
#   ./deploy.sh v1.4.0             # deploy a release tag
#   ./deploy.sh sha-<previous>     # roll back
#   ./deploy.sh --check v1.4.0     # only ask whether it could deploy; changes nothing
#   ./deploy.sh --allow-local-changes v1.4.0   # deploy despite host files that differ from the tag
#   ./deploy.sh --self-test        # exercise the pure helpers; needs no Docker
#
# Run it from the environment's own directory — the one holding .env and the
# compose files (e.g. /opt/finuoso, or a self-hosted checkout's root).
# Images are built in CI and only pulled here; nothing is built on this host.
#
# A self-hosted install is a checkout of a release tag, never of a branch, and an
# upgrade or a rollback moves the checkout to the tag before deploying it:
#
#   git fetch --tags
#   git checkout v1.4.0            # git warns of a 'detached HEAD': that is expected
#   docker/deploy.sh v1.4.0
#
# THE HOST-FILE GUARD. A deploy runs with this directory's compose files and this
# script, not the image's, so a checkout on master (or on an older tag) would start
# a release under a stack definition that is not that release's. Inside a git
# checkout, a release tag is therefore refused unless it is a tag here and every
# host file — each COMPOSE_FILE entry, docker/deploy.sh, deploy/caddy/Caddyfile —
# is identical to that tag's, uncommitted edits included. It compares files, not
# commits: master with the same host files deploys, and so does a branch of your
# own that touches none of them. An untracked layer file of your own is in neither
# the tag nor git's index and compares equal. --allow-local-changes turns the
# refusal into a note, for a host file changed deliberately. A sha- tag, and a
# directory that is not the top of a checkout (files copied up, an archive), skip it.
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
# auth refusal is checked before "not found", because GHCR refuses a request
# (a stale stored login, a private image) the same whether or not the tag
# exists.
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
        # The release images are public, so a refusal is never a missing login.
        # It is a wrong owner in the image path, or a stored ghcr.io login that
        # has gone stale: docker sends it even for a public image, and GHCR then
        # answers 'denied' for an image it would serve anonymously.
        echo "The registry refused this host's request for:"
        printf '    %s\n' "${auth_refs[@]}"
        echo ""
        echo "Whether ${tag} exists cannot be known until it accepts the request. The"
        echo "release images are public and need no login, so this is usually one of:"
        echo ""
        echo "  - GHCR_OWNER in .env names the wrong owner. Leave it unset for the"
        echo "    published images."
        echo "  - This host has a ghcr.io login in ~/.docker/config.json that has expired"
        echo "    or been revoked. docker sends it even for a public image. Remove it:"
        echo ""
        echo "        docker logout ghcr.io"
        echo ""
        echo "If GHCR_OWNER points at private images of your own, log in again instead"
        echo "with a classic token that has only read:packages:"
        echo ""
        echo "    read -rs GHCR_TOKEN   # paste at the blank prompt"
        echo "    echo \"\$GHCR_TOKEN\" | docker login ghcr.io -u <github-user> --password-stdin"
        echo "    unset GHCR_TOKEN"
        echo ""
        echo "Then run this again."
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

# indent PREFIX TEXT — TEXT with PREFIX before each of its lines.
indent() {
    local line
    while IFS= read -r line; do printf '%s%s\n' "$1" "$line"; done <<< "$2"
}

# in_checkout — 0 when the current directory is the top of a git work tree, which
# is what a self-hosted install is. Only the top counts: an install that merely
# sits somewhere inside an unrelated repository (a dotfiles repo in $HOME, say)
# has no release tags to compare with, and must not be refused for it.
in_checkout() {
    local top
    command -v git >/dev/null 2>&1 || return 1
    top=$(git rev-parse --show-toplevel 2>/dev/null) || return 1
    [ "$top" = "$(pwd -P)" ]
}

# host_files ROOT COMPOSE_FILE — the files a deploy runs with, one per line,
# each once: every COMPOSE_FILE entry, this script and the edge Caddyfile, as
# paths relative to ROOT. An entry outside the checkout is the operator's own
# file and cannot be a release's, so it is left out rather than handed to git,
# which would refuse it.
host_files() {
    local root=$1 f
    local -a list
    IFS=: read -ra list <<< "$2"
    for f in "${list[@]}" docker/deploy.sh deploy/caddy/Caddyfile; do
        f=${f#"$root"/}
        f=${f#./}
        case "$f" in ''|/*|..|../*|*/../*) continue ;; esac
        echo "$f"
    done | awk '!seen[$0]++'
}

# check_host_files TAG FILE... — run inside a checkout: compare FILEs in the
# working tree, uncommitted edits included, with TAG. Returns 0 when they match;
# 1 when TAG is not a tag here; 2 when they differ, printing the differing paths
# one per line; 3 when git could not compare them, printing its own words. A path
# in neither TAG nor git's index (an untracked layer file) compares equal.
check_host_files() {
    local tag=$1 rc=0 out
    shift
    git rev-parse -q --verify "refs/tags/${tag}^{commit}" >/dev/null || return 1
    out=$(git diff --quiet "$tag" -- "$@" 2>&1) || rc=$?
    case "$rc" in
        0) return 0 ;;
        1) git diff --name-only "$tag" -- "$@"; return 2 ;;
        *) echo "$out"; return 3 ;;
    esac
}

# guard_host_files TAG ALLOW DEPLOY_CMD FILE... — the host-file guard's verdict,
# printed for the operator. Returns 0 to proceed and 1 to refuse. ALLOW is 1 for
# --allow-local-changes, which turns a difference into a note but cannot stand in
# for a missing tag, since then there is nothing to compare against. DEPLOY_CMD
# is the command to run again once the checkout has moved.
guard_host_files() {
    local tag=$1 allow=$2 cmd=$3 rc=0 out
    shift 3
    out=$(check_host_files "$tag" "$@") || rc=$?
    case "$rc" in
        0) return 0 ;;
        1)
            echo "error: ${tag} is not a tag in this checkout, so its host files cannot be"
            echo "       compared with these. Fetch it and move the checkout to it:"
            echo ""
            echo "         git fetch --tags && git checkout ${tag}"
            echo "         ${cmd} ${tag}"
            echo ""
            echo "       git calls the result a 'detached HEAD'; that is expected for a deployment."
            [ "$allow" -eq 1 ] && echo "       --allow-local-changes cannot skip this: there is nothing to compare with."
            echo "       Nothing has been changed."
            return 1
            ;;
        2)
            if [ "$allow" -eq 1 ]; then
                echo "==> note: --allow-local-changes: these host files differ from ${tag}'s, and"
                echo "    are deployed as they are:"
                indent '        ' "$out"
                return 0
            fi
            echo "error: these host files differ from ${tag}'s:"
            indent '           ' "$out"
            echo "       A deploy runs with this checkout's files, so ${tag} would start under"
            echo "       a stack that is not ${tag}'s. Move the checkout to the tag:"
            echo ""
            echo "         git fetch --tags && git checkout ${tag}"
            echo "         ${cmd} ${tag}"
            echo ""
            echo "       git calls the result a 'detached HEAD'; that is expected for a deployment."
            echo "       If a difference is an edit of your own ('git diff -- <file>' shows it),"
            echo "       move it into a layer file of its own named in COMPOSE_FILE, then drop it"
            echo "       with 'git checkout -- <file>' (docs/upgrade-notes.md, 'Keeping your own"
            echo "       compose changes'); or add --allow-local-changes to deploy it as it is."
            echo "       Nothing has been changed."
            return 1
            ;;
        *)
            if [ "$allow" -eq 1 ]; then
                echo "==> note: --allow-local-changes: git could not compare the host files with ${tag}:"
                indent '    ' "$out"
                return 0
            fi
            echo "error: git could not compare the host files with ${tag}:"
            indent '           ' "$out"
            echo "       Add --allow-local-changes to deploy them unchecked. Nothing has been changed."
            return 1
            ;;
    esac
}

# rollback_command TARGET IN_CHECKOUT ALLOW — the command that puts TARGET back.
# In a checkout a release tag is checked out first, or the guard would refuse the
# rollback for running the newer release's host files against the older images.
rollback_command() {
    local target=$1 in_checkout=$2 allow=$3 script flag=''
    [ "$allow" -eq 1 ] && flag=' --allow-local-changes'
    if [ "$in_checkout" -eq 1 ]; then
        script=docker/deploy.sh
    else
        script=$(basename "$0")
    fi
    if [ "$in_checkout" -eq 1 ] && [ "$(tag_kind "$target")" = release ]; then
        echo "git checkout ${target} && ${script}${flag} ${target}"
        echo "       (git calls the result a 'detached HEAD'; that is expected.)"
    else
        echo "${script}${flag} ${target}"
    fi
}

# proceed_command TARGET IN_CHECKOUT ALLOW — the deploy that --check's success
# line names. A clone runs the script as docker/deploy.sh; a host with no clone
# keeps it beside .env. It carries --allow-local-changes when the check did,
# since without it the deploy would stop where the check was let through.
proceed_command() {
    local target=$1 in_checkout=$2 allow=$3 script flag=''
    [ "$allow" -eq 1 ] && flag=' --allow-local-changes'
    if [ "$in_checkout" -eq 1 ]; then
        script=docker/deploy.sh
    else
        script="./$(basename "$0")"
    fi
    echo "${script}${flag} ${target}"
}

# script_version_fix TARGET IN_CHECKOUT COMPOSE_FILE PREVIOUS — how to get the
# deploy.sh that TARGET's image ships, when this copy is older. In a clone a
# release tag already carries it, so the fix is the tag checkout: copying the
# image's script in instead would leave the checkout differing from the tag,
# which the host-file guard then refuses. A sha- tag skips the guard, so a clone
# takes the image's copy into docker/, and a host with no clone keeps the script
# beside .env, where it always has.
script_version_fix() {
    local target=$1 in_checkout=$2 compose_file=$3 previous=$4 dest=deploy.sh
    if [ "$in_checkout" -eq 1 ] && [ "$(tag_kind "$target")" = release ]; then
        echo "Move the checkout to the release, which carries the matching script:"
        echo ""
        echo "  git fetch --tags && git checkout ${target}"
        echo "  docker/deploy.sh ${target}"
        echo ""
        echo "If docker/deploy.sh holds an edit of your own, git refuses the checkout:"
        echo "carry the edit over to the release's script by hand. Check the upgrade"
        echo "notes for any .env keys the release needs."
        return
    fi
    [ "$in_checkout" -eq 1 ] && dest=docker/deploy.sh
    echo "Take the new script out of the image you just pulled:"
    echo ""
    echo "  IMAGE_TAG=${target} COMPOSE_FILE=${compose_file} docker compose run --rm --no-deps -T \\"
    echo "      --entrypoint cat app /var/www/html/docker/deploy.sh > ${dest}.new"
    echo "  mv ${dest}.new ${dest} && chmod +x ${dest}"
    echo ""
    echo "Read it, check the upgrade notes for any .env keys it needs, then run"
    echo "this again. (IMAGE_TAG= is needed because .env still names ${previous}.)"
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
    expect_match "explain auth first" "docker logout ghcr.io" "$got"
    expect_match "explain auth names owner" "GHCR_OWNER" "$got"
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

    # host_files
    expect "host files default" "compose.yaml|docker/deploy.sh|deploy/caddy/Caddyfile" \
        "$(host_files /srv/f compose.yaml | paste -sd'|')"
    expect "host files layered" "compose.yaml|compose.mysql.yaml|compose.local.yaml|docker/deploy.sh|deploy/caddy/Caddyfile" \
        "$(host_files /srv/f compose.yaml:./compose.mysql.yaml:/srv/f/compose.local.yaml | paste -sd'|')"
    expect "host files outside the checkout" "compose.yaml|docker/deploy.sh|deploy/caddy/Caddyfile" \
        "$(host_files /srv/f compose.yaml:/etc/finuoso/extra.yaml:../extra.yaml:compose.yaml | paste -sd'|')"

    # rollback_command
    expect "rollback cmd no checkout" "$(basename "$0") v0.3.4" "$(rollback_command v0.3.4 0 0)"
    got=$(rollback_command v0.3.4 1 0)
    expect "rollback cmd checkout" "git checkout v0.3.4 && docker/deploy.sh v0.3.4" "$(head -1 <<< "$got")"
    expect_match "rollback cmd detached" "detached HEAD" "$got"
    expect "rollback cmd checkout sha" "docker/deploy.sh sha-ea9a6d3" "$(rollback_command sha-ea9a6d3 1 0)"
    expect "rollback cmd override" "git checkout v0.3.4 && docker/deploy.sh --allow-local-changes v0.3.4" \
        "$(rollback_command v0.3.4 1 1 | head -1)"

    # proceed_command
    expect "proceed no checkout" "./$(basename "$0") v0.3.4" "$(proceed_command v0.3.4 0 0)"
    expect "proceed checkout" "docker/deploy.sh v0.3.4" "$(proceed_command v0.3.4 1 0)"
    expect "proceed override" "docker/deploy.sh --allow-local-changes v0.3.4" "$(proceed_command v0.3.4 1 1)"

    # script_version_fix
    got=$(script_version_fix v0.3.4 1 compose.yaml v0.3.3)
    expect_match "script fix checkout release" "git fetch --tags && git checkout v0.3.4" "$got"
    [[ $got == *"deploy.sh.new"* ]] && { echo "FAIL: script fix checkout release: copies from the image" >&2; fails=$((fails + 1)); }
    got=$(script_version_fix sha-ea9a6d3 1 compose.yaml v0.3.3)
    expect_match "script fix checkout sha" "mv docker/deploy.sh.new docker/deploy.sh" "$got"
    got=$(script_version_fix v0.3.4 0 compose.yaml:compose.mysql.yaml v0.3.3)
    expect_match "script fix no checkout" "mv deploy.sh.new deploy.sh" "$got"
    expect_match "script fix no checkout compose" "COMPOSE_FILE=compose.yaml:compose.mysql.yaml" "$got"
    expect_match "script fix previous" ".env still names v0.3.3" "$got"

    # The host-file guard, against a throwaway repository. HOME and XDG point
    # into it so the operator's own git config (signing, hooks) stays out; git
    # here predates GIT_CONFIG_GLOBAL. The subshell keeps that and its cd to
    # itself, and hands its failures back as its exit status.
    # shellcheck disable=SC2030,SC2031
    (
        export HOME=$tmp XDG_CONFIG_HOME=$tmp/xdg GIT_CONFIG_NOSYSTEM=1
        export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.invalid
        export GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.invalid
        fails=0
        local files=(compose.yaml compose.local.yaml docker/deploy.sh deploy/caddy/Caddyfile) rc
        mkdir -p "$tmp/repo/docker" "$tmp/repo/deploy/caddy" "$tmp/not-top" && cd "$tmp/repo" || exit 1
        git init -q .
        echo 'services: {}' > compose.yaml
        echo '#!/bin/sh' > docker/deploy.sh
        chmod +x docker/deploy.sh
        echo ':80' > deploy/caddy/Caddyfile
        echo 'docs' > README.md
        git add -A && git commit -qm one && git tag v1.0.0

        rc=0; in_checkout || rc=$?
        expect "in checkout at top" 0 "$rc"
        rc=0; (cd docker && in_checkout) || rc=$?
        expect "in checkout below top" 1 "$rc"
        rc=0; (cd "$tmp/not-top" && in_checkout) || rc=$?
        expect "in checkout outside a repo" 1 "$rc"

        rc=0; got=$(guard_host_files v1.0.0 0 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard files equal" "0|" "$rc|$got"

        rc=0; got=$(guard_host_files v2.0.0 0 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard tag missing refuses" 1 "$rc"
        expect_match "guard tag missing fetch" "git fetch --tags && git checkout v2.0.0" "$got"
        expect_match "guard tag missing deploy" "docker/deploy.sh v2.0.0" "$got"
        rc=0; got=$(guard_host_files v2.0.0 1 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard tag missing overridden still refuses" 1 "$rc"
        expect_match "guard tag missing override says why" "cannot skip this" "$got"

        echo 'services: {app: {}}' > compose.yaml
        rc=0; got=$(guard_host_files v1.0.0 0 'docker/deploy.sh --check' "${files[@]}") || rc=$?
        expect "guard uncommitted edit refuses" 1 "$rc"
        expect_match "guard names the file" "compose.yaml" "$got"
        expect_match "guard prints the checkout" "git fetch --tags && git checkout v1.0.0" "$got"
        expect_match "guard prints the same command" "docker/deploy.sh --check v1.0.0" "$got"
        expect_match "guard says detached is expected" "detached HEAD" "$got"
        rc=0; got=$(guard_host_files v1.0.0 1 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard override proceeds" 0 "$rc"
        expect_match "guard override names the file" "compose.yaml" "$got"
        expect_match "guard override is a note" "note: --allow-local-changes" "$got"

        git commit -qam two
        rc=0; got=$(guard_host_files v1.0.0 0 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard committed change refuses" 1 "$rc"
        git checkout -q v1.0.0 -- compose.yaml && git commit -qm three

        touch compose.yaml docker/deploy.sh
        echo 'services: {mine: {}}' > compose.local.yaml
        echo 'more docs' > README.md && git commit -qam four
        rc=0; got=$(guard_host_files v1.0.0 0 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard ignores untracked layer, other commits, mtimes" "0|" "$rc|$got"

        chmod -x docker/deploy.sh
        rc=0; got=$(guard_host_files v1.0.0 0 docker/deploy.sh "${files[@]}") || rc=$?
        expect "guard mode change refuses" 1 "$rc"
        expect_match "guard mode change names the script" "docker/deploy.sh" "$got"
        chmod +x docker/deploy.sh
        exit "$fails"
    ) || fails=$((fails + $?))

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
ALLOW_LOCAL=0
USAGE="usage: $(basename "$0") [--check] [--allow-local-changes] <image-tag>"
if [ "${1:-}" = --self-test ]; then
    [ $# -eq 1 ] || die "usage: $(basename "$0") --self-test"
    self_test; exit $?
fi
while [ $# -gt 0 ]; do
    case "$1" in
        --check) CHECK_ONLY=1; shift ;;
        --allow-local-changes) ALLOW_LOCAL=1; shift ;;
        -*) die "unknown option '$1'. $USAGE" ;;
        *) break ;;
    esac
done

[ $# -eq 1 ] || die "$USAGE"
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

# The host-file guard (see the top of this file). It runs before anything is
# pulled or written, the lock file included, so a refusal leaves .env and the
# deploy history exactly as they were — for --check as much as for a deploy.
IN_CHECKOUT=0
in_checkout && IN_CHECKOUT=1
if [ "$IN_CHECKOUT" -eq 1 ] && [ "$(tag_kind "$TAG")" = release ]; then
    deploy_cmd=docker/deploy.sh
    [ "$CHECK_ONLY" -eq 1 ] && deploy_cmd+=" --check"
    [ "$ALLOW_LOCAL" -eq 1 ] && deploy_cmd+=" --allow-local-changes"
    mapfile -t guarded < <(host_files "$PWD" "$COMPOSE_FILE")
    guard_host_files "$TAG" "$ALLOW_LOCAL" "$deploy_cmd" "${guarded[@]}" >&2 || exit 1
elif [ "$IN_CHECKOUT" -eq 0 ] && [ -e .git ] && command -v git >/dev/null 2>&1; then
    # A checkout git will not read — most often one owned by another user, which
    # git refuses as 'dubious ownership' — would otherwise skip the guard silently.
    echo "==> note: this looks like a git checkout, but git could not read it, so the host" >&2
    echo "    files were not compared with ${TAG}. git says:" >&2
    git rev-parse --show-toplevel 2>&1 >/dev/null | sed 's/^/        /' >&2 || true
fi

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
    rollback_command "$target" "$IN_CHECKOUT" "$ALLOW_LOCAL"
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
    echo "==> check: ${TAG} can be pulled; '$(proceed_command "$TAG" "$IN_CHECKOUT" "$ALLOW_LOCAL")' should proceed. Nothing was changed."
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
    script_version_fix "$TAG" "$IN_CHECKOUT" "$COMPOSE_FILE" "$PREVIOUS" | sed 's/^./       &/' >&2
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
