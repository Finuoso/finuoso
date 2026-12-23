#!/bin/sh
set -e

# Defaults to local; a production deploy sets APP_ENV=production in the container
# environment so the permissive dev conveniences below never run in the open.
APP_ENV_EFFECTIVE="${APP_ENV:-local}"

git config --global --add safe.directory /var/www/html

if [ "$APP_ENV_EFFECTIVE" = "production" ]; then
    # Config comes entirely from the container environment (docker-compose.prod.yml's
    # env_file:) — there is no .env file on disk in this image (.dockerignore excludes
    # it) and none should be created here: a key written by `key:generate` into an
    # ephemeral container filesystem would vanish on restart and silently rotate on
    # every deploy, invalidating every session/remember-me token/2FA secret.
    case "$APP_KEY" in
        base64:*) ;;
        *)
            # Must be a bare `docker run`, NOT a compose service. Every service in
            # docker-compose.prod.yml inherits APP_ENV=production and the empty
            # APP_KEY from env_file:, so it would land right back on this branch and
            # exit before artisan ever ran — the instruction failing as it is printed.
            # --entrypoint php skips this script altogether: without it a bare run
            # takes the local branch below, which writes a .env and migrates and
            # seeds a throwaway database first, and the key arrives as the last of
            # some ninety lines (found by the clean-clone install test, 2026-11-27).
            echo "Refusing to start: APP_KEY is not set to a real key. Generate one with" \
                 "'docker run --rm --entrypoint php ghcr.io/<owner>/finuoso-app:<tag> artisan key:generate --show'" \
                 "and set it in .env on the host before deploying." >&2
            exit 1
            ;;
    esac

    # The other way a production container can be wrong in a way nobody sees.
    # APP_DEBUG=true serves a stack trace, the environment and the resolved
    # config to whoever triggers an exception, on an app holding complete
    # financial histories. config/app.php already defaults it false, so this
    # only catches an explicit mistake in the host's .env — which is exactly
    # where it would be made, and it is the kind that survives for months
    # because the site looks fine.
    #
    # Until this, the only detection was after the fact: a red banner on
    # /settings/status that somebody has to be looking at.
    case "$(printf '%s' "${APP_DEBUG:-false}" | tr '[:upper:]' '[:lower:]')" in
        true|1|on|yes)
            echo "Refusing to start: APP_DEBUG is enabled in a production environment." \
                 "A stack trace there exposes the environment and the resolved config." \
                 "Set APP_DEBUG=false in .env on the host." >&2
            exit 1
            ;;
    esac
else
    if [ ! -f .env ]; then
        cp .env.example .env
    fi

    if ! grep -q '^APP_KEY=base64' .env; then
        php artisan key:generate --no-interaction
    fi
fi

if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction --no-progress
fi

# Dev/test convenience only. A deployed stack runs migrations explicitly via the
# one-shot `release` service instead, without ever auto-seeding the owner account
# — and app, queue and scheduler all pass through here, so a migrate in this
# branch would be three of them racing one schema.
if [ "$APP_ENV_EFFECTIVE" != "production" ] && [ "${DB_CONNECTION:-sqlite}" = "sqlite" ] && [ ! -f database/database.sqlite ]; then
    touch database/database.sqlite
    chmod 666 database/database.sqlite
    php artisan migrate --seed --no-interaction
fi

# A deployed SQLite install (compose.yaml) keeps its database on a volume named by
# DB_DATABASE. Create the empty file here, before the chown below, so `release`
# migrates into a file php-fpm's www-data workers can write. SQLite gives the
# -wal and -shm files it creates later the database file's own owner even when
# root opens it (the CLI containers run as root), so the file is the only thing
# that needs its ownership set.
SQLITE_FILE=""
if [ "$APP_ENV_EFFECTIVE" = "production" ] && [ "${DB_CONNECTION:-}" = "sqlite" ] && [ -n "${DB_DATABASE:-}" ]; then
    SQLITE_FILE="$DB_DATABASE"
    mkdir -p "$(dirname "$SQLITE_FILE")"
    [ -f "$SQLITE_FILE" ] || touch "$SQLITE_FILE"
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

# Warm the framework caches per-container, not in the one-shot `release` service.
# release declares no volumes and then exits, so caches it wrote to bootstrap/cache
# and storage/framework/views died with it while app/queue served every request
# un-cached. Warming here is also the more correct place: config:cache snapshots
# *this* container's environment, which is why it must not be baked into the image
# either (one image is promoted between test and prod, with different secrets and
# APP_URL). Must run after the mkdir above (.dockerignore strips
# storage/framework/views, so view:cache has nowhere to write otherwise) and before
# the chown below, or php-fpm inherits root-owned cache files.
# release sets SKIP_CACHE_WARM=1: its only job is the migration.
if [ "$APP_ENV_EFFECTIVE" = "production" ] && [ -z "$SKIP_CACHE_WARM" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
fi

if [ "$APP_ENV_EFFECTIVE" = "production" ]; then
    # Owned by the php-fpm worker user, not world-writable: a compromised sibling
    # process on the host must not be able to rewrite compiled Blade views.
    chown -R www-data:www-data storage bootstrap/cache database
    find storage bootstrap/cache -type d -exec chmod 775 {} +
    find storage bootstrap/cache -type f -exec chmod 664 {} +
    # setgid: a log file anyone creates here takes the directory's group,
    # www-data, rather than its creator's. `release` and `docker compose exec`
    # run as root, and a day's log file root made first was one php-fpm could
    # not append to
    # (see the `permission` note in config/logging.php, which is the other half).
    # Set after the chmod 775 above on purpose, so nothing between clears it.
    chmod g+s storage/logs
    chmod 775 database
    [ -f database/database.sqlite ] && chmod 664 database/database.sqlite
    if [ -n "$SQLITE_FILE" ]; then
        # Its directory too: SQLite creates the -wal and -shm files beside it.
        chown www-data:www-data "$(dirname "$SQLITE_FILE")" "$SQLITE_FILE"
        chmod 775 "$(dirname "$SQLITE_FILE")"
        chmod 664 "$SQLITE_FILE"
    fi
else
    # Dev on a bind mount with mismatched host/container UIDs: keep it simple.
    # Except the OAuth signing keys, which league/oauth2-server refuses if they
    # are more open than 660: opening them broke MCP and the client API with a
    # 500 on every restart. Deployed installs sign from PASSPORT_*_KEY instead.
    find storage bootstrap/cache -type d -exec chmod 777 {} +
    find storage bootstrap/cache -type f ! -name 'oauth-*.key' -exec chmod 666 {} +
    chmod 777 database
    [ -f database/database.sqlite ] && chmod 666 database/database.sqlite
fi

# The queue and the scheduler run as www-data, like php-fpm's workers: neither
# needs root, and a job that turned hostile should not have it. Dropped here
# rather than with `user:` in the compose files, since everything above needs
# root (the chown is what lets these two write at all, on volumes an older
# release filled as root). `release` stays root, and so does anything started
# with `docker compose exec`, which never runs this script. setpriv execs, so
# the worker is still the process Docker signals to stop.
if [ "$APP_ENV_EFFECTIVE" = "production" ]; then
    case "$*" in
        *"artisan queue:"*|*"artisan schedule:"*)
            export HOME=/var/www
            exec setpriv --reuid=www-data --regid=www-data --init-groups "$@"
            ;;
    esac
fi

exec "$@"
