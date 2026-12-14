<?php

/** Strict observation of real dirty navigation impact, no scoped writer. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphNavigationImpact.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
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
$childTitle = Title::newFromText( 'WD verified scope affected child' );
$parentTitle = Title::newFromText( 'WD verified scope affected parent' );
$independentChildTitle = Title::newFromText( 'WD verified scope independent child' );
$independentParentTitle = Title::newFromText( 'WD verified scope independent parent' );
$aliasTitle = Title::newFromText( 'WD verified scope affected alias' );
$parentText = '{{Argument|justifications={{Justification|page=WD verified scope affected alias}}' .
	'{{Justification|page=WD verified scope missing target}}}}';
$independentText = '{{Argument|justifications={{Justification|page=WD verified scope independent child}}}}';
$child = $save( $childTitle, '{{Argument}}' );
$save( $aliasTitle, '#REDIRECT [[' . $childTitle->getPrefixedText() . ']]' );
$parent = $save( $parentTitle, $parentText );
$independentChild = $save( $independentChildTitle, '{{Argument}}' );
$independentParent = $save( $independentParentTitle, $independentText );
foreach ( [ $child, $parent, $independentChild, $independentParent ] as $revision ) {
	$id = $revision->getPageId();
	$cold( $id );
	same( 'staged', GraphStore::inspectPage( $id, true, true )['write'], 'Seed reviewed literal fixture' );
	$commit();
}
$baseline = GraphStoredAudit::run( $language, 100000, 10, null, true, true );
same( 'observations-match', $baseline['status'], 'Clean independently checked literal fixture' );
same( 4, $baseline['sources'], 'All four argument states checked' );
$contract = hash( 'sha256', 'disposable verified scoped repair ' . $language );
$seal = static function () use ( $db, $contract, $commit ): void {
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, time() + 300, time() ), 'Fixture-only reviewed baseline' );
	$commit();
};
$seal();
ArgumentGraphDependencyIndex::initializeFixture( $db );
$commit();
$independentId = $independentChild->getPageId();
$cleanWalk = GraphTraversal::walk( $db, $independentId, 'up', 10000, $contract, time() );
$commit();
same( 'candidate', $cleanWalk['status'], 'Real independent baseline' );
if ( $db->getType() === 'mysql' ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase, true );
	require __DIR__ . '/argumentGraphSqlQuarantine.php';
	installGraphSqlQuarantine( $testSocket, $testDatabase );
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
// Actual literal source change, not the synthetic projection-only
// template used by the earlier batch fixture. Keep the affected child
// and its parent in the real repair scope.
$updated = $save( $childTitle, '{{Argument|text=Updated literal source}}' );
$cold( $child->getPageId() );
$cold( $parent->getPageId() );
$observe = static function () use ( $db, $contract, $commit ): array {
	// All snapshots are disposable fixture observations. The function
	// must not acknowledge journal tokens or mutate the graph/index.
	$before = [ Journal::epoch( $db ), Journal::pending( $db, 101 ) ];
	$commit();
	$result = ArgumentGraphNavigationImpact::observe( $contract );
	$commit();
	same( $before, [ Journal::epoch( $db ), Journal::pending( $db, 101 ) ],
		'Observation leaves the actual epoch and exact tokens unchanged' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'Global reader remains closed' );
	$commit();
	same( false, $result['authoritative'], 'No authority from a reference observation' );
	check( !array_key_exists( 'witness', $result ) && !array_key_exists( 'batch', $result ),
		'No publication witness or writer escapes this reference action' );
	return $result;
};
$first = $observe();
same( 'candidate', $first['status'], 'Real literal source changes have bounded impact' );
same( 2, $first['preverified_sources'], 'Both actual sources independently verified' );
check( $first['preverified_inputs'] >= 9, 'Public models and traced source storage checked' );
same( 2, $first['preverified_edges'], 'Actual redirect and missing target checked' );
check( in_array( $child->getPageId(), $first['ids'], true ) &&
	in_array( $parent->getPageId(), $first['ids'], true ), 'Affected source and child included' );
check( !in_array( $independentId, $first['ids'], true ), 'Independent child excluded' );
$blocked = GraphTraversal::walk( $db, $independentId, 'up', 10000, $contract, time() );
$commit();
same( 'unavailable', $blocked['status'], 'Actual ordinary reader still refuses dirty baseline' );

// The prepared reference is private and can only be minted from the
// strict observation, not from caller-selected identities or impact.
$prepareFreshness = static function () use ( $contract, $commit ): ArgumentGraphNavigationImpact {
	$commit();
	$prepared = ArgumentGraphNavigationImpact::prepareFreshnessReference( $contract );
	same( 'prepared', $prepared['status'], 'Strict reference with exact snapshot witness' );
	same( false, $prepared['authoritative'], 'Prepared reference cannot serve a reader' );
	return $prepared['reference'];
};
$reference = $prepareFreshness();
same( 'publication-table-unavailable', $reference->publishFixture()['reason'], 'No implicit publication DDL' );
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Missing fixture table cannot authorize a read' );
$publicationTable = Publication::TABLE;
$blobType = $db->getType() === 'mysql' ? 'MEDIUMBLOB' : 'BLOB';
$db->query( "CREATE TABLE $publicationTable (wsp_id INT NOT NULL PRIMARY KEY,
	wsp_nonce VARBINARY(32) NOT NULL, wsp_digest VARBINARY(64) NOT NULL,
	wsp_until BIGINT NOT NULL, wsp_payload $blobType NOT NULL)", __METHOD__ );
$commit();
same( 'published', $reference->publishFixture()['status'], 'Publish strict reference atomically' );
$scoped = GraphTraversal::walkPublishedReference( $independentId, $contract );
same( true, $scoped['scoped_reference_matched'], 'Real recursive SELECT bound to published proof' );
same( $cleanWalk, array_diff_key( $scoped, [ 'scoped_reference_matched' => true ] ),
	'Exact same real inverse navigation as the clean baseline' );
same( 'unavailable', GraphTraversal::walkPublishedReference( $child->getPageId(), $contract )['status'],
	'Impacted subject cannot consume the publication' );
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, str_repeat( 'f', 64 ) )['status'],
	'Foreign contract cannot consume the publication' );
// Replace only the publication identity. A reader that loaded the old
// bytes must not use a later singleton, even if all journal tokens match.
$loaded = Publication::load( $db, $contract, time() );
check( $loaded !== null, 'Fixture proof loaded' );
$commit();
same( 'published', $reference->publishFixture()['status'], 'Replacement publication' );
$oldGuard = Publication::predicate( $db, $independentId, $contract, $loaded, time(), true );
same( false, $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => $independentId, $oldGuard ] )->caller( __METHOD__ )->fetchField(),
	'Old loaded nonce cannot match the replacement in the consuming SELECT' );
$commit();
$loaded = Publication::load( $db, $contract, time() );
$commit();
$db->update( $publicationTable, [ 'wsp_payload' => $db->encodeBlob( 'tampered' ) ],
	[ 'wsp_id' => 1 ], __METHOD__ );
$commit();
$oldGuard = Publication::predicate( $db, $independentId, $contract, $loaded, time(), true );
same( false, $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => $independentId, $oldGuard ] )->caller( __METHOD__ )->fetchField(),
	'Even payload-only corruption after load invalidates the exact binding' );
$commit();
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Tampered bytes refuse on fresh load' );
same( 'published', $reference->publishFixture()['status'], 'Restore only from the strict prepared reference' );
same( [ 'status' => 'matched', 'authoritative' => false ], $reference->checkSubject( $independentId ),
	'One guarded SELECT observes independent subject even while global gate is closed' );
same( 'unavailable', $reference->checkSubject( $child->getPageId() )['status'], 'Impacted subject refused' );
same( 'unavailable', $reference->checkSubject( 2000000000 )['status'], 'Absent subject refused' );
$db->doAtomicSection( __METHOD__, static function () use ( $reference, $independentId ): void {
	same( 'fresh-subject-observation-required', $reference->checkSubject( $independentId )['reason'],
		'An existing caller transaction cannot consume a fresh witness' );
	same( 'fresh-publication-required', $reference->publishFixture()['reason'],
		'Publication refuses an existing transaction' );
}, IDatabase::ATOMIC_CANCELABLE );
$commit();
$epochBefore = Journal::epoch( $db );
$tokensBefore = Journal::pending( $db, 101 );
$commit();
// Replace a token for the exact same dirty identity. No cardinality or
// repair epoch change can be used to distinguish these two journals.
$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ $tokensBefore[0] ] ),
	IDatabase::ATOMIC_CANCELABLE );
$commit();
$tokensAfter = Journal::pending( $db, 101 );
same( count( $tokensBefore ), count( $tokensAfter ), 'Dirty cardinality unchanged' );
same( $epochBefore, Journal::epoch( $db ), 'Dirty enqueue does not advance repair epoch' );
check( $tokensBefore !== $tokensAfter, 'Exact token changed' );
$commit();
same( 'unavailable', $reference->checkSubject( $independentId )['status'],
	'Same cardinality and epoch cannot revive old reference' );
same( 'superseded-preparation', $reference->publishFixture()['reason'], 'Stale token cannot replace the singleton' );
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Actual recursive reader refuses replaced token at same epoch' );
$reference = $prepareFreshness();
same( 'matched', $reference->checkSubject( $independentId )['status'], 'Fresh exact witness can be observed' );
same( 'published', $reference->publishFixture()['status'], 'Fresh proof published' );
same( 'candidate', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Fresh publication restores independent navigation' );

// Now actually replace an outgoing relation, including a new bridge
// to the formerly independent child. Old and proposed children must
// both be included, not merely the old incoming relationships.
$bridge = '{{Argument|justifications={{Justification|page=WD verified scope independent child}}}}';
$save( $parentTitle, $bridge );
$cold( $parent->getPageId() );
same( 'unavailable', $reference->checkSubject( $independentId )['status'],
	'Actual later editorial bridge invalidates earlier independent observation' );
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'New bridge invalidates published recursive navigation too' );
$second = $observe();
same( 'candidate', $second['status'], 'Real new bridge prepared' );
check( in_array( $child->getPageId(), $second['ids'], true ), 'Old child remains impacted' );
check( in_array( $independentId, $second['ids'], true ), 'New child becomes impacted' );
check( !in_array( $independentParent->getPageId(), $second['ids'], true ),
	'Unchanged independent ancestor itself is not a descendant' );
$save( $parentTitle, $parentText . "\n<!-- deliberately outside the literal contract -->" );
$cold( $parent->getPageId() );
$refused = $observe();
same( 'unavailable', $refused['status'], 'Nonliteral source fails independent evidence' );
same( 'scope-evidence-literal-source', $refused['reason'], 'Nonliteral proof fails closed' );
$save( $parentTitle, $parentText );
$cold( $parent->getPageId() );
same( 'candidate', $observe()['status'], 'Restored literal source can be observed again' );

// Same-epoch corruption is not hidden by a matching generation marker.
$table = ArgumentGraphDependencyIndex::TABLE;
$row = (array)$db->newSelectQueryBuilder()->select( '*' )->from( $table )
	->where( [ 'wdi_source' => $parent->getPageId(), 'wdi_reason' => 'stored-source' ] )
	->caller( __METHOD__ )->fetchRow();
check( $row !== [], 'Fixture contains a stored dependency' );
$commit();
// Force one source per snapshot batch, including index-only IDs outside
// the graph's upper bound. An equal row count is not evidence of parity.
$baselineAudit = ArgumentGraphDependencyIndex::audit( $db, 1 );
same( 'matching', $baselineAudit['status'], 'Bounded snapshot audit matches the full fixture' );
$commit();
$altered = $row;
$altered['wdi_reason'] = 'altered-reason';
$db->delete( $table, $row, __METHOD__ );
$db->insert( $table, $altered, __METHOD__ );
$commit();
$changedAudit = ArgumentGraphDependencyIndex::audit( $db, 1 );
same( 'different', $changedAudit['status'], 'Equal-count alteration is detected across batches' );
same( $baselineAudit['expected'], $changedAudit['expected'], 'Independent expected count unchanged' );
same( $baselineAudit['actual'], $changedAudit['actual'], 'Physical count unchanged' );
same( 1, $changedAudit['missing'], 'One expected row missing' );
same( 1, $changedAudit['extra'], 'One altered row extra' );
$commit();
$db->delete( $table, $altered, __METHOD__ );
$db->insert( $table, $row, __METHOD__ );
$orphan = $row;
$orphan['wdi_source'] = 4294967295;
$db->insert( $table, $orphan, __METHOD__ );
$commit();
$orphanAudit = ArgumentGraphDependencyIndex::audit( $db, 1 );
same( 'different', $orphanAudit['status'], 'Index-only source beyond the graph maximum is audited' );
same( 0, $orphanAudit['missing'], 'No expected source lost' );
same( 1, $orphanAudit['extra'], 'Orphan is counted exactly once' );
$commit();
$db->delete( $table, $orphan, __METHOD__ );
$commit();
same( $baselineAudit, ArgumentGraphDependencyIndex::audit( $db, 1 ), 'Exact row set restored' );
$commit();
// Exceed one 5,000-row batch without exceeding a single-source limit.
// The independent audit must split and count every row, not truncate.
$denseIds = [ 4294967294, 4294967295 ];
foreach ( $denseIds as $denseId ) {
	for ( $offset = 0; $offset < 2600; $offset += 100 ) {
		$chunk = [];
		for ( $i = $offset; $i < $offset + 100; $i++ ) {
			$chunk[] = [ 'wdi_source' => $denseId, 'wdi_namespace' => NS_MAIN,
				'wdi_title' => 'DenseAudit' . $i, 'wdi_page' => 0, 'wdi_reason' => 'target' ];
		}
		$db->insert( $table, $chunk, __METHOD__ );
	}
}
$commit();
$denseAudit = ArgumentGraphDependencyIndex::audit( $db );
same( 'different', $denseAudit['status'], 'Dense multi-source batch is split rather than truncated' );
same( $baselineAudit['expected'], $denseAudit['expected'], 'Dense audit independent count unchanged' );
same( $baselineAudit['actual'] + 5200, $denseAudit['actual'], 'Every dense physical row counted' );
same( 0, $denseAudit['missing'], 'Dense split loses no expected rows' );
same( 5200, $denseAudit['extra'], 'Dense split credits extras exactly once' );
$commit();
$db->delete( $table, [ 'wdi_source' => $denseIds ], __METHOD__ );
$commit();
same( $baselineAudit, ArgumentGraphDependencyIndex::audit( $db ), 'Dense fixture removed completely' );
$commit();
$db->delete( $table, $row, __METHOD__ );
$commit();
same( 'index-unavailable', $observe()['reason'], 'Full independent audit catches missing dependency' );
$db->insert( $table, $row, __METHOD__ );
$commit();
same( 'candidate', $observe()['status'], 'Exact index restored in fixture' );
$reference = $prepareFreshness();
same( 'matched', $reference->checkSubject( $independentId )['status'], 'Restored literal reference matches again' );
same( 'published', $reference->publishFixture()['status'], 'Publication after restored literal proof' );
$generation = ArgumentGraphDependencyIndex::GENERATION;
$epoch = Journal::epoch( $db );
$commit();
$db->update( $generation, [ 'wdg_epoch' => $epoch + 1 ], [ 'wdg_id' => 1 ], __METHOD__ );
$commit();
same( 'unavailable', $reference->checkSubject( $independentId )['status'], 'Generation mismatch closes same statement' );
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Generation mismatch closes recursive statement' );
$db->update( $generation, [ 'wdg_epoch' => $epoch ], [ 'wdg_id' => 1 ], __METHOD__ );
$commit();
$reference = $prepareFreshness();
same( 'published', $reference->publishFixture()['status'], 'Proof before verified multi-chunk repair' );
$beforeEntries = Journal::pending( $db, 101 );
$beforeRepair = Journal::epoch( $db );
$commit();
$seenChunks = 0;
$repair = $reference->runPublishedFixture( 1, static function ( array $report ) use (
	$db, $commit, $contract, $independentId, $cleanWalk, $beforeEntries, &$seenChunks
): void {
	$seenChunks++;
	check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Actual committed chunk advances index too' );
	$commit();
	if ( $report['acknowledged'] === 0 ) {
		same( $beforeEntries, Journal::pending( $db, 101 ), 'Every original dirty token stays pending' );
		check( !Journal::matchesFence( $db, $contract, time() ), 'Normal global seal stays closed' );
		$continued = Publication::load( $db, $contract, time() );
		check( isset( $continued['continuation'] ), 'Committed intermediate publication continues original proof' );
		$commit();
		$walk = GraphTraversal::walkPublishedReference( $independentId, $contract );
		same( true, $walk['scoped_reference_matched'], 'Independent navigation survives actual committed repair chunk' );
		same( $cleanWalk, array_diff_key( $walk, [ 'scoped_reference_matched' => true ] ),
			'Every independent navigation field remains equal to clean baseline' );
	} else {
		same( [], Journal::pending( $db, 101 ), 'Final verified chunk acknowledges the original tokens' );
		same( null, Publication::load( $db, $contract, time() ), 'Final chunk atomically retires publication' );
		$commit();
	}
} );
same( 'reconciled-candidates', $repair['status'], 'Same prepared projections drive real verified repair' );
check( $seenChunks >= 2 && $repair['verified'] === $repair['processed_sources'],
	'Multiple actual independently verified commits' );
same( count( $beforeEntries ), $repair['acknowledged'], 'Exact dirty set acknowledged only at end' );
check( Journal::epoch( $db ) > $beforeRepair, 'Graph epoch advanced' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Final index exactly matches repaired graph' );
$commit();
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Retired local proof cannot replace ordinary certification' );
$seal();
same( $cleanWalk, GraphTraversal::walk( $db, $independentId, 'up', 10000, $contract, time() ),
	'After ordinary seal independent navigation remains unchanged' );
$commit();
echo 'WD_NAVIGATION_CONTINUATION_REFERENCE=PASS ' . $language . ' ' . $db->getType() . "\n";
$save( $childTitle, '{{Argument|text=Quarantine fixture}}' );
$cold( $child->getPageId() );
$cold( $parent->getPageId() );
$reference = $prepareFreshness();
same( 'published', $reference->publishFixture()['status'], 'Proof before quarantine' );
$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
same( 'unavailable', $reference->checkSubject( $independentId )['status'],
	'Global quarantine invalidates previously prepared reference' );
same( 'global-change', $observe()['reason'], 'Global quarantine cannot yield a local impact' );
echo 'WD_NAVIGATION_FRESHNESS_REFERENCE=PASS ' . $language . ' ' . $db->getType() . "\n";
same( 'unavailable', GraphTraversal::walkPublishedReference( $independentId, $contract )['status'],
	'Global quarantine closes the actual published traversal' );
$db->query( "DROP TABLE $publicationTable", __METHOD__ );
$commit();
same( false, $db->tableExists( Publication::TABLE, __METHOD__ ), 'Disposable publication schema removed' );
$commit();
echo 'WD_NAVIGATION_PUBLICATION_REFERENCE=PASS ' . $language . ' ' . $db->getType() . "\n";
echo 'WD_NAVIGATION_IMPACT_REFERENCE=PASS ' . $language . ' ' . $db->getType() . "\n";
