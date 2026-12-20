# Benchmark: Lang at 100,000 and 500,000 posts

Issue #7. Measures Lang (the `post_locale` column) against a monolingual site and two other storage models a multilingual plugin can use, on the same content: a taxonomy model and a custom-table model. Scripts and raw results live in a separate repository, [lang-benchmark](https://github.com/davidperezgar/lang-benchmark), so the plugin does not ship benchmark code.

## Summary

- **A language listing with Lang is faster than the same listing on a monolingual site.** At 500,000 posts without a persistent object cache, 10 posts in one language take 27 ms with Lang and 112 ms on the monolingual site (which lists all posts). The `(post_type, post_status, post_locale, post_date, ID)` index makes MySQL read only that language. The taxonomy model takes 115 ms and the custom-table model 741 ms.
- **Without a total count, Lang is within 1.5 ms of the monolingual site** (2.6 vs 1.1 ms at 500,000 posts). The difference is the two queries that load the translations of the 10 posts. The taxonomy model takes 114 ms, because the join needs a temporary table and a sort even for 10 rows.
- **The language switcher costs no extra queries.** A listing that shows the translations of every post takes 8 queries and the same time as the listing alone (27.5 ms at 500,000 posts). It takes 117 ms in the taxonomy model and 745 ms in the custom-table model.
- **Writes cost the same as on a monolingual site.** Saving a post with a language takes 5.2 ms with Lang and 4.6 ms without languages. In the taxonomy model it takes 116 ms, because core recounts the language term after every change. Creating a translation takes 7.6 ms with Lang and 2.3 ms in the custom-table model, with 44 and 17 queries.
- **With a warm persistent object cache (Redis), every model reads listings in 0.6–2.5 ms with no queries.** Lang is about 1 ms slower than the others there, because it loads the translations of every listed post from the cache.
- **The admin counts per language were slow with Lang, and are now fixed.** At 500,000 posts they took 219 ms, against 78 ms for core's counts without languages. They run on every request, because core does not keep the `counts` cache group in a persistent object cache. The `GROUP BY` order did not match the index. Grouping by `post_status, post_locale` brings them to 94 ms at 500,000 posts and 19 ms at 100,000 (was 44 ms). The tables below show the numbers before the fix.

## Setup

| | |
|---|---|
| Machine | 4 vCPU (Xeon 2.3 GHz), 15 GB RAM, one host, no concurrency |
| Database | MariaDB 10.11, `innodb_buffer_pool_size=4G`: every data set fits in memory, so the numbers are CPU and query plan costs, not disk |
| WordPress | 7.2, PHP 8.3, Lang at this commit, no theme or other plugins involved |
| Object cache | none, or Redis 7.0 with the Redis Object Cache drop-in |
| Runs | median of 15 runs per case; writes are rolled back after each run |

Data sets: 100,000 and 500,000 posts in 5 languages, with the same content, IDs and dates in every model (fixed seed). Every translation group has a post in the default language, and each of the other 4 languages is present with a 50% chance. That gives 31,239 groups at 100,000 posts and 156,322 at 500,000. Posts are 85% `post` and 15% `page`, and 90% are published. There are 30 categories and 3 meta keys per post.

| Model | Language of a post | Translation group | Code |
|---|---|---|---|
| Monolingual | none | none | WordPress alone, Lang inactive |
| Lang | `post_locale` column, index `(post_type, post_status, post_locale, post_date, ID)` | `wp_translation_group` term | Lang: `lang` query var, `lang_get_post_translations()`, `lang_create_translation()`, the `_lang_language` meta key |
| Taxonomy model | `wp_language` term on every post | `wp_translation_group` term | `tax_query`, written in the benchmark runner |
| Custom-table model | row in a separate table (`element_type`, `element_id`, `group_id`, `locale`) | `group_id` in that table | `posts_join` and `posts_where`, written in the benchmark runner |

The taxonomy and custom-table models are written the way a careful plugin would write them. Each loads the translations of a listing with a fixed number of queries and uses the object cache where that is cheap. Real plugins built on these models add their own optimizations, so their numbers show the cost of the model, not of any product.

Cases (`post_type=post`, 10 per page, in a language other than the default unless noted):

| Case | What it does |
|---|---|
| `listing_all_languages` | Published posts, newest first, with the total count, without a language filter. The monolingual baseline. |
| `listing` | Same, in one language. |
| `listing_no_count` | Same, with `no_found_rows` ("latest posts" blocks, feeds, infinite scroll). |
| `listing_default` | `listing` in the default language, which holds about half of the posts. |
| `listing_page_50` | Page 50. |
| `admin_list` | Posts list screen: all statuses, 20 per page. |
| `category`, `category_meta` | Category archive in one language, and the same with a `meta_query`. |
| `search` | Search for two words in one language. |
| `counts_by_language` | Post counts per language and status (admin views). Core's `wp_count_posts()` on the monolingual site. |
| `translations_of_post` | The translations of one post with 3 or more. |
| `listing_with_switcher` | `listing` plus the translations of each post (language switcher, `hreflang`). |
| `insert_post` | New published post with a language. |
| `create_translation` | Copy a post as a draft in another language and link it. |

On the monolingual site the language cases run without a language filter, so they show what the same screen costs on a site with one language.

## Results

Time is the wall time of the PHP call (`WP_Query` and everything it does); `q` is the number of queries.

### 100,000 posts, no persistent object cache

| Case | Monolingual | Lang | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing` | 23.3 ms | 7.6 ms | 23.8 ms | 133.9 ms |
| `listing_no_count` | 1.1 ms | 2.4 ms | 21.9 ms | 1.4 ms |
| `listing_default` | 23.5 ms | 11.6 ms | 80.4 ms | 133.6 ms |
| `admin_list` | 23.6 ms | 8.1 ms | 23.6 ms | 149.5 ms |
| `category_meta` | 15.0 ms | 9.0 ms | 11.6 ms | 13.5 ms |
| `search` | 293 ms | 296 ms | 71 ms | 474 ms |
| `counts_by_language` | 15.6 ms | 43.9 ms | 135 ms | 171 ms |
| `translations_of_post` | – | 1.0 ms / 5q | 1.4 ms / 9q | 0.2 ms / 2q |
| `listing_with_switcher` | – | 7.8 ms / 8q | 26.2 ms / 12q | 142 ms / 8q |
| `insert_post` | 4.5 ms | 5.0 ms | 26.5 ms | 4.4 ms |
| `create_translation` | – | 6.9 ms / 44q | 26.1 ms / 37q | 2.2 ms / 17q |

### 500,000 posts, no persistent object cache

| Case | Monolingual | Lang | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing` | 112 ms | 27 ms | 115 ms | 741 ms |
| `listing_no_count` | 1.1 ms | 2.6 ms | 114 ms | 1.5 ms |
| `listing_default` | 110 ms | 48 ms | 421 ms | 755 ms |
| `admin_list` | 109 ms | 26 ms | 118 ms | 823 ms |
| `category_meta` | 87 ms | 44 ms | 58 ms | 77 ms |
| `search` | 1,475 ms | 1,470 ms | 341 ms | 2,358 ms |
| `counts_by_language` | 78 ms | 219 ms | 702 ms | 913 ms |
| `translations_of_post` | – | 1.1 ms / 5q | 1.4 ms / 9q | 0.2 ms / 2q |
| `listing_with_switcher` | – | 27.5 ms / 8q | 117 ms / 12q | 745 ms / 8q |
| `insert_post` | 4.6 ms | 5.2 ms | 116 ms | 4.6 ms |
| `create_translation` | – | 7.6 ms / 44q | 113 ms / 37q | 2.3 ms / 17q |

### Why

- **Lang** filters with `post_locale IN (...)` on the posts table, which the `(post_type, post_status, post_locale, post_date, ID)` index covers. MySQL reads only the rows of one language, in date order, from the index; with `no_found_rows` it stops after 10 rows. The default language matches `post_locale IN ('en_US', '')`, because posts the backfill has not reached yet count as the default language. That does not change the plan or the time: `listing_default` is slower than `listing` only because the default language has about twice as many posts.
- **Taxonomy model.** A `tax_query` adds a join and `GROUP BY wp_posts.ID`, so MySQL builds every matching row in a temporary table and sorts it, even to return 10. Every write recounts the language term with a `COUNT(*)` over all its posts; a custom `update_count_callback` would fix that part.
- **Custom-table model.** The join runs once per post, in date order, until 10 posts in the language are found. With a total count, every published post is joined. The model is fast when nothing has to be counted, and for anything that only reads the separate table (translations of a post, creating a translation).
- **Search** is a full table scan in every model, because of the `LIKE '%…%'` conditions. The taxonomy model is faster because the join starts from the language's term relationships, so only those posts are scanned. With Lang, MariaDB also chooses the full scan. Forcing the `type_status_locale_date` index takes the same query from 1.47 s to 0.27 s at 500,000 posts. This has to be checked on MySQL 8 before Lang does anything about it.
- **Counts.** `lang_count_posts()` grouped by `post_locale, post_status`, which is not the order of the index, so MySQL needed a temporary table. It now groups by `post_status, post_locale` and reads the index in order: from 219 ms to 94 ms at 500,000 posts, and the plan is `posts(ref type_status_locale_date, where+index)`.

### Redis (warm), 500,000 posts

| Case | Monolingual | Lang | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing` | 0.7 ms | 1.6 ms | 1.0 ms | 0.6 ms |
| `listing_with_switcher` | – | 2.0 ms | 2.8 ms | 1.3 ms |
| `counts_by_language` | 75 ms / 1q | 217 ms / 1q | 0.1 ms | 0.1 ms |
| `insert_post` | 8.8 ms | 9.1 ms | 118 ms | 8.1 ms |
| `create_translation` | – | 10.6 ms | 115 ms | 3.8 ms |

All listings take 0.6–2.5 ms with no queries in every model. Lang loads the translations of the listed posts from the cache on every query (`the_posts`), even when the page does not print them; that is the 1 ms difference. Loading them only when the first translation is asked for, as core does for post meta, would remove it. Counts with Lang, like core's `wp_count_posts()`, use the `counts` cache group, which core keeps out of persistent object caches, so they run the query on every request.

WordPress invalidates every `WP_Query` cache when any post is saved (`last_changed` of `posts`). On a site that publishes often, the first request for every listing after a save pays the uncached cost above.

### Data size at 500,000 posts

| | Monolingual | Lang | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| Database size | 673 MB | 801 MB | 797 MB | 750 MB |
| `wp_terms` rows | 31 | 156,353 | 156,358 | 31 |
| `wp_term_relationships` rows | 549,259 | 1,038,805 | 1,538,805 | 549,259 |
| Rows in the separate table | – | – | – | 500,000 |

## Conclusions

1. **The column does what it was chosen for.** Without a persistent object cache, language listings and the admin list are 3–4× faster than the same screens on a monolingual site of the same size. At 500,000 posts, listings with a total count, with or without the language switcher, are 4× faster than in the taxonomy model and 27× faster than in the custom-table model. Writes cost the same as without languages.
2. **Translation groups as terms are cheap to read but not free to write.** Reading translations takes 1 ms and 5 queries, and a listing loads them for all posts with 2 queries. Creating a translation takes 44 queries, against 17 in the custom-table model. Groups add one term per group (156,000 at 500,000 posts). This is input for decision #2: a `post_translation_group` column would remove the terms and most of those queries.
3. **Follow-ups for Lang:**
   - Done: group the counts by `post_status, post_locale` (219 ms to 94 ms).
   - Load the translations of a listing on first use instead of on every `the_posts`. That would save about 1 ms per query with a persistent object cache, and 2 queries without one.
   - Check whether search with a language uses the locale index on MySQL 8. MariaDB does not, and forcing the index there is 5× faster.

## Caveats

- One machine, one connection, no concurrency, everything in memory. Absolute numbers depend on the server; the ratios and query plans are what matter.
- MariaDB 10.11, not MySQL 8. Query plans can differ between them, especially for search.
- Synthetic content: every post has about 80 words and dates are evenly spread over 5 years.
- The taxonomy and custom-table models are written for this benchmark, not taken from a product.

## Full results

Produced by `php report.php results/2026-12-20.jsonl`.

#### 100,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing_all_languages` | 24.8 ms / 6q | 24.9 ms / 8q | 23.9 ms / 6q | 23.5 ms / 6q |
| `listing` | 23.3 ms / 6q | 7.6 ms / 8q | 23.8 ms / 8q | 133.9 ms / 6q |
| `listing_no_count` | 1.1 ms / 5q | 2.4 ms / 7q | 21.9 ms / 7q | 1.4 ms / 5q |
| `listing_default` | 23.5 ms / 6q | 11.6 ms / 8q | 80.4 ms / 8q | 133.6 ms / 6q |
| `listing_page_50` | 24.0 ms / 6q | 8.7 ms / 8q | 22.9 ms / 8q | 133.9 ms / 6q |
| `admin_list` | 23.6 ms / 6q | 8.1 ms / 8q | 23.6 ms / 8q | 149.5 ms / 6q |
| `category` | 5.7 ms / 8q | 6.8 ms / 10q | 8.6 ms / 10q | 11.3 ms / 8q |
| `category_meta` | 15.0 ms / 8q | 9.0 ms / 10q | 11.6 ms / 10q | 13.5 ms / 8q |
| `search` | 293.0 ms / 6q | 296.0 ms / 8q | 71.3 ms / 8q | 473.7 ms / 6q |
| `counts_by_language` | 15.6 ms / 1q | 43.9 ms / 1q | 135.1 ms / 1q | 170.8 ms / 1q |
| `translations_of_post` | – | 1.0 ms / 5q | 1.4 ms / 9q | 0.2 ms / 2q |
| `listing_with_switcher` | – | 7.8 ms / 8q | 26.2 ms / 12q | 141.7 ms / 8q |
| `insert_post` | 4.5 ms / 32q | 5.0 ms / 36q | 26.5 ms / 42q | 4.4 ms / 34q |
| `create_translation` | – | 6.9 ms / 44q | 26.1 ms / 37q | 2.2 ms / 17q |

#### 100,000 posts, Redis (warm)

| Case | Monolingual | Lang (column) | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing_all_languages` | 0.6 ms / 0q | 1.1 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q |
| `listing` | 0.6 ms / 0q | 1.6 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q |
| `listing_no_count` | 0.6 ms / 0q | 1.6 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q |
| `listing_default` | 0.6 ms / 0q | 1.4 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q |
| `listing_page_50` | 0.6 ms / 0q | 1.6 ms / 0q | 0.9 ms / 0q | 0.6 ms / 0q |
| `admin_list` | 0.8 ms / 0q | 2.5 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q |
| `category` | 0.8 ms / 0q | 1.8 ms / 0q | 1.1 ms / 0q | 0.8 ms / 0q |
| `category_meta` | 0.9 ms / 0q | 1.9 ms / 0q | 1.1 ms / 0q | 0.9 ms / 0q |
| `search` | 0.7 ms / 0q | 1.8 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q |
| `counts_by_language` | 15.5 ms / 1q | 44.1 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q |
| `translations_of_post` | – | 0.3 ms / 0q | 0.8 ms / 0q | 0.1 ms / 0q |
| `listing_with_switcher` | – | 1.9 ms / 0q | 2.7 ms / 0q | 1.2 ms / 0q |
| `insert_post` | 7.6 ms / 31q | 9.1 ms / 35q | 30.6 ms / 41q | 7.5 ms / 33q |
| `create_translation` | – | 10.2 ms / 38q | 28.2 ms / 27q | 3.3 ms / 14q |

#### 500,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing_all_languages` | 108.9 ms / 6q | 112.6 ms / 8q | 113.1 ms / 6q | 108.9 ms / 6q |
| `listing` | 111.6 ms / 6q | 27.2 ms / 8q | 115.4 ms / 8q | 740.5 ms / 6q |
| `listing_no_count` | 1.1 ms / 5q | 2.6 ms / 7q | 114.2 ms / 7q | 1.5 ms / 5q |
| `listing_default` | 109.5 ms / 6q | 47.5 ms / 8q | 421.2 ms / 8q | 754.8 ms / 6q |
| `listing_page_50` | 111.0 ms / 6q | 27.5 ms / 8q | 115.4 ms / 8q | 738.9 ms / 6q |
| `admin_list` | 109.1 ms / 6q | 26.0 ms / 8q | 117.9 ms / 8q | 822.6 ms / 6q |
| `category` | 25.4 ms / 8q | 27.7 ms / 10q | 43.6 ms / 10q | 61.4 ms / 8q |
| `category_meta` | 87.2 ms / 8q | 43.5 ms / 10q | 57.7 ms / 10q | 77.0 ms / 8q |
| `search` | 1,474.7 ms / 6q | 1,469.7 ms / 8q | 340.8 ms / 8q | 2,357.7 ms / 6q |
| `counts_by_language` | 77.9 ms / 1q | 218.5 ms / 1q | 702.2 ms / 1q | 913.0 ms / 1q |
| `translations_of_post` | – | 1.1 ms / 5q | 1.4 ms / 9q | 0.2 ms / 2q |
| `listing_with_switcher` | – | 27.5 ms / 8q | 117.4 ms / 12q | 745.0 ms / 8q |
| `insert_post` | 4.6 ms / 32q | 5.2 ms / 36q | 115.5 ms / 42q | 4.6 ms / 34q |
| `create_translation` | – | 7.6 ms / 44q | 113.1 ms / 37q | 2.3 ms / 17q |

#### 500,000 posts, Redis (warm)

| Case | Monolingual | Lang (column) | Taxonomy model | Custom-table model |
|---|---:|---:|---:|---:|
| `listing_all_languages` | 0.7 ms / 0q | 1.3 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q |
| `listing` | 0.7 ms / 0q | 1.6 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q |
| `listing_no_count` | 0.7 ms / 0q | 1.6 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q |
| `listing_default` | 0.6 ms / 0q | 1.7 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q |
| `listing_page_50` | 0.7 ms / 0q | 1.6 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q |
| `admin_list` | 0.9 ms / 0q | 2.5 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q |
| `category` | 1.0 ms / 0q | 1.7 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q |
| `category_meta` | 0.9 ms / 0q | 1.9 ms / 0q | 1.2 ms / 0q | 0.9 ms / 0q |
| `search` | 0.7 ms / 0q | 1.8 ms / 0q | 1.1 ms / 0q | 0.7 ms / 0q |
| `counts_by_language` | 75.2 ms / 1q | 216.5 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q |
| `translations_of_post` | – | 0.3 ms / 0q | 0.8 ms / 0q | 0.1 ms / 0q |
| `listing_with_switcher` | – | 2.0 ms / 0q | 2.8 ms / 0q | 1.3 ms / 0q |
| `insert_post` | 8.8 ms / 31q | 9.1 ms / 35q | 117.6 ms / 41q | 8.1 ms / 33q |
| `create_translation` | – | 10.6 ms / 38q | 114.7 ms / 27q | 3.8 ms / 14q |

### Query plans (no persistent object cache)

#### 100,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | mono | 23.22 ms | posts(ref type_status_date, 47558 rows, where+index) |
| `listing_all_languages` | lang | 22.29 ms | posts(ref type_status_date, 47315 rows, where+index) |
| `listing_all_languages` | taxonomy | 22.3 ms | posts(ref type_status_date, 47432 rows, where+index) |
| `listing_all_languages` | table | 21.97 ms | posts(ref type_status_date, 47558 rows, where+index) |
| `listing` | mono | 21.75 ms | posts(ref type_status_date, 47558 rows, where+index) |
| `listing` | lang | 5.08 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing` | taxonomy | 21.69 ms | term_relationships(ref term_taxonomy_id, 33428 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | table | 131.35 ms | posts(ref type_status_date, 47558 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_no_count` | mono | 0.11 ms | posts(ref type_status_date, 47558 rows, where+index) |
| `listing_no_count` | lang | 0.15 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_no_count` | taxonomy | 20.02 ms | term_relationships(ref term_taxonomy_id, 33428 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | table | 0.32 ms | posts(ref type_status_date, 47558 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_default` | mono | 21.96 ms | posts(ref type_status_date, 47558 rows, where+index) |
| `listing_default` | lang | 9.09 ms | posts(range type_status_locale_date, 45891 rows, filesort+where+index) |
| `listing_default` | taxonomy | 77.83 ms | posts(ref type_status_date, 47432 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | table | 131.26 ms | posts(ref type_status_date, 47558 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_page_50` | mono | 22.38 ms | posts(ref type_status_date, 47558 rows, where+index) |
| `listing_page_50` | lang | 5.27 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_page_50` | taxonomy | 20.83 ms | term_relationships(ref term_taxonomy_id, 33428 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | table | 131.71 ms | posts(ref type_status_date, 47558 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `admin_list` | mono | 21.84 ms | posts(range type_status_date, 62633 rows, filesort+where+index) |
| `admin_list` | lang | 4.72 ms | posts(range type_status_locale_date, 25596 rows, filesort+where+index) |
| `admin_list` | taxonomy | 20.84 ms | term_relationships(ref term_taxonomy_id, 33428 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | table | 146.98 ms | posts(range type_status_date, 62633 rows, filesort+where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `category` | mono | 4.11 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | lang | 3.96 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | taxonomy | 6.49 ms | tt1(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | table | 9.71 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) |
| `category_meta` | mono | 13.38 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | lang | 6.03 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | taxonomy | 9.07 ms | tt1(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | table | 11.74 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) > postmeta(ref post_id, 1 rows, where) |
| `search` | mono | 290.8 ms | posts(ALL no key, 95117 rows, filesort+where) |
| `search` | lang | 292.47 ms | posts(ALL no key, 94631 rows, filesort+where) |
| `search` | taxonomy | 68.46 ms | term_relationships(ref term_taxonomy_id, 33428 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `search` | table | 471.31 ms | posts(ALL no key, 95117 rows, filesort+where) > bench_t(eq_ref element, 1 rows, where+index) |
| `counts_by_language` | mono | 15.47 ms | posts(ref type_status_author, 47558 rows, where+index) |
| `counts_by_language` | lang | 43.83 ms | posts(ref type_status_locale_date, 47315 rows, filesort+temporary+where+index) |
| `counts_by_language` | taxonomy | 134.95 ms | tt(ref taxonomy, 5 rows, filesort+temporary+index) > tr(ref term_taxonomy_id, 4 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | table | 170.64 ms | p(ref type_status_author, 47558 rows, filesort+temporary+where+index) > t(eq_ref element, 1 rows, index) |
| `listing_with_switcher` | lang | 5 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_with_switcher` | taxonomy | 22.15 ms | term_relationships(ref term_taxonomy_id, 33428 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | table | 138.37 ms | posts(ref type_status_date, 47558 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |

#### 500,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | mono | 106.85 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing_all_languages` | lang | 108.53 ms | posts(ref type_status_date, 239278 rows, where+index) |
| `listing_all_languages` | taxonomy | 110.26 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing_all_languages` | table | 106.46 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing` | mono | 109.43 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing` | lang | 24.15 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing` | taxonomy | 112.16 ms | term_relationships(ref term_taxonomy_id, 166384 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | table | 737.75 ms | posts(ref type_status_date, 236322 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_no_count` | mono | 0.12 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing_no_count` | lang | 0.17 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_no_count` | taxonomy | 111.46 ms | term_relationships(ref term_taxonomy_id, 166384 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | table | 0.36 ms | posts(ref type_status_date, 236322 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_default` | mono | 107.3 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing_default` | lang | 44.17 ms | posts(range type_status_locale_date, 222561 rows, filesort+where+index) |
| `listing_default` | taxonomy | 418.2 ms | posts(ref type_status_date, 236322 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | table | 751.4 ms | posts(ref type_status_date, 236322 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_page_50` | mono | 108.42 ms | posts(ref type_status_date, 236322 rows, where+index) |
| `listing_page_50` | lang | 24.15 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_page_50` | taxonomy | 111.92 ms | term_relationships(ref term_taxonomy_id, 166384 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | table | 736.66 ms | posts(ref type_status_date, 236322 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `admin_list` | mono | 106.57 ms | posts(range type_status_date, 302600 rows, filesort+where+index) |
| `admin_list` | lang | 22 ms | posts(range type_status_locale_date, 129282 rows, filesort+where+index) |
| `admin_list` | taxonomy | 114.24 ms | term_relationships(ref term_taxonomy_id, 166384 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | table | 819.82 ms | posts(range type_status_date, 302600 rows, filesort+where+index) > bench_t(eq_ref element, 1 rows, where+index) |
| `category` | mono | 23.7 ms | term_relationships(ref term_taxonomy_id, 36316 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | lang | 24.39 ms | term_relationships(ref term_taxonomy_id, 36390 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | taxonomy | 41.11 ms | tt1(ref term_taxonomy_id, 32894 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | table | 59.08 ms | term_relationships(ref term_taxonomy_id, 36316 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) |
| `category_meta` | mono | 84.4 ms | term_relationships(ref term_taxonomy_id, 36316 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | lang | 39.91 ms | term_relationships(ref term_taxonomy_id, 36390 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | taxonomy | 54.95 ms | tt1(ref term_taxonomy_id, 32894 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | table | 74.3 ms | term_relationships(ref term_taxonomy_id, 36316 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) > postmeta(ref post_id, 1 rows, where) |
| `search` | mono | 1472.46 ms | posts(ALL no key, 472644 rows, filesort+where) |
| `search` | lang | 1465.71 ms | posts(ALL no key, 478556 rows, filesort+where) |
| `search` | taxonomy | 337.56 ms | term_relationships(ref term_taxonomy_id, 166384 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `search` | table | 2355.37 ms | posts(ALL no key, 472644 rows, filesort+where) > bench_t(eq_ref element, 1 rows, where+index) |
| `counts_by_language` | mono | 77.74 ms | posts(ref type_status_author, 236322 rows, where+index) |
| `counts_by_language` | lang | 218.34 ms | posts(ref type_status_locale_date, 239278 rows, filesort+temporary+where+index) |
| `counts_by_language` | taxonomy | 701.97 ms | tt(ref taxonomy, 5 rows, filesort+temporary+index) > tr(ref term_taxonomy_id, 4 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | table | 912.85 ms | p(ref type_status_author, 236322 rows, filesort+temporary+where+index) > t(eq_ref element, 1 rows, index) |
| `listing_with_switcher` | lang | 23.97 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_with_switcher` | taxonomy | 111.85 ms | term_relationships(ref term_taxonomy_id, 166384 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | table | 741.94 ms | posts(ref type_status_date, 236322 rows, where+index) > bench_t(eq_ref element, 1 rows, where+index) |
