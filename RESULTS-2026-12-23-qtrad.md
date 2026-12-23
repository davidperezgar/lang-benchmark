# qTrad (one post, language markers)

Adds the storage of [qTrad](https://wordpress.org/plugins/qtrad/) 1.14.5, which continues qTranslate and qTranslate-X, and runs it next to Lang and the one-post model on one machine. The qTrad plugin itself is active, as Lang is in the `lang` model.

- **Content**: `post_title` and `post_content` hold every language, each between markers such as `<!--:es-->` and `<!--:-->`. The plugin picks the language before the blocks are parsed.
- **Languages available**: one `_qtrad_available_languages` meta row per post, such as `|en|es|de|`, updated on save.
- **Languages missing**: since 1.14.5, a table `wp_qtrad_missing_translations` (`language`, `post_id`) with one row per post and enabled language the post has no text in, updated on save. WP-Cron builds it on existing sites. Here `run.php` builds it before measuring, 10.6 s for the 166,776 posts.
- **Slugs**: one `qtranslate_slug_{language}` meta row per translation.
- **Filter**: the setting that hides untranslated posts is on, so every listing is limited to posts with text in the current language. With the setting off, posts without a translation are listed in a fallback language and the query has no language filter, which is the `listing_all_languages` case.

## Summary

At 500,000 language versions in 5 languages, without a persistent object cache:

| | Column (Lang) | One post | qTrad |
|---|---:|---:|---:|
| List 10 posts in one language, with total | 41 ms | 250 ms | 122 ms |
| Same, without total | 4.7 ms | 248 ms | 35 ms |
| List 10 posts with no language filter | 156 ms | 62 ms | 60 ms |
| Search in one language | 2,414 ms | 1,384 ms | 1,160 ms |
| Insert a post | 9.1 ms | 266 ms | 9.6 ms |
| Add a translation | 13.8 ms | 270 ms | 10.7 ms |
| Add the same image to 3 languages | 23.1 ms | 9.8 ms | 9.1 ms |
| Render 40 blocks, 30 of them translated | 2.4 ms | 3.6 ms | 3.4 ms |
| Database size | 801 MB | 607 MB | 563 MB |

- **Filtered listings take about half the time of the one-post model with language terms**, and about 3 times as long as the column. The filter is one anti-join on the table of missing languages. MariaDB loads the posts missing that language from its index, reads the posts in date order, and stops after 10 when no total is needed. Counting the total is most of the time.
- **qTrad 1.14.4 was much slower here**: 974 ms for the same listing and 675 ms without total, in a separate run on the same machine. Its filter was two subqueries on `wp_postmeta`, and MariaDB read all of that table for them.
- **Counting missing translations takes 951 ms** (8.4 s with 1.14.4) for `counts_by_language`, which runs one query per language. It is the plugin's dashboard box and counts published posts only, so it is not the same result as in the other models.
- **Writes are as cheap as with the column.** The table adds 3 queries to an insert or a translation, and no terms are recounted.
- **Rendering costs about the same as a page stored in one language**, because the other languages are removed before the blocks are parsed.
- **With a warm Redis cache every listing takes 0.8–1.9 ms.**

## Differences from the one-post model

- Nothing is shared inside the content. The whole page is stored once per language, so `update_shared` changes the image in each language, in one update of one post.
- Search looks at the titles in every language, because they are in `post_title`, and matches a word in any language of the post. It finds slightly more posts for that reason (63,781 instead of 63,755). Every other listing returns the same number of posts as the one-post model.
- Every post in the data set has the list of languages. Posts saved before the plugin was active do not. The table is built from the content, so it covers them too, but until it is ready the plugin uses the 1.14.4 filter, which checks those posts with regular expressions. That case is not measured.
- One post has one status, as in the one-post model.

## Setup

Ryzen 7 5825U laptop, 16 GB RAM, Docker, no concurrency. MariaDB 10.11 with a 2 GB buffer pool, WordPress 7.2, PHP 8.5, Redis 7. Lang at commit `65fd2ee`. Median of 15 runs per case. Compare models within this file, not times with the other results files. Raw results: [results/2026-12-23-qtrad.jsonl](results/2026-12-23-qtrad.jsonl).

## All cases

### 100,000 posts, no persistent object cache

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 39.5 ms / 9q | 13.3 ms / 6q | 16.4 ms / 7q |
| `listing` | 12.3 ms / 9q | 47.3 ms / 8q | 28.4 ms / 7q |
| `listing_no_count` | 4.4 ms / 8q | 47.5 ms / 7q | 8.9 ms / 6q |
| `listing_default` | 19.0 ms / 9q | 53.1 ms / 8q | 17.7 ms / 7q |
| `listing_page_50` | 12.6 ms / 9q | 47.7 ms / 8q | 27.5 ms / 7q |
| `admin_list` | 17.2 ms / 9q | 52.1 ms / 8q | 29.0 ms / 7q |
| `category` | 13.6 ms / 11q | 7.5 ms / 10q | 7.8 ms / 9q |
| `category_meta` | 19.2 ms / 11q | 17.1 ms / 10q | 13.3 ms / 9q |
| `search` | 589.9 ms / 9q | 304.8 ms / 8q | 225.1 ms / 7q |
| `counts_by_language` | 34.6 ms / 1q | 256.7 ms / 1q | 187.2 ms / 10q |
| `translations_of_post` | 3.5 ms / 5q | 1.2 ms / 4q | 0.4 ms / 2q |
| `listing_with_switcher` | 17.3 ms / 9q | 46.1 ms / 8q | 27.7 ms / 7q |
| `render_page_full` | 2.7 ms / 0q | 4.3 ms / 0q | 2.4 ms / 0q |
| `render_page_partial` | 3.6 ms / 0q | 3.6 ms / 0q | 2.4 ms / 0q |
| `insert_post` | 10.7 ms / 37q | 58.7 ms / 41q | 8.8 ms / 40q |
| `create_translation` | 16.6 ms / 50q | 57.6 ms / 49q | 9.2 ms / 38q |
| `update_shared` | 27.6 ms / 78q | 10.1 ms / 37q | 9.7 ms / 32q |

### 100,000 posts, Redis (warm)

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 2.0 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q |
| `listing` | 2.1 ms / 0q | 1.1 ms / 0q | 1.2 ms / 0q |
| `listing_no_count` | 2.2 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q |
| `listing_default` | 2.1 ms / 0q | 1.1 ms / 0q | 1.0 ms / 0q |
| `listing_page_50` | 2.1 ms / 0q | 1.3 ms / 0q | 0.9 ms / 0q |
| `admin_list` | 4.2 ms / 0q | 1.5 ms / 0q | 1.2 ms / 0q |
| `category` | 2.5 ms / 0q | 1.4 ms / 0q | 1.4 ms / 0q |
| `category_meta` | 3.2 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q |
| `search` | 2.2 ms / 0q | 1.3 ms / 0q | 1.0 ms / 0q |
| `counts_by_language` | 37.2 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q |
| `translations_of_post` | 0.4 ms / 0q | 0.3 ms / 0q | 0.2 ms / 0q |
| `listing_with_switcher` | 2.7 ms / 0q | 1.6 ms / 0q | 1.9 ms / 0q |
| `render_page_full` | 2.8 ms / 0q | 3.6 ms / 0q | 2.3 ms / 0q |
| `render_page_partial` | 2.6 ms / 0q | 2.8 ms / 0q | 2.3 ms / 0q |
| `insert_post` | 13.6 ms / 36q | 58.6 ms / 40q | 12.8 ms / 39q |
| `create_translation` | 17.8 ms / 44q | 63.1 ms / 43q | 13.1 ms / 34q |
| `update_shared` | 31.1 ms / 67q | 13.3 ms / 31q | 11.6 ms / 28q |

### 500,000 posts, no persistent object cache

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 155.8 ms / 9q | 61.5 ms / 6q | 60.1 ms / 7q |
| `listing` | 41.3 ms / 9q | 250.1 ms / 8q | 122.3 ms / 7q |
| `listing_no_count` | 4.7 ms / 8q | 248.1 ms / 7q | 34.7 ms / 6q |
| `listing_default` | 74.4 ms / 9q | 300.5 ms / 8q | 62.6 ms / 7q |
| `listing_page_50` | 41.2 ms / 9q | 257.1 ms / 8q | 121.8 ms / 7q |
| `admin_list` | 41.2 ms / 9q | 281.4 ms / 8q | 124.4 ms / 7q |
| `category` | 43.9 ms / 11q | 33.0 ms / 10q | 26.9 ms / 9q |
| `category_meta` | 71.1 ms / 11q | 77.3 ms / 10q | 60.5 ms / 9q |
| `search` | 2,413.6 ms / 9q | 1,383.8 ms / 8q | 1,159.6 ms / 7q |
| `counts_by_language` | 143.0 ms / 1q | 1,155.3 ms / 1q | 951.1 ms / 10q |
| `translations_of_post` | 2.0 ms / 5q | 1.1 ms / 4q | 0.6 ms / 2q |
| `listing_with_switcher` | 42.9 ms / 9q | 243.6 ms / 8q | 122.9 ms / 7q |
| `render_page_full` | 2.4 ms / 0q | 3.6 ms / 0q | 3.4 ms / 0q |
| `render_page_partial` | 2.4 ms / 0q | 2.7 ms / 0q | 3.5 ms / 0q |
| `insert_post` | 9.1 ms / 37q | 265.9 ms / 41q | 9.6 ms / 40q |
| `create_translation` | 13.8 ms / 50q | 270.5 ms / 49q | 10.7 ms / 38q |
| `update_shared` | 23.2 ms / 78q | 9.8 ms / 37q | 9.1 ms / 32q |

### 500,000 posts, Redis (warm)

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 1.8 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q |
| `listing` | 2.4 ms / 0q | 1.1 ms / 0q | 0.9 ms / 0q |
| `listing_no_count` | 2.3 ms / 0q | 1.2 ms / 0q | 0.9 ms / 0q |
| `listing_default` | 2.6 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q |
| `listing_page_50` | 2.3 ms / 0q | 1.1 ms / 0q | 1.0 ms / 0q |
| `admin_list` | 3.3 ms / 0q | 1.7 ms / 0q | 1.3 ms / 0q |
| `category` | 3.0 ms / 0q | 1.4 ms / 0q | 1.2 ms / 0q |
| `category_meta` | 2.7 ms / 0q | 1.6 ms / 0q | 1.4 ms / 0q |
| `search` | 2.2 ms / 0q | 1.2 ms / 0q | 0.9 ms / 0q |
| `counts_by_language` | 145.7 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q |
| `translations_of_post` | 0.5 ms / 0q | 0.3 ms / 0q | 0.2 ms / 0q |
| `listing_with_switcher` | 2.9 ms / 0q | 1.6 ms / 0q | 1.9 ms / 0q |
| `render_page_full` | 2.4 ms / 0q | 3.5 ms / 0q | 2.3 ms / 0q |
| `render_page_partial` | 2.2 ms / 0q | 2.8 ms / 0q | 2.3 ms / 0q |
| `insert_post` | 12.8 ms / 36q | 269.7 ms / 40q | 12.9 ms / 39q |
| `create_translation` | 18.2 ms / 44q | 273.0 ms / 43q | 14.3 ms / 34q |
| `update_shared` | 31.0 ms / 67q | 13.4 ms / 31q | 12.3 ms / 28q |

## Query plans (no persistent object cache)

### 100,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | lang | 33.95 ms | posts(ref type_status_date, 47444 rows, where+index) |
| `listing_all_languages` | onepost | 11.03 ms | posts(ref type_status_date, 13966 rows, where+index) |
| `listing_all_languages` | qtrad | 12.92 ms | posts(ref type_status_date, 13890 rows, where+index) |
| `listing` | lang | 7.59 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing` | onepost | 44.03 ms | posts(ref type_status_date, 13966 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 25 ms | posts(ref type_status_date, 13890 rows, where+index) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |
| `listing_no_count` | lang | 0.17 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_no_count` | onepost | 42.96 ms | posts(ref type_status_date, 13966 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 6.14 ms | posts(ref type_status_date, 13890 rows, where+index) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |
| `listing_default` | lang | 13.86 ms | posts(range type_status_locale_date, 45891 rows, filesort+where+index) |
| `listing_default` | onepost | 49.04 ms | posts(ref type_status_date, 13966 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | qtrad | 14.55 ms | posts(ref type_status_date, 13890 rows, where+index) > qtrad_missing(ref PRIMARY, 1 rows, where+index) |
| `listing_page_50` | lang | 7.42 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_page_50` | onepost | 43.76 ms | posts(ref type_status_date, 13966 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 24.34 ms | posts(ref type_status_date, 13890 rows, where+index) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |
| `admin_list` | lang | 8.76 ms | posts(range type_status_locale_date, 25596 rows, filesort+where+index) |
| `admin_list` | onepost | 47.79 ms | posts(range type_status_date, 16853 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 24.92 ms | posts(range type_status_date, 16777 rows, filesort+where+index) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |
| `category` | lang | 7.8 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | onepost | 4.29 ms | tt1(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 4.42 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category_meta` | lang | 12.46 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | onepost | 12.96 ms | tt1(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | qtrad | 10.08 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `search` | lang | 583.06 ms | posts(ALL no key, 94888 rows, filesort+where) |
| `search` | onepost | 300.33 ms | posts(index PRIMARY, 27933 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | qtrad | 221.09 ms | posts(ALL no key, 27781 rows, filesort+where) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |
| `counts_by_language` | lang | 34.32 ms | posts(ref type_status_locale_date, 47444 rows, where+index) |
| `counts_by_language` | onepost | 256.52 ms | tt(ref taxonomy, 5 rows, filesort+temporary+index) > tr(ref term_taxonomy_id, 2366 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | qtrad | 23.21 ms | posts(ref type_status_date, 13890 rows, where+index) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |
| `listing_with_switcher` | lang | 10.49 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_with_switcher` | onepost | 42.57 ms | posts(ref type_status_date, 13966 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 23.82 ms | posts(ref type_status_date, 13890 rows, where+index) > qtrad_missing(ref PRIMARY, 32823 rows, where+index) |

### 500,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | lang | 150.83 ms | posts(ref type_status_date, 239278 rows, where+index) |
| `listing_all_languages` | onepost | 58.03 ms | posts(ref type_status_date, 70461 rows, where+index) |
| `listing_all_languages` | qtrad | 57.1 ms | posts(ref type_status_date, 69105 rows, where+index) |
| `listing` | lang | 36.16 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing` | onepost | 246.28 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 118.59 ms | posts(ref type_status_date, 69105 rows, where+index) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
| `listing_no_count` | lang | 0.2 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_no_count` | onepost | 244.5 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 31.31 ms | posts(ref type_status_date, 69105 rows, where+index) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
| `listing_default` | lang | 68.6 ms | posts(range type_status_locale_date, 222561 rows, filesort+where+index) |
| `listing_default` | onepost | 296 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | qtrad | 59.9 ms | posts(ref type_status_date, 69105 rows, where+index) > qtrad_missing(ref PRIMARY, 1 rows, where+index) |
| `listing_page_50` | lang | 35.12 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_page_50` | onepost | 252.99 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 117.99 ms | posts(ref type_status_date, 69105 rows, where+index) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
| `admin_list` | lang | 34.09 ms | posts(range type_status_locale_date, 129282 rows, filesort+where+index) |
| `admin_list` | onepost | 276.35 ms | posts(range type_status_date, 96150 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 119.53 ms | posts(range type_status_date, 94794 rows, filesort+where+index) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
| `category` | lang | 37.12 ms | term_relationships(ref term_taxonomy_id, 36390 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | onepost | 28.58 ms | tt1(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 22.33 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category_meta` | lang | 63.99 ms | term_relationships(ref term_taxonomy_id, 36390 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | onepost | 72.81 ms | tt1(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | qtrad | 56.01 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `search` | lang | 2407.52 ms | posts(ALL no key, 478556 rows, filesort+where) |
| `search` | onepost | 1379.79 ms | posts(index PRIMARY, 140922 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | qtrad | 1156.33 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
| `counts_by_language` | lang | 142.81 ms | posts(ref type_status_locale_date, 239278 rows, where+index) |
| `counts_by_language` | onepost | 1155.11 ms | tt(ref taxonomy, 5 rows, filesort+temporary+index) > tr(ref term_taxonomy_id, 9220 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | qtrad | 118.2 ms | posts(ref type_status_date, 69105 rows, where+index) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
| `listing_with_switcher` | lang | 36.97 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_with_switcher` | onepost | 239.5 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 118.63 ms | posts(ref type_status_date, 69105 rows, where+index) > qtrad_missing(ref PRIMARY, 166670 rows, where+index) |
