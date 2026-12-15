<?php

/**
 * Actual CLI processes, including original reconstruction, verified
 * migration, reviewed index setup and one-shot recovery. Deliberate
 * abrupt interruption is restricted to this new socket-only database.
 */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected isolated FR/EN recovery CLI fixture' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
define( 'WD_TEST_GRAPH_RESTRICTED_IDENTITY', true );
define( 'WD_TEST_GRAPH_PANEL_SKIN', true );
require __DIR__ . '/mediawikiEnvironment.php';
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard as Capture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;

checkIsolatedSocket( $testSocket );
check( preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $testDatabase ) === 1,
	'Fresh isolated database' );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$user = User::newSystemUser( 'WD recovery CLI fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$save = static function ( Title $title, string $text ) use ( $services, $user, $commit ): RevisionRecord {
	$page = $services->getWikiPageFactory()->newFromTitle( $title );
	$updater = $page->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable CLI fixture' ), EDIT_SUPPRESS_RC );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	return $revision;
};
$config = AutoParentLink::supportedConfig( $language );
$wrap = static fn ( string $body ): string => '<noinclude>Fixture documentation</noinclude><includeonly>' .
	$body . '</includeonly>';
$save( Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] ),
	$wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' ) );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
$save( Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] ),
	$wrap( '{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' ) );
$model = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $type['template'] ) ), $model );
}
$child = $save( Title::newFromText( 'WD CLI child' ), '{{Argument}}' );
$parent = $save( Title::newFromText( 'WD CLI parent' ),
	'{{Argument|justifications={{Justification|page=WD CLI child}}}}' );
$commit();

$directory = $temporary . '/recovery-cli';
check( mkdir( $directory, 0700 ), 'Private process fixture directory' );
$configPath = $directory . '/config.json';
$statePath = $directory . '/state.json';
$reviewPath = $directory . '/review.json';
$write = static function ( string $path, array $data ): void {
	$bytes = json_encode( $data, JSON_THROW_ON_ERROR ) . "\n";
	check( file_put_contents( $path, $bytes ) === strlen( $bytes ) && chmod( $path, 0600 ), 'Private fixture file' );
};
$fixture = [ 'socket' => $testSocket, 'database' => $testDatabase, 'language' => $language ];
$write( $configPath, $fixture );
$token = bin2hex( random_bytes( 16 ) );
$command = [ PHP_BINARY, dirname( __DIR__ ) . '/maintenance/RunArgumentGraphCampaign.php',
	'--conf=' . __DIR__ . '/argumentGraphQuarantineCliSettings.php',
	'--language=' . $language, '--campaign-id=' . $token ];
$environment = array_merge( getenv(), [ 'WD_GRAPH_QUARANTINE_CLI_CONFIG' => $configPath ] );
$sequence = 0;
$start = static function ( array $args ) use ( $command, $environment, $directory, &$sequence ): array {
	$log = $directory . '/run-' . ++$sequence . '.log';
	$process = proc_open( [ ...$command, ...$args ],
		[ [ 'pipe', 'r' ], [ 'file', $log, 'w' ], [ 'file', $log, 'a' ] ],
		$pipes, MW_INSTALL_PATH, $environment );
	check( is_resource( $process ), 'Actual CLI process' );
	fclose( $pipes[0] );
	return [ $process, $log ];
};
$run = static function ( array $args, string $event, bool $success = true ) use ( $start ): array {
	[ $process, $log ] = $start( $args );
	$deadline = hrtime( true ) + 60_000_000_000;
	do {
		$status = proc_get_status( $process );
		if ( !$status['running'] ) {
			break;
		}
		usleep( 20000 );
	} while ( hrtime( true ) < $deadline );
	if ( $status['running'] ) {
		proc_terminate( $process, 9 );
		proc_close( $process );
		throw new RuntimeException( 'Disposable recovery CLI timed out' );
	}
	$code = $status['exitcode'];
	proc_close( $process );
	$last = null;
	foreach ( file( $log, FILE_IGNORE_NEW_LINES ) as $line ) {
		$row = json_decode( $line, true );
		if ( is_array( $row ) && ( $row['event'] ?? null ) === $event ) {
			$last = $row;
		}
	}
	check( ( $code === 0 ) === $success && $last !== null,
		'Actual CLI ' . $event . ' result: ' . substr( file_get_contents( $log ), -4000 ) );
	return $last;
};
$preflight = $run( [ '--mode=preflight' ], 'preflight' );
check( $preflight['ready'], 'Actual initialized runtime preflight' );
$base = [ '--state=' . $statePath, '--expected-database=' . $preflight['database_sha256'] ];
$complete = $run( [ ...$base, '--mode=run', '--confirm=install-experiment', '--pause-ms=0' ], 'complete' );
same( 'experimental-observations-match', $complete['status'], 'Actual original installation' );
$migrated = $run( [ ...$base, '--mode=migrate', '--confirm=migrate-experiment', '--pause-ms=0' ], 'migrated' );
same( 'experimental-migration-observed', $migrated['status'], 'Actual verified migration' );
$originalState = file_get_contents( $statePath );
$state = json_decode( $originalState, true, 32, JSON_THROW_ON_ERROR );
check( $state['scan_complete'] && $state['migration'] === 'verified-refresh-v1', 'Actual completed cursor' );

// Test-only review of the installation just produced by the CLI. This
// is never an auto-approval of a production runtime or descriptor.
$review = [
	'language' => $language, 'campaign_id' => $token,
	'database_sha256' => $state['database_sha256'], 'capture_sha256' => $state['capture_sha256'],
	'producer_runtime_sha256' => $state['runtime_sha256'], 'maintenance_runtime_sha256' => $state['runtime_sha256'],
	'review_sha256' => str_repeat( 'f', 64 ), 'web_deployment_sha256' => str_repeat( 'a', 64 ),
	'reader_review_sha256' => str_repeat( '9', 64 ), 'schema_sha256' => $state['schema_sha256'],
];
$configure = static function ( array $review ) use ( $fixture, $write, $configPath, $reviewPath, $language ): string {
	$contract = GraphReadReview::readerContract( $review, $language );
	check( is_string( $contract ), 'Valid isolated reader descriptor' );
	$write( $reviewPath, $review );
	$write( $configPath, $fixture + [ 'review' => $review, 'contract' => $contract ] );
	return $contract;
};
$configure( $review );
$reviewedRuntime = $run( [ '--mode=preflight', '--observe-review-installation' ], 'preflight' );
$review['maintenance_runtime_sha256'] = $reviewedRuntime['runtime_sha256'];
$contract = $configure( $review );
$confirmed = $run( [ '--mode=preflight', '--observe-review-installation' ], 'preflight' );
same( $review['maintenance_runtime_sha256'], $confirmed['runtime_sha256'], 'Stable actual reviewed CLI runtime' );
$reviewed = [ ...$base, '--reviewed-maintenance-file=' . $reviewPath ];
$maintain = [ ...$reviewed, '--mode=maintain-reviewed', '--reviewed-checkpoint-seconds=300' ];
$initial = $run( [ ...$maintain, '--confirm=maintain-reviewed-graph' ], 'maintained' );
same( 'checkpoint-written', $initial['reviewed_maintenance_checkpoint']['status'], 'Actual reviewed checkpoint' );
$observe = static function ( string $action ) use ( $reviewed, $run ): array {
	return $run( [ ...$reviewed, '--mode=dependency-observation', '--dependency-observation-action=' . $action,
		'--confirm=dependency-observation-' . $action ], 'dependency-observation' );
};
$observe( 'install' );
$observe( 'start' );
for ( $i = 0; $i < 10; $i++ ) {
	$observed = $observe( 'step' );
	if ( $observed['generation_matches_observed'] ) {
		break;
	}
}
check( $observed['generation_matches_observed'], 'Actual CLI index generation' );
$observe( 'seal-install' );
same( 'sealed', $observe( 'seal-audit' )['detail']['status'], 'Actual CLI index seal' );
same( 'installed', $observe( 'scope-install' )['detail']['status'], 'Actual CLI scope storage' );
$recovery = [ ...$maintain, '--maintain-dependency-observation', '--recover-quarantine',
	'--confirm=recover-reviewed-graph-quarantine' ];
$noMarker = $run( [ ...$recovery, '--quarantine-inventory-limit=100' ], 'maintained', false );
same( 'quarantine-absent', $noMarker['reason'], 'Actual CLI refuses absent quarantine' );
$commit();
check( Journal::matchesFence( $db, $contract, time() ), 'Absent marker does not revoke current fence' );
$commit();
$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
$tokens = Journal::pending( $db );
$epoch = Journal::epoch( $db );
$commit();
$truncated = $run( [ ...$recovery, '--quarantine-inventory-limit=1' ], 'maintained', false );
same( 'incomplete-scan', $truncated['reason'], 'Actual CLI refuses truncated inventory' );
same( $tokens, Journal::pending( $db ), 'Refused CLI preserves marker' );
same( $epoch, Journal::epoch( $db ), 'Refused CLI preserves epoch' );
$commit();

// Two extra rows are derived from real dependency rows. The normal
// graph audit agrees; only the final index delta needs to write.
foreach ( [ $child->getPageId(), $parent->getPageId() ] as $id ) {
	$row = (array)$db->newSelectQueryBuilder()->select( '*' )->from( ArgumentGraphDependencyIndex::TABLE )
		->where( [ 'wdi_source' => $id ] )->orderBy( [ 'wdi_namespace', 'wdi_title', 'wdi_page', 'wdi_reason' ] )
		->limit( 1 )->caller( __METHOD__ )->fetchRow();
	check( $row !== [], 'Actual dependency row exists' );
	$row['wdi_title'] = 'WD_CLI_extra_' . $id;
	$db->insert( ArgumentGraphDependencyIndex::TABLE, $row, __METHOD__ );
}
$commit();
$delta = $db->doAtomicSection( __METHOD__, static fn () =>
	ArgumentGraphDependencyIndex::auditForRecovery( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
same( 2, $delta['extra'], 'Exactly two extra index rows' );
same( 0, $delta['missing'], 'No missing dependency' );
$second = $delta['recovery']['delete'][1];
$monitor = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$blocker = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$snapshot = static function () use ( $monitor ): string {
	$hash = hash_init( 'sha256' );
	foreach ( [
		Journal::TABLE => 'wagc_namespace,wagc_title,wagc_page',
		GraphStore::PAGES => 'wagp_page', GraphStore::EDGES => 'wage_parent,wage_type,wage_position',
		ArgumentGraphDependencyIndex::TABLE => 'wdi_source,wdi_namespace,wdi_title,wdi_page,wdi_reason',
		ArgumentGraphDependencyIndex::GENERATION => 'wdg_id',
		ArgumentGraphDependencyIndex::BUILD => 'wdb_id', Capture::TABLE => 'wds_id',
	] as $table => $order ) {
		hash_update( $hash, $table . "\0" );
		$rows = $monitor->query( "SELECT * FROM $table ORDER BY $order" );
		while ( $row = $rows->fetch_assoc() ) {
			hash_update( $hash, serialize( $row ) );
		}
		$rows->free();
	}
	return hash_final( $hash );
};
$before = $snapshot();
$table = ArgumentGraphDependencyIndex::TABLE;
$lock = 'wd-graph-' . substr( hash( 'sha256', $testDatabase ), 0, 48 );
$process = null;
$thread = null;
try {
	$blocker->begin_transaction();
	$stmt = $blocker->prepare( "SELECT wdi_source FROM $table WHERE wdi_source=? AND wdi_namespace=?
		AND wdi_title=? AND wdi_page=? AND wdi_reason=? FOR UPDATE" );
	$stmt->execute( [ $second['source'], $second['namespace'], $second['title'], $second['page'], $second['reason'] ] );
	$stmt->store_result();
	same( 1, $stmt->num_rows, 'Lock only the second extra dependency' );
	$stmt->close();

	[ $process, $log ] = $start( [ ...$recovery, '--quarantine-inventory-limit=100' ] );
	$deadline = hrtime( true ) + 20_000_000_000;
	$partial = false;
	do {
		if ( !proc_get_status( $process )['running'] ) {
			break;
		}
		$owner = $monitor->query( "SELECT IS_USED_LOCK('$lock')" )->fetch_row()[0];
		if ( $owner !== null ) {
			$thread = (int)$owner;
			$observed = $monitor->query( "SELECT t.trx_state,t.trx_rows_modified,t.trx_query,p.DB,p.USER
				FROM information_schema.INNODB_TRX t JOIN information_schema.PROCESSLIST p
				ON p.ID=t.trx_mysql_thread_id WHERE p.ID=$thread" )->fetch_assoc();
			if ( $observed && $observed['DB'] === $testDatabase &&
				$observed['USER'] === WD_TEST_GRAPH_IDENTITY_USER && $observed['trx_state'] === 'LOCK WAIT' &&
				(int)$observed['trx_rows_modified'] >= 1 &&
				str_contains( (string)$observed['trx_query'], 'DELETE' ) &&
				str_contains( (string)$observed['trx_query'], $table ) ) {
				$partial = true;
				break;
			}
		}
		usleep( 10000 );
	} while ( hrtime( true ) < $deadline );
	check( $partial, 'Actual CLI is blocked on second deletion after uncommitted writes: ' .
		substr( file_get_contents( $log ), -4000 ) );
	check( proc_terminate( $process, 9 ), 'Abrupt termination of the disposable child process' );
	proc_close( $process );
	$process = null;
	// A server can keep executing a blocked statement after its client
	// dies. Terminate ONLY the verified disposable campaign connection
	// while the independent blocker still holds the second row.
	$owner = $monitor->query( "SELECT IS_USED_LOCK('$lock')" )->fetch_row()[0];
	if ( $owner !== null ) {
		same( $thread, (int)$owner, 'Exact observed campaign thread' );
		try {
			$monitor->query( "KILL CONNECTION $thread" );
		} catch ( mysqli_sql_exception $error ) {
			if ( $error->getCode() !== 1094 ) {
				throw $error;
			}
		}
	}
	$deadline = hrtime( true ) + 5_000_000_000;
	do {
		$owner = $monitor->query( "SELECT IS_USED_LOCK('$lock')" )->fetch_row()[0];
		if ( $owner === null ) {
			break;
		}
		usleep( 20000 );
	} while ( hrtime( true ) < $deadline );
	same( null, $owner, 'Killed campaign database lock released' );
} finally {
	if ( is_resource( $process ) ) {
		proc_terminate( $process, 9 );
		proc_close( $process );
	}
	$blocker->rollback();
	$blocker->close();
}
same( $before, $snapshot(), 'Abrupt loss rolls back every graph/index/journal/control/seal byte' );
same( $originalState, file_get_contents( $statePath ), 'No cursor rewrite during interrupted recovery' );
$recovered = $run( [ ...$recovery, '--quarantine-inventory-limit=100' ], 'maintained' );
same( 'processed', $recovered['status'], 'Actual fresh CLI resumes after interruption' );
same( 'quarantine-recovered', $recovered['reviewed_maintenance_checkpoint']['status'], 'Actual atomic publication' );
same( 2, $recovered['quarantine_publication']['index_recovery']['deleted'], 'Exact delta, no index rebuild' );
same( count( $tokens ), $recovered['acknowledged'], 'Exact global marker acknowledged once' );
same( [], Journal::pending( $db ), 'Clean journal' );
same( $epoch + count( $tokens ), Journal::epoch( $db ), 'No extra repair epoch on retry' );
check( Journal::matchesFence( $db, $contract, time() ), 'Actual reader fence restored' );
$commit();
same( $originalState, file_get_contents( $statePath ), 'Original migration provenance retained' );
$monitor->close();
check( $observe( 'status' )['seal']['planner_current'], 'Actual CLI verifies recovered index' );
echo "WD_GRAPH_QUARANTINE_REAL_CLI_CRASH=PASS $language mysql\n";
