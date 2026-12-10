#!/bin/sh
# Starts Apache on Railway's $PORT. Runs as root first so it can make the
# Railway volume (mounted on /app/uploads, owned by root) writable for
# Apache's www-data user; Apache itself then runs as www-data.
set -e
PORT="${PORT:-8080}"
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
mkdir -p /app/uploads
chown -R www-data:www-data /app/uploads
exec apache2-foreground
