# Translation rows: translated fields in their own table, with digests

Adds two models that keep one post for every language, as the one-post models of [RESULTS-2026-12-23.md](RESULTS-2026-12-23.md) do, and store the translations outside of the post: each translated field is a row of its own table. They are measured with an experimental plugin, [Translation Object Storage Tables](https://github.com/sareiodata/translation-object-storage-tables), active in both models as Lang and qTrad are in theirs. The plugin is written by the authors of this file. Its data model follows Shopify's [translatable resources](https://shopify.dev/docs/apps/build/markets/manage-translated-content).

- **The post** is the original, in the language it was written in. Nothing is added to `wp_posts`, and a translation does not rewrite the post.
- **`wp_content_translations`**: one row per translated field (`resource_type`, `resource_id`, `locale`, `content_key`, `value`), with the `digest` of the original it was made from, an `outdated` flag and the `source` of the translation.
- **`wp_translatable_content`**: one row per translatable field, with the `digest` of the original (16 bytes of its SHA-256), its `locale` and when it last changed. It has no text.
- **`wp_post_locales`**: the index table of `jsonindex` and `hybridindex`, unchanged.
- **Digests**: on every save of a post the plugin compares the digests of its fields, and marks the translations of the ones that changed as outdated.
- **`object`**: the fields are the title, the slug and the whole content.
- **`objectblocks`**: the same, but the content is one field per block. A block has an ID in its attributes and registers what it has to translate; a block without a translation is rendered as it is, so an image exists once. It is a setting of the post or of the post type; the tables and the functions are the same.
- **Other content**: a resource is a type and an ID, so terms, users, meta, options and the data of other plugins are stored in the same two tables. Nothing here measures them, apart from one query per request that finds the translated terms.

## Summary

At 500,000 language versions in 5 languages, without a persistent object cache. Every model was run again on this machine, with MySQL 8.0 and not MariaDB: compare within this file, not with the previous ones.

| | Monolingual | Column (Lang) | One post: JSON + index | One post: meta + blocks + index | qTrad | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|
| List 10 posts in one language, with total | 91 ms (1) | 21 ms | 77 ms | 78 ms | 184 ms | 20 ms (2) | 20 ms (2) |
| Same, with a join to `wp_posts` | – | – | 77 ms | 78 ms | – | 67 ms | 69 ms |
| Same, without total | 1.3 ms (1) | 2.8 ms | 1.4 ms | 1.5 ms | 1.8 ms | 2.0 ms | 2.1 ms |
| Same in the default language, with total | 91 ms | 98 ms | 32 ms (3) | 33 ms (3) | 44 ms | 38 ms | 38 ms |
| Admin list in one language | 251 ms (1) | 54 ms | 107 ms | 111 ms | 245 ms | 53 ms (2) | 53 ms (2) |
| Search in one language | 1,223 ms (1) | 228 ms | 424 ms | 839 ms (4) | 686 ms (4) | 735 ms | 761 ms |
| Posts per language and status | 89 ms | 108 ms | 248 ms | 250 ms | 1,215 ms | 249 ms | 247 ms |
| Find a post by its translated slug | – | 0.8 ms | 1.1 ms | 0.9 ms | 83 ms | 1.1 ms | 1.2 ms |
| Insert a post | 5.0 ms / 32q | 5.8 ms / 36q | 6.2 ms / 36q | 6.2 ms / 36q | 7.1 ms / 41q | 5.5 ms / 37q | 5.5 ms / 37q |
| Add a translation, and save the post | – | 8.0 ms / 44q | 6.1 ms / 30q | 6.9 ms / 34q | 9.8 ms / 39q | 6.7 ms / 37q | 6.8 ms / 37q |
| Add a translation, without saving the post | – | – | 0.5 ms / 3q | – | – | 1.3 ms / 8q | 1.4 ms / 8q |
| Add the same image to 3 languages | – | 16.5 ms / 78q | 5.9 ms / 29q | 5.9 ms / 28q | 9.0 ms / 33q | 7.6 ms / 44q | 5.8 ms / 32q |
| Render 40 blocks, 30 of them translated | 1.3 ms | 1.3 ms | 1.3 ms | 2.0 ms | 1.3 ms | 1.3 ms | 2.0 ms |
| Size of 10 long posts, loaded to show one language | – | 117 KB | 557 KB | 574 KB | 558 KB | 226 KB | 243 KB |
| Translations whose original changed, first 100 of the site | – | – | – | – | – | 0.2 ms | 0.2 ms |
| Database size | 674 MB | 805 MB | 578 MB | 654 MB | 566 MB | 858 MB | 855 MB |

(1) Every post of the site: the monolingual site has no language to filter by, and 3 to 6 times as many posts in the result.
(2) Answered from the index table alone. The row below is the same listing with the join that `jsonindex` and `hybridindex` do.
(3) No language filter: these models take the source language of every post to be the default language.
(4) Matches words in any language, so it finds about 17% more posts than there are in that language.

- **For listings, where the translations are stored makes no difference: the index table does the work.** With the same query, the three models with the index take 67–78 ms. The plugin takes 20 ms, as the column, because a listing that filters and sorts by type, status and date is answered from the index without the join to `wp_posts`. That is a change to the query that `jsonindex` and `hybridindex` could have too, not a property of the rows.
- **Adding a translation costs what it costs elsewhere when the post is saved with it**: 6.7 ms and 37 queries, between JSON (5.3–6.1 ms) and the column (8.0 ms). The plugin does not save the post, so here `run.php` does, as in the other models: hooks, modified date and caches.
- **Without the save, the write itself is slower than JSON's**: 1.3 ms and 8 queries, against 0.5 ms and 3 queries for one `UPDATE` of the post row and one row in the index. The 8 queries read the digests of the post and check the locales it has, write the rows, and update the index. A translation saved this way fires no `save_post` and does not change the modified date: code that has to know listens to an action of the plugin.
- **Search is the slow read**: 735 ms, 1.7 times `jsonindex` and 3.2 times the column, which has the text and the language in one row. Here the text of a translation is in another table, read once per post and search term. It finds the same 54,498 posts as `jsonindex`. The plugin makes MySQL read the index first; left to choose, it read every post of the site and took 1,670 ms.
- **A request reads the original and one language, not every language**: 226 KB for 10 long posts, where the models with every language in the row or in its meta read 557–574 KB, and one post per language 117 KB.
- **It is the biggest database**: 858 MB, 48% more than `jsonindex` and 7% more than the column. A translated field is a row with its own key: 498 MB for a million rows, and 43 MB for the digests of the originals.
- **Inserting a post costs what it costs on a monolingual site**, plus 5 queries: the digests of its fields, its row in the index, and the terms with a translation.
- **Translated by blocks, an image added to a post is one update of the post** and no translation changes (32 queries). As one content field, every translated content is saved again with the image (44 queries, 7.6 ms).
- **Rendering by blocks costs what block variants cost**: 2.0 ms for a page with 30 translated blocks, 1.3 ms when the content is one field.
- **With a warm Redis cache a listing takes 1.0 ms**, against 0.65–0.75 ms in the other one-post models and 1.5 ms with the column: the translated fields of the 10 posts and the list of translated terms are two more reads from the cache.
- **The digests cost 43 MB and one read per save, and give one thing no other model here has**: the translations made from an original that has since changed are found with an index, 0.2 ms for the first 100 of the site. Any model could store a hash of the source next to a translation; none of the others does.

## Posts with 10 blocks

In the data set of the other files every post is one paragraph of 80 words, so a post translated by blocks has as many rows as one translated as a whole. `generate.php --blocks=10 --words=20` writes posts of 10 paragraphs of 20 words. Ten models were run on it. At 500,000 language versions, without a persistent object cache:

| | Monolingual | Column (Lang) | One post: blocks | One post: JSON + index | One post: meta + blocks + index | qTrad | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| List 10 posts in one language, with total | 92 ms (1) | 21 ms | 207 ms | 410 ms | 91 ms | 185 ms | 21 ms (2) | 20 ms (2) |
| Same, with a join to `wp_posts` | – | – | – | 410 ms | 91 ms | – | 86 ms | 83 ms |
| Search in one language | 2,060 ms (1) | 273 ms | 1,353 ms (4) | 790 ms | 1,234 ms (4) | 781 ms (4) | 1,595 ms | 2,201 ms |
| Insert a post | 5.7 ms | 5.7 ms | 255 ms | 5.5 ms | 5.4 ms | 8.1 ms | 5.9 ms | 6.1 ms |
| Add a translation, and save the post | – | 8.4 ms / 44q | 249 ms / 49q | 5.4 ms / 30q | 6.4 ms / 34q | 10.6 ms / 39q | 6.6 ms / 37q | 7.4 ms / 37q |
| Add a translation, without saving the post | – | – | – | 0.5 ms / 3q | – | – | 1.4 ms / 8q | 2.1 ms / 8q |
| Translations whose original changed, first 100 of the site | – | – | – | – | – | – | 0.2 ms | 0.2 ms |
| Database size | 1,394 MB | 1,515 MB | 1,865 MB | 1,481 MB | 1,907 MB | 1,446 MB | 1,647 MB | 2,819 MB |

- **By blocks, the rows cost space**: 12 rows per translation and not 3. The database is 71% bigger than with the content as one field, and 90% bigger than `jsonindex`. It is the only one here that does not fit in the 2 GB buffer pool.
- **And search**: 2,201 ms, against 1,595 ms with one field, 790 ms for `jsonindex` and 273 ms for the column. Every search term is looked for in the 12 rows of a post. Translated rows do not get cheaper to search as they get smaller.
- **The search of the plugin grows faster with the text than the others**: with 2.5 times the words, 2.2 times the time as one field, 1.9 times for `jsonindex`, 1.2 times for the column.
- **Listings do not change**: the index has what they need. Without it, the JSON model takes 410 ms and not 77 ms, because the rows of `wp_posts` it joins are bigger.
- **Writes change little**: one multi-row insert, whatever the number of blocks.
- A block here is a whole paragraph with its markup. A block that registers only its texts has smaller rows and is not outdated by a change of style; that is not measured.

## Differences from the other one-post models

- A translation that is added has the fields it is given, and the others are shown in the source language. `create_translation` gives it the title and the text, as in the other models; images are not copied in `objectblocks`.
- A listing in a language takes 8 queries and not 6: the translated fields of its posts, and the terms that have a translation.
- The default language is filtered like any other, with the index: the source language of a post is stored, and does not have to be the default language.
- `post_content` stays in the source language. Without the plugin, the site shows the original.
- One post has one status and one date, as in every one-post model. A translation is live as soon as it is saved.

## What this does not measure

- The plugin has no editor, no REST fields and no URLs per language. Only `WP_Query` with `lang` gives translated posts; `get_post()` gives the original. See its [README](https://github.com/sareiodata/translation-object-storage-tables#limits) for the limits.
- Terms, users, meta and options with translations: the data sets have none.
- Sorting by a translated title: the index has no title, and the plugin sorts by the original.
- Posts with 20 to 100 blocks, more than 5 languages, and writes at the same time.
- Revisions and exports do not have the translations, as in the meta and JSON models.
- `listing_join` with Redis is the cached result of `listing`: core builds the cache key before the query is changed.
- MariaDB. The times of the other models are not the ones of the previous files for that reason too: the custom-table and post meta models take 680–920 ms for a listing here.

## Setup

Ryzen 7 5800X3D, 32 GB RAM, Docker (DDEV), no concurrency. MySQL 8.0.46 with a 2 GB buffer pool, WordPress 7.2, PHP 8.3, Redis 8. Lang at commit `8b96220`, qTrad 1.14.5, Translation Object Storage Tables at commit `7cc7577`. Median of 15 runs per case.

The two object models were run again after the others, with a fix to their search query. Of their other cases, none changed its query count or its result count, and none moved by more than 15% except `listing_join` of `objectblocks` on the 10-block data (272 ms the first time, 83 ms the second), right after the generation of a database bigger than the buffer pool.

Raw results: [results/2026-12-24-object.jsonl](results/2026-12-24-object.jsonl) and [results/2026-12-24-object-10-blocks.jsonl](results/2026-12-24-object-10-blocks.jsonl).

Database sizes at 500,000 language versions, in MB. One block: mono 674, lang 805, taxonomy 808, table 754, postmeta 826, onepost 611, inline 507, langmeta 546, json 484, jsonindex 578, hybrid 560, hybridindex 654, qtrad 566, object 858, objectblocks 855. Ten blocks: mono 1,394, lang 1,515, onepost 1,865, json 1,387, jsonindex 1,481, hybrid 1,813, hybridindex 1,907, qtrad 1,446, object 1,647, objectblocks 2,819.

## All cases, posts of one block


### 100,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | Taxonomy | Custom table | Post meta | One post: blocks | One post: inline | One post: meta | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 20.2 ms / 6q | 21.1 ms / 8q | 20.2 ms / 6q | 20.5 ms / 6q | 20.5 ms / 6q | 8.1 ms / 6q | 7.9 ms / 6q | 7.9 ms / 6q | 7.9 ms / 6q | 7.9 ms / 6q | 7.9 ms / 6q | 7.9 ms / 6q | 8.3 ms / 7q | 7.9 ms / 7q | 8.0 ms / 7q |
| `listing` | 20.1 ms / 6q | 6.5 ms / 8q | 24.6 ms / 8q | 164.4 ms / 6q | 109.4 ms / 6q | 38.5 ms / 8q | 217.2 ms / 6q | 33.5 ms / 6q | 30.5 ms / 6q | 16.7 ms / 6q | 32.8 ms / 6q | 16.8 ms / 6q | 37.8 ms / 7q | 5.7 ms / 8q | 5.9 ms / 8q |
| `listing_join` | – | – | – | – | – | – | – | – | – | – | – | – | – | 14.9 ms / 8q | 14.9 ms / 8q |
| `listing_no_count` | 1.4 ms / 5q | 2.5 ms / 7q | 25.0 ms / 7q | 1.6 ms / 5q | 107.3 ms / 5q | 37.3 ms / 7q | 1.7 ms / 5q | 32.7 ms / 5q | 1.3 ms / 5q | 1.5 ms / 5q | 33.2 ms / 5q | 1.7 ms / 5q | 2.0 ms / 6q | 1.9 ms / 7q | 2.1 ms / 7q |
| `listing_default` | 20.3 ms / 6q | 21.6 ms / 8q | 47.5 ms / 8q | 159.5 ms / 6q | 132.1 ms / 6q | 29.9 ms / 8q | 32.9 ms / 6q | 7.9 ms / 6q | 7.8 ms / 6q | 8.0 ms / 6q | 7.9 ms / 6q | 7.9 ms / 6q | 10.7 ms / 7q | 9.2 ms / 8q | 9.3 ms / 8q |
| `listing_page_50` | 20.4 ms / 6q | 6.4 ms / 8q | 24.0 ms / 8q | 160.7 ms / 6q | 109.1 ms / 6q | 37.8 ms / 8q | 215.5 ms / 6q | 32.8 ms / 6q | 30.1 ms / 6q | 16.4 ms / 6q | 31.5 ms / 6q | 15.9 ms / 6q | 37.7 ms / 7q | 5.7 ms / 8q | 5.7 ms / 8q |
| `admin_list` | 52.1 ms / 6q | 13.6 ms / 8q | 25.4 ms / 8q | 32.7 ms / 6q | 110.3 ms / 6q | 49.5 ms / 8q | 240.7 ms / 6q | 33.5 ms / 6q | 27.5 ms / 6q | 22.4 ms / 6q | 32.3 ms / 6q | 22.3 ms / 6q | 49.7 ms / 7q | 12.3 ms / 8q | 12.4 ms / 8q |
| `category` | 6.8 ms / 8q | 6.9 ms / 10q | 7.6 ms / 10q | 11.6 ms / 8q | 18.4 ms / 8q | 5.4 ms / 10q | 10.8 ms / 8q | 10.8 ms / 8q | 3.4 ms / 8q | 4.4 ms / 8q | 9.1 ms / 8q | 4.4 ms / 8q | 5.3 ms / 9q | 4.5 ms / 10q | 4.8 ms / 10q |
| `category_meta` | 15.8 ms / 8q | 9.2 ms / 10q | 10.0 ms / 10q | 14.4 ms / 8q | 19.0 ms / 8q | 11.6 ms / 10q | 13.7 ms / 8q | 11.7 ms / 8q | 5.4 ms / 8q | 5.9 ms / 8q | 9.7 ms / 8q | 7.5 ms / 8q | 9.5 ms / 9q | 6.2 ms / 10q | 6.9 ms / 10q |
| `search` | 256.3 ms / 6q | 44.0 ms / 8q | 338.3 ms / 8q | 382.8 ms / 6q | 480.0 ms / 6q | 144.2 ms / 8q | 282.9 ms / 6q | 419.5 ms / 6q | 73.4 ms / 6q | 85.4 ms / 6q | 234.8 ms / 6q | 164.0 ms / 6q | 135.8 ms / 7q | 139.4 ms / 7q | 144.7 ms / 7q |
| `counts_by_language` | 18.4 ms / 1q | 22.7 ms / 1q | 143.7 ms / 1q | 188.3 ms / 1q | 358.2 ms / 1q | 132.5 ms / 1q | 609.8 ms / 1q | 229.5 ms / 1q | 42.4 ms / 1q | 50.2 ms / 1q | 175.7 ms / 1q | 49.9 ms / 1q | 242.1 ms / 10q | 48.8 ms / 1q | 49.5 ms / 1q |
| `find_outdated` | – | – | – | – | – | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.2 ms / 1q |
| `translations_of_post` | – | 1.1 ms / 5q | 1.8 ms / 9q | 0.3 ms / 2q | 1.6 ms / 9q | 0.7 ms / 4q | 0.3 ms / 2q | 0.2 ms / 1q | 0.1 ms / 1q | 0.2 ms / 1q | 0.1 ms / 1q | 0.1 ms / 1q | 0.4 ms / 2q | 0.2 ms / 1q | 0.1 ms / 1q |
| `single_by_slug` | – | 0.8 ms / 4q | 1.0 ms / 4q | 0.8 ms / 4q | 1.0 ms / 4q | 15.7 ms / 5q | 14.6 ms / 5q | 15.6 ms / 5q | 30.4 ms / 5q | 1.1 ms / 5q | 15.8 ms / 5q | 1.0 ms / 5q | 16.7 ms / 6q | 1.4 ms / 6q | 1.2 ms / 6q |
| `load_long_posts` | – | 2.8 ms / 7q | 1.5 ms / 5q | 1.4 ms / 5q | 1.6 ms / 5q | 2.0 ms / 5q | 1.6 ms / 5q | 1.8 ms / 5q | 2.4 ms / 5q | 2.3 ms / 5q | 1.6 ms / 5q | 1.7 ms / 5q | 2.1 ms / 6q | 1.8 ms / 7q | 2.1 ms / 7q |
| `listing_with_switcher` | – | 6.7 ms / 8q | 26.0 ms / 12q | 165.6 ms / 8q | 109.4 ms / 10q | 38.4 ms / 8q | 213.2 ms / 6q | 33.4 ms / 6q | 29.7 ms / 6q | 16.1 ms / 6q | 30.9 ms / 6q | 15.7 ms / 6q | 38.2 ms / 7q | 6.1 ms / 9q | 6.0 ms / 9q |
| `render_page_full` | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 2.1 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 2.0 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 5.6 ms / 32q | 5.6 ms / 36q | 24.6 ms / 42q | 4.9 ms / 34q | 5.5 ms / 36q | 50.9 ms / 41q | 5.5 ms / 32q | 5.2 ms / 35q | 5.3 ms / 35q | 5.5 ms / 36q | 5.9 ms / 35q | 5.4 ms / 36q | 7.5 ms / 41q | 5.5 ms / 37q | 5.6 ms / 37q |
| `create_translation` | – | 7.9 ms / 44q | 23.6 ms / 37q | 2.8 ms / 17q | 5.6 ms / 32q | 53.5 ms / 49q | 5.9 ms / 31q | 6.6 ms / 37q | 5.2 ms / 29q | 5.7 ms / 30q | 6.4 ms / 33q | 6.4 ms / 34q | 10.2 ms / 39q | 6.4 ms / 37q | 7.6 ms / 37q |
| `create_translation_no_save` | – | – | – | – | – | – | – | – | 0.3 ms / 2q | 0.5 ms / 3q | – | – | – | 1.3 ms / 8q | 1.5 ms / 8q |
| `update_shared` | – | 15.7 ms / 78q | 14.1 ms / 75q | 14.6 ms / 75q | 15.1 ms / 72q | 7.6 ms / 37q | 5.2 ms / 28q | 6.2 ms / 34q | 5.3 ms / 29q | 6.0 ms / 29q | 5.2 ms / 28q | 5.4 ms / 28q | 9.0 ms / 33q | 7.3 ms / 44q | 6.4 ms / 32q |

### 100,000 posts, Redis (warm)

| Case | Monolingual | Lang (column) | Taxonomy | Custom table | Post meta | One post: blocks | One post: inline | One post: meta | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 0.7 ms / 0q | 1.1 ms / 0q | 0.8 ms / 0q | 0.6 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q |
| `listing` | 0.6 ms / 0q | 1.5 ms / 0q | 1.1 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `listing_join` | – | – | – | – | – | – | – | – | – | – | – | – | – | 1.1 ms / 0q | 1.0 ms / 0q |
| `listing_no_count` | 0.6 ms / 0q | 1.5 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.8 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.0 ms / 0q |
| `listing_default` | 0.6 ms / 0q | 1.7 ms / 0q | 1.1 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.8 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `listing_page_50` | 0.6 ms / 0q | 1.5 ms / 0q | 1.1 ms / 0q | 0.6 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.0 ms / 0q |
| `admin_list` | 0.8 ms / 0q | 2.3 ms / 0q | 1.3 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 1.1 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q |
| `category` | 0.8 ms / 0q | 2.0 ms / 0q | 1.1 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 1.0 ms / 0q | 1.0 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q |
| `category_meta` | 0.8 ms / 0q | 1.7 ms / 0q | 1.1 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 1.1 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.0 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q | 1.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q |
| `search` | 0.7 ms / 0q | 1.5 ms / 0q | 1.1 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `counts_by_language` | 18.3 ms / 1q | 22.6 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `find_outdated` | – | – | – | – | – | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.2 ms / 1q |
| `translations_of_post` | – | 0.3 ms / 0q | 1.0 ms / 0q | 0.1 ms / 0q | 0.7 ms / 0q | 0.2 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.0 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `single_by_slug` | – | 0.5 ms / 0q | 0.6 ms / 0q | 0.4 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.6 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.6 ms / 0q | 0.5 ms / 0q |
| `load_long_posts` | – | 1.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q | 1.2 ms / 0q | 1.1 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q |
| `listing_with_switcher` | – | 1.9 ms / 0q | 2.9 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 1.2 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.2 ms / 0q | 1.5 ms / 0q | 1.4 ms / 0q |
| `render_page_full` | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q |
| `insert_post` | 8.0 ms / 31q | 9.9 ms / 35q | 27.5 ms / 41q | 8.3 ms / 33q | 8.6 ms / 35q | 54.5 ms / 40q | 7.8 ms / 31q | 9.1 ms / 34q | 8.5 ms / 34q | 8.8 ms / 35q | 9.1 ms / 34q | 8.9 ms / 35q | 10.8 ms / 40q | 8.9 ms / 36q | 9.3 ms / 36q |
| `create_translation` | – | 10.6 ms / 38q | 25.0 ms / 27q | 3.4 ms / 14q | 5.4 ms / 22q | 57.1 ms / 43q | 9.3 ms / 27q | 10.5 ms / 34q | 8.8 ms / 26q | 8.8 ms / 27q | 9.6 ms / 30q | 9.9 ms / 31q | 13.5 ms / 35q | 10.2 ms / 34q | 10.8 ms / 34q |
| `create_translation_no_save` | – | – | – | – | – | – | – | – | 0.3 ms / 1q | 0.4 ms / 2q | – | – | – | 1.9 ms / 7q | 1.7 ms / 7q |
| `update_shared` | – | 22.8 ms / 67q | 19.9 ms / 60q | 21.2 ms / 67q | 19.9 ms / 57q | 10.2 ms / 31q | 9.1 ms / 24q | 9.4 ms / 31q | 8.8 ms / 26q | 8.5 ms / 26q | 8.9 ms / 25q | 8.7 ms / 25q | 12.1 ms / 29q | 11.8 ms / 41q | 8.9 ms / 29q |

### 500,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | Taxonomy | Custom table | Post meta | One post: blocks | One post: inline | One post: meta | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 92.2 ms / 6q | 91.2 ms / 8q | 91.0 ms / 6q | 91.6 ms / 6q | 91.2 ms / 6q | 32.6 ms / 6q | 33.0 ms / 6q | 32.6 ms / 6q | 32.7 ms / 6q | 32.2 ms / 6q | 33.0 ms / 6q | 32.6 ms / 6q | 32.8 ms / 7q | 32.6 ms / 7q | 32.5 ms / 7q |
| `listing` | 91.4 ms / 6q | 21.4 ms / 8q | 136.2 ms / 8q | 922.7 ms / 6q | 682.2 ms / 6q | 199.0 ms / 8q | 1,072.4 ms / 6q | 176.8 ms / 6q | 163.2 ms / 6q | 76.6 ms / 6q | 190.4 ms / 6q | 78.0 ms / 6q | 184.2 ms / 7q | 20.1 ms / 8q | 20.1 ms / 8q |
| `listing_join` | – | – | – | – | – | – | – | – | – | – | – | – | – | 66.9 ms / 8q | 69.3 ms / 8q |
| `listing_no_count` | 1.3 ms / 5q | 2.8 ms / 7q | 132.9 ms / 7q | 1.5 ms / 5q | 686.8 ms / 5q | 195.8 ms / 7q | 1.5 ms / 5q | 171.8 ms / 5q | 1.5 ms / 5q | 1.4 ms / 5q | 188.2 ms / 5q | 1.5 ms / 5q | 1.8 ms / 6q | 1.9 ms / 7q | 1.9 ms / 7q |
| `listing_default` | 90.8 ms / 6q | 97.6 ms / 8q | 271.0 ms / 8q | 894.5 ms / 6q | 824.8 ms / 6q | 160.3 ms / 8q | 173.4 ms / 6q | 32.5 ms / 6q | 32.3 ms / 6q | 32.1 ms / 6q | 32.9 ms / 6q | 32.6 ms / 6q | 44.2 ms / 7q | 38.0 ms / 8q | 38.0 ms / 8q |
| `listing_page_50` | 90.7 ms / 6q | 21.1 ms / 8q | 138.4 ms / 8q | 900.7 ms / 6q | 686.9 ms / 6q | 201.8 ms / 8q | 1,073.7 ms / 6q | 174.8 ms / 6q | 158.4 ms / 6q | 72.5 ms / 6q | 188.4 ms / 6q | 75.1 ms / 6q | 184.3 ms / 7q | 20.1 ms / 8q | 20.6 ms / 8q |
| `admin_list` | 251.2 ms / 6q | 54.4 ms / 8q | 137.4 ms / 8q | 164.2 ms / 6q | 704.8 ms / 6q | 255.9 ms / 8q | 1,185.8 ms / 6q | 179.3 ms / 6q | 153.5 ms / 6q | 106.9 ms / 6q | 195.8 ms / 6q | 110.9 ms / 6q | 244.9 ms / 7q | 52.5 ms / 8q | 53.6 ms / 8q |
| `category` | 25.8 ms / 8q | 24.3 ms / 10q | 29.7 ms / 10q | 53.4 ms / 8q | 113.3 ms / 8q | 17.4 ms / 10q | 46.7 ms / 8q | 51.2 ms / 8q | 9.1 ms / 8q | 15.1 ms / 8q | 53.4 ms / 8q | 15.1 ms / 8q | 16.7 ms / 9q | 14.9 ms / 10q | 15.4 ms / 10q |
| `category_meta` | 79.8 ms / 8q | 35.8 ms / 10q | 40.8 ms / 10q | 70.7 ms / 8q | 107.6 ms / 8q | 52.2 ms / 10q | 66.5 ms / 8q | 51.0 ms / 8q | 20.5 ms / 8q | 24.0 ms / 8q | 46.0 ms / 8q | 34.9 ms / 8q | 38.5 ms / 9q | 24.2 ms / 10q | 24.1 ms / 10q |
| `search` | 1,223.1 ms / 6q | 228.4 ms / 8q | 1,732.1 ms / 8q | 2,002.1 ms / 6q | 2,750.7 ms / 6q | 716.4 ms / 8q | 1,448.4 ms / 6q | 2,087.2 ms / 6q | 366.0 ms / 6q | 423.9 ms / 6q | 1,360.9 ms / 6q | 839.1 ms / 6q | 686.2 ms / 7q | 735.1 ms / 7q | 761.0 ms / 7q |
| `counts_by_language` | 89.3 ms / 1q | 108.5 ms / 1q | 815.4 ms / 1q | 1,064.5 ms / 1q | 2,265.6 ms / 1q | 690.9 ms / 1q | 3,322.4 ms / 1q | 1,179.2 ms / 1q | 232.1 ms / 1q | 248.0 ms / 1q | 1,029.2 ms / 1q | 249.9 ms / 1q | 1,214.9 ms / 10q | 248.6 ms / 1q | 248.5 ms / 1q |
| `find_outdated` | – | – | – | – | – | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.3 ms / 1q |
| `translations_of_post` | – | 1.2 ms / 5q | 1.6 ms / 9q | 0.3 ms / 2q | 1.6 ms / 9q | 0.6 ms / 4q | 0.3 ms / 2q | 0.1 ms / 1q | 0.1 ms / 1q | 0.2 ms / 1q | 0.2 ms / 1q | 0.1 ms / 1q | 0.3 ms / 2q | 0.1 ms / 1q | 0.1 ms / 1q |
| `single_by_slug` | – | 0.8 ms / 4q | 0.8 ms / 4q | 0.8 ms / 4q | 0.8 ms / 4q | 78.9 ms / 5q | 74.1 ms / 5q | 74.9 ms / 5q | 158.5 ms / 5q | 1.1 ms / 5q | 78.3 ms / 5q | 0.9 ms / 5q | 82.9 ms / 6q | 1.1 ms / 6q | 1.2 ms / 6q |
| `load_long_posts` | – | 2.9 ms / 7q | 1.6 ms / 5q | 1.2 ms / 5q | 1.4 ms / 5q | 1.9 ms / 5q | 1.6 ms / 5q | 1.8 ms / 5q | 2.3 ms / 5q | 2.3 ms / 5q | 1.7 ms / 5q | 1.9 ms / 5q | 2.0 ms / 6q | 2.2 ms / 7q | 2.1 ms / 7q |
| `listing_with_switcher` | – | 21.8 ms / 8q | 141.2 ms / 12q | 882.8 ms / 8q | 684.5 ms / 10q | 198.1 ms / 8q | 1,070.6 ms / 6q | 175.9 ms / 6q | 156.9 ms / 6q | 73.4 ms / 6q | 187.5 ms / 6q | 75.2 ms / 6q | 184.4 ms / 7q | 20.4 ms / 9q | 20.5 ms / 9q |
| `render_page_full` | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.2 ms / 0q | 1.2 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 5.0 ms / 32q | 5.8 ms / 36q | 110.8 ms / 42q | 5.0 ms / 34q | 5.4 ms / 36q | 245.9 ms / 41q | 5.6 ms / 32q | 5.2 ms / 35q | 5.1 ms / 35q | 6.2 ms / 36q | 5.4 ms / 35q | 6.2 ms / 36q | 7.1 ms / 41q | 5.4 ms / 37q | 6.3 ms / 37q |
| `create_translation` | – | 8.0 ms / 44q | 113.0 ms / 37q | 2.5 ms / 17q | 4.9 ms / 32q | 245.5 ms / 49q | 6.2 ms / 31q | 6.4 ms / 37q | 5.3 ms / 29q | 6.1 ms / 30q | 6.1 ms / 33q | 6.9 ms / 34q | 9.8 ms / 39q | 6.7 ms / 37q | 6.8 ms / 37q |
| `create_translation_no_save` | – | – | – | – | – | – | – | – | 0.3 ms / 2q | 0.5 ms / 3q | – | – | – | 1.3 ms / 8q | 1.4 ms / 8q |
| `update_shared` | – | 16.5 ms / 78q | 14.3 ms / 75q | 13.9 ms / 75q | 15.0 ms / 72q | 6.9 ms / 37q | 5.8 ms / 28q | 6.2 ms / 34q | 5.3 ms / 29q | 5.9 ms / 29q | 5.5 ms / 28q | 5.9 ms / 28q | 9.0 ms / 33q | 7.6 ms / 44q | 5.7 ms / 32q |

### 500,000 posts, Redis (warm)

| Case | Monolingual | Lang (column) | Taxonomy | Custom table | Post meta | One post: blocks | One post: inline | One post: meta | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 0.6 ms / 0q | 1.3 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q |
| `listing` | 0.6 ms / 0q | 1.5 ms / 0q | 0.9 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.0 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.0 ms / 0q | 1.1 ms / 0q |
| `listing_join` | – | – | – | – | – | – | – | – | – | – | – | – | – | 1.1 ms / 0q | 1.1 ms / 0q |
| `listing_no_count` | 0.6 ms / 0q | 1.5 ms / 0q | 0.9 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.0 ms / 0q | 1.1 ms / 0q |
| `listing_default` | 0.6 ms / 0q | 1.5 ms / 0q | 0.9 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `listing_page_50` | 0.6 ms / 0q | 1.5 ms / 0q | 1.0 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `admin_list` | 0.8 ms / 0q | 2.3 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 1.3 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q |
| `category` | 0.8 ms / 0q | 2.0 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q |
| `category_meta` | 0.8 ms / 0q | 2.0 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q |
| `search` | 0.7 ms / 0q | 1.6 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.2 ms / 0q | 1.2 ms / 0q |
| `counts_by_language` | 88.5 ms / 1q | 111.0 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `find_outdated` | – | – | – | – | – | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.2 ms / 1q |
| `translations_of_post` | – | 0.3 ms / 0q | 0.7 ms / 0q | 0.1 ms / 0q | 0.7 ms / 0q | 0.2 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.0 ms / 0q | 0.0 ms / 0q | 0.0 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `single_by_slug` | – | 0.5 ms / 0q | 0.5 ms / 0q | 0.4 ms / 0q | 0.6 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.6 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q |
| `load_long_posts` | – | 1.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.1 ms / 0q | 1.3 ms / 0q | 0.9 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q | 1.3 ms / 0q | 1.1 ms / 0q | 1.2 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q |
| `listing_with_switcher` | – | 2.1 ms / 0q | 2.5 ms / 0q | 1.1 ms / 0q | 2.1 ms / 0q | 1.2 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.2 ms / 0q | 1.5 ms / 0q | 1.5 ms / 0q |
| `render_page_full` | 1.3 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 7.8 ms / 31q | 9.6 ms / 35q | 113.2 ms / 41q | 8.1 ms / 33q | 8.6 ms / 35q | 249.9 ms / 40q | 7.8 ms / 31q | 9.0 ms / 34q | 8.4 ms / 34q | 8.6 ms / 35q | 8.6 ms / 34q | 8.6 ms / 35q | 10.5 ms / 40q | 8.6 ms / 36q | 8.9 ms / 36q |
| `create_translation` | – | 11.6 ms / 38q | 110.8 ms / 27q | 3.4 ms / 14q | 5.4 ms / 22q | 252.5 ms / 43q | 8.7 ms / 27q | 9.7 ms / 34q | 8.3 ms / 26q | 8.5 ms / 27q | 10.3 ms / 30q | 10.8 ms / 31q | 13.7 ms / 35q | 10.2 ms / 34q | 10.2 ms / 34q |
| `create_translation_no_save` | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.4 ms / 2q | – | – | – | 1.8 ms / 7q | 1.9 ms / 7q |
| `update_shared` | – | 22.6 ms / 67q | 20.7 ms / 60q | 22.7 ms / 67q | 18.8 ms / 57q | 10.7 ms / 31q | 8.1 ms / 24q | 9.5 ms / 31q | 8.3 ms / 26q | 8.8 ms / 26q | 9.2 ms / 25q | 9.4 ms / 25q | 12.6 ms / 29q | 11.7 ms / 41q | 9.6 ms / 29q |

## Query plans, posts of one block (no persistent object cache)

### 100,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | mono | 18.88 ms | posts(ref type_status_date, 47558 rows, index) |
| `listing_all_languages` | lang | 18.84 ms | posts(ref type_status_date, 46939 rows, index) |
| `listing_all_languages` | taxonomy | 18.58 ms | posts(ref type_status_date, 47432 rows, index) |
| `listing_all_languages` | table | 19.09 ms | posts(ref type_status_date, 47053 rows, index) |
| `listing_all_languages` | postmeta | 19 ms | posts(ref type_status_date, 47558 rows, index) |
| `listing_all_languages` | onepost | 6.38 ms | posts(ref type_status_date, 14212 rows, index) |
| `listing_all_languages` | inline | 6.42 ms | posts(ref type_status_date, 15142 rows, index) |
| `listing_all_languages` | langmeta | 6.4 ms | posts(ref type_status_date, 15871 rows, index) |
| `listing_all_languages` | json | 6.42 ms | posts(ref type_status_date, 14156 rows, index) |
| `listing_all_languages` | jsonindex | 6.39 ms | posts(ref type_status_date, 13654 rows, index) |
| `listing_all_languages` | hybrid | 6.4 ms | posts(ref type_status_date, 14577 rows, index) |
| `listing_all_languages` | hybridindex | 6.39 ms | posts(ref type_status_date, 14455 rows, index) |
| `listing_all_languages` | qtrad | 6.48 ms | posts(ref type_status_date, 13766 rows, index) |
| `listing_all_languages` | object | 6.4 ms | posts(ref type_status_date, 15745 rows, index) |
| `listing_all_languages` | objectblocks | 6.4 ms | posts(ref type_status_date, 15813 rows, index) |
| `listing` | mono | 18.75 ms | posts(ref type_status_date, 47558 rows, index) |
| `listing` | lang | 4.05 ms | posts(ref type_status_locale_date, 22644 rows, index) |
| `listing` | taxonomy | 22.56 ms | term_relationships(ref term_taxonomy_id, 28474 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | table | 162.93 ms | posts(ref type_status_date, 47053 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing` | postmeta | 107.72 ms | postmeta(ref meta_key, 189280 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | onepost | 36.43 ms | posts(ref type_status_date, 14212 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | inline | 215.4 ms | posts(ref type_status_date, 15142 rows, where) |
| `listing` | langmeta | 31.98 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | json | 29.14 ms | posts(ref type_status_date, 14156 rows, where) |
| `listing` | jsonindex | 15.32 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | hybrid | 31.23 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | hybridindex | 15.24 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 35.87 ms | posts(ref type_status_date, 13766 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing` | object | 3.9 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `listing` | objectblocks | 3.91 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `listing_join` | object | 13.07 ms | tost_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_join` | objectblocks | 13.04 ms | tost_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | mono | 0.16 ms | posts(ref type_status_date, 47558 rows, index) |
| `listing_no_count` | lang | 0.15 ms | posts(ref type_status_locale_date, 22644 rows, index) |
| `listing_no_count` | taxonomy | 23.12 ms | term_relationships(ref term_taxonomy_id, 28474 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | table | 0.34 ms | posts(ref type_status_date, 47053 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_no_count` | postmeta | 105.69 ms | postmeta(ref meta_key, 189280 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | onepost | 35.35 ms | posts(ref type_status_date, 14212 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | inline | 0.34 ms | posts(ref type_status_date, 15142 rows, where) |
| `listing_no_count` | langmeta | 31.26 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | json | 0.16 ms | posts(ref type_status_date, 14156 rows, where) |
| `listing_no_count` | jsonindex | 0.28 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | hybrid | 31.66 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | hybridindex | 0.3 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 0.22 ms | posts(ref type_status_date, 13766 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_no_count` | object | 0.25 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `listing_no_count` | objectblocks | 0.27 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `listing_default` | mono | 19 ms | posts(ref type_status_date, 47558 rows, index) |
| `listing_default` | lang | 19.02 ms | posts(range type_status_locale_date, 43129 rows, filesort+where+index) |
| `listing_default` | taxonomy | 45.57 ms | term_relationships(ref term_taxonomy_id, 56016 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_default` | table | 158.08 ms | posts(ref type_status_date, 47053 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_default` | postmeta | 130.45 ms | postmeta(ref meta_key, 189280 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_default` | onepost | 27.91 ms | posts(ref type_status_date, 14212 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | inline | 31.49 ms | posts(ref type_status_date, 15142 rows, where) |
| `listing_default` | langmeta | 6.4 ms | posts(ref type_status_date, 15871 rows, index) |
| `listing_default` | json | 6.47 ms | posts(ref type_status_date, 14156 rows, index) |
| `listing_default` | jsonindex | 6.63 ms | posts(ref type_status_date, 13654 rows, index) |
| `listing_default` | hybrid | 6.45 ms | posts(ref type_status_date, 14577 rows, index) |
| `listing_default` | hybridindex | 6.39 ms | posts(ref type_status_date, 14455 rows, index) |
| `listing_default` | qtrad | 8.82 ms | posts(ref type_status_date, 13766 rows, index) > <subquery2>(eq_ref <auto_distinct_key>, 1 rows, where) > qtrad_missing(ref PRIMARY, 1 rows, index) |
| `listing_default` | object | 7.48 ms | tost_l(ref type_status_locale_date, 43128 rows, index) |
| `listing_default` | objectblocks | 7.43 ms | tost_l(ref type_status_locale_date, 43128 rows, index) |
| `listing_page_50` | mono | 19 ms | posts(ref type_status_date, 47558 rows, index) |
| `listing_page_50` | lang | 3.86 ms | posts(ref type_status_locale_date, 22644 rows, index) |
| `listing_page_50` | taxonomy | 22.05 ms | term_relationships(ref term_taxonomy_id, 28474 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | table | 159.35 ms | posts(ref type_status_date, 47053 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_page_50` | postmeta | 107.42 ms | postmeta(ref meta_key, 189280 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | onepost | 35.69 ms | posts(ref type_status_date, 14212 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | inline | 213.87 ms | posts(ref type_status_date, 15142 rows, where) |
| `listing_page_50` | langmeta | 31.2 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | json | 28.52 ms | posts(ref type_status_date, 14156 rows, where) |
| `listing_page_50` | jsonindex | 15.01 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | hybrid | 29.98 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | hybridindex | 14.33 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 35.78 ms | posts(ref type_status_date, 13766 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_page_50` | object | 3.88 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `listing_page_50` | objectblocks | 3.88 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `admin_list` | mono | 50.49 ms | posts(range type_status_date, 61977 rows, filesort+where+index) |
| `admin_list` | lang | 10.24 ms | posts(range type_status_locale_date, 24136 rows, filesort+where+index) |
| `admin_list` | taxonomy | 22.76 ms | term_relationships(ref term_taxonomy_id, 28474 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | table | 30.95 ms | bench_t(ref locale, 28400 rows, filesort+temporary) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | postmeta | 108.27 ms | postmeta(ref meta_key, 189280 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | onepost | 46.76 ms | posts(range type_status_date, 17099 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | inline | 238.49 ms | posts(ALL no key, 30284 rows, filesort+where) |
| `admin_list` | langmeta | 31.47 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | json | 25.63 ms | posts(ALL no key, 28312 rows, filesort+where) |
| `admin_list` | jsonindex | 20.62 ms | bench_l(range type_status_locale_date, 24226 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | hybrid | 30.32 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | hybridindex | 20.32 ms | bench_l(range type_status_locale_date, 24226 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 47.18 ms | posts(range type_status_date, 16653 rows, filesort+where+index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `admin_list` | object | 9.9 ms | tost_l(range type_status_locale_date, 24226 rows, filesort+where+index) |
| `admin_list` | objectblocks | 9.95 ms | tost_l(range type_status_locale_date, 24226 rows, filesort+where+index) |
| `category` | mono | 5.08 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | lang | 4.14 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | taxonomy | 5.39 ms | tt1(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | table | 9.94 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) |
| `category` | postmeta | 16.61 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category` | onepost | 3.06 ms | tt1(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | inline | 8.94 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | langmeta | 9.02 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_title(ref post_id, 8 rows, where) |
| `category` | json | 1.61 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | jsonindex | 2.6 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | hybrid | 7.3 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_title(ref post_id, 7 rows, where) |
| `category` | hybridindex | 2.55 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 3.09 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category` | object | 2.43 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | objectblocks | 2.51 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | mono | 14.23 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | lang | 6.26 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | taxonomy | 7.69 ms | tt1(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | table | 12.45 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | postmeta | 16.9 ms | term_relationships(ref term_taxonomy_id, 3513 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > mt1(ref post_id, 3 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | onepost | 9.11 ms | tt1(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | inline | 11.81 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 4 rows, where) |
| `category_meta` | langmeta | 9.82 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 8 rows, where) > bench_title(ref post_id, 8 rows, where) |
| `category_meta` | json | 3.62 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | jsonindex | 4.09 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | hybrid | 7.84 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 7 rows, where) > bench_title(ref post_id, 7 rows, where) |
| `category_meta` | hybridindex | 5.65 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | qtrad | 7.22 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category_meta` | object | 4.07 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | objectblocks | 4.48 ms | term_relationships(ref term_taxonomy_id, 1187 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `search` | mono | 254.85 ms | posts(ref type_status_date, 47558 rows, where) |
| `search` | lang | 41.15 ms | posts(ref type_status_locale_date, 22644 rows, where) |
| `search` | taxonomy | 335.92 ms | posts(ref type_status_date, 47432 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | table | 381.24 ms | posts(ref type_status_date, 47053 rows, where) > bench_t(eq_ref element, 1 rows, where+index) |
| `search` | postmeta | 478.2 ms | posts(ref type_status_date, 47558 rows, filesort+temporary+where) > postmeta(ref post_id, 3 rows, where) |
| `search` | onepost | 142.04 ms | posts(ref type_status_date, 14212 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | inline | 281.22 ms | posts(ref type_status_date, 15142 rows, where) |
| `search` | langmeta | 417.77 ms | posts(ref type_status_date, 15871 rows, where) > bench_title(ref post_id, 8 rows, where) > bench_content(ref post_id, 8 rows, where) |
| `search` | json | 71.89 ms | posts(ref type_status_date, 14156 rows, where) |
| `search` | jsonindex | 83.91 ms | posts(ALL no key, 27309 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | hybrid | 233.08 ms | posts(ref type_status_date, 14577 rows, where) > bench_title(ref post_id, 7 rows, where) |
| `search` | hybridindex | 162.36 ms | posts(ALL no key, 28911 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | qtrad | 133.74 ms | posts(ref type_status_date, 13766 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | mono | 18.36 ms | posts(ref type_status_date, 47558 rows, index) |
| `counts_by_language` | lang | 22.66 ms | posts(ref type_status_locale_date, 46939 rows, index) |
| `counts_by_language` | taxonomy | 143.61 ms | tt(ref taxonomy, 5 rows, temporary) > tr(ref term_taxonomy_id, 10 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | table | 188.24 ms | p(ref type_status_date, 47053 rows, temporary+index) > t(eq_ref element, 1 rows) |
| `counts_by_language` | postmeta | 358.15 ms | p(ref type_status_date, 47558 rows, temporary+index) > pm(ref post_id, 3 rows, where) |
| `counts_by_language` | onepost | 132.46 ms | tt(ref taxonomy, 5 rows, temporary) > tr(ref term_taxonomy_id, 3609 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | inline | 609.68 ms | posts(ref type_status_date, 15142 rows) |
| `counts_by_language` | langmeta | 229.44 ms | p(ref type_status_date, 15871 rows, temporary+index) > pm(ref post_id, 8 rows, where) |
| `counts_by_language` | json | 42.38 ms | posts(ref type_status_date, 14156 rows) |
| `counts_by_language` | jsonindex | 50.17 ms | post_locales(ref type_status_locale_date, 44349 rows, temporary+index) |
| `counts_by_language` | hybrid | 175.63 ms | p(ref type_status_date, 14577 rows, temporary+index) > pm(ref post_id, 7 rows, where) |
| `counts_by_language` | hybridindex | 49.84 ms | post_locales(ref type_status_locale_date, 50156 rows, temporary+index) |
| `counts_by_language` | qtrad | 35.91 ms | posts(ref type_status_date, 13766 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | object | 48.76 ms | post_locales(ref type_status_locale_date, 50192 rows, temporary+index) |
| `counts_by_language` | objectblocks | 49.43 ms | post_locales(ref type_status_locale_date, 50085 rows, temporary+index) |
| `single_by_slug` | onepost | 14.65 ms | postmeta(ref meta_key, 29862 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | inline | 13.65 ms | postmeta(ref meta_key, 29862 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | langmeta | 14.57 ms | postmeta(ref meta_key, 27540 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | json | 29.4 ms | posts(ref type_status_date, 14156 rows, where) |
| `single_by_slug` | jsonindex | 0.17 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | hybrid | 14.76 ms | postmeta(ref meta_key, 29862 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | hybridindex | 0.15 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | qtrad | 15.54 ms | postmeta(ref meta_key, 27734 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `load_long_posts` | lang | 0.19 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | taxonomy | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | table | 0.19 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | postmeta | 0.19 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | onepost | 0.18 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | inline | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | langmeta | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | json | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | jsonindex | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybrid | 0.18 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybridindex | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | qtrad | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | object | 0.19 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `load_long_posts` | objectblocks | 0.19 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | lang | 3.91 ms | posts(ref type_status_locale_date, 22644 rows, index) |
| `listing_with_switcher` | taxonomy | 22.09 ms | term_relationships(ref term_taxonomy_id, 28474 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | table | 163.49 ms | posts(ref type_status_date, 47053 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_with_switcher` | postmeta | 106.09 ms | postmeta(ref meta_key, 189280 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | onepost | 36.16 ms | posts(ref type_status_date, 14212 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | inline | 211.57 ms | posts(ref type_status_date, 15142 rows, where) |
| `listing_with_switcher` | langmeta | 31.83 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | json | 28.16 ms | posts(ref type_status_date, 14156 rows, where) |
| `listing_with_switcher` | jsonindex | 14.65 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | hybrid | 29.41 ms | bench_title(ref meta_key, 28802 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | hybridindex | 14.02 ms | bench_l(ref type_status_locale_date, 22752 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 35.79 ms | posts(ref type_status_date, 13766 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_with_switcher` | object | 3.91 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |
| `listing_with_switcher` | objectblocks | 3.88 ms | tost_l(ref type_status_locale_date, 22752 rows, index) |

### 500,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | mono | 90.76 ms | posts(ref type_status_date, 228717 rows, index) |
| `listing_all_languages` | lang | 88.71 ms | posts(ref type_status_date, 234757 rows, index) |
| `listing_all_languages` | taxonomy | 89.34 ms | posts(ref type_status_date, 229987 rows, index) |
| `listing_all_languages` | table | 90.19 ms | posts(ref type_status_date, 229352 rows, index) |
| `listing_all_languages` | postmeta | 89.82 ms | posts(ref type_status_date, 230622 rows, index) |
| `listing_all_languages` | onepost | 30.81 ms | posts(ref type_status_date, 69862 rows, index) |
| `listing_all_languages` | inline | 31.51 ms | posts(ref type_status_date, 66783 rows, index) |
| `listing_all_languages` | langmeta | 31.19 ms | posts(ref type_status_date, 79020 rows, index) |
| `listing_all_languages` | json | 31.32 ms | posts(ref type_status_date, 69677 rows, index) |
| `listing_all_languages` | jsonindex | 30.77 ms | posts(ref type_status_date, 71560 rows, index) |
| `listing_all_languages` | hybrid | 31.49 ms | posts(ref type_status_date, 69862 rows, index) |
| `listing_all_languages` | hybridindex | 31.15 ms | posts(ref type_status_date, 67432 rows, index) |
| `listing_all_languages` | qtrad | 31.06 ms | posts(ref type_status_date, 67246 rows, index) |
| `listing_all_languages` | object | 31.03 ms | posts(ref type_status_date, 79867 rows, index) |
| `listing_all_languages` | objectblocks | 30.92 ms | posts(ref type_status_date, 79047 rows, index) |
| `listing` | mono | 90.02 ms | posts(ref type_status_date, 228717 rows, index) |
| `listing` | lang | 18.66 ms | posts(ref type_status_locale_date, 108144 rows, index) |
| `listing` | taxonomy | 134.06 ms | term_relationships(ref term_taxonomy_id, 144988 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | table | 920.68 ms | posts(ref type_status_date, 229352 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing` | postmeta | 680.14 ms | postmeta(ref meta_key, 945252 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | onepost | 196.72 ms | posts(ref type_status_date, 69862 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | inline | 1070.56 ms | posts(ref type_status_date, 66783 rows, where) |
| `listing` | langmeta | 175.22 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | json | 161.72 ms | posts(ref type_status_date, 69677 rows, where) |
| `listing` | jsonindex | 75.21 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | hybrid | 188.63 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing` | hybridindex | 76.44 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 182.28 ms | posts(ref type_status_date, 67246 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing` | object | 18.17 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `listing` | objectblocks | 18.18 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `listing_join` | object | 64.72 ms | tost_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_join` | objectblocks | 67.24 ms | tost_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | mono | 0.14 ms | posts(ref type_status_date, 228717 rows, index) |
| `listing_no_count` | lang | 0.17 ms | posts(ref type_status_locale_date, 108144 rows, index) |
| `listing_no_count` | taxonomy | 130.9 ms | term_relationships(ref term_taxonomy_id, 144988 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | table | 0.31 ms | posts(ref type_status_date, 229352 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_no_count` | postmeta | 684.57 ms | postmeta(ref meta_key, 945252 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | onepost | 193.78 ms | posts(ref type_status_date, 69862 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | inline | 0.25 ms | posts(ref type_status_date, 66783 rows, where) |
| `listing_no_count` | langmeta | 170.27 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | json | 0.18 ms | posts(ref type_status_date, 69677 rows, where) |
| `listing_no_count` | jsonindex | 0.27 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | hybrid | 186.73 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_no_count` | hybridindex | 0.28 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 0.2 ms | posts(ref type_status_date, 67246 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_no_count` | object | 0.25 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `listing_no_count` | objectblocks | 0.25 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `listing_default` | mono | 89.38 ms | posts(ref type_status_date, 228717 rows, index) |
| `listing_default` | lang | 94.69 ms | posts(range type_status_locale_date, 214541 rows, filesort+where+index) |
| `listing_default` | taxonomy | 268.81 ms | term_relationships(ref term_taxonomy_id, 274080 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_default` | table | 892.75 ms | posts(ref type_status_date, 229352 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_default` | postmeta | 822.81 ms | postmeta(ref meta_key, 945252 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_default` | onepost | 158.15 ms | posts(ref type_status_date, 69862 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | inline | 172 ms | posts(ref type_status_date, 66783 rows, where) |
| `listing_default` | langmeta | 30.89 ms | posts(ref type_status_date, 79020 rows, index) |
| `listing_default` | json | 30.89 ms | posts(ref type_status_date, 69677 rows, index) |
| `listing_default` | jsonindex | 30.76 ms | posts(ref type_status_date, 71560 rows, index) |
| `listing_default` | hybrid | 31.38 ms | posts(ref type_status_date, 69862 rows, index) |
| `listing_default` | hybridindex | 31.14 ms | posts(ref type_status_date, 67432 rows, index) |
| `listing_default` | qtrad | 42.32 ms | posts(ref type_status_date, 67246 rows, index) > <subquery2>(eq_ref <auto_distinct_key>, 1 rows, where) > qtrad_missing(ref PRIMARY, 1 rows, index) |
| `listing_default` | object | 36.07 ms | tost_l(ref type_status_locale_date, 214540 rows, index) |
| `listing_default` | objectblocks | 36.11 ms | tost_l(ref type_status_locale_date, 205573 rows, index) |
| `listing_page_50` | mono | 89.38 ms | posts(ref type_status_date, 228717 rows, index) |
| `listing_page_50` | lang | 18.59 ms | posts(ref type_status_locale_date, 108144 rows, index) |
| `listing_page_50` | taxonomy | 136.2 ms | term_relationships(ref term_taxonomy_id, 144988 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | table | 898.94 ms | posts(ref type_status_date, 229352 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_page_50` | postmeta | 684.89 ms | postmeta(ref meta_key, 945252 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | onepost | 199.65 ms | posts(ref type_status_date, 69862 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | inline | 1072.03 ms | posts(ref type_status_date, 66783 rows, where) |
| `listing_page_50` | langmeta | 173.06 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | json | 156.89 ms | posts(ref type_status_date, 69677 rows, where) |
| `listing_page_50` | jsonindex | 71.09 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | hybrid | 186.87 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_page_50` | hybridindex | 73.47 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 182.16 ms | posts(ref type_status_date, 67246 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_page_50` | object | 18.2 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `listing_page_50` | objectblocks | 18.58 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `admin_list` | mono | 249.41 ms | posts(range type_status_date, 307219 rows, filesort+where+index) |
| `admin_list` | lang | 50.88 ms | posts(range type_status_locale_date, 119262 rows, filesort+where+index) |
| `admin_list` | taxonomy | 134.79 ms | term_relationships(ref term_taxonomy_id, 144988 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | table | 162.31 ms | bench_t(ref locale, 139278 rows, filesort+temporary) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | postmeta | 702.25 ms | postmeta(ref meta_key, 945252 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | onepost | 253.1 ms | posts(range type_status_date, 91697 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | inline | 1183.41 ms | posts(ALL no key, 133566 rows, filesort+where) |
| `admin_list` | langmeta | 177.27 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | json | 151.5 ms | posts(ALL no key, 139354 rows, filesort+where) |
| `admin_list` | jsonindex | 105.09 ms | bench_l(range type_status_locale_date, 126076 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | hybrid | 193.68 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `admin_list` | hybridindex | 108.63 ms | bench_l(range type_status_locale_date, 126076 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 241.92 ms | posts(range type_status_date, 89081 rows, filesort+where+index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `admin_list` | object | 49.93 ms | tost_l(range type_status_locale_date, 126076 rows, filesort+where+index) |
| `admin_list` | objectblocks | 51.09 ms | tost_l(range type_status_locale_date, 126076 rows, filesort+where+index) |
| `category` | mono | 24.13 ms | term_relationships(ref term_taxonomy_id, 33048 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | lang | 21.36 ms | term_relationships(ref term_taxonomy_id, 30654 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | taxonomy | 27.48 ms | tt1(ref term_taxonomy_id, 30654 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | table | 51.71 ms | term_relationships(ref term_taxonomy_id, 33048 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) |
| `category` | postmeta | 111.17 ms | term_relationships(ref term_taxonomy_id, 30654 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category` | onepost | 15.15 ms | tt1(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | inline | 44.88 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | langmeta | 49.32 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_title(ref post_id, 8 rows, where) |
| `category` | json | 7.31 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | jsonindex | 13.29 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | hybrid | 51.42 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_title(ref post_id, 7 rows, where) |
| `category` | hybridindex | 13.33 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 14.35 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category` | object | 12.67 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | objectblocks | 12.99 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | mono | 78.17 ms | term_relationships(ref term_taxonomy_id, 33048 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | lang | 32.51 ms | term_relationships(ref term_taxonomy_id, 30654 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | taxonomy | 38.44 ms | tt1(ref term_taxonomy_id, 30654 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | table | 68.66 ms | term_relationships(ref term_taxonomy_id, 33048 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_t(eq_ref element, 1 rows, where+index) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | postmeta | 105.6 ms | term_relationships(ref term_taxonomy_id, 30654 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > mt1(ref post_id, 3 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | onepost | 49.66 ms | tt1(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | inline | 64.6 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 5 rows, where) |
| `category_meta` | langmeta | 49.22 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 8 rows, where) > bench_title(ref post_id, 8 rows, where) |
| `category_meta` | json | 18.72 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | jsonindex | 22.19 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | hybrid | 44.12 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 7 rows, where) > bench_title(ref post_id, 7 rows, where) |
| `category_meta` | hybridindex | 33.04 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 7 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | qtrad | 36.19 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category_meta` | object | 22.02 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | objectblocks | 21.77 ms | term_relationships(ref term_taxonomy_id, 6008 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `search` | mono | 1221.31 ms | posts(ref type_status_date, 228717 rows, where) |
| `search` | lang | 225.45 ms | posts(ref type_status_locale_date, 108144 rows, where) |
| `search` | taxonomy | 1729.69 ms | posts(ref type_status_date, 229987 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | table | 2000.29 ms | posts(ref type_status_date, 229352 rows, where) > bench_t(eq_ref element, 1 rows, where+index) |
| `search` | postmeta | 2748.61 ms | posts(ref type_status_date, 230622 rows, filesort+temporary+where) > postmeta(ref post_id, 3 rows, where) |
| `search` | onepost | 713.99 ms | posts(ref type_status_date, 69862 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | inline | 1446.53 ms | posts(ref type_status_date, 66783 rows, where) |
| `search` | langmeta | 2085.25 ms | posts(ref type_status_date, 79020 rows, where) > bench_title(ref post_id, 8 rows, where) > bench_content(ref post_id, 8 rows, where) |
| `search` | json | 364.25 ms | posts(ref type_status_date, 69677 rows, where) |
| `search` | jsonindex | 422.22 ms | posts(ALL no key, 143121 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | hybrid | 1358.84 ms | posts(ref type_status_date, 69862 rows, where) > bench_title(ref post_id, 7 rows, where) |
| `search` | hybridindex | 837.14 ms | posts(ALL no key, 134865 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | qtrad | 683.88 ms | posts(ref type_status_date, 67246 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | mono | 89.21 ms | posts(ref type_status_date, 228717 rows, index) |
| `counts_by_language` | lang | 108.43 ms | posts(ref type_status_locale_date, 234757 rows, index) |
| `counts_by_language` | taxonomy | 815.25 ms | tt(ref taxonomy, 5 rows, temporary) > tr(ref term_taxonomy_id, 9 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | table | 1064.37 ms | p(ref type_status_date, 229352 rows, temporary+index) > t(eq_ref element, 1 rows) |
| `counts_by_language` | postmeta | 2265.51 ms | p(ref type_status_date, 230622 rows, temporary+index) > pm(ref post_id, 3 rows, where) |
| `counts_by_language` | onepost | 690.82 ms | tt(ref taxonomy, 5 rows, temporary) > tr(ref term_taxonomy_id, 17976 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | inline | 3322.29 ms | posts(ref type_status_date, 66783 rows) |
| `counts_by_language` | langmeta | 1179.05 ms | p(ref type_status_date, 79020 rows, temporary+index) > pm(ref post_id, 8 rows, where) |
| `counts_by_language` | json | 232.06 ms | posts(ref type_status_date, 69677 rows) |
| `counts_by_language` | jsonindex | 247.91 ms | post_locales(ref type_status_locale_date, 250338 rows, temporary+index) |
| `counts_by_language` | hybrid | 1029.1 ms | p(ref type_status_date, 69862 rows, temporary+index) > pm(ref post_id, 7 rows, where) |
| `counts_by_language` | hybridindex | 249.87 ms | post_locales(ref type_status_locale_date, 249796 rows, temporary+index) |
| `counts_by_language` | qtrad | 182.03 ms | posts(ref type_status_date, 67246 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | object | 248.52 ms | post_locales(ref type_status_locale_date, 235336 rows, temporary+index) |
| `counts_by_language` | objectblocks | 248.41 ms | post_locales(ref type_status_locale_date, 264015 rows, temporary+index) |
| `single_by_slug` | onepost | 77.86 ms | postmeta(ref meta_key, 135082 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | inline | 73.1 ms | postmeta(ref meta_key, 155448 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | langmeta | 73.95 ms | postmeta(ref meta_key, 139822 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | json | 157.33 ms | posts(ref type_status_date, 69677 rows, where) |
| `single_by_slug` | jsonindex | 0.17 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | hybrid | 77.34 ms | postmeta(ref meta_key, 139822 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | hybridindex | 0.15 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | qtrad | 81.58 ms | postmeta(ref meta_key, 140578 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `load_long_posts` | lang | 0.19 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | taxonomy | 0.2 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | table | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | postmeta | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | onepost | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | inline | 0.18 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | langmeta | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | json | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | jsonindex | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybrid | 0.18 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybridindex | 0.19 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | qtrad | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | object | 0.2 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `load_long_posts` | objectblocks | 0.19 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | lang | 18.58 ms | posts(ref type_status_locale_date, 108144 rows, index) |
| `listing_with_switcher` | taxonomy | 136.97 ms | term_relationships(ref term_taxonomy_id, 144988 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | table | 880.43 ms | posts(ref type_status_date, 229352 rows, index) > bench_t(eq_ref element, 1 rows, where+index) |
| `listing_with_switcher` | postmeta | 680.38 ms | postmeta(ref meta_key, 945252 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | onepost | 195.58 ms | posts(ref type_status_date, 69862 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | inline | 1068.75 ms | posts(ref type_status_date, 66783 rows, where) |
| `listing_with_switcher` | langmeta | 174.07 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | json | 155.45 ms | posts(ref type_status_date, 69677 rows, where) |
| `listing_with_switcher` | jsonindex | 71.92 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | hybrid | 185.81 ms | bench_title(ref meta_key, 144896 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `listing_with_switcher` | hybridindex | 73.6 ms | bench_l(ref type_status_locale_date, 114344 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 181.88 ms | posts(ref type_status_date, 67246 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_with_switcher` | object | 18.21 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |
| `listing_with_switcher` | objectblocks | 18.35 ms | tost_l(ref type_status_locale_date, 114344 rows, index) |

## All cases, posts of 10 blocks


### 100,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | One post: blocks | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 20.2 ms / 6q | 20.8 ms / 8q | 7.9 ms / 6q | 7.7 ms / 6q | 7.7 ms / 6q | 7.8 ms / 6q | 7.6 ms / 6q | 8.2 ms / 7q | 8.0 ms / 7q | 7.8 ms / 7q |
| `listing` | 20.2 ms / 6q | 6.4 ms / 8q | 38.6 ms / 8q | 36.5 ms / 6q | 18.2 ms / 6q | 126.1 ms / 6q | 16.8 ms / 6q | 37.9 ms / 7q | 5.7 ms / 8q | 5.9 ms / 8q |
| `listing_join` | – | – | – | – | – | – | – | – | 16.2 ms / 8q | 16.4 ms / 8q |
| `listing_no_count` | 1.3 ms / 5q | 2.5 ms / 7q | 37.2 ms / 7q | 1.4 ms / 5q | 1.5 ms / 5q | 1.5 ms / 5q | 1.5 ms / 5q | 2.1 ms / 6q | 1.9 ms / 7q | 2.0 ms / 7q |
| `listing_default` | 20.5 ms / 6q | 21.6 ms / 8q | 28.7 ms / 8q | 7.6 ms / 6q | 7.8 ms / 6q | 7.7 ms / 6q | 7.6 ms / 6q | 10.6 ms / 7q | 9.3 ms / 8q | 9.4 ms / 8q |
| `listing_page_50` | 20.4 ms / 6q | 6.6 ms / 8q | 37.3 ms / 8q | 35.6 ms / 6q | 18.5 ms / 6q | 121.8 ms / 6q | 16.4 ms / 6q | 37.9 ms / 7q | 5.7 ms / 8q | 6.0 ms / 8q |
| `admin_list` | 51.7 ms / 6q | 13.9 ms / 8q | 49.2 ms / 8q | 52.1 ms / 6q | 24.6 ms / 6q | 143.7 ms / 6q | 22.9 ms / 6q | 49.9 ms / 7q | 12.6 ms / 8q | 12.6 ms / 8q |
| `category` | 6.8 ms / 8q | 7.3 ms / 10q | 5.7 ms / 10q | 3.2 ms / 8q | 5.1 ms / 8q | 8.5 ms / 8q | 4.3 ms / 8q | 5.3 ms / 9q | 4.8 ms / 10q | 5.0 ms / 10q |
| `category_meta` | 13.5 ms / 8q | 9.1 ms / 10q | 11.9 ms / 10q | 5.2 ms / 8q | 7.1 ms / 8q | 9.3 ms / 8q | 7.5 ms / 8q | 8.9 ms / 9q | 6.2 ms / 10q | 6.5 ms / 10q |
| `search` | 306.8 ms / 6q | 53.5 ms / 8q | 175.3 ms / 8q | 91.4 ms / 6q | 104.6 ms / 6q | 261.8 ms / 6q | 194.6 ms / 6q | 157.5 ms / 7q | 155.8 ms / 7q | 255.9 ms / 7q |
| `counts_by_language` | 18.0 ms / 1q | 22.2 ms / 1q | 132.3 ms / 1q | 49.1 ms / 1q | 48.0 ms / 1q | 173.0 ms / 1q | 47.9 ms / 1q | 240.4 ms / 10q | 48.1 ms / 1q | 48.3 ms / 1q |
| `find_outdated` | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.2 ms / 1q |
| `translations_of_post` | – | 1.2 ms / 5q | 0.7 ms / 4q | 0.1 ms / 1q | 0.2 ms / 1q | 0.1 ms / 1q | 0.1 ms / 1q | 0.4 ms / 2q | 0.1 ms / 1q | 0.2 ms / 1q |
| `single_by_slug` | – | 0.9 ms / 4q | 14.8 ms / 5q | 36.6 ms / 5q | 0.9 ms / 5q | 14.5 ms / 5q | 0.9 ms / 5q | 16.3 ms / 6q | 1.1 ms / 6q | 1.2 ms / 6q |
| `load_long_posts` | – | 3.2 ms / 7q | 1.9 ms / 5q | 2.3 ms / 5q | 2.5 ms / 5q | 1.6 ms / 5q | 1.6 ms / 5q | 2.0 ms / 6q | 1.9 ms / 7q | 2.2 ms / 7q |
| `listing_with_switcher` | – | 6.8 ms / 8q | 37.9 ms / 8q | 35.8 ms / 6q | 17.8 ms / 6q | 121.0 ms / 6q | 16.2 ms / 6q | 38.7 ms / 7q | 5.9 ms / 9q | 6.1 ms / 9q |
| `render_page_full` | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.1 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 5.1 ms / 32q | 5.7 ms / 36q | 50.2 ms / 41q | 5.2 ms / 35q | 5.6 ms / 36q | 5.2 ms / 35q | 5.3 ms / 36q | 7.1 ms / 41q | 5.6 ms / 37q | 5.7 ms / 37q |
| `create_translation` | – | 8.1 ms / 44q | 52.8 ms / 49q | 5.6 ms / 29q | 6.2 ms / 30q | 6.2 ms / 33q | 6.4 ms / 34q | 10.1 ms / 39q | 6.7 ms / 37q | 7.8 ms / 37q |
| `create_translation_no_save` | – | – | – | 0.4 ms / 2q | 0.5 ms / 3q | – | – | – | 1.3 ms / 8q | 1.8 ms / 8q |
| `update_shared` | – | 15.9 ms / 78q | 7.3 ms / 37q | 5.7 ms / 29q | 5.9 ms / 29q | 5.3 ms / 28q | 5.4 ms / 28q | 8.8 ms / 33q | 7.7 ms / 44q | 6.0 ms / 32q |

### 100,000 posts, Redis (warm)

| Case | Monolingual | Lang (column) | One post: blocks | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 0.6 ms / 0q | 1.3 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q |
| `listing` | 0.6 ms / 0q | 1.5 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.1 ms / 0q | 1.2 ms / 0q |
| `listing_join` | – | – | – | – | – | – | – | – | 1.1 ms / 0q | 1.1 ms / 0q |
| `listing_no_count` | 0.6 ms / 0q | 1.5 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.1 ms / 0q | 1.2 ms / 0q |
| `listing_default` | 0.6 ms / 0q | 1.4 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.2 ms / 0q | 1.2 ms / 0q |
| `listing_page_50` | 0.6 ms / 0q | 1.6 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.2 ms / 0q |
| `admin_list` | 0.8 ms / 0q | 2.5 ms / 0q | 1.2 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q | 1.0 ms / 0q | 1.7 ms / 0q | 1.8 ms / 0q |
| `category` | 0.8 ms / 0q | 1.6 ms / 0q | 1.1 ms / 0q | 0.8 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 1.1 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q |
| `category_meta` | 0.8 ms / 0q | 1.7 ms / 0q | 1.1 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.1 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q |
| `search` | 0.7 ms / 0q | 1.6 ms / 0q | 1.0 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q |
| `counts_by_language` | 18.3 ms / 1q | 22.4 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `find_outdated` | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.3 ms / 1q |
| `translations_of_post` | – | 0.3 ms / 0q | 0.2 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.0 ms / 0q | 0.0 ms / 0q | 0.2 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `single_by_slug` | – | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q |
| `load_long_posts` | – | 1.8 ms / 0q | 1.1 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q |
| `listing_with_switcher` | – | 2.0 ms / 0q | 1.3 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.3 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q |
| `render_page_full` | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 2.0 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 7.9 ms / 31q | 9.3 ms / 35q | 55.0 ms / 40q | 8.4 ms / 34q | 8.8 ms / 35q | 8.4 ms / 34q | 8.5 ms / 35q | 11.1 ms / 40q | 9.5 ms / 36q | 9.6 ms / 36q |
| `create_translation` | – | 11.7 ms / 38q | 56.1 ms / 43q | 8.4 ms / 26q | 8.7 ms / 27q | 9.6 ms / 30q | 10.4 ms / 31q | 13.9 ms / 35q | 10.3 ms / 34q | 11.6 ms / 34q |
| `create_translation_no_save` | – | – | – | 0.3 ms / 1q | 0.5 ms / 2q | – | – | – | 1.9 ms / 7q | 2.6 ms / 7q |
| `update_shared` | – | 22.3 ms / 67q | 10.2 ms / 31q | 8.6 ms / 26q | 9.0 ms / 26q | 8.3 ms / 25q | 9.1 ms / 25q | 12.9 ms / 29q | 12.0 ms / 41q | 9.6 ms / 29q |

### 500,000 posts, no persistent object cache

| Case | Monolingual | Lang (column) | One post: blocks | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 92.8 ms / 6q | 90.7 ms / 8q | 33.0 ms / 6q | 32.5 ms / 6q | 32.6 ms / 6q | 33.1 ms / 6q | 32.5 ms / 6q | 32.9 ms / 7q | 33.3 ms / 7q | 32.4 ms / 7q |
| `listing` | 92.3 ms / 6q | 21.1 ms / 8q | 207.0 ms / 8q | 544.8 ms / 6q | 410.0 ms / 6q | 691.9 ms / 6q | 91.2 ms / 6q | 184.7 ms / 7q | 20.8 ms / 8q | 20.1 ms / 8q |
| `listing_join` | – | – | – | – | – | – | – | – | 85.8 ms / 8q | 83.4 ms / 8q |
| `listing_no_count` | 1.3 ms / 5q | 2.5 ms / 7q | 199.3 ms / 7q | 1.4 ms / 5q | 1.7 ms / 5q | 1.7 ms / 5q | 1.5 ms / 5q | 1.8 ms / 6q | 2.2 ms / 7q | 2.0 ms / 7q |
| `listing_default` | 92.5 ms / 6q | 98.0 ms / 8q | 139.6 ms / 8q | 32.4 ms / 6q | 32.3 ms / 6q | 32.4 ms / 6q | 32.3 ms / 6q | 44.2 ms / 7q | 39.1 ms / 8q | 38.1 ms / 8q |
| `listing_page_50` | 95.8 ms / 6q | 21.2 ms / 8q | 206.1 ms / 8q | 546.0 ms / 6q | 411.6 ms / 6q | 710.4 ms / 6q | 90.1 ms / 6q | 183.5 ms / 7q | 20.8 ms / 8q | 20.4 ms / 8q |
| `admin_list` | 263.5 ms / 6q | 55.2 ms / 8q | 262.2 ms / 8q | 675.1 ms / 6q | 463.2 ms / 6q | 845.6 ms / 6q | 119.8 ms / 6q | 243.5 ms / 7q | 54.5 ms / 8q | 53.0 ms / 8q |
| `category` | 27.6 ms / 8q | 23.9 ms / 10q | 19.6 ms / 10q | 10.5 ms / 8q | 20.0 ms / 8q | 41.0 ms / 8q | 15.4 ms / 8q | 19.4 ms / 9q | 16.9 ms / 10q | 18.6 ms / 10q |
| `category_meta` | 67.2 ms / 8q | 36.1 ms / 10q | 53.7 ms / 10q | 22.8 ms / 8q | 30.8 ms / 8q | 45.3 ms / 8q | 32.3 ms / 8q | 51.7 ms / 9q | 27.8 ms / 10q | 24.3 ms / 10q |
| `search` | 2,060.2 ms / 6q | 272.7 ms / 8q | 1,353.1 ms / 8q | 775.5 ms / 6q | 789.8 ms / 6q | 1,769.1 ms / 6q | 1,233.5 ms / 6q | 781.2 ms / 7q | 1,594.6 ms / 7q | 2,201.2 ms / 7q |
| `counts_by_language` | 90.3 ms / 1q | 109.4 ms / 1q | 801.7 ms / 1q | 300.6 ms / 1q | 249.8 ms / 1q | 976.9 ms / 1q | 251.6 ms / 1q | 1,218.5 ms / 10q | 248.8 ms / 1q | 249.1 ms / 1q |
| `find_outdated` | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.2 ms / 1q |
| `translations_of_post` | – | 1.2 ms / 5q | 0.8 ms / 4q | 0.1 ms / 1q | 0.1 ms / 1q | 0.1 ms / 1q | 0.1 ms / 1q | 0.3 ms / 2q | 0.1 ms / 1q | 0.1 ms / 1q |
| `single_by_slug` | – | 0.8 ms / 4q | 77.8 ms / 5q | 224.2 ms / 5q | 1.1 ms / 5q | 73.7 ms / 5q | 1.0 ms / 5q | 83.2 ms / 6q | 1.2 ms / 6q | 1.2 ms / 6q |
| `load_long_posts` | – | 2.8 ms / 7q | 1.9 ms / 5q | 2.6 ms / 5q | 2.4 ms / 5q | 1.6 ms / 5q | 1.6 ms / 5q | 2.0 ms / 6q | 1.9 ms / 7q | 2.2 ms / 7q |
| `listing_with_switcher` | – | 21.4 ms / 8q | 202.7 ms / 8q | 212.7 ms / 6q | 89.2 ms / 6q | 700.4 ms / 6q | 86.9 ms / 6q | 185.0 ms / 7q | 21.0 ms / 9q | 20.4 ms / 9q |
| `render_page_full` | 1.4 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q | 2.0 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.2 ms / 0q | 1.5 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 5.7 ms / 32q | 5.7 ms / 36q | 254.6 ms / 41q | 5.3 ms / 35q | 5.5 ms / 36q | 6.0 ms / 35q | 5.4 ms / 36q | 8.1 ms / 41q | 5.6 ms / 37q | 6.4 ms / 37q |
| `create_translation` | – | 8.4 ms / 44q | 249.4 ms / 49q | 5.7 ms / 29q | 5.4 ms / 30q | 6.6 ms / 33q | 6.4 ms / 34q | 10.6 ms / 39q | 6.6 ms / 37q | 7.4 ms / 37q |
| `create_translation_no_save` | – | – | – | 0.4 ms / 2q | 0.5 ms / 3q | – | – | – | 1.3 ms / 8q | 1.8 ms / 8q |
| `update_shared` | – | 17.1 ms / 78q | 7.0 ms / 37q | 5.8 ms / 29q | 5.6 ms / 29q | 5.4 ms / 28q | 5.7 ms / 28q | 9.5 ms / 33q | 7.7 ms / 44q | 6.0 ms / 32q |

### 500,000 posts, Redis (warm)

| Case | Monolingual | Lang (column) | One post: blocks | One post: JSON | One post: JSON + index | One post: meta + blocks | One post: meta + blocks + index | qTrad (one post) | One post: translation rows + index | One post: translation rows by block + index |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `listing_all_languages` | 0.6 ms / 0q | 1.3 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.6 ms / 0q | 0.6 ms / 0q |
| `listing` | 0.6 ms / 0q | 1.7 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.2 ms / 0q | 1.1 ms / 0q |
| `listing_join` | – | – | – | – | – | – | – | – | 1.1 ms / 0q | 1.2 ms / 0q |
| `listing_no_count` | 0.6 ms / 0q | 1.6 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.2 ms / 0q | 1.1 ms / 0q |
| `listing_default` | 0.7 ms / 0q | 1.6 ms / 0q | 0.9 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `listing_page_50` | 0.7 ms / 0q | 1.5 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.1 ms / 0q | 1.1 ms / 0q |
| `admin_list` | 0.9 ms / 0q | 2.4 ms / 0q | 1.2 ms / 0q | 1.0 ms / 0q | 1.0 ms / 0q | 1.0 ms / 0q | 1.0 ms / 0q | 1.0 ms / 0q | 2.0 ms / 0q | 1.8 ms / 0q |
| `category` | 0.8 ms / 0q | 1.7 ms / 0q | 1.2 ms / 0q | 0.9 ms / 0q | 0.8 ms / 0q | 1.0 ms / 0q | 0.9 ms / 0q | 1.1 ms / 0q | 1.7 ms / 0q | 1.4 ms / 0q |
| `category_meta` | 0.9 ms / 0q | 1.7 ms / 0q | 1.3 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 0.9 ms / 0q | 1.0 ms / 0q | 1.4 ms / 0q | 1.5 ms / 0q |
| `search` | 0.7 ms / 0q | 1.6 ms / 0q | 1.1 ms / 0q | 0.8 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 1.2 ms / 0q | 1.3 ms / 0q |
| `counts_by_language` | 90.4 ms / 1q | 108.7 ms / 1q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `find_outdated` | – | – | – | – | – | – | – | – | 0.2 ms / 1q | 0.2 ms / 1q |
| `translations_of_post` | – | 0.3 ms / 0q | 0.2 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q | 0.0 ms / 0q | 0.2 ms / 0q | 0.1 ms / 0q | 0.1 ms / 0q |
| `single_by_slug` | – | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.5 ms / 0q | 0.6 ms / 0q | 0.7 ms / 0q |
| `load_long_posts` | – | 1.8 ms / 0q | 1.1 ms / 0q | 1.6 ms / 0q | 1.6 ms / 0q | 1.3 ms / 0q | 1.1 ms / 0q | 1.5 ms / 0q | 1.2 ms / 0q | 1.5 ms / 0q |
| `listing_with_switcher` | – | 1.8 ms / 0q | 1.3 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 0.8 ms / 0q | 0.7 ms / 0q | 1.3 ms / 0q | 1.5 ms / 0q | 1.6 ms / 0q |
| `render_page_full` | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.9 ms / 0q | 2.0 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 2.0 ms / 0q |
| `render_page_partial` | 1.3 ms / 0q | 1.3 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.2 ms / 0q | 1.4 ms / 0q | 1.4 ms / 0q | 1.3 ms / 0q | 1.3 ms / 0q | 1.6 ms / 0q |
| `insert_post` | 8.1 ms / 31q | 9.1 ms / 35q | 249.1 ms / 39q | 9.1 ms / 34q | 8.4 ms / 35q | 8.4 ms / 34q | 9.3 ms / 35q | 10.5 ms / 40q | 8.9 ms / 36q | 9.6 ms / 36q |
| `create_translation` | – | 11.1 ms / 38q | 252.2 ms / 43q | 9.0 ms / 26q | 8.5 ms / 27q | 9.6 ms / 30q | 10.1 ms / 31q | 13.8 ms / 35q | 10.5 ms / 34q | 10.8 ms / 34q |
| `create_translation_no_save` | – | – | – | 0.3 ms / 1q | 0.5 ms / 2q | – | – | – | 1.9 ms / 7q | 2.3 ms / 7q |
| `update_shared` | – | 21.8 ms / 67q | 11.5 ms / 31q | 8.9 ms / 26q | 8.4 ms / 26q | 9.5 ms / 25q | 8.7 ms / 25q | 12.2 ms / 29q | 12.2 ms / 41q | 9.6 ms / 29q |

## Query plans, posts of 10 blocks (no persistent object cache)

### 100,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | mono | 18.78 ms | posts(ref type_status_date, 42861 rows, index) |
| `listing_all_languages` | lang | 18.43 ms | posts(ref type_status_date, 42861 rows, index) |
| `listing_all_languages` | onepost | 6.35 ms | posts(ref type_status_date, 9880 rows, index) |
| `listing_all_languages` | json | 6.25 ms | posts(ref type_status_date, 9745 rows, index) |
| `listing_all_languages` | jsonindex | 6.27 ms | posts(ref type_status_date, 9745 rows, index) |
| `listing_all_languages` | hybrid | 6.34 ms | posts(ref type_status_date, 8580 rows, index) |
| `listing_all_languages` | hybridindex | 6.21 ms | posts(ref type_status_date, 13001 rows, index) |
| `listing_all_languages` | qtrad | 6.34 ms | posts(ref type_status_date, 9885 rows, index) |
| `listing_all_languages` | object | 6.39 ms | posts(ref type_status_date, 14345 rows, index) |
| `listing_all_languages` | objectblocks | 6.26 ms | posts(ref type_status_date, 13950 rows, index) |
| `listing` | mono | 18.78 ms | posts(ref type_status_date, 42861 rows, index) |
| `listing` | lang | 3.89 ms | posts(ref type_status_locale_date, 22662 rows, index) |
| `listing` | onepost | 36.51 ms | posts(ref type_status_date, 9880 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | json | 34.74 ms | posts(ref type_status_date, 9745 rows, where) |
| `listing` | jsonindex | 16.81 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | hybrid | 124.37 ms | posts(ref type_status_date, 8580 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing` | hybridindex | 15.26 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 35.94 ms | posts(ref type_status_date, 9885 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing` | object | 3.82 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `listing` | objectblocks | 3.88 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `listing_join` | object | 14.24 ms | tost_l(ref type_status_locale_date, 24260 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_join` | objectblocks | 14.34 ms | tost_l(ref type_status_locale_date, 24260 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | mono | 0.14 ms | posts(ref type_status_date, 42861 rows, index) |
| `listing_no_count` | lang | 0.15 ms | posts(ref type_status_locale_date, 22662 rows, index) |
| `listing_no_count` | onepost | 35.23 ms | posts(ref type_status_date, 9880 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | json | 0.16 ms | posts(ref type_status_date, 9745 rows, where) |
| `listing_no_count` | jsonindex | 0.27 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | hybrid | 0.24 ms | posts(ref type_status_date, 8580 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing_no_count` | hybridindex | 0.27 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 0.22 ms | posts(ref type_status_date, 9885 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_no_count` | object | 0.25 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `listing_no_count` | objectblocks | 0.25 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `listing_default` | mono | 19.09 ms | posts(ref type_status_date, 42861 rows, index) |
| `listing_default` | lang | 19 ms | posts(range type_status_locale_date, 42862 rows, filesort+where+index) |
| `listing_default` | onepost | 26.6 ms | posts(ref type_status_date, 9880 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | json | 6.22 ms | posts(ref type_status_date, 9745 rows, index) |
| `listing_default` | jsonindex | 6.36 ms | posts(ref type_status_date, 9745 rows, index) |
| `listing_default` | hybrid | 6.3 ms | posts(ref type_status_date, 8580 rows, index) |
| `listing_default` | hybridindex | 6.18 ms | posts(ref type_status_date, 13001 rows, index) |
| `listing_default` | qtrad | 8.65 ms | posts(ref type_status_date, 9885 rows, index) > <subquery2>(eq_ref <auto_distinct_key>, 1 rows, where) > qtrad_missing(ref PRIMARY, 1 rows, index) |
| `listing_default` | object | 7.48 ms | tost_l(ref type_status_locale_date, 38633 rows, index) |
| `listing_default` | objectblocks | 7.44 ms | tost_l(ref type_status_locale_date, 42072 rows, index) |
| `listing_page_50` | mono | 18.92 ms | posts(ref type_status_date, 42861 rows, index) |
| `listing_page_50` | lang | 3.91 ms | posts(ref type_status_locale_date, 22662 rows, index) |
| `listing_page_50` | onepost | 35.24 ms | posts(ref type_status_date, 9880 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | json | 34.21 ms | posts(ref type_status_date, 9745 rows, where) |
| `listing_page_50` | jsonindex | 16.96 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | hybrid | 120.16 ms | posts(ref type_status_date, 8580 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing_page_50` | hybridindex | 14.89 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 35.94 ms | posts(ref type_status_date, 9885 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_page_50` | object | 3.83 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `listing_page_50` | objectblocks | 3.87 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `admin_list` | mono | 49.9 ms | posts(range type_status_date, 57394 rows, filesort+where+index) |
| `admin_list` | lang | 10.3 ms | posts(range type_status_locale_date, 24079 rows, filesort+where+index) |
| `admin_list` | onepost | 46.33 ms | posts(range type_status_date, 12719 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | json | 50.16 ms | posts(range type_status_date, 12584 rows, filesort+where+index) |
| `admin_list` | jsonindex | 22.69 ms | bench_l(range type_status_locale_date, 23949 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | hybrid | 141.67 ms | posts(range type_status_date, 11419 rows, filesort+where+index) > bench_title(ref post_id, 6 rows, where) |
| `admin_list` | hybridindex | 20.95 ms | bench_l(range type_status_locale_date, 23949 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 47.29 ms | posts(range type_status_date, 12724 rows, filesort+where+index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `admin_list` | object | 10.07 ms | tost_l(range type_status_locale_date, 25703 rows, filesort+where+index) |
| `admin_list` | objectblocks | 9.98 ms | tost_l(range type_status_locale_date, 25703 rows, filesort+where+index) |
| `category` | mono | 5.03 ms | term_relationships(ref term_taxonomy_id, 3571 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | lang | 4.28 ms | term_relationships(ref term_taxonomy_id, 3571 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | onepost | 3.39 ms | tt1(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | json | 1.56 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | jsonindex | 3.35 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, index) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `category` | hybrid | 6.79 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_title(ref post_id, 6 rows, where) |
| `category` | hybridindex | 2.54 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 3.04 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category` | object | 2.56 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | objectblocks | 2.57 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | mono | 11.76 ms | term_relationships(ref term_taxonomy_id, 3571 rows, filesort+temporary+where+index) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category_meta` | lang | 6.15 ms | term_relationships(ref term_taxonomy_id, 3571 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | onepost | 9.59 ms | tt1(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | json | 3.48 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | jsonindex | 5.35 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | hybrid | 7.53 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > bench_title(ref post_id, 6 rows, where) |
| `category_meta` | hybridindex | 5.58 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | qtrad | 6.76 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 5 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category_meta` | object | 4.05 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | objectblocks | 4.2 ms | term_relationships(ref term_taxonomy_id, 1206 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `search` | mono | 305.28 ms | posts(ref type_status_date, 42861 rows, where) |
| `search` | lang | 50.76 ms | posts(ref type_status_locale_date, 22662 rows, where) |
| `search` | onepost | 173.03 ms | posts(ref type_status_date, 9880 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | json | 89.73 ms | posts(ref type_status_date, 9745 rows, where) |
| `search` | jsonindex | 103.07 ms | posts(ALL no key, 19491 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | hybrid | 260.13 ms | posts(ref type_status_date, 8580 rows, where) > bench_title(ref post_id, 6 rows, where) |
| `search` | hybridindex | 192.98 ms | posts(ALL no key, 26002 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | qtrad | 155.28 ms | posts(ref type_status_date, 9885 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | mono | 17.99 ms | posts(ref type_status_date, 42861 rows, index) |
| `counts_by_language` | lang | 22.13 ms | posts(ref type_status_locale_date, 42861 rows, index) |
| `counts_by_language` | onepost | 132.24 ms | tt(ref taxonomy, 5 rows, temporary) > tr(ref term_taxonomy_id, 3643 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | json | 49.08 ms | posts(ref type_status_date, 9745 rows) |
| `counts_by_language` | jsonindex | 47.91 ms | post_locales(ref type_status_locale_date, 48851 rows, temporary+index) |
| `counts_by_language` | hybrid | 172.94 ms | p(ref type_status_date, 8580 rows, temporary+index) > pm(ref post_id, 6 rows, where) |
| `counts_by_language` | hybridindex | 47.88 ms | post_locales(ref type_status_locale_date, 47477 rows, temporary+index) |
| `counts_by_language` | qtrad | 36 ms | posts(ref type_status_date, 9885 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | object | 48.09 ms | post_locales(ref type_status_locale_date, 38633 rows, temporary+index) |
| `counts_by_language` | objectblocks | 48.22 ms | post_locales(ref type_status_locale_date, 47548 rows, temporary+index) |
| `single_by_slug` | onepost | 13.84 ms | postmeta(ref meta_key, 27864 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | json | 35.6 ms | posts(ref type_status_date, 9745 rows, where) |
| `single_by_slug` | jsonindex | 0.15 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | hybrid | 13.62 ms | postmeta(ref meta_key, 28980 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | hybridindex | 0.15 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | qtrad | 15.09 ms | postmeta(ref meta_key, 29532 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `load_long_posts` | lang | 0.21 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | onepost | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | json | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | jsonindex | 0.18 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybrid | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybridindex | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | qtrad | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | object | 0.19 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `load_long_posts` | objectblocks | 0.2 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | lang | 3.93 ms | posts(ref type_status_locale_date, 22662 rows, index) |
| `listing_with_switcher` | onepost | 35.59 ms | posts(ref type_status_date, 9880 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | json | 34.29 ms | posts(ref type_status_date, 9745 rows, where) |
| `listing_with_switcher` | jsonindex | 16.39 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | hybrid | 119.48 ms | posts(ref type_status_date, 8580 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing_with_switcher` | hybridindex | 14.68 ms | bench_l(ref type_status_locale_date, 22506 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 36.11 ms | posts(ref type_status_date, 9885 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_with_switcher` | object | 3.78 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |
| `listing_with_switcher` | objectblocks | 3.89 ms | tost_l(ref type_status_locale_date, 24260 rows, index) |

### 500,000 posts

| Case | Model | Main query | Plan |
|---|---|---:|---|
| `listing_all_languages` | mono | 91.26 ms | posts(ref type_status_date, 214314 rows, index) |
| `listing_all_languages` | lang | 88.18 ms | posts(ref type_status_date, 214314 rows, index) |
| `listing_all_languages` | onepost | 31.21 ms | posts(ref type_status_date, 56541 rows, index) |
| `listing_all_languages` | json | 31.07 ms | posts(ref type_status_date, 48018 rows, index) |
| `listing_all_languages` | jsonindex | 31.06 ms | posts(ref type_status_date, 44995 rows, index) |
| `listing_all_languages` | hybrid | 31.5 ms | posts(ref type_status_date, 58883 rows, index) |
| `listing_all_languages` | hybridindex | 30.99 ms | posts(ref type_status_date, 60432 rows, index) |
| `listing_all_languages` | qtrad | 30.99 ms | posts(ref type_status_date, 40563 rows, index) |
| `listing_all_languages` | object | 31.69 ms | posts(ref type_status_date, 69174 rows, index) |
| `listing_all_languages` | objectblocks | 30.76 ms | posts(ref type_status_date, 67484 rows, index) |
| `listing` | mono | 90.86 ms | posts(ref type_status_date, 214314 rows, index) |
| `listing` | lang | 18.47 ms | posts(ref type_status_locale_date, 112656 rows, index) |
| `listing` | onepost | 204.76 ms | posts(ref type_status_date, 56541 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing` | json | 542.75 ms | posts(ref type_status_date, 48018 rows, where) |
| `listing` | jsonindex | 407.82 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | hybrid | 690.08 ms | posts(ref type_status_date, 58883 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing` | hybridindex | 89.38 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing` | qtrad | 182.66 ms | posts(ref type_status_date, 40563 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing` | object | 18.73 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `listing` | objectblocks | 18.2 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `listing_join` | object | 83.52 ms | tost_l(ref type_status_locale_date, 125978 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_join` | objectblocks | 81.04 ms | tost_l(ref type_status_locale_date, 125978 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | mono | 0.14 ms | posts(ref type_status_date, 214314 rows, index) |
| `listing_no_count` | lang | 0.15 ms | posts(ref type_status_locale_date, 112656 rows, index) |
| `listing_no_count` | onepost | 197.3 ms | posts(ref type_status_date, 56541 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | json | 0.17 ms | posts(ref type_status_date, 48018 rows, where) |
| `listing_no_count` | jsonindex | 0.3 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | hybrid | 0.3 ms | posts(ref type_status_date, 58883 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing_no_count` | hybridindex | 0.28 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_no_count` | qtrad | 0.2 ms | posts(ref type_status_date, 40563 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_no_count` | object | 0.28 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `listing_no_count` | objectblocks | 0.26 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `listing_default` | mono | 91.07 ms | posts(ref type_status_date, 214314 rows, index) |
| `listing_default` | lang | 95.29 ms | posts(range type_status_locale_date, 207733 rows, filesort+where+index) |
| `listing_default` | onepost | 137.45 ms | posts(ref type_status_date, 56541 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_default` | json | 30.87 ms | posts(ref type_status_date, 48018 rows, index) |
| `listing_default` | jsonindex | 30.77 ms | posts(ref type_status_date, 44995 rows, index) |
| `listing_default` | hybrid | 30.83 ms | posts(ref type_status_date, 58883 rows, index) |
| `listing_default` | hybridindex | 30.91 ms | posts(ref type_status_date, 60432 rows, index) |
| `listing_default` | qtrad | 42.37 ms | posts(ref type_status_date, 40563 rows, index) > <subquery2>(eq_ref <auto_distinct_key>, 1 rows, where) > qtrad_missing(ref PRIMARY, 1 rows, index) |
| `listing_default` | object | 37.17 ms | tost_l(ref type_status_locale_date, 232518 rows, index) |
| `listing_default` | objectblocks | 36.2 ms | tost_l(ref type_status_locale_date, 232518 rows, index) |
| `listing_page_50` | mono | 94.31 ms | posts(ref type_status_date, 214314 rows, index) |
| `listing_page_50` | lang | 18.44 ms | posts(ref type_status_locale_date, 112656 rows, index) |
| `listing_page_50` | onepost | 203.95 ms | posts(ref type_status_date, 56541 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | json | 543.93 ms | posts(ref type_status_date, 48018 rows, where) |
| `listing_page_50` | jsonindex | 409.36 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | hybrid | 708.5 ms | posts(ref type_status_date, 58883 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing_page_50` | hybridindex | 88.38 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_page_50` | qtrad | 181.31 ms | posts(ref type_status_date, 40563 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_page_50` | object | 18.75 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `listing_page_50` | objectblocks | 18.39 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `admin_list` | mono | 261.57 ms | posts(range type_status_date, 293742 rows, filesort+where+index) |
| `admin_list` | lang | 51.6 ms | posts(range type_status_locale_date, 124530 rows, filesort+where+index) |
| `admin_list` | onepost | 259.28 ms | posts(range type_status_date, 80810 rows, filesort+temporary+where+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | json | 672.73 ms | posts(range type_status_author, 71141 rows, filesort+where+index) |
| `admin_list` | jsonindex | 460.59 ms | bench_l(range type_status_locale_date, 125841 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | hybrid | 843.08 ms | posts(range type_status_date, 83152 rows, filesort+where+index) > bench_title(ref post_id, 6 rows, where) |
| `admin_list` | hybridindex | 117.64 ms | bench_l(range type_status_locale_date, 125841 rows, filesort+where+index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `admin_list` | qtrad | 240.86 ms | posts(range type_status_date, 64832 rows, filesort+where+index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `admin_list` | object | 51.89 ms | tost_l(range type_status_locale_date, 137771 rows, filesort+where+index) |
| `admin_list` | objectblocks | 50.39 ms | tost_l(range type_status_locale_date, 137771 rows, filesort+where+index) |
| `category` | mono | 25.92 ms | term_relationships(ref term_taxonomy_id, 34016 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | lang | 20.96 ms | term_relationships(ref term_taxonomy_id, 34016 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | onepost | 17.23 ms | tt1(ref term_taxonomy_id, 6120 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category` | json | 8.7 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category` | jsonindex | 18.22 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, index) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `category` | hybrid | 39.14 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > bench_title(ref post_id, 6 rows, where) |
| `category` | hybridindex | 13.55 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | qtrad | 17.18 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category` | object | 14.66 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category` | objectblocks | 16.16 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | mono | 65.44 ms | term_relationships(ref term_taxonomy_id, 34016 rows, filesort+temporary+where+index) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `category_meta` | lang | 33.11 ms | term_relationships(ref term_taxonomy_id, 34016 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | onepost | 51.32 ms | tt1(ref term_taxonomy_id, 6120 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | json | 20.93 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 3 rows, where) |
| `category_meta` | jsonindex | 29.01 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) |
| `category_meta` | hybrid | 43.32 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > bench_title(ref post_id, 6 rows, where) |
| `category_meta` | hybridindex | 30.52 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > bench_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | qtrad | 49.31 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > posts(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 6 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `category_meta` | object | 25.31 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `category_meta` | objectblocks | 22.01 ms | term_relationships(ref term_taxonomy_id, 11014 rows, filesort+temporary+where+index) > tost_l(eq_ref PRIMARY, 1 rows, where) > postmeta(ref post_id, 2 rows, where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `search` | mono | 2058.31 ms | posts(ref type_status_date, 214314 rows, where) |
| `search` | lang | 269.79 ms | posts(ref type_status_locale_date, 112656 rows, where) |
| `search` | onepost | 1350.55 ms | posts(ref type_status_date, 56541 rows, filesort+temporary+where) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `search` | json | 773.49 ms | posts(ref type_status_date, 48018 rows, where) |
| `search` | jsonindex | 787.87 ms | posts(ALL no key, 89991 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | hybrid | 1767.21 ms | posts(ref type_status_date, 58883 rows, where) > bench_title(ref post_id, 6 rows, where) |
| `search` | hybridindex | 1231.45 ms | posts(ALL no key, 120865 rows, filesort+temporary+where) > bench_l(eq_ref PRIMARY, 1 rows, where) |
| `search` | qtrad | 778.64 ms | posts(ref type_status_date, 40563 rows, where) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | mono | 90.28 ms | posts(ref type_status_date, 214314 rows, index) |
| `counts_by_language` | lang | 109.33 ms | posts(ref type_status_locale_date, 214314 rows, index) |
| `counts_by_language` | onepost | 801.64 ms | tt(ref taxonomy, 5 rows, temporary) > tr(ref term_taxonomy_id, 23104 rows, index) > p(eq_ref PRIMARY, 1 rows, where) |
| `counts_by_language` | json | 300.46 ms | posts(ref type_status_date, 48018 rows) |
| `counts_by_language` | jsonindex | 249.7 ms | post_locales(ref type_status_locale_date, 265386 rows, temporary+index) |
| `counts_by_language` | hybrid | 976.83 ms | p(ref type_status_date, 58883 rows, temporary+index) > pm(ref post_id, 6 rows, where) |
| `counts_by_language` | hybridindex | 251.51 ms | post_locales(ref type_status_locale_date, 207136 rows, temporary+index) |
| `counts_by_language` | qtrad | 181.59 ms | posts(ref type_status_date, 40563 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `counts_by_language` | object | 248.7 ms | post_locales(ref type_status_locale_date, 265239 rows, temporary+index) |
| `counts_by_language` | objectblocks | 249.05 ms | post_locales(ref type_status_locale_date, 251100 rows, temporary+index) |
| `single_by_slug` | onepost | 76.58 ms | postmeta(ref meta_key, 142392 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | json | 222.88 ms | posts(ref type_status_date, 48018 rows, where) |
| `single_by_slug` | jsonindex | 0.17 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | hybrid | 72.58 ms | postmeta(ref meta_key, 142562 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `single_by_slug` | hybridindex | 0.15 ms | bench_l(ref slug_locale, 1 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `single_by_slug` | qtrad | 82.06 ms | postmeta(ref meta_key, 144038 rows, filesort+temporary+where) > posts(eq_ref PRIMARY, 1 rows, where) |
| `load_long_posts` | lang | 0.19 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | onepost | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | json | 0.2 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | jsonindex | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybrid | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | hybridindex | 0.18 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | qtrad | 0.17 ms | posts(range PRIMARY, 10 rows, filesort+where) |
| `load_long_posts` | object | 0.19 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `load_long_posts` | objectblocks | 0.19 ms | tost_l(range PRIMARY, 10 rows, filesort+where) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | lang | 18.42 ms | posts(ref type_status_locale_date, 112656 rows, index) |
| `listing_with_switcher` | onepost | 200.36 ms | posts(ref type_status_date, 56541 rows, filesort+temporary+index) > term_relationships(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | json | 210.84 ms | posts(ref type_status_date, 48018 rows, where) |
| `listing_with_switcher` | jsonindex | 87.78 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | hybrid | 698.45 ms | posts(ref type_status_date, 58883 rows, index) > bench_title(ref post_id, 6 rows, where) |
| `listing_with_switcher` | hybridindex | 85.34 ms | bench_l(ref type_status_locale_date, 114048 rows, index) > posts(eq_ref PRIMARY, 1 rows, index) |
| `listing_with_switcher` | qtrad | 182.43 ms | posts(ref type_status_date, 40563 rows, index) > qtrad_missing(eq_ref PRIMARY, 1 rows, where+index) |
| `listing_with_switcher` | object | 18.66 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
| `listing_with_switcher` | objectblocks | 18.22 ms | tost_l(ref type_status_locale_date, 125978 rows, index) |
