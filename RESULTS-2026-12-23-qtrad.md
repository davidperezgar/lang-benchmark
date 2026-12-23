# qTrad (one post, language markers)

Adds the storage of [qTrad](https://wordpress.org/plugins/qtrad/) 1.14.4, which continues qTranslate and qTranslate-X, and runs it next to Lang and the one-post model on one machine. The qTrad plugin itself is active, as Lang is in the `lang` model.

- **Content**: `post_title` and `post_content` hold every language, each between markers such as `<!--:es-->` and `<!--:-->`. The plugin picks the language before the blocks are parsed.
- **Languages available**: one `_qtrad_available_languages` meta row per post, such as `|en|es|de|`, updated on save.
- **Slugs**: one `qtranslate_slug_{language}` meta row per translation.
- **Filter**: the setting that hides untranslated posts is on, so every listing is limited to posts with text in the current language. With the setting off, posts without a translation are listed in a fallback language and the query has no language filter, which is the `listing_all_languages` case.

## Summary

At 500,000 language versions in 5 languages, without a persistent object cache:

| | Column (Lang) | One post | qTrad |
|---|---:|---:|---:|
| List 10 posts in one language, with total | 45 ms | 290 ms | 974 ms |
| Same, without total | 8 ms | 268 ms | 675 ms |
| List 10 posts with no language filter | 171 ms | 63 ms | 69 ms |
| Search in one language | 2,759 ms | 1,451 ms | 2,000 ms |
| Insert a post | 11.5 ms | 307 ms | 9.1 ms |
| Add a translation | 17.3 ms | 299 ms | 12.2 ms |
| Add the same image to 3 languages | 26 ms | 13 ms | 16 ms |
| Render 40 blocks, 30 of them translated | 2.8 ms | 4.0 ms | 2.5 ms |
| Database size | 801 MB | 607 MB | 546 MB |

- **Filtered listings are the weak point**, about 3 times slower than language terms and 20 times slower than the column. The filter is two subqueries on `wp_postmeta`, one for the language and one that finds posts saved before the plugin kept the list. For large listings MariaDB reads all of `wp_postmeta` for them.
- **Counting missing translations is slow too**: 8.4 s for `counts_by_language`, which runs one such query per language. It is the plugin's dashboard box and counts published posts only, so it is not the same result as in the other models.
- **Writes are as cheap as with the column**, because one meta row is updated and no terms are recounted.
- **Rendering costs no more than a page stored in one language**, because the other languages are removed before the blocks are parsed.
- **With a warm Redis cache every listing takes 0.8–1.9 ms.**

## Differences from the one-post model

- Nothing is shared inside the content. The whole page is stored once per language, so `update_shared` changes the image in each language, in one update of one post.
- Search looks at the titles in every language, because they are in `post_title`, and matches a word in any language of the post. It finds slightly more posts for that reason (63,781 instead of 63,755). Every other listing returns the same number of posts as the one-post model.
- Every post in the data set has the list of languages. Posts saved before the plugin was active do not, and are checked with regular expressions on the content. That case is not measured.
- One post has one status, as in the one-post model.

## Setup

Ryzen 7 5825U laptop, 16 GB RAM, Docker, no concurrency. MariaDB 10.11 with a 2 GB buffer pool, WordPress 7.2, PHP 8.5, Redis 7. Lang at commit `65fd2ee`. Median of 15 runs per case. Compare models within this file, not times with the other results files. Raw results: [results/2026-12-23-qtrad.jsonl](results/2026-12-23-qtrad.jsonl).

## All cases

### 100,000 posts, no persistent object cache

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 38.6 ms / 9q | 15.8 ms / 6q | 14.2 ms / 7q |
| `listing` | 12.9 ms / 9q | 47.8 ms / 8q | 173.6 ms / 7q |
| `listing_no_count` | 4.7 ms / 8q | 46.5 ms / 7q | 128.6 ms / 6q |
| `listing_default` | 21.2 ms / 9q | 55.4 ms / 8q | 138.4 ms / 7q |
| `listing_page_50` | 13.9 ms / 9q | 45.2 ms / 8q | 168.7 ms / 7q |
| `admin_list` | 14.1 ms / 9q | 54.3 ms / 8q | 214.3 ms / 7q |
| `category` | 12.5 ms / 11q | 6.9 ms / 10q | 19.9 ms / 9q |
| `category_meta` | 17.3 ms / 11q | 14.8 ms / 10q | 25.3 ms / 9q |
| `search` | 518.2 ms / 9q | 264.1 ms / 8q | 362.1 ms / 7q |
| `counts_by_language` | 27.5 ms / 1q | 226.0 ms / 1q | 1,515.7 ms / 10q |
| `translations_of_post` | 2.3 ms / 5q | 0.8 ms / 4q | 0.4 ms / 2q |
| `listing_with_switcher` | 13.3 ms / 9q | 47.3 ms / 8q | 167.3 ms / 7q |
| `render_page_full` | 2.9 ms / 0q | 3.7 ms / 0q | 2.4 ms / 0q |
| `render_page_partial` | 2.9 ms / 0q | 2.8 ms / 0q | 2.3 ms / 0q |
| `insert_post` | 13.4 ms / 37q | 67.0 ms / 41q | 9.9 ms / 37q |
| `create_translation` | 21.0 ms / 50q | 60.7 ms / 49q | 12.0 ms / 35q |
| `update_shared` | 24.4 ms / 78q | 11.5 ms / 37q | 9.0 ms / 30q |

### 100,000 posts, Redis (warm)

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 3.0 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q |
| `listing` | 2.8 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q |
| `listing_no_count` | 2.7 ms / 0q | 1.3 ms / 0q | 1.0 ms / 0q |
| `listing_default` | 2.0 ms / 0q | 1.1 ms / 0q | 1.0 ms / 0q |
| `listing_page_50` | 2.6 ms / 0q | 1.3 ms / 0q | 1.0 ms / 0q |
| `admin_list` | 4.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q |
| `category` | 2.5 ms / 0q | 1.6 ms / 0q | 1.3 ms / 0q |
| `category_meta` | 2.7 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q |
| `search` | 2.5 ms / 0q | 1.2 ms / 0q | 1.1 ms / 0q |
| `counts_by_language` | 26.7 ms / 1q | 0.2 ms / 0q | 0.1 ms / 0q |
| `translations_of_post` | 0.4 ms / 0q | 0.4 ms / 0q | 0.2 ms / 0q |
| `listing_with_switcher` | 2.8 ms / 0q | 2.1 ms / 0q | 2.0 ms / 0q |
| `render_page_full` | 2.3 ms / 0q | 4.5 ms / 0q | 2.7 ms / 0q |
| `render_page_partial` | 2.5 ms / 0q | 3.7 ms / 0q | 2.3 ms / 0q |
| `insert_post` | 13.0 ms / 36q | 62.1 ms / 40q | 13.1 ms / 36q |
| `create_translation` | 17.9 ms / 44q | 67.4 ms / 43q | 13.8 ms / 31q |
| `update_shared` | 27.4 ms / 67q | 13.3 ms / 31q | 11.9 ms / 26q |

### 500,000 posts, no persistent object cache

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 170.5 ms / 9q | 62.6 ms / 6q | 69.3 ms / 7q |
| `listing` | 45.1 ms / 9q | 289.7 ms / 8q | 974.0 ms / 7q |
| `listing_no_count` | 7.7 ms / 8q | 268.4 ms / 7q | 674.7 ms / 6q |
| `listing_default` | 80.7 ms / 9q | 312.5 ms / 8q | 707.7 ms / 7q |
| `listing_page_50` | 47.4 ms / 9q | 264.6 ms / 8q | 999.7 ms / 7q |
| `admin_list` | 43.4 ms / 9q | 299.1 ms / 8q | 1,242.8 ms / 7q |
| `category` | 48.5 ms / 11q | 36.3 ms / 10q | 104.4 ms / 9q |
| `category_meta` | 83.1 ms / 11q | 95.9 ms / 10q | 195.9 ms / 9q |
| `search` | 2,758.5 ms / 9q | 1,451.0 ms / 8q | 1,999.6 ms / 7q |
| `counts_by_language` | 154.2 ms / 1q | 1,238.7 ms / 1q | 8,376.2 ms / 10q |
| `translations_of_post` | 2.9 ms / 5q | 1.1 ms / 4q | 0.5 ms / 2q |
| `listing_with_switcher` | 51.2 ms / 9q | 262.9 ms / 8q | 998.3 ms / 7q |
| `render_page_full` | 2.8 ms / 0q | 4.0 ms / 0q | 2.5 ms / 0q |
| `render_page_partial` | 3.4 ms / 0q | 4.0 ms / 0q | 2.5 ms / 0q |
| `insert_post` | 11.5 ms / 37q | 306.8 ms / 41q | 9.1 ms / 37q |
| `create_translation` | 17.3 ms / 50q | 299.3 ms / 49q | 12.2 ms / 35q |
| `update_shared` | 25.7 ms / 78q | 13.4 ms / 37q | 15.9 ms / 30q |

### 500,000 posts, Redis (warm)

| Case | Lang (column) | One-post model | qTrad (one post) |
|---|---:|---:|---:|
| `listing_all_languages` | 2.4 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q |
| `listing` | 2.6 ms / 0q | 1.4 ms / 0q | 1.0 ms / 0q |
| `listing_no_count` | 3.0 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q |
| `listing_default` | 2.6 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q |
| `listing_page_50` | 2.3 ms / 0q | 1.4 ms / 0q | 1.0 ms / 0q |
| `admin_list` | 4.7 ms / 0q | 1.5 ms / 0q | 1.6 ms / 0q |
| `category` | 3.3 ms / 0q | 2.2 ms / 0q | 1.9 ms / 0q |
| `category_meta` | 3.0 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q |
| `search` | 2.5 ms / 0q | 1.3 ms / 0q | 1.1 ms / 0q |
| `counts_by_language` | 158.9 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q |
| `translations_of_post` | 0.4 ms / 0q | 0.3 ms / 0q | 0.2 ms / 0q |
| `listing_with_switcher` | 3.7 ms / 0q | 2.0 ms / 0q | 2.1 ms / 0q |
| `render_page_full` | 3.3 ms / 0q | 3.5 ms / 0q | 3.3 ms / 0q |
| `render_page_partial` | 3.3 ms / 0q | 3.0 ms / 0q | 3.0 ms / 0q |
| `insert_post` | 13.1 ms / 36q | 299.4 ms / 40q | 14.2 ms / 36q |
| `create_translation` | 18.8 ms / 44q | 304.8 ms / 43q | 15.2 ms / 31q |
| `update_shared` | 33.6 ms / 67q | 13.8 ms / 31q | 17.8 ms / 26q |

## Query plans (no persistent object cache)

### 100,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | lang | 33.9 ms | posts(ref type_status_date, 47701 rows, where+index) |
| `listing_all_languages` | onepost | 12.8 ms | posts(ref type_status_date, 14452 rows, where+index) |
| `listing_all_languages` | qtrad | 10.86 ms | posts(ref type_status_date, 14758 rows, where+index) |
| `listing` | lang | 7.77 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing` | onepost | 44.03 ms | posts(ref type_status_date, 14452 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 169.97 ms | posts(ALL no key, 29517 rows, filesort+where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `listing_no_count` | lang | 0.18 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_no_count` | onepost | 42.93 ms | posts(ref type_status_date, 14452 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 124.97 ms | posts(range type_status_date, 14758 rows, where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `listing_default` | lang | 15.89 ms | posts(range type_status_locale_date, 45891 rows, filesort+where+index) |
| `listing_default` | onepost | 51.03 ms | posts(ref type_status_date, 14452 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | qtrad | 134.04 ms | posts(ALL no key, 29517 rows, filesort+where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `listing_page_50` | lang | 9.04 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_page_50` | onepost | 42.19 ms | posts(ref type_status_date, 14452 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 165.62 ms | posts(ALL no key, 29517 rows, filesort+where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `admin_list` | lang | 7.62 ms | posts(range type_status_locale_date, 25596 rows, filesort+where+index) |
| `admin_list` | onepost | 49.66 ms | posts(range type_status_date, 17339 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 209.99 ms | posts(ref type_status_author, 17645 rows, filesort+where+index) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `category` | lang | 7.06 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | onepost | 3.88 ms | tt1(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 16.1 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_index(index_subquery post_id, 2 rows, where) > qtrad_available(index_subquery post_id, 2 rows, where) |
| `category_meta` | lang | 10.98 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | onepost | 11.12 ms | tt1(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | qtrad | 21.29 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > qtrad_index(index_subquery post_id, 2 rows, where) > qtrad_available(index_subquery post_id, 2 rows, where) |
| `search` | lang | 512.35 ms | posts(ALL no key, 95402 rows, filesort+where) |
| `search` | onepost | 260.82 ms | posts(index PRIMARY, 28905 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | qtrad | 358.15 ms | posts(ALL no key, 29517 rows, filesort+where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `counts_by_language` | lang | 27.37 ms | posts(ref type_status_locale_date, 47701 rows, where+index) |
| `counts_by_language` | onepost | 225.85 ms | tt(ref taxonomy, 5 rows, filesort+temporary+index) > tr(ref term_taxonomy_id, 2045 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | qtrad | 168.43 ms | posts(ALL no key, 29517 rows, filesort+where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |
| `listing_with_switcher` | lang | 7.76 ms | posts(ref type_status_locale_date, 24104 rows, where+index) |
| `listing_with_switcher` | onepost | 43.08 ms | posts(ref type_status_date, 14452 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 163.12 ms | posts(ALL no key, 29517 rows, filesort+where) > qtrad_index(ALL no key, 199305 rows, where) > qtrad_available(ALL no key, 199305 rows, where) |

### 500,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | lang | 164.28 ms | posts(ref type_status_date, 239278 rows, where+index) |
| `listing_all_languages` | onepost | 59.2 ms | posts(ref type_status_date, 70461 rows, where+index) |
| `listing_all_languages` | qtrad | 65.35 ms | posts(ref type_status_date, 69105 rows, where+index) |
| `listing` | lang | 38.41 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing` | onepost | 285.17 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 969.99 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `listing_no_count` | lang | 0.33 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_no_count` | onepost | 264.17 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 670.28 ms | posts(range type_status_date, 69105 rows, where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `listing_default` | lang | 74.3 ms | posts(range type_status_locale_date, 222561 rows, filesort+where+index) |
| `listing_default` | onepost | 307.98 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | qtrad | 703.21 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `listing_page_50` | lang | 40.48 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_page_50` | onepost | 260.02 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 994.84 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `admin_list` | lang | 36.36 ms | posts(range type_status_locale_date, 129282 rows, filesort+where+index) |
| `admin_list` | onepost | 293.89 ms | posts(range type_status_date, 96150 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 1237.38 ms | posts(ref type_status_author, 94790 rows, filesort+where+index) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `category` | lang | 41.25 ms | term_relationships(ref term_taxonomy_id, 36390 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | onepost | 31.86 ms | tt1(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 99.48 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_index(index_subquery post_id, 2 rows, where) > qtrad_available(index_subquery post_id, 2 rows, where) |
| `category_meta` | lang | 74.38 ms | term_relationships(ref term_taxonomy_id, 36390 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 1 rows, where) |
| `category_meta` | onepost | 90.1 ms | tt1(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | qtrad | 189.78 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > qtrad_index(index_subquery post_id, 2 rows, where) > qtrad_available(index_subquery post_id, 2 rows, where) |
| `search` | lang | 2749.74 ms | posts(ALL no key, 478556 rows, filesort+where) |
| `search` | onepost | 1446.78 ms | posts(index PRIMARY, 140922 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | qtrad | 1994.32 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `counts_by_language` | lang | 154.01 ms | posts(ref type_status_locale_date, 239278 rows, where+index) |
| `counts_by_language` | onepost | 1238.52 ms | tt(ref taxonomy, 5 rows, filesort+temporary+index) > tr(ref term_taxonomy_id, 8477 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | qtrad | 956.28 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
| `listing_with_switcher` | lang | 44.1 ms | posts(ref type_status_locale_date, 117110 rows, where+index) |
| `listing_with_switcher` | onepost | 258.83 ms | posts(ref type_status_date, 70461 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 993.67 ms | posts(ALL no key, 138211 rows, filesort+where) > qtrad_index(ALL no key, 997159 rows, where) > qtrad_available(ALL no key, 997159 rows, where) |
