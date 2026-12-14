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

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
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
$prepare = static function ( int $limit = 25 ) use ( $commit ): array {
	$plan = GraphRepairBatch::prepare( 25, $limit, true );
	$commit();
	return $plan;
};
$plan = $prepare( 1 );
same( 'scope-too-large', $plan['status'], 'Parent and child cannot be partially acknowledged' );
$plan = $prepare();
same( 'prepared', $plan['status'], 'Actual candidate batch prepared' );
check( $plan['sources'] >= 2, 'Both parent and child in scope' );
$observer = $db->getType() === 'mysql' ? new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ) : null;
$observedEdge = static function () use ( $observer, $parentId ): string {
	return $observer->query( "SELECT wage_resolution FROM wk_argument_graph_edge WHERE wage_parent=$parentId" )
		->fetch_assoc()['wage_resolution'];
};
$observedPending = static fn (): int => (int)$observer->query(
	'SELECT COUNT(*) AS n FROM wk_argument_graph_change WHERE wagc_namespace<>-1'
)->fetch_assoc()['n'];
if ( $observer !== null ) {
	$pendingBefore = $observedPending();
	same( 'missing', $observedEdge(), 'Other connection sees old edge before repair' );
	check( $pendingBefore >= 1, 'Other connection sees pending identities' );
}
// Keep the outer transaction open to test visibility and rollback of a
// successful nested batch. No parsing occurs under these writer locks.
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
$result = $plan['batch']->apply();
same( 'reconciled-candidates', $result['status'], 'Real graph repaired inside transaction' );
same( 'argument', $edge()->wage_resolution, 'Writer sees resolved edge' );
same( $childId, (int)$edge()->wage_child, 'Resolved actual new child ID' );
same( [], Journal::pending( $db ), 'Writer sees exact tokens acknowledged' );
check( !$fence(), 'Repair does not publish a checkpoint' );
if ( $observer !== null ) {
	same( 'missing', $observedEdge(), 'Uncommitted graph write invisible to other connection' );
	same( $pendingBefore, $observedPending(), 'Uncommitted acknowledgement invisible too' );
}
$db->cancelAtomic( __METHOD__ );
$commit();
same( 'missing', $edge()->wage_resolution, 'Outer rollback restores old graph' );
check( Journal::pending( $db ) !== [], 'Outer rollback restores dirty entries' );
same( $before, $epoch(), 'Outer rollback restores epoch' );
$commit();
$result = $plan['batch']->apply();
$commit();
same( 'reconciled-candidates', $result['status'], 'Same valid batch can retry after rollback' );
same( 'argument', $edge()->wage_resolution, 'Committed edge resolved' );
same( [], Journal::pending( $db ), 'Committed acknowledgements drained queue' );
check( !$fence(), 'No certification even with empty queue' );
same( 'no-current-baseline', ArgumentGraphNavigationImpact::observe( $db, $contract )['reason'],
	'An advanced repair epoch cannot be treated as the certified old graph' );
if ( $observer !== null ) {
	same( 'argument', $observedEdge(), 'Other connection sees committed graph' );
	same( 0, $observedPending(), 'Other connection sees committed acknowledgements together' );
}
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
$result = $plan['batch']->apply();
$commit();
same( 'superseded-token', $result['status'], 'Late token conflict cancels entire batch' );
same( $expected, Journal::pending( $db ), 'Earlier acknowledgement rolled back, new token retained' );
same( $oldEpoch, $epoch(), 'All graph write epochs rolled back too' );
$commit();

// Even an ordinary explicit graph stage advances the repair epoch, so a
// concurrent worker cannot acknowledge a scope prepared against old rows.
$plan = $prepare();
same( 'prepared', $plan['status'], 'Replacement plan prepared' );
same( 'unchanged-edges', GraphStore::inspectPage( $parentId, true, true )['write'], 'Explicit stage with same edges' );
$commit();
$result = $plan['batch']->apply();
$commit();
same( 'superseded-epoch', $result['status'], 'Competing graph write invalidates old plan' );
same( $expected, Journal::pending( $db ), 'Competing graph stage does not acknowledge source edits' );
$commit();

$plan = $prepare();
same( 'prepared', $plan['status'], 'Fresh plan succeeds' );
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
