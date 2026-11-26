#!/bin/sh
set -e

php artisan doctor
php artisan reconcile:rebuild-schedule
exec /usr/bin/supervisord -c /etc/supervisord.conf
