<?php

/** Bounded experimental checkpoint carry-forward on real native projections. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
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
$user = User::newSystemUser( 'WD incremental fence fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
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
if ( $db->getType() === 'mysql' ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase, true );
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
$result = $plan->applyWithExperimentalRenewal( $contract, $language );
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
$result = $plan->applyWithExperimentalRenewal( $contract, $language );
$commit();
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

// Another valid local repair preserves the exact original deadline.
$save( $parentTitle, '{{Argument|objections={{Objection|page=WD incremental child}}}}' );
$cold( $parentId );
$result = $renew();
same( 'carried-forward', $result['renewal'], 'Repeated local renewal succeeds' );
same( $expiry, $result['valid_until'], 'Repeated edit cannot extend the original deadline' );
check( $fence(), 'Renewal avoids whole-wiki revalidation for this fixture' );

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
