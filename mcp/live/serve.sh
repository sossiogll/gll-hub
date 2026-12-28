#!/bin/sh
# serve.sh <address>: a gllHub with invented data, for the tests in ../live_test.go. Its database starts empty and is left behind.
set -eu
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
touch "$work/hub.sqlite"
APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export APP_KEY APP_ENV=testing APP_DEBUG=false APP_URL="http://$1"
export DB_CONNECTION=sqlite DB_DATABASE="$work/hub.sqlite" CACHE_STORE=file SESSION_DRIVER=array QUEUE_CONNECTION=sync
export GLLHUB_DEFAULT_LANGUAGE=en GLLHUB_LANGUAGES=en,it,fr GLLHUB_API_PER_MINUTE=10000
export PHP_CLI_SERVER_WORKERS=4 LOG_CHANNEL=stderr
php artisan migrate --force --no-interaction >&2
exec php -S "$1" mcp/live/router.php
