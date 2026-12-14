<?php

/**
 * Read-only production search probe, to be required from the MediaWiki
 * maintenance eval command. Can run from a detached copy of this branch.
 * Compare the current retrieval to a bounded two-anchor experiment; neither
 * strategy writes to the wiki or changes the configured search engine.
 */

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\ArgumentCandidatePolarity;
use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDBAccessObject;

if ( PHP_SAPI !== 'cli' || !defined( 'MEDIAWIKI' ) ) {
	throw new RuntimeException( 'Run only inside MediaWiki maintenance CLI' );
}
foreach ( [ ArgumentCandidatePolarity::class, ArgumentCandidates::class ] as $class ) {
	$source = dirname( __DIR__ ) . '/src/' . substr( $class, strrpos( $class, '\\' ) + 1 ) . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $source;
	} elseif ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $source ) ) {
		throw new RuntimeException( 'A different candidate implementation has already been loaded' );
	}
}

$services = MediaWikiServices::getInstance();
$lang = $services->getContentLanguage()->getCode();
$queries = [
	'fr' => [
		'Le revenu de base améliore les conditions de vie',
		'Le nucléaire réduit les émissions de gaz à effet de serre',
		'La liberté d’expression doit être maximale',
		'Les restrictions de la liberté d’expression sont dangereuses',
	],
	'en' => [
		'Basic income improves living conditions',
		'Nuclear power reduces carbon emissions',
		'Freedom of speech should be unrestricted',
		'Basic income reduces poverty and inequalities',
	],
][$lang] ?? [];
if ( !$queries ) {
	throw new RuntimeException( 'The current candidate schema supports only fr and en' );
}
$category = ArgumentCategory::dbKey( $services->getMainConfig() );
$context = RequestContext::getMain();
$db = $services->getConnectionProvider()->getReplicaDatabase();
$engine = $services->getSearchEngineFactory()->create();
if ( !$engine instanceof \CirrusSearch\CirrusSearch ) {
	throw new RuntimeException( 'This experiment requires the existing CirrusSearch backend' );
}
$search = static function ( array $terms, int $limit, string $query ) use (
	$services, $lang, $context, $db, $category
): array {
	$start = hrtime( true );
	$searchNs = 0;
	$seen = [];
	$hits = [];
	$errors = 0;
	$rawCount = 0;
	foreach ( $terms as $term ) {
		$engine = $services->getSearchEngineFactory()->create();
		$engine->setNamespaces( [ NS_MAIN ] );
		$engine->setLimitOffset( $limit );
		$engine->setShowSuggestion( false );
		$before = hrtime( true );
		$set = ArgumentCandidates::resultSet( $engine->searchText( $term ) );
		$searchNs += hrtime( true ) - $before;
		if ( $set === null ) {
			$errors++;
			continue;
		}
		foreach ( array_slice( $set->extractResults(), 0, $limit ) as $hit ) {
			$rawCount++;
			$title = $hit->getTitle();
			if ( !$title || $title->isExternal() || $title->getNamespace() !== NS_MAIN ||
				isset( $seen[$title->getDBkey()] ) ) {
				continue;
			}
			$seen[$title->getDBkey()] = true;
			$score = ArgumentCandidates::titleScore( $query, $title->getText(), $lang );
			if ( $score > 0 ) {
				$hits[] = [ 'title' => $title, 'score' => $score ];
			}
		}
	}
	usort( $hits, static fn( array $a, array $b ): int => $b['score'] <=> $a['score'] );
	$valid = [];
	foreach ( $hits as $hit ) {
		if ( !ArgumentCategory::containsPage( $db, $hit['title']->getArticleID(), $category ) ) {
			continue;
		}
		// The production FR/EN forms use the same literal root argument model.
		$argument = ArgumentCandidates::resolveArgument(
			$context, $hit['title'], [ 'argumentTemplate' => 'Argument' ], IDBAccessObject::READ_NORMAL
		);
		if ( $argument['status'] !== 'argument' ||
			ArgumentCandidatePolarity::conflicts( $query, $argument['title']->getText(), $lang ) ) {
			continue;
		}
		$valid[] = [
			'title' => $argument['title']->getPrefixedText(),
			'score' => round( $hit['score'], 3 ),
		];
		if ( count( $valid ) === 5 ) {
			break;
		}
	}
	return [
		'requests' => count( $terms ), 'errors' => $errors, 'raw' => $rawCount,
		'unique' => count( $seen ), 'lexical' => count( $hits ),
		'search_ms' => round( $searchNs / 1e6, 1 ),
		'total_ms' => round( ( hrtime( true ) - $start ) / 1e6, 1 ),
		'results' => $valid,
	];
};

foreach ( $queries as $query ) {
	$base = ArgumentCandidates::searchTerm( $query, $lang, $category, true );
	$words = ArgumentCandidates::words( $query, $lang );
	usort( $words, static fn( string $a, string $b ): int => mb_strlen( $b, 'UTF-8' ) <=> mb_strlen( $a, 'UTF-8' ) );
	$anchors = array_slice( $words, 0, 2 );
	$targeted = array_map( static fn( string $word ): string => $base . ' intitle:' . $word, $anchors );
	// Alternate the order, then repeat; report raw measurements rather than
	// pretending one warm/cold sample is a distribution.
	foreach ( [ 'broad-first', 'targeted-first' ] as $round ) {
		$row = [ 'lang' => $lang, 'query' => $query, 'round' => $round, 'anchors' => $anchors ];
		if ( $round === 'broad-first' ) {
			$row['broad'] = $search( [ $base ], 30, $query );
			$row['targeted'] = $search( $targeted, 15, $query );
		} else {
			$row['targeted'] = $search( $targeted, 15, $query );
			$row['broad'] = $search( [ $base ], 30, $query );
		}
		echo json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
	}
}
