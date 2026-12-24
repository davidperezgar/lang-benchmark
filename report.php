<?php
/**
 * Turns run.php results (JSON lines) into Markdown tables.
 *
 * Usage: php report.php results.jsonl > tables.md
 *
 * @package Lang
 */

// phpcs:disable -- Command-line tool, not loaded by WordPress.

$rows = array();
foreach ( file( $argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
	$r = json_decode( $line, true );
	$rows[ $r['posts'] ][ $r['cache'] ][ $r['case'] ][ $r['model'] ] = $r;
}

$titles = array(
	'mono'        => 'Monolingual',
	'lang'        => 'Lang (column)',
	'taxonomy'    => 'Taxonomy',
	'table'       => 'Custom table',
	'postmeta'    => 'Post meta',
	'onepost'     => 'One post: blocks',
	'inline'      => 'One post: inline',
	'langmeta'    => 'One post: meta',
	'json'        => 'One post: JSON',
	'jsonindex'   => 'One post: JSON + index',
	'hybrid'      => 'One post: meta + blocks',
	'hybridindex' => 'One post: meta + blocks + index',
	'qtrad'       => 'qTrad (one post)',
	'object'      => 'One post: translation rows + index',
	'objectblocks' => 'One post: translation rows by block + index',
);
// Only the models in the results.
$run = array();
foreach ( $rows as $by_cache ) {
	foreach ( $by_cache as $by_case ) {
		foreach ( $by_case as $by_model ) {
			$run += $by_model;
		}
	}
}
$models = array_keys( array_intersect_key( $titles, $run ) );
$order  = array( 'listing_all_languages', 'listing', 'listing_join', 'listing_no_count', 'listing_default', 'listing_page_50', 'admin_list', 'category', 'category_meta', 'search', 'counts_by_language', 'find_outdated', 'translations_of_post', 'single_by_slug', 'load_long_posts', 'listing_with_switcher', 'render_page_full', 'render_page_partial', 'insert_post', 'create_translation', 'create_translation_no_save', 'update_shared' );

function by_order( array $cases ) {
	global $order;
	uksort( $cases, static fn( $a, $b ) => array_search( $a, $order, true ) <=> array_search( $b, $order, true ) );
	return $cases;
}

function cell( $r ) {
	return null === $r ? '–' : number_format( $r['ms'], 1 ) . ' ms / ' . $r['queries'] . 'q';
}

ksort( $rows );
foreach ( $rows as $posts => $by_cache ) {
	foreach ( array( 'none', 'redis' ) as $cache ) {
		if ( empty( $by_cache[ $cache ] ) ) {
			continue;
		}
		printf( "\n#### %s posts, %s\n\n", number_format( $posts ), 'none' === $cache ? 'no persistent object cache' : 'Redis (warm)' );
		echo '| Case | ' . implode( ' | ', array_intersect_key( $titles, $run ) ) . " |\n|---|" . str_repeat( '---:|', count( $models ) ) . "\n";
		foreach ( by_order( $by_cache[ $cache ] ) as $case => $by_model ) {
			$cells = array();
			foreach ( $models as $m ) {
				$cells[] = cell( $by_model[ $m ] ?? null );
			}
			printf( "| `%s` | %s |\n", $case, implode( ' | ', $cells ) );
		}
	}
}

echo "\n### Query plans (no persistent object cache)\n";
foreach ( $rows as $posts => $by_cache ) {
	if ( empty( $by_cache['none'] ) ) {
		continue;
	}
	printf( "\n#### %s posts\n\n| Case | Model | Main query | Plan |\n|---|---|---:|---|\n", number_format( $posts ) );
	foreach ( by_order( $by_cache['none'] ) as $case => $by_model ) {
		foreach ( $models as $m ) {
			if ( ! empty( $by_model[ $m ]['explain'] ) ) {
				printf( "| `%s` | %s | %s ms | %s |\n", $case, $m, $by_model[ $m ]['main_ms'] ?? '–', str_replace( '|', '/', $by_model[ $m ]['explain'] ) );
			}
		}
	}
}
