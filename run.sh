#!/usr/bin/env bash
# Runs run.php against every generated database, without and with a
# persistent object cache. See README.md.
#
# Usage: run.sh /path/to/wordpress /path/to/object-cache.php results.jsonl [db-prefix]
# DB_HOST is the MySQL host (default 127.0.0.1).
set -euo pipefail

WP_ROOT=$1
DROPIN=$2
OUT=$3
PREFIX=${4:-bench_}
HERE=$(cd "$(dirname "$0")" && pwd)
WP=${WP:-wp}

# `_` is a wildcard in LIKE, so the prefix is matched in the shell.
DBS=$(mysql -h"${DB_HOST:-127.0.0.1}" -uroot -proot -N -e "SHOW DATABASES" | grep "^${PREFIX}")

for db in $DBS; do
	model=${db##*_}
	case $model in
		lang) skip=--skip-plugins=qtrad,translation-object-storage-tables ;;
		qtrad) skip=--skip-plugins=lang,translation-object-storage-tables ;;
		object|objectblocks) skip=--skip-plugins=lang,qtrad ;;
		*) skip=--skip-plugins=lang,qtrad,translation-object-storage-tables ;;
	esac
	for cache in none redis; do
		if [ "$cache" = redis ]; then
			cp "$DROPIN" "$WP_ROOT/wp-content/object-cache.php"
		else
			rm -f "$WP_ROOT/wp-content/object-cache.php"
		fi
		BENCH_DB=$db BENCH_MODEL=$model BENCH_CACHE=$cache BENCH_OUT=$OUT \
			$WP --path="$WP_ROOT" --allow-root $skip eval-file "$HERE/run.php" >/dev/null
		echo "done: $db $cache"
	done
done
rm -f "$WP_ROOT/wp-content/object-cache.php"
