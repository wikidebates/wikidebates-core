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


require_once __DIR__ . '/../src/Search/TemplateMigration.php';
use MediaWiki\Extension\Wikidebates\Search\TemplateMigration;

$manifest = TemplateMigration::manifest();
same( 'frwikidebates', $manifest['wiki'], 'Audited wiki identity' );
same( 5, count( $manifest['templates'] ), 'Only five audited wrappers' );
$before = "<noinclude>Doc\n[[Category:Templates]]\n</noinclude>\n";
$after = "\n<noinclude>Interlanguage links</noinclude>\n";
$legacy = $before . "<includeonly>\n{{old logic}}\n</includeonly>" . $after;
$expected = [ 'page_id' => 123, 'revision_id' => 456,
	'sha256' => hash( 'sha256', $legacy ), 'mode' => 'section-bar' ];
$action = TemplateMigration::inspect( $expected, 123, 456, $legacy );
same( 'ready', $action['status'], 'Reviewed legacy source is eligible' );
same( $before . '<includeonly>{{#wksearch:section-bar}}</includeonly>' . $after,
	$action['new_source'], 'No byte outside includeonly changes' );
same( $legacy, $action['old_source'], 'Complete rollback source' );
same( 'already_migrated', TemplateMigration::inspect(
	$expected, 123, 457, $action['new_source']
)['status'], 'Already migrated template is a no-op' );
foreach ( [
	[ 124, 456, $legacy ],
	[ 123, 457, $legacy ],
	[ 123, 456, $legacy . ' changed' ],
	[ 123, 456, '<includeonly>a</includeonly><includeonly>b</includeonly>' ],
] as [ $id, $rev, $source ] ) {
	$refused = false;
	try {
		TemplateMigration::inspect( $expected, $id, $rev, $source );
	} catch ( RuntimeException $e ) {
		$refused = true;
	}
	same( true, $refused, 'Reject changed or ambiguous source before any write' );
}
foreach ( $manifest['templates'] as $expected ) {
	checkMigrationAdapter( TemplateMigration::adapter( $expected['mode'] ) );
}
function checkMigrationAdapter( string $adapter ): void {
	same( true, str_starts_with( $adapter, '{{#wksearch:' ), 'Only a native PHP wrapper' );
	same( false, str_contains( $adapter, '{{#ask:' ), 'No remaining semantic query in wrapper' );
}
echo "Search template migration contracts passed\n";
