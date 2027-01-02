<?php

/** Only the private disposable MariaDB fixture may run this DDL test. */
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphCheckpointAssessment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphCheckpointCycle.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphProductionCheckpoint.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphReviewedMaintenance.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyObservationInstallation.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

if ( !$testSocket || !preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $testDatabase ) ) {
	throw new RuntimeException( 'Expected isolated MariaDB installation fixture' );
}
checkIsolatedSocket( $testSocket );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$reject = static function ( callable $callback, string $message ): void {
	try {
		$callback();
	} catch ( RuntimeException $e ) {
		check( str_contains( $e->getMessage(), $message ), 'Expected refusal: ' . $message );
		return;
	}
	throw new RuntimeException( 'Missing refusal: ' . $message );
};
$owner = new GraphInstallation( $db, str_repeat( 'a', 32 ) );
$foreign = new GraphInstallation( $db, str_repeat( 'b', 32 ) );
same( true, $owner->readiness()['ready'], 'Read-only readiness before installation' );
same( [], $owner->status()['tables'], 'Readiness creates no graph tables' );
$commit();
$owner->acquire();
try {
	$owner->configure();
	$initial = $owner->status();
	same( [], $initial['tables'], 'No staging tables' );
	same( 0, $initial['capture']['matched_triggers'], 'No graph capture' );
	$installed = $owner->install();
	same( 3, count( $installed['tables'] ), 'Three owned InnoDB tables' );
	same( 21, $installed['capture']['matched_triggers'], 'All selected triggers installed' );
	same( 'metadata-match', $installed['capture']['status'], 'Actual metadata agreement' );
	same( 1, $installed['epoch'], 'Initialized journal' );
	$reject( static fn () => $owner->install(), 'already exists' );
	$reject( static fn () => $foreign->rollback(), 'Conflicting' );
	$commit();
	$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$lock = 'wd-graph-' . substr( hash( 'sha256', $testDatabase ), 0, 48 );
	same( 0, (int)$observer->query( "SELECT GET_LOCK('$lock',0) AS ok" )->fetch_assoc()['ok'],
		'Independent campaign cannot acquire named lock' );

	$user = User::newSystemUser( 'WD installation fixture', [ 'steal' => false ] );
	check( $user !== null, 'Fixture user exists' );
	$title = Title::newFromText( 'WD installed graph source' );
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( 'Plain fixture page.' ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph installation fixture' ) );
	check( $updater->wasSuccessful(), 'Real MediaWiki save with installed triggers' );
	$revision = $updater->getNewRevision();
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	$pending = GraphChangeJournal::pending( $db );
	check( in_array( $revision->getPageId(), array_column( $pending, 'page' ), true ), 'Real save captured' );
	$commit();

	$repair = GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true );
	same( 'reconciled-candidates', $repair['status'], 'Fresh targeted repair through installed tables' );
	check( $repair['acknowledged'] > 0, 'Exact dirty tokens acknowledged' );
	same( [], GraphChangeJournal::pending( $db ), 'Journal drained' );
	$commit();
	$id = $revision->getPageId();
	$expiry = (int)$db->newSelectQueryBuilder()->select( 'wagp_valid_until' )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchField();
	check( $expiry > time(), 'Fresh source has a future expiry' );
	same( [], ArgumentGraphMaintenancePass::dueIds( $db, $expiry - 1, 1 ), 'Not due before expiry' );
	same( [ $id ], ArgumentGraphMaintenancePass::dueIds( $db, $expiry, 1 ), 'Exact expiry included' );
	same( [], ArgumentGraphMaintenancePass::dueIds( $db, $expiry, 0 ), 'Renewal can be disabled' );
	same( [], GraphChangeJournal::pending( $db ), 'Expiry selection does not write tokens' );
	$commit();
	$refresh = $db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id, 2000000000, $id ] ),
		\Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	same( [ $id ], $refresh['recorded'], 'Known page explicitly marked for ordinary repair' );
	same( [ 2000000000 ], $refresh['absent'], 'Absent page without old state does not fabricate an identity' );
	$commit();
	same( 'reconciled-candidates', GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true )['status'],
		'Explicit refresh uses existing fresh repair path' );
	same( [], GraphChangeJournal::pending( $db ), 'Explicit refresh tokens acknowledged' );
	$commit();
	$language = $services->getContentLanguage()->getCode();
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	$assessment = ArgumentGraphCheckpointAssessment::observe( $db, $language, 120 );
	$commit();
	same( 'observed-clean', $assessment['status'], 'Compact assessment of actual installed graph' );
	same( 'compact', $assessment['terminal_coverage']['method'], 'Actual installed checkpoint path uses compact terminal audit' );
	foreach ( [ 'expiry', 'structural', 'unresolved', 'terminal' ] as $phase ) {
		check( isset( $assessment['assessment_phases_ms'][$phase] ) &&
			$assessment['assessment_phases_ms'][$phase] >= 0, 'Actual checkpoint phase measured: ' . $phase );
	}
	same( 1, $assessment['expiry']['sources'], 'Negative source counts towards lifetime' );
	same( false, $assessment['checkpoint_written'], 'Assessment writes no checkpoint' );
	check( $assessment['potential_valid_until'] <= $assessment['expiry']['min_valid_until'] &&
		$assessment['potential_valid_until'] <= $assessment['observed_at'] + 120,
		'Prospective deadline bounded by earliest source and policy limit' );
	same( $epoch, GraphChangeJournal::epoch( $db ), 'Assessment does not advance repair epoch' );
	$commit();
	// Only this disposable MariaDB fixture exercises publication.
	// An independent session must see the exact bounded checkpoint.
	$contract = hash( 'sha256', 'fixture only reviewed checkpoint' );
	$stale = ArgumentGraphCheckpointAssessment::publishReviewed( $db, $language, $contract, $epoch + 1 );
	$commit();
	same( 'superseded-epoch', $stale['reason'], 'Historical assessment cannot publish against another epoch' );
	same( false, $stale['checkpoint_written'], 'Wrong epoch has no write' );
	$sealed = ArgumentGraphCheckpointAssessment::publishReviewed( $db, $language, $contract, $epoch, 120 );
	$commit();
	same( 'checkpoint-written', $sealed['status'], 'Compact coverage and clean epoch sealed atomically' );
	same( true, $sealed['checkpoint_written'], 'Fixture publication records checkpoint' );
	same( false, $sealed['coverage_certified'], 'SQL primitive is not production certification' );
	check( $sealed['potential_valid_until'] <= $sealed['expiry']['min_valid_until'] &&
		$sealed['potential_valid_until'] <= $sealed['observed_at'] + 120,
		'Published deadline is bounded by global minimum expiry and policy' );
	$currentControl = $observer->query( "SELECT wagc_checkpoint,wagc_contract,wagc_valid_until
		FROM wk_argument_graph_change WHERE wagc_namespace=-1" )->fetch_assoc();
	same( $epoch, (int)$currentControl['wagc_checkpoint'], 'Independent reader sees exact committed epoch' );
	same( $contract, $currentControl['wagc_contract'], 'Independent reader sees reviewed fixture contract' );
	same( $sealed['potential_valid_until'], (int)$currentControl['wagc_valid_until'],
		'Independent reader sees exact deadline' );
	$foreignSeal = ArgumentGraphCheckpointAssessment::publishReviewed( $db, $language,
		str_repeat( 'f', 64 ), $epoch );
	$commit();
	same( 'foreign-or-inconsistent-checkpoint', $foreignSeal['reason'], 'Cannot replace another contract' );
	check( GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Foreign attempt preserves existing fence' );
	$commit();
	$reject( static fn () => $owner->verifyInstalled(), 'Unexpected published checkpoint' );
	$commit();
	$owner->verifyInstalled( $contract );

	// Separate observation schema, using the SAME actual campaign lock.
	// Keep the existing live checkpoint and native capture untouched.
	$observation = new ArgumentGraphDependencyObservationInstallation( $db, str_repeat( 'a', 32 ),
		$installed['database_sha256'], $contract );
	$wrongDatabase = new ArgumentGraphDependencyObservationInstallation( $db, str_repeat( 'a', 32 ),
		str_repeat( 'f', 64 ), $contract );
	$reject( static fn () => $wrongDatabase->runLocked( 'install' ), 'database mismatch' );
	$commit();
	same( [], $observation->runLocked( 'status' )['present'], 'Observation readiness is read-only' );
	$indexTable = ArgumentGraphDependencyIndex::TABLE;
	$buildTable = ArgumentGraphDependencyIndex::BUILD;
	$observer->query( "CREATE TABLE $indexTable (fixture INT NOT NULL PRIMARY KEY) ENGINE=InnoDB" );
	same( [ 'index' ], $observation->runLocked( 'status' )['conflicts'], 'Foreign table detected without adopting it' );
	$reject( static fn () => $observation->runLocked( 'install' ), 'Conflicting dependency observation schema' );
	$commit();
	same( false, $db->tableExists( $buildTable, __METHOD__ ), 'Conflict prevents all further DDL' );
	$commit();
	$observer->query( "DROP TABLE $indexTable" );
	$schema = $observation->runLocked( 'install' );
	check( $schema['ready'] && !$schema['readers_enabled'], 'All three owned observation tables installed without readers' );
	check( !$db->tableExists( 'wd_lab_graph_scope_publication', __METHOD__ ), 'No publication table installed' );
	$commit();
	same( $schema['present'], $observation->runLocked( 'install' )['present'], 'Idempotent installation' );
	// Simulate a process interrupted after creating only a subset.
	$observer->query( "DROP TABLE $buildTable" );
	check( !$observation->runLocked( 'status' )['ready'], 'Partial owned installation not ready' );
	$reject( static fn () => $observation->runLocked( 'start' ), 'Complete owned dependency observation schema' );
	$commit();
	check( $observation->runLocked( 'install' )['ready'], 'Resume exact owned partial schema' );
	same( 'building', $observation->runLocked( 'start' )['detail']['status'], 'Start bounded observation build' );
	$steps = 0;
	do {
		$built = $observation->runLocked( 'step', 1 );
		$steps++;
		check( $steps <= 10, 'Small fixture build finishes within step budget' );
		if ( $built['detail']['status'] !== 'complete' ) {
			check( !$built['generation_matches_observed'], 'Incomplete build has no matching generation' );
		}
	} while ( $built['detail']['status'] !== 'complete' );
	check( $built['generation_matches_observed'], 'Completed shadow observation matches graph epoch' );
	same( 'current', $observation->runLocked( 'recheck' )['detail']['status'], 'Current generation is not rebuilt' );
	$audit = $observation->runLocked( 'audit' );
	same( 'matching', $audit['detail']['status'], 'Exact observation audit agrees' );
	check( $audit['detail']['actual'] > 0, 'Actual native graph source was indexed' );
	$comparison = $observation->runLocked( 'compare' );
	same( 'matching', $comparison['detail']['status'], 'Same-snapshot sampled planner parity' );
	check( $comparison['detail']['cases'] > 0 && $comparison['detail']['cases'] <= 8, 'Bounded comparison cases' );
	same( $comparison['detail']['cases'], $comparison['detail']['matching_cases'], 'Every sampled source and reason agrees' );
	check( $comparison['detail']['scanned_states'] > 0 && $comparison['detail']['matched_rows'] > 0, 'Real planner work observed' );
	same( false, $comparison['authoritative'], 'Comparison cannot enable any reader' );
	// Deliberate same-epoch damage in the disposable fixture, not a
	// production repair. Exact scope comparison must detect the missing reason.
	$stored = (array)$db->newSelectQueryBuilder()->select( '*' )->from( $indexTable )
		->where( [ 'wdi_source' => $id, 'wdi_reason' => 'stored-source' ] )->caller( __METHOD__ )->fetchRow();
	check( $stored !== [], 'Fixture contains a stored-source reason' );
	$commit();
	$db->delete( $indexTable, $stored, __METHOD__ );
	$commit();
	same( 'different', $observation->runLocked( 'compare' )['detail']['status'], 'Same-epoch scope mismatch refused' );
	$db->insert( $indexTable, $stored, __METHOD__ );
	$commit();
	same( 'matching', $observation->runLocked( 'compare' )['detail']['status'], 'Exact comparison restored' );
	same( $epoch, GraphChangeJournal::epoch( $db ), 'Comparison never advances graph epoch' );
	same( [], GraphChangeJournal::pending( $db ), 'Comparison never records or acknowledges tokens' );
	$commit();
	$observer->query( "ALTER TABLE $indexTable ADD COLUMN fixture INT NOT NULL" );
	same( [ 'index' ], $observation->runLocked( 'status' )['conflicts'], 'Owned but altered table not adopted' );
	$reject( static fn () => $observation->runLocked( 'rollback' ), 'Conflicting dependency observation schema' );
	$commit();
	check( $db->tableExists( $buildTable, __METHOD__ ), 'Conflicting rollback removes nothing' );
	$commit();
	$observer->query( "ALTER TABLE $indexTable DROP COLUMN fixture" );
	// Losing a table after a completed build is not an interrupted
	// initial installation. Never recreate an empty part of a live index.
	$observer->query( "DROP TABLE $buildTable" );
	$reject( static fn () => $observation->runLocked( 'install' ), 'Populated partial observation schema' );
	$commit();
	check( !$db->tableExists( $buildTable, __METHOD__ ), 'Populated partial installation is not silently repaired' );
	$commit();
	same( [], $observation->runLocked( 'rollback' )['present'], 'Rollback removes only exact observation tables' );
	same( [], $observation->runLocked( 'rollback' )['present'], 'Observation rollback is idempotent' );
	$verifiedBase = $owner->verifyInstalled( $contract );
	same( $installed['schema_sha256'], $verifiedBase['schema_sha256'], 'Existing graph tables unchanged' );
	same( $installed['capture']['metadata_sha256'], $verifiedBase['capture']['metadata_sha256'], 'Capture unchanged' );
	same( $epoch, $verifiedBase['epoch'], 'Observation lifecycle never advances graph epoch' );
	check( GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Existing global checkpoint remains live' );
	same( [], GraphChangeJournal::pending( $db ), 'Observation lifecycle acknowledges no journal token' );
	$commit();
	echo 'WD_DEPENDENCY_OBSERVATION_INSTALLATION=PASS mysql steps=' . $steps . "\n";

	// The actual reviewed maintenance pass can explicitly maintain the
	// three-table observation schema without the publication table or
	// a different repair planner. Use real dirty refresh requests.
	$observation->runLocked( 'install' );
	same( 'recheck-no-retained-generation', $observation->runLocked( 'recheck' )['detail']['reason'],
		'Empty schema is not a retained generation' );
	$observation->runLocked( 'start' );
	same( 'active', $observation->runLocked( 'recheck' )['detail']['status'], 'Current partial fill unchanged' );
	$requestObservationRefresh = static function () use ( $db, $id, $commit ): void {
		$db->doAtomicSection( __METHOD__, static fn () =>
			GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
		$commit();
	};
	$observedPass = static function ( bool $enabled = true, bool $reviewed = false ) use (
		$db, $commit, $owner, $contract, $observation, $services
	): array {
		return ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $report ): void {},
			$reviewed ? [ 'language' => $services->getContentLanguage()->getCode(), 'contract' => $contract ] : null,
			$enabled ? $observation : null );
	};
	$requestObservationRefresh();
	$firstFill = $observedPass();
	same( 'processed', $firstFill['status'], 'Ordinary verified maintenance repairs during live build' );
	same( 1, $firstFill['dependency_observation']['indexed_chunks'], 'Repair maintains live shadow build transactionally' );
	check( $firstFill['dependency_observation']['build']['epoch_matches_observed'],
		'Build survived the repair epoch advance' );
	check( $firstFill['dependency_observation']['step_sources'] <= 100, 'One bounded build step per pass' );
	check( !$firstFill['dependency_observation']['generation_matches_observed'], 'Partial build not a completed generation' );
	same( 1, $firstFill['dependency_observation']['planner_skipped'], 'Partial build is not compared as a complete index' );
	same( 1, $firstFill['dependency_observation']['index_write_attempts'], 'Partial build is still synchronized' );
	$fillPasses = 1;
	do {
		$filled = $observedPass();
		$fillPasses++;
		check( $fillPasses <= 10, 'Bounded normal passes complete small build' );
		check( !$filled['dependency_observation']['readers_enabled'], 'Observation does not activate readers' );
	} while ( !$filled['dependency_observation']['generation_matches_observed'] );
	same( 'matching', $observation->runLocked( 'audit' )['detail']['status'], 'Maintained generation exactly matches real graph' );
	$requestObservationRefresh();
	$kept = $observedPass();
	same( 1, $kept['dependency_observation']['indexed_chunks'], 'Completed generation maintained by next real repair' );
	check( $kept['dependency_observation']['generation_matches_observed'], 'Completed observation remains current' );
	same( 1, $kept['dependency_observation']['planner_matching'], 'Actual repair plan compared without repeating the scan' );
	same( 0, $kept['dependency_observation']['planner_different'], 'Actual plan reasons agree' );
	check( $kept['dependency_observation']['planner_scanned_states'] > 0 &&
		$kept['dependency_observation']['planner_matched_rows'] > 0, 'Paired work counters recorded' );
	same( 1, $kept['dependency_observation']['index_write_attempts'], 'Optional write cost measured' );
	// Real editorial mutation captured by the installed SQL triggers,
	// not only an explicit refresh token.
	$edit = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$edit->setContent( SlotRecord::MAIN, new WikitextContent( 'Plain fixture page, updated.' ) );
	$edit->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph observation edit fixture' ) );
	check( $edit->wasSuccessful(), 'Actual editorial edit saved' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	check( in_array( $id, array_column( GraphChangeJournal::pending( $db ), 'page' ), true ),
		'Real edit captured by installed triggers' );
	$commit();
	$edited = $observedPass();
	same( 'processed', $edited['status'], 'Ordinary worker repairs actual edit' );
	same( 1, $edited['dependency_observation']['planner_matching'], 'Real dirty edit scope parity' );
	check( $edited['dependency_observation']['generation_matches_observed'], 'Real edit keeps observation current' );
	same( 'matching', $observation->runLocked( 'audit' )['detail']['status'], 'Real edited index exact audit' );
	// Same-epoch corruption of the optional count triggers a bounded
	// pre-write refusal. The actual verified graph repair must commit
	// with a new epoch, never keep or adopt the broken observation.
	$generationTable = ArgumentGraphDependencyIndex::GENERATION;
	$oldEpoch = GraphChangeJournal::epoch( $db );
	$db->update( $generationTable, [ 'wdg_rows' => 0 ], [ 'wdg_id' => 1 ], __METHOD__ );
	$commit();
	$metadataAudit = $observation->runLocked( 'audit' )['detail'];
	same( 'unavailable', $metadataAudit['status'], 'Exact rows alone cannot validate a wrong generation count' );
	same( 'index-generation-count-mismatch', $metadataAudit['reason'], 'Generation metadata refusal reason' );
	$requestObservationRefresh();
	$refused = $observedPass();
	same( 'processed', $refused['status'], 'Optional row-budget refusal does not block verified repair' );
	same( 1, $refused['dependency_observation']['refused_chunks'], 'Bounded index refusal explicitly reported' );
	same( 'fixture-index-row-budget', $refused['dependency_observation']['last_refusal'], 'Specific private refusal reason' );
	same( 1, $refused['dependency_observation']['unindexed_chunks'], 'Actual repair committed without index' );
	check( GraphChangeJournal::epoch( $db ) > $oldEpoch, 'Real graph epoch advanced' );
	same( [], GraphChangeJournal::pending( $db ), 'Exact tokens acknowledged by verified repair' );
	same( $oldEpoch, (int)$db->newSelectQueryBuilder()->select( 'wdg_epoch' )->from( $generationTable )
		->where( [ 'wdg_id' => 1 ] )->caller( __METHOD__ )->fetchField(), 'Refused index epoch never advanced' );
	check( !$refused['dependency_observation']['generation_matches_observed'], 'Refused observation is stale' );
	$commit();
	$rebuildObservation = static function () use ( $observation ): void {
		$observation->runLocked( 'rollback' );
		$observation->runLocked( 'install' );
		$observation->runLocked( 'start' );
		for ( $i = 0; $i < 10; $i++ ) {
			$rebuilt = $observation->runLocked( 'step', 100 );
			check( in_array( $rebuilt['detail']['status'], [ 'building', 'auditing', 'complete' ], true ), 'Rebuild succeeds' );
			if ( $rebuilt['detail']['status'] === 'complete' ) {
				return;
			}
		}
		throw new RuntimeException( 'Fixture rebuild exceeded budget' );
	};
	$rebuildObservation();
	// Same-epoch missing reason: a matching generation marker alone
	// cannot establish scope parity. Continue the ordinary repair but
	// deliberately leave the defective optional index at its old epoch.
	$stored = (array)$db->newSelectQueryBuilder()->select( '*' )->from( $indexTable )
		->where( [ 'wdi_source' => $id, 'wdi_reason' => 'stored-source' ] )->caller( __METHOD__ )->fetchRow();
	check( $stored !== [], 'Fixture has a stored-source reason' );
	$db->delete( $indexTable, $stored, __METHOD__ );
	$commit();
	$requestObservationRefresh();
	$different = $observedPass();
	same( 'processed', $different['status'], 'Known scope mismatch never substitutes or blocks verified repair' );
	same( 1, $different['dependency_observation']['planner_different'], 'Exact reason-set mismatch detected' );
	same( 1, $different['dependency_observation']['planner_suppressed_chunks'], 'Mismatching generation not advanced' );
	same( 0, $different['dependency_observation']['index_write_attempts'], 'No optional write after mismatch' );
	same( 'scope-parity-mismatch', $different['dependency_observation']['last_refusal'], 'Specific parity refusal' );
	check( !$different['dependency_observation']['generation_matches_observed'], 'Mismatching index becomes stale' );
	same( [], GraphChangeJournal::pending( $db ), 'Ordinary verified repair acknowledges actual dirty entries' );
	$commit();
	$badRecheck = $observation->runLocked( 'recheck' );
	same( 'auditing', $badRecheck['detail']['status'], 'Stale marker is retired, not restamped' );
	check( !$badRecheck['generation_matches_observed'], 'No current generation before exact audit' );
	$badStep = $observation->runLocked( 'step', 100 );
	same( 'backfill-row-mismatch', $badStep['detail']['reason'], 'Missing reason still fails retained-row audit' );
	check( !$badStep['generation_matches_observed'], 'Corrupted rows cannot be adopted' );
	$rebuildObservation();
	$requestObservationRefresh();
	$ordinary = $observedPass( false );
	check( !array_key_exists( 'dependency_observation', $ordinary ), 'Default worker never adopts observation tables' );
	check( !$observation->runLocked( 'status' )['generation_matches_observed'], 'Unindexed writer makes generation stale' );
	$requestObservationRefresh();
	$stale = $observedPass();
	same( 'processed', $stale['status'], 'Stale optional generation cannot prevent ordinary repair' );
	same( 1, $stale['dependency_observation']['unindexed_chunks'], 'Stale generation explicitly not adopted' );
	same( 1, $stale['dependency_observation']['planner_skipped'], 'Stale generation never compared' );
	check( !$stale['dependency_observation']['generation_matches_observed'], 'Stale generation stays stale' );
	// This real checkpoint revocation is the deployment handoff case:
	// it advances the epoch without changing any graph or index row.
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	same( 'checkpoint-written', ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $contract, $epoch, 120 )['status'], 'Review before handoff-like revocation' );
	$commit();
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Actual native revocation' );
	$commit();
	$afterRevocation = GraphChangeJournal::epoch( $db );
	same( $epoch + 1, $afterRevocation, 'Revocation advances the graph epoch' );
	$commit();
	$indexRows = static function () use ( $db, $indexTable, $commit ): array {
		$rows = [];
		foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( $indexTable )
			->orderBy( [ 'wdi_source', 'wdi_namespace', 'wdi_title', 'wdi_page', 'wdi_reason' ] )
			->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$rows[] = (array)$row;
		}
		$commit();
		return $rows;
	};
	$retained = $indexRows();
	check( $retained !== [], 'Retained exact dependencies exist' );
	$rechecking = $observation->runLocked( 'recheck' );
	same( 'auditing', $rechecking['detail']['status'], 'Retained rows enter a fresh full audit' );
	same( 0, $rechecking['build']['checked'], 'No stale audit credit retained' );
	check( !$rechecking['generation_matches_observed'], 'Recheck start cannot authorize even observation currency' );
	same( 'active', $observation->runLocked( 'recheck' )['detail']['status'], 'Current audit remains resumable' );
	same( 'auditing', $observation->runLocked( 'step', 1 )['detail']['status'], 'One bounded audit step' );
	// The smallest source has already been checked and committed. Delete
	// a row at that source without changing the graph epoch. The later
	// batches must not publish the historical count as a current marker.
	$behind = $retained[0];
	$db->delete( $indexTable, $behind, __METHOD__ );
	$commit();
	for ( $i = 0; $i < 10; $i++ ) {
		$lateAudit = $observation->runLocked( 'step', 100, true );
		if ( $lateAudit['detail']['status'] !== 'auditing' ) {
			break;
		}
	}
	same( 'backfill-count-mismatch', $lateAudit['detail']['reason'],
		'Physical cardinality detects deletion behind the committed cursor' );
	same( 'audit-failed', $lateAudit['build']['phase'], 'Behind-cursor count mismatch parks periodic audit' );
	check( !$lateAudit['generation_matches_observed'], 'No completed generation on stale audit credit' );
	$db->insert( $indexTable, $behind, __METHOD__ );
	$commit();
	same( 'auditing', $observation->runLocked( 'recheck' )['detail']['status'], 'Recheck drops invalid audit credit' );
	same( 'auditing', $observation->runLocked( 'step', 1 )['detail']['status'], 'Corrected first batch rechecked' );
	same( 'checkpoint-written', ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $contract, $afterRevocation, 120 )['status'], 'Second fixture seal' );
	$commit();
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Second handoff-like revocation' );
	$commit();
	same( 'backfill-stale-epoch', $observation->runLocked( 'step', 1 )['detail']['reason'],
		'Old audit cannot continue under a newer epoch' );
	$restarted = $observation->runLocked( 'recheck' );
	same( 'auditing', $restarted['detail']['status'], 'Stale audit restarts explicitly' );
	same( 0, $restarted['build']['checked'], 'All earlier audit credit discarded' );
	$finalEpoch = GraphChangeJournal::epoch( $db );
	$commit();
	for ( $i = 0; $i < 10; $i++ ) {
		$rechecked = $observation->runLocked( 'step', 100 );
		if ( $rechecked['detail']['status'] === 'complete' ) {
			break;
		}
		same( 'auditing', $rechecked['detail']['status'], 'Exact retained rows pass each step' );
	}
	check( $rechecked['generation_matches_observed'], 'New generation after complete exact audit' );
	same( $retained, $indexRows(), 'Retained-row recheck rewrites no dependency row' );
	same( 'matching', $observation->runLocked( 'audit' )['detail']['status'], 'Independent full audit agrees after recheck' );
	same( $finalEpoch, GraphChangeJournal::epoch( $db ), 'Recheck never changes graph epoch' );
	same( [], GraphChangeJournal::pending( $db ), 'Recheck never acknowledges a token' );
	check( !GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Recheck never publishes a reader checkpoint' );
	$commit();
	echo "WD_DEPENDENCY_OBSERVATION_RECHECK=PASS mysql\n";
	// No operator intervention after a reviewed checkpoint-only epoch
	// advance. On a clean idle pass the opt-in worker reuses the rows.
	same( 'checkpoint-written', ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $contract, $finalEpoch, 120 )['status'], 'Seal before automatic recheck' );
	$commit();
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Native revocation before idle recovery' );
	$commit();
	$automatic = $observedPass()['dependency_observation'];
	same( 'auditing', $automatic['recheck_status'], 'Idle worker automatically rechecks retained generation' );
	check( $automatic['step_sources'] <= 100, 'Automatic recovery retains the one-step budget' );
	for ( $i = 0; !$automatic['generation_matches_observed'] && $i < 10; $i++ ) {
		$automatic = $observedPass()['dependency_observation'];
	}
	check( $automatic['generation_matches_observed'], 'Ordinary passes recover completed index' );
	same( $retained, $indexRows(), 'Automatic recheck preserves every retained row' );
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	same( 'checkpoint-written', ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $contract, $epoch, 120 )['status'], 'Seal before mismatch case' );
	$commit();
	$missing = $retained[0];
	$db->delete( $indexTable, $missing, __METHOD__ );
	$commit();
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Stale damaged generation fixture' );
	$commit();
	$failed = $observedPass()['dependency_observation'];
	same( 'audit-failed', $failed['build']['phase'], 'Periodic exact mismatch parks audit' );
	same( 'backfill-row-mismatch', $failed['step_reason'], 'Mismatch reason retained' );
	check( !$failed['generation_matches_observed'], 'Parked failure cannot produce current generation' );
	$again = $observedPass()['dependency_observation'];
	same( null, $again['recheck_status'], 'No automatic restart of failed verification' );
	same( null, $again['step_status'], 'No repeated failed SQL audit per minute' );
	$db->insert( $indexTable, $missing, __METHOD__ );
	$commit();
	same( 'auditing', $observation->runLocked( 'recheck' )['detail']['status'],
		'Explicit recovery restarts parked audit from zero after correction' );
	for ( $i = 0; $i < 10; $i++ ) {
		$restored = $observation->runLocked( 'step', 100 );
		if ( $restored['generation_matches_observed'] ) {
			break;
		}
	}
	check( $restored['generation_matches_observed'], 'Corrected retained rows reverified' );
	same( $retained, $indexRows(), 'Recovery never recreates or replaces dependency rows' );
	echo "WD_DEPENDENCY_OBSERVATION_AUTO_RECHECK=PASS mysql\n";

	// Exercise the real reviewed maintenance planner on the retained
	// production-shaped schema; no new graph or index fill is performed.
	$nativeDigest = $owner->status()['capture']['metadata_sha256'];
	$commit();
	$beforeSealRows = $indexRows();
	$sealTable = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard::TABLE;
	$sealInstall = $observation->runLocked( 'seal-install' );
	same( 'installed', $sealInstall['detail']['status'], 'Optional mutation counter installed explicitly' );
	same( 15, $sealInstall['seal']['matched_triggers'], 'Every graph/index/control DML event captured' );
	check( !$sealInstall['seal']['planner_current'], 'DDL alone grants no planner authority' );
	same( $beforeSealRows, $indexRows(), 'Install preserves every existing index row' );
	same( $nativeDigest, $owner->status()['capture']['metadata_sha256'], 'Native capture review unchanged' );
	$commit();
	$reject( static fn () => $owner->rollback(), 'Remove the optional dependency seal' );
	$reject( static fn () => $observation->runLocked( 'rollback' ), 'Remove dependency seal' );
	$commit();
	$sealedIndex = $observation->runLocked( 'seal-audit' );
	same( 'sealed', $sealedIndex['detail']['status'], 'Independent exact audit adopts retained rows' );
	check( $sealedIndex['seal']['planner_current'], 'Exact audit grants only planner currency' );
	check( !$sealedIndex['readers_enabled'], 'Index proof does not authorize local HTTP readers' );

	// A deployment handoff advances the journal epoch without changing
	// retained graph or index rows. Do not spend one minute per cursor
	// step, and then audit them all again to acquire the seal.
	$advanceRetainedEpoch = static function () use ( $db, $commit ): int {
		$commit();
		$next = $db->doAtomicSection( __METHOD__, static function () use ( $db ): int {
			$epoch = GraphChangeJournal::epoch( $db, true );
			GraphChangeJournal::advance( $db, $epoch );
			return $epoch + 1;
		}, \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
		$commit();
		return $next;
	};
	$retainedBytes = $indexRows();
	$advanceRetainedEpoch();
	$stale = $observation->runLocked( 'status' );
	check( !$stale['generation_matches_observed'] && !$stale['seal']['planner_current'] &&
		$stale['seal']['retained_candidate'], 'Epoch advance retains a candidate, never authority' );
	$deferred = $observedPass( true, true )['dependency_observation'];
	same( null, $deferred['seal_audit_status'], 'Production checkpoint publication takes priority over optional audit' );
	same( null, $deferred['step_status'], 'Deferred retained audit does not start another cursor step' );
	check( !$deferred['seal']['planner_current'], 'Deferred adoption cannot authorize planner' );
	$adopted = $observedPass()['dependency_observation'];
	same( 'sealed', $adopted['seal_audit_status'], 'Actual idle pass adopts stale retained generation' );
	same( 'generation', $adopted['seal_audit_adopted_control'], 'Old marker replaced only after exact audit' );
	same( null, $adopted['step_status'], 'No redundant cursor step before adoption' );
	same( null, $adopted['recheck_status'], 'No retirement/restart of the retained generation' );
	check( $adopted['generation_matches_observed'] && $adopted['seal']['planner_current'],
		'Marker and seal are current atomically' );
	same( $retainedBytes, $indexRows(), 'Stale-generation adoption changes no dependency rows' );
	same( null, $observedPass()['dependency_observation']['seal_audit_status'], 'No repeated full audit on intact seal' );

	// An interrupted older deployment already has credited cursor rows.
	// Their historical credit is never used as independent evidence.
	$advanceRetainedEpoch();
	same( 'auditing', $observation->runLocked( 'recheck' )['detail']['status'], 'Legacy retained audit in progress' );
	same( 'auditing', $observation->runLocked( 'step', 1 )['detail']['status'], 'Retained cursor has credited one batch' );
	$adopted = $observedPass()['dependency_observation'];
	same( 'sealed', $adopted['seal_audit_status'], 'Actual idle pass independently audits all retained rows' );
	same( 'build', $adopted['seal_audit_adopted_control'], 'Audit control atomically becomes generation' );
	same( null, $adopted['build'], 'No obsolete cursor survives successful adoption' );
	same( null, $adopted['step_status'], 'No extra step needed' );
	same( $retainedBytes, $indexRows(), 'Interrupted audit adoption leaves all index rows intact' );

	// Missing content is not repaired by silently stamping its old row
	// count. A parked refusal does not restart a bounded audit every pass.
	$advanceRetainedEpoch();
	$missing = $retainedBytes[0];
	$db->delete( $indexTable, $missing, __METHOD__ );
	$commit();
	$failed = $observedPass()['dependency_observation'];
	same( 'seal-audit-mismatch', $failed['seal_audit_reason'], 'Corrupted retained generation refuses direct adoption' );
	check( !$failed['generation_matches_observed'] && $failed['seal']['audit_parked'] &&
		!$failed['seal']['planner_current'], 'Damaged bytes retain no authority' );
	same( null, $failed['recheck_status'], 'No cursor reset on failed exact audit' );
	same( null, $failed['step_status'], 'No bounded step after a parked refusal' );
	$again = $observedPass()['dependency_observation'];
	same( null, $again['seal_audit_status'], 'Same failed retained revision is not fully audited again' );
	same( null, $again['step_status'], 'Parked revision cannot wake itself by cursor writes' );
	$db->insert( $indexTable, $missing, __METHOD__ );
	$commit();
	$adopted = $observedPass()['dependency_observation'];
	same( 'sealed', $adopted['seal_audit_status'], 'Exact restored revision becomes eligible again' );
	check( $adopted['seal']['planner_current'], 'Restored stale generation safely adopted' );
	same( $retainedBytes, $indexRows(), 'No refill during recovery of retained control' );
	same( [], GraphChangeJournal::pending( $db ), 'Adoption does not acknowledge or create editorial tokens' );
	$commit();
	echo "WD_DEPENDENCY_RETAINED_SEAL_ADOPTION=PASS mysql\n";

	// Sparse damage and a stale declared count are repaired automatically
	// only by the actual idle reviewed pass after global certification.
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	same( 'checkpoint-written', ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $contract, $epoch, 120 )['status'], 'Reviewed clean baseline for index recovery' );
	$commit();
	$healthyRows = $indexRows();
	$missing = $healthyRows[0];
	$extra = array_replace( $missing, [ 'wdi_reason' => 'fixture-extra' ] );
	$db->delete( $indexTable, $missing, __METHOD__ );
	$db->insert( $indexTable, $extra, __METHOD__ );
	$commit();
	check( !$observation->runLocked( 'status' )['seal']['planner_current'], 'Sparse damage closes planner proof' );
	$recovery = $observedPass( true, true )['dependency_observation'];
	same( 'sealed', $recovery['seal_audit_status'], 'Actual idle pass repairs sparse exact difference' );
	same( [ 'sources' => 1, 'inserted' => 1, 'deleted' => 1 ], $recovery['seal_recovery'],
		'Only missing and extra rows rewritten, not the healthy source rows' );
	same( $healthyRows, $indexRows(), 'Sparse recovery restores exact bytes' );
	check( $recovery['seal']['planner_current'], 'Repaired rows and proof become current atomically' );
	same( 'matching', $observation->runLocked( 'audit' )['detail']['status'], 'Independent audit after sparse recovery' );
	$db->update( ArgumentGraphDependencyIndex::GENERATION, [ 'wdg_rows' => count( $healthyRows ) - 1 ],
		[ 'wdg_id' => 1 ], __METHOD__ );
	$commit();
	$recovery = $observedPass( true, true )['dependency_observation'];
	same( [ 'sources' => 0, 'inserted' => 0, 'deleted' => 0 ], $recovery['seal_recovery'],
		'Wrong declared count corrected without rewriting healthy dependencies' );
	same( count( $healthyRows ), $recovery['seal']['planner_current'] ?
		$observation->runLocked( 'audit' )['detail']['actual'] : -1, 'Exact corrected generation count' );
	same( $healthyRows, $indexRows(), 'All other rows remain unchanged' );
	same( $epoch, GraphChangeJournal::epoch( $db ), 'Index recovery never advances graph epoch' );
	check( GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Index recovery never closes or publishes global fence' );
	same( [], GraphChangeJournal::pending( $db ), 'No editorial acknowledgement by index recovery' );
	$commit();

	// More than 32 damaged sources is not a sparse recovery. Keep the
	// exact failed bytes for review, with no recurring expensive scan.
	$foreign = [];
	for ( $i = 1; $i <= 33; $i++ ) {
		$foreign[] = [ 'wdi_source' => 4000000000 + $i, 'wdi_namespace' => 0,
			'wdi_title' => 'fixture-foreign', 'wdi_page' => 0, 'wdi_reason' => 'target' ];
	}
	$db->insert( $indexTable, $foreign, __METHOD__ );
	$commit();
	$damaged = $indexRows();
	$failed = $observedPass( true, true )['dependency_observation'];
	same( 'seal-recovery-budget-or-shape', $failed['seal_audit_reason'], 'Large damage remains parked' );
	check( $failed['seal']['audit_parked'] && !$failed['seal']['planner_current'], 'No authority for excessive damage' );
	same( null, $failed['seal_recovery'], 'No partial recovery after budget refusal' );
	same( $damaged, $indexRows(), 'Budget refusal writes no dependency row' );
	same( null, $observedPass( true, true )['dependency_observation']['seal_audit_status'],
		'Parked failure is not repeatedly scanned' );
	$db->delete( $indexTable, [ 'wdi_source' => array_column( $foreign, 'wdi_source' ) ], __METHOD__ );
	$commit();
	$recovery = $observedPass( true, true )['dependency_observation'];
	same( 'sealed', $recovery['seal_audit_status'], 'Changed revision reopens exact audit' );
	same( $healthyRows, $indexRows(), 'Recovery from excessive damage preserves retained rows' );
	$observer->query( "TRUNCATE TABLE $indexTable" );
	$failed = $observedPass( true, true )['dependency_observation'];
	same( 'seal-recovery-budget-or-shape', $failed['seal_audit_reason'], 'An empty damaged index is never rebuilt automatically' );
	check( $failed['seal']['audit_parked'] && !$failed['seal']['planner_current'], 'Truncated index cannot gain authority' );
	same( [], $indexRows(), 'No implicit refill even in the tiny fixture' );
	$db->insert( $indexTable, $healthyRows, __METHOD__ );
	$commit();
	same( 'sealed', $observedPass( true, true )['dependency_observation']['seal_audit_status'],
		'Restored physical table requires a fresh exact audit' );
	echo "WD_DEPENDENCY_SPARSE_RECOVERY=PASS mysql\n";

	// Real editorial save through the actual existing SQL capture path.
	$edit = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$edit->setContent( SlotRecord::MAIN, new WikitextContent( 'Plain fixture page with sealed planner.' ) );
	$edit->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph sealed-index edit fixture' ) );
	check( $edit->wasSuccessful(), 'Actual save before indexed repair' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	$fast = $observedPass();
	same( 'processed', $fast['status'], 'Real maintenance repairs using sealed dependency index' );
	$report = $fast['dependency_observation'];
	same( 1, $report['planner_indexed'], 'Actual repair consumed the index' );
	same( 0, $report['planner_fallback'], 'No reference fallback on intact seal' );
	same( 0, $report['planner_matching'], 'Ordinary full-scan observer not invoked' );
	same( 0, $report['planner_scanned_states'], 'No graph state scan for sealed plan' );
	same( 0, $report['planner_scanned_edges'], 'No graph edge scan for sealed plan' );
	check( $report['planner_verified_matched_rows'] > 0, 'Actual indexed lookup measured' );
	check( $report['seal']['planner_current'], 'Verified repair carries seal atomically' );
	same( [], GraphChangeJournal::pending( $db ), 'Actual edited token acknowledged' );
	$commit();
	same( 'matching', $observation->runLocked( 'audit' )['detail']['status'], 'Post-repair independent audit' );

	// A cancelled transaction must roll back both index content and its
	// invalidating revision. A committed equal-count alteration must not.
	$beforeRows = $indexRows();
	$stored = $beforeRows[0];
	try {
		$db->doAtomicSection( __METHOD__, static function () use ( $db, $indexTable, $stored ): void {
			$db->delete( $indexTable, $stored, __METHOD__ );
			throw new RuntimeException( 'fixture-cancel-index-write' );
		}, \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
		throw new RuntimeException( 'Missing fixture cancellation' );
	} catch ( RuntimeException $error ) {
		same( 'fixture-cancel-index-write', $error->getMessage(), 'Intentional fixture cancellation' );
	}
	$commit();
	same( $beforeRows, $indexRows(), 'Cancelled index write is rolled back' );
	check( $observation->runLocked( 'status' )['seal']['planner_current'], 'Cancelled mutation preserves proof' );

	// Detect direct graph DML that did not advance the repair epoch.
	$source = $db->newSelectQueryBuilder()->select( [ 'wagp_dependencies', 'wagp_valid_until' ] )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => (int)$source->wagp_valid_until + 1 ],
		[ 'wagp_page' => $id ], __METHOD__ );
	$commit();
	check( $observation->runLocked( 'status' )['seal']['planner_current'], 'Identical expiry renewal leaves dependencies intact' );
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => (int)$source->wagp_valid_until,
		'wagp_dependencies' => '{"fixture":"changed"}' ], [ 'wagp_page' => $id ], __METHOD__ );
	$commit();
	same( $epoch, GraphChangeJournal::epoch( $db ), 'Direct graph DML leaves journal epoch unchanged' );
	$commit();
	$rawGraph = $observation->runLocked( 'status' );
	check( $rawGraph['generation_matches_observed'] && !$rawGraph['seal']['planner_current'],
		'Direct same-epoch graph dependency mutation revokes index proof' );
	$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => $source->wagp_dependencies ],
		[ 'wagp_page' => $id ], __METHOD__ );
	$commit();
	$recoveredSeal = $observedPass()['dependency_observation'];
	same( 'sealed', $recoveredSeal['seal_audit_status'], 'Idle maintenance independently reseals restored rows' );
	check( $recoveredSeal['seal']['planner_current'], 'Automatic reseal is current' );

	// A second independent SQL session changes a row between planning
	// and the first locked chunk, without changing epoch or cardinality.
	$requestObservationRefresh();
	$pendingBefore = GraphChangeJournal::pending( $db );
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	$seal = $observation->plannerSeal();
	$raced = GraphRepairBatch::runCampaign( 100, 10, false, 10, null, true, true, true,
		static function (): void {
			throw new RuntimeException( 'A superseded plan must not reach its writer' );
		}, null, $seal->plan( ... ),
		static function ( \Wikimedia\Rdbms\IDatabase $connection, int $before ) use ( $observer, $indexTable, $id, $seal ): bool {
			$observer->query( "UPDATE $indexTable SET wdi_reason='altered-reason'
				WHERE wdi_source=$id AND wdi_reason='stored-source'" );
			same( 1, $observer->affected_rows, 'Independent same-count index corruption' );
			return $seal->lockPlanned( $connection, $before );
		} );
	same( 'index-proof-superseded', $raced['status'], 'Fresh locked chunk rejects the changed proof' );
	same( 0, $raced['committed_chunks'], 'Superseded index plan commits no chunks' );
	same( 0, $raced['acknowledged'], 'Superseded index plan acknowledges nothing' );
	same( $pendingBefore, GraphChangeJournal::pending( $db ), 'All original tokens retained on proof loss' );
	same( $epoch, GraphChangeJournal::epoch( $db ), 'Refused chunk leaves graph epoch unchanged' );
	$commit();
	$changed = $observation->runLocked( 'status' );
	check( $changed['generation_matches_observed'] && !$changed['seal']['planner_current'],
		'Equal-count same-epoch index mutation invalidates sealed plan' );
	$fallback = $observedPass();
	same( 'processed', $fallback['status'], 'Ordinary verified maintenance repairs after proof loss' );
	same( 0, $fallback['dependency_observation']['planner_indexed'], 'No consumption of damaged index' );
	same( 1, $fallback['dependency_observation']['planner_fallback'], 'Verified scan selected automatically' );
	// An unknown reason is rejected before the reason-set comparison.
	// This is stronger than accepting the invalid row as a candidate.
	same( 1, $fallback['dependency_observation']['planner_unavailable'], 'Invalid index row refused by shadow lookup' );
	same( 0, $fallback['dependency_observation']['planner_matching'], 'Corrupted row cannot match the reference' );
	same( 'invalid-index-row', $fallback['dependency_observation']['last_refusal'], 'Specific invalid-row refusal' );
	same( 1, $fallback['dependency_observation']['planner_suppressed_chunks'], 'Do not advance the damaged index' );
	same( 0, $fallback['dependency_observation']['index_write_attempts'], 'No index write after invalid-row refusal' );
	same( null, $fallback['dependency_observation']['seal_audit_status'],
		'Editorial repair completion never waits for a new exact seal audit' );
	check( !$fallback['dependency_observation']['generation_matches_observed'] &&
		!$fallback['dependency_observation']['seal']['planner_current'], 'Damaged index remains unavailable after repair' );
	same( [], GraphChangeJournal::pending( $db ), 'Fallback safely acknowledges exact tokens' );
	$commit();
	$observer->query( "UPDATE $indexTable SET wdi_reason='stored-source'
		WHERE wdi_source=$id AND wdi_reason='altered-reason'" );
	$observation->runLocked( 'recheck' );
	for ( $i = 0; $i < 10; $i++ ) {
		$verifiedRows = $observation->runLocked( 'step', 100 );
		if ( $verifiedRows['generation_matches_observed'] ) {
			break;
		}
	}
	check( $verifiedRows['generation_matches_observed'], 'Retained rows recover without index refill' );
	$recoveredSeal = $observedPass()['dependency_observation'];
	same( 'sealed', $recoveredSeal['seal_audit_status'], 'Retained index automatically resealed after recovery' );
	check( $recoveredSeal['seal']['planner_current'], 'Recovered index is current' );

	// TRUNCATE is DDL, not row DML. A changed physical InnoDB table
	// identity must invalidate the old proof even with the same epoch.
	$beforeTruncate = $indexRows();
	$observer->query( "TRUNCATE TABLE $indexTable" );
	$truncated = $observation->runLocked( 'status' );
	check( $truncated['generation_matches_observed'] && !$truncated['seal']['planner_current'],
		'Physical identity detects DDL not captured by row triggers' );
	$parked = $observedPass()['dependency_observation'];
	same( 'seal-audit-mismatch', $parked['seal_audit_reason'], 'Missing content refuses independent adoption' );
	check( $parked['seal']['audit_parked'] && !$parked['seal']['planner_current'], 'Failed audit parks exact revision' );
	same( null, $observedPass()['dependency_observation']['seal_audit_status'],
		'Unchanged failed proof is not audited every idle minute' );
	$db->insert( $indexTable, $beforeTruncate, __METHOD__ );
	$commit();
	$recoveredSeal = $observedPass()['dependency_observation'];
	same( 'sealed', $recoveredSeal['seal_audit_status'], 'Actual content change resumes independent adoption' );
	check( $recoveredSeal['seal']['planner_current'], 'Exact restored fixture resealed' );
	$observer->query( 'DROP TRIGGER wd_dep_seal_index_update' );
	$incomplete = $observation->runLocked( 'status' );
	check( !$incomplete['seal']['ready'] && !$incomplete['seal']['planner_current'], 'Missing trigger refuses planner' );
	$resumed = $observation->runLocked( 'seal-install' );
	check( $resumed['seal']['ready'] && !$resumed['seal']['planner_current'], 'Resume invalidates old seal' );
	same( 'sealed', $observation->runLocked( 'seal-audit' )['detail']['status'], 'Resumed capture requires a new audit' );
	$beforeRemoval = $indexRows();
	$removedSeal = $observation->runLocked( 'seal-rollback' );
	same( 'removed', $removedSeal['detail']['status'], 'Only exact optional seal removed' );
	same( 'absent', $removedSeal['seal']['storage'], 'Optional storage removed last' );
	same( $beforeRemoval, $indexRows(), 'Seal rollback preserves the index' );
	same( $nativeDigest, $owner->status()['capture']['metadata_sha256'], 'Native capture unchanged after seal rollback' );
	$commit();
	echo "WD_DEPENDENCY_SEALED_PLANNER=PASS mysql\n";
	$observation->runLocked( 'rollback' );
	$requestObservationRefresh();
	$absent = $observedPass();
	same( 'processed', $absent['status'], 'Missing optional schema cannot prevent ordinary repair' );
	check( !$absent['dependency_observation']['schema_ready'], 'Worker does not create missing schema' );
	same( [], GraphChangeJournal::pending( $db ), 'Actual repairs retain exact acknowledgement semantics' );
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	same( 'checkpoint-written', ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $contract, $epoch, 120 )['status'], 'Ordinary certification still independently published' );
	$commit();
	echo 'WD_DEPENDENCY_OBSERVATION_MAINTENANCE=PASS mysql passes=' . $fillPasses . "\n";


	$reject( static fn () => ArgumentGraphCheckpointCycle::revoke( $db, str_repeat( 'f', 64 ) ), 'foreign' );
	$commit();
	check( GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Wrong owner cannot revoke' );
	$commit();
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Owned fixture checkpoint revoked' );
	$commit();
	same( 'absent', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Idempotent revocation' );
	$commit();
	// Complete maintenance -> checkpoint -> edit -> repair -> new seal
	// uses actual MediaWiki tables and 21 real capture triggers.
	$state = [
		'campaign_id' => str_repeat( 'a', 32 ), 'language' => $language, 'scan_complete' => true,
		'migration' => 'verified-refresh-v1', 'runtime_sha256' => str_repeat( 'c', 64 ),
		'database_sha256' => $installed['database_sha256'],
		'capture_sha256' => $installed['capture']['metadata_sha256'],
		'schema_sha256' => $installed['schema_sha256'],
	];
	$contract = ArgumentGraphCheckpointCycle::contract( $state );
	check( $contract !== ArgumentGraphCheckpointCycle::contract( [ 'runtime_sha256' => str_repeat( 'd', 64 ) ] + $state ),
		'Experimental checkpoint contract bound to migration runtime' );
	$guard = static fn () => $owner->verifyInstalled( $contract );
	$pass = static function ( int $rounds = 1 ) use ( $db, $language, $contract, $commit, $guard ): array {
		$result = ArgumentGraphMaintenancePass::run( $db, $rounds, 0, 0, $commit, $guard,
			static function ( string $event, array $data ): void {} );
		return ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 120, $result, $commit, $guard );
	};
	$first = $pass();
	same( 'checkpoint-written', $first['status'], 'Idle verified maintenance publishes only experimental checkpoint' );
	$again = $pass();
	same( 'checkpoint-written', $again['status'], 'Owned checkpoint can be renewed without repair' );
	same( $first['epoch'], $again['epoch'], 'Idle renewal does not invalidate current graph epoch' );
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	check( !GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Dirty token immediately closes old checkpoint' );
	$commit();
	$repaired = $pass();
	same( 'checkpoint-written', $repaired['status'], 'Verified repair republishes checkpoint atomically' );
	check( $repaired['epoch'] > $first['epoch'], 'Old repair epoch never revived' );
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$blockedPass = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 120,
		[ 'status' => 'pending', 'journal_pending_observed' => true ], $commit, $guard );
	same( 'blocked', $blockedPass['status'], 'Incomplete maintenance never republishes' );
	same( 'revoked', $blockedPass['revocation'], 'Incomplete maintenance revokes old checkpoint' );
	same( 1, count( GraphChangeJournal::pending( $db ) ), 'Revocation preserves outstanding token' );
	$commit();
	same( 'checkpoint-written', $pass()['status'], 'Next verified pass repairs pending token' );
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $contract ), 'Leave fixture unsealed' );
	$commit();
	// Exercise the reviewed-domain publisher against the actual installed
	// MariaDB fixture; these synthetic approval/runtime values are tests only.
	$state += [ 'after' => $id, 'through' => $id ];
	$review = [
		'language' => $language, 'campaign_id' => $state['campaign_id'],
		'database_sha256' => $state['database_sha256'], 'capture_sha256' => $state['capture_sha256'],
		'schema_sha256' => $state['schema_sha256'], 'producer_runtime_sha256' => $state['runtime_sha256'],
		'deployment_sha256' => str_repeat( 'd', 64 ), 'review_sha256' => str_repeat( 'e', 64 ),
		'pilot_titles' => [ $title->getDBkey() ],
	];
	$production = ArgumentGraphProductionCheckpoint::binding( $state, $owner->verifyInstalled(),
		$review, $language, $state['campaign_id'] );
	check( $production !== $contract, 'Production and experimental seals have distinct domains' );
	$reject( static fn () => ArgumentGraphProductionCheckpoint::binding( [ 'scan_complete' => false ] + $state,
		$installed, $review, $language, $state['campaign_id'] ), 'Completed producer' );
	$reject( static fn () => ArgumentGraphProductionCheckpoint::binding( $state, $installed,
		[ 'database_sha256' => str_repeat( 'f', 64 ) ] + $review, $language, $state['campaign_id'] ),
		'Production installation binding differs' );
	$runtime = [ 'status' => 'runtime-observed', 'runtime_sha256' => $review['deployment_sha256'] ];
	ArgumentGraphProductionCheckpoint::assertDeployment( $review, $runtime, $review, $production,
		$review['pilot_titles'], $language );
	$reject( static fn () => ArgumentGraphProductionCheckpoint::assertDeployment( $review,
		[ 'runtime_sha256' => str_repeat( 'f', 64 ) ] + $runtime, $review, $production,
		$review['pilot_titles'], $language ), 'Reviewed deployment' );
	$reject( static fn () => ArgumentGraphProductionCheckpoint::assertDeployment( $review, $runtime, $review,
		$production, [ 'Unapproved_title' ], $language ), 'Reviewed deployment' );
	$productionGuard = static function () use ( $owner, $state, $review, $production, $language, $runtime ): void {
		ArgumentGraphProductionCheckpoint::binding( $state, $owner->verifyInstalled( $production ),
			$review, $language, $state['campaign_id'] );
		ArgumentGraphProductionCheckpoint::assertDeployment( $review, $runtime, $review, $production,
			$review['pilot_titles'], $language );
	};
	$productionRevoke = static function () use ( $db, $owner, $production, $commit ): string {
		$owner->verifyInstalled( $production );
		$commit();
		$status = ArgumentGraphCheckpointCycle::revoke( $db, $production );
		$commit();
		return $status;
	};
	$publishProduction = static fn ( callable $guard ) => ArgumentGraphProductionCheckpoint::publish(
		$db, $language, $production, 120, $commit, $guard, $productionRevoke );
	$published = $publishProduction( $productionGuard );
	same( 'checkpoint-written', $published['status'], 'Reviewed production publisher writes bounded seal' );
	check( GraphChangeJournal::matchesFence( $db, $production, time() ), 'Production seal visible' );
	check( !GraphChangeJournal::matchesFence( $db, $contract, time() ), 'Experimental seal not revived' );
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$blocked = $publishProduction( $productionGuard );
	same( 'blocked', $blocked['status'], 'Dirty journal refuses production publication' );
	same( 'revoked', $blocked['revocation'], 'Blocked publisher revokes its own seal' );
	same( 1, count( GraphChangeJournal::pending( $db ) ), 'Production revocation preserves dirty token' );
	$commit();
	same( 'reconciled-candidates', GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true )['status'],
		'Old unsealed repair path resumes after production revocation' );
	$commit();
	$guards = 0;
	$reject( static function () use ( $publishProduction, $productionGuard, &$guards ): void {
		$publishProduction( static function () use ( $productionGuard, &$guards ): void {
			$productionGuard();
			if ( ++$guards === 2 ) {
				throw new RuntimeException( 'Fixture deployment drift' );
			}
		} );
	}, 'Fixture deployment drift' );
	check( !GraphChangeJournal::matchesFence( $db, $production, time() ), 'Post-publication drift revokes seal' );
	$commit();
	$owner->verifyInstalled();
	// Reviewed handoff uses the same durable journal and compact SQL seal,
	// but cannot grant either existing pilot or experimental authority.
	$handoff = $review;
	unset( $handoff['pilot_titles'], $handoff['deployment_sha256'] );
	$handoff['maintenance_runtime_sha256'] = $runtime['runtime_sha256'];
	$reviewedContract = ArgumentGraphReviewedMaintenance::contract( $handoff, $language );
	check( is_string( $reviewedContract ) && $reviewedContract !== $contract &&
		$reviewedContract !== $production, 'Distinct reviewed maintenance seal' );
	same( null, GraphNavigationReview::contract( $handoff, $language ), 'Handoff never grants pilot reader authority' );
	same( null, ArgumentGraphReviewedMaintenance::contract( $review, $language ), 'Pilot review cannot authorize handoff' );
	ArgumentGraphReviewedMaintenance::assertBinding( $state, $owner->verifyInstalled(), $handoff, $language,
		$state['campaign_id'] );
	ArgumentGraphReviewedMaintenance::assertRuntime( $handoff, $runtime, $language );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::assertBinding( [ 'scan_complete' => false ] + $state,
		$installed, $handoff, $language, $state['campaign_id'] ), 'completed producer' );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::assertBinding( $state, $installed,
		[ 'capture_sha256' => str_repeat( 'f', 64 ) ] + $handoff, $language, $state['campaign_id'] ), 'installation differs' );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $handoff,
		[ 'runtime_sha256' => $state['runtime_sha256'] ] + $runtime, $language ), 'runtime differs' );
	$handoffGuard = static function () use ( $owner, $state, $handoff, $reviewedContract, $language, $runtime ): void {
		ArgumentGraphReviewedMaintenance::assertBinding( $state, $owner->verifyInstalled( $reviewedContract ),
			$handoff, $language, $state['campaign_id'] );
		ArgumentGraphReviewedMaintenance::assertRuntime( $handoff, $runtime, $language );
	};
	$handoffPass = static function () use ( $db, $language, $reviewedContract, $commit, $handoffGuard ): array {
		$result = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit, $handoffGuard,
			static function ( string $event, array $data ): void {} );
		return ArgumentGraphCheckpointCycle::finish( $db, $language, $reviewedContract, 120,
			$result, $commit, $handoffGuard );
	};
	$handoffFirst = $handoffPass();
	same( 'checkpoint-written', $handoffFirst['status'], 'Reviewed handoff publishes its own seal' );
	$handoffObserved = $owner->readiness( true )['reviewed_installation'];
	same( 'published', $handoffObserved['checkpoint_state'], 'Read-only preflight sees published checkpoint' );
	same( $handoff['capture_sha256'], $handoffObserved['capture_sha256'], 'Preflight binds actual capture' );
	same( $handoff['schema_sha256'], $handoffObserved['schema_sha256'], 'Preflight binds actual schema' );
	check( !GraphChangeJournal::matchesFence( $db, $production, time() ), 'Reviewed seal cannot authorize pilot' );
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	check( !GraphChangeJournal::matchesFence( $db, $reviewedContract, time() ), 'Dirty journal vetoes reviewed seal' );
	$commit();
	$handoffNext = $handoffPass();
	same( 'checkpoint-written', $handoffNext['status'], 'Verified repair republishes reviewed seal' );
	check( $handoffNext['epoch'] > $handoffFirst['epoch'], 'Old epoch never reused during handoff' );
	// Test the handoff against the real MariaDB control row.
	$nextReview = [ 'review_sha256' => str_repeat( '6', 64 ) ] + $handoff +
		[ 'maintenance_compatibility_sha256' => str_repeat( '7', 64 ) ];
	$nextContract = ArgumentGraphReviewedMaintenance::contract( $nextReview, $language );
	same( $reviewedContract, ArgumentGraphReviewedMaintenance::previousContract( $handoff, $nextReview, $language ),
		'Both approved descriptors identify the exact predecessor' );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::previousContract( $handoff,
		[ 'database_sha256' => str_repeat( '0', 64 ) ] + $nextReview, $language ), 'migration provenance' );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::previousContract( $handoff,
		[ 'review_sha256' => $handoff['review_sha256'] ] + $nextReview, $language ), 'independently reviewed' );
	$reject( static fn () => $owner->verifyInstalled( $nextContract ), 'Unexpected published checkpoint' );
	$owner->verifyInstalled( $nextContract, $reviewedContract );
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	$foreignSeal = ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $nextContract, $epoch, 120, str_repeat( '0', 64 ) );
	$commit();
	same( 'foreign-or-inconsistent-checkpoint', $foreignSeal['reason'], 'Cannot transfer an unapproved predecessor' );
	check( GraphChangeJournal::matchesFence( $db, $reviewedContract, time() ), 'Foreign transfer preserves owned seal' );
	$commit();
	$transfer = ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $nextContract, $epoch, 120, $reviewedContract );
	$commit();
	same( 'checkpoint-written', $transfer['status'], 'Reviewed transfer committed' );
	same( 'transferred', $transfer['handoff'], 'Predecessor replaced atomically' );
	same( $epoch + 1, $transfer['epoch'], 'Handoff rotates cache generation' );
	check( !GraphChangeJournal::matchesFence( $db, $reviewedContract, time() ), 'Old reader domain no longer valid' );
	check( GraphChangeJournal::matchesFence( $db, $nextContract, time() ), 'New domain visible' );
	$commit();
	$retry = ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $nextContract, $transfer['epoch'], 120, $reviewedContract );
	$commit();
	same( 'already-current', $retry['handoff'], 'Interrupted caller can repeat the transfer' );
	same( $transfer['epoch'], $retry['epoch'], 'Retry does not rotate again' );
	$rollback = ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $reviewedContract, $retry['epoch'], 120, $nextContract );
	$commit();
	same( 'transferred', $rollback['handoff'], 'Rollback is another independently reviewed transfer' );
	same( $retry['epoch'] + 1, $rollback['epoch'], 'Rollback never revives old cache generation' );
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$dirtyEpoch = GraphChangeJournal::epoch( $db );
	$commit();
	$dirtyTransfer = ArgumentGraphCheckpointAssessment::publishReviewed(
		$db, $language, $nextContract, $dirtyEpoch, 120, $reviewedContract );
	$commit();
	same( 'pending', $dirtyTransfer['reason'], 'Dirty journal refuses transfer' );
	same( 1, count( GraphChangeJournal::pending( $db ) ), 'Transfer does not acknowledge the edit' );
	$commit();
	same( 'checkpoint-written', $handoffPass()['status'], 'Ordinary maintenance repairs before handoff retry' );
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $reviewedContract ), 'Reviewed seal revoked explicitly' );
	$commit();
	same( 'unsealed', $owner->readiness( true )['reviewed_installation']['checkpoint_state'],
		'Preflight recognizes revoked checkpoint without changing it' );
	$owner->verifyInstalled();
	// Exercise the reviewed patch policy against the same actual MariaDB
	// installation. Version inputs are deliberately synthetic: a future PHP
	// patch may not yet be available. The runtime compatibility calculation,
	// guard, journal, checkpoint and generation below are the real ones.
	$patchSettings = [ 'CacheEpoch' => '20261218170000' ];
	$patchObservation = static function ( string $php ) use ( $patchSettings, $language ): array {
		$versions = [ MW_VERSION, $php, $language, \MediaWiki\Extension\DebatePHP\ArgumentMapProjection::DATA_KEY ];
		$parts = [ 'settings_sha256' => hash( 'sha256', serialize( $patchSettings ) ),
			'components_sha256' => str_repeat( '1', 64 ), 'hook_descriptions_sha256' => str_repeat( '2', 64 ),
			'wikidebates_source_sha256' => str_repeat( '3', 64 ),
			'versions_sha256' => hash( 'sha256', serialize( $versions ) ),
			'native_config_sha256' => str_repeat( '5', 64 ) ];
		return [ 'status' => 'runtime-observed', 'runtime_sha256' => hash( 'sha256', serialize( $parts ) ),
			'maintenance_compatibility_sha256' => GraphValidationContext::maintenanceCompatibility(
				$patchSettings, $parts, $versions ) ];
	};
	$observed = $patchObservation( '8.4.29' );
	$patched = $patchObservation( '8.4.30' );
	check( $observed['runtime_sha256'] !== $patched['runtime_sha256'], 'Exact PHP patch runtime differs' );
	same( $observed['maintenance_compatibility_sha256'], $patched['maintenance_compatibility_sha256'],
		'Ordinary patch keeps the reviewed compatibility identity' );
	$compatible = [ 'maintenance_runtime_sha256' => $observed['runtime_sha256'],
		'maintenance_compatibility_sha256' => $observed['maintenance_compatibility_sha256'] ] + $handoff;
	$compatibleContract = ArgumentGraphReviewedMaintenance::contract( $compatible, $language );
	check( is_string( $compatibleContract ) && $compatibleContract !== $reviewedContract,
		'Compatibility review creates a new explicit domain' );
	$compatiblePass = static function ( array $observation ) use ( $owner, $state, $compatible,
		$compatibleContract, $language, $db, $commit ): array {
		$guard = static function () use ( $owner, $state, $compatible, $compatibleContract, $language, $observation ): void {
			ArgumentGraphReviewedMaintenance::assertBinding( $state, $owner->verifyInstalled( $compatibleContract ),
				$compatible, $language, $state['campaign_id'] );
			ArgumentGraphReviewedMaintenance::assertRuntime( $compatible, $observation, $language );
		};
		$result = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit, $guard,
			static function ( string $event, array $data ): void {} );
		return ArgumentGraphCheckpointCycle::finish( $db, $language, $compatibleContract, 120, $result, $commit, $guard );
	};
	$beforeRotation = $compatiblePass( $observed );
	same( 'checkpoint-written', $beforeRotation['status'], 'V2 approved maintenance publishes' );
	$cleanPatch = $compatiblePass( $patched );
	same( 'checkpoint-written', $cleanPatch['status'], 'Clean PHP patch refresh renews the same reviewed seal' );
	same( $beforeRotation['epoch'], $cleanPatch['epoch'], 'Clean compatible patch must not rotate cache generation' );
	check( GraphChangeJournal::matchesFence( $db, $compatibleContract, time() ),
		'Original reviewed reader domain stays visible after compatible patch' );
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$afterRotation = $compatiblePass( $patched );
	same( 'checkpoint-written', $afterRotation['status'], 'Compatible rotation repairs and renews the same domain' );
	check( $afterRotation['epoch'] > $beforeRotation['epoch'], 'Repair uses new journal epoch after rotation' );
	check( GraphChangeJournal::matchesFence( $db, $compatibleContract, time() ), 'V2 seal is visible after repair' );
	$commit();
	$reject( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $compatible,
		$patchObservation( '8.5.0' ), $language ), 'runtime differs' );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $compatible,
		$patchObservation( '8.4.28' ), $language ), 'runtime differs' );
	$reject( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $compatible,
		[ 'maintenance_compatibility_sha256' => str_repeat( 'f', 64 ) ] + $observed, $language ), 'runtime differs' );
	same( 'revoked', ArgumentGraphCheckpointCycle::revoke( $db, $compatibleContract ), 'Leave v2 fixture unsealed' );
	$commit();
	$owner->verifyInstalled();
	$epoch = GraphChangeJournal::epoch( $db );
	$commit();
	// Simulate expiry without a native page edit. Compact assessment
	// must refuse even if the journal is empty.
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => time() - 1 ], [ 'wagp_page' => $id ], __METHOD__ );
	$commit();
	$expired = ArgumentGraphCheckpointAssessment::observe( $db, $language );
	$commit();
	same( 'blocked', $expired['status'], 'Expired source closes prospective gate' );
	same( 1, $expired['expiry']['expired'], 'Expired negative source counted' );
	same( null, $expired['potential_valid_until'], 'No deadline on expired source' );
	$expiredSeal = ArgumentGraphCheckpointAssessment::publishReviewed( $db, $language, $contract, $epoch );
	$commit();
	same( false, $expiredSeal['checkpoint_written'], 'Expired inventory cannot publish' );
	$db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id ] ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$dirty = ArgumentGraphCheckpointAssessment::observe( $db, $language );
	$commit();
	same( 'pending', $dirty['reason'], 'Dirty journal vetoes even read-only assessment' );
	same( 1, $dirty['pending_count'], 'Pending identity preserved' );
	$dirtySeal = ArgumentGraphCheckpointAssessment::publishReviewed( $db, $language, $contract, $epoch );
	$commit();
	same( false, $dirtySeal['checkpoint_written'], 'Pending identity vetoes publication' );
	same( 'reconciled-candidates', GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true )['status'],
		'Actual expiry repaired through existing worker' );
	$commit();
	$verified = $owner->verifyInstalled();
	same( $installed['schema_sha256'], $verified['schema_sha256'], 'Schema unchanged by repair' );
	same( $installed['capture']['metadata_sha256'], $verified['capture']['metadata_sha256'], 'Capture unchanged by repair' );

	// An unrelated trigger vetoes rollback; no DDL must be performed.
	$observer->query( 'CREATE TRIGGER wd_install_fixture_extra AFTER INSERT ON page FOR EACH ROW SET @fixture=1' );
	$reject( static fn () => $owner->rollback(), 'Conflicting' );
	$commit();
	$observer->query( 'DROP TRIGGER wd_install_fixture_extra' );
	same( 21, $owner->verifyInstalled()['capture']['matched_triggers'], 'Conflict left graph triggers intact' );

	// An interrupted/partial install cannot be used for staging, but its
	// owned matching subset can be removed safely.
	$name = array_key_first( GraphSqlCapture::expected() );
	$observer->query( "DROP TRIGGER $name" );
	$reject( static fn () => $owner->verifyInstalled(), 'Incomplete' );
	$commit();
	$removed = $owner->rollback();
	same( [], $removed['tables'], 'Owned tables removed' );
	same( 0, $removed['capture']['matched_triggers'], 'Triggers removed before journal' );
	same( [], $owner->rollback()['tables'], 'Rollback is idempotent' );
	$count = $observer->query( 'SELECT COUNT(*) AS n FROM page WHERE page_id=' .
		(int)$revision->getPageId() )->fetch_assoc();
	same( 1, (int)$count['n'], 'Native wiki page preserved' );
	$observer->close();
} finally {
	$owner->release();
}
echo "OK: owned installation, lock, real capture, fresh repair, conflicts, partial rollback and native page preservation\n";
