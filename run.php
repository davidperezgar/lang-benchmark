<?php
/**
 * Runs the read and write cases against the current benchmark database.
 *
 * Usage (see run.sh):
 *   BENCH_DB=bench_100k_lang BENCH_MODEL=lang BENCH_CACHE=none BENCH_OUT=results.jsonl \
 *     wp eval-file run.php
 *
 * BENCH_MODEL: mono | lang | taxonomy | table | postmeta | onepost | inline | langmeta | json |
 *              jsonindex | hybrid | hybridindex | qtrad | object | objectblocks (see generate.php).
 *              Lang must be active for `lang` only, qTrad for `qtrad` only, and
 *              Translation Object Storage Tables (plugin/) for `object` and `objectblocks` only.
 * BENCH_CACHE: none  -> no persistent object cache; the object cache is
 *                       flushed before every run (a cold request).
 *              redis -> Redis drop-in installed; the cache is primed once and
 *                       every run starts with an empty runtime cache, so reads
 *                       come from Redis (a later request on a warm site).
 *
 * Every line written to BENCH_OUT is one measurement, as JSON.
 *
 * @package Lang
 */

// phpcs:disable -- Benchmark script, not loaded by the plugin.

// eval-file may run this inside a function; the functions below read these two.
global $wpdb, $languages, $default;

$model = getenv( 'BENCH_MODEL' );
$cache = getenv( 'BENCH_CACHE' ) ?: 'none';
$runs  = (int) ( getenv( 'BENCH_RUNS' ) ?: 15 );

if ( 'redis' === $cache && ! wp_using_ext_object_cache() ) {
	WP_CLI::error( 'BENCH_CACHE=redis but no persistent object cache is active.' );
}
if ( ( 'lang' === $model ) !== function_exists( 'lang_get_languages' ) ) {
	WP_CLI::error( 'Lang must be active for the lang model only.' );
}
if ( ( 'qtrad' === $model ) !== function_exists( 'qtrad_current_language' ) ) {
	WP_CLI::error( 'qTrad must be active for the qtrad model only.' );
}
if ( bench_is_object() !== function_exists( 'tost_register_translations' ) ) {
	WP_CLI::error( 'Translation Object Storage Tables must be active for the object models only.' );
}
if ( 'qtrad' === $model && function_exists( 'qtrad_language_index_ready' ) && ! qtrad_language_index_ready() ) {
	// Since 1.14.5 the plugin indexes missing translations in a WP-Cron event,
	// which does not run here. Built once per database, before anything is measured.
	$start = microtime( true );
	for ( $i = 0; $i < 100 && ! qtrad_language_index_ready(); $i++ ) {
		do_action( 'qtrad_build_language_index' );
	}
	if ( ! qtrad_language_index_ready() ) {
		WP_CLI::error( 'The qTrad index of missing translations could not be built.' );
	}
	$wpdb->query( 'ANALYZE TABLE ' . qtrad_language_index_table() );
	WP_CLI::log( sprintf( 'qTrad index built in %.1f s', microtime( true ) - $start ) );
}

$languages = array_merge( array( 'en_US' ), (array) get_option( 'lang_languages', array() ) );
$default   = $languages[0];
$locale    = $languages[1]; // A non-default language.
$last      = $languages[ count( $languages ) - 1 ];
// Language versions, not rows: the one-post models have fewer rows in wp_posts.
$n_posts   = (int) get_option( 'bench_posts' );

// ---------------------------------------------------------------------------
// Taxonomy and custom-table models. Each is written the way a careful plugin
// would: batch loading in loops, object cache where it is cheap to add.
// ---------------------------------------------------------------------------

/**
 * The models of the Translation Object Storage Tables plugin, which is called as any
 * plugin or theme would call it.
 */
function bench_is_object() {
	return in_array( getenv( 'BENCH_MODEL' ), array( 'object', 'objectblocks' ), true );
}

/**
 * Models with the languages of the content as variants inside its blocks.
 */
function bench_has_variants() {
	return in_array( getenv( 'BENCH_MODEL' ), array( 'onepost', 'hybrid', 'hybridindex' ), true );
}

$model_taxonomies = array(
	'taxonomy' => array( 'wp_language', 'wp_translation_group' ),
	'postmeta' => array( 'wp_translation_group' ),
	'onepost'  => array( 'wp_language' ),
);
if ( isset( $model_taxonomies[ $model ] ) ) {
	foreach ( $model_taxonomies[ $model ] as $taxonomy ) {
		register_taxonomy(
			$taxonomy,
			array( 'post', 'page' ),
			array(
				'public'       => false,
				'rewrite'      => false,
				'query_var'    => false,
				'hierarchical' => false,
			)
		);
	}
}

if ( bench_has_variants() ) {
	// Renders the variant of the current language, or the source variant when
	// there is no translation. The other variants are parsed, not rendered.
	add_filter(
		'pre_render_block',
		static function ( $pre, $block ) {
			if ( 'bench/variants' !== $block['blockName'] ) {
				return $pre;
			}
			$source = null;
			foreach ( $block['innerBlocks'] as $variant ) {
				if ( $variant['attrs']['lang'] === $GLOBALS['bench_current_locale'] ) {
					return render_block( $variant );
				}
				if ( $variant['attrs']['lang'] === $block['attrs']['source'] ) {
					$source = $variant;
				}
			}
			return $source ? render_block( $source ) : '';
		},
		10,
		2
	);
}
$GLOBALS['bench_current_locale'] = $locale;

if ( bench_is_object() ) {
	// The language of the request: blocks are rendered in it.
	tost_switch_language( $locale );
}
if ( 'objectblocks' === $model ) {
	// Every post is translated block by block, not as one content field.
	add_filter( 'tost_content_mode', static fn() => 'blocks' );
	// The translated blocks of the page that the render cases build.
	add_filter( 'tost_block_translations', static fn( $values ) => $values + ( $GLOBALS['bench_block_values'] ?? array() ) );
}

if ( 'table' === $model ) {
	add_filter(
		'posts_join',
		static function ( $join, $query ) use ( $wpdb ) {
			if ( $query->get( 'bench_locale' ) ) {
				$join .= " INNER JOIN {$wpdb->prefix}translations bench_t ON bench_t.element_id = {$wpdb->posts}.ID AND bench_t.element_type = CONCAT('post_', {$wpdb->posts}.post_type)";
			}
			return $join;
		},
		10,
		2
	);
	add_filter(
		'posts_where',
		static function ( $where, $query ) use ( $wpdb ) {
			if ( $query->get( 'bench_locale' ) ) {
				$where .= $wpdb->prepare( ' AND bench_t.locale = %s', $query->get( 'bench_locale' ) );
			}
			return $where;
		},
		10,
		2
	);
}

if ( in_array( $model, array( 'inline', 'langmeta', 'json', 'jsonindex', 'hybrid', 'hybridindex' ), true ) ) {
	add_filter( 'posts_clauses', 'bench_single_post_clauses', 10, 2 );
	add_filter( 'posts_search', 'bench_single_post_search', 10, 2 );
}

/**
 * JSON path of a locale. Quoted, so locales with a hyphen work too.
 */
function bench_json_path( $locale ) {
	return '$."' . esc_sql( $locale ) . '"';
}

/**
 * Models with every language in one post: filters by language
 * (`bench_locale`) and resolves a translated slug (`bench_slug`).
 *
 * Except in `inline`, the source language is in the core fields of every
 * post, so listings in that language need no filter.
 */
function bench_single_post_clauses( $clauses, $query ) {
	global $wpdb;

	$locale = $query->get( 'bench_locale' );
	$slug   = $query->get( 'bench_slug' );
	$model  = getenv( 'BENCH_MODEL' );
	if ( ! $locale || ( 'inline' !== $model && $GLOBALS['languages'][0] === $locale ) ) {
		return $clauses;
	}

	switch ( $model ) {
		case 'inline':
			// Posts with the marker of the language, and posts without markers.
			$clauses['where'] .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_content = '' OR {$wpdb->posts}.post_content LIKE %s OR {$wpdb->posts}.post_content NOT LIKE %s )",
				'%' . $wpdb->esc_like( "[:$locale]" ) . '%',
				'%' . $wpdb->esc_like( '[:]' ) . '%'
			);
			break;

		case 'langmeta':
		case 'hybrid':
			$clauses['join'] .= $wpdb->prepare( " INNER JOIN {$wpdb->postmeta} bench_title ON bench_title.post_id = {$wpdb->posts}.ID AND bench_title.meta_key = %s", "_title_$locale" );
			if ( 'langmeta' === $model && $query->get( 's' ) ) {
				$clauses['join'] .= $wpdb->prepare( " INNER JOIN {$wpdb->postmeta} bench_content ON bench_content.post_id = {$wpdb->posts}.ID AND bench_content.meta_key = %s", "_content_$locale" );
			}
			break;

		case 'json':
			$path              = bench_json_path( $locale );
			$clauses['where'] .= $slug
				? $wpdb->prepare( " AND JSON_UNQUOTE(JSON_EXTRACT({$wpdb->posts}.post_name_i18n, '$path')) = %s", $slug )
				: " AND JSON_CONTAINS_PATH({$wpdb->posts}.post_title_i18n, 'one', '$path')";
			break;

		case 'jsonindex':
		case 'hybridindex':
			// The index table repeats what listings filter and sort by.
			foreach ( array( 'where', 'orderby' ) as $clause ) {
				$clauses[ $clause ] = str_replace(
					array( "{$wpdb->posts}.post_type", "{$wpdb->posts}.post_status", "{$wpdb->posts}.post_date" ),
					array( 'bench_l.post_type', 'bench_l.post_status', 'bench_l.post_date' ),
					$clauses[ $clause ]
				);
			}
			$clauses['join']  .= " INNER JOIN {$wpdb->prefix}post_locales bench_l ON bench_l.post_id = {$wpdb->posts}.ID";
			$clauses['where'] .= $wpdb->prepare( ' AND bench_l.locale = %s', $locale );
			if ( $slug ) {
				$clauses['where'] .= $wpdb->prepare( ' AND bench_l.slug = %s', $slug );
			}
			break;
	}
	return $clauses;
}

/**
 * Searches the title and the content of the language of the query. `inline`
 * and the hybrid models cannot: the content is searched as it is, in every
 * language.
 */
function bench_single_post_search( $search, $query ) {
	global $wpdb;

	$locale = $query->get( 'bench_locale' );
	if ( ! $locale || $GLOBALS['languages'][0] === $locale || 'inline' === getenv( 'BENCH_MODEL' ) || bench_has_variants() ) {
		return $search;
	}

	$from = array( "{$wpdb->posts}.post_title", "{$wpdb->posts}.post_content" );
	if ( 'langmeta' === getenv( 'BENCH_MODEL' ) ) {
		return str_replace( $from, array( 'bench_title.meta_value', 'bench_content.meta_value' ), $search );
	}
	$path = bench_json_path( $locale );
	$to   = array();
	foreach ( $from as $column ) {
		// JSON has a binary collation; searches in core are case-insensitive.
		$to[] = "JSON_UNQUOTE(JSON_EXTRACT({$column}_i18n, '$path')) COLLATE utf8mb4_unicode_520_ci";
	}
	return str_replace( $from, $to, $search );
}

/**
 * Splits a field of the `inline` model into its languages.
 */
function bench_inline_split( $text ) {
	$texts = array();
	$parts = preg_split( '/\[:([A-Za-z_-]*)\]/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	for ( $i = 1, $n = count( $parts ); $i < $n; $i += 2 ) {
		if ( '' !== $parts[ $i ] ) {
			$texts[ $parts[ $i ] ] = $parts[ $i + 1 ];
		}
	}
	return $texts;
}

function bench_inline_join( array $texts ) {
	$out = '';
	foreach ( $texts as $locale => $text ) {
		$out .= "[:$locale]$text";
	}
	return $out . '[:]';
}

/**
 * Title and content of a post in a language, or in the source language when
 * there is no translation.
 */
function bench_texts( $post, $locale ) {
	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'inline':
			$title   = bench_inline_split( $post->post_title );
			$content = bench_inline_split( $post->post_content );
			return array( $title[ $locale ] ?? reset( $title ), $content[ $locale ] ?? reset( $content ) );
		case 'onepost':
		case 'hybrid':
		case 'hybridindex':
			return array( get_post_meta( $post->ID, "_title_$locale", true ) ?: $post->post_title, $post->post_content );
		case 'langmeta':
			return array( get_post_meta( $post->ID, "_title_$locale", true ) ?: $post->post_title, get_post_meta( $post->ID, "_content_$locale", true ) ?: $post->post_content );
		case 'json':
		case 'jsonindex':
			$title   = json_decode( (string) $post->post_title_i18n, true );
			$content = json_decode( (string) $post->post_content_i18n, true );
			return array( $title[ $locale ] ?? $post->post_title, $content[ $locale ] ?? $post->post_content );
		case 'qtrad':
			$code = bench_qtrad_code( $locale );
			return array( qtrad_use_language( $post->post_title, $code ), qtrad_use_language( $post->post_content, $code ) );
	}
	return array( $post->post_title, $post->post_content );
}

/**
 * JSON models: adds values of a language to the translation columns. Runs
 * before wp_update_post(), which clears the cache of the post.
 */
function bench_json_write( $post, array $values, $locale ) {
	global $wpdb;

	$data = array();
	foreach ( $values as $column => $value ) {
		$translations            = json_decode( (string) $post->$column, true ) ?: array();
		$translations[ $locale ] = $value;
		$data[ $column ]         = wp_json_encode( $translations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
	$wpdb->update( $wpdb->posts, $data, array( 'ID' => $post->ID ) );
}

/**
 * Models with an index table: writes the row of a language in the index table.
 */
function bench_index_write( $post, $locale, $slug ) {
	global $wpdb;

	if ( in_array( getenv( 'BENCH_MODEL' ), array( 'jsonindex', 'hybridindex' ), true ) ) {
		$wpdb->replace(
			"{$wpdb->prefix}post_locales",
			array(
				'post_id'     => $post->ID,
				'locale'      => $locale,
				'post_type'   => $post->post_type,
				'post_status' => $post->post_status,
				'post_date'   => $post->post_date,
				'slug'        => $slug,
			)
		);
	}
}

/**
 * qTrad language code of a locale: es_ES is es.
 */
function bench_qtrad_code( $locale ) {
	return substr( $locale, 0, 2 );
}

/**
 * Args of a listing in every language. qTrad filters every front-end listing by
 * the current language when untranslated posts are hidden; this query var, which
 * the plugin uses itself, leaves the query alone.
 */
function bench_all_args( array $args ) {
	return 'qtrad' === getenv( 'BENCH_MODEL' ) ? $args + array( 'qtrad_language_probe' => 'all' ) : $args;
}

/**
 * Adds the language filter of the current model to WP_Query args.
 */
function bench_lang_args( array $args, $locale ) {
	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'lang':
		case 'object':
		case 'objectblocks':
			$args['lang'] = $locale;
			break;
		case 'postmeta':
			$args['meta_query']   = $args['meta_query'] ?? array();
			$args['meta_query'][] = array(
				'key'   => '_post_locale',
				'value' => $locale,
			);
			break;
		case 'taxonomy':
		case 'onepost':
			$args['tax_query']   = $args['tax_query'] ?? array();
			$args['tax_query'][] = array(
				'taxonomy' => 'wp_language',
				'field'    => 'slug',
				'terms'    => strtolower( $locale ),
			);
			break;
		case 'table':
		case 'inline':
		case 'langmeta':
		case 'json':
		case 'jsonindex':
		case 'hybrid':
		case 'hybridindex':
			$args['bench_locale'] = $locale;
			break;
		case 'qtrad':
			// The plugin filters by the language of the request.
			qtrad_set_language( bench_qtrad_code( $locale ) );
			break;
	}
	return $args;
}

/**
 * WP_Query args to find a post by its slug in a language, as every front-end
 * request for a single post does.
 */
function bench_slug_args( $slug, $locale ) {
	$args = array(
		'post_type'     => 'post',
		'post_status'   => 'publish',
		'no_found_rows' => true,
	);
	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'onepost':
		case 'inline':
		case 'langmeta':
		case 'hybrid':
			$args['meta_query'] = array(
				array(
					'key'   => "_slug_$locale",
					'value' => $slug,
				),
			);
			return $args;
		case 'json':
		case 'jsonindex':
		case 'hybridindex':
			$args['bench_locale'] = $locale;
			$args['bench_slug']   = $slug;
			return $args;
		case 'object':
		case 'objectblocks':
			// The plugin reads `name` as the slug in the language of the query.
			$args['lang'] = $locale;
			break;
		case 'qtrad':
			// The plugin finds translated slugs by meta key and value too.
			$args['meta_query'] = array(
				array(
					'key'   => 'qtranslate_slug_' . bench_qtrad_code( $locale ),
					'value' => $slug,
				),
			);
			return bench_all_args( $args );
	}
	$args['name'] = $slug;
	return $args;
}

/**
 * Language of a post in the current model.
 */
function bench_post_language( $post_id ) {
	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'lang':
			return lang_get_post_language( $post_id );
		case 'taxonomy':
			$terms = get_the_terms( $post_id, 'wp_language' );
			return $terms ? $terms[0]->name : '';
		case 'postmeta':
			return get_post_meta( $post_id, '_post_locale', true );
		case 'onepost':
		case 'inline':
		case 'langmeta':
		case 'json':
		case 'jsonindex':
		case 'hybrid':
		case 'hybridindex':
		case 'qtrad':
			return 'en_US'; // The source language of every post in the data set.
		case 'table':
			return bench_table_rows( array( $post_id ) )[ $post_id ]['locale'] ?? '';
		case 'object':
		case 'objectblocks':
			return tost_get_post_language( $post_id );
	}
	return '';
}

/**
 * Custom-table model: rows of the posts and of their translations, keyed by
 * post ID. One query for any number of posts.
 */
function bench_table_rows( array $ids ) {
	global $wpdb;
	static $rows = array();

	$key     = wp_cache_get_last_changed( 'posts' );
	$missing = array();
	foreach ( $ids as $id ) {
		$cached = wp_cache_get( "$id:$key", 'bench_translations' );
		if ( false === $cached ) {
			$missing[] = (int) $id;
		} else {
			$rows[ $id ] = $cached;
		}
	}

	if ( $missing ) {
		$results = $wpdb->get_results(
			"SELECT a.element_id AS source, b.element_id, b.locale FROM {$wpdb->prefix}translations a
			JOIN {$wpdb->prefix}translations b ON b.group_id = a.group_id
			WHERE a.element_type IN ('post_post','post_page') AND a.element_id IN (" . implode( ',', $missing ) . ')'
		);
		$found = array();
		foreach ( $results as $r ) {
			$found[ $r->source ]['translations'][ $r->locale ] = (int) $r->element_id;
			if ( (int) $r->source === (int) $r->element_id ) {
				$found[ $r->source ]['locale'] = $r->locale;
			}
		}
		foreach ( $missing as $id ) {
			$rows[ $id ] = $found[ $id ] ?? array( 'locale' => '', 'translations' => array() );
			wp_cache_set( "$id:$key", $rows[ $id ], 'bench_translations' );
		}
	}

	return array_intersect_key( $rows, array_flip( $ids ) );
}

/**
 * Taxonomy and post meta models: loads the translations of many posts with a fixed number of
 * queries (group members, then their posts and terms).
 */
function bench_taxonomy_prime( array $ids ) {
	global $wpdb;

	update_object_term_cache( $ids, 'post' );

	$groups = array();
	foreach ( $ids as $id ) {
		$terms = get_the_terms( $id, 'wp_translation_group' );
		if ( $terms ) {
			$groups[] = (int) $terms[0]->term_taxonomy_id;
		}
	}
	if ( ! $groups ) {
		return;
	}

	$key     = 'members:' . md5( implode( ',', $groups ) ) . ':' . wp_cache_get_last_changed( 'terms' );
	$members = wp_cache_get( $key, 'bench_translations' );
	if ( false === $members ) {
		$members = $wpdb->get_results( "SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', array_unique( $groups ) ) . ')' );
		wp_cache_set( $key, $members, 'bench_translations' );
	}

	$by_group = array();
	foreach ( $members as $row ) {
		$by_group[ $row->term_taxonomy_id ][] = (int) $row->object_id;
	}
	$GLOBALS['bench_taxonomy_groups'] = $by_group + ( $GLOBALS['bench_taxonomy_groups'] ?? array() );

	_prime_post_caches( array_merge( ...array_values( $by_group ) ), true, 'postmeta' === getenv( 'BENCH_MODEL' ) );
}

/**
 * Translations of a post in the current model, keyed by locale.
 */
function bench_translations( $post_id ) {
	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'lang':
			return lang_get_post_translations( $post_id );

		case 'onepost':
			$translations = array();
			foreach ( (array) get_the_terms( $post_id, 'wp_language' ) as $term ) {
				// What a language switcher needs: the slug in each language.
				get_post_meta( $post_id, "_slug_{$term->name}", true );
				$translations[ $term->name ] = (int) $post_id;
			}
			return $translations;

		case 'inline':
			$translations = array_fill_keys( array_keys( bench_inline_split( get_post( $post_id )->post_title ) ), (int) $post_id );
			foreach ( $translations as $l => $id ) {
				get_post_meta( $id, "_slug_$l", true );
			}
			return $translations;

		case 'langmeta':
		case 'hybrid':
		case 'hybridindex':
			$translations = array( $GLOBALS['languages'][0] => (int) $post_id );
			foreach ( $GLOBALS['languages'] as $l ) {
				if ( get_post_meta( $post_id, "_slug_$l", true ) ) {
					$translations[ $l ] = (int) $post_id;
				}
			}
			return $translations;

		case 'qtrad':
			$post         = get_post( $post_id );
			$translations = array();
			$available    = qtrad_post_available_languages( $post );
			foreach ( $GLOBALS['languages'] as $l ) {
				$code = bench_qtrad_code( $l );
				if ( in_array( $code, $available, true ) ) {
					// What a language switcher needs: the slug in each language.
					qtrad_slugs_post_name( $post, $code );
					$translations[ $l ] = (int) $post_id;
				}
			}
			return $translations;

		case 'json':
		case 'jsonindex':
			$slugs = json_decode( (string) get_post( $post_id )->post_name_i18n, true ) ?: array();
			return array( $GLOBALS['languages'][0] => (int) $post_id ) + array_fill_keys( array_keys( $slugs ), (int) $post_id );

		case 'object':
		case 'objectblocks':
			// The row of each locale in the index has the slug in that language.
			return array_fill_keys( array_keys( tost_get_post_locales( $post_id ) ), (int) $post_id );

		case 'taxonomy':
		case 'postmeta':
			$terms = get_the_terms( $post_id, 'wp_translation_group' );
			if ( ! $terms ) {
				return array( bench_post_language( $post_id ) => (int) $post_id );
			}
			$tt = (int) $terms[0]->term_taxonomy_id;
			if ( ! isset( $GLOBALS['bench_taxonomy_groups'][ $tt ] ) ) {
				bench_taxonomy_prime( array( (int) $post_id ) );
			}
			$translations = array();
			foreach ( $GLOBALS['bench_taxonomy_groups'][ $tt ] as $id ) {
				$translations[ bench_post_language( $id ) ] = $id;
			}
			return $translations;

		case 'table':
			$translations = bench_table_rows( array( $post_id ) )[ $post_id ]['translations'];
			_prime_post_caches( array_values( $translations ), false, false );
			return $translations;
	}
	return array();
}

/**
 * Translations of every post of a listing (language switcher, hreflang).
 */
function bench_listing_translations( array $posts ) {
	$ids = wp_list_pluck( $posts, 'ID' );

	if ( in_array( getenv( 'BENCH_MODEL' ), array( 'taxonomy', 'postmeta' ), true ) ) {
		bench_taxonomy_prime( $ids );
	} elseif ( 'table' === getenv( 'BENCH_MODEL' ) ) {
		$rows = bench_table_rows( $ids );
		_prime_post_caches( array_merge( ...array_map( static fn( $r ) => array_values( $r['translations'] ), array_values( $rows ) ) ), false, false );
	} elseif ( bench_is_object() ) {
		tost_get_locales( $ids );
	}
	// The lang model primes the translations on `the_posts` already, and in
	// the one-post models they are the row, terms and meta that WP_Query loads.

	$all = array();
	foreach ( $ids as $id ) {
		$all[ $id ] = bench_translations( $id );
	}
	return $all;
}

/**
 * Post counts per language and status (admin list views).
 */
function bench_counts() {
	global $wpdb;

	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'lang':
			return lang_count_posts( 'post' );
		case 'mono':
			return wp_count_posts( 'post' );
		case 'qtrad':
			// The dashboard box: published posts missing each language.
			return qtrad_overview_counts( 'post' );
		case 'object':
		case 'objectblocks':
			return tost_count_posts( 'post' );
	}

	$key    = 'counts:' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' );
	$counts = wp_cache_get( $key, 'bench_translations' );
	if ( false === $counts ) {
		$from_terms = "SELECT tt.term_id, p.post_status, COUNT(*) n FROM {$wpdb->posts} p
			JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'wp_language'
			WHERE p.post_type = 'post' GROUP BY tt.term_id, p.post_status";
		$sql        = array(
			'taxonomy' => $from_terms,
			'onepost'  => $from_terms,
			'postmeta' => "SELECT pm.meta_value, p.post_status, COUNT(*) n FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_post_locale'
				WHERE p.post_type = 'post' GROUP BY pm.meta_value, p.post_status",
			'table'    => "SELECT t.locale, p.post_status, COUNT(*) n FROM {$wpdb->posts} p
				JOIN {$wpdb->prefix}translations t ON t.element_id = p.ID AND t.element_type = 'post_post'
				WHERE p.post_type = 'post' GROUP BY t.locale, p.post_status",
			// Without the source language, which is the count of every post.
			'langmeta' => "SELECT pm.meta_key, p.post_status, COUNT(*) n FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN ('_title_" . implode( "','_title_", array_slice( $GLOBALS['languages'], 1 ) ) . "')
				WHERE p.post_type = 'post' GROUP BY pm.meta_key, p.post_status",
			'jsonindex' => "SELECT locale, post_status, COUNT(*) n FROM {$wpdb->prefix}post_locales
				WHERE post_type = 'post' GROUP BY locale, post_status",
		);
		$sql['hybrid']      = $sql['langmeta'];
		$sql['hybridindex'] = $sql['jsonindex'];
		foreach ( array( 'inline', 'json' ) as $m ) {
			$sums = array();
			foreach ( $GLOBALS['languages'] as $l ) {
				$sums[] = 'inline' === $m
					? "SUM(post_content LIKE '%" . $wpdb->esc_like( "[:$l]" ) . "%')"
					: "SUM(JSON_CONTAINS_PATH(post_title_i18n, 'one', '" . bench_json_path( $l ) . "'))";
			}
			$sql[ $m ] = 'SELECT post_status, ' . implode( ', ', $sums ) . " FROM {$wpdb->posts} WHERE post_type = 'post' GROUP BY post_status";
		}
		$counts     = $wpdb->get_results( $sql[ getenv( 'BENCH_MODEL' ) ] );
		wp_cache_set( $key, $counts, 'bench_translations' );
	}
	return $counts;
}

/**
 * One-post model: stores the set of languages found in the content.
 */
function bench_onepost_index( $post_id, array $blocks ) {
	$locales = array();
	foreach ( $blocks as $block ) {
		if ( 'bench/variants' === $block['blockName'] ) {
			foreach ( $block['innerBlocks'] as $variant ) {
				$locales[ $variant['attrs']['lang'] ] = strtolower( $variant['attrs']['lang'] );
			}
		}
	}
	wp_set_object_terms( $post_id, array_values( $locales ), 'wp_language' );
}

/**
 * Adds an image to a post in every language, as when a shared image changes.
 */
function bench_update_shared( $source ) {
	$image = '<!-- wp:image --><figure class="wp-block-image"><img src="http://localhost/new.jpg" alt=""/></figure><!-- /wp:image -->';
	$ids   = array_unique( array_values( bench_translations( $source ) ) );
	foreach ( $ids as $id ) {
		$post    = get_post( $id );
		$content = $post->post_content . $image;
		switch ( getenv( 'BENCH_MODEL' ) ) {
			case 'inline':
				$content = bench_inline_join( array_map( static fn( $text ) => $text . $image, bench_inline_split( $post->post_content ) ) );
				break;
			case 'langmeta':
				foreach ( $GLOBALS['languages'] as $l ) {
					$text = get_post_meta( $id, "_content_$l", true );
					if ( $text ) {
						update_post_meta( $id, "_content_$l", wp_slash( $text . $image ) );
					}
				}
				break;
			case 'json':
			case 'jsonindex':
				$texts = array_map( static fn( $text ) => $text . $image, json_decode( (string) $post->post_content_i18n, true ) ?: array() );
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_content_i18n' => wp_json_encode( $texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), array( 'ID' => $id ) );
				break;
			case 'qtrad':
				// One post, but the image is in the content of every language.
				$texts = array_filter( qtrad_split( $post->post_content, null, false ), 'strlen' );
				foreach ( $texts as $code => $text ) {
					$texts[ $code ] = $text . $image;
				}
				$content = qtrad_join_content( $texts, 'comment', array_keys( $texts ) );
				break;
		}
		$result  = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content ) ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'onepost' === getenv( 'BENCH_MODEL' ) ) {
			bench_onepost_index( $id, parse_blocks( $content ) );
		}
		if ( 'object' === getenv( 'BENCH_MODEL' ) ) {
			// The update marked the content of every translation as outdated. Each
			// gets the image, and is current again. In `objectblocks` the image is a
			// new block, shown in every language.
			foreach ( tost_get_post_translations( $id ) as $locale => $fields ) {
				$result = tost_update_translation( $id, $locale, array( 'post_content' => $fields['post_content'] . $image ) );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
	}
	return $ids[0];
}

/**
 * Markup of a page with 40 blocks, 10 of them images. $translated blocks have
 * text in every language; in `onepost` and the hybrid models those are containers
 * with variants. In `qtrad` the whole page is repeated for every language, whatever
 * $translated is. In `object` the translated content is one field, so the page is
 * the same as in one language; in `objectblocks` the translations of the blocks
 * are not in the page: see bench_block_values().
 */
function bench_page_markup( $translated, array $locales ) {
	$text = str_repeat( 'Lorem ipsum dolor sit amet consectetur adipiscing elit. ', 5 );
	$out  = '';
	for ( $i = 0; $i < 40; $i++ ) {
		if ( 'objectblocks' === getenv( 'BENCH_MODEL' ) ) {
			// Every block has the ID its translations are stored under.
			$out .= $i % 4 === 3
				? '<!-- wp:image {"metadata":{"tostId":"b' . $i . '"}} --><figure class="wp-block-image"><img src="http://localhost/' . $i . '.jpg" alt=""/></figure><!-- /wp:image -->'
				: '<!-- wp:paragraph {"metadata":{"tostId":"b' . $i . '"}} --><p>' . $text . '</p><!-- /wp:paragraph -->';
		} elseif ( $i % 4 === 3 ) {
			$out .= '<!-- wp:image --><figure class="wp-block-image"><img src="http://localhost/' . $i . '.jpg" alt=""/></figure><!-- /wp:image -->';
		} elseif ( bench_has_variants() && $translated-- > 0 ) {
			$out .= '<!-- wp:bench/variants {"source":"en_US"} -->';
			foreach ( $locales as $l ) {
				$out .= '<!-- wp:paragraph {"lang":"' . $l . '"} --><p lang="' . $l . '">' . $text . '</p><!-- /wp:paragraph -->';
			}
			$out .= '<!-- /wp:bench/variants -->';
		} else {
			$out .= '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
		}
	}
	if ( 'qtrad' === getenv( 'BENCH_MODEL' ) ) {
		return qtrad_join( array_fill_keys( array_map( 'bench_qtrad_code', $locales ), $out ), 'comment', null, true );
	}
	return $out;
}

/**
 * `objectblocks`: the translations of the first $translated text blocks of the
 * page of bench_page_markup(), as the plugin loads them for a post.
 */
function bench_block_values( $translated ) {
	$text   = str_repeat( 'Lorem ipsum dolor sit amet consectetur adipiscing elit. ', 5 );
	$values = array();
	for ( $i = 0; $i < 40 && $translated > 0; $i++ ) {
		if ( $i % 4 !== 3 ) {
			$values[ "block:b$i" ] = '<!-- wp:paragraph {"metadata":{"tostId":"b' . $i . '"}} --><p>' . $text . '</p><!-- /wp:paragraph -->';
			--$translated;
		}
	}
	return $values;
}

/**
 * Inserts a post with a language.
 */
function bench_insert( $locale, $content = 'Benchmark content' ) {
	global $wpdb;

	$postarr = array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Benchmark',
		'post_content' => $content,
	);

	switch ( getenv( 'BENCH_MODEL' ) ) {
		case 'lang':
			// The editor and the REST API save the language as this meta key.
			$postarr['meta_input'] = array( LANG_LANGUAGE_META_KEY => $locale );
			return wp_insert_post( $postarr );
		case 'postmeta':
			$postarr['meta_input'] = array( '_post_locale' => $locale );
			return wp_insert_post( $postarr );
		case 'onepost':
		case 'hybrid':
		case 'hybridindex':
			if ( ! has_blocks( $content ) ) {
				$postarr['post_content'] = '<!-- wp:bench/variants {"source":"' . $locale . '"} --><!-- wp:paragraph {"lang":"' . $locale . '"} --><p lang="' . $locale . '">' . $content . '</p><!-- /wp:paragraph --><!-- /wp:bench/variants -->';
			}
			$id                      = wp_insert_post( $postarr );
			if ( 'onepost' === getenv( 'BENCH_MODEL' ) ) {
				bench_onepost_index( $id, parse_blocks( $postarr['post_content'] ) );
			} else {
				update_post_meta( $id, '_source_locale', $locale );
				bench_index_write( get_post( $id ), $locale, get_post( $id )->post_name );
			}
			return $id;
		case 'inline':
			$postarr['post_title']   = bench_inline_join( array( $locale => $postarr['post_title'] ) );
			$postarr['post_content'] = bench_inline_join( array( $locale => $content ) );
			$postarr['post_name']    = 'benchmark';
			return wp_insert_post( $postarr );
		case 'langmeta':
		case 'json':
		case 'jsonindex':
			// Which language the core fields are in.
			$postarr['meta_input'] = array( '_source_locale' => $locale );
			$id                    = wp_insert_post( $postarr );
			bench_index_write( get_post( $id ), $locale, get_post( $id )->post_name );
			return $id;
		case 'qtrad':
			$postarr['qtrad_language'] = bench_qtrad_code( $locale );
			return wp_insert_post( $postarr );
		case 'object':
		case 'objectblocks':
			// The plugin stores a new post in the language of the request.
			tost_switch_language( $locale );
			return wp_insert_post( $postarr );
		case 'taxonomy':
			$id = wp_insert_post( $postarr );
			wp_set_object_terms( $id, strtolower( $locale ), 'wp_language' );
			return $id;
		case 'table':
			$id    = wp_insert_post( $postarr );
			$group = 1 + (int) $wpdb->get_var( "SELECT MAX(group_id) FROM {$wpdb->prefix}translations" );
			$wpdb->insert( "{$wpdb->prefix}translations", array( 'element_type' => 'post_post', 'element_id' => $id, 'group_id' => $group, 'locale' => $locale ) );
			return $id;
	}
	return wp_insert_post( $postarr );
}

/**
 * Copies a post as a draft translation and links it.
 */
function bench_create_translation( $source, $locale ) {
	global $wpdb;

	if ( 'lang' === getenv( 'BENCH_MODEL' ) ) {
		return lang_create_translation( $source, $locale );
	}

	$translations = bench_translations( $source );
	if ( isset( $translations[ $locale ] ) ) {
		return new WP_Error( 'exists' );
	}

	$src = get_post( $source );

	if ( bench_is_object() ) {
		// No new post and no update of the post: a copy of the title and of the
		// text, as rows. Images are not copied: a block without a translation is
		// shown as it is.
		$data = array( 'post_title' => $src->post_title );
		foreach ( tost_get_translatable_content( 'post', $src->ID ) as $key => $field ) {
			if ( 'post_content' === $key || ( 0 === strpos( $key, 'block:' ) && 0 !== strpos( $field['value'], '<!-- wp:image' ) ) ) {
				$data[ $key ] = $field['value'];
			}
		}
		$result = tost_create_translation( $src, $locale, $data );
		if ( is_wp_error( $result ) || ! empty( $GLOBALS['bench_no_save'] ) ) {
			return is_wp_error( $result ) ? $result : $src->ID;
		}
		// The plugin does not save the post. Hooks, modified date and caches, as
		// in the other models.
		return wp_update_post( array( 'ID' => $src->ID ), true );
	}

	if ( bench_has_variants() ) {
		// Every container gets a copy of its source variant, in the new language.
		$blocks = parse_blocks( $src->post_content );
		foreach ( $blocks as &$block ) {
			if ( 'bench/variants' === $block['blockName'] ) {
				$from                    = $block['attrs']['source'];
				$variant                 = $block['innerBlocks'][0];
				$variant['attrs']['lang'] = $locale;
				$variant['innerHTML']    = str_replace( "lang=\"$from\"", "lang=\"$locale\"", $variant['innerHTML'] );
				$variant['innerContent'] = array( $variant['innerHTML'] );
				$block['innerBlocks'][]  = $variant;
				$block['innerContent'][] = null;
			}
		}
		unset( $block );
		$id = wp_update_post( wp_slash( array( 'ID' => $src->ID, 'post_content' => serialize_blocks( $blocks ) ) ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, "_title_$locale", wp_slash( $src->post_title ) );
		update_post_meta( $id, "_slug_$locale", $src->post_name . '-' . strtolower( $locale ) );
		if ( 'onepost' === getenv( 'BENCH_MODEL' ) ) {
			bench_onepost_index( $id, $blocks );
		} else {
			bench_index_write( $src, $locale, $src->post_name . '-' . strtolower( $locale ) );
		}
		return $id;
	}

	if ( in_array( getenv( 'BENCH_MODEL' ), array( 'inline', 'langmeta', 'json', 'jsonindex' ), true ) ) {
		$slug   = $src->post_name . '-' . strtolower( $locale );
		$update = array( 'ID' => $src->ID );
		if ( 'inline' === getenv( 'BENCH_MODEL' ) ) {
			foreach ( array( 'post_title', 'post_content' ) as $field ) {
				$texts            = bench_inline_split( $src->$field );
				$texts[ $locale ] = reset( $texts );
				$update[ $field ] = wp_slash( bench_inline_join( $texts ) );
			}
			update_post_meta( $src->ID, "_slug_$locale", $slug );
		} elseif ( 'langmeta' === getenv( 'BENCH_MODEL' ) ) {
			update_post_meta( $src->ID, "_title_$locale", wp_slash( $src->post_title ) );
			update_post_meta( $src->ID, "_content_$locale", wp_slash( $src->post_content ) );
			update_post_meta( $src->ID, "_slug_$locale", $slug );
		} else {
			bench_json_write(
				$src,
				array(
					'post_title_i18n'   => $src->post_title,
					'post_content_i18n' => $src->post_content,
					'post_name_i18n'    => $slug,
				),
				$locale
			);
			bench_index_write( $src, $locale, $slug );
		}
		if ( ! empty( $GLOBALS['bench_no_save'] ) && array( 'ID' ) === array_keys( $update ) ) {
			return $src->ID;
		}
		// Hooks, modified date and caches, as any other edit.
		return wp_update_post( $update, true );
	}

	if ( 'qtrad' === getenv( 'BENCH_MODEL' ) ) {
		// An update of one language only; the plugin keeps the others.
		// It stores equal texts once, without markers, so the translation has to differ.
		$from = bench_qtrad_code( $GLOBALS['default'] );
		$code = bench_qtrad_code( $locale );
		$id   = wp_update_post(
			wp_slash(
				array(
					'ID'             => $src->ID,
					'post_title'     => qtrad_use_language( $src->post_title, $from ) . " ($code)",
					'post_content'   => qtrad_use_language( $src->post_content, $from ) . "<!-- wp:paragraph --><p>$code</p><!-- /wp:paragraph -->",
					'qtrad_language' => $code,
				)
			),
			true
		);
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, "qtranslate_slug_$code", $src->post_name . '-' . $code );
		}
		return $id;
	}

	$id  = wp_insert_post(
		array(
			'post_type'    => $src->post_type,
			'post_status'  => 'draft',
			'post_title'   => $src->post_title,
			'post_content' => $src->post_content,
			'post_author'  => $src->post_author,
		)
	);

	if ( in_array( getenv( 'BENCH_MODEL' ), array( 'taxonomy', 'postmeta' ), true ) ) {
		$terms = get_the_terms( $src, 'wp_translation_group' );
		if ( $terms ) {
			$group = (int) $terms[0]->term_id;
		} else {
			$name  = 'translation-' . wp_generate_uuid4();
			$group = wp_insert_term( $name, 'wp_translation_group', array( 'slug' => $name ) )['term_id'];
			wp_set_object_terms( $src->ID, array( $group ), 'wp_translation_group' );
		}
		if ( 'postmeta' === getenv( 'BENCH_MODEL' ) ) {
			update_post_meta( $id, '_post_locale', $locale );
		} else {
			wp_set_object_terms( $id, strtolower( $locale ), 'wp_language' );
		}
		wp_set_object_terms( $id, array( $group ), 'wp_translation_group' );
		return $id;
	}

	$group = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}translations WHERE element_type = %s AND element_id = %d", 'post_' . $src->post_type, $src->ID ) );
	$wpdb->insert( "{$wpdb->prefix}translations", array( 'element_type' => 'post_' . $src->post_type, 'element_id' => $id, 'group_id' => $group, 'locale' => $locale ) );
	wp_cache_set_posts_last_changed();
	return $id;
}

// ---------------------------------------------------------------------------
// Cases.
// ---------------------------------------------------------------------------

$listing = array(
	'post_type'      => 'post',
	'post_status'    => 'publish',
	'posts_per_page' => 10,
	'orderby'        => 'date',
	'order'          => 'DESC',
);

$multilingual = 'mono' !== $model;

// A post with at least 3 translations, in the middle of the table. The
// content is the same in every model, so it is the same post.
$group_post = 0;
if ( $multilingual ) {
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND ID >= %d ORDER BY ID LIMIT 50", $n_posts / 2 ) ) as $id ) {
		if ( count( bench_translations( $id ) ) >= 3 ) {
			$group_post = (int) $id;
			break;
		}
	}
}

// The same language version in every model: its slug is `post-{ID}`.
$slug        = '';
$slug_locale = '';
if ( $multilingual ) {
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND ID >= %d ORDER BY ID LIMIT 50", $n_posts / 2 ) ) as $row ) {
		if ( bench_post_language( $row->ID ) !== $default ) {
			continue;
		}
		foreach ( bench_translations( $row->ID ) as $l => $id ) {
			if ( $l !== $default && 'publish' === get_post_status( $id ) ) {
				$slugs       = isset( get_post( $id )->post_name_i18n ) ? json_decode( get_post( $id )->post_name_i18n, true ) : array();
				$slug        = $slugs[ $l ] ?? ( get_post_meta( $id, "_slug_$l", true ) ?: get_post( $id )->post_name );
				if ( 'qtrad' === $model ) {
					$slug = qtrad_slugs_post_name( get_post( $id ), bench_qtrad_code( $l ) );
				}
				if ( bench_is_object() ) {
					$slug = tost_get_post_locales( $id )[ $l ];
				}
				$slug_locale = $l;
				break 2;
			}
		}
	}
}

$reads = array(
	'listing_all_languages'  => static fn() => new WP_Query( bench_all_args( $listing ) ),
	'listing'                => static fn() => new WP_Query( bench_lang_args( $listing, $locale ) ),
	'listing_no_count'       => static fn() => new WP_Query( bench_lang_args( $listing + array( 'no_found_rows' => true ), $locale ) ),
	'listing_default'        => static fn() => new WP_Query( bench_lang_args( $listing, $default ) ),
	'listing_page_50'        => static fn() => new WP_Query( bench_lang_args( $listing + array( 'paged' => 50 ), $locale ) ),
	'admin_list'             => static fn() => new WP_Query(
		bench_lang_args(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => 20,
				'orderby'        => 'date',
				'order'          => 'DESC',
			),
			$locale
		)
	),
	'category'               => static fn() => new WP_Query( bench_lang_args( $listing + array( 'cat' => 5 ), $locale ) ),
	'category_meta'          => static fn() => new WP_Query(
		bench_lang_args(
			$listing + array(
				'cat'        => 5,
				'meta_query' => array(
					array(
						'key'   => 'featured',
						'value' => '1',
					),
				),
			),
			$locale
		)
	),
	'search'                 => static fn() => new WP_Query( bench_lang_args( $listing + array( 's' => 'magna veniam' ), $locale ) ),
	'counts_by_language'     => static fn() => bench_counts(),
);

// Rendering a page does not depend on the size of the database. The content is
// built once, outside of the measured code.
foreach ( array( 'render_page_full' => 30, 'render_page_partial' => 6 ) as $case => $translated ) {
	$markup         = bench_page_markup( $translated, $languages );
	$reads[ $case ] = 'qtrad' === $model
		? static fn() => do_blocks( qtrad_use_language( $markup, bench_qtrad_code( $locale ) ) )
		: static fn() => do_blocks( $markup );
	if ( 'objectblocks' === $model ) {
		$values         = bench_block_values( $translated );
		$reads[ $case ] = static function () use ( $markup, $values ) {
			$GLOBALS['bench_block_values'] = $values;
			$html                          = do_blocks( $markup );
			$GLOBALS['bench_block_values'] = array();
			return $html;
		};
	}
}

if ( $multilingual ) {
	$reads['translations_of_post']  = static fn() => bench_translations( $group_post );
	$reads['single_by_slug']        = static fn() => new WP_Query( bench_slug_args( $slug, $slug_locale ) );
	$reads['listing_with_switcher'] = static function () use ( $listing, $locale ) {
		$q = new WP_Query( bench_lang_args( $listing, $locale ) );
		return bench_listing_translations( $q->posts );
	};
}

if ( bench_is_object() ) {
	// The listing with the join to the posts table that the other models with
	// the index have: the plugin answers it from the index alone.
	$reads['listing_join'] = static function () use ( $listing, $locale ) {
		add_filter( 'tost_index_only_listing', '__return_false' );
		$q = new WP_Query( bench_lang_args( $listing, $locale ) );
		remove_filter( 'tost_index_only_listing', '__return_false' );
		return $q;
	};
	// Translations whose original changed, in the whole site.
	$reads['find_outdated'] = static fn() => tost_get_outdated( $locale, 'post', 100 );
}

if ( getenv( 'BENCH_CASES' ) ) {
	$reads = array_intersect_key( $reads, array_flip( explode( ',', getenv( 'BENCH_CASES' ) ) ) );
}

/**
 * Summarizes the EXPLAIN of a query: table(access key, rows, extra) per row.
 */
function bench_explain( $sql ) {
	global $wpdb;

	if ( ! preg_match( '/^\s*SELECT/i', $sql ) ) {
		return '';
	}

	$parts = array();
	foreach ( (array) $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $row ) {
		$extra = array();
		foreach ( array( 'Using filesort', 'Using temporary', 'Using where', 'Using index' ) as $flag ) {
			if ( false !== strpos( (string) $row['Extra'], $flag ) ) {
				$extra[] = str_replace( 'Using ', '', $flag );
			}
		}
		$parts[] = sprintf( '%s(%s %s, %s rows%s)', preg_replace( '/^wp_/', '', (string) $row['table'] ), $row['type'], $row['key'] ? $row['key'] : 'no key', $row['rows'], $extra ? ', ' . implode( '+', $extra ) : '' );
	}

	return implode( ' > ', $parts );
}

function bench_median( array $values ) {
	sort( $values );
	$n = count( $values );
	return $n % 2 ? $values[ intdiv( $n, 2 ) ] : ( $values[ $n / 2 - 1 ] + $values[ $n / 2 ] ) / 2;
}

function bench_write( array $row ) {
	file_put_contents( getenv( 'BENCH_OUT' ), wp_json_encode( $row ) . "\n", FILE_APPEND );
	WP_CLI::log( $row['case'] . ': ' . $row['ms'] . ' ms, ' . $row['queries'] . ' queries' );
}

/**
 * State every request has before the measured code runs.
 */
function bench_bootstrap() {
	wp_load_alloptions();
	if ( function_exists( 'lang_get_languages' ) ) {
		lang_get_languages();
	}
	unset( $GLOBALS['bench_taxonomy_groups'] );
}

$base = array(
	'db'    => DB_NAME,
	'model' => $model,
	'posts' => $n_posts,
	'langs' => count( $languages ),
	'cache' => $cache,
);

/**
 * Measures a read case.
 */
function bench_read( $case, $fn, array $base, $runs, $cache ) {
	global $wpdb;

	// Warm InnoDB, and the object cache when there is a persistent one.
	wp_cache_flush();
	bench_bootstrap();
	$result = $fn();
	$found  = $result instanceof WP_Query ? ( $result->found_posts ?: $result->post_count ) : null;

	$times      = array();
	$sql_times  = array();
	$queries    = array();
	$main_times = array();
	$main_sql   = '';

	for ( $i = 0; $i < $runs; $i++ ) {
		if ( 'redis' === $cache ) {
			wp_cache_flush_runtime();
		} else {
			wp_cache_flush();
		}
		bench_bootstrap();
		$wpdb->queries = array();

		$t = hrtime( true );
		$fn();
		$times[] = ( hrtime( true ) - $t ) / 1e6;

		$sql_time = 0;
		$main     = null;
		foreach ( $wpdb->queries as $q ) {
			$sql_time += $q[1];
			// The main query: WP_Query's ID query, or the GROUP BY of the counts.
			if ( null === $main && preg_match( '/^\s*SELECT\s+(SQL_CALC_FOUND_ROWS\s+)?(DISTINCT\s+)?(\S*posts\.ID|tost_l\.post_id AS ID)\s+FROM|GROUP BY/i', $q[0] ) ) {
				$main = $q;
			}
		}
		if ( null !== $main ) {
			$main_sql     = $main[0];
			$main_times[] = $main[1] * 1000;
		}
		$sql_times[] = $sql_time * 1000;
		$queries[]   = count( $wpdb->queries );
	}

	bench_write(
		$base + array(
			'case'    => $case,
			'ms'      => round( bench_median( $times ), 2 ),
			'sql_ms'  => round( bench_median( $sql_times ), 2 ),
			'main_ms' => $main_times ? round( bench_median( $main_times ), 2 ) : null,
			'queries' => bench_median( $queries ),
			'found'   => $found,
			'explain' => 'none' === $cache ? bench_explain( $main_sql ) : '',
			'sql'     => 'none' === $cache ? preg_replace( '/\s+/', ' ', $main_sql ) : '',
		)
	);
}

foreach ( $reads as $case => $fn ) {
	bench_read( $case, $fn, $base, $runs, $cache );
}

if ( getenv( 'BENCH_CASES' ) ) {
	return;
}

// ---------------------------------------------------------------------------
// Write cases. Every run is rolled back, so the data set does not change.
// ---------------------------------------------------------------------------

wp_set_current_user( 1 );

// Sources: posts in the default language with no translation in $last, and
// posts with exactly 3 languages for the shared update.
$sources = array();
$shared  = array();
if ( $multilingual ) {
	$candidates = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND ID >= %d ORDER BY ID LIMIT %d", $n_posts / 2, $runs * 20 ) );
	foreach ( $candidates as $id ) {
		if ( bench_post_language( $id ) === $default && ! isset( bench_translations( $id )[ $last ] ) ) {
			$sources[] = (int) $id;
		}
		if ( count( $sources ) >= $runs ) {
			break;
		}
	}
	foreach ( $candidates as $id ) {
		if ( count( $shared ) < $runs && bench_post_language( $id ) === $default && 3 === count( bench_translations( $id ) ) ) {
			$shared[] = (int) $id;
		}
	}
} else {
	$sources = array_fill( 0, $runs, 0 );
}

$writes = array(
	'insert_post' => static fn() => bench_insert( $locale ),
);
if ( $multilingual ) {
	$writes['create_translation'] = static fn( $source ) => bench_create_translation( $source, $last );
	$writes['update_shared']      = static fn( $source ) => bench_update_shared( $source );
	// The write of the translation alone, in the models where the post itself
	// does not change: no save of the post, so no hooks and no modified date.
	if ( in_array( $model, array( 'json', 'jsonindex', 'object', 'objectblocks' ), true ) ) {
		$writes['create_translation_no_save'] = static function ( $source ) use ( $last ) {
			$GLOBALS['bench_no_save'] = true;
			$result                   = bench_create_translation( $source, $last );
			$GLOBALS['bench_no_save'] = false;
			return $result;
		};
	}
}

foreach ( $writes as $case => $fn ) {
	$times   = array();
	$queries = array();

	foreach ( 'update_shared' === $case ? $shared : $sources as $source ) {
		wp_cache_flush();
		if ( 'redis' === $cache && $source ) {
			bench_translations( $source ); // A warm site.
			wp_cache_flush_runtime();
		}
		bench_bootstrap();

		$wpdb->query( 'START TRANSACTION' );
		$wpdb->queries = array();

		$t       = hrtime( true );
		$result  = $fn( $source );
		$times[] = ( hrtime( true ) - $t ) / 1e6;

		$queries[] = count( $wpdb->queries );
		$wpdb->query( 'ROLLBACK' );

		if ( is_wp_error( $result ) || ! $result ) {
			WP_CLI::warning( "$case failed: " . ( is_wp_error( $result ) ? $result->get_error_message() : 'empty' ) );
		}
	}

	wp_cache_flush(); // Rolled back rows must not stay in the cache.

	bench_write(
		$base + array(
			'case'    => $case,
			'ms'      => round( bench_median( $times ), 2 ),
			'sql_ms'  => null,
			'main_ms' => null,
			'queries' => bench_median( $queries ),
			'explain' => '',
			'sql'     => '',
		)
	);
}

// ---------------------------------------------------------------------------
// Ten posts with a 40-block page each, translated into every language: how
// much a request reads to show one language. Rolled back.
// ---------------------------------------------------------------------------

if ( $multilingual ) {
	$wpdb->query( 'START TRANSACTION' );

	$markup = bench_page_markup( 30, array( $default ) );
	$ids    = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$source = bench_insert( $default, $markup );
		foreach ( array_slice( $languages, 1 ) as $l ) {
			wp_cache_flush();
			bench_bootstrap();
			$id = bench_create_translation( $source, $l );
			if ( is_wp_error( $id ) ) {
				WP_CLI::error( $id );
			}
			if ( $l === $locale ) {
				$ids[] = $id;
			}
		}
	}

	$load = static function () use ( $ids, $locale ) {
		$args = array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			'post__in'       => $ids,
			'posts_per_page' => 10,
			'no_found_rows'  => true,
		);
		// The object models load the translated fields of the ten posts with the query.
		$q = new WP_Query( bench_is_object() ? bench_lang_args( $args, $locale ) : bench_all_args( $args ) );
		foreach ( $q->posts as $post ) {
			bench_texts( $post, $locale );
		}
		return $q;
	};

	$bytes = 0;
	foreach ( $load()->posts as $post ) {
		$bytes += strlen( serialize( $post->to_array() ) ) + strlen( serialize( get_post_meta( $post->ID ) ) );
		if ( bench_is_object() ) {
			// The post has the translated fields in place of the original ones, but
			// both were read. In `objectblocks` the blocks are read next to the post.
			$bytes += strlen( serialize( 'object' === $model ? get_post( $post->ID )->post_content : tost_get_values( 'post', array( $post->ID ), $locale ) ) );
		}
	}
	bench_read( 'load_long_posts', $load, $base + array( 'bytes' => $bytes ), $runs, $cache );

	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}
