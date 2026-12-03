<?php

/** Isolated real MediaWiki DB + save-hook integration; no production DB is used. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Api\ApiMain;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\Bibliography\DailyAudit;
use MediaWiki\WikiMap\WikiMap;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = ReferenceIndex::database();
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/bibliography.sql' );
check( ReferenceIndex::available( $db ), 'Real index schema installed in disposable database' );

$user = User::newSystemUser( 'WD bibliography test', [ 'steal' => false ] );
check( $user !== null, 'Test author exists' );
$factory = $services->getWikiPageFactory();
$lookup = $services->getRevisionLookup();
$flush = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$save = static function ( Title $title, string $text ) use ( $factory, $user, $lookup, $flush ): RevisionRecord {
	$updater = $factory->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture saved: ' . $title->getPrefixedText() );
	$flush();
	return $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
};

$debate = $language === 'fr' ?
	'{{Débat|bibliographie-pour={{Référence bibliographique pour|auteurs=Émile Durkheim|ouvrage=Le Suicide|édition=PUF|numéro=7|date=1960|page=12}}}}' :
	'{{Debate|pro-bibliography={{Pro bibliographical reference|authors=Émile Durkheim|work=Le Suicide|publisher=PUF|issue=7|date=1960|page=12}}}}';
$quote = $language === 'fr' ?
	'{{Argument|citations={{Citation|auteurs=Émile Durkheim|ouvrage=Le Suicide|édition=PUF|numéro=7|date=1960|page=40|citation=SECRET TEST}}}}' :
	'{{Argument|quotes={{Quote|authors=Émile Durkheim|work=Le Suicide|publisher=PUF|issue=7|date=1960|page=40|quote=SECRET TEST}}}}';

$firstTitle = Title::newFromText( 'WD bibliography first' );
$secondTitle = Title::newFromText( 'WD bibliography second' );
$first = $save( $firstTitle, $debate );
$second = $save( $secondTitle, $quote );
$expected = [ [ 'authors' => 'Émile Durkheim', 'work' => 'Le Suicide', 'number' => '7', 'publisher' => 'PUF', 'date' => '1960' ] ];
same( $expected, ReferenceIndex::search( 'emile suic', 'work', $user ),
	'Automatic post-save indexing, accent-insensitive search and cross-page deduplication' );
same( [], ReferenceIndex::search( 'SECRET TEST', 'work', $user ), 'Quote contents never searchable' );
same( [], ReferenceIndex::search( 'Le Suicide', 'article', $user ), 'Work-only result is not an article' );

// Exercise the real registered API module, not only its underlying index.
$apiSearch = static function ( array $params ): array {
	$api = new ApiMain( new FauxRequest( $params + [
		'action' => 'wikidebatesbibliography', 'format' => 'json', 'formatversion' => 2,
	] ) );
	$api->execute();
	return $api->getResult()->getResultData(
		[ 'wikidebatesbibliography', 'results' ], [ 'Strip' => 'all' ]
	);
};
same( $expected, $apiSearch( [ 'q' => 'Le Suicide', 'field' => 'work' ] ),
	'Registered bibliography API returns suggestions' );
same( $expected, $apiSearch( [ 'q' => 'Le Suicide' ] ),
	'Registered bibliography API defaults to work' );
same( [], $apiSearch( [ 'q' => 'Le Suicide', 'field' => 'article' ] ),
	'Registered bibliography API returns an empty article list' );

// Check real ResourceLoader registrations so an unknown dependency cannot
// silently prevent the JavaScript from ever reaching the browser.
$loader = $services->getResourceLoader();
foreach ( [ 'ext.wikidebates.bibliography', 'ext.wikidebates.argumentRename' ] as $name ) {
	$module = $loader->getModule( $name );
	check( $module !== null, 'Registered ResourceLoader module: ' . $name );
	foreach ( $module->getDependencies() as $dependency ) {
		check( $loader->isModuleRegistered( $dependency ), 'Registered dependency: ' . $name . ' -> ' . $dependency );
	}
}
echo "OK: $language registered bibliography API and ResourceLoader dependencies\n";


$second = $save( $secondTitle, str_replace( '1960', '1990', $quote ) );
$editions = array_column( ReferenceIndex::search( 'Le Suicide', 'work', $user ), 'date' );
sort( $editions );
same( [ '1960', '1990' ], $editions, 'Different editions remain selectable after an edit' );
$save( $firstTitle, '{{Argument}}' );
$expected[0]['date'] = '1990';
same( $expected, ReferenceIndex::search( 'Le Suicide', 'work', $user ), 'Last occurrence of removed edition disappears' );

// Simulate a visibility change BEFORE its deferred cleanup executes: the live
// revision join itself must prevent an indexed hidden revision from leaking.
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $second->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [], ReferenceIndex::search( 'Le Suicide', 'work', $user ), 'Hidden source filtered even with stale rows' );
$db->update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $second->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( $expected, ReferenceIndex::search( 'Le Suicide', 'work', $user ), 'Visible source remains available' );

$save( $secondTitle, '{{Argument}}' );
same( [], ReferenceIndex::search( 'Le Suicide', 'work', $user ), 'Final deleted reference disappears after save' );
echo "OK: $language live database index, automatic updates, deduplication, edition identity and visibility\n";


// The exact index keeps every URL variant, but suggestions group them.
// Two variants on one page count as one source page, and other editions
// remain separate. A missing link must not make an otherwise unique link
// unusable; different links must never be chosen arbitrarily.
$linkParam = $language === 'fr' ? 'lien' : 'link';
$withLink = static fn ( string $url ): string => str_replace(
	'|date=1960', '|' . $linkParam . '=' . $url . '|date=1960', $quote
);
$urlA = 'https://example.test/edition-a';
$urlB = 'https://example.test/edition-b';
$save( $firstTitle, $withLink( $urlA ) );
$save( $secondTitle, $withLink( $urlB ) );
$baseFields = [ 'authors' => 'Émile Durkheim', 'work' => 'Le Suicide',
	'number' => '7', 'publisher' => 'PUF', 'date' => '1960' ];
same( [ $baseFields ], ReferenceIndex::search( 'Le Suicide', 'work', $user ),
	'One suggestion for identical metadata with different links, no arbitrary link' );
$save( $secondTitle, $quote );
same( [ $baseFields + [ 'link' => $urlA ] ], ReferenceIndex::search( 'Le Suicide', 'work', $user ),
	'The sole observed link can still be reused' );
$other = str_replace( '1960', '1990', $withLink( $urlB ) );
$save( $secondTitle, $other );
$found = ReferenceIndex::search( 'Le Suicide', 'work', $user );
$byDate = array_column( $found, null, 'date' );
same( $urlA, $byDate['1960']['link'] ?? null, 'First edition link' );
same( $urlB, $byDate['1990']['link'] ?? null, 'Second edition link' );
same( 2, count( $found ), 'Distinct editions not combined by link grouping' );
echo "OK: $language link-independent suggestion identity and preservation of distinct editions\n";


// The daily report reads the current index, without saving any wiki page.
$second = $save( $secondTitle, $withLink( $urlB ) );
$work = sys_get_temp_dir() . '/wd-daily-bibliography-' . bin2hex( random_bytes( 8 ) );
mkdir( $work, 0700 );
try {
	( static function (): void {
		require_once __DIR__ . '/../maintenance/DailyBibliographyAudit.php';
	} )();
	$command = new DailyBibliographyAudit();
	$command->setOption( 'output', $work . '/first.json' );
	$command->execute();
	$firstReport = json_decode( file_get_contents( $work . '/first.json' ), true, 512, JSON_THROW_ON_ERROR );
	same( 2, $firstReport['statistics']['distinct_references'], 'Exact URL variants remain in index' );
	same( 1, $firstReport['statistics']['by_kind']['link_only']['current'], 'Daily report finds same metadata with two links' );
	same( 2, $firstReport['statistics']['pages_with_indexed_references'], 'Daily report counts pages, not occurrences' );
	$command = new DailyBibliographyAudit();
	$command->setOption( 'previous', $work . '/first.json' );
	$command->setOption( 'output', $work . '/second.json' );
	$command->execute();
	$secondReport = json_decode( file_get_contents( $work . '/second.json' ), true, 512, JSON_THROW_ON_ERROR );
	same( 0, $secondReport['statistics']['new_or_changed_findings'], 'Identical day not reported twice' );
	same( [], $secondReport['references'], 'No unchanged metadata copied into delta' );
	same( $second->getId(), $lookup->getRevisionByTitle( $secondTitle, 0, IDBAccessObject::READ_LATEST )->getId(),
		'Daily maintenance creates no page revisions' );

	// Hide a revision but leave its derived row deliberately stale.
	$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
		[ 'rev_id' => $second->getId() ], __METHOD__ );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$hiddenAudit = ReferenceIndex::auditRecords();
	$hiddenReport = DailyAudit::report( $hiddenAudit['references'], WikiMap::getCurrentWikiId(), $language, $secondReport );
	same( 1, $hiddenReport['statistics']['distinct_references'], 'Current visibility join excludes stale hidden record' );
	same( 1, $hiddenReport['statistics']['removed_references'], 'No longer public identity removed from daily inventory' );
	check( !str_contains( json_encode( $hiddenReport, JSON_UNESCAPED_SLASHES ), $urlB ),
		'Hidden metadata not copied from baseline' );
	$db->update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $second->getId() ], __METHOD__ );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	echo "OK: $language live daily bibliography audit, no writes, baseline delta and hidden row exclusion\n";
} finally {
	foreach ( glob( $work . '/*.json' ) as $file ) {
		unlink( $file );
	}
	rmdir( $work );
}


// Actual index searches use a complete primary-title block, even if a
// query containing an author omits a compatible competing edition.
$literalQuote = static function ( array $fields ) use ( $language ): string {
	$mapping = ReferenceExtractor::config( $language )['fields'];
	$params = [];
	foreach ( $fields as $key => $value ) {
		$params[] = $mapping[$key][0] . '=' . $value;
	}
	return ( $language === 'fr' ? '{{Argument|citations={{Citation|' : '{{Argument|quotes={{Quote|' ) .
		implode( '|', $params ) . '}}}}';
};
$fixture = static function ( string $name, array $fields ) use ( $save, $literalQuote ): RevisionRecord {
	return $save( Title::newFromText( 'WD bibliography compatibility ' . $name ), $literalQuote( $fields ) );
};
$base = [ 'authors' => 'Ada Compatibility', 'work' => 'WD Compatible book',
	'publisher' => 'Fixture Press', 'date' => '2000' ];
$full = $base + [ 'place' => 'Paris' ];
$fixture( 'incomplete', $base + [ 'link' => $urlA ] );
$fixture( 'complete', $full + [ 'link' => $urlB ] );
$expected = [ 'authors' => 'Ada Compatibility', 'work' => 'WD Compatible book',
	'publisher' => 'Fixture Press', 'place' => 'Paris', 'date' => '2000' ];
same( [ $expected ], ReferenceIndex::search( 'WD Compatible book', 'work', $user ),
	'Full title query prefers the richer observed reference without a conflicting URL' );
same( [ $expected ], $apiSearch( [ 'q' => 'Ada Compatibility', 'field' => 'work' ] ),
	'Non-title API query verifies the complete title block' );

$peer = $fixture( 'competing', array_diff_key( $base, [ 'authors' => true ] ) + [ 'place' => 'Rome' ] );
same( 2, count( ReferenceIndex::search( 'Ada Compatibility', 'work', $user ) ),
	'Competing peer outside the author query prevents an ambiguous grouping' );
same( 3, count( ReferenceIndex::search( 'WD Compatible book', 'work', $user ) ),
	'Full-title search also keeps all competing observed references' );

// The second lookup must not disclose a hidden competing peer, even if
// its exact index row has not yet been removed.
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $peer->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [ $expected ], ReferenceIndex::search( 'Ada Compatibility', 'work', $user ),
	'Hidden competing peer does not influence public suggestions' );
$db->update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $peer->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );

$article = [ 'article' => 'WD Article compatibility', 'work' => 'Fixture journal',
	'date' => '2023-08-10', 'link' => 'https://example.test/article/compatibility' ];
$fixture( 'article partial', $article );
$fixture( 'article full', $article + [ 'authors' => 'Ada Article' ] );
$found = $apiSearch( [ 'q' => 'WD Article compatibility', 'field' => 'article' ] );
same( 1, count( $found ), 'Shared document URL and other matching metadata identify a missing author' );
same( 'Ada Article', $found[0]['authors'] ?? null, 'Richer observed article suggested' );
same( $article['link'], $found[0]['link'] ?? null, 'Shared unique observed document URL retained' );

$generic = array_replace( $article, [ 'article' => 'WD Generic URL fixture', 'link' => 'https://example.test/' ] );
$fixture( 'generic partial', $generic );
$fixture( 'generic full', $generic + [ 'authors' => 'Ada Generic' ] );
same( 2, count( ReferenceIndex::search( 'WD Generic URL fixture', 'article', $user ) ),
	'A homepage is not sufficient evidence for subset absorption' );

$edition = [ 'authors' => 'Ada Editions', 'work' => 'WD Edition fixture', 'publisher' => 'Fixture Press' ];
$fixture( 'edition undated', $edition );
$fixture( 'edition old', $edition + [ 'date' => '2000' ] );
$fixture( 'edition new', $edition + [ 'date' => '2005' ] );
same( 3, count( ReferenceIndex::search( 'WD Edition fixture', 'work', $user ) ),
	'Missing date cannot bridge two editions' );

$date = [ 'authors' => 'Ada Dates', 'work' => 'WD Equivalent date fixture',
	'date' => $language === 'fr' ? '4 mars 2000' : 'March 4, 2000' ];
$fixture( 'date literal', $date + [ 'link' => $urlA ] );
$fixture( 'date ISO', array_replace( $date, [ 'date' => '2000-03-04', 'link' => $urlB ] ) );
$found = ReferenceIndex::search( 'WD Equivalent date fixture', 'work', $user );
same( 1, count( $found ), 'Unambiguous complete dates group on the real database' );
check( in_array( $found[0]['date'], [ $date['date'], '2000-03-04' ], true ) &&
	!isset( $found[0]['link'] ), 'Observed date spelling and no arbitrary URL' );

// Verify a secondary lookup that exceeds its row cap cannot certify
// completeness. The initial author query still returns only two rows.
$cappedBase = [ 'authors' => 'Ada Cap', 'work' => 'WD Capped title', 'publisher' => 'Fixture Press', 'date' => '2000' ];
$fixture( 'cap partial', $cappedBase );
$fixture( 'cap full', $cappedBase + [ 'place' => 'Paris' ] );
$many = [];
for ( $i = 1; $i <= 500; $i++ ) {
	$many[] = $literalQuote( [ 'work' => 'WD Capped title unrelated ' . $i ] );
}
// Construct one canonical Argument containing 500 literal quote templates.
$prefix = $language === 'fr' ? '{{Argument|citations=' : '{{Argument|quotes=';
$nested = array_map( static fn ( string $text ): string => substr( $text, strlen( $prefix ), -2 ), $many );
$save( Title::newFromText( 'WD bibliography compatibility cap rows' ), $prefix . implode( "\n", $nested ) . '}}' );
same( 2, count( ReferenceIndex::search( 'Ada Cap', 'work', $user ) ),
	'Cap on the auxiliary title lookup leaves original suggestions separate' );
echo "OK: $language live complete-title suggestion grouping, hidden competitors, document URL evidence and bounded lookups\n";


// The real API keeps article identity separate from its publication name.
$journal = 'WD Publication fixture';
$articleA = [
	'authors' => 'Ada Journal Author', 'article' => 'WD First journal article',
	'work' => $journal, 'publisher' => 'Press A', 'date' => '2020',
	'number' => '4', 'volume' => '7', 'link' => 'https://example.test/story-a',
];
$articleB = [
	'authors' => 'Bob Journal Author', 'article' => 'WD Second journal article',
	'work' => $journal, 'publisher' => 'Press B', 'date' => '2021',
	'number' => '9', 'link' => 'https://example.test/story-b',
];
$firstArticle = $fixture( 'publication story a', $articleA );
$secondArticle = $fixture( 'publication story b', $articleB );
same( [ [ 'work' => $journal ] ], $apiSearch( [ 'q' => $journal, 'field' => 'work' ] ),
	'One publication name in the work field regardless of article editions or links' );
same( [], $apiSearch( [ 'q' => 'Ada Journal Author', 'field' => 'work' ] ),
	'Article author does not produce a publication-name match' );
same( [], $apiSearch( [ 'q' => 'WD First journal article', 'field' => 'work' ] ),
	'Article title does not produce a publication-name match' );
$found = $apiSearch( [ 'q' => 'WD First journal article', 'field' => 'article' ] );
same( 1, count( $found ), 'Article field returns the original full reference' );
$actual = $found[0];
ksort( $articleA );
ksort( $actual );
same( $articleA, $actual, 'Full article metadata including number, volume and link' );

// Existing visibility protection must also cover the name-only projection.
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => [ $firstArticle->getId(), $secondArticle->getId() ] ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [], ReferenceIndex::search( $journal, 'work', $user ), 'Hidden articles cannot expose their publication name' );
$db->update( 'revision', [ 'rev_deleted' => 0 ],
	[ 'rev_id' => [ $firstArticle->getId(), $secondArticle->getId() ] ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );

$book = [ 'authors' => 'Book Author', 'work' => $journal, 'publisher' => 'Independent Press', 'date' => '1995' ];
$fixture( 'publication homonym book', $book );
$found = $apiSearch( [ 'q' => $journal, 'field' => 'work' ] );
same( [ [ 'work' => $journal ], $book ], $found, 'Independent book sharing the name remains a full reference' );
echo "OK: $language real bibliography API separates article references, publication names and standalone editions\n";
