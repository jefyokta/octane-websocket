#!/usr/bin/env bash
# Run from the package root. Only a brand new disposable application is supported.
set -euo pipefail
package="$(cd "$(dirname "$0")/.." && pwd)"
cd "$package"
if [[ -e clean ]]; then echo 'clean already exists, choose a fresh checkout' >&2; exit 1; fi
composer create-project laravel/laravel clean '^13.0' --no-install --no-scripts
cd clean
composer config repositories.websocket "{\"type\":\"path\",\"url\":\"$package\",\"options\":{\"versions\":{\"jefyokta/octane-websocket\":\"dev-main\"}}}"
composer require jefyokta/octane-websocket:dev-main --no-update
composer update --no-dev --no-scripts
cat > .env <<EOF
APP_NAME=SocketTest
APP_ENV=local
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=http://127.0.0.1:19243
LOG_CHANNEL=stderr
OCTANE_SERVER=swoole
OCTANE_WEBSOCKET=true
OCTANE_WS_SECRET=$(openssl rand -hex 32)
OCTANE_WS_INTERNAL_URL=http://127.0.0.1:19243
BROADCAST_CONNECTION=octane-websocket
DB_CONNECTION=sqlite
SESSION_DRIVER=array
QUEUE_CONNECTION=database
CACHE_STORE=array
EOF
touch database/database.sqlite
cp ../tests/fixture/[A-Z]*.php app/
cp ../tests/fixture/config.php config/octane-websocket.php
cp ../tests/fixture/routes.php routes/web.php
cp ../tests/fixture/console.php routes/console.php
php artisan package:discover
php artisan migrate --force
php artisan config:cache
exec php artisan octane:start --server=swoole --host=127.0.0.1 --port=19243 --workers=2 --task-workers=1 --max-requests=100000
