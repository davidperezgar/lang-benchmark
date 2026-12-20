# Lang benchmark

Measures [Lang](https://github.com/davidperezgar/lang), a feature plugin for multilingual content in WordPress core, against a monolingual site and two other ways a plugin can store languages, on the same content. Results and conclusions: [docs/benchmark.md](https://github.com/davidperezgar/lang/blob/main/docs/benchmark.md) in the Lang repository, also copied in [RESULTS.md](RESULTS.md).

| Model | Language of a post | Translation group | Plugin |
|---|---|---|---|
| `mono` | none (baseline) | none | none |
| `lang` | `wp_posts.post_locale` column, index `(post_type, post_status, post_locale, post_date, ID)` | `wp_translation_group` term | Lang |
| `taxonomy` | `wp_language` term on every post | `wp_translation_group` term | written in `run.php` |
| `table` | row in a separate `wp_translations` table (`element_type`, `element_id`, `group_id`, `locale`) | `group_id` in that table | written in `run.php` |

The taxonomy and custom-table models are written in `run.php` the way a careful plugin would: translations of a listing loaded with a fixed number of queries, and object cache where it is cheap to add.

## Requirements

- MySQL 8 or MariaDB 10.6+, PHP 8.1+ with mysqli, WP-CLI.
- A fresh WordPress install whose `wp-config.php` reads the database name from the environment, so one install runs against every generated database. Lang must be in `wp-content/plugins/lang`, but not active in the source database:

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
  for m in mono lang taxonomy table; do
    php generate.php --source=benchsrc --db=bench_$((n/1000))k_$m --posts=$n --languages=5 --model=$m
  done
done

# 2. Run every case on every database, without and with Redis.
./run.sh /path/to/wordpress /path/to/redis-cache/includes/object-cache.php results.jsonl

# 3. Turn the results into Markdown tables.
php report.php results.jsonl
```

`generate.php` writes straight to MySQL: `wp_insert_post()` would take hours for 500,000 posts. Every model gets the same posts, IDs and dates (fixed seed). Every translation group has a post in the default language and each other language with a 50% chance; 85% posts and 15% pages; 90% published; 30 categories; three meta keys per post.

`run.php` reports the median of `BENCH_RUNS` runs (default 15) per case:

- `ms`: wall time of the PHP call (`WP_Query` and everything it does).
- `sql_ms`, `main_ms`: time of all queries, and of the main query (`SAVEQUERIES`).
- `queries`: number of queries.
- `explain`: `EXPLAIN` of the main query (runs without a persistent object cache only).

With `BENCH_CACHE=none` the object cache is flushed before every run, as on a site without a persistent object cache. With `BENCH_CACHE=redis` the cache is primed once and every run starts with an empty runtime cache, so reads come from Redis. Write cases run in a transaction that is rolled back.

## License

GPL-2.0-or-later, like Lang.
