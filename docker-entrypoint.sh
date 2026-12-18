#!/bin/sh
set -eu

mkdir -p storage/app/backups storage/app/private storage/app/public
ln -sfn ../storage/app/public public/storage

if [ "${1:-}" = "apache2-foreground" ]; then
    PORT="${PORT:-3000}"
    sed -i "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
    sed -i "s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
fi

exec "$@"
