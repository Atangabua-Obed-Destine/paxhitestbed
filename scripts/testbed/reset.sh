#!/bin/bash
# Put the testbed back to its clean start, for the next training group:
#
#   sudo bash /var/www/paxhi-testbed/scripts/testbed/reset.sh
#
# Everything trainees entered is thrown away and everybody is signed out.
# paxhi.org is not touched. Takes about three minutes.
set -euo pipefail

APP=/var/www/paxhi-testbed
LIVE=paxhi_testbed
KEEP=/var/lib/paxhi-testbed
WEB=paxtestbed

[ "$(id -u)" = 0 ] || { echo "Run with sudo."; exit 1; }
[ -f "$KEEP/clean.sql.gz" ] || { echo "There is no clean copy yet: run rebuild.sh first."; exit 1; }

cd "$APP"
sudo -u $WEB php8.2 artisan down --retry=60 || true
trap 'sudo -u $WEB php8.2 artisan up' EXIT

mysql -e "drop database if exists $LIVE; create database $LIVE character set utf8mb4 collate utf8mb4_unicode_ci"
zcat "$KEEP/clean.sql.gz" | mysql "$LIVE"
rsync -a --delete "$KEEP/uploads/" "$APP/public/uploads/"
# Attachments, sessions and half-made PDFs.
find storage/app storage/tmp storage/framework/sessions storage/framework/cache/data -type f ! -name .gitignore -delete
# The resit and admission fee screens write to .env.
[ -f "$KEEP/env" ] && cat "$KEEP/env" > .env
find storage/logs -name '*.log' -delete

# The clean copy may be older than the code.
sudo -u $WEB php8.2 artisan migrate --force --no-interaction
sudo -u $WEB php8.2 artisan cache:clear || true
sudo -u $WEB php8.2 artisan view:clear
echo "The testbed is back to its clean start."
