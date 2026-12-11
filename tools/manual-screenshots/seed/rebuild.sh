#!/usr/bin/env bash
# Rebuilds the fake-data manual site's database from scratch and saves snapshot 01-ready.
#   bash seed/rebuild.sh
# Needs: D:\laragon\www\jsm-manual (a copy of the clean Joomla 6.2.2 site, configuration.php pointing at
# DB jsm_manual with $offset = 'Asia/Bangkok'), the jsm_clean database as the empty starting point,
# dist/pkg_jsm_<version>.zip, and .local/manual-site.env (MANUAL_PASS).
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../../.." && pwd)"
SITE=D:/laragon/www/jsm-manual
PHP=/d/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe
PKG="$(ls -t "$REPO"/dist/pkg_jsm_[0-9]*.zip | head -1)"
MANUAL_PASS="$(grep '^MANUAL_PASS=' "$REPO/.local/manual-site.env" | cut -d= -f2-)"
grep -q "offset = 'Asia/Bangkok'" "$SITE/configuration.php" || { echo "site timezone must be Asia/Bangkok before migrating"; exit 1; }

mysql -uroot -e "DROP DATABASE IF EXISTS jsm_manual; CREATE DATABASE jsm_manual CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysqldump -uroot --single-transaction jsm_clean | mysql -uroot jsm_manual
rm -rf "$SITE/cache/"* "$SITE/administrator/cache/"*
(cd "$SITE" && "$PHP" cli/joomla.php extension:install --path="$PKG" | grep -o 'OK.*installed successfully\.')

MANUAL_PASS="$MANUAL_PASS" "$PHP" "$HERE/seed-site.php" --site="$SITE" --src-db=jsm_manual_src
MIGRATE_SRC_PASS= "$PHP" "$REPO/tools/migrate-com-membership/migrate.php" --site="$SITE" --src-host=localhost \
  --src-db=jsm_manual_src --src-user=root --src-prefix=v4um0_ | grep -E 'VERIFY RESULT|^Errors|MAIL GUARD'

mysql -uroot jsm_manual <<'SQL'
UPDATE jc_jsm_payment_methods SET state = 1 WHERE plugin = 'twoctwop';
UPDATE jc_extensions SET params = '{"default_currency":"USD","email_site_url":"http://jsm-manual.test"}' WHERE element = 'com_jsm' AND type = 'component';
-- admin noise that is not part of AsianPA's daily screens
UPDATE jc_extensions SET enabled = 0 WHERE type = 'plugin' AND element IN ('guidedtours', 'stats');
DELETE FROM jc_postinstall_messages;
UPDATE jc_modules SET published = 0 WHERE client_id = 1 AND module IN ('mod_sampledata','mod_privacy_dashboard','mod_popular','mod_latest','mod_logged','mod_latestactions');
DELETE FROM jc_jsm_audit_logs WHERE created < '2026-12-01';
TRUNCATE jc_action_logs;
TRUNCATE jc_session;
SQL
bash "$HERE/../snap.sh" save 01-ready
