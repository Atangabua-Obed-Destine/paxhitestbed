#!/bin/bash
# Make the training data again from the real school's database. Run as root:
#
#   sudo bash /var/www/paxhi-testbed/scripts/testbed/rebuild.sh
#
# The real data only ever sits in a build database that the testbed website
# has no access to. It is copied to the website's database once every person
# in it has been replaced and a second look has found nobody. If that look
# finds somebody, the build is deleted and the testbed stays as it was.
#
# Needed only when paxhi.org has changed enough to be worth copying again (new
# programmes, fees, accounts). To give trainees a clean start: reset.sh.
set -euo pipefail

APP=/var/www/paxhi-testbed
SOURCE=paxhi_prod
SOURCE_UPLOADS=/var/www/paxhi/public/uploads
LIVE=paxhi_testbed
BUILD=paxhi_testbed_build
KEEP=/var/lib/paxhi-testbed           # the clean copy reset.sh goes back to
WEB=paxtestbed                        # the Linux user the testbed runs as
PASSWORDS=/root/.paxhi_testbed_logins # TESTBED_PASSWORD=, TESTBED_ADMIN_PASSWORD=

[ "$(id -u)" = 0 ] || { echo "Run with sudo."; exit 1; }
[ -f "$PASSWORDS" ] || { echo "$PASSWORDS is missing."; exit 1; }
# shellcheck disable=SC1090
. "$PASSWORDS"
mkdir -p "$KEEP"; chmod 700 "$KEEP"

finish() {
    mysql -e "drop database if exists $BUILD; drop user if exists '$BUILD'@'localhost'" || true
}
trap finish EXIT
finish

echo "1. Copying $SOURCE to the build database"
KEY=$(openssl rand -hex 24)
mysql -e "create database $BUILD character set utf8mb4 collate utf8mb4_unicode_ci;
          create user '$BUILD'@'localhost' identified by '$KEY';
          grant all on $BUILD.* to '$BUILD'@'localhost'"
# The audit log is emptied anyway and is most of the size.
mysqldump --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --ignore-table="$SOURCE.audit_logs" "$SOURCE" | mysql "$BUILD"
mysqldump --no-data --no-tablespaces --set-gtid-purged=OFF "$SOURCE" audit_logs | mysql "$BUILD"

echo "2. Copying the school's own pictures (no uploads about people)"
UP="$KEEP/uploads.new"
rm -rf "$UP"; mkdir -p "$UP"
for d in setting letterhead slider gallery news programs about-us project course web-event dynamic-popups print-setting marksheet-setting application-setting; do
    [ -d "$SOURCE_UPLOADS/$d" ] && cp -r "$SOURCE_UPLOADS/$d" "$UP/"
done
# Faculty pictures without the deans; ID card designs without the signed one.
mkdir -p "$UP/faculties" "$UP/templates" "$UP/editor" "$UP/student"
find "$SOURCE_UPLOADS/faculties" -maxdepth 1 -type f ! -iname '*Id*.png' -exec cp {} "$UP/faculties/" \;
cp "$SOURCE_UPLOADS/templates/paxid.jpg" "$SOURCE_UPLOADS/templates/staffid.jpg" "$UP/templates/" 2>/dev/null || true
# safe_editor_images in the config; the rest become "SAMPLE ONLY" pictures.
for f in $(grep -oE "editor_[A-Za-z0-9_]+\.(png|jpe?g|gif|webp)" "$APP/config/testbed.php"); do
    cp "$SOURCE_UPLOADS/editor/$f" "$UP/editor/" 2>/dev/null || true
done
rsync -a --delete "$UP/" "$APP/public/uploads/"
chown -R $WEB:www-data "$APP/public/uploads"

echo "3. Replacing every person"
cd "$APP"
# Handed over by name: sudo writes whatever is on its command line to the log.
export DB_DATABASE=$BUILD DB_USERNAME=$BUILD DB_PASSWORD="$KEY" TESTBED_DATABASE=$BUILD TESTBED_PASSWORD TESTBED_ADMIN_PASSWORD
PASS=DB_DATABASE,DB_USERNAME,DB_PASSWORD,TESTBED_DATABASE,TESTBED_PASSWORD,TESTBED_ADMIN_PASSWORD
sudo --preserve-env=$PASS -u $WEB php8.2 artisan migrate --force --no-interaction
if ! sudo --preserve-env=$PASS -u $WEB php8.2 -d memory_limit=1G artisan testbed:anonymise; then
    echo "STOPPED: the copy is not clean. The testbed keeps its previous data."
    exit 1
fi

echo "4. Keeping the clean copy"
mysqldump --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF "$BUILD" | gzip > "$KEEP/clean.sql.gz.new"
zcat "$KEEP/clean.sql.gz.new" | tail -1 | grep -q "Dump completed" || { echo "STOPPED: the clean copy is incomplete."; exit 1; }
mv "$KEEP/clean.sql.gz.new" "$KEEP/clean.sql.gz"
rm -rf "$UP" "$KEEP/uploads"; cp -a "$APP/public/uploads" "$KEEP/uploads"

unset DB_DATABASE DB_USERNAME DB_PASSWORD TESTBED_DATABASE TESTBED_PASSWORD TESTBED_ADMIN_PASSWORD
bash "$APP/scripts/testbed/reset.sh"
