#!/usr/bin/env bash
# Snapshots of the local manual site's database (jsm_manual only), so a mutating capture can restart from a point.
# usage: snap.sh save|load NAME      (files in ./snapshots, git-ignored)
set -e
DB=jsm_manual
SITE=/d/laragon/www/jsm-manual
DIR="$(dirname "$0")/snapshots"; mkdir -p "$DIR"
case "$1" in
  save) mysqldump -uroot --single-transaction "$DB" > "$DIR/$2.sql"; echo "saved $2";;
  load) mysql -uroot "$DB" < "$DIR/$2.sql"; rm -rf "$SITE/cache/"* "$SITE/administrator/cache/"*; echo "loaded $2";;
  *) echo "usage: snap.sh save|load NAME"; exit 1;;
esac
