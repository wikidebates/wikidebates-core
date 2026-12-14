<?php

/** Bounded experimental checkpoint carry-forward on real native projections. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
if ( getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	define( 'WD_TEST_GRAPH_NAVIGATION_CACHE', true );
}
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Context\RequestContext;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationPilot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationReview;
use MediaWiki\Parser\Parser;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Extension\Wikidebates\Reading\ReadingHooks;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\ILoadBalancer;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$db->sourceFile( __DIR__ . '/fixtures/argumentGraphDependencyIndex-' . $db->getType() . '.sql' );
Journal::initialize( $db );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$flush();
$user = User::newSystemUser( 'WD incremental fence fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$services->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
RequestContext::getMain()->setUser( $user );
// The minimal core schema has no redirect change-tag rows. Seed them
// before any save/move, as in the actual mutation capture suite.
foreach ( [ 'mw-new-redirect', 'mw-changed-redirect-target', 'mw-removed-redirect' ] as $tag ) {
	$db->insert( 'change_tag_def', [
		'ctd_name' => $tag, 'ctd_user_defined' => 0, 'ctd_count' => 0,
	], __METHOD__, [ 'IGNORE' ] );
}
$flush();
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph incremental fence fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	$flush();
	return $revision;
};
$cold = static function ( int $id ) use ( $services, $commit ): void {
	$page = $services->getPageStore()->getPageById( $id, IDBAccessObject::READ_LATEST );
	$services->getParserCache()->deleteOptionsKey( $page );
	$commit();
};
$template = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$wrap = static fn ( string $body ): string => '<noinclude>Fixture documentation</noinclude><includeonly>' .
	$body . '</includeonly>';
$argumentModel = $wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' );
$templateRevision = $save( $template, $argumentModel );
$debate = Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
$debateModel = $wrap( '{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' );
$save( $debate, $debateModel );
$childModel = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $type['template'] ) ), $childModel );
}
$models = GraphLiteralEvidence::inspectModels( $language );
same( 'compatible-models', $models['status'], 'Six current public models verified by structure' );
same( 6, count( $models['models'] ), 'Every actual relation model checked' );
$commit();
$childTitle = Title::newFromText( 'WD incremental child' );
$parentTitle = Title::newFromText( 'WD incremental parent' );
$parentText = '{{Argument|justifications={{Justification|page=WD incremental child}}}}';
$parent = $save( $parentTitle, $parentText );
$parentId = $parent->getPageId();
$cold( $parentId );
same( 'staged', GraphStore::inspectPage( $parentId, true, true )['write'], 'Seed literal red-link source' );
$commit();
$audit = GraphStoredAudit::run( $language, 100000, 25, null, true );
same( 'observations-match', $audit['status'], 'Actual initial evidence agrees' );
same( false, $audit['coverage_certified'], 'Initial evidence is not a production certificate' );
$contract = hash( 'sha256', 'fixture only local renewal ' . $language );
$expiry = time() + 300;
$publish = static function ( ?int $until = null, ?int $clock = null ) use ( $db, $commit, $contract, $expiry ): void {
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, $until ?? $expiry, $clock ?? time() ),
		'Fixture-only checkpoint' );
	$commit();
};
$fence = static function () use ( $db, $contract, $commit ): bool {
	$value = Journal::matchesFence( $db, $contract, time() );
	$commit();
	return $value;
};
$edge = static function () use ( $db, $parentId, $commit ): string {
	$value = $db->newSelectQueryBuilder()->select( 'wage_resolution' )->from( GraphStore::EDGES )
		->where( [ 'wage_parent' => $parentId ] )->caller( __METHOD__ )->fetchField();
	$commit();
	return $value;
};
$prepare = static function ( int $identityLimit = 25 ) use ( $commit ): GraphRepairBatch {
	$plan = GraphRepairBatch::prepare( $identityLimit, 25, false, true );
	$commit();
	same( 'prepared', $plan['status'], 'Complete bounded repair prepared' );
	return $plan['batch'];
};
$renew = static function ( ?string $hash = null ) use ( $prepare, $contract, $language, $commit ): array {
	$result = $prepare()->applyWithExperimentalRenewal( $hash ?? $contract, $language );
	$commit();
	same( 'reconciled-candidates', $result['status'], 'Candidate repair committed' );
	same( false, $result['coverage_certified'], 'Experimental renewal never certifies coverage' );
	return $result;
};
$record = static function ( Title $title, int $id ) use ( $db, $commit ): void {
	$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ [
		'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(), 'page' => $id,
	] ] ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
$publish();
check( $fence(), 'Initial synthetic baseline is readable' );
ArgumentGraphDependencyIndex::initializeFixture( $db );
$commit();
$initialIndex = ArgumentGraphDependencyIndex::expected( $db )['rows'];
$commit();
$syncIndex = static function ( IDatabase $connection, int $from, int $to, array $sources ): void {
	ArgumentGraphDependencyIndex::synchronize( $connection, $from, $to, $sources );
};
if ( $db->getType() === 'mysql' ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase, true );
	require __DIR__ . '/argumentGraphSqlQuarantine.php';
	installGraphSqlQuarantine( $testSocket, $testDatabase );
	// A clean verified no-op must keep the original epoch, dirty journal,
	// checkpoint deadline, every graph field and edge. Only the projection
	// freshness timestamp may advance. Fixture changes to expiry simulate
	// an upcoming renewal without waiting for the normal parser lifetime.
	require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';
	$oldExpiry = time() + 600;
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => $oldExpiry ],
		[ 'wagp_page' => $parentId ], __METHOD__ );
	$commit();
	$renewalSnapshot = static function () use ( $db, $parentId, $commit ): array {
		$state = (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
			->where( [ 'wagp_page' => $parentId ] )->caller( __METHOD__ )->fetchRow();
		$edges = [];
		foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
			->where( [ 'wage_parent' => $parentId ] )->orderBy( [ 'wage_type', 'wage_position' ] )
			->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$edges[] = GraphStore::edgeFromRow( $row );
		}
		$control = (array)$db->newSelectQueryBuilder()->select( '*' )->from( Journal::TABLE )
			->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
			->caller( __METHOD__ )->fetchRow();
		$pending = Journal::pending( $db );
		$commit();
		return compact( 'state', 'edges', 'control', 'pending' );
	};
	$before = $renewalSnapshot();
	$source = GraphStore::preparePage( $parentId, false, true, true );
	$commit();
	$renewalEpoch = (int)$before['control']['wagc_generation'];
	check( $source['candidate'] !== null && $source['candidate']->validUntil > $oldExpiry,
		'Fresh traced candidate has later independent expiry' );
	// Negative control: identical saved hash is insufficient when the
	// actual stored row differs. No publication or journal edit on refusal.
	$db->update( GraphStore::EDGES, [ 'wage_target_raw' => 'WD corrupt edge fixture' ],
		[ 'wage_parent' => $parentId ], __METHOD__ );
	$commit();
	$corrupt = $renewalSnapshot();
	$refused = GraphStore::renewIdentical( [ $source ], $language, $contract, $renewalEpoch );
	$commit();
	same( 'changed-edges', $refused['reason'], 'Actual ordered edge mismatch vetoes no-op' );
	same( $corrupt, $renewalSnapshot(), 'Refusal changes no row, expiry, checkpoint or token' );
	$db->update( GraphStore::EDGES, [ 'wage_target_raw' => $before['edges'][0]['wage_target_raw'] ],
		[ 'wage_parent' => $parentId ], __METHOD__ );
	$commit();
	// Negative control: an unchanged edge set with a changed fingerprint
	// is not evidence that the source and dependencies are equivalent.
	$db->update( GraphStore::PAGES, [ 'wagp_fingerprint' => str_repeat( 'a', 64 ) ],
		[ 'wagp_page' => $parentId ], __METHOD__ );
	$commit();
	$corrupt = $renewalSnapshot();
	$refused = GraphStore::renewIdentical( [ $source ], $language, $contract, $renewalEpoch );
	$commit();
	same( 'changed-state', $refused['reason'], 'Changed source metadata vetoes identical edges' );
	same( $corrupt, $renewalSnapshot(), 'Metadata refusal is atomic' );
	$db->update( GraphStore::PAGES, [ 'wagp_fingerprint' => $before['state']['wagp_fingerprint'] ],
		[ 'wagp_page' => $parentId ], __METHOD__ );
	$commit();
	// Exercise the exact production maintenance pass, not just its helper.
	$progress = [];
	$maintained = ArgumentGraphMaintenancePass::run( $db, 1, 1, 3600, $commit,
		static function ( bool $wrote = false ): void {},
		static function ( string $event, array $data ) use ( &$progress ): void {
			$progress[$event] = $data;
		}, [ 'language' => $language, 'contract' => $contract ] );
	same( 1, $maintained['renewal_identical'], 'Real maintenance selects the verified no-op route' );
	same( 0, $maintained['renewal_queued'], 'No synthetic dirty token for identical projection' );
	same( 0, $maintained['acknowledged'], 'No dirty token acknowledged' );
	same( 'renewed-identically', $progress['maintenance-identical-renewal']['status'], 'Reported explicit no-op proof' );
	$after = $renewalSnapshot();
	check( (int)$after['state']['wagp_valid_until'] > $oldExpiry, 'Projection expiry advanced' );
	$after['state']['wagp_valid_until'] = $before['state']['wagp_valid_until'];
	same( $before, $after, 'Only expiry changed; all graph bytes, epoch and original seal preserved' );
	check( $fence(), 'Live clean certificate stays readable after no-op renewal' );
	// Expiry-only writes do not alter any normalized dependency row or
	// advance the graph epoch. They must not rebuild the shadow index.
	check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Expiry-only renewal keeps index generation' );
	same( $initialIndex, ArgumentGraphDependencyIndex::expected( $db )['rows'], 'Expiry-only renewal keeps dependency rows' );
	same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Index remains exact after real no-op maintenance' );
	$commit();
	echo 'WD_DEPENDENCY_INDEX_EXPIRY=PASS ' . $language . " mysql\n";
} else {
	$services->getHookContainer()->register( 'RevisionFromEditComplete',
		static function ( $page, RevisionRecord $revision ) use ( $db ): void {
			$title = $revision->getPageAsLinkTarget();
			Journal::record( $db, [ [
				'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(),
				'page' => $revision->getPageId(),
			] ] );
		} );
}
$child = $save( $childTitle, '{{Argument}}' );
$childId = $child->getPageId();
$cold( $childId );
$cold( $parentId );
check( !$fence(), 'Real creation vetoes the old baseline' );
if ( $db->getType() === 'mysql' ) {
	$beforeDirty = $renewalSnapshot();
	$refused = GraphStore::renewIdentical( [ $source ], $language, $contract, $renewalEpoch );
	$commit();
	same( 'not-clean', $refused['reason'], 'Real mutation vetoes the no-op route' );
	same( $beforeDirty, $renewalSnapshot(), 'Real mutation token is untouched on refusal' );
}
$plan = $prepare();
$observer = $db->getType() === 'mysql' ? new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ) : null;
$observerGate = static function () use ( $observer, $contract ): bool {
	$now = time();
	return $observer->query( "SELECT 1 FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_checkpoint=wagc_generation AND wagc_contract='$contract'
		AND wagc_valid_until>$now AND NOT EXISTS
			(SELECT 1 FROM wk_argument_graph_change AS pending WHERE pending.wagc_namespace<>-1)" )->num_rows === 1;
};
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
$result = $plan->applyWithExperimentalRenewal( $contract, $language, $syncIndex );
same( true, $result['index_synchronized'], 'Baseline carry-forward includes index synchronization' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Writer sees renewed index generation' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Writer sees renewed exact index' );
same( 'carried-forward', $result['renewal'], 'Real red link repaired and baseline carried forward' );
same( $expiry, $result['valid_until'], 'Original lifetime is never extended' );
check( Journal::matchesFence( $db, $contract, time() ), 'Writer sees renewed fence in same transaction' );
if ( $observer !== null ) {
	check( !$observerGate(), 'Uncommitted renewal invisible to independent reader' );
}
$db->cancelAtomic( __METHOD__ );
$commit();
check( !$fence(), 'Rollback restores pending token and dirty veto' );
same( 'missing', $edge(), 'Rollback restores original red link' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Rollback restores index generation too' );
same( $initialIndex, ArgumentGraphDependencyIndex::expected( $db )['rows'], 'Rollback restores normalized rows' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Rolled-back index exact parity' );
$commit();
$result = $plan->applyWithExperimentalRenewal( $contract, $language, $syncIndex );
$commit();
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Committed carry-forward has matching index generation' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Committed carry-forward exact index' );
$commit();
echo 'WD_DEPENDENCY_INDEX_RENEWAL=PASS ' . $language . ' ' . $db->getType() . "\n";
same( 'carried-forward', $result['renewal'], 'Retry carries forward the same baseline' );
same( $expiry, $result['valid_until'], 'Retry cannot extend expiry' );
check( $fence(), 'Fresh reader can use experimental gate' );
if ( $observer !== null ) {
	check( $observerGate(), 'Committed repaired graph and checkpoint visible together' );
}
$walk = GraphTraversal::walk( $db, $childId, 'up', 100000, $contract, time() );
same( [ $parentId ], $walk['direct'][RelationRows::JUSTIFICATION], 'New actual parent in gated traversal' );
same( false, $walk['authoritative'], 'Even carried-forward test checkpoint is nonauthoritative' );
$commit();

if ( $db->getType() === 'mysql' ) {
	$readDb = $services->getDBLoadBalancer()->getConnection(
		ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
	$current = static fn ( ?string $key = null, ?int $revision = null, ?string $hash = null ): array =>
		GraphParentNavigation::observeCurrentOnPrimary( $readDb, $childId,
			$key ?? $childTitle->getDBkey(), $revision ?? $child->getId(), $language, $hash ?? $contract );
	$observed = $current();
	same( 'candidate', $observed['status'], 'Current public navigation on separate primary autocommit handle: ' . ( $observed['reason'] ?? 'ok' ) );
	same( [ $parentTitle->getPrefixedText() ], $observed['navigation']->justificationParents, 'Actual parent' );
	same( 2, $observed['current_public_nodes_observed'], 'Every reached node verified against current public rows' );
	same( false, $observed['authoritative'], 'Fixture checkpoint grants no production authority' );
	same( 'subject-changed', $current( 'Different_title' )['reason'], 'Renamed subject refused' );
	same( 'subject-changed', $current( null, $child->getId() + 1 )['reason'], 'Historical subject refused' );
	same( 'unavailable', $current( null, null, str_repeat( 'f', 64 ) )['status'], 'Wrong contract refused' );
	$readDb->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	same( 'fresh-primary-required', $current()['reason'], 'Existing read transaction refused' );
	$readDb->cancelAtomic( __METHOD__ );
	// Deliberate direct graph-table corruption in this disposable fixture.
	// An otherwise matching synthetic checkpoint must not mask stale nodes.
	$db->update( GraphStore::PAGES, [ 'wagp_revision' => $parent->getId() + 1 ],
		[ 'wagp_page' => $parentId ], __METHOD__ );
	$commit();
	same( 'current-state-or-fence-unavailable', $current()['reason'], 'Stale ancestor rejected, not removed' );
	$db->update( GraphStore::PAGES, [ 'wagp_revision' => $parent->getId() ],
		[ 'wagp_page' => $parentId ], __METHOD__ );
	$commit();
	$observed = $current();
	same( 'candidate', $observed['status'], 'Restored fixture identity observed' );
	$stamp = $observed['cache_stamp'];
	check( $stamp['valid_until'] <= $expiry, 'Cache stamp bounded by checkpoint expiry' );
	check( GraphNavigationCache::matchesOnPrimary( $readDb, $stamp, $childId,
		$childTitle->getDBkey(), $child->getId(), $contract ), 'Current cache stamp matches primary' );
	check( !GraphNavigationCache::matchesOnPrimary( $readDb, $stamp, $childId,
		$childTitle->getDBkey(), $child->getId(), false ), 'Disabled or different contract rejects stamp' );
	check( !GraphNavigationCache::matchesOnPrimary( $readDb, [ 'valid_until' => time() ] + $stamp, $childId,
		$childTitle->getDBkey(), $child->getId(), $contract ), 'Expired stamp rejected' );
	check( GraphNavigationCache::pilotTitle( $childTitle ), 'Explicit pilot title selected' );
	check( !GraphNavigationCache::pilotTitle( $parentTitle ), 'Unrelated title not selected' );
	// The production farm must respect the documented hook veto before
	// sending a 304. Stock upstream core in this test does not yet do so.
	$hookRunner = new HookRunner( $services->getHookContainer() );
	foreach ( [ [ $childTitle, false ], [ $parentTitle, true ] ] as [ $httpTitle, $allowed ] ) {
		$httpContext = new RequestContext();
		$httpContext->setTitle( $httpTitle );
		$out = $httpContext->getOutput();
		$out->enableClientCache();
		$times = [ 'page' => '20260101000000' ];
		same( $allowed, $hookRunner->onOutputPageCheckLastModified( $times, $out ),
			'Registered early conditional response veto scoped to pilot' );
		$out->considerCacheSettingsFinal();
		same( $allowed, $out->couldBePublicCached(), 'Pilot conditional response disables HTTP caching' );
		same( [ 'page' => '20260101000000' ], $times, 'No synthetic future modification timestamp' );
	}
	$article = new class( $childTitle ) {
		public function __construct( private Title $title ) {}
		public function getTitle(): Title {
			return $this->title;
		}
	};
	same( false, ReadingHooks::onIsFileCacheable( $article ), 'Pilot vetoes pre-existing full HTML caches' );
	$cache = $services->getParserCache();
	$childPage = $services->getPageStore()->getPageById( $childId, IDBAccessObject::READ_LATEST );
	$childOptions = ParserOptions::newFromAnon();
	$childOptions->setRenderReason( 'wikidebates-argument-map' );
	$childOutput = ArgumentMapProjection::parse( '{{Argument}}', $childTitle, $child->getId(), $childOptions );
	$cache->save( $childOutput, $childPage, $childOptions );
	$commit();
	check( !$cache->get( $childPage, $childOptions ), 'Unmarked pre-pilot or fallback ParserCache output refused' );
	$commit();
	// Test-only marker on a real serializable ParserOutput.
	GraphNavigationCache::record( $childOutput, $stamp );
	$cache->save( $childOutput, $childPage, $childOptions );
	$commit();
	$cached = $cache->get( $childPage, $childOptions );
	check( $cached && $cached->getExtensionData( GraphNavigationCache::DATA_KEY ) === $stamp,
		'Matching stamped ParserCache output accepted by registered hook' );
	$commit();
	$ambiguous = clone $childOutput;
	GraphNavigationCache::record( $ambiguous, [ 'epoch' => $stamp['epoch'] + 1 ] + $stamp );
	same( 0, $ambiguous->getCacheExpiry(), 'Multiple inconsistent stamps cannot be cached' );
	// The production descriptor and checkpoint are synthetic ONLY in
	// this disposable fixture. Real deployments have no publisher yet.
	$review = [
		'language' => $language, 'campaign_id' => str_repeat( 'a', 32 ), 'pilot_titles' => [ $childTitle->getDBkey() ],
		'database_sha256' => str_repeat( 'b', 64 ), 'capture_sha256' => str_repeat( 'c', 64 ),
		'producer_runtime_sha256' => str_repeat( 'd', 64 ), 'deployment_sha256' => str_repeat( 'e', 64 ),
		'review_sha256' => str_repeat( 'f', 64 ), 'schema_sha256' => [
			'wk_argument_graph_change' => str_repeat( '1', 64 ),
			'wk_argument_graph_page' => str_repeat( '2', 64 ),
			'wk_argument_graph_edge' => str_repeat( '3', 64 ),
		],
	];
	$production = GraphNavigationReview::contract( $review, $language );
	$viewContext = new RequestContext();
	$viewContext->setTitle( $childTitle );
	$viewContext->setUser( $services->getUserFactory()->newAnonymous() );
	$viewContext->setRequest( new FauxRequest() );
	$makeView = static function ( int $revision, string $reason = 'page-view' ) use ( $services, $childTitle, $template, $language ): array {
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason( $reason );
		$parser = $services->getParserFactory()->create();
		$parser->startExternalParse( $childTitle, $options, Parser::OT_HTML, true, $revision );
		$frame = $parser->getPreprocessor()->newFrame()->newChild( [], $template );
		ArgumentMapProjection::record( $parser->getOutput(), ArgumentMapProjection::compact( 'argument', $language, [], [] ) );
		return [ $parser, $frame ];
	};
	[ $parser, $frame ] = $makeView( $child->getId() );
	$readPilot = static fn ( Parser $p, $f, mixed $approval, mixed $hash ) =>
		GraphNavigationPilot::readForView( $p, $f, $viewContext, $childTitle->getPrefixedText(),
			$language, $approval, $hash );
	same( null, $readPilot( $parser, $frame, false, $contract ), 'Absent production review uses legacy reader' );
	same( null, $readPilot( $parser, $frame, $review, $contract ), 'Experimental configured hash cannot authorize' );
	same( null, $readPilot( $parser, $frame, $review, $production ), 'Experimental SQL seal does not match production descriptor' );
	same( null, $parser->getOutput()->getExtensionData( GraphNavigationCache::DATA_KEY ), 'Refused pilot does not stamp output' );
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $production, $expiry, time() ), 'Disposable production-domain fixture seal' );
	$commit();
	[ $wrongParser, $wrongFrame ] = $makeView( $child->getId(), 'LinksUpdate' );
	same( null, $readPilot( $wrongParser, $wrongFrame, $review, $production ), 'LinksUpdate is not a pilot view' );
	same( null, $readPilot( $parser, $frame->newChild( [], $template ), $review, $production ), 'Nested argument template refused' );
	$viewContext->setRequest( new FauxRequest( [ 'oldid' => $child->getId() ] ) );
	same( null, $readPilot( $parser, $frame, $review, $production ), 'Historical URL refused' );
	$viewContext->setRequest( new FauxRequest() );
	$viewContext->setUser( $user );
	same( null, $readPilot( $parser, $frame, $review, $production ), 'Registered user outside initial pilot' );
	$viewContext->setUser( $services->getUserFactory()->newAnonymous() );
	$navigation = $readPilot( $parser, $frame, $review, $production );
	check( $navigation !== null, 'Current top-level anonymous view can use reviewed fixture seal' );
	same( [ $parentTitle->getPrefixedText() ], $navigation->justificationParents, 'Real indexed parent in pilot' );
	same( 0, $parser->getOutput()->getCacheExpiry(), 'Initial pilot output is not shared or cached' );
	same( $production, $parser->getOutput()->getExtensionData( GraphNavigationCache::DATA_KEY )['contract'],
		'Native result carries exact production-domain stamp' );
	same( null, $readPilot( $parser, $frame, $review, $production ), 'Repeated renderer invocation refuses another pilot read' );
	$publish();
	// Restore only the original synthetic baseline before other tests.
	check( $fence(), 'Original experimental fixture restored' );
}

// Another valid local repair preserves the exact original deadline.
$save( $parentTitle, '{{Argument|objections={{Objection|page=WD incremental child}}}}' );
$cold( $parentId );
if ( $db->getType() === 'mysql' ) {
	same( 'unavailable', $current()['status'], 'Committed edit vetoes a previously observed parent' );
	check( !GraphNavigationCache::matchesOnPrimary( $readDb, $stamp, $childId,
		$childTitle->getDBkey(), $child->getId(), $contract ), 'Dirty journal vetoes cached navigation' );
	check( !$cache->get( $childPage, $childOptions ), 'Actual ParserCache rejects old navigation before repair' );
	$commit();
}
$result = $renew();
same( 'carried-forward', $result['renewal'], 'Repeated local renewal succeeds' );
if ( $db->getType() === 'mysql' ) {
	check( !GraphNavigationCache::matchesOnPrimary( $readDb, $stamp, $childId,
		$childTitle->getDBkey(), $child->getId(), $contract ), 'Completed repair does not revive old epoch cache' );
}
same( $expiry, $result['valid_until'], 'Repeated edit cannot extend the original deadline' );
check( $fence(), 'Renewal avoids whole-wiki revalidation for this fixture' );

// A real page deletion is locally captured by the complete SQL
// contract. On SQLite only, explicitly record the affected identity
// after the real operation: this tests the repair, not SQL capture.
$delete = static function ( Title $title, int $id ) use ( $services, $user, $db, $flush, $record ): void {
	$page = $services->getWikiPageFactory()->newFromTitle( Title::newFromText( $title->getPrefixedText() ) );
	$status = $services->getDeletePageFactory()->newDeletePage( $page, $user )
		->forceImmediate( true )->deleteUnsafe( 'Graph renewal deletion fixture' );
	check( $status->isOK(), 'Actual deletion succeeded' );
	$flush();
	Title::clearCaches();
	if ( $db->getType() === 'sqlite' ) {
		$record( $title, $id );
	}
};
$restore = static function ( Title $title, int $id ) use ( $services, $user, $db, $flush, $record ): void {
	$page = $services->getWikiPageFactory()->newFromTitle( Title::newFromText( $title->getPrefixedText() ) );
	$status = $services->getUndeletePageFactory()->newUndeletePage( $page, $user )
		->undeleteUnsafe( 'Graph renewal restoration fixture' );
	check( $status->isOK(), 'Actual restoration succeeded' );
	$flush();
	Title::clearCaches();
	$revision = $services->getRevisionLookup()->getRevisionByTitle(
		Title::newFromText( $title->getPrefixedText() ), 0, IDBAccessObject::READ_LATEST
	);
	check( $revision instanceof RevisionRecord, 'Restored public revision exists' );
	same( $id, $revision->getPageId(), 'Fixture restores original page ID' );
	$flush();
	if ( $db->getType() === 'sqlite' ) {
		$record( $title, $id );
	}
};
$assertAbsent = static function ( int $id ) use ( $db, $commit ): void {
	foreach ( [ [ 'page', 'page_id' ], [ GraphStore::PAGES, 'wagp_page' ],
		[ GraphStore::EDGES, 'wage_parent' ], [ GraphStore::EDGES, 'wage_child' ] ] as [ $table, $field ] ) {
		same( false, $db->newSelectQueryBuilder()->select( $field )->from( $table )
			->where( [ $field => $id ] )->limit( 1 )->caller( __METHOD__ )->fetchField(),
			'No absent page identity or dangling resolved edge: ' . $table . '.' . $field );
	}
	$commit();
};
$delete( $childTitle, $childId );
check( !$fence(), 'Deletion vetoes old baseline before repair' );
$plan = $prepare();
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
$result = $plan->applyWithExperimentalRenewal( $contract, $language );
same( 'carried-forward', $result['renewal'], 'Locally repaired physical deletion can carry baseline' );
same( $expiry, $result['valid_until'], 'Deletion cannot extend original deadline' );
same( 1, $result['writes']['excluded-cleared'], 'Deleted state and outgoing edges cleared' );
if ( $observer !== null ) {
	check( !$observerGate(), 'Independent reader cannot see uncommitted deletion repair' );
}
$db->cancelAtomic( __METHOD__ );
$commit();
check( !$fence(), 'Rollback retains deletion token' );
same( 'argument', $edge(), 'Rollback restores pre-deletion relation rows' );
$result = $plan->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'carried-forward', $result['renewal'], 'Retry completes bounded deletion repair' );
same( 'missing', $edge(), 'Parent relation becomes a red link, not an omitted relation' );
$assertAbsent( $childId );
check( $fence(), 'Experimental gate opens after deletion reconciliation' );
$walk = GraphTraversal::walk( $db, $parentId, 'down', 100000, $contract, time() );
same( 'candidate', $walk['status'], 'Remaining parent is readable as observation' );
check( !isset( $walk['nodes'][$childId] ), 'No removed child in resolved traversal' );
$commit();

$restore( $childTitle, $childId );
check( !$fence(), 'Restoration vetoes deletion observation' );
same( 'carried-forward', $renew()['renewal'], 'Restored source and parent rebuilt locally' );
same( 'argument', $edge(), 'Red link resolved again after restoration' );
check( $fence(), 'Baseline preserved across both operations' );

// An old missing-source plan must not clear a source which has already
// returned. Capture tokens also change, but a stale exclusion itself
// must be rejected before it can delete a current public source state.
$delete( $childTitle, $childId );
$staleDeletion = $prepare();
$restore( $childTitle, $childId );
$stale = $staleDeletion->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'unavailable-source', $stale['status'], 'Delayed deletion plan refuses restored current source' );
same( 0, $stale['acknowledged'], 'No dirty token acknowledged by stale deletion' );
check( !$fence(), 'Failed stale repair keeps the gate closed' );
same( 'carried-forward', $renew()['renewal'], 'Fresh restoration plan repairs and retains baseline' );
same( 'argument', $edge(), 'Parent edge stays resolved' );

// Also test an exclusion-only batch, where no candidate parser
// output or new expiry exists. Never invent a new checkpoint.
$isolatedTitle = Title::newFromText( 'WD incremental isolated deletion' );
$isolated = $save( $isolatedTitle, '{{Argument}}' );
same( 'carried-forward', $renew()['renewal'], 'Independent argument staged and audited' );
$delete( $isolatedTitle, $isolated->getPageId() );
$result = $renew();
same( 'carried-forward', $result['renewal'], 'Exclusion-only repair preserves existing baseline' );
same( 1, $result['sources'], 'No unrelated source reparsed for isolated deletion' );
same( $expiry, $result['valid_until'], 'No invented expiry for absence' );
$assertAbsent( $isolated->getPageId() );
check( $fence(), 'Isolated deletion complete' );
echo "OK: $language {$db->getType()} deletion and restoration renewal, exact absence, red links, rollback and stale exclusion rejection\n";

// A separate literal parent links to an existing argument AND to the
// future move destination. This exercises the missing-name fanout as
// well as the old identity and newly created redirect. All mutations
// use the real MediaWiki APIs. SQLite records move identities manually
// (the actual transactional capture is the MariaDB trial).
$moveFrom = Title::newFromText( 'WD renewal move original' );
$moveTo = Title::newFromText( 'WD renewal move renamed' );
$moveFinal = Title::newFromText( 'WD renewal move final' );
$alternate = Title::newFromText( 'WD renewal alternate' );
$moveParent = Title::newFromText( 'WD renewal move parent' );
$moving = $save( $moveFrom, '{{Argument}}' )->getPageId();
$alternative = $save( $alternate, '{{Argument}}' )->getPageId();
$moveParentId = $save( $moveParent,
	'{{Argument|justifications={{Justification|page=WD renewal move original}}' .
	'}}' )->getPageId();
same( 'carried-forward', $renew()['renewal'], 'Seed move fixture with current observations' );
// Keep the future destination as a second role/occurrence. No link
// rewriting is performed by this graph repair.
$save( $moveParent, '{{Argument|justifications={{Justification|page=WD renewal move original}}' .
	'|objections={{Objection|page=WD renewal move renamed}}}}' );
same( 'carried-forward', $renew()['renewal'], 'Seed red destination reference' );
$moveEdges = static function () use ( $db, $moveParentId, $commit ): array {
	$rows = [];
	foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
		->where( [ 'wage_parent' => $moveParentId ] )->orderBy( [ 'wage_type', 'wage_position' ] )
		->caller( __METHOD__ )->fetchResultSet() as $row ) {
		$rows[] = GraphStore::edgeFromRow( $row );
	}
	$commit();
	return $rows;
};
$assertNoVertex = static function ( int $id ) use ( $db, $commit ): void {
	foreach ( [ [ GraphStore::PAGES, 'wagp_page' ], [ GraphStore::EDGES, 'wage_parent' ],
		[ GraphStore::EDGES, 'wage_child' ] ] as [ $table, $field ] ) {
		same( false, $db->newSelectQueryBuilder()->select( $field )->from( $table )
			->where( [ $field => $id ] )->limit( 1 )->caller( __METHOD__ )->fetchField(),
			'Redirect identity is not a resolved graph vertex' );
	}
	$commit();
};
$move = static function ( Title $from, Title $to, int $id, bool $keepRedirect )
	use ( $services, $user, $db, $flush, $record, $commit ): ?int {
	$from = Title::makeTitle( NS_MAIN, $from->getDBkey() );
	$to = Title::makeTitle( NS_MAIN, $to->getDBkey() );
	$status = $services->getMovePageFactory()->newMovePage( $from, $to )->move( $user,
		'Graph renewal move fixture', $keepRedirect );
	check( $status->isOK(), 'Actual MediaWiki move succeeded' );
	$flush();
	Title::clearCaches();
	$old = $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
		->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $from->getDBkey() ] )
		->caller( __METHOD__ )->fetchField();
	$commit();
	$alias = $old === false ? null : (int)$old;
	check( $keepRedirect ? ( $alias !== null && $alias !== $id ) : $alias === null,
		'Actual old title disposition' );
	if ( $db->getType() === 'sqlite' ) {
		$record( $from, $id );
		$record( $to, $id );
		if ( $alias !== null ) {
			$record( $from, $alias );
		}
	}
	return $alias;
};
$before = $moveEdges();
same( [ 'argument', 'missing' ], array_column( $before, 'wage_resolution' ), 'Existing child and missing destination' );
$alias = $move( $moveFrom, $moveTo, $moving, true );
check( !$fence(), 'Move with redirect invalidates existing observation' );
$result = $renew();
same( 'carried-forward', $result['renewal'], 'Rename with redirect repaired locally' );
same( $expiry, $result['valid_until'], 'Rename never extends expiry' );
$edges = $moveEdges();
same( [ $moving, $moving ], array_column( $edges, 'wage_child' ), 'Both original and future names resolve to moved ID' );
same( array_column( $before, 'wage_target_raw' ), array_column( $edges, 'wage_target_raw' ),
	'Original literal names preserved, not silently rewritten' );
$trace = json_decode( $edges[0]['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
same( [ $alias, $moving ], array_column( $trace, 'id' ), 'Real redirect hop and actual terminal ID' );
$assertNoVertex( $alias );
check( $fence(), 'Both resolved observations checked before reopening' );

$move( $moveTo, $moveFinal, $moving, false );
check( !$fence(), 'Move without redirect invalidates both prior names' );
same( 'carried-forward', $renew()['renewal'], 'Rename without redirect repaired locally' );
$edges = $moveEdges();
same( [ 'broken-redirect', 'missing' ], array_column( $edges, 'wage_resolution' ),
	'Old alias becomes broken and direct reference becomes red' );
same( [ null, null ], array_column( $edges, 'wage_child' ), 'No stale resolved ID after no-redirect move' );
$trace = json_decode( $edges[0]['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
same( [ $moveFrom->getDBkey(), $moveTo->getDBkey() ], array_column( $trace, 'title' ),
	'Broken redirect retains missing terminal name' );
check( $fence(), 'Broken redirect is a witnessed, not unknown, observation' );

$aliasRevision = $save( Title::newFromText( $moveFrom->getPrefixedText() ),
	'#REDIRECT [[WD renewal move final]]' );
same( $alias, $aliasRevision->getPageId(), 'Retarget real redirect without replacing ID' );
same( 'carried-forward', $renew()['renewal'], 'Retargeted alias reconciled' );
same( [ $moving, null ], array_column( $moveEdges(), 'wage_child' ), 'Alias resolves again' );
$save( Title::newFromText( $moveFinal->getPrefixedText() ), '#REDIRECT [[WD renewal alternate]]' );
same( 'carried-forward', $renew()['renewal'], 'Argument converted into a public redirect' );
$edges = $moveEdges();
same( [ $alternative, null ], array_column( $edges, 'wage_child' ), 'Chain follows new terminal argument' );
$trace = json_decode( $edges[0]['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
same( [ $alias, $moving, $alternative ], array_column( $trace, 'id' ), 'Every redirect in the actual chain checked' );
$assertNoVertex( $moving );
$assertNoVertex( $alias );
check( $fence(), 'Conversion clears old state and retains all consulted names' );

// A redirect converted to a real argument after preparation cannot be
// cleared by the obsolete exclusion. The new revision also supersedes
// the exact dirty token; keep the gate closed until a new repair.
$record( $moveFinal, $moving );
$staleRedirect = $prepare();
$save( Title::newFromText( $moveFinal->getPrefixedText() ), '{{Argument}}' );
$result = $staleRedirect->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'unavailable-source', $result['status'], 'Stale redirect exclusion cannot remove live argument' );
same( 0, $result['acknowledged'], 'No stale token acknowledged' );
check( !$fence(), 'Stale exclusion leaves pending work' );
same( 'carried-forward', $renew()['renewal'], 'Fresh conversion back to argument repaired' );
same( [ $moving, null ], array_column( $moveEdges(), 'wage_child' ), 'Original alias now resolves to restored argument' );
check( $fence(), 'Both directions repaired and verified' );
echo "OK: $language {$db->getType()} experimental rename/redirect renewal, red names, chain retarget, conversion and stale exclusion rejection\n";

// A current revision with hidden COMMENT metadata is deliberately
// nonpublic under the shared AnonymousCacheSafety contract (core does
// not allow hiding the current revision's text). Do not loosen that
// policy here, or pretend a hidden target is a red link. Exercise the
// actual RevisionDeleter API and original SQL capture on MariaDB.
$visibility = static function ( Title $title, int $id, bool $hide )
	use ( $services, $db, $flush, $record ): void {
	$page = $services->getWikiPageFactory()->newFromTitle( Title::makeTitle( NS_MAIN, $title->getDBkey() ) );
	$revision = $services->getRevisionLookup()->getRevisionByTitle(
		Title::makeTitle( NS_MAIN, $title->getDBkey() ), 0, IDBAccessObject::READ_LATEST
	);
	check( $revision instanceof RevisionRecord && $revision->getPageId() === $id,
		'Visibility fixture uses actual current revision' );
	$list = RevisionDeleter::createList( 'revision', RequestContext::getMain(), $page, [ $revision->getId() ] );
	$status = $list->setVisibility( [
		'value' => [ RevisionRecord::DELETED_COMMENT => $hide ? 1 : 0 ],
		'comment' => 'Graph renewal visibility fixture',
	] );
	check( $status->isOK() && $status->successCount === 1, 'Real revision visibility change succeeded' );
	$flush();
	Title::clearCaches();
	if ( $db->getType() === 'sqlite' ) {
		$record( $title, $id );
	}
	same( $hide ? RevisionRecord::DELETED_COMMENT : 0, (int)$db->newSelectQueryBuilder()
		->select( 'rev_deleted' )->from( 'revision' )->where( [ 'rev_id' => $revision->getId() ] )
		->caller( __METHOD__ )->fetchField(), 'Actual current revision visibility bits' );
	$flush();
};
// Use a single-statement read fence from an independent SQL session
// as well as both reader directions. Old staged rows are private;
// neither their existence nor the retained deadline authorizes reads.
$deferredVisibility = static function ( Title $title, int $id, int $root )
	use ( $visibility, $db, $prepare, $commit, $contract, $language, $expiry,
		$fence, $observer, $observerGate ): void {
	$epoch = Journal::epoch( $db );
	$commit();
	$visibility( $title, $id, true );
	check( !$fence(), 'Current visibility change closes the old gate' );
	$tokens = Journal::pending( $db );
	check( $tokens !== [], 'Visibility change leaves transactional pending work' );
	$commit();
	$plan = $prepare();
	$result = $plan->applyWithExperimentalRenewal( $contract, $language );
	$commit();
	same( 'unavailable-public-input', $result['status'], 'Nonpublic input deferred before staged writes' );
	same( 'aborted', $result['renewal'], 'No authority on the unavailable path' );
	same( 0, $result['acknowledged'], 'No dirty identity acknowledged' );
	same( $tokens, Journal::pending( $db ), 'Exact pending entries preserved' );
	same( $epoch, Journal::epoch( $db ), 'No staged write or acknowledgement changed the epoch' );
	$commit();
	$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	same( $expiry, Journal::lockedBaseline( $db, $epoch, $contract, time() ),
		'Only existing deadline retained behind closed gate' );
	$db->endAtomic( __METHOD__ );
	$commit();
	foreach ( [ 'up', 'down' ] as $direction ) {
		$walk = GraphTraversal::walk( $db, $root, $direction, 100000, $contract, time() );
		same( 'unavailable', $walk['status'], 'Reader refuses unavailable public input' );
		check( !isset( $walk['nodes'] ), 'No old graph payload exposed' );
		$commit();
	}
	if ( $observer !== null ) {
		check( !$observerGate(), 'Independent session still sees closed gate' );
	}
	$visibility( $title, $id, false );
	check( !$fence(), 'Unhide itself does not reopen gate' );
	// The earlier plan cannot be used after the visibility changes.
	// Reconstruct from the actual current public inputs instead.
};
$deferredVisibility( $childTitle, $childId, $parentId );
same( 'carried-forward', $renew()['renewal'], 'Restored public target repaired without full scan' );
same( 'argument', $edge(), 'Resolved edge restored, no false missing-title classification' );
check( $fence(), 'Existing baseline reopened only after fresh repair' );

$deferredVisibility( $parentTitle, $parentId, $childId );
same( 'carried-forward', $renew()['renewal'], 'Restored public source repaired without full scan' );
check( $fence(), 'Source visibility restored and graph verified' );

// A hide that happens after a public preparation supersedes the
// observation: no repair may treat the old public inputs as current.
$record( $childTitle, $childId );
$oldPublic = $prepare();
$visibility( $childTitle, $childId, true );
$stale = $oldPublic->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'unavailable-source', $stale['status'], 'Previously public candidate is now unavailable' );
same( 0, $stale['acknowledged'], 'Stale public repair acknowledges nothing' );
check( !$fence(), 'Stale preparation cannot reopen the fence' );
$visibility( $childTitle, $childId, false );
same( 'carried-forward', $renew()['renewal'], 'Fresh public repair after late visibility mutation' );
check( $fence(), 'Recovery preserves original valid baseline' );
echo "OK: $language {$db->getType()} visibility deferral, no graph reads or token loss, fresh recovery and late-hide rejection\n";

// A real unrelated creation after planning keeps the gate closed,
// but should not force another whole-wiki validation.
$record( $parentTitle, $parentId );
$plan = $prepare();
$otherTitle = Title::newFromText( 'WD incremental independent' );
$other = $save( $otherTitle, '{{Argument}}' );
$otherId = $other->getPageId();
$cold( $otherId );
$result = $plan->applyWithExperimentalRenewal( $contract, $language );
same( 'retained-pending', $result['renewal'], 'Validated repair retains baseline behind dirty gate' );
same( $expiry, $result['valid_until'], 'Retention preserves original deadline' );
check( !Journal::matchesFence( $db, $contract, time() ), 'Writer gate closed while new token remains' );
$commit();
check( !$fence(), 'Remaining pending work vetoes graph after commit' );
if ( $observer !== null ) {
	check( !$observerGate(), 'Independent reader cannot observe retained dirty baseline' );
}
$walk = GraphTraversal::walk( $db, $childId, 'up', 100000, $contract, time() );
same( 'unavailable', $walk['status'], 'Recursive reader also vetoed while baseline retained' );
same( 'fence-or-state-unavailable', $walk['reason'], 'Closed gate returns no graph payload' );
check( !isset( $walk['nodes'] ), 'Dirty traversal does not expose nodes' );
$commit();
$result = $renew();
same( 'carried-forward', $result['renewal'], 'Auditing remaining real creation opens existing baseline' );
same( $expiry, $result['valid_until'], 'Second batch cannot extend deadline' );
check( $fence(), 'All pending work validated, gate open' );
if ( $observer !== null ) {
	check( $observerGate(), 'Independent reader sees complete final batch' );
}

// More entries than the identity budget: exact subset only, then resume.
$record( $parentTitle, $parentId );
$record( $otherTitle, $otherId );
$result = $prepare( 1 )->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'retained-pending', $result['renewal'], 'Bounded subset retains baseline' );
same( 1, $result['acknowledged'], 'Only exact observed subset acknowledged' );
check( !$fence(), 'Second identity still blocks reads' );
same( 'carried-forward', $renew()['renewal'], 'Second validated subset restores gate' );
check( $fence(), 'Both bounded batches validated' );

// A non-renewing repair must destroy even a retained baseline; later
// draining the queue must not invent a fresh one.
$record( $parentTitle, $parentId );
$record( $otherTitle, $otherId );
$result = $prepare( 1 )->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'retained-pending', $result['renewal'], 'Retain baseline for negative control' );
$result = $prepare()->apply();
$commit();
same( 'reconciled-candidates', $result['status'], 'Ordinary repair drains remaining work' );
check( !$fence(), 'Ordinary repair did not certify empty queue' );
$record( $parentTitle, $parentId );
same( 'no-valid-baseline', $renew()['renewal'], 'No baseline to resume after unverified repair' );
check( !$fence(), 'Empty queue not a proof of coverage' );

// A synthetically current cache hit with correct literal relations is
// insufficient for renewal, even if ordinary staging succeeds. The
// previous authority observation must not survive such a repair.
$publish();
$record( $parentTitle, $parentId );
$options = ParserOptions::newFromAnon();
$options->setRenderReason( 'wikidebates-argument-map' );
$page = $services->getPageStore()->getPageById( $parentId, IDBAccessObject::READ_LATEST );
$revision = $services->getRevisionLookup()->getRevisionById( $page->getLatest(), IDBAccessObject::READ_LATEST );
$text = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC )->getText();
$output = ArgumentMapProjection::parse( $text, $parentTitle, $revision->getId(), $options );
foreach ( [ 'limitreport-ppvisitednodes', 'limitreport-postexpandincludesize',
	'limitreport-templateargumentsize', 'limitreport-expansiondepth', 'limitreport-expensivefunctioncount' ] as $key ) {
	$output->setLimitReportData( $key, null );
}
$services->getParserCache()->save( $output, $page, $options );
$commit();
same( 'parser-cache', GraphStore::preparePage( $parentId )['origin'], 'Fixture has a current cache-only observation' );
$plan = GraphRepairBatch::prepare( 25, 25, true );
$commit();
same( 'prepared', $plan['status'], 'Ordinary candidate repair can still use cache' );
$result = $plan['batch']->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'reconciled-candidates', $result['status'], 'Cache-only repair stays staging-only' );
same( 'unsupported-scope', $result['renewal'], 'Cache-only source cannot carry baseline forward' );
check( !$fence(), 'Cache-only repair clears checkpoint even though journal drained' );

// An expired or different contract cannot be carried forward.
$publish( time() - 1, time() - 60 );
$record( $parentTitle, $parentId );
same( 'no-valid-baseline', $renew()['renewal'], 'Expired baseline not renewed' );
$publish();
$record( $parentTitle, $parentId );
same( 'no-valid-baseline', $renew( hash( 'sha256', 'different contract' ) )['renewal'], 'Contract mismatch not renewed' );
check( !$fence(), 'Wrong contract leaves no open fence' );

// Literal witness must not silently certify a nonliteral affected source.
$publish();
$save( $parentTitle, '{{Argument|justifications={{Justification|page=WD incremental child|' .
	$config['childDisplayTitleParam'] . '=[[WD incremental child|Child]]}}}}' );
$cold( $parentId );
same( 'incomplete-evidence', $renew()['renewal'], 'Dynamic/unknown literal source cannot renew baseline' );
check( !$fence(), 'Unsupported witness leaves gate closed' );

// A shared template can be repaired, but never by this narrow renewal.
$save( $parentTitle, $parentText );
$cold( $parentId );
same( 'no-valid-baseline', $renew()['renewal'], 'Restore literal source without issuing baseline' );
$publish();
$record( $template, $templateRevision->getPageId() );
same( 'unsupported-scope', $renew()['renewal'], 'Shared template scope deliberately cannot carry forward' );
check( !$fence(), 'Template repair requires independent revalidation' );

// A redirect flag alone cannot carry the existing baseline. Use an
// unreferenced redirect outside the main namespace so the exclusion
// witness, rather than a candidate parent's edge audit, must reject it.
$publish();
$invalidRedirect = Title::newFromText( 'WD renewal nonlocal redirect' );
$save( $invalidRedirect, '#REDIRECT [[Template:Argument]]' );
$result = $renew();
same( 'incomplete-evidence', $result['renewal'], 'Non-main redirect is not a supported exclusion witness' );
check( !$fence(), 'Unwitnessed redirect cannot reopen the gate' );
echo "OK: $language {$db->getType()} unsupported redirect exclusion veto\n";

// A late global marker is never a resumable ordinary token. Keep it
// pending, invalidate the old baseline, and reject initial publication.
$publish();
$record( $parentTitle, $parentId );
$plan = $prepare();
$record( $otherTitle, $otherId );
$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
$result = $plan->applyWithExperimentalRenewal( $contract, $language );
$commit();
same( 'global-pending', $result['renewal'], 'Global quarantine prevents baseline retention' );
same( null, $result['valid_until'], 'No retained expiry after global quarantine' );
check( !$fence(), 'Global marker vetoes read' );
$pending = Journal::pending( $db );
same( [ -2, NS_MAIN ], array_column( $pending, 'namespace' ), 'Global and unrelated tokens both remain' );
$epoch = Journal::epoch( $db );
$commit();
check( !Journal::checkpoint( $db, $epoch, $contract, $expiry, time() ), 'Initial publication rejects dirty queue' );
$commit();
if ( $observer !== null ) {
	$observer->close();
}
echo "OK: $language {$db->getType()} experimental incremental checkpoint, real red-link repair, atomic rollback, original expiry, repeated repair, retained pending batches, contract/expiry/unknown/template/global vetoes\n";
