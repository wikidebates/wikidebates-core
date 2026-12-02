<?php

// Standalone contract tests: php tests/search-portal-contract.php
require_once __DIR__ . '/../debatephp/src/MessageCatalog.php';
require_once __DIR__ . '/../src/Search/SearchCriteria.php';

use MediaWiki\Extension\Wikidebates\Search\SearchCriteria;

function same( $expected, $actual, string $label ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $label . ': ' . var_export( $actual, true ) );
	}
}

function invalid( callable $callback, string $label ): void {
	try {
		$callback();
	} catch ( InvalidArgumentException $e ) {
		return;
	}
	throw new RuntimeException( 'Accepted invalid ' . $label );
}

$fr = SearchCriteria::fromParams( [
	'type' => 'Débats',
	'rubriques' => 'Économie, Société',
	'mots-clés' => 'revenu, travail',
	'auteurs' => 'Jean-Paul Sartre, Simone de Beauvoir',
], 'fr' );

$base = '[[Category:Débats]]';
$keywords = '[[Mot-clé::revenu]][[Mot-clé::travail]]';
$authors = '[[Auteur::Jean-Paul Sartre]][[Auteur::Simone de Beauvoir]]';
same( $base . '[[Category:Économie]]' . $keywords . $authors . ' OR ' .
	$base . '[[Category:Société]]' . $keywords . $authors, $fr->condition( 'advanced' ), 'section OR' );
same( $base . '[[Category:Économie]][[Category:Société]]' . $keywords,
	$fr->condition( 'related' ), 'related historical omission of author' );
same( $base . '[[Category:Économie]][[Category:Société]]' . $keywords . $authors,
	$fr->condition( 'cloud' ), 'cloud section AND' );
same( $base, SearchCriteria::fromParams( [], 'fr' )->condition( 'advanced' ), 'empty filters' );
same( '[[Category:Arguments]][[Keyword::free speech]][[Author::J. S. Mill]]',
	SearchCriteria::fromParams( [ 'type' => 'Arguments', 'keywords' => 'free speech',
		'authors' => 'J. S. Mill' ], 'en' )->condition( 'advanced' ), 'English names' );
$expectedRelated = [ 'travail', 'économie' ];
sort( $expectedRelated, SORT_LOCALE_STRING );
same( $expectedRelated, SearchCriteria::related(
	[ 'travail', 'revenu', 'économie', 'travail', '' ], [ 'revenu' ] ), 'unique related values in legacy locale order' );
same( [ '10', '2' ], SearchCriteria::related( [ '2', '10' ], [] ), 'Legacy locale string ordering of numeric keywords' );
same( [ 'Recherche par mots-clés[type]' => 'Débats',
	'Recherche par mots-clés[mots-clés]' => 'travail,droits des femmes',
	'_run' => '' ], SearchCriteria::queryParams(
	'fr', 'Recherche par mots-clés', 'debates', [ 'travail', 'droits des femmes' ] ), 'old RunQuery parameters' );
same( 0, SearchCriteria::parseCount( '0' ), 'plain SMW count' );
same( 1, SearchCriteria::parseCount( [ 1, 'noparse' => true, 'isHTML' => true ] ), 'embedded integer count' );
same( 250, SearchCriteria::parseCount( [ '250', 'noparse' => true, 'isHTML' => true ] ), 'embedded string count' );
foreach ( [ '', 'error', [ 'error', 'isHTML' => true ], null ] as $output ) {
	$failed = false;
	try {
		SearchCriteria::parseCount( $output );
	} catch ( RuntimeException $e ) {
		$failed = true;
	}
	same( true, $failed, 'reject non-numeric count' );
}
same( [ 120, 300, 150, 200 ], SearchCriteria::cloudDimensions( 14 ), 'small cloud' );
same( [ 300, 600, 110, 200 ], SearchCriteria::cloudDimensions( 15 ), 'medium cloud start' );
same( [ 300, 600, 110, 200 ], SearchCriteria::cloudDimensions( 49 ), 'medium cloud end' );
same( [ 300, 1000, 110, 200 ], SearchCriteria::cloudDimensions( 50 ), 'large cloud' );
same( $fr->keywords, SearchCriteria::fromCloudContext( $fr->cloudContext(), 'fr' )->keywords,
	'context roundtrip' );
same( [ "liberté d'expression", 'C++', 'R & D', 'A & B' ], SearchCriteria::parseList(
	'liberté d&#39;expression,C++, R &amp; D, A & B' ), 'ordinary punctuation' );
foreach ( [ '+', '*', '~abc', '!abc', 'like:x', 'not:x', 'x]] OR [[Category:Arguments',
	'x&#93;&#93; OR &#91;&#91;y', 'x&amp;#93;', 'a::b', "x\nz", 'x|format=table' ] as $value ) {
	invalid( static fn () => SearchCriteria::parseList( $value ), $value );
}
invalid( static fn () => SearchCriteria::fromParams( [ 'type' => 'Other' ], 'fr' ), 'type' );
invalid( static fn () => SearchCriteria::fromCloudContext( '!!!', 'fr' ), 'cloud context' );
echo "Search portal contracts passed\n";
