<?php

/** Isolated real MW 1.43 schema, hooks and reads without SMW. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\Extension\Wikidebates\Search\MetadataIndex;
use MediaWiki\Extension\Wikidebates\Search\SearchCriteria;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

check( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ), 'Metadata lab does not load SMW' );
$services = MediaWikiServices::getInstance();
$db = MetadataIndex::database();
$context = RequestContext::getMain();
$fsUser = User::newSystemUser( 'WD metadata test', [ 'steal' => false ] );
check( $fsUser !== null, 'Isolated writer' );
same( null, MetadataIndex::refresh( 1, $language ), 'No change before schema installation' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/bibliography.sql' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/page-metadata.sql' );
check( MetadataIndex::available( $db ), 'Shadow table installed' );

$names = SearchCriteria::names( $language );
$fr = $language === 'fr';
$debateRoot = $fr ? 'Débat' : 'Debate';
$keyword = $fr ? 'mots-clés' : 'keywords';
$author = $fr ? 'auteurs' : 'authors';
$work = $fr ? 'ouvrage' : 'work';
$slot = $fr ? 'références-bibliographiques' : 'bibliography';
$ref = $fr ? 'Référence bibliographique' : 'Bibliographical reference';
$webSlot = $fr ? 'références-sitographiques' : 'webliography';
$webRef = $fr ? 'Référence sitographique' : 'Web reference';
fsSave( 'Template:Argument', '<includeonly>[[Category:' . $names['arguments'] . ']]{{{sections|}}}</includeonly>' );
fsSave( 'Template:' . $debateRoot, '<includeonly>[[Category:' . $names['debates'] . ']]</includeonly>' );
$source = static fn ( string $name, string $key, string $book ): string =>
	'{{Argument|' . $keyword . '=' . $key . '|' . $slot . '={{' . $ref . '|' . $author .
	'=' . $name . '|' . $work . '=' . $book . '}}|' . $webSlot . '={{' . $webRef .
	'|' . $author . '=Web Person|page=An article, intact|site=Journal}}}}';
fsSave( 'WD meta one', $source( 'Émile, Ada, Ada', 'Science,0,Science', 'A book, intact' ) );
fsSave( 'WD meta two', $source( 'Émile', 'Science', 'A book, intact' ) );
fsSave( 'WD meta hidden', $source( 'Hidden Name', 'Secret', 'Hidden Book' ) );
fsSave( 'WD meta empty', '{{Argument}}' );
fsSave( 'WD meta debate', '{{' . $debateRoot . '|' . $keyword . '=Science}}' );
fsSave( 'WD meta alias', '#REDIRECT [[WD meta one]]' );
fsSave( 'WD meta unrelated', 'Other content' );
fsSave( 'WD meta partial', '{{Argument|' . $keyword . '=Other|' . $slot . '=dynamic {{Other}}}}' );
fsFlush();

$id = static fn ( string $name ): int => Title::newFromText( $name )->getArticleID();
$matches = static fn ( string $field, string $value, string $kind = 'arguments' ): array =>
	MetadataIndex::matchingIds( $context, $field, $value, $kind );
$suggest = static fn ( string $field, string $prefix, int $limit = 21 ): array =>
	MetadataIndex::suggest( $context, $field, $prefix, $limit );
same( [ 'Émile' ], $suggest( 'authors', 'emil' ), 'Case/accent-independent suggestions' );
same( [ 'A book, intact' ], $suggest( 'work', 'a book' ), 'Complete title with comma, deduplicated' );
same( [ 'An article, intact' ], $suggest( 'article', 'an article' ), 'Web page title is not a work title' );
same( [ 'Web Person' ], $suggest( 'authors', 'web' ), 'Authors of web references included' );
same( [ '0' ], $suggest( 'keywords', '0' ), 'Literal zero' );
same( [], $suggest( 'keywords', '' ), 'No full catalogue' );
same( [], $suggest( 'authors', '%' ), 'SQL wildcards are not executable' );
same( [ $id( 'WD meta one' ), $id( 'WD meta two' ) ], $matches( 'authors', 'Émile' ), 'Exact page-value lookup' );
same( [], $matches( 'authors', 'Emile' ), 'Exact lookup is not accent-folded identity' );
same( [ $id( 'WD meta debate' ) ], $matches( 'keywords', 'Science', 'debates' ), 'Page category is part of filter' );
same( 'complete:arguments', $db->newSelectQueryBuilder()->select( 'wpm_value' )->from( MetadataIndex::TABLE )
	->where( [ 'wpm_page' => $id( 'WD meta empty' ), 'wpm_field' => 0 ] )->caller( __METHOD__ )->fetchField(),
	'Empty projection has its own current observation marker' );
same( 'partial:arguments', $db->newSelectQueryBuilder()->select( 'wpm_value' )->from( MetadataIndex::TABLE )
	->where( [ 'wpm_page' => $id( 'WD meta partial' ), 'wpm_field' => 0 ] )->caller( __METHOD__ )->fetchField(),
	'Partial projection remains explicitly marked' );
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( MetadataIndex::TABLE )
	->where( [ 'wpm_page' => $id( 'WD meta alias' ) ] )->caller( __METHOD__ )->fetchField(),
	'Redirect never contributes metadata' );

// The old bibliography records are untouched by shadow refresh.
$editionBefore = ReferenceIndex::search( 'a book', 'work', $fsUser );
check( $editionBefore !== [], 'Existing edition index remains available' );
MetadataIndex::refresh( $id( 'WD meta one' ), $language );
same( $editionBefore, ReferenceIndex::search( 'a book', 'work', $fsUser ), 'No edition-index changes' );

$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_page' => $id( 'WD meta hidden' ) ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [], $suggest( 'authors', 'hidden' ), 'Visibility join rejects stale hidden metadata' );
same( [], $matches( 'keywords', 'Secret' ), 'Hidden source not found by exact lookup' );

$before = (int)$db->newSelectQueryBuilder()->select( 'page_latest' )->from( 'page' )
	->where( [ 'page_id' => $id( 'WD meta one' ) ] )->caller( __METHOD__ )->fetchField();
fsSave( 'WD meta one', $source( 'New Name', 'Different', 'New Book' ) );
fsFlush();
same( [ $id( 'WD meta two' ) ], $matches( 'authors', 'Émile' ), 'Old values removed on save' );
same( [ 'New Name' ], $suggest( 'authors', 'new' ), 'New values indexed automatically' );
// Force old revision in only the isolated derived table to prove that
// reads do not disclose the old snapshot even before deferred repair.
$db->update( MetadataIndex::TABLE, [ 'wpm_revision' => $before ],
	[ 'wpm_page' => $id( 'WD meta one' ) ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [], $suggest( 'authors', 'new' ), 'Stale revision cannot be read' );
MetadataIndex::refresh( $id( 'WD meta one' ), $language );
same( [ 'New Name' ], $suggest( 'authors', 'new' ), 'Refresh reads current revision' );
fsSave( 'WD meta one', '#REDIRECT [[WD meta two]]' );
fsFlush();
same( [], $suggest( 'authors', 'new' ), 'Redirect conversion removes previous values' );
echo "OK: shadow metadata index ($language, " . $db->getType() . ")\n";


// Native query comparison: no SMW, no parser-function switch.
foreach ( [
	[ 'WD facet alpha', 'Ada', 'wd-common, wd-shared, wd-one', [ 'WD Section A', 'WD Section B' ] ],
	[ 'WD facet beta', 'Grace', 'wd-common, wd-shared, wd-two', [ 'WD Section A' ] ],
	[ 'WD facet gamma', 'Ada', 'wd-common, wd-three', [ 'WD Section B' ] ],
	[ 'WD facet delta', 'Ada', 'wd-four', [ 'WD Section A', 'WD Section B' ] ],
] as [ $title, $person, $keywords, $sections ] ) {
	$categories = implode( '', array_map( static fn ( string $section ): string =>
		'[[Category:' . $section . ']]', $sections ) );
	fsSave( $title, substr( $source( $person, $keywords, 'WD source' ), 0, -2 ) .
		'|sections=' . $categories . '}}' );
}
fsFlush();
$shadow = static function ( string $mode, array $params = [] ) use ( $context, $language ): array {
	return MetadataIndex::searchShadow( $context, SearchCriteria::fromParams( $params + [
		'type' => 'arguments', 'sections' => 'WD Section A, WD Section B', 'keywords' => 'wd-common',
		'authors' => 'Ada',
	], $language ), $mode );
};
$candidate = static function ( string $mode, array $params = [] ) use ( $context, $language ): array {
	return MetadataIndex::searchCandidate( $context, SearchCriteria::fromParams( $params + [
		'type' => 'arguments', 'sections' => 'WD Section A, WD Section B', 'keywords' => 'wd-common',
		'authors' => 'Ada',
	], $language ), $mode );
};
$compare = static function ( string $mode, array $params = [] ) use ( $shadow, $candidate ): array {
	$expected = $shadow( $mode, $params );
	$expected['coverage'] = null;
	$observed = $candidate( $mode, $params );
	same( $expected, $observed, 'Selective reader preserves audit result (except exact coverage counts)' );
	return $observed;
};
$titles = static fn ( array $result ): array => array_column( $result['pages'], 'title' );
$advanced = $shadow( 'advanced' );
same( [ 'WD facet alpha', 'WD facet gamma' ], $titles( $advanced ), 'Advanced OR sections, AND author and keyword' );
same( 2, $advanced['count'], 'No duplicate from both selected sections' );
same( 4, $advanced['coverage']['eligible'], 'Coverage independent of selected value matches' );
same( true, $advanced['current_complete_markers'], 'All scoped markers current and complete' );
same( false, $advanced['authoritative'], 'Shadow result not certified for production' );
same( [ 'WD facet alpha' ], $titles( $shadow( 'advanced', [ 'keywords' => 'wd-common, wd-shared' ] ) ),
	'All selected keywords required' );
same( [], $titles( $shadow( 'advanced', [ 'authors' => 'Ada, Grace' ] ) ), 'All selected authors required' );
same( [ 'WD facet alpha' ], $titles( $shadow( 'cloud' ) ), 'Cloud requires both selected sections' );
$related = $shadow( 'related', [ 'sections' => 'WD Section A' ] );
same( [ 'WD facet alpha', 'WD facet beta' ], $titles( $related ), 'Related ignores authors' );
same( [ 'wd-one' => 1, 'wd-shared' => 2, 'wd-two' => 1 ],
	array_column( $related['keywords'], 'pages', 'keyword' ), 'Keyword counts by distinct page, selected keywords excluded' );
same( [ 'WD facet alpha' ], $titles( $shadow( 'advanced', [ 'sections' => 'WD Section A' ] ) ),
	'Advanced section and author intersection' );
foreach ( [
	[ 'advanced', [] ],
	[ 'advanced', [ 'keywords' => 'wd-common, wd-shared' ] ],
	[ 'advanced', [ 'authors' => 'Ada, Grace' ] ],
	[ 'advanced', [ 'sections' => 'WD Section A' ] ],
	[ 'advanced', [ 'keywords' => '', 'authors' => '' ] ],
	[ 'advanced', [ 'sections' => '', 'keywords' => '', 'authors' => '' ] ],
	[ 'advanced', [ 'keywords' => 'nonexistent' ] ],
	[ 'advanced', [ 'keywords' => 'wd-common, wd-common', 'authors' => 'Ada, Ada' ] ],
	[ 'cloud', [] ],
	[ 'related', [ 'sections' => 'WD Section A' ] ],
	[ 'related', [ 'keywords' => '', 'authors' => 'Ada' ] ],
] as [ $mode, $params ] ) {
	$compare( $mode, $params );
}
// A missing marker outside the matching result must still prevent a
// complete observation, including for a search that has no indexed match.
$db->delete( MetadataIndex::TABLE, [ 'wpm_page' => $id( 'WD facet delta' ), 'wpm_field' => 0 ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( false, $compare( 'advanced' )['current_complete_markers'], 'Detect missing marker on nonmatching page' );
same( false, $compare( 'advanced', [ 'keywords' => 'nonexistent' ] )['current_complete_markers'],
	'Empty indexed match still checks the scope' );
MetadataIndex::refresh( $id( 'WD facet delta' ), $language );
same( true, $compare( 'advanced' )['current_complete_markers'], 'Nonmatching marker repaired' );
$db->delete( MetadataIndex::TABLE, [ 'wpm_page' => $id( 'WD facet gamma' ), 'wpm_field' => 0 ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$incomplete = $shadow( 'advanced' );
same( false, $incomplete['current_complete_markers'], 'Missing marker never certifies coverage' );
same( 1, $incomplete['coverage']['missing'], 'Report missing marker even if value rows still exist' );
MetadataIndex::refresh( $id( 'WD facet gamma' ), $language );
same( true, $shadow( 'advanced' )['current_complete_markers'], 'Refresh restores current marker' );
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_page' => $id( 'WD facet gamma' ) ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [ 'WD facet alpha' ], $titles( $shadow( 'advanced' ) ), 'Hidden source excluded even from broad SQL search' );
same( [ 'WD facet alpha' ], $titles( $compare( 'advanced' ) ), 'Hidden result excluded by selective search' );
same( true, $compare( 'advanced' )['current_complete_markers'], 'Hidden page does not invalidate public coverage' );
same( false, $compare( 'advanced', [ 'sections' => '', 'keywords' => 'Other', 'authors' => '' ] )['current_complete_markers'],
	'Partial marker detected even with selective lookup' );
echo "OK: native shadow search, coverage and keyword counts ($language, " . $db->getType() . ")\n";


// Native presentation model, no SMW/SRF. Use MediaWiki's own collation.
$collation = $services->getCollationFactory()->getCategoryCollation();
$window = \MediaWiki\Extension\Wikidebates\Search\MetadataSearchPresentation::resultWindow(
	$advanced['pages'], $collation );
same( 2, $window['total'], 'Native presentation count' );
same( [ 'WD facet alpha', 'WD facet gamma' ],
	array_column( array_merge( ...array_column( $window['groups'], 'pages' ) ), 'title' ),
	'Native grouped result window keeps the known result titles' );
same( null, $window['next'], 'No further-results link for a short result list' );
$synthetic = [];
for ( $i = 251; $i >= 1; $i-- ) {
	$synthetic[] = [ 'id' => $i, 'title' => sprintf( 'WD result %03d', $i ), 'revision' => $i ];
}
$first = \MediaWiki\Extension\Wikidebates\Search\MetadataSearchPresentation::resultWindow( $synthetic, $collation );
$second = \MediaWiki\Extension\Wikidebates\Search\MetadataSearchPresentation::resultWindow( $synthetic, $collation, 250 );
same( [ 251, 250, null ], [ $first['total'], $first['next'], $first['previous'] ], 'First 250-result window' );
same( [ 251, null, 0 ], [ $second['total'], $second['next'], $second['previous'] ], 'Final one-result window' );
same( [ 'WD result 251' ],
	array_column( array_merge( ...array_column( $second['groups'], 'pages' ) ), 'title' ), 'No skipped or repeated result' );
$cloud = \MediaWiki\Extension\Wikidebates\Search\MetadataSearchPresentation::cloud( $related['keywords'] );
same( [ 'wd-one' => 150.0, 'wd-shared' => 200.0, 'wd-two' => 150.0 ],
	array_map( 'floatval', array_column( $cloud['tags'], 'size', 'keyword' ) ), 'Native keyword sizes from actual indexed page counts' );
echo "OK: native result windows and keyword weights without SMW/SRF ($language)\n";
