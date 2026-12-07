<?php

/**
 * Compare the costs of experimental change capture, not of a deployed index.
 * Only fresh disposable MediaWiki/MariaDB fixtures are accepted.
 * All page contents and titles are synthetic.
 */
$mode = $argv[1] ?? '';
if ( !in_array( $mode, [ 'baseline', 'hooks', 'sql-only', 'hybrid', 'dirty-sql', 'dirty-sql-full' ], true ) ) {
	throw new InvalidArgumentException( 'Expected baseline, hooks, sql-only, hybrid, dirty-sql or dirty-sql-full' );
}
if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Benchmark requires an explicitly disposable MariaDB socket' );
}
require __DIR__ . '/mediawikiEnvironment.php';
require_once __DIR__ . '/argumentGraphCentralJournal.php';
require_once __DIR__ . '/argumentGraphCentralCapture.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCentralJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMutationCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;

checkIsolatedSocket( $testSocket );
check( preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $testDatabase ) === 1, 'Disposable database name' );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
same( 'mysql', $db->getType(), 'MariaDB adapter required' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/mysql/argument-graph-change.sql' );
Journal::initialize( $db );
$commit = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$flush();
$user = User::newSystemUser( 'WD write benchmark fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$flush();

$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): array {
	$start = hrtime( true );
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph write cost fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Fixture revision returned' );
	$primary = ( hrtime( true ) - $start ) / 1e6;
	$flush();
	return [
		'id' => $revision->getPageId(), 'revision' => $revision->getId(),
		'primary_ms' => $primary, 'total_ms' => ( hrtime( true ) - $start ) / 1e6,
	];
};
$stats = static function ( array $samples ): array {
	sort( $samples, SORT_NUMERIC );
	$n = count( $samples );
	return [
		'n' => $n,
		'median_ms' => round( ( $samples[intdiv( $n - 1, 2 )] + $samples[intdiv( $n, 2 )] ) / 2, 4 ),
		'p95_ms' => round( $samples[(int)ceil( $n * .95 ) - 1], 4 ),
		'max_ms' => round( max( $samples ), 4 ),
	];
};

// Identical fixture and warm-up before installing any capture. No production
// data, settings, SMW, parser cache publication, or graph reconciliation.
$editable = [];
for ( $i = 0; $i < 20; $i++ ) {
	$title = Title::newFromText( 'WD benchmark edit ' . $i );
	$result = $save( $title, 'Initial synthetic text ' . $i );
	$editable[] = [ $title, $result['id'] ];
}
$bulkStart = 1000000;
$bulkCount = 1000;
$bulkRevision = 3000000;
$rows = $revisions = [];
for ( $i = 0; $i < $bulkCount; $i++ ) {
	$rows[] = [
		'page_id' => $bulkStart + $i, 'page_namespace' => NS_MAIN,
		'page_title' => 'WD_benchmark_bulk_' . $i, 'page_is_redirect' => 0,
		'page_random' => 0.1, 'page_touched' => '20010101000000',
		'page_latest' => $bulkRevision + $i, 'page_len' => 100, 'page_content_model' => 'wikitext',
	];
	// For SQL mutation timing only. These rows have no slot content and
	// are never passed to a MediaWiki reader, renderer or editor.
	$revisions[] = [
		'rev_id' => $bulkRevision + $i, 'rev_page' => $bulkStart + $i,
		'rev_comment_id' => 0, 'rev_actor' => 0, 'rev_timestamp' => '20010101000000',
	];
}
foreach ( array_chunk( $rows, 100 ) as $chunk ) {
	$db->insert( 'page', $chunk, __METHOD__ );
}
foreach ( array_chunk( $revisions, 100 ) as $chunk ) {
	$db->insert( 'revision', $chunk, __METHOD__ );
}
$flush();
$dirty = in_array( $mode, [ 'dirty-sql', 'dirty-sql-full' ], true );
if ( in_array( $mode, [ 'sql-only', 'hybrid', 'dirty-sql', 'dirty-sql-full' ], true ) ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase, $dirty );
}
if ( $mode === 'dirty-sql-full' ) {
	require __DIR__ . '/argumentGraphSqlQuarantine.php';
	installGraphSqlQuarantine( $testSocket, $testDatabase );
}
if ( $mode === 'hooks' || $mode === 'hybrid' ) {
	$capture = new GraphMutationCapture( $db );
	foreach ( [ 'RevisionFromEditComplete', 'PageMoveCompleting', 'RevisionUndeleted', 'ArticleMergeComplete' ] as $hook ) {
		$services->getHookContainer()->register( $hook, [ $capture, 'on' . $hook ] );
	}
}

$connection = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$connection->autocommit( true );
$state = static function () use ( $connection ): array {
	$generation = $connection->query( "SELECT wagc_generation FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" )->fetch_assoc();
	$count = $connection->query( 'SELECT COUNT(*) AS n FROM wk_argument_graph_change
		WHERE wagc_namespace<>-1' )->fetch_assoc();
	return [ 'generation' => (int)$generation['wagc_generation'], 'pending' => (int)$count['n'] ];
};
$reset = static function () use ( $connection ): void {
	// Benchmark only: simulate an empty queue, not a certified repair.
	$connection->query( 'DELETE FROM wk_argument_graph_change WHERE wagc_namespace<>-1' );
};
$server = $connection->query( 'SELECT VERSION() AS version,
	@@innodb_flush_log_at_trx_commit AS flush_at_commit,
	@@innodb_buffer_pool_size AS buffer_pool_bytes,
	@@tx_isolation AS isolation_level, @@sync_binlog AS sync_binlog' )->fetch_assoc();

$saveCosts = [];
foreach ( [ 'create', 'edit' ] as $operation ) {
	$primary = $total = $advances = [];
	$tokens = [];
	$reset();
	for ( $i = 0; $i < 80; $i++ ) {
		$before = $state();
		if ( $operation === 'create' ) {
			$title = Title::newFromText( 'WD benchmark created ' . $i );
		} else {
			$title = $editable[$i % count( $editable )][0];
		}
		$result = $save( $title, "Synthetic $operation iteration $i with fixed fixture text" );
		$after = $state();
		$delta = $after['generation'] - $before['generation'];
		if ( $dirty ) {
			same( 0, $delta, 'No shared generation write for a save' );
			if ( $mode === 'dirty-sql-full' ) {
				same( 0, (int)$connection->query( 'SELECT COUNT(*) AS n FROM wk_argument_graph_change
					WHERE wagc_namespace=-2' )->fetch_assoc()['n'], 'Ordinary save avoids full quarantine' );
			}
			$id = $result['id'];
			$row = $connection->query( "SELECT HEX(wagc_token) AS token FROM wk_argument_graph_change
				WHERE wagc_namespace=0 AND wagc_page=$id" )->fetch_assoc();
			$token = $row['token'] ?? null;
			check( is_string( $token ) && strlen( $token ) === 32 &&
				$token !== ( $tokens[$id] ?? null ), 'Every actual save gets a new identity token' );
			$tokens[$id] = $token;
		} else {
			check( $mode === 'baseline' ? $delta === 0 : $delta > 0, 'Expected journal behavior for actual save' );
		}
		if ( $i >= 10 ) {
			$primary[] = $result['primary_ms'];
			$total[] = $result['total_ms'];
			$advances[] = $delta;
		}
	}
	$saveCosts[$operation] = [
		'save_call' => $stats( $primary ), 'including_deferred' => $stats( $total ),
		'mean_generation_advances' => array_sum( $advances ) / count( $advances ),
		'pending_after_80' => $state()['pending'],
	];
}

$bulkCosts = [];
$last = $bulkStart + $bulkCount - 1;
$revisionLast = $bulkRevision + $bulkCount - 1;
foreach ( [
	'touched_1000' => "UPDATE page SET page_touched=IF(page_touched='20010101000000','20010102000000','20010101000000')
		WHERE page_id BETWEEN $bulkStart AND $last",
	'links_updated_1000' => "UPDATE page SET page_links_updated=IF(page_links_updated='20010101000000','20010102000000','20010101000000')
		WHERE page_id BETWEEN $bulkStart AND $last",
	'visibility_1000' => "UPDATE revision SET rev_deleted=IF(rev_deleted=0,2,0)
		WHERE rev_id BETWEEN $bulkRevision AND $revisionLast",
] as $operation => $query ) {
	$times = [];
	$advances = [];
	$pending = [];
	for ( $i = 0; $i < 14; $i++ ) {
		$reset();
		$before = $state();
		$start = hrtime( true );
		$connection->begin_transaction();
		$connection->query( $query );
		same( $bulkCount, $connection->affected_rows, 'All bulk fixture rows changed' );
		$connection->commit();
		$elapsed = ( hrtime( true ) - $start ) / 1e6;
		$after = $state();
		$expected = in_array( $mode, [ 'sql-only', 'hybrid', 'dirty-sql', 'dirty-sql-full' ], true ) &&
			$operation !== 'links_updated_1000' ? $bulkCount : 0;
		$expectedAdvance = $dirty ? 0 : $expected;
		same( $expectedAdvance, $after['generation'] - $before['generation'], 'Exact bulk generation advance count' );
		same( $expected, $after['pending'], 'Coalesced bulk identities' );
		if ( $i >= 2 ) {
			$times[] = $elapsed;
			$advances[] = $expectedAdvance;
			$pending[] = $after['pending'];
		}
	}
	$bulkCosts[$operation] = [
		'transaction' => $stats( $times ), 'generation_advances' => $advances[0],
		'pending' => $pending[0],
	];
}

// Contention probe: independent transactions on two DIFFERENT page rows.
// Hold the first transaction open while the second statement executes.
// The shared generation row can serialize writes which otherwise do not
// conflict. The dirty-only trial must not need that lock. This is a
// deliberately held-lock test, not a throughput estimate.
$reset();
$other = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$other->query( 'SET SESSION innodb_lock_wait_timeout=5' );
$connection->query( 'SET SESSION innodb_lock_wait_timeout=5' );
$a = $bulkStart;
$b = $bulkStart + 1;
$connection->begin_transaction();
$connection->query( "UPDATE page SET page_touched='20010103000000' WHERE page_id=$a" );
$other->begin_transaction();
$other->query( "UPDATE page SET page_touched='20010103000000' WHERE page_id=$b", MYSQLI_ASYNC );
$read = [ $other ];
$error = $reject = [];
$readyBeforeCommit = mysqli_poll( $read, $error, $reject, 0, 100000 );
check( $readyBeforeCommit !== false, 'Async polling supported' );
$connection->commit();
if ( $readyBeforeCommit === 0 ) {
	$read = [ $other ];
	$error = $reject = [];
	check( mysqli_poll( $read, $error, $reject, 5, 0 ) === 1, 'Second mutation completes after first commit' );
}
check( $other->reap_async_query() === true, 'Second independent write succeeded' );
if ( $dirty ) {
	check( $readyBeforeCommit > 0, 'Independent identity does not wait on a shared generation row' );
}
$other->commit();
$other->close();
$expected = in_array( $mode, [ 'sql-only', 'hybrid', 'dirty-sql', 'dirty-sql-full' ], true ) ? 2 : 0;
same( $expected, $state()['pending'], 'Both distinct changes retained when capture applies' );
$connection->close();
echo json_encode( [
	'mode' => $mode, 'synthetic' => true, 'server' => $server, 'php' => PHP_VERSION,
	'core_saves' => $saveCosts, 'bulk_sql' => $bulkCosts,
	'contention_probe' => [
		'held_first_transaction_up_to_ms' => 100,
		'second_statement_ready_before_first_commit' => $readyBeforeCommit > 0,
		'expected_distinct_pending' => $expected,
	],
	'limitations' => [ 'no SMW', 'no graph reconciliation', 'no production data',
		'bulk SQL is not a full MediaWiki save', 'no throughput claim from held-lock probe' ],
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n";
