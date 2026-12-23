# WPGlobus (one post, language markers)

Adds the storage of [WPGlobus](https://wordpress.org/plugins/wpglobus/) 3.0.7 (free, wordpress.org), and runs it next to the monolingual baseline, Lang and the `inline` one-post model on one machine. The WPGlobus plugin itself is active, as Lang is in the `lang` model.

- **Content**: `post_title` and `post_content` hold every language, each between markers: `{:en}Hello{:}{:es}Hola{:}`. The plugin picks the language of the request (from the `/es/` URL prefix) with its own parser.
- **No language filter**: listings are not filtered by language. Every post is listed, in the language of the request where it has text, else in the default language. So `listing` and `listing_all_languages` run the same query.
- **Slugs**: no translated slugs. Every language uses the core `post_name`, with the language as a URL prefix, so `single_by_slug` is a core lookup.
- **Counts**: WPGlobus does not count posts per language; `counts_by_language` is the core `wp_count_posts()`, so it is not the same result as in the other models.

## Summary

At 500,000 language versions in 5 languages, without a persistent object cache:

| | Monolingual | Column (Lang) | One post: inline | WPGlobus |
|---|---:|---:|---:|---:|
| List 10 posts in one language, with total | 179 ms | 43 ms | 1,374 ms | 64 ms * |
| Same, without total | 2.1 ms | 4.8 ms | 2.5 ms | 2.4 ms |
| List 10 posts with no language filter | 180 ms | 182-265 ms ** | 63 ms | 64 ms |
| Admin list (20 posts, all statuses) | 443 ms | 100 ms | 1,496 ms | 149 ms * |
| Category listing | 53 ms | 48 ms | 66 ms | 22 ms |
| Search in one language | 1,842 ms | 320 ms | 1,774 ms | 694 ms * |
| Insert a post | 8.0 ms | 9.6 ms | 8.9 ms | 8.4-12.2 ms ** |
| Add a translation | - | 13.6 ms | 9.6 ms | 11.1 ms |
| Add the same image to 3 languages | - | 24.6 ms | 9.0 ms | 10.5 ms |
| Render 40 blocks, 30 of them translated | 3.0 ms | 3.0 ms | 3.0 ms | 3.1 ms |
| Database size | 674 MB | 805 MB | 507 MB | 467 MB |

\* Every post, with the default language as fallback; Lang and `inline` list only the posts that have the language.
\*\* Pass 1 - pass 2 (see Setup).

- **Listings cost the same as with no language at all.** One row per translation group (72,764 rows read instead of 229,389 for the monolingual site with the same content) and no language condition in SQL, so the query is the core one. Lang is faster on listings of one language (43 vs 64 ms) because its index reads only that language, but it returns fewer posts.
- **`inline` pays for its language filter, not for keeping every language in one post**: the same rows without the filter take 63 ms, as WPGlobus does.
- **Search looks at every language**, because all of them are in `post_title` and `post_content`. It is about twice Lang and less than half of the monolingual site.
- **Writes cost about as much as the other one-post models.** A translation is one update of one post.
- **Rendering costs about the same as a page stored in one language**, because the other languages are removed before the blocks are parsed.

## Differences from the `inline` model

- No translated slugs and no slug meta rows: the slug is the same in every language.
- No language filter in listings: posts without a translation are shown in the default language.
- `translations_of_post` lists every enabled language with no query, as the plugin's language switcher does: a link is the URL prefix plus the core slug.

## Not measured

- Redis (warm object cache) runs.
- Translated slugs: WPGlobus has none. Plugins that keep them in post meta pay the unindexed `meta_value` lookup that `single_by_slug` shows for `inline`.
- Page builders, menus, widgets and other per-request costs outside these cases.

## Setup

AMD Ryzen 5 3600 desktop, Windows 11, with other programs running (not an isolated machine). MySQL 8.0.46 (not MariaDB) with a 2 GB buffer pool, `sort_buffer_size` 32M, binary log off. WordPress 7.2, PHP 8.5.14 without Xdebug. Lang at commit `8b96220`, WPGlobus 3.0.7. Median of 15 runs per case; two passes in one session, the second shown. Cases of a few milliseconds varied up to 50% between the passes, longer ones within a few percent, except Lang's `listing_all_languages` at 500k (182 ms in pass 1, 265 ms in pass 2). Compare models within this file, not times with the other results files: MySQL 8.0 chooses different plans than MariaDB for some cases (`listing_default` and `listing_all_languages` for Lang, `admin_list` for the monolingual model). Raw results: [results/2026-12-23-wpglobus.jsonl](results/2026-12-23-wpglobus.jsonl).

## All cases

### 100,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | One post: inline | WPGlobus (one post) |
|---|---:|---:|---:|---:|
| `listing_all_languages` | 38.7 ms / 6q | 41.2 ms / 8q | 14.6 ms / 6q | 14.8 ms / 6q |
| `listing` | 38.4 ms / 6q | 12.2 ms / 8q | 268.9 ms / 6q | 15.0 ms / 6q |
| `listing_no_count` | 2.1 ms / 5q | 4.5 ms / 7q | 2.4 ms / 5q | 2.5 ms / 5q |
| `listing_default` | 38.7 ms / 6q | 39.6 ms / 8q | 63.4 ms / 6q | 15.4 ms / 6q |
| `listing_page_50` | 38.4 ms / 6q | 12.3 ms / 8q | 269.2 ms / 6q | 14.9 ms / 6q |
| `admin_list` | 89.8 ms / 6q | 25.7 ms / 8q | 300.2 ms / 6q | 33.0 ms / 6q |
| `category` | 11.5 ms / 8q | 12.9 ms / 10q | 15.5 ms / 8q | 7.7 ms / 8q |
| `category_meta` | 33.9 ms / 8q | 18.4 ms / 10q | 23.1 ms / 8q | 13.8 ms / 8q |
| `search` | 353.5 ms / 6q | 68.3 ms / 8q | 347.8 ms / 6q | 138.4 ms / 6q |
| `counts_by_language` | 38.3 ms / 1q | 46.6 ms / 1q | 729.0 ms / 1q | 13.1 ms / 1q |
| `translations_of_post` | - | 1.9 ms / 5q | 0.4 ms / 2q | 0.0 ms / 0q |
| `single_by_slug` | - | 1.3 ms / 4q | 35.4 ms / 5q | 1.6 ms / 4q |
| `load_long_posts` | - | 5.3 ms / 7q | 2.6 ms / 5q | 3.6 ms / 5q |
| `listing_with_switcher` | - | 14.4 ms / 8q | 267.8 ms / 6q | 15.7 ms / 6q |
| `render_page_full` | 3.1 ms / 0q | 3.0 ms / 0q | 3.0 ms / 0q | 4.0 ms / 0q |
| `render_page_partial` | 3.0 ms / 0q | 3.0 ms / 0q | 3.0 ms / 0q | 4.9 ms / 0q |
| `insert_post` | 7.9 ms / 32q | 9.2 ms / 36q | 7.9 ms / 32q | 7.9 ms / 34q |
| `create_translation` | - | 12.9 ms / 44q | 9.1 ms / 31q | 8.9 ms / 31q |
| `update_shared` | - | 23.7 ms / 78q | 8.0 ms / 28q | 8.8 ms / 31q |

### 500,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | One post: inline | WPGlobus (one post) |
|---|---:|---:|---:|---:|
| `listing_all_languages` | 179.8 ms / 6q | 264.6 ms / 8q | 63.3 ms / 6q | 64.1 ms / 6q |
| `listing` | 179.0 ms / 6q | 42.6 ms / 8q | 1,373.8 ms / 6q | 63.8 ms / 6q |
| `listing_no_count` | 2.1 ms / 5q | 4.8 ms / 7q | 2.5 ms / 5q | 2.4 ms / 5q |
| `listing_default` | 178.3 ms / 6q | 180.2 ms / 8q | 349.0 ms / 6q | 64.0 ms / 6q |
| `listing_page_50` | 180.7 ms / 6q | 43.1 ms / 8q | 1,378.5 ms / 6q | 63.5 ms / 6q |
| `admin_list` | 442.7 ms / 6q | 100.4 ms / 8q | 1,496.2 ms / 6q | 148.7 ms / 6q |
| `category` | 53.3 ms / 8q | 47.5 ms / 10q | 66.3 ms / 8q | 22.2 ms / 8q |
| `category_meta` | 162.1 ms / 8q | 78.9 ms / 10q | 97.4 ms / 8q | 47.1 ms / 8q |
| `search` | 1,841.6 ms / 6q | 320.2 ms / 8q | 1,774.1 ms / 6q | 694.1 ms / 6q |
| `counts_by_language` | 191.1 ms / 1q | 230.4 ms / 1q | 3,697.6 ms / 1q | 65.2 ms / 1q |
| `translations_of_post` | - | 2.0 ms / 5q | 0.4 ms / 2q | 0.0 ms / 0q |
| `single_by_slug` | - | 1.3 ms / 4q | 158.2 ms / 5q | 1.4 ms / 4q |
| `load_long_posts` | - | 5.5 ms / 7q | 3.0 ms / 5q | 5.3 ms / 5q |
| `listing_with_switcher` | - | 42.6 ms / 8q | 1,376.3 ms / 6q | 65.4 ms / 6q |
| `render_page_full` | 3.0 ms / 0q | 3.0 ms / 0q | 3.0 ms / 0q | 3.1 ms / 0q |
| `render_page_partial` | 3.0 ms / 0q | 3.0 ms / 0q | 3.0 ms / 0q | 3.2 ms / 0q |
| `insert_post` | 8.0 ms / 32q | 9.6 ms / 38q | 8.9 ms / 34q | 12.2 ms / 34q |
| `create_translation` | - | 13.6 ms / 46q | 9.6 ms / 33q | 11.1 ms / 31q |
| `update_shared` | - | 24.6 ms / 80q | 9.0 ms / 30q | 10.5 ms / 31q |
