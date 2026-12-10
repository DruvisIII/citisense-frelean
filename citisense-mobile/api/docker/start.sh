#!/bin/sh
# Starts Apache on Railway's $PORT. Runs as root first so it can make the
# Railway volume (mounted on /app/uploads, owned by root) writable for
# Apache's www-data user; Apache itself then runs as www-data.
set -e
PORT="${PORT:-8080}"

# Apache may load exactly one MPM, and PHP (mod_php) needs mpm_prefork.
# Switch off any other MPM (mpm_event / mpm_worker) that the build enabled.
echo "citisense-start: MPMs enabled before start: $(ls /etc/apache2/mods-enabled | grep '^mpm_' | tr '\n' ' ')"
for f in /etc/apache2/mods-enabled/mpm_*; do
  case "$f" in
    */mpm_prefork.load|*/mpm_prefork.conf) ;;
    *) [ -e "$f" ] || [ -L "$f" ] && rm -f "$f" ;;
  esac
done
[ -e /etc/apache2/mods-enabled/mpm_prefork.load ] || a2enmod -q mpm_prefork

sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
mkdir -p /app/uploads
chown -R www-data:www-data /app/uploads

echo "citisense-start: listening on port ${PORT}"
apache2ctl configtest
exec apache2-foreground
