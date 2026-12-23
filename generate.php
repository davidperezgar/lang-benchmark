<?php
/**
 * Generates a benchmark database for one storage model.
 *
 * Usage:
 *   php generate.php --source=benchsrc --db=bench_100k_lang --posts=100000 --languages=5 --model=lang
 *
 * Models:
 *   mono      Monolingual baseline: the same posts with no language data.
 *   lang      This plugin: `wp_posts.post_locale` column (backfilled), groups
 *             as `wp_translation_group` terms. The plugin is active.
 *   taxonomy  Taxonomy model: a `wp_language` term on every post, groups as
 *             `wp_translation_group` terms.
 *   table     Custom-table model: one row per post in a separate table with
 *             the locale and a translation group ID.
 *   postmeta  Post meta model: a `_post_locale` meta row on every post, groups
 *             as `wp_translation_group` terms.
 *   onepost   One-post model: one post per translation group. The languages
 *             are variants inside the content, in a container block; titles
 *             and slugs per language are post meta, and `wp_language` terms
 *             hold the set of languages the post is available in.
 *   qtrad     One-post model of the qTrad plugin: title and content hold every
 *             language between language markers, slugs per language are post
 *             meta, and one meta row lists the languages the post has text in.
 *             The plugin is active.
 *
 * --posts counts language versions, so `onepost` and `qtrad` have fewer rows in
 * wp_posts.
 *
 * The content is the same in every model with the same --posts and
 * --languages (fixed random seed), so post IDs and results can be compared.
 *
 * Writes to MySQL directly (mysqli): inserting 100,000 posts through
 * wp_insert_post() takes hours. The source database must be a fresh
 * WordPress install without Lang or qTrad active; its tables, options and users are
 * copied.
 *
 * @package Lang
 */

// phpcs:disable -- Command-line tool, not loaded by WordPress.

$opts = getopt( '', array( 'host::', 'user::', 'pass::', 'source::', 'db:', 'posts:', 'languages:', 'model:', 'prefix::' ) );

$host      = $opts['host'] ?? '127.0.0.1';
$user      = $opts['user'] ?? 'root';
$pass      = $opts['pass'] ?? 'root';
$source    = $opts['source'] ?? 'benchsrc';
$db        = $opts['db'] ?? '';
$total     = (int) ( $opts['posts'] ?? 0 );
$num_langs = (int) ( $opts['languages'] ?? 0 );
$model     = $opts['model'] ?? '';
$p         = $opts['prefix'] ?? 'wp_';

if ( ! $db || ! in_array( $model, array( 'mono', 'lang', 'taxonomy', 'table', 'postmeta', 'onepost', 'qtrad' ), true ) || $total < 1 || $num_langs < 2 ) {
	fwrite( STDERR, "Usage: php generate.php --db=NAME --posts=N --languages=N --model=mono|lang|taxonomy|table|postmeta|onepost|qtrad\n" );
	exit( 1 );
}

$all_locales = array( 'en_US', 'es_ES', 'fr_FR', 'de_DE', 'it_IT', 'pt_PT', 'nl_NL', 'ca', 'pl_PL', 'sv_SE' );
$locales     = array_slice( $all_locales, 0, $num_langs );
$default     = $locales[0];

$m = new mysqli( $host, $user, $pass );
$m->set_charset( 'utf8mb4' );

function q( $sql ) {
	global $m;
	if ( ! $m->query( $sql ) ) {
		fwrite( STDERR, $m->error . "\n" . substr( $sql, 0, 500 ) . "\n" );
		exit( 1 );
	}
}

function esc( $value ) {
	global $m;
	return "'" . $m->real_escape_string( (string) $value ) . "'";
}

/**
 * Buffers rows and flushes them as multi-row INSERTs.
 */
class Batch {
	private $table;
	private $columns;
	private $rows = array();

	public function __construct( $table, array $columns ) {
		$this->table   = $table;
		$this->columns = $columns;
	}

	public function add( array $values ) {
		$this->rows[] = '(' . implode( ',', array_map( 'esc', $values ) ) . ')';
		if ( count( $this->rows ) >= 2000 ) {
			$this->flush();
		}
	}

	public function flush() {
		if ( $this->rows ) {
			q( "INSERT INTO {$this->table} (" . implode( ',', $this->columns ) . ') VALUES ' . implode( ',', $this->rows ) );
			$this->rows = array();
		}
	}
}

$start = microtime( true );

// 1. Copy the schema and the site (options, users) from the source install.
q( "DROP DATABASE IF EXISTS `$db`" );
q( "CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );
q( "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'" );

foreach ( $m->query( "SHOW TABLES FROM `$source`" )->fetch_all() as $row ) {
	$t = $row[0];
	q( "CREATE TABLE `$db`.`$t` LIKE `$source`.`$t`" );
	if ( in_array( $t, array( "{$p}options", "{$p}users", "{$p}usermeta" ), true ) ) {
		q( "INSERT INTO `$db`.`$t` SELECT * FROM `$source`.`$t`" );
	}
}

$m->select_db( $db );
q( 'SET unique_checks = 0, foreign_key_checks = 0, autocommit = 0' );

q( "DELETE FROM {$p}options WHERE option_name IN ('lang_languages', 'lang_db_version', 'WPLANG', 'active_plugins')" );
q( "INSERT INTO {$p}options (option_name, option_value, autoload) VALUES ('WPLANG', " . esc( 'en_US' === $default ? '' : $default ) . ", 'on')" );
q( "INSERT INTO {$p}options (option_name, option_value, autoload) VALUES ('lang_languages', " . esc( serialize( array_slice( $locales, 1 ) ) ) . ", 'on')" );
q( "INSERT INTO {$p}options (option_name, option_value, autoload) VALUES ('active_plugins', " . esc( serialize( array( 'lang' => array( 'lang/lang.php' ), 'qtrad' => array( 'qtrad/qtrad.php' ) )[ $model ] ?? array() ) ) . ", 'on')" );

// Language versions generated, which is not the number of rows in `onepost` and `qtrad`.
q( "INSERT INTO {$p}options (option_name, option_value, autoload) VALUES ('bench_posts', '$total', 'off')" );

if ( 'lang' === $model ) {
	// The same column and index as lang_install().
	q(
		"ALTER TABLE {$p}posts
			ADD COLUMN post_locale varchar(20) NOT NULL DEFAULT '',
			ADD KEY type_status_locale_date (post_type, post_status, post_locale, post_date, ID)"
	);
	q( "INSERT INTO {$p}options (option_name, option_value, autoload) VALUES ('lang_db_version', '1', 'on')" );
}

/**
 * qTrad language code of a locale: es_ES is es.
 */
function qtrad_code( $locale ) {
	return substr( $locale, 0, 2 );
}

if ( 'qtrad' === $model ) {
	// The settings a site saves under Settings > Languages, with "Hide posts
	// that have no translation" on, so listings are filtered by language.
	$codes   = array_map( 'qtrad_code', $locales );
	$options = array(
		'qtranslate_enabled_languages' => serialize( $codes ),
		'qtranslate_default_language'  => $codes[0],
		'qtranslate_hide_untranslated' => '1',
		'qtrad_slugs_present'          => '1',
	);
	foreach ( $options as $name => $value ) {
		q( "INSERT INTO {$p}options (option_name, option_value, autoload) VALUES (" . esc( $name ) . ', ' . esc( $value ) . ", 'on')" );
	}
}

if ( 'table' === $model ) {
	// A custom-table model: every translatable post has a row, with a group ID
	// even when it has no translations.
	q(
		"CREATE TABLE {$p}translations (
			translation_id bigint unsigned NOT NULL AUTO_INCREMENT,
			element_type varchar(60) NOT NULL,
			element_id bigint unsigned NOT NULL,
			group_id bigint unsigned NOT NULL,
			locale varchar(20) NOT NULL,
			PRIMARY KEY (translation_id),
			UNIQUE KEY element (element_type, element_id),
			KEY group_locale (group_id, locale),
			KEY locale (locale)
		) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci"
	);
}

// 2. Terms: categories and, in the taxonomy model, languages.
$terms = new Batch( "{$p}terms", array( 'term_id', 'name', 'slug', 'term_group' ) );
$tt    = new Batch( "{$p}term_taxonomy", array( 'term_taxonomy_id', 'term_id', 'taxonomy', 'description', 'parent', 'count' ) );
$tr    = new Batch( "{$p}term_relationships", array( 'object_id', 'term_taxonomy_id', 'term_order' ) );
$trans = 'table' === $model ? new Batch( "{$p}translations", array( 'element_type', 'element_id', 'group_id', 'locale' ) ) : null;

$term_id    = 1;
$categories = array();
$counts     = array();
$tt_rows    = array();

$terms->add( array( $term_id, 'Uncategorized', 'uncategorized', 0 ) );
$tt_rows[ $term_id ] = array( $term_id, $term_id, 'category', '', 0 );
$counts[ $term_id ]  = 0;

for ( $i = 1; $i <= 30; $i++ ) {
	++$term_id;
	$categories[]        = $term_id;
	$terms->add( array( $term_id, "Category $i", "category-$i", 0 ) );
	$tt_rows[ $term_id ] = array( $term_id, $term_id, 'category', '', 0 );
	$counts[ $term_id ]  = 0;
}

$lang_terms = array();
if ( in_array( $model, array( 'taxonomy', 'onepost' ), true ) ) {
	foreach ( $locales as $locale ) {
		++$term_id;
		$lang_terms[ $locale ] = $term_id;
		$terms->add( array( $term_id, $locale, strtolower( $locale ), 0 ) );
		$tt_rows[ $term_id ] = array( $term_id, $term_id, 'wp_language', '', 0 );
		$counts[ $term_id ]  = 0;
	}
}

// 3. Posts, in translation groups. Every group has a post in the default
// language; each other language is added with a 50% chance.
mt_srand( 42 + $total + $num_langs );

$post_columns = array( 'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'guid', 'post_type' );
if ( 'lang' === $model ) {
	$post_columns[] = 'post_locale';
}

$posts = new Batch( "{$p}posts", $post_columns );
$meta  = new Batch( "{$p}postmeta", array( 'post_id', 'meta_key', 'meta_value' ) );

$words   = explode( ' ', 'lorem ipsum dolor sit amet consectetur adipiscing elit sed do eiusmod tempor incididunt ut labore et dolore magna aliqua enim ad minim veniam quis nostrud exercitation ullamco laboris nisi aliquip ex ea commodo consequat' );
$base_ts = strtotime( '2021-01-01 00:00:00' );
$span    = 5 * 365 * 86400;
$id      = 0;
$group   = 0;
$groups  = 0;

while ( $id < $total ) {
	++$group;
	$members = array( $default );
	foreach ( array_slice( $locales, 1 ) as $locale ) {
		if ( mt_rand( 0, 1 ) ) {
			$members[] = $locale;
		}
	}
	$members   = array_slice( $members, 0, $total - $id );
	$post_type = mt_rand( 1, 100 ) <= 85 ? 'post' : 'page';
	$ts        = $base_ts + (int) ( $span * $id / $total );
	$cats      = array( $categories[ mt_rand( 0, 29 ) ] );
	if ( mt_rand( 1, 100 ) <= 30 ) {
		$cats[] = $categories[ mt_rand( 0, 29 ) ];
	}
	$cats     = array_unique( $cats );
	$featured = mt_rand( 1, 100 ) <= 10 ? '1' : '0';
	$linked   = count( $members ) > 1;

	$group_tt = 0;
	if ( $linked ) {
		++$groups;
		// Drawn in every model, so all models consume the same random numbers.
		$uuid = sprintf( 'translation-%08x-%04x-4%03x-%04x-%012x', $group, mt_rand( 0, 0xffff ), mt_rand( 0, 0xfff ), mt_rand( 0x8000, 0xbfff ), mt_rand() );
		if ( in_array( $model, array( 'lang', 'taxonomy', 'postmeta' ), true ) ) {
			++$term_id;
			$group_tt = $term_id;
			$terms->add( array( $term_id, $uuid, $uuid, 0 ) );
			$tt_rows[ $term_id ] = array( $term_id, $term_id, 'wp_translation_group', '', 0 );
			$counts[ $term_id ]  = count( $members );
		}
	}

	$variants = array();

	foreach ( $members as $k => $locale ) {
		++$id;
		$roll   = mt_rand( 1, 100 );
		$status = $roll <= 90 ? 'publish' : ( $roll <= 98 ? 'draft' : 'pending' );
		$date   = gmdate( 'Y-m-d H:i:s', $ts + $k * 3600 );
		$title  = ucfirst( implode( ' ', array_map( fn() => $words[ mt_rand( 0, count( $words ) - 1 ) ], range( 1, 6 ) ) ) ) . " $id";
		$body   = '<!-- wp:paragraph --><p>' . implode( ' ', array_map( fn() => $words[ mt_rand( 0, count( $words ) - 1 ) ], range( 1, 80 ) ) ) . '</p><!-- /wp:paragraph -->';
		$views  = mt_rand( 0, 100000 );

		if ( in_array( $model, array( 'onepost', 'qtrad' ), true ) ) {
			// Written below, once every language of the group is known.
			$variants[ $locale ] = compact( 'id', 'status', 'date', 'title', 'body', 'views' );
			continue;
		}

		$row    = array( $id, 1, $date, $date, $body, $title, '', $status, "post-$id", '', '', $date, $date, '', "http://localhost/?p=$id", $post_type );
		if ( 'lang' === $model ) {
			$row[] = $locale;
		}
		$posts->add( $row );

		$meta->add( array( $id, 'featured', $featured ) );
		$meta->add( array( $id, 'views', $views ) );
		$meta->add( array( $id, '_edit_last', '1' ) );

		if ( 'postmeta' === $model ) {
			$meta->add( array( $id, '_post_locale', $locale ) );
		}

		if ( 'post' === $post_type ) {
			foreach ( $cats as $cat ) {
				$tr->add( array( $id, $cat, 0 ) );
				++$counts[ $cat ];
			}
		}

		if ( 'taxonomy' === $model ) {
			$tr->add( array( $id, $lang_terms[ $locale ], 0 ) );
			++$counts[ $lang_terms[ $locale ] ];
		}
		if ( $group_tt ) {
			$tr->add( array( $id, $group_tt, 0 ) );
		}
		if ( $trans ) {
			$trans->add( array( 'post_' . $post_type, $id, $group, $locale ) );
		}
	}

	if ( $variants ) {
		// The post keeps the ID, title, status and date of the default language.
		$source  = $variants[ $default ];
		$sid     = $source['id'];
		$title   = $source['title'];
		$content = '<!-- wp:bench/variants {"source":"' . $default . '"} -->';
		if ( 'qtrad' === $model ) {
			// The same strings the plugin writes: every language between comment
			// markers, and the list of languages with text.
			$title   = '';
			$content = '';
			ksort( $variants ); // The plugin's order: the default language, then by native name.
			$variants = array( $default => $source ) + $variants;
			foreach ( $variants as $locale => $v ) {
				$code     = qtrad_code( $locale );
				$title   .= "<!--:$code-->{$v['title']}<!--:-->";
				$content .= "<!--:$code-->{$v['body']}<!--:-->";
				if ( $locale !== $default ) {
					$meta->add( array( $sid, "qtranslate_slug_$code", "post-{$v['id']}" ) );
				}
			}
			$meta->add( array( $sid, '_qtrad_available_languages', '|' . implode( '|', array_map( 'qtrad_code', array_keys( $variants ) ) ) . '|' ) );
		}
		foreach ( 'onepost' === $model ? $variants : array() as $locale => $v ) {
			$content .= str_replace( array( '<!-- wp:paragraph -->', '<p>' ), array( '<!-- wp:paragraph {"lang":"' . $locale . '"} -->', '<p lang="' . $locale . '">' ), $v['body'] );
			$tr->add( array( $sid, $lang_terms[ $locale ], 0 ) );
			++$counts[ $lang_terms[ $locale ] ];
			if ( $locale !== $default ) {
				$meta->add( array( $sid, "_title_$locale", $v['title'] ) );
				$meta->add( array( $sid, "_slug_$locale", "post-{$v['id']}" ) );
			}
		}
		if ( 'onepost' === $model ) {
			$content .= '<!-- /wp:bench/variants -->';
		}

		$posts->add( array( $sid, 1, $source['date'], $source['date'], $content, $title, '', $source['status'], "post-$sid", '', '', $source['date'], $source['date'], '', "http://localhost/?p=$sid", $post_type ) );
		$meta->add( array( $sid, 'featured', $featured ) );
		$meta->add( array( $sid, 'views', $source['views'] ) );
		$meta->add( array( $sid, '_edit_last', '1' ) );
		if ( 'post' === $post_type ) {
			foreach ( $cats as $cat ) {
				$tr->add( array( $sid, $cat, 0 ) );
				++$counts[ $cat ];
			}
		}
	}
}

foreach ( $tt_rows as $tid => $row ) {
	$row[] = $counts[ $tid ];
	$tt->add( $row );
}

foreach ( array_filter( array( $posts, $meta, $terms, $tt, $tr, $trans ) ) as $batch ) {
	$batch->flush();
}

q( 'COMMIT' );
q( "ANALYZE TABLE {$p}posts, {$p}postmeta, {$p}terms, {$p}term_taxonomy, {$p}term_relationships" . ( $trans ? ", {$p}translations" : '' ) );

printf( "%s: %d posts, %d translation groups, %d languages, model %s (%.1fs)\n", $db, $id, $groups, $num_langs, $model, microtime( true ) - $start );
