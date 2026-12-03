#!/bin/sh
# Installed as /usr/local/bin/php. The real interpreter is php.real.
#
# php-fpm is a different binary and is not wrapped. It starts as root and
# serves as www-data. Artisan invoked as root — the entrypoint, and
# `docker exec ... php artisan` — used to write the file cache as root. The
# web process then could not delete those files, so a setting saved in the
# admin kept its old value for the hour the cache entry lived.
#
# Only artisan drops privileges. `php -r` and every other invocation stay as
# the caller.

set -eu

REAL="${PHP_REAL:-/usr/local/bin/php.real}"

if [ "$(id -u)" -eq 0 ]; then
    for arg in "$@"; do
        case "$arg" in
            artisan|*/artisan)
                # setpriv keeps the container environment. runuser would clear
                # it, and a migrate with no APP_KEY or database config is worse
                # than the cache bug this exists to prevent. HOME is moved off
                # /root so www-data is not pointed at a directory it cannot use.
                exec setpriv --reuid=www-data --regid=www-data --init-groups -- \
                    env HOME=/tmp USER=www-data LOGNAME=www-data \
                    "$REAL" "$@"
                ;;
        esac
    done
fi

exec "$REAL" "$@"
