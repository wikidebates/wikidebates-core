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
