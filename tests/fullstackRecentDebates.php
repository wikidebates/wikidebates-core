<?php

/** The real MediaWiki parser, revision history and SMW store in both languages. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_NO_SEMANTIC_REVISION_METADATA', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Extension\Wikidebates\RecentDebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check( $store instanceof \SMW\SQLStore\SQLStore && $store->setup( false ), 'Real SMW SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW ready in isolated database' );
same( [], $GLOBALS['smwgPageSpecialProperties'], 'Automatic SMW revision metadata is disabled' );
check( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticExtraSpecialProperties' ),
	'Page creator extension is not required' );
$fsUser = User::newSystemUser( 'WD recent debate writer', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
$human = $fsUser;
$robots = [];
foreach ( [ 'Wikirobot', 'ChatGPT', 'WD recent group robot' ] as $robotName ) {
	$robots[$robotName] = User::newSystemUser( $robotName, [ 'steal' => false ] );
	check( $robots[$robotName] !== null, 'Synthetic automated account' );
}
$services->getUserGroupManager()->addUserToGroup( $robots['WD recent group robot'], 'bot' );

$names = RecentDebatePortal::names( $language );
$prefix = $language === 'fr' ? 'Attribut:' : 'Property:';
$legacy = $language === 'fr' ? [ 'Contenu à afficher', 'Contenu supplémentaire' ] :
	[ 'Content to display', 'Additional content' ];
foreach ( [ $names['parent'], ...$legacy ] as $name ) {
	$type = $name === $names['parent'] ? 'Page' : ( $language === 'fr' ? 'Texte' : 'Text' );
	fsSave( $prefix . $name, $language === 'fr' ?
		'[[A le type::' . $type . ']]' : '[[Has type::' . $type . ']]' );
}
fsFlush();
$category = static fn ( string $key ): string => '[[Category:' . $names[$key] . ']]';
$parent = static fn ( array $parents ): string => '{{#set:' .
	implode( '|', array_map( static fn ( string $name ): string => $names['parent'] . '=' . $name, $parents ) ) . '}}';

// Dates are deliberately distinct even when the CI machine completes all edits in one second.
$save = static function ( string $name, string $text, string $time ): void {
	MWTimestamp::setFakeTime( $time );
	fsSave( $name, $text );
	fsFlush();
};
try {
	$save( 'WD Recent Alpha', $category( 'debates' ) . $parent( [ 'WD Recent Alpha' ] ), '20260101000000' );
	$save( 'WD Recent Beta', $category( 'debates' ) . $parent( [ 'WD Recent Beta' ] ), '20260102000000' );
	$save( 'WD Recent Gamma', $category( 'debates' ) . $parent( [ 'WD Recent Gamma' ] ), '20260103000000' );
	$save( 'WD Recent Argument 1', $category( 'arguments' ) . $parent( [ 'WD Recent Alpha', 'WD Recent Beta' ] ), '20260104000000' );
	$save( 'WD Recent Argument 2', $category( 'arguments' ) . $parent( [ 'WD Recent Beta' ] ), '20260105000000' );
	$save( 'WD Recent Argument 3', $category( 'arguments' ) . $parent( [ 'WD Recent Alpha' ] ), '20260106000000' );
	$save( 'WD Recent Unrelated', $parent( [ 'WD Recent Gamma' ] ), '20260107000000' );
	// A later bot edit to an existing human-edited argument must not either
	// remove it from the sample or promote it to the latest human modification.
	$fsUser = $robots['Wikirobot'];
	$save( 'WD Recent Argument 2', 'Robot typo fix ' . $category( 'arguments' ) . $parent( [ 'WD Recent Beta' ] ), '20260108000000' );
	$save( 'WD Recent Robot only 1', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260109000000' );
	$fsUser = $robots['ChatGPT'];
	$save( 'WD Recent Robot only 2', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260110000000' );
	$fsUser = $robots['WD recent group robot'];
	$save( 'WD Recent Robot only 3', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260111000000' );
	$fsUser = $human;
	$save( 'WD Recent Flagged robot', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260112000000' );
	// fsSave suppresses normal recentchanges writes; insert only the exact
	// public fixture row needed to exercise rc_bot independently of the group.
	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$flaggedTitle = Title::newFromText( 'WD Recent Flagged robot' );
	$flagged = $db->newSelectQueryBuilder()
		->select( [ 'rev_id', 'rev_page', 'rev_timestamp', 'rev_actor', 'rev_comment_id' ] )
		->from( 'revision' )->where( [ 'rev_page' => $flaggedTitle->getArticleID() ] )
		->caller( __METHOD__ )->fetchRow();
	check( $flagged !== false, 'Flagged revision exists' );
	$db->newInsertQueryBuilder()->insertInto( 'recentchanges' )->row( [
		'rc_timestamp' => $flagged->rev_timestamp, 'rc_actor' => $flagged->rev_actor,
		'rc_namespace' => NS_MAIN, 'rc_title' => $flaggedTitle->getDBkey(),
		'rc_comment_id' => $flagged->rev_comment_id, 'rc_cur_id' => $flagged->rev_page,
		'rc_this_oldid' => $flagged->rev_id, 'rc_bot' => 1,
	] )->caller( __METHOD__ )->execute();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
} finally {
	$fsUser = $human;
	MWTimestamp::setFakeTime( false );
}
$store->clear();
$subject = \SMW\DataItems\WikiPage::newFromTitle( Title::newFromText( 'WD Recent Alpha' ) );
foreach ( [ '_CDAT', '_MDAT', '_LEDT' ] as $key ) {
	same( [], $store->getPropertyValues( $subject, new \SMW\DataItems\Property( $key ) ),
		'No stored revision metadata: ' . $key );
}
$render = static function ( string $params ) use ( $services ): string {
	return $services->getParserFactory()->create()->parse(
		'{{#recentdebates:' . $params . '}}', Title::newFromText( 'WD recent portal output' ),
		ParserOptions::newFromAnon()
	)->getText();
};
$links = static function ( string $html ): array {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $doc );
	$result = [];
	foreach ( $xpath->query( '//ul[@class="wk-recent-debates-list"]/li/span[@class="hover-map"]/a' ) as $link ) {
		$result[] = $link->textContent;
	}
	return $result;
};
same( [ 'WD Recent Alpha', 'WD Recent Beta', 'WD Recent Gamma' ],
	$links( $render( 'modified|publish=no' ) ), 'Modified order uses the latest human edit even after a robot edit, and excludes bot-only pages' );
same( [ 'WD Recent Beta', 'WD Recent Alpha', 'WD Recent Gamma' ],
	$links( $render( 'active|publish=no' ) ), 'Active order counts human-edited pages, ignores named/group/flagged bots and preserves earlier human edits' );
$created = $render( 'created|publish=no' );
same( [ 'WD Recent Gamma', 'WD Recent Beta', 'WD Recent Alpha' ], $links( $created ), 'Actual first revisions determine creation order' );
check( str_contains( $created, 'WD recent debate writer' ), 'Public creation attribution' );
check( str_contains( $created, $language === 'fr' ? 'créé par' : 'created by' ), 'Localized creation wording' );
check( str_contains( $created, $language === 'fr' ? '3 janvier 2026' : '3 January 2026' ), 'Localized first-revision date' );
same( [ 'WD Recent Gamma' ], $links( $render( 'created|limit=1|publish=no' ) ), 'Optional result limit' );
same( [], $links( $render( 'created|view=extra' ) ), 'No empty expansion items' );
check( str_contains( $render( 'invalid' ), 'class="error"' ), 'Invalid mode fails visibly' );

// Make more than one preview window. These older pages must not change the
// three most recent creation results already checked above.
try {
	for ( $i = 1; $i <= 12; $i++ ) {
		$name = 'WD Recent older ' . $i;
		$save( $name, $category( 'debates' ) . $parent( [ $name ] ), sprintf( '202512%02d000000', $i ) );
	}
} finally {
	MWTimestamp::setFakeTime( false );
}
$store->clear();
require_once __DIR__ . '/benchmarks/RecentDebateSourceCandidate.php';
foreach ( [ 1, 5, 150, 250 ] as $limit ) {
	$timeline = [];
	foreach ( RecentDebatePortal::scanHumanSources( $services, $names ) as $key ) {
		$timeline[] = $key;
		if ( count( $timeline ) >= $limit ) {
			break;
		}
	}
	same( $timeline, \MediaWiki\Extension\Wikidebates\Tests\RecentDebateSourceCandidate::read( $services, $names, $limit ),
		'Diagnostic page-first candidate has exactly the same ordered sources' );
}
$buttonIds = static function ( string $html, string $mode ): string {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $doc );
	$button = $xpath->query( '//*[@data-recent-debates="' . $mode . '"]' )->item( 0 );
	check( $button !== null && !$button->hasAttribute( 'data-page' ), 'Direct native expansion button' );
	return $button->getAttribute( 'data-recent-debates-ids' );
};
foreach ( [ 'modified' => [ 5, 6 ], 'created' => [ 10, 15 ] ] as $mode => [ $initialSize, $extraSize ] ) {
	$full = $links( $render( $mode ) );
	$preview = $render( $mode . '|view=preview' );
	same( array_slice( $full, 0, $initialSize ), $links( $preview ), 'Direct preview window for ' . $mode );
	$ids = $buttonIds( $preview, $mode );
	$expected = array_slice( $full, $initialSize, $extraSize );
	$extra = $render( $mode . '|view=extra|ids=' . $ids );
	check( str_contains( $extra, 'wk-recent-debates-extra' ), 'Successful expansion marker' );
	same( $expected, $links( $extra ), 'Exact nonoverlapping expansion for ' . $mode );
	// Reverse the ID order to prove expansion is not a new sorted ranking.
	$reversed = implode( ',', array_reverse( explode( ',', $ids ) ) );
	same( array_reverse( $expected ), $links( $render( $mode . '|view=extra|ids=' . $reversed ) ),
		'Snapshot order retained for ' . $mode );
	$unrelated = Title::newFromText( 'WD Recent Unrelated' )->getArticleID();
	same( [], $links( $render( $mode . '|view=extra|ids=' . $unrelated ) ), 'Nondebate ID never rendered' );
}
$active = $render( 'active|view=preview' );
same( 5, count( $links( $active ) ), 'Active preview contains five results' );
check( !str_contains( $active, 'data-recent-debates' ), 'Active does not offer an expansion' );
check( str_contains( $render( 'modified|view=preview|ids=1' ), 'class="error"' ), 'IDs allowed only for extra view' );
check( str_contains( $render( 'active|view=extra|ids=1' ), 'class="error"' ), 'Active snapshot is invalid' );
check( str_contains( $render( 'created|view=extra|ids=1,1' ), 'class="error"' ), 'Duplicate IDs rejected' );

// The next normal parse/save removes the old published values. No full view,
// homepage preview or expansion generates these properties or adds a portal
// category to the homepage.
$published = 'WD Recent Published portal';
fsSave( $published, '{{#set:' . $legacy[0] . '=old preview|' . $legacy[1] . '=old extra}}' );
fsFlush();
foreach ( $legacy as $property ) {
	same( 1, count( fsValues( $published, $property ) ), 'Legacy property fixture exists' );
}
fsSave( $published, '{{#recentdebates:created}}' );
fsFlush();
foreach ( $legacy as $property ) {
	same( [], fsValues( $published, $property ), 'Native portal no longer publishes ' . $property );
}
$home = $services->getParserFactory()->create()->parse(
	'{{#recentdebates:modified|view=preview}}{{#recentdebates:active|view=preview}}{{#recentdebates:created|view=preview}}',
	Title::newFromText( 'WD Recent homepage' ), ParserOptions::newFromAnon()
);
check( !in_array( str_replace( ' ', '_', $names['category'] ), $home->getCategoryNames(), true ), 'No portal category on homepage' );
same( 20, count( $links( $home->getText() ) ), 'Three direct homepage previews' );
$separate = array_merge( $links( $render( 'modified|view=preview' ) ), $links( $render( 'active|view=preview' ) ) );
foreach ( [ [ 'modified', 'active' ], [ 'active', 'modified' ] ] as $modes ) {
	$actual = $services->getParserFactory()->create()->parse(
		implode( '', array_map( static fn ( string $mode ): string => '{{#recentdebates:' . $mode . '|view=preview}}', $modes ) ),
		Title::newFromText( 'WD Recent combined' ), ParserOptions::newFromAnon()
	);
	$expected = $modes[0] === 'modified' ? $separate : array_merge( array_slice( $separate, 5 ), array_slice( $separate, 0, 5 ) );
	same( $expected, $links( $actual->getText() ), 'Shared context preserves rankings in either order' );
	$recorded = [];
	foreach ( $actual->getLinkList( \MediaWiki\Parser\ParserOutputLinkTypes::LOCAL ) as $link ) {
		if ( $link['link']->getNamespace() === NS_MAIN ) {
			$recorded[$link['link']->getDBkey()] = $link['pageid'];
		}
	}
	foreach ( array_unique( $expected ) as $name ) {
		$key = Title::newFromText( $name )->getDBkey();
		check( !empty( $recorded[$key] ), 'Direct HTML records each debate link and page ID' );
	}
}

// Production FR can exhaust the first SQL batch before finding 250 distinct
// pages. Exercise the exact continuation predicates with small internal batches,
// including equal timestamps and multiple revisions of the same source.
try {
	$sameTime = '20260201000000';
	$save( 'WD Cursor first', $category( 'arguments' ) . $parent( [ 'WD Recent Alpha' ] ), $sameTime );
	$save( 'WD Cursor second', $category( 'arguments' ) . $parent( [ 'WD Recent Beta' ] ), $sameTime );
	$save( 'WD Cursor first', 'Repeat ' . $category( 'arguments' ) . $parent( [ 'WD Recent Alpha' ] ), $sameTime );
	$save( 'WD Cursor third', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), $sameTime );
} finally {
	MWTimestamp::setFakeTime( false );
}
$expectedSources = iterator_to_array( RecentDebatePortal::scanHumanSources( $services, $names ), false );
same( [ 'WD_Cursor_third', 'WD_Cursor_first', 'WD_Cursor_second' ],
	array_slice( $expectedSources, 0, 3 ), 'Equal timestamps sort by descending revision ID, one entry per page' );
check( count( $expectedSources ) > 10, 'Fixture exceeds small batches' );
foreach ( [ 1, 2, 5 ] as $batchSize ) {
	$actualSources = iterator_to_array( RecentDebatePortal::scanHumanSources( $services, $names, $batchSize ), false );
	same( $expectedSources, $actualSources, 'Timeline keyset pagination: batch ' . $batchSize );
	same( $expectedSources, \MediaWiki\Extension\Wikidebates\Tests\RecentDebateSourceCandidate::read(
		$services, $names, 250, $batchSize ), 'Page-first keyset pagination: batch ' . $batchSize );
}
$context = new \MediaWiki\Extension\Wikidebates\RecentDebateReadContext(
	RecentDebatePortal::scanHumanSources( $services, $names, 2 ),
	static fn ( array $sources ): array => $sources
);
same( array_slice( $expectedSources, 0, 3 ), array_keys( $context->parents( 3 ) ), 'Shared context crosses first SQL batch' );
same( $expectedSources, array_keys( $context->parents( 250 ) ), 'Shared context resumes across multiple SQL batches' );
echo "OK: timeline and diagnostic page-first pagination, tied timestamps, duplicates and shared continuation ($language)\n";
echo "OK: native recent portals, robot filtering, direct homepage previews, snapshot expansion and retired semantic writes ($language)\n";


// Migration fixture: all retired storage definitions are available to the
// native updater in this CLI only, while their automatic annotators stay off.
$cleanup = \MediaWiki\Extension\Wikidebates\Maintenance\RetiredSemanticMetadata::class;
$cleanup::registerStorage( $store, $cleanup::FIXED );
check( $store->setup( false ), 'Create retired fixed tables in isolated fixture' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
$cleanup::assertDisabled();
$targetName = 'WD Retired metadata fixture';
$save( $targetName, $category( 'debates' ) . $parent( [ 'WD Recent Alpha' ] ), '20260202000000' );
MWTimestamp::setFakeTime( false );
$title = Title::newFromText( $targetName );
$subject = \SMW\DataItems\WikiPage::newFromTitle( $title );
$data = new \SMW\DataModel\SemanticData( $subject );
$data->addPropertyObjectValue( \SMW\DataItems\Property::newFromUserLabel( $names['parent'] ),
	\SMW\DataItems\WikiPage::newFromTitle( Title::newFromText( 'WD Recent Alpha' ) ) );
foreach ( [
	'_CDAT' => \SMW\DataItems\Time::newFromTimestamp( '20260202000000' ),
	'_MDAT' => \SMW\DataItems\Time::newFromTimestamp( '20260202000000' ),
	'_LEDT' => \SMW\DataItems\WikiPage::newFromTitle( Title::makeTitle( NS_USER, 'WD_editor' ) ),
	'___CUSER' => \SMW\DataItems\WikiPage::newFromTitle( Title::makeTitle( NS_USER, 'WD_creator' ) ),
	'___USERREG' => \SMW\DataItems\Time::newFromTimestamp( '20260101000000' ),
	'___USERGROUP' => new \SMW\DataItems\Blob( 'editor' ),
] as $key => $item ) {
	$data->addPropertyObjectValue( new \SMW\DataItems\Property( $key ), $item );
}
$store->updateData( $data );
fsFlush();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
$targets = $cleanup::targets( $db );
// Capture an actual SMW-encoded blob row before cleanup. Later deliberately
// seed inconsistent legacy rows: the live updater may reject or normalize
// such subjects and is not a reliable way to manufacture orphaned data.
$groupTarget = array_values( array_filter( $targets,
	static fn ( array $target ): bool => $target['key'] === '___USERGROUP' ) )[0];
$legacyBlob = (array)$db->newSelectQueryBuilder()->select( '*' )->from( $groupTarget['table'] )
	->where( $groupTarget['where'] )->caller( __METHOD__ )->fetchRow();
check( isset( $legacyBlob['s_id'], $legacyBlob['p_id'] ), 'Capture real retired blob encoding' );
$before = $cleanup::inventory( $db, $targets );
same( [1,1,1,1,1,1], array_values( $before['counts'] ), 'Fixture contains all six retired values' );
same( [ $title->getArticleID() ], array_keys( $before['pages'] ), 'Only affected current page selected' );
same( [ $title->getArticleID() ], array_keys( $cleanup::selectBatch( $db, $targets, 0, 1 ) ),
	'One affected page despite six retired values in different tables' );
same( [], $cleanup::selectBatch( $db, $targets, $title->getArticleID(), 1 ), 'Cursor excludes previous page' );
same( $before['counts'], $cleanup::inventory( $db, $targets, [ $title->getArticleID() ] )['counts'],
	'Bounded verification agrees with full inventory' );
$services->getHookContainer()->register( 'SMW::Store::BeforeDataUpdateComplete',
	static function ( $store, $data ): void {
		$data->setOption( \SMW\DataModel\SemanticData::OPT_CHECK_REMNANT_ENTITIES, true );
	} );
$job = ServicesFactory::getInstance()->getJobFactory()->newUpdateJob( $title,
	[ \SMW\MediaWiki\Jobs\UpdateJob::FORCED_UPDATE => true ] );
check( $job->run(), 'Native refresh of retired property fixture' );
fsFlush();
$after = $cleanup::inventory( $db, $targets );
same( [0,0,0,0,0,0], array_values( $after['counts'] ), 'Native refresh removes all six values' );
same( 1, count( fsValues( $targetName, $names['parent'] ) ), 'Live semantic relation retained' );
// Test unresolved subjects after the native refresh, so the parent reparse
// cannot incidentally remove the fixture subobject.
$subobject = new \SMW\DataItems\WikiPage( $title->getDBkey(), $title->getNamespace(), '', 'retired-fixture' );
$orphan = \SMW\DataItems\WikiPage::newFromTitle( Title::newFromText( 'WD Missing retired fixture' ) );
foreach ( [ $subobject, $orphan ] as $unresolvedSubject ) {
	$sid = $store->getObjectIds()->makeSMWPageID( $unresolvedSubject->getDBkey(),
		$unresolvedSubject->getNamespace(), '', $unresolvedSubject->getSubobjectName(), false );
	check( $sid > 0, 'Create exact semantic ID for unresolved fixture' );
	// Only in this disposable database: reproduce residual data without
	// asking the updater to accept a missing page or a standalone subobject.
	$db->newInsertQueryBuilder()->insertInto( $groupTarget['table'] )
		->row( array_replace( $legacyBlob, [ 's_id' => $sid ] ) )->caller( __METHOD__ )->execute();
}
fsFlush();
$targets = $cleanup::targets( $db );
$unresolvedInventory = $cleanup::inventory( $db, $targets );
same( 2, $unresolvedInventory['unresolved_subjects'], 'Separate missing and subobject subjects' );
same( 2, $unresolvedInventory['unresolved_rows'], 'Two unresolved annotations' );
same( 1, $unresolvedInventory['unresolved_by_reason']['subobject']['rows'], 'Subobject classified explicitly' );
same( 1, $unresolvedInventory['unresolved_by_reason']['missing-page']['rows'], 'Missing page classified explicitly' );
same( [], $cleanup::selectBatch( $db, $targets, 0, 25 ), 'Neither unresolved subject is automatically selected' );
$scoped = $cleanup::inventory( $db, $targets, [ $title->getArticleID() ] );
same( 1, $scoped['unresolved_rows'], 'Scoped audit includes local subobject but not orphan' );
same( [], $scoped['pages'], 'Subobject is not classified as the page itself' );
// Verify stable global page-ID order and cursor across different property tables.
$secondTitle = Title::newFromText( 'WD Second retired fixture' );
$save( $secondTitle->getText(), $category( 'debates' ), '20260203000000' );
MWTimestamp::setFakeTime( false );
foreach ( [ [ $title, '_CDAT' ], [ $secondTitle, '_MDAT' ] ] as [ $candidate, $key ] ) {
	$candidateData = new \SMW\DataModel\SemanticData( \SMW\DataItems\WikiPage::newFromTitle( $candidate ) );
	$candidateData->addPropertyObjectValue( new \SMW\DataItems\Property( $key ),
		\SMW\DataItems\Time::newFromTimestamp( '20260202000000' ) );
	$store->updateData( $candidateData );
}
fsFlush();
$targets = $cleanup::targets( $db );
$firstId = $title->getArticleID();
$secondId = $secondTitle->getArticleID();
same( [ $firstId ], array_keys( $cleanup::selectBatch( $db, $targets, 0, 1 ) ), 'First page across table prefixes' );
same( [ $secondId ], array_keys( $cleanup::selectBatch( $db, $targets, $firstId, 1 ) ), 'Next page across table prefixes' );
same( [ $firstId, $secondId ], array_keys( $cleanup::selectBatch( $db, $targets, 0, 2 ) ), 'Both pages in ascending order' );
$cleanup::assertDisabled();
echo "OK: retired semantic metadata cleanup through native SMW updater ($language)\n";
