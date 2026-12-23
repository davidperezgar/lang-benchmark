#!/usr/bin/env bash
# Runs run.php against every generated database, without and with a
# persistent object cache. See README.md.
#
# Usage: run.sh /path/to/wordpress /path/to/object-cache.php results.jsonl [db-prefix]
set -euo pipefail

WP_ROOT=$1
DROPIN=$2
OUT=$3
PREFIX=${4:-bench_}
HERE=$(cd "$(dirname "$0")" && pwd)
WP=${WP:-wp}

# `_` is a wildcard in LIKE, so the prefix is matched in the shell.
DBS=$(mysql -h127.0.0.1 -uroot -proot -N -e "SHOW DATABASES" | grep "^${PREFIX}")

for db in $DBS; do
	model=${db##*_}
	case $model in
		lang) skip=--skip-plugins=qtrad,wpglobus ;;
		qtrad) skip=--skip-plugins=lang,wpglobus ;;
		wpglobus) skip=--skip-plugins=lang,qtrad ;;
		*) skip=--skip-plugins=lang,qtrad,wpglobus ;;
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
