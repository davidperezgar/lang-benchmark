# Lang benchmark

Measures multilingual content models in WordPress, against a monolingual site and thirteen other ways a plugin can store languages, on the same content. Results and conclusions: [docs/benchmark.md](https://github.com/davidperezgar/lang/blob/main/docs/benchmark.md) in the Lang repository, also copied in [RESULTS.md](RESULTS.md). The post meta and one-post models were added later: [RESULTS-2026-12-21.md](RESULTS-2026-12-21.md) compares those six. Six more one-post models (inline markers, post meta, JSON columns, and post meta with block variants, the last two also with an index table) are in [RESULTS-2026-12-23.md](RESULTS-2026-12-23.md). The qTrad plugin was added after that: [RESULTS-2026-12-23-qtrad.md](RESULTS-2026-12-23-qtrad.md). The object models, with the translated fields as rows of their own table, are in [RESULTS-2026-12-24-object.md](RESULTS-2026-12-24-object.md), with every model run again on MySQL 8.

| Model | Language of a post | Translation group | Plugin |
|---|---|---|---|
| `mono` | none (baseline) | none | none |
| `lang` | `wp_posts.post_locale` column, index `(post_type, post_status, post_locale, post_date, ID)` | `wp_translation_group` term | Lang |
| `taxonomy` | `wp_language` term on every post | `wp_translation_group` term | written in `run.php` |
| `table` | row in a separate `wp_translations` table (`element_type`, `element_id`, `group_id`, `locale`) | `group_id` in that table | written in `run.php` |
| `postmeta` | `_post_locale` meta row on every post | `wp_translation_group` term | written in `run.php` |
| `onepost` | variants in a container block inside `post_content`; titles and slugs per language in post meta; `wp_language` terms for the set of languages available | none, there is one post | written in `run.php` |
| `inline` | variants between markers inside each field, `[:en_US]Hello[:es_ES]Hola[:]`; slugs per language in post meta | none, there is one post | written in `run.php` |
| `langmeta` | source in the core fields; `_title_{locale}`, `_content_{locale}` and `_slug_{locale}` post meta | none, there is one post | written in `run.php` |
| `json` | source in the core fields; one JSON column per translated field in `wp_posts` | none, there is one post | written in `run.php` |
| `jsonindex` | `json`, plus a `wp_post_locales` table with a row per post and language | none, there is one post | written in `run.php` |
| `hybrid` | titles and slugs as in `langmeta`, content as in `onepost`; the title meta tells the languages available | none, there is one post | written in `run.php` |
| `hybridindex` | `hybrid`, plus the `wp_post_locales` table | none, there is one post | written in `run.php` |
| `qtrad` | every language inside `post_title` and `post_content`, between language markers; slugs per language in post meta; one `_qtrad_available_languages` meta row lists the languages available, and a `wp_qtrad_missing_translations` table (`language`, `post_id`) the missing ones | none, there is one post | [qTrad](https://wordpress.org/plugins/qtrad/) |
| `object` | source in the core fields; one row per translated field in `wp_content_translations`, with the digest of the original it was made from; the digest of every original field in `wp_translatable_content`; the `wp_post_locales` table | none, there is one post | [Translation Object Storage Tables](https://github.com/sareiodata/translation-object-storage-tables), experimental |
| `objectblocks` | `object`, with one translated field per block of the content and not one for the whole content | none, there is one post | Translation Object Storage Tables |

The models other than Lang, qTrad and the object models are written in `run.php` the way a careful plugin would: translations of a listing loaded with a fixed number of queries, and object cache where it is cheap to add.

## Requirements

- MySQL 8 or MariaDB 10.6+, PHP 8.1+ with mysqli, WP-CLI.
- A fresh WordPress install whose `wp-config.php` reads the database name from the environment, so one install runs against every generated database. Lang must be in `wp-content/plugins/lang`, qTrad in `wp-content/plugins/qtrad` and [Translation Object Storage Tables](https://github.com/sareiodata/translation-object-storage-tables) in `wp-content/plugins/translation-object-storage-tables`, but none of them active in the source database:

  ```php
  define( 'DB_NAME', getenv( 'BENCH_DB' ) ?: 'benchsrc' );
  define( 'SAVEQUERIES', true );
  define( 'DISABLE_WP_CRON', true );
  define( 'WP_REDIS_PREFIX', getenv( 'BENCH_DB' ) ?: 'benchsrc' );
  ```

- For the persistent object cache runs: Redis and the `object-cache.php` drop-in of the [Redis Object Cache](https://github.com/rhubarbgroup/redis-cache) plugin (`includes/object-cache.php`).

## Run

```sh
# 1. Generate the databases (copies the schema, options and users of `benchsrc`).
for n in 100000 500000; do
  for m in mono lang taxonomy table postmeta onepost inline langmeta json jsonindex hybrid hybridindex qtrad object objectblocks; do
    php generate.php --source=benchsrc --db=bench_$((n/1000))k_$m --posts=$n --languages=5 --model=$m
  done
done

# 2. Run every case on every database, without and with Redis.
./run.sh /path/to/wordpress /path/to/redis-cache/includes/object-cache.php results.jsonl
# MySQL on another host: --host=db for generate.php and DB_HOST=db for run.sh.
# Other databases: a prefix as the fourth argument of run.sh (default bench_).

# 3. Turn the results into Markdown tables.
php report.php results.jsonl
```

`generate.php` writes straight to MySQL: `wp_insert_post()` would take hours for 500,000 posts. Every model gets the same posts, IDs and dates (fixed seed). Every translation group has a post in the default language and each other language with a 50% chance; 85% posts and 15% pages; 90% published; 30 categories; three meta keys per post. `--blocks` and `--words` set the paragraphs of a post and the words of each (1 and 80 by default; with them the output is the same as before the options). `--posts` counts language versions, so the one-post models have one row in `wp_posts` per translation group (156,322 linked groups and 166,776 posts for 500,000 versions).

`run.php` reports the median of `BENCH_RUNS` runs (default 15) per case:

- `ms`: wall time of the PHP call (`WP_Query` and everything it does).
- `sql_ms`, `main_ms`: time of all queries, and of the main query (`SAVEQUERIES`).
- `queries`: number of queries.
- `found`: total posts found by listings, to check that every model returns the same content.
- `explain`: `EXPLAIN` of the main query (runs without a persistent object cache only).

With `BENCH_CACHE=none` the object cache is flushed before every run, as on a site without a persistent object cache. With `BENCH_CACHE=redis` the cache is primed once and every run starts with an empty runtime cache, so reads come from Redis. Write cases run in a transaction that is rolled back.

## License

GPL-2.0-or-later, like Lang.
