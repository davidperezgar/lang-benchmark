<?php
/**
 * Runs the read and write cases against the current benchmark database.
 *
 * Usage (see run.sh):
 *   BENCH_DB=bench_100k_lang BENCH_MODEL=lang BENCH_CACHE=none BENCH_OUT=results.jsonl \
 *     wp eval-file run.php
 *
 * BENCH_MODEL: mono | lang | taxonomy | table | postmeta | onepost | qtrad (see generate.php). Lang must
 *              be active for `lang` only, and qTrad for `qtrad` only.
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
// Language versions, not rows: `onepost` and `qtrad` have fewer rows in wp_posts.
$n_posts   = (int) get_option( 'bench_posts' );

// ---------------------------------------------------------------------------
// Taxonomy and custom-table models. Each is written the way a careful plugin
// would: batch loading in loops, object cache where it is cheap to add.
// ---------------------------------------------------------------------------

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

if ( 'onepost' === $model ) {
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
		case 'qtrad':
			return 'en_US'; // The source language of every post in the data set.
		case 'table':
			return bench_table_rows( array( $post_id ) )[ $post_id ]['locale'] ?? '';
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
	}
	// The lang model primes the translations on `the_posts` already, and in
	// `onepost` and `qtrad` they are in the posts, terms and meta that WP_Query loads.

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
		);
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
		$content = get_post( $id )->post_content . $image;
		if ( 'qtrad' === getenv( 'BENCH_MODEL' ) ) {
			// One post, but the image is in the content of every language.
			$texts = array_filter( qtrad_split( get_post( $id )->post_content, null, false ), 'strlen' );
			foreach ( $texts as $code => $text ) {
				$texts[ $code ] = $text . $image;
			}
			$content = qtrad_join_content( $texts, 'comment', array_keys( $texts ) );
		}
		$result  = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content ) ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'onepost' === getenv( 'BENCH_MODEL' ) ) {
			bench_onepost_index( $id, parse_blocks( $content ) );
		}
	}
	return $ids[0];
}

/**
 * Markup of a page with 40 blocks, 10 of them images. $translated blocks have
 * text in every language; in `onepost` those are containers with variants. In
 * `qtrad` the whole page is repeated for every language, whatever $translated is.
 */
function bench_page_markup( $translated, array $locales ) {
	$text = str_repeat( 'Lorem ipsum dolor sit amet consectetur adipiscing elit. ', 5 );
	$out  = '';
	for ( $i = 0; $i < 40; $i++ ) {
		if ( $i % 4 === 3 ) {
			$out .= '<!-- wp:image --><figure class="wp-block-image"><img src="http://localhost/' . $i . '.jpg" alt=""/></figure><!-- /wp:image -->';
		} elseif ( 'onepost' === getenv( 'BENCH_MODEL' ) && $translated-- > 0 ) {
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
 * Inserts a post with a language.
 */
function bench_insert( $locale ) {
	global $wpdb;

	$postarr = array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Benchmark',
		'post_content' => 'Benchmark content',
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
			$postarr['post_content'] = '<!-- wp:bench/variants {"source":"' . $locale . '"} --><!-- wp:paragraph {"lang":"' . $locale . '"} --><p lang="' . $locale . '">Benchmark content</p><!-- /wp:paragraph --><!-- /wp:bench/variants -->';
			$id                      = wp_insert_post( $postarr );
			bench_onepost_index( $id, parse_blocks( $postarr['post_content'] ) );
			return $id;
		case 'qtrad':
			$postarr['qtrad_language'] = bench_qtrad_code( $locale );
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

	if ( 'onepost' === getenv( 'BENCH_MODEL' ) ) {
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
		bench_onepost_index( $id, $blocks );
		return $id;
	}

	if ( 'qtrad' === getenv( 'BENCH_MODEL' ) ) {
		// An update of one language only; the plugin keeps the others.
		$from = bench_qtrad_code( $GLOBALS['default'] );
		$code = bench_qtrad_code( $locale );
		$id   = wp_update_post(
			wp_slash(
				array(
					'ID'             => $src->ID,
					'post_title'     => qtrad_use_language( $src->post_title, $from ),
					'post_content'   => qtrad_use_language( $src->post_content, $from ),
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
}

if ( $multilingual ) {
	$reads['translations_of_post']  = static fn() => bench_translations( $group_post );
	$reads['listing_with_switcher'] = static function () use ( $listing, $locale ) {
		$q = new WP_Query( bench_lang_args( $listing, $locale ) );
		return bench_listing_translations( $q->posts );
	};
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

foreach ( $reads as $case => $fn ) {
	// Warm InnoDB, and the object cache when there is a persistent one.
	wp_cache_flush();
	bench_bootstrap();
	$result = $fn();
	$found  = $result instanceof WP_Query ? $result->found_posts : null;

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
			if ( null === $main && preg_match( '/^\s*SELECT\s+(SQL_CALC_FOUND_ROWS\s+)?(DISTINCT\s+)?\S*posts\.ID\s+FROM|GROUP BY/i', $q[0] ) ) {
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
