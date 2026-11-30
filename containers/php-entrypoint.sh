#!/usr/bin/env bash
set -euo pipefail
cd "/workspace/$APP_DIR"
chown hzapp:hzapp vendor bootstrap/cache
runuser -u hzapp -- mkdir -p bootstrap/cache/views
runuser -u hzapp -- composer install --no-interaction --prefer-dist --no-dev --no-scripts
runuser -u hzapp -- php artisan config:clear
runuser -u hzapp -- php artisan package:discover --ansi
if [[ "$APP_DIR" == server-laravel && "${1:-}" == apache2-foreground ]]; then
    # O PID 1 supervisiona os dois processos: parar/crashar qualquer um encerra
    # o outro, incluindo docker stop/restart sem passar pelo stop.sh.
    runuser -u hzapp -- php /workspace/scripts/setup/game_clock.php &
    clock_pid=$!
    docker-php-entrypoint "$@" &
    web_pid=$!
    cleanup() {
        kill -TERM "$web_pid" "$clock_pid" 2>/dev/null || true
        wait "$web_pid" 2>/dev/null || true
        wait "$clock_pid" 2>/dev/null || true
    }
    trap cleanup EXIT
    trap 'exit 0' TERM INT
    status=0
    wait -n "$web_pid" "$clock_pid" || status=$?
    exit "$status"
fi
exec docker-php-entrypoint "$@"
