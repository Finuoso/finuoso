#!/usr/bin/env bash
#
# Checks, in a built app image, that php-fpm can append to a log file root made,
# and that the queue and scheduler do not run as root.
#
# `release` and `docker compose exec` log as root and the rest as www-data, into the same
# files, and whichever writes first on a new day creates them. The fix has two
# halves, `permission` in config/logging.php and the setgid bit on storage/logs in
# entrypoint.sh, and neither works alone, so this runs both the way a deployed
# container does. The PHP suite cannot: it is one user, and never the entrypoint.
#
#   docker/php/log-permissions-test.sh <app image>     tests.yml runs it on every push

set -euo pipefail

if [ "${1:-}" != --in-container ]; then
    image=${1:?usage: log-permissions-test.sh <app image>}
    self=$(cd "$(dirname "$0")" && pwd -P)/$(basename "$0")
    # A throwaway key: the entrypoint refuses to start a production container without one.
    exec docker run --rm --entrypoint bash \
        -e APP_ENV=production -e "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)" \
        -e DB_CONNECTION=sqlite -e DB_DATABASE=/tmp/log-test/database.sqlite \
        -v "$self:/log-permissions-test.sh:ro" \
        "$image" /log-permissions-test.sh --in-container
fi

cd /var/www/html

# One line to every channel that writes a file, read from the config so a channel
# added later is covered. Prints each channel, and exits 1 if any write threw.
cat > /tmp/log-to-every-file.php <<'PHP'
<?php
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$channels = array_keys(array_filter(
    config('logging.channels'),
    fn (array $channel) => in_array($channel['driver'] ?? null, ['single', 'daily'], true),
));
$failed = $channels === [];

foreach ($channels as $channel) {
    try {
        Illuminate\Support\Facades\Log::channel($channel)->critical('log permissions test');
        echo "  ok    {$channel}\n";
    } catch (Throwable $e) {
        $failed = true;
        echo "  FAIL  {$channel}: ", strtok($e->getMessage(), "\n"), "\n";
    }
}

exit($failed ? 1 : 0);
PHP
chmod 644 /tmp/log-to-every-file.php

# The image ships no logs. Cleared anyway, so root is certain to be the creator.
rm -f storage/logs/*.log

echo "root, through the entrypoint, creates the day's files:"
entrypoint.sh php /tmp/log-to-every-file.php | grep -E '^  (ok|FAIL) '

if [ -z "$(find storage/logs -name '*.log' -user root)" ]; then
    echo "FAIL: root created no log file, so nothing below would be tested." >&2
    exit 1
fi

echo "www-data, as php-fpm's workers run, appends to them:"
if ! setpriv --reuid=www-data --regid=www-data --init-groups php /tmp/log-to-every-file.php; then
    ls -l storage/logs >&2
    echo "FAIL: php-fpm could not log. See 'permission' in config/logging.php" \
         "and the setgid bit in docker/php/entrypoint.sh." >&2
    exit 1
fi

echo "the queue and scheduler, through the entrypoint, are not root:"
for worker in "artisan queue:work" "artisan schedule:work"; do
    # sh stands in for the worker: $0 carries the words the entrypoint looks for.
    who=$(entrypoint.sh sh -c 'id -un' "php $worker" | tail -1)
    if [ "$who" != www-data ]; then
        echo "FAIL: $worker would run as $who. See the end of docker/php/entrypoint.sh." >&2
        exit 1
    fi
    echo "  ok    $worker"
done
