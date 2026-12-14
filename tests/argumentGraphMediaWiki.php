<?php

/** Synthetic fixture only: the shared harness creates a fresh disposable wiki. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
check( !GraphStore::available( $db ), 'The staging tables are not automatically installed' );
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
check( GraphStore::available( $db ), 'Both real staging tables installed explicitly' );
$config = AutoParentLink::supportedConfig( $language );
$user = User::newSystemUser( 'WD graph fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$flush = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture saved' );
	$flush();
	return $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
};
$argumentTemplate = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$templateRevision = $save( $argumentTemplate, 'Graph template version one' );
$child = Title::newFromText( 'WD graph child' );
$alias = Title::newFromText( 'WD graph alias' );
$parent = Title::newFromText( 'WD graph parent' );
$childRevision = $save( $child, '{{' . $config['argumentTemplate'] . '}}' );
$aliasRevision = $save( $alias, '#REDIRECT [[' . $child->getPrefixedText() . ']]' );
$parentRevision = $save( $parent, '{{' . $config['argumentTemplate'] . '}}' );
$parentId = $parentRevision->getPageId();
$count = static fn ( string $table ): int => (int)$db->newSelectQueryBuilder()
	->select( 'COUNT(*)' )->from( $table )->caller( __METHOD__ )->fetchField();
same( 0, $count( GraphStore::PAGES ), 'Ordinary saves never stage a graph candidate' );

// A real current anonymous ParserCache entry carrying a synthetic native
// projection. This tests the storage boundary, not the full renderer.
$seed = static function ( RevisionRecord $revision, array $left, array $right ) use ( $services, $parent, $language ): void {
	$page = $services->getPageStore()->getPageById( $revision->getPageId(), IDBAccessObject::READ_LATEST );
	$options = ParserOptions::newFromAnon();
	$options->setRenderReason( 'wikidebates-argument-map' );
	$source = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC )->getText();
	$output = $services->getParserFactory()->create()->parse(
		$source, $parent, $options, true, true, $revision->getId()
	);
	ArgumentMapProjection::record( $output, ArgumentMapProjection::compact( 'argument', $language, $left, $right ) );
	$output->setCacheTime( wfTimestampNow() );
	$output->setCacheRevisionId( $revision->getId() );
	$output->updateCacheExpiry( 120 );
	$cache = $services->getParserCache();
	$cache->save( $output, $page, $options );
	$hit = $cache->get( $page, $options );
	check( $hit && ArgumentMapProjection::fromOutput( $hit )['status'] === 'candidate',
		'Real ParserCache contains the candidate projection' );
};
$item = static fn ( string $page ): array => [ 'page' => $page, 'title' => 'Displayed title' ];
$left = [ $item( $child->getText() ), $item( $alias->getText() ), $item( $child->getText() ) ];
$right = [ $item( 'WD graph missing' ), $item( str_repeat( 'x', 300 ) ) ];
$seed( $parentRevision, $left, $right );
$candidate = GraphCandidate::capture( $parent );
check( $candidate !== null && $candidate->sourceStillCurrent(), 'Current public source and dependencies captured' );
check( count( $candidate->dependencies ) > 0, 'Actual template dependency observed' );
same( 'staged', GraphStore::stage( $parent ), 'First explicit stage succeeds' );
same( 'unchanged-edges', GraphStore::stage( $parent ), 'Unchanged projection does not rewrite edges' );
same( 1, $count( GraphStore::PAGES ), 'One source state' );
same( 5, $count( GraphStore::EDGES ), 'Five occurrences, including invalid/missing targets' );

$rows = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => $parentId ] )->orderBy( [ 'wage_type', 'wage_position' ] )
	->caller( __METHOD__ )->fetchResultSet();
$edges = [];
foreach ( $rows as $row ) {
	$edges[] = $row;
}
same( [ 'argument', 'argument', 'argument', 'missing', 'invalid' ], array_column( $edges, 'wage_resolution' ),
	'Real title and redirect resolution' );
same( $childRevision->getPageId(), (int)$edges[1]->wage_child, 'Alias resolves to actual child' );
same( $aliasRevision->getPageId(), (int)$edges[1]->wage_target_page, 'Alias retains actual direct ID' );
same( $childRevision->getId(), (int)$edges[0]->wage_target_revision, 'Direct resolution records revision' );

$planFor = static fn ( Title $title, int $id ): array => GraphRepairScope::plan( $db, [
	[ 'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(), 'page' => $id ],
] );
$plan = $planFor( $child, $childRevision->getPageId() );
same( 'targeted', $plan['mode'], 'Child change uses stored observations' );
check( in_array( 'target', $plan['sources'][$parentId], true ) &&
	in_array( 'redirect-chain', $plan['sources'][$parentId], true ) &&
	in_array( 'resolved-child', $plan['sources'][$parentId], true ), 'All direct and redirected child references found' );
$plan = $planFor( $argumentTemplate, $templateRevision->getPageId() );
check( in_array( 'transclusion', $plan['sources'][$parentId], true ), 'Template change includes dependent source' );
same( 'full', GraphRepairScope::plan( $db, [ [ 'namespace' => -2, 'title' => '', 'page' => 0 ] ] )['mode'],
	'Global change never silently narrowed' );
same( [], GraphRepairScope::plan( $db, [] )['sources'], 'No pending entries does not plan a full scan' );

// A missing reverse parent cannot be inferred from the existing rows.
$other = Title::newFromText( 'WD graph new uncaptured parent' );
$otherRevision = $save( $other, '{{' . $config['argumentTemplate'] . '}}' );
$otherId = $otherRevision->getPageId();
$inventory = GraphInventory::nextIds( $db, true, 0, GraphInventory::upperBound( $db, true ), 100 );
check( in_array( $otherId, $inventory, true ), 'Inventory includes new parents absent from graph state' );
same( 'absent', GraphStore::inspectPage( $otherId )['storage_before'], 'An uncaptured source is not an empty source' );
same( 1, $count( GraphStore::PAGES ), 'Read-only inspection never inserts a state' );
same( 'matching-candidate', GraphStore::inspectPage( $parentId )['storage_before'], 'Actual staged rows match current candidate' );

// Detect a new target for a formerly red link without changing the source.
$missingTitle = Title::newFromText( 'WD graph missing' );
$newChild = $save( $missingTitle, '{{' . $config['argumentTemplate'] . '}}' );
$plan = $planFor( $missingTitle, $newChild->getPageId() );
check( in_array( 'target', $plan['sources'][$parentId], true ), 'Creation of a red-link target includes its parent' );
check( isset( $plan['sources'][$newChild->getPageId()] ), 'New source included even without a staged row' );
check( !$candidate->targetsStillCurrent(), 'Creation invalidates the previously missing target observation' );
$afterCreation = GraphCandidate::capture( $parent );
check( $afterCreation !== null, 'Candidate rebuilt with the newly created target' );
same( $newChild->getPageId(), $afterCreation->edges[3]['wage_child'], 'Former red link resolved' );
same( 'changed-edges', GraphStore::inspectPage( $parentId )['storage_before'], 'Audit detects old red-link state' );
same( 'staged', GraphStore::inspectPage( $parentId, true )['write'], 'Explicit reconciliation resolves red link' );

// Intermediate redirect changes are visible even when the parent is unchanged.
$save( $alias, '#REDIRECT [[' . $missingTitle->getPrefixedText() . ']]' );
$plan = $planFor( $alias, $aliasRevision->getPageId() );
check( in_array( 'redirect-chain', $plan['sources'][$parentId], true ), 'Changed alias includes its parent' );
check( !$afterCreation->targetsStillCurrent(), 'Redirect revision invalidates the recorded chain' );
same( 'changed-edges', GraphStore::inspectPage( $parentId )['storage_before'], 'Redirect retargeting detected' );
same( 'staged', GraphStore::inspectPage( $parentId, true )['write'], 'Changed redirect reconciled' );
$db->delete( GraphStore::EDGES, [ 'wage_parent' => $parentId, 'wage_type' => 3, 'wage_position' => 1 ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( 'corrupt-edges', GraphStore::inspectPage( $parentId )['storage_before'], 'Missing row detected despite unchanged digest' );
same( 'staged', GraphStore::inspectPage( $parentId, true )['write'], 'Explicit reconciliation repairs missing row' );
same( 5, $count( GraphStore::EDGES ), 'All original positions restored' );

// The old snapshot must not be certified after a template edit.
$save( $argumentTemplate, 'Graph template version two' );
check( !$candidate->sourceStillCurrent(), 'Dependency edit invalidates old snapshot' );
$seed( $parentRevision, $left, $right );
check( GraphCandidate::capture( $parent ) !== null, 'Fresh dependency snapshot available' );

// A hidden target is not an observed argument even when its old row existed.
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $childRevision->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$hidden = GraphCandidate::capture( $parent );
check( $hidden !== null, 'Public source can still be observed' );
same( 'unverified', $hidden->edges[0]['wage_resolution'], 'Hidden target not resolved' );
same( null, $hidden->edges[0]['wage_child'], 'No hidden child ID' );
$db->update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $childRevision->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );

// A new revision with an empty projection replaces every previous occurrence.
$parentRevision = $save( $parent, '{{' . $config['argumentTemplate'] . '|fixture=changed}}' );
check( !$candidate->sourceStillCurrent(), 'Old source revision rejected' );
$seed( $parentRevision, [], [] );
same( 'staged', GraphStore::stage( $parent ), 'New empty projection staged' );
same( 1, $count( GraphStore::PAGES ), 'Explicit zero-edge page state retained' );
same( 0, $count( GraphStore::EDGES ), 'Previous occurrences removed' );
$state = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => $parentId ] )->caller( __METHOD__ )->fetchRow();
same( $parentRevision->getId(), (int)$state->wagp_revision, 'State tracks newest revision' );
same( 'candidate', $state->wagp_status, 'No authoritative state introduced' );

// The cache-only direct stage uses exactly the same index boundary.
// Keep all earlier no-journal tests unchanged.
$flush();
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/argument-graph-change.sql' );
$db->sourceFile( __DIR__ . '/fixtures/argumentGraphDependencyIndex-' . $db->getType() . '.sql' );
Journal::initialize( $db );
$flush();
ArgumentGraphDependencyIndex::initializeFixture( $db );
$flush();
$syncIndex = static function ( $connection, int $from, int $to, array $sources ): void {
	ArgumentGraphDependencyIndex::synchronize( $connection, $from, $to, $sources );
};
$oldEpoch = Journal::epoch( $db );
$flush();
same( 'unchanged-edges', GraphStore::stage( $parent, $syncIndex ), 'Cache-only staging synchronizes shadow index' );
$flush();
same( $oldEpoch + 1, Journal::epoch( $db ), 'Direct stage advances epoch' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Index follows direct stage' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Direct stage index exact parity' );
$flush();

$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $parentRevision->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( 'unavailable', GraphStore::stage( $parent ), 'Hidden source cannot be staged' );
same( 'unverified-existing', GraphStore::inspectPage( $parentId )['storage_before'], 'Read-only audit does not mutate hidden-source rows' );
same( 'excluded-cleared', GraphStore::applyPrepared( GraphStore::preparePage( $parentId ), $syncIndex ),
	'Direct cleanup of hidden source synchronizes index' );
$flush();
same( 0, $count( GraphStore::PAGES ), 'Hidden source state removed' );
same( 0, $count( ArgumentGraphDependencyIndex::TABLE ), 'Hidden source dependency observations removed' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Index follows direct exclusion' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Direct exclusion index exact parity' );
$flush();
echo 'WD_DEPENDENCY_INDEX_DIRECT=PASS ' . $language . ' ' . $db->getType() . "\n";

// Include and remove orphan edges even without a source state row.
$orphan = 1000000;
$db->insert( GraphStore::EDGES, [ 'wage_parent' => $orphan, 'wage_type' => 3,
	'wage_position' => 1, 'wage_target_raw' => 'Absent', 'wage_target_title' => 'Absent',
	'wage_target_page' => null, 'wage_target_revision' => null, 'wage_child' => null,
	'wage_resolution' => 'missing', 'wage_trace' => null ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( $orphan, GraphInventory::upperBound( $db, true ), 'Orphan included in upper bound' );
same( [ $orphan ], GraphInventory::nextIds( $db, true, $orphan - 1, $orphan, 1 ), 'Keyset includes orphan edge' );
same( 'orphan-edges', GraphStore::inspectPage( $orphan )['storage_before'], 'Orphan recognized by audit' );
same( 'excluded-cleared', GraphStore::inspectPage( $orphan, true )['write'], 'Orphan removed only by explicit reconciliation' );
same( 0, $count( GraphStore::EDGES ), 'No remaining orphan edges' );
echo "OK: $language {$db->getType()} real cache, source revisions, dependency fence, visibility and transactional staging\n";


// Actual MW 1.43 HookContainer: observe cold registrations and the
// same callbacks after normalization without calling the handlers.
$hookContainer = $services->getHookContainer();
$fixtureHookName = 'WikidebatesGraphFingerprintFixture';
$fixtureHook = static function () { throw new RuntimeException( 'Diagnostic executed a hook' ); };
$hookContainer->register( $fixtureHookName, $fixtureHook );
$coldHook = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphHookFingerprint::stableForHook(
	$hookContainer, $fixtureHookName, $hookContainer->getHandlerDescriptions( $fixtureHookName )
);
check( $coldHook !== null, 'Cold live closure fingerprint available' );
check( $hookContainer->isRegistered( $fixtureHookName ), 'Normalize actual hook registration' );
$warmHook = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphHookFingerprint::stableForHook(
	$hookContainer, $fixtureHookName, $hookContainer->getHandlerDescriptions( $fixtureHookName )
);
same( $coldHook, $warmHook, 'Live hook fingerprint stable across normalization' );
