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

$models = array( 'mono', 'lang', 'taxonomy', 'table', 'postmeta', 'onepost', 'inline', 'langmeta', 'json', 'jsonindex', 'hybrid', 'hybridindex' );
$labels = array( 'Monolingual', 'Lang (column)', 'Taxonomy', 'Custom table', 'Post meta', 'One post: blocks', 'One post: inline', 'One post: meta', 'One post: JSON', 'One post: JSON + index', 'One post: meta + blocks', 'One post: meta + blocks + index' );
$order  = array( 'listing_all_languages', 'listing', 'listing_no_count', 'listing_default', 'listing_page_50', 'admin_list', 'category', 'category_meta', 'search', 'counts_by_language', 'translations_of_post', 'single_by_slug', 'load_long_posts', 'listing_with_switcher', 'render_page_full', 'render_page_partial', 'insert_post', 'create_translation', 'update_shared' );

function by_order( array $cases ) {
	global $order;
	uksort( $cases, static fn( $a, $b ) => array_search( $a, $order, true ) <=> array_search( $b, $order, true ) );
	return $cases;
}

function cell( $r ) {
	return null === $r ? '–' : number_format( $r['ms'], 1 ) . ' ms / ' . $r['queries'] . 'q';
}

// Only the models in the results file.
$present = array();
foreach ( $rows as $by_cache ) {
	foreach ( $by_cache as $by_case ) {
		foreach ( $by_case as $by_model ) {
			$present += $by_model;
		}
	}
}
$labels = array_values( array_intersect_key( array_combine( $models, $labels ), $present ) );
$models = array_values( array_intersect( $models, array_keys( $present ) ) );

ksort( $rows );
foreach ( $rows as $posts => $by_cache ) {
	foreach ( array( 'none', 'redis' ) as $cache ) {
		if ( empty( $by_cache[ $cache ] ) ) {
			continue;
		}
		printf( "\n#### %s posts, %s\n\n", number_format( $posts ), 'none' === $cache ? 'no persistent object cache' : 'Redis (warm)' );
		echo '| Case | ' . implode( ' | ', $labels ) . " |\n|---|" . str_repeat( '---:|', count( $labels ) ) . "\n";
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
