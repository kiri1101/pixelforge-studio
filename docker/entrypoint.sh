#!/bin/sh
set -e

php artisan doctor
php artisan pricing:ensure || true
php artisan reconcile:rebuild-schedule
exec /usr/bin/supervisord -c /etc/supervisord.conf
