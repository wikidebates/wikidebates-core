<?php

/** Real native projections + transactional dirty token reconciliation. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphNavigationImpact.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphScopedFence.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphScopedPublication.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopePublication as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use Wikimedia\Rdbms\ILoadBalancer;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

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
$user = User::newSystemUser( 'WD repair batch fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph repair batch fixture' ) );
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
$save( $template, '{{#argument:render|lang=' . $language . '|justifications={{{fixture|}}}}}' );
$target = Title::newFromText( 'WD repair batch target' );
$parent = Title::newFromText( 'WD repair batch parent' );
$parentRevision = $save( $parent, '{{' . $config['argumentTemplate'] . '|fixture=' .
	$target->getPrefixedText() . '⟬Label⟬⟭}}' );
$parentId = $parentRevision->getPageId();
$isolated = $save( Title::newFromText( 'WD impact independent argument' ), '{{' . $config['argumentTemplate'] . '}}' );
$isolatedId = $isolated->getPageId();
$cold( $isolatedId );
same( 'staged', GraphStore::inspectPage( $isolatedId, true, true )['write'], 'Seed independent argument for impact diagnostic' );
$commit();
// Separate independent component with nonempty parent navigation.
$scopeChildTitle = Title::newFromText( 'WD scope independent child' );
$scopeParentTitle = Title::newFromText( 'WD scope independent parent' );
$scopeChild = $save( $scopeChildTitle, '{{' . $config['argumentTemplate'] . '}}' );
$scopeParent = $save( $scopeParentTitle, '{{' . $config['argumentTemplate'] . '|fixture=' .
	$scopeChildTitle->getPrefixedText() . '⟬Independent parent relation⟬⟭}}' );
$scopeChildId = $scopeChild->getPageId();
$scopeParentId = $scopeParent->getPageId();
foreach ( [ $scopeChildId, $scopeParentId ] as $id ) {
	$cold( $id );
	same( 'staged', GraphStore::inspectPage( $id, true, true )['write'], 'Seed independent nonempty navigation' );
	$commit();
}
$cold( $parentId );
same( 'staged', GraphStore::inspectPage( $parentId, true, true )['write'], 'Seed actual red-link projection' );
$commit();
$edge = static fn (): object => $db->newSelectQueryBuilder()->select( [ 'wage_resolution', 'wage_child' ] )
	->from( GraphStore::EDGES )->where( [ 'wage_parent' => $parentId ] )->caller( __METHOD__ )->fetchRow();
same( 'missing', $edge()->wage_resolution, 'Initial target is missing' );
$commit();
$now = time();
$contract = hash( 'sha256', 'synthetic repair integration fixture' );
$epoch = static fn (): int => Journal::epoch( $db );
$fence = static fn (): bool => Journal::matchesFence( $db, $contract, $now );
$publish = static function () use ( $db, $epoch, $commit, $contract, $now ): void {
	$observed = $epoch();
	$commit();
	check( Journal::checkpoint( $db, $observed, $contract, $now + 3600, $now ), 'Fixture-only checkpoint' );
	$commit();
};
$publish();
check( $fence(), 'Fixture fence initially matches' );
$commit();
check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Empty index is not a current generation' );
$commit();
$baselineIndex = ArgumentGraphDependencyIndex::initializeFixture( $db );
$commit();
same( false, $baselineIndex['authoritative'], 'Lab generation never certifies the graph' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Initial shadow generation matches repair epoch' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Exact initial shadow rows' );
$commit();
$syncIndex = static function ( IDatabase $connection, int $from, int $to, array $sources ): void {
	ArgumentGraphDependencyIndex::synchronize( $connection, $from, $to, $sources );
};
$checkIndexCount = static function () use ( $db ): void {
	$audit = ArgumentGraphDependencyIndex::audit( $db );
	same( 'matching', $audit['status'], 'Exact independently normalized shadow rows' );
	$count = $db->newSelectQueryBuilder()->select( 'wdg_rows' )
		->from( ArgumentGraphDependencyIndex::GENERATION )->where( [ 'wdg_id' => 1 ] )
		->caller( __METHOD__ )->fetchField();
	check( $count !== false, 'Generation control exists' );
	same( $audit['actual'], (int)$count, 'Maintained generation row count matches exact audit' );
};
$checkIndexCount();
$commit();
$cleanScopeWalk = GraphTraversal::walk( $db, $scopeChildId, 'up', 10000, $contract, time() );
same( 'candidate', $cleanScopeWalk['status'], 'Independent clean baseline traversal' );
$commit();
$scopePrimary = $db->getType() === 'mysql' ? $services->getDBLoadBalancer()->getConnection(
	ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT ) : null;
$cleanNavigation = $scopePrimary ? GraphParentNavigation::observeCurrentOnPrimary(
	$scopePrimary, $scopeChildId, $scopeChildTitle->getDBkey(), $scopeChild->getId(), $language, $contract ) : null;
if ( $scopePrimary ) {
	same( 'candidate', $cleanNavigation['status'], 'Independent clean baseline current navigation' );
	same( [ $scopeParentTitle->getPrefixedText() ], $cleanNavigation['navigation']->justificationParents,
		'Baseline has a real independent parent' );
	check( isset( $cleanNavigation['cache_stamp'] ), 'Normal reader produces its ordinary diagnostic cache stamp' );
}

$identity = static fn ( Title $title, int $id ): array =>
	[ 'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(), 'page' => $id ];
$record = static function ( array $entries ) use ( $db, $commit ): void {
	$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, $entries ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
if ( $db->getType() === 'mysql' ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase, true );
} else {
	// SQLite exercises the actual PHP journal and real pre-commit edit event.
	// It is not a proof of SQLite mutation capture outside normal saves.
	$services->getHookContainer()->register( 'RevisionFromEditComplete',
		static function ( $page, RevisionRecord $revision ) use ( $db ): void {
			$title = $revision->getPageAsLinkTarget();
			Journal::record( $db, [ [
				'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(),
				'page' => $revision->getPageId(),
			] ] );
		} );
}
$before = $epoch();
$commit();
$child = $save( $target, '{{' . $config['argumentTemplate'] . '}}' );
$childId = $child->getPageId();
$cold( $childId );
$cold( $parentId );
same( $before, $epoch(), 'Source edit leaves repair epoch alone' );
check( !$fence(), 'Actual mutation makes dirty queue veto old checkpoint' );
$commit();
$impact = ArgumentGraphNavigationImpact::observe( $db, $contract );
$commit();
same( 'candidate', $impact['status'], 'Real formerly missing target has bounded navigation impact' );
check( in_array( $parentId, $impact['ids'], true ) && in_array( $childId, $impact['ids'], true ),
	'Actual parent and newly resolved child are in the diagnostic scope' );
check( !in_array( $isolatedId, $impact['ids'], true ), 'Independent real argument stays outside impact' );
same( false, $impact['authoritative'], 'Impact never authorizes rendering' );
$readScoped = static function ( int $id ) use ( $db, $impact, $contract ): bool {
	$condition = ArgumentGraphScopedFence::predicate( $db, $id, $contract, $impact['witness'], time() );
	return $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $id, $condition ] )->caller( __METHOD__ )->fetchField() !== false;
};
check( $readScoped( $isolatedId ), 'Diagnostic same-SELECT accepts actual independent argument' );
check( !$readScoped( $parentId ), 'Diagnostic closes affected actual parent' );
check( !$fence(), 'Diagnostic does not open the production read fence' );
$commit();
echo 'WD_NAVIGATION_IMPACT_REAL=PASS ' . $language . ' ' . $db->getType() . "\n";
$scopedWalk = static function ( int $id, array $witness ) use ( $db, $contract, $commit ): array {
	$result = GraphTraversal::walkExperimentalScoped( $db, $id, 10000, $contract, time(), $witness );
	$commit();
	return $result;
};
$witness = $impact['witness'];
$current = $scopedWalk( $scopeChildId, $witness );
same( 'candidate', $current['status'], 'Real recursive read succeeds for independent component while globally closed' );
same( $cleanScopeWalk['direct'], $current['direct'], 'Independent typed parents match clean baseline exactly' );
same( $cleanScopeWalk['selected_paths'], $current['selected_paths'], 'Independent paths match clean baseline' );
same( $cleanScopeWalk['nodes'], $current['nodes'], 'Independent ancestor closure unchanged' );
same( false, $current['authoritative'], 'Scoped traversal is not authoritative' );
check( !isset( $current['fence_matched'] ) && $current['scoped_diagnostic'], 'No ordinary fence marker' );
same( 'unavailable', $scopedWalk( $parentId, $witness )['status'], 'Affected source remains closed' );
same( 'unavailable', $scopedWalk( $childId, $witness )['status'], 'Newly related target remains closed' );
$conflict = $witness;
$conflict['impact'][] = $scopeParentId;
same( 'scope-closure-conflict', $scopedWalk( $scopeChildId, $conflict )['reason'],
	'An impacted ancestor vetoes the entire path' );
if ( $scopePrimary ) {
	$scopedCurrent = static fn ( array $proof, ?int $revision = null ): array =>
		GraphParentNavigation::observeExperimentalScopedOnPrimary(
			$scopePrimary, $scopeChildId, $scopeChildTitle->getDBkey(), $revision ?? $scopeChild->getId(),
			$language, $contract, $proof );
	$navigation = $scopedCurrent( $witness );
	same( 'candidate', $navigation['status'], 'Real fresh primary checks every current public ancestor' );
	same( (array)$cleanNavigation['navigation'], (array)$navigation['navigation'], 'Real six navigation lists unchanged' );
	same( 2, $navigation['current_public_nodes_observed'], 'Both current public identities verified' );
	check( $navigation['scoped_diagnostic'] && !$navigation['authoritative'], 'Explicit nonauthoritative result' );
	foreach ( [ 'cache_stamp', 'cache_witness', 'fence_matched' ] as $key ) {
		check( !array_key_exists( $key, $navigation ), 'Scoped diagnostic never emits ' . $key );
	}
	same( 'unavailable', $scopedCurrent( $witness, $scopeChild->getId() + 1 )['status'], 'Wrong requested revision rejected' );
	same( 'unavailable', GraphParentNavigation::observeCurrentOnPrimary(
		$scopePrimary, $scopeChildId, $scopeChildTitle->getDBkey(), $scopeChild->getId(), $language, $contract )['status'],
		'Ordinary production read still closed' );
	$scopePrimary->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	same( 'fresh-primary-required', $scopedCurrent( $witness )['reason'], 'Old caller transaction refused' );
	$scopePrimary->cancelAtomic( __METHOD__ );
}
// Stale generation closes the same SELECT, not just a prior preflight.
$db->update( ArgumentGraphDependencyIndex::GENERATION, [ 'wdg_epoch' => $before + 1 ],
	[ 'wdg_id' => 1 ], __METHOD__ );
$commit();
same( 'unavailable', $scopedWalk( $scopeChildId, $witness )['status'], 'Stale dependency generation vetoes traversal' );
if ( $scopePrimary ) {
	same( 'unavailable', $scopedCurrent( $witness )['status'], 'Stale generation vetoes real reader' );
}
$db->update( ArgumentGraphDependencyIndex::GENERATION, [ 'wdg_epoch' => $before ],
	[ 'wdg_id' => 1 ], __METHOD__ );
$commit();
same( 'candidate', $scopedWalk( $scopeChildId, $witness )['status'], 'Restored fixture generation matches again' );

// A real journal token replacement invalidates the previously prepared
// scope, even when the dirty identity and graph epoch stay the same.
$record( [ $witness['entries'][0] ] );
same( 'unavailable', $scopedWalk( $scopeChildId, $witness )['status'], 'Superseded token vetoes real recursive read' );
if ( $scopePrimary ) {
	same( 'unavailable', $scopedCurrent( $witness )['status'], 'Superseded token vetoes real current reader' );
}
$impact = ArgumentGraphNavigationImpact::observe( $db, $contract );
$commit();
same( 'candidate', $impact['status'], 'Fresh scope from real changed source projections' );
same( 'candidate', $scopedWalk( $scopeChildId, $impact['witness'] )['status'], 'Fresh exact witness can be observed' );
if ( $scopePrimary ) {
	same( 'candidate', $scopedCurrent( $impact['witness'] )['status'], 'Fresh real primary observation' );
}
echo 'WD_SCOPED_NAVIGATION_WALK=PASS ' . $language . ' ' . $db->getType() . "\n";
if ( $scopePrimary ) {
	echo 'WD_SCOPED_NAVIGATION_CURRENT=PASS ' . $language . " mysql\n";
}
// Private producer computes the full scope and independently checks the
// complete index. No caller-supplied impact is accepted by the publisher.
$prepareScope = static function () use ( $db, $contract, $commit ): array {
	$result = ArgumentGraphScopedPublication::prepareFixture( $db, $contract );
	$commit();
	return $result;
};
$publishScope = static function ( array $prepared ) use ( $db, $commit ): array {
	same( 'prepared', $prepared['status'], 'Real private publisher prepared the scope' );
	$result = $prepared['publication']->publishFixture( $db );
	$commit();
	return $result;
};
$loadScope = static function () use ( $db, $contract, $commit ): ?array {
	$result = Publication::load( $db, $contract, time() );
	$commit();
	return $result;
};
$publishedCurrent = static fn (): array => GraphParentNavigation::observePublishedExperimentalOnPrimary(
	$scopePrimary, $scopeChildId, $scopeChildTitle->getDBkey(), $scopeChild->getId(), $language, $contract );
same( null, $loadScope(), 'No publication before the private producer runs' );
if ( $scopePrimary ) {
	same( 'publication-unavailable', $publishedCurrent()['reason'], 'Published reader has no caller fallback' );
}
// Even a same-epoch incomplete shadow index cannot prepare a published
// witness. Restore exactly the removed disposable observation afterwards.
$dependencyKey = [
	'wdi_source' => $scopeParentId, 'wdi_namespace' => NS_MAIN, 'wdi_title' => '',
	'wdi_page' => $scopeChildId, 'wdi_reason' => 'resolved-child',
];
$db->delete( ArgumentGraphDependencyIndex::TABLE, $dependencyKey, __METHOD__ );
same( 1, $db->affectedRows(), 'Remove one actual resolved-child dependency from the fixture index' );
$commit();
same( 'index-unavailable', $prepareScope()['reason'], 'Independent audit rejects incomplete same-epoch index' );
same( null, $loadScope(), 'Incomplete index has no publication' );
$db->insert( ArgumentGraphDependencyIndex::TABLE, $dependencyKey, __METHOD__ );
$commit();
$preparedScope = $prepareScope();
same( 'published', $publishScope( $preparedScope )['status'], 'Private scope publication commits' );
$firstPublished = $loadScope();
check( is_array( $firstPublished ), 'Load exact privately published witness' );
same( $impact['ids'], $firstPublished['impact'], 'Publication contains the real conservative scope' );
same( 'candidate', $scopedWalk( $scopeChildId, $firstPublished )['status'], 'Published scope used in real CTE' );
same( 'unavailable', $scopedWalk( $childId, $firstPublished )['status'], 'Published affected subject remains closed' );
if ( $scopePrimary ) {
	$navigation = $publishedCurrent();
	same( 'candidate', $navigation['status'], 'Published reader finds exact current navigation without caller proof' );
	same( (array)$cleanNavigation['navigation'], (array)$navigation['navigation'], 'Published six lists match clean baseline' );
	check( $navigation['scoped_diagnostic'] && !$navigation['authoritative'], 'Published diagnostic is not authoritative' );
	foreach ( [ 'cache_stamp', 'cache_witness', 'fence_matched' ] as $key ) {
		check( !array_key_exists( $key, $navigation ), 'Published diagnostic never emits ' . $key );
	}
}

// Changing the witness contents without changing the publication identity
// cannot authorize a different scope. Even if its journal tokens match.
$forged = $firstPublished;
$forged['impact'][] = $scopeParentId;
same( 'unavailable', $scopedWalk( $scopeChildId, $forged )['status'], 'Altered payload rejected' );
// A falsified exclusion set that would make an affected subject look
// independent must also fail the publication binding, not only the
// conservative closure check. Leave the actual dirty IDs present.
$forged = $firstPublished;
$dirtyIds = array_column( $forged['entries'], 'page' );
if ( !in_array( $parentId, $dirtyIds, true ) ) {
	$forged['impact'] = array_values( array_diff( $forged['impact'], [ $parentId ] ) );
	same( 'unavailable', $scopedWalk( $parentId, $forged )['status'], 'Omitted affected source cannot use published identity' );
}
$forged = $firstPublished;
$forged['publication']['nonce'] = str_repeat( 'a', 32 );
same( 'unavailable', $scopedWalk( $scopeChildId, $forged )['status'], 'Forged publication identity rejected' );

// A new publication for the very same tokens and scope still retires
// the previous observation; no old publication may cross the boundary.
same( 'published', $publishScope( $preparedScope )['status'], 'Republish same observation with fresh identity' );
$secondPublished = $loadScope();
check( is_array( $secondPublished ) &&
	$firstPublished['publication']['nonce'] !== $secondPublished['publication']['nonce'], 'New unique publication identity' );
same( 'unavailable', $scopedWalk( $scopeChildId, $firstPublished )['status'], 'Previous publication revoked in CTE' );
same( 'candidate', $scopedWalk( $scopeChildId, $secondPublished )['status'], 'Replacement publication works' );

// A prepared-but-not-yet-published scope must not replace the valid row
// after a same-identity token replacement. Old published scope also closes.
$record( [ $secondPublished['entries'][0] ] );
same( null, $loadScope(), 'Token change invalidates published scope' );
same( 'unavailable', $publishScope( $preparedScope )['status'], 'Stale preparation refused under writer lock' );
if ( $scopePrimary ) {
	same( 'publication-unavailable', $publishedCurrent()['reason'], 'Published reader rejects old exact tokens' );
}
$sharedScope = $prepareScope();
same( 'published', $publishScope( $sharedScope )['status'], 'Recompute scope from current tokens' );
check( $sharedScope['repair_batch'] instanceof GraphRepairBatch, 'Publication returns the real prepared repair object' );
check( $sharedScope['prepared_sources'] >= 2, 'Shared plan includes both actual sources' );
$published = $loadScope();
check( is_array( $published ), 'Current publication available' );

// Corrupt bytes before loading, then restore exact lab bytes; the loader
// rejects rather than parsing a substituted impact. Expiry never extends
// the original observation. The explicit test clock avoids real sleeps.
$raw = $db->newSelectQueryBuilder()->select( 'wsp_payload' )->from( Publication::TABLE )
	->where( [ 'wsp_id' => 1 ] )->caller( __METHOD__ )->fetchField();
$commit();
$db->update( Publication::TABLE, [ 'wsp_payload' => '{}' ], [ 'wsp_id' => 1 ], __METHOD__ );
$commit();
same( null, $loadScope(), 'Corrupted publication payload refused' );
$db->update( Publication::TABLE, [ 'wsp_payload' => $raw ], [ 'wsp_id' => 1 ], __METHOD__ );
$commit();
same( null, Publication::load( $db, $contract, $published['publication']['until'] ), 'Expired publication refused' );
$commit();
same( 'candidate', $scopedWalk( $scopeChildId, $published )['status'], 'Exact current fixture publication still valid' );
echo 'WD_SCOPED_NAVIGATION_PUBLICATION=PASS ' . $language . ' ' . $db->getType() . "\n";

$prepare = static function ( int $limit = 25 ) use ( $commit ): array {
	$plan = GraphRepairBatch::prepare( 25, $limit, true );
	$commit();
	return $plan;
};
$plan = $prepare( 1 );
same( 'scope-too-large', $plan['status'], 'Parent and child cannot be partially acknowledged' );
$plan = [ 'status' => 'prepared', 'batch' => $sharedScope['repair_batch'],
	'sources' => $sharedScope['prepared_sources'] ];
same( 'prepared', $plan['status'], 'Use the actual scope preparation for repair, not another plan or parse' );
check( $plan['sources'] >= 2, 'Both parent and child in shared scope' );
$observer = $db->getType() === 'mysql' ? new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ) : null;
$observedEdge = static function () use ( $observer, $parentId ): string {
	return $observer->query( "SELECT wage_resolution FROM wk_argument_graph_edge WHERE wage_parent=$parentId" )
		->fetch_assoc()['wage_resolution'];
};
$observedPending = static fn (): int => (int)$observer->query(
	'SELECT COUNT(*) AS n FROM wk_argument_graph_change WHERE wagc_namespace<>-1'
)->fetch_assoc()['n'];
$indexRelation = static fn (): int => (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
	->from( ArgumentGraphDependencyIndex::TABLE )->where( [
		'wdi_source' => $parentId, 'wdi_page' => $childId, 'wdi_reason' => 'resolved-child',
	] )->caller( __METHOD__ )->fetchField();
$observedIndex = static fn (): int => (int)$observer->query(
	"SELECT COUNT(*) AS n FROM wd_lab_graph_dependency_index
	WHERE wdi_source=$parentId AND wdi_page=$childId AND wdi_reason='resolved-child'"
)->fetch_assoc()['n'];
$observedIndexEpoch = static fn (): int => (int)$observer->query(
	'SELECT wdg_epoch FROM wd_lab_graph_dependency_generation WHERE wdg_id=1'
)->fetch_assoc()['wdg_epoch'];
same( 0, $indexRelation(), 'Missing child has no resolved-ID observation yet' );
$commit();
if ( $observer !== null ) {
	$pendingBefore = $observedPending();
	same( 0, $observedIndex(), 'Independent reader sees old index' );
	same( $before, $observedIndexEpoch(), 'Independent reader sees old generation' );
	same( 'missing', $observedEdge(), 'Other connection sees old edge before repair' );
	check( $pendingBefore >= 1, 'Other connection sees pending identities' );
}
// Keep the outer transaction open to test visibility and rollback of a
// successful nested batch. No parsing occurs under these writer locks.
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
$result = $plan['batch']->applyWithExperimentalIndex( $syncIndex );
same( 'reconciled-candidates', $result['status'], 'Real graph repaired inside transaction' );
same( true, $result['index_synchronized'], 'Actual repair synchronizes exact prepared source set' );
same( 1, $indexRelation(), 'Writer sees resolved child index row' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Writer sees matching new generation' );
$checkIndexCount();
same( 'argument', $edge()->wage_resolution, 'Writer sees resolved edge' );
same( $childId, (int)$edge()->wage_child, 'Resolved actual new child ID' );
same( [], Journal::pending( $db ), 'Writer sees exact tokens acknowledged' );
check( !$fence(), 'Repair does not publish a checkpoint' );
if ( $observer !== null ) {
	same( 'missing', $observedEdge(), 'Uncommitted graph write invisible to other connection' );
	same( $pendingBefore, $observedPending(), 'Uncommitted acknowledgement invisible too' );
	same( 0, $observedIndex(), 'Uncommitted index row invisible to independent reader' );
	same( $before, $observedIndexEpoch(), 'Independent reader retains old index generation' );
}
$db->cancelAtomic( __METHOD__ );
$commit();
same( 'missing', $edge()->wage_resolution, 'Outer rollback restores old graph' );
check( Journal::pending( $db ) !== [], 'Outer rollback restores dirty entries' );
same( $before, $epoch(), 'Outer rollback restores epoch' );
same( 0, $indexRelation(), 'Outer rollback restores old index rows' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Outer rollback restores index generation' );
$commit();

// Force an actual post-index-write failure; the outer section must undo
// the real repair, exact acknowledgements AND the index update.
$beforeFailure = Journal::pending( $db );
$commit();
try {
	$plan['batch']->applyWithExperimentalIndex( static function ( IDatabase $connection, int $from, int $to,
		array $sources ) use ( $syncIndex ): void {
		$syncIndex( $connection, $from, $to, $sources );
		throw new RuntimeException( 'fixture-index-injected-failure' );
	} );
	throw new RuntimeException( 'Expected index failure was not raised' );
} catch ( RuntimeException $error ) {
	same( 'fixture-index-injected-failure', $error->getMessage(), 'Injected index failure propagated' );
}
$commit();
same( 'missing', $edge()->wage_resolution, 'Index failure rolls graph back' );
same( $beforeFailure, Journal::pending( $db ), 'Index failure restores exact dirty tokens' );
same( $before, $epoch(), 'Index failure restores repair epoch' );
same( 0, $indexRelation(), 'Index failure rolls shadow rows back' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Index failure restores old generation' );
$commit();
$result = $plan['batch']->applyWithExperimentalIndex( $syncIndex );
$commit();
same( 'reconciled-candidates', $result['status'], 'Same valid batch can retry after rollback' );
same( null, $loadScope(), 'Committed graph repair retires the old published witness' );
if ( $scopePrimary ) {
	same( 'publication-unavailable', $publishedCurrent()['reason'], 'Published reader cannot reuse scope after repair' );
}
same( 'argument', $edge()->wage_resolution, 'Committed edge resolved' );
same( [], Journal::pending( $db ), 'Committed acknowledgements drained queue' );
echo 'WD_SCOPED_NAVIGATION_SHARED_BATCH=PASS ' . $language . ' ' . $db->getType() .
	' prepared=' . $plan['sources'] . "\n";
check( !$fence(), 'No certification even with empty queue' );
same( 'no-current-baseline', ArgumentGraphNavigationImpact::observe( $db, $contract )['reason'],
	'An advanced repair epoch cannot be treated as the certified old graph' );
if ( $observer !== null ) {
	same( 'argument', $observedEdge(), 'Other connection sees committed graph' );
	same( 0, $observedPending(), 'Other connection sees committed acknowledgements together' );
	same( 1, $observedIndex(), 'Other connection sees committed dependency row' );
	same( $result['epoch'], $observedIndexEpoch(), 'Other connection sees same committed repair/index epoch' );
}
same( 1, $indexRelation(), 'Committed index includes newly resolved child' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Committed index generation matches' );
$checkIndexCount();
$commit();

// A fresh synthetic checkpoint, followed by a real revision of a
// referenced child, creates a multi-source repair. Keep the independent
// component readable through every actual committed partial chunk.
$publish();
$save( $target, '{{' . $config['argumentTemplate'] . "}}\n<!-- scoped chunk revision -->" );
$cold( $childId );
$cold( $parentId );
$continuedScope = $prepareScope();
same( 'prepared', $continuedScope['status'], 'Prepare actual multi-source scope and repair once' );
check( $continuedScope['prepared_sources'] >= 2, 'Multiple prepared sources for scope continuation' );
same( 'published', $publishScope( $continuedScope )['status'], 'Initial scope for prepared campaign' );
$initialScope = $loadScope();
check( is_array( $initialScope ), 'Initial scope before first chunk' );
$partials = 0;
$previousScope = $initialScope;
$continuedResult = $continuedScope['publication']->runFixtureCampaign( $db, 1, static function ( array $report ) use (
	&$partials, &$previousScope, $initialScope, $loadScope, $scopedWalk, $scopeChildId, $parentId, $childId,
	$fence, $db, $commit, $checkIndexCount, $scopePrimary, $publishedCurrent, $cleanNavigation
): void {
	check( !$fence(), 'Global checkpoint stays closed through all repair commits' );
	$checkIndexCount();
	check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Each committed chunk has exact index generation' );
	$commit();
	$current = $loadScope();
	same( 'unavailable', $scopedWalk( $scopeChildId, $previousScope )['status'],
		'Previous publication cannot survive a committed repair epoch change' );
	if ( $report['acknowledged'] > 0 ) {
		same( null, $current, 'Final acknowledged chunk retires the local publication' );
		return;
	}
	$partials++;
	check( is_array( $current ) && isset( $current['continuation'] ), 'Partial chunk has a bound continued publication' );
	same( $initialScope['epoch'], $current['continuation']['origin_epoch'], 'Original certified epoch retained' );
	same( $initialScope['valid_until'], $current['valid_until'], 'No global baseline extension' );
	same( $initialScope['publication']['until'], $current['publication']['until'], 'No publication lifetime extension' );
	same( $initialScope['impact'], $current['impact'], 'Entire original impact retained across chunks' );
	same( $initialScope['entries'], $current['entries'], 'All original dirty tokens still bound' );
	same( $report['planned_sources'] - $report['processed_sources'], count( $current['continuation']['remaining'] ),
		'Only exact committed source prefix consumed' );
	same( 'candidate', $scopedWalk( $scopeChildId, $current )['status'], 'Independent recursive walk during partial repair' );
	same( 'unavailable', $scopedWalk( $parentId, $current )['status'], 'Affected source remains closed' );
	same( 'unavailable', $scopedWalk( $childId, $current )['status'], 'Affected child remains closed' );
	$unbound = array_diff_key( $current, [ 'publication' => true ] );
	same( 'unavailable', $scopedWalk( $scopeChildId, $unbound )['status'], 'Continuation requires exact publication binding' );
	if ( $scopePrimary ) {
		$navigation = $publishedCurrent();
		same( 'candidate', $navigation['status'], 'Actual fresh primary navigation during partial repair' );
		same( (array)$cleanNavigation['navigation'], (array)$navigation['navigation'], 'Independent parent lists still exact' );
		check( !$navigation['authoritative'] && !array_key_exists( 'cache_stamp', $navigation ),
			'Continued diagnostic never opens cache admission' );
	}
	$previousScope = $current;
} );
same( 'reconciled-candidates', $continuedResult['status'], 'Prepared scoped campaign finishes' );
same( $continuedScope['prepared_sources'] - 1, $partials, 'Independent read tested after every partial commit' );
same( [], Journal::pending( $db ), 'Final chunk drained exact original tokens' );
$commit();
same( 'argument', $edge()->wage_resolution, 'Actual relation retained after referenced revision update' );
$commit();
same( null, $loadScope(), 'No local publication after final repair' );
echo 'WD_SCOPED_NAVIGATION_CHUNKS=PASS ' . $language . ' ' . $db->getType() .
	' partials=' . $partials . "\n";

// Exercise adverse boundaries with real source revisions. Ordinary
// repair must still be able to recover after the optional publication
// path stops. No incomplete in-memory cursor is trusted after restart.
$beginFaultScope = static function ( string $name ) use (
	$publish, $save, $target, $config, $cold, $childId, $parentId, $prepareScope, $publishScope, $loadScope
): array {
	$publish();
	$save( $target, '{{' . $config['argumentTemplate'] . "}}\n<!-- scoped fault " . $name . " -->" );
	$cold( $childId );
	$cold( $parentId );
	$prepared = $prepareScope();
	same( 'prepared', $prepared['status'], 'Prepare fault scenario ' . $name );
	check( $prepared['prepared_sources'] >= 2, 'Fault scenario requires multiple actual sources' );
	same( 'published', $publishScope( $prepared )['status'], 'Publish fault scenario ' . $name );
	check( is_array( $loadScope() ), 'Initial publication visible' );
	return $prepared;
};
$recoverFaultScope = static function () use (
	$db, $commit, $syncIndex, $checkIndexCount, $fence, $loadScope, $edge
): void {
	// Fresh ordinary planning does not require the old publication or
	// an in-memory cursor. It cannot certify coverage by itself.
	$recovered = GraphRepairBatch::runCampaign( 100, 1, true, 100, null, true, false, false, $syncIndex );
	same( 'reconciled-candidates', $recovered['status'], 'Fresh ordinary indexed campaign recovers unfinished work' );
	same( [], Journal::pending( $db ), 'Recovery acknowledges current exact tokens' );
	check( !$fence(), 'Recovery alone never certifies global coverage' );
	check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Recovered generation matches' );
	$checkIndexCount();
	same( 'argument', $edge()->wage_resolution, 'Actual referenced relation recovered' );
	$commit();
	same( null, $loadScope(), 'Old local publication cannot survive ordinary recovery' );
};

foreach ( [ 'replacement', 'additional', 'interrupt' ] as $fault ) {
	$prepared = $beginFaultScope( $fault );
	$before = $epoch();
	$entries = Journal::pending( $db );
	$commit();
	$partialEpoch = null;
	$partial = null;
	$currentEntries = null;
	$committed = 0;
	try {
		$result = $prepared['publication']->runFixtureCampaign( $db, 1, static function ( array $report ) use (
			$fault, &$partialEpoch, &$partial, &$currentEntries, &$committed, $db, $commit, $record,
			$identity, $scopeParentTitle, $scopeParentId, $loadScope, $scopedWalk, $scopeChildId,
			$entries, $checkIndexCount, $scopePrimary, $publishedCurrent
		): void {
			$committed = $report['committed_chunks'];
			same( 1, $committed, 'Only the first chunk may commit before interruption or token conflict' );
			same( 0, $report['acknowledged'], 'No token acknowledged before final chunk' );
			$partial = $loadScope();
			check( is_array( $partial ) && isset( $partial['continuation'] ), 'First continuation published' );
			$partialEpoch = $partial['epoch'];
			same( 'candidate', $scopedWalk( $scopeChildId, $partial )['status'], 'Independent read available at commit boundary' );
			$checkIndexCount();
			$commit();
			if ( $fault === 'interrupt' ) {
				throw new RuntimeException( 'fixture-scoped-campaign-interrupted' );
			}
			$record( [ $fault === 'replacement' ? $entries[0] :
				$identity( $scopeParentTitle, $scopeParentId ) ] );
			$currentEntries = Journal::pending( $db );
			$commit();
			check( $currentEntries !== $entries, 'Exact journal set changed between committed chunks' );
			same( count( $entries ) + ( $fault === 'additional' ? 1 : 0 ), count( $currentEntries ),
				'New identity versus same-identity replacement' );
			same( null, $loadScope(), 'New token immediately closes published reader' );
			same( 'unavailable', $scopedWalk( $scopeChildId, $partial )['status'], 'Cached witness cannot bypass new token' );
			if ( $scopePrimary ) {
				same( 'publication-unavailable', $publishedCurrent()['reason'], 'Fresh primary refuses superseded continuation' );
			}
		} );
		check( $fault !== 'interrupt', 'Interruption must actually throw' );
		same( 'scope-publication-unavailable', $result['status'], 'Next chunk refuses superseded publication' );
		same( 1, $result['committed_chunks'], 'Earlier transaction remains committed' );
		same( 0, $result['acknowledged'], 'Superseded campaign acknowledges nothing' );
	} catch ( RuntimeException $error ) {
		same( 'interrupt', $fault, 'Unexpected failure is not an interruption test' );
		same( 'fixture-scoped-campaign-interrupted', $error->getMessage(), 'Injected interruption propagated' );
		$currentEntries = $entries;
	}
	$commit();
	same( 1, $committed, 'Exactly one real commit before fault' );
	check( $partialEpoch > $before, 'Actual first graph write remains committed' );
	same( $partialEpoch, $epoch(), 'No second graph write after fault' );
	same( $currentEntries, Journal::pending( $db ), 'Every current dirty token retained exactly' );
	$checkIndexCount();
	$commit();
	if ( $fault === 'interrupt' ) {
		// The committed continuation may still be read until it expires,
		// but the original producer cannot restart from its old baseline.
		same( $partial, $loadScope(), 'Last committed local witness intact after interruption' );
		same( null, Publication::load( $db, $contract, $partial['publication']['until'] ),
			'Interrupted local witness closes at original expiry' );
		$commit();
		same( 'unavailable', $prepared['publication']->runFixtureCampaign( $db, 1 )['status'],
			'Original in-memory campaign cannot restart from partial baseline' );
	}
	$recoverFaultScope();
}
echo 'WD_SCOPED_NAVIGATION_INTERRUPTION=PASS ' . $language . ' ' . $db->getType() . "\n";

// Fail after the publication update of the SECOND chunk, inside the
// actual repair transaction. The first graph/index/publication commit
// remains; the second graph/index/acknowledgements/publication rolls back.
$prepared = $beginFaultScope( 'publication-rollback' );
$committedScope = null;
$committedEpoch = null;
$committedEntries = null;
$attempts = 0;
try {
	$prepared['publication']->runFixtureCampaign( $db, 1,
		static function ( array $report ) use (
			&$committedScope, &$committedEpoch, &$committedEntries, $db, $commit, $loadScope
		): void {
			same( 1, $report['committed_chunks'], 'Only the first chunk committed' );
			$committedScope = $loadScope();
			check( is_array( $committedScope ), 'First committed publication available' );
			$committedEpoch = $committedScope['epoch'];
			$committedEntries = Journal::pending( $db );
			$commit();
		},
		static function ( IDatabase $connection, int $before, int $after, array $ids ) use ( &$attempts ): void {
			check( $connection->trxLevel() > 0 && $after > $before, 'Fault injected inside actual graph transaction' );
			if ( ++$attempts === 2 ) {
				throw new RuntimeException( 'fixture-scoped-publication-rollback' );
			}
		}
	);
	throw new RuntimeException( 'Expected continued publication failure was not raised' );
} catch ( RuntimeException $error ) {
	same( 'fixture-scoped-publication-rollback', $error->getMessage(), 'Post-publication-write failure propagated' );
}
$commit();
same( 2, $attempts, 'Both real chunk writes attempted' );
same( $committedEpoch, $epoch(), 'Second graph epoch rolled back' );
same( $committedEntries, Journal::pending( $db ), 'Final or partial token changes rolled back' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Second index generation rolled back' );
$checkIndexCount();
$commit();
same( $committedScope, $loadScope(), 'Exact prior publication restored by transaction rollback' );
same( 'candidate', $scopedWalk( $scopeChildId, $committedScope )['status'], 'Independent observation restored after rollback' );
if ( $scopePrimary ) {
	same( 'candidate', $publishedCurrent()['status'], 'Actual primary reader sees only committed publication' );
}
$recoverFaultScope();
echo 'WD_SCOPED_NAVIGATION_ROLLBACK=PASS ' . $language . ' ' . $db->getType() . "\n";

// Replace then restore the actual parent relation. Index synchronization
// must remove obsolete rows, not just append new ones.
$originalSource = '{{' . $config['argumentTemplate'] . '|fixture=' .
	$target->getPrefixedText() . '⟬Label⟬⟭}}';
foreach ( [ '{{' . $config['argumentTemplate'] . '}}', $originalSource ] as $step => $text ) {
	$save( $parent, $text );
	$cold( $parentId );
	$changed = $prepare();
	same( 'prepared', $changed['status'], 'Actual relation replacement repair prepared' );
	same( 'reconciled-candidates', $changed['batch']->applyWithExperimentalIndex( $syncIndex )['status'],
		'Relation replacement and index commit together' );
	$commit();
	same( $step, $indexRelation(), 'Obsolete resolved-child row removed then recreated' );
	check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Replacement generation matches' );
	$checkIndexCount();
	$commit();
}

// A formerly indexed argument becomes a redirect. The real exclusion
// writer must remove both its state and ALL old index observations.
$isolatedTitle = Title::newFromText( 'WD impact independent argument' );
$indexSourceRows = static fn (): int => (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
	->from( ArgumentGraphDependencyIndex::TABLE )->where( [ 'wdi_source' => $isolatedId ] )
	->caller( __METHOD__ )->fetchField();
check( $indexSourceRows() > 0, 'Independent source was indexed' );
$commit();
$save( $isolatedTitle, '#REDIRECT [[' . $target->getPrefixedText() . ']]' );
$excluded = $prepare();
same( 'prepared', $excluded['status'], 'Actual redirect exclusion prepared' );
$excludedResult = $excluded['batch']->applyWithExperimentalIndex( $syncIndex );
same( 'reconciled-candidates', $excludedResult['status'], 'Exclusion and index commit together' );
check( ( $excludedResult['writes']['excluded-cleared'] ?? 0 ) >= 1, 'Real exclusion writer ran' );
$commit();
same( 0, $indexSourceRows(), 'Excluded source retains no obsolete index rows' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Exclusion generation matches' );
$checkIndexCount();
$commit();
// Restore the public argument before the unrelated original tests.
$save( $isolatedTitle, '{{' . $config['argumentTemplate'] . '}}' );
$cold( $isolatedId );
$restored = $prepare();
same( 'prepared', $restored['status'], 'Former redirect restores argument' );
same( 'reconciled-candidates', $restored['batch']->applyWithExperimentalIndex( $syncIndex )['status'],
	'Restoration and index commit together' );
$commit();
check( $indexSourceRows() > 0, 'Restored source indexed again' );
$checkIndexCount();
$commit();

// The direct maintenance path uses the same shadow synchronization
// without acknowledging an editorial token or issuing a checkpoint.
$direct = GraphStore::preparePage( $parentId, true, true );
$commit();
$directBefore = $epoch();
$commit();
same( 'unchanged-edges', GraphStore::applyPrepared( $direct, $syncIndex ), 'Direct prepared writer synchronizes index' );
$commit();
same( $directBefore + 1, $epoch(), 'Direct writer advances real repair epoch' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Direct writer advances index generation too' );
$checkIndexCount();
same( [], Journal::pending( $db ), 'Direct writer acknowledges no token' );
$commit();

// A later dirty token can supersede a prepared scope without changing the
// actual source revision. Force the conflict at acknowledgement, after the
// graph writes and at least one earlier acknowledgement.
$record( [ $identity( $parent, $parentId ), $identity( $target, $childId ) ] );
$plan = $prepare();
same( 'prepared', $plan['status'], 'Two-entry repair prepared' );
$pending = Journal::pending( $db );
$commit();
$last = end( $pending );
$record( [ $last ] );
$expected = Journal::pending( $db );
$oldEpoch = $epoch();
$commit();
$result = $plan['batch']->applyWithExperimentalIndex( static function (): void {
	throw new RuntimeException( 'Index synchronizer must not run for a failed repair' );
} );
$commit();
same( 'superseded-token', $result['status'], 'Late token conflict cancels entire batch' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Late token conflict does not advance index generation' );
same( $expected, Journal::pending( $db ), 'Earlier acknowledgement rolled back, new token retained' );
same( $oldEpoch, $epoch(), 'All graph write epochs rolled back too' );
$commit();

// Even an ordinary explicit graph stage advances the repair epoch, so a
// concurrent worker cannot acknowledge a scope prepared against old rows.
$plan = $prepare();
same( 'prepared', $plan['status'], 'Replacement plan prepared' );
same( 'unchanged-edges', GraphStore::inspectPage( $parentId, true, true )['write'], 'Explicit stage with same edges' );
$commit();
check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Ordinary unindexed writer invalidates shadow generation' );
$commit();
$result = $plan['batch']->apply();
$commit();
same( 'superseded-epoch', $result['status'], 'Competing graph write invalidates old plan' );
same( $expected, Journal::pending( $db ), 'Competing graph stage does not acknowledge source edits' );
$commit();

$plan = $prepare();
same( 'prepared', $plan['status'], 'Fresh plan succeeds' );
$unindexedEpoch = $epoch();
$commit();
try {
	$plan['batch']->applyWithExperimentalIndex( $syncIndex );
	throw new RuntimeException( 'Expected stale generation refusal was not raised' );
} catch ( RuntimeException $error ) {
	same( 'fixture-index-stale-generation', $error->getMessage(), 'No adoption of an unindexed graph epoch' );
}
$commit();
same( $unindexedEpoch, $epoch(), 'Stale-index refusal rolls back candidate repair' );
same( $expected, Journal::pending( $db ), 'Stale-index refusal retains exact dirty tokens' );
check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Stale generation remains unusable' );
$commit();
echo 'WD_DEPENDENCY_INDEX_ATOMIC=PASS ' . $language . ' ' . $db->getType() . "\n";
// Ordinary repair remains available; this laboratory path is never required
// for the production worker. The stale test index is not consumed again.
same( 'reconciled-candidates', $plan['batch']->apply()['status'], 'Latest plan can reconcile' );
$commit();
same( [], Journal::pending( $db ), 'Retry drains only current tokens' );
$commit();
// Real shared-template fanout: bounded staging must not acknowledge the
// template until every planned source has been repaired. This exercises
// several independently committed chunks on both engines.
$list = Title::newFromText( 'Template:WD repair shared list' );
$oldList = $target->getPrefixedText() . '⟬Existing child⟬⟭';
$newList = 'WD repair shared missing⟬Missing child⟬⟭';
$listRevision = $save( $list, $oldList );
$fanout = [];
for ( $i = 0; $i < 7; $i++ ) {
	$source = Title::newFromText( 'WD repair shared source ' . $i );
	$rev = $save( $source, '{{' . $config['argumentTemplate'] . '|fixture={{WD repair shared list}}}}' );
	$fanout[] = $rev->getPageId();
	$cold( $rev->getPageId() );
	same( 'staged', GraphStore::inspectPage( $rev->getPageId(), true, true )['write'],
		'Initial shared projection staged' );
	$commit();
}
$campaign = static fn ( int $maxChunks = 100, ?callable $progress = null ): array =>
	GraphRepairBatch::runCampaign( 100, 3, true, $maxChunks, $progress );
$fanoutCount = static function ( string $resolution ) use ( $db, $fanout, $commit ): int {
	$count = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::EDGES )
		->where( [ 'wage_parent' => $fanout, 'wage_resolution' => $resolution ] )->caller( __METHOD__ )->fetchField();
	$commit();
	return $count;
};
same( 'reconciled-candidates', $campaign()['status'], 'Drain initial shared source creations' );
same( 7, $fanoutCount( 'argument' ), 'All seven old relations resolve' );
$save( $list, $newList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$partial = $campaign( 1 );
same( 'incomplete-campaign', $partial['status'], 'Chunk budget intentionally stops a large scope' );
same( 1, $partial['committed_chunks'], 'Only one write transaction committed' );
same( 3, $partial['processed_sources'], 'Exactly three source IDs in the first chunk' );
same( 0, $partial['acknowledged'], 'No token removed in intermediate chunk' );
$resolved = $fanoutCount( 'missing' );
check( $resolved > 0 && $resolved < 7, 'Partial graph changes persist without clearing dirty work' );
check( Journal::pending( $db ) !== [], 'Interrupted campaign remains pending' );
$commit();
same( 'reconciled-candidates', $campaign()['status'], 'Fresh campaign restarts from durable journal' );
same( 7, $fanoutCount( 'missing' ), 'Every shared source now reflects changed template' );
same( [], Journal::pending( $db ), 'Only completed campaign drains original tokens' );
$commit();

// The ordinary campaigns above deliberately invalidated the previous
// lab generation. Start a fresh bounded build, then interleave real
// indexed repair campaigns during its fill and verification phases.
$db->delete( ArgumentGraphDependencyIndex::TABLE, '*', __METHOD__ );
$db->delete( ArgumentGraphDependencyIndex::GENERATION, '*', __METHOD__ );
$commit();
same( 'building', ArgumentGraphDependencyIndex::startBackfillFixture( $db )['status'],
	'Start fresh live shadow build' );
$commit();
$indexedCampaign = static fn ( int $maxChunks = 100, ?callable $progress = null,
	?callable $synchronize = null ): array =>
	GraphRepairBatch::runCampaign( 100, 3, true, $maxChunks, $progress,
		false, false, false, $synchronize ?? $syncIndex );
$buildStep = static function () use ( $db, $commit ): array {
	$result = ArgumentGraphDependencyIndex::backfillFixtureStep( $db, 2 );
	$commit();
	return $result;
};
$first = $buildStep();
same( 'building', $first['status'], 'Real graph fill starts' );
$save( $list, $oldList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
same( 'reconciled-candidates', $indexedCampaign()['status'], 'Real multi-chunk repair while filling shadow index' );
same( 7, $fanoutCount( 'argument' ), 'Real graph updates during shadow build' );
check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Repair during fill does not publish generation' );
$commit();
for ( $i = 0; $i < 100; $i++ ) {
	$filled = $buildStep();
	if ( $filled['status'] === 'auditing' ) {
		break;
	}
	same( 'building', $filled['status'], 'Fill resumes after actual indexed repair' );
}
same( 'auditing', $filled['status'], 'Fill completed without restart' );
same( 'auditing', $buildStep()['status'], 'First real audit chunk committed' );
$save( $list, $newList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
same( 'reconciled-candidates', $indexedCampaign()['status'], 'Real multi-chunk repair during verification' );
same( 7, $fanoutCount( 'missing' ), 'Real graph restored during verification' );
check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Repair during audit does not publish generation' );
$commit();
for ( $i = 0; $i < 100; $i++ ) {
	$finished = $buildStep();
	if ( $finished['status'] === 'complete' ) {
		break;
	}
	same( 'auditing', $finished['status'], 'Verification continues without restart' );
}
same( 'complete', $finished['status'], 'Real live build publishes only after verification' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Live build epoch matches after real repairs' );
$checkIndexCount();
$commit();
echo 'WD_DEPENDENCY_INDEX_LIVE_REPAIR=PASS ' . $language . ' ' . $db->getType() . "\n";

$checkCommittedIndex = static function () use ( $db, $checkIndexCount, $commit ): void {
	check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Every committed chunk has matching index generation' );
	$checkIndexCount();
	$commit();
};
$save( $list, $oldList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$partial = $indexedCampaign( 1, static function ( array $report ) use ( $checkCommittedIndex ): void {
	$checkCommittedIndex();
	same( 0, $report['acknowledged'], 'Partial indexed chunk keeps all tokens' );
} );
same( 'incomplete-campaign', $partial['status'], 'Indexed campaign stops at its chunk budget' );
same( 1, $partial['committed_chunks'], 'Indexed partial commit counted' );
$resolved = $fanoutCount( 'argument' );
check( $resolved > 0 && $resolved < 7, 'Actual indexed campaign is partially repaired' );
$checkCommittedIndex();
check( Journal::pending( $db ) !== [], 'Partial indexed graph still has dirty work' );
$commit();
same( 'reconciled-candidates', $indexedCampaign( 100,
	static function ( array $report ) use ( $checkCommittedIndex ): void {
		$checkCommittedIndex();
	} )['status'], 'Indexed campaign resumes from journal' );
same( 7, $fanoutCount( 'argument' ), 'All real indexed sources repaired' );
$checkCommittedIndex();
same( [], Journal::pending( $db ), 'Only final indexed chunk acknowledges' );
$commit();

// A failing second chunk may not undo the committed first chunk, or
// leave an index/graph split, or acknowledge the remaining dirty token.
$listRevision = $save( $list, $newList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$indexCalls = 0;
try {
	$indexedCampaign( 100, null, static function ( IDatabase $connection, int $from, int $to,
		array $sources ) use ( $syncIndex, &$indexCalls ): void {
		$syncIndex( $connection, $from, $to, $sources );
		if ( ++$indexCalls === 2 ) {
			throw new RuntimeException( 'fixture-index-second-chunk-failure' );
		}
	} );
	throw new RuntimeException( 'Expected second indexed chunk failure' );
} catch ( RuntimeException $error ) {
	same( 'fixture-index-second-chunk-failure', $error->getMessage(), 'Second indexed chunk error propagated' );
}
$commit();
same( 2, $indexCalls, 'Two real chunks attempted' );
$resolved = $fanoutCount( 'missing' );
check( $resolved > 0 && $resolved < 7, 'Only earlier indexed chunk remains committed' );
$checkCommittedIndex();
check( Journal::pending( $db ) !== [], 'Failed indexed chunk retains original dirty token' );
$commit();
same( 'reconciled-candidates', $indexedCampaign()['status'], 'Indexed campaign recovers after failure' );
same( 7, $fanoutCount( 'missing' ), 'All sources ultimately repaired' );
$checkCommittedIndex();

// Same dirty identity gets a new token after a committed indexed chunk.
$listRevision = $save( $list, $oldList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$changedIdentity = $identity( $list, $listRevision->getPageId() );
$lateIndexed = $indexedCampaign( 100, static function ( array $report ) use (
	$checkCommittedIndex, $record, $changedIdentity
): void {
	$checkCommittedIndex();
	if ( $report['committed_chunks'] === 1 ) {
		$record( [ $changedIdentity ] );
	}
} );
same( 'superseded-token', $lateIndexed['status'], 'Indexed campaign stops on superseded token' );
same( 1, $lateIndexed['committed_chunks'], 'Exactly one indexed chunk committed' );
same( 0, $lateIndexed['acknowledged'], 'New token not acknowledged' );
$checkCommittedIndex();
same( 'reconciled-candidates', $indexedCampaign()['status'], 'Indexed campaign repairs newest token' );
same( 7, $fanoutCount( 'argument' ), 'All indexed relations restored' );
$checkCommittedIndex();
echo 'WD_DEPENDENCY_INDEX_CHUNKS=PASS ' . $language . ' ' . $db->getType() . "\n";
// Restore the earlier baseline for the remaining ordinary-path tests.
$save( $list, $newList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
same( 'reconciled-candidates', $indexedCampaign()['status'], 'Restore ordinary test baseline' );
same( 7, $fanoutCount( 'missing' ), 'Missing-target baseline restored' );
$checkCommittedIndex();

// Replacing one token between committed chunks must stop the old campaign,
// without rolling back earlier committed repairs or erasing the new token.
$listRevision = $save( $list, $oldList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$listIdentity = $identity( $list, $listRevision->getPageId() );
$late = $campaign( 100, static function ( array $report ) use ( $record, $listIdentity ): void {
	if ( $report['committed_chunks'] === 1 ) {
		$record( [ $listIdentity ] );
	}
} );
same( 'superseded-token', $late['status'], 'New dirty token stops multi-transaction repair' );
same( 1, $late['committed_chunks'], 'Earlier transaction remains committed' );
same( 0, $late['acknowledged'], 'Superseded campaign acknowledges nothing' );
same( 'reconciled-candidates', $campaign()['status'], 'Newest token can be processed on retry' );
same( 7, $fanoutCount( 'argument' ), 'All relations restored after retry' );

// An unrelated graph writer invalidates the plan through the repair epoch.
$save( $list, $newList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$competing = $campaign( 100, static function ( array $report ) use ( $parentId, $commit ): void {
	if ( $report['committed_chunks'] === 1 ) {
		same( 'unchanged-edges', GraphStore::inspectPage( $parentId, true, true )['write'],
			'Competing explicit writer advances the repair epoch' );
		$commit();
	}
} );
same( 'superseded-epoch', $competing['status'], 'Campaign never adopts another writer epoch' );
same( 0, $competing['acknowledged'], 'Competing writer cannot cause early acknowledgement' );
same( 'reconciled-candidates', $campaign()['status'], 'Replan after competing graph write' );
same( 7, $fanoutCount( 'missing' ), 'Latest scope reconciled' );

// A newly queued unrelated source must remain pending, rather than forcing
// an unnecessary restart or accidentally being removed by the campaign.
$save( $list, $oldList );
foreach ( $fanout as $id ) {
	$cold( $id );
}
$unrelated = $identity( $parent, $parentId );
$additional = $campaign( 100, static function ( array $report ) use ( $record, $unrelated ): void {
	if ( $report['committed_chunks'] === 1 ) {
		$record( [ $unrelated ] );
	}
} );
same( 'reconciled-candidates', $additional['status'], 'Unrelated new token does not abort observed scope' );
same( 7, $fanoutCount( 'argument' ), 'Original scope complete' );
$remaining = Journal::pending( $db );
same( 1, count( $remaining ), 'Only unrelated new identity remains' );
same( $parentId, $remaining[0]['page'], 'New identity not accidentally acknowledged' );
$commit();
same( 'reconciled-candidates', $campaign()['status'], 'Separate campaign reconciles unrelated identity' );
same( [], Journal::pending( $db ), 'No remaining work' );
$commit();
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
try {
	$campaign();
	throw new RuntimeException( 'Campaign accepted an active caller transaction' );
} catch ( LogicException $e ) {
	check( str_contains( $e->getMessage(), 'fresh dedicated' ), 'Campaign rejects a caller-owned transaction' );
} finally {
	$db->cancelAtomic( __METHOD__ );
	$commit();
}

$ambiguous = Title::newFromText( 'WD repair batch ambiguous' );
$ambiguousRevision = $save( $ambiguous, '{{' . $config['argumentTemplate'] . '}}{{' . $config['argumentTemplate'] . '}}' );
$cold( $ambiguousRevision->getPageId() );
same( 'unavailable-source', $prepare()['status'], 'Ambiguous source remains pending' );
$pending = Journal::pending( $db );
check( $pending !== [], 'Unrepairable source not acknowledged' );
$commit();
$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
same( 'full-audit-required', $prepare()['status'], 'Global change cannot be acknowledged by targeted worker' );
same( 'full-audit-required', $campaign()['status'], 'Large campaign also refuses unknown global scope' );
$globalBefore = Journal::pending( $db );
$commit();
$blocked = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
	static function ( bool $acknowledged = false ): void {},
	static function ( string $event, array $data ): void {} );
same( 'blocked', $blocked['status'], 'Periodic worker stops on global scope' );
same( true, $blocked['global_pending_observed'], 'Global blocker reported' );
same( $globalBefore, Journal::pending( $db ), 'Periodic worker preserves global and ordinary tokens' );
$commit();
if ( $observer !== null ) {
	$observer->close();
}
echo "OK: $language {$db->getType()} real staged repair batch, atomic graph+token commit, rollback, stale token, epoch, multi-chunk fanout, interrupted retry, late and unrelated tokens, bounded and global fallback\n";
