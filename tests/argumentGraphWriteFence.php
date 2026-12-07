<?php

/**
 * Disposable experiment: can the existing dirty journal protect a
 * prospective reachability observation until the originating mutation?
 * NOT a live cycle guard, a certification or a proposed global edit lock.
 */
if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Requires disposable MariaDB' );
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/argumentGraphSqlComplement.php';
require __DIR__ . '/argumentGraphSqlQuarantine.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

$db = GraphStore::database();
same( 'mysql', $db->getType(), 'MariaDB adapter' );
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . "/sql/mysql/argument-graph-$table.sql" );
}
Journal::initialize( $db );
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$commit();
$connect = static function () use ( $testSocket, $testDatabase ): mysqli {
	$c = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$c->autocommit( true );
	return $c;
};
$writer = $connect();
$stale = $connect();
$late = $connect();
$observer = $connect();
$connections = [ $writer, $stale, $late, $observer ];
// MW may disable strict mysqli reporting. Never confuse failed SQL with
// a successful zero-row locking read or a committed mutation.
$query = static function ( mysqli $c, string $sql ): mysqli_result|bool {
	$result = $c->query( $sql );
	if ( $result === false ) {
		throw new RuntimeException( $c->error, $c->errno );
	}
	return $result;
};
$first = static fn ( mysqli $c, string $sql ): ?array => $query( $c, $sql )->fetch_assoc();
$contract = hash( 'sha256', 'fixture only shared write fence' );
$now = time();
$until = $now + 3600;
$state = static fn ( int $id, int $revision ): array => [
	'wagp_page' => $id, 'wagp_revision' => $revision, 'wagp_title' => 'Fixture_' . $id,
	'wagp_touched' => '20010101000000', 'wagp_fingerprint' => str_repeat( 'a', 64 ),
	'wagp_kind' => RelationRows::ARGUMENT, 'wagp_language' => 'en', 'wagp_status' => 'candidate',
	'wagp_format' => ArgumentMapProjection::DATA_KEY, 'wagp_valid_until' => $until,
	'wagp_dependencies' => '[]', 'wagp_edges_hash' => GraphStore::edgeHash( [] ),
];
foreach ( [ 1, 2, 3 ] as $id ) {
	$query( $writer, "INSERT INTO page (page_id,page_namespace,page_title,page_random,page_touched,page_latest,page_len,page_content_model)
		VALUES ($id,0,'Fixture_$id',0.1,'20010101000000',$id,10,'wikitext')" );
	$query( $writer, "INSERT INTO revision (rev_id,rev_page,rev_comment_id,rev_actor,rev_timestamp,rev_deleted)
		VALUES ($id,$id,0,0,'20010101000000',0)" );
	$db->insert( GraphStore::PAGES, $state( $id, $id ), __METHOD__ );
}
$commit();
installGraphSqlComplement( $testSocket, $testDatabase, true );
installGraphSqlQuarantine( $testSocket, $testDatabase );

$pending = static fn ( mysqli $c ): int => (int)$first( $c,
	'SELECT COUNT(*) AS n FROM wk_argument_graph_change WHERE wagc_namespace<>-1'
)['n'];
$latest = static fn ( mysqli $c, int $id ): int => (int)$first( $c,
	"SELECT page_latest FROM page WHERE page_id=$id"
)['page_latest'];
$control = "wagc_namespace=-1 AND wagc_title='' AND wagc_page=0";
$controlColumns = 'wagc_generation,wagc_checkpoint,wagc_contract,wagc_valid_until';
$valid = static fn ( ?array $row ): bool => $row !== null &&
	(int)$row['wagc_generation'] > 0 && (int)$row['wagc_generation'] === (int)$row['wagc_checkpoint'] &&
	$row['wagc_contract'] === $contract && (int)$row['wagc_valid_until'] > $now;
$read = static function ( mysqli $c, int $parent, int $child ) use ( $first, $controlColumns, $control, $valid ): array {
	$row = $first( $c, "SELECT $controlColumns,
		NOT EXISTS (SELECT 1 FROM wk_argument_graph_change WHERE wagc_namespace<>-1) AS clean
		FROM wk_argument_graph_change WHERE $control" );
	// The tiny fixture only has isolated nodes or the direct edge 1->2.
	// Use a direct reverse lookup here to test the transaction protocol,
	// not a second implementation of directed graph traversal.
	$incoming = $first( $c, "SELECT COUNT(*) AS n FROM wk_argument_graph_edge
		WHERE wage_child=$parent AND wage_parent=$child" );
	return [
		'clean' => $valid( $row ) && (int)$row['clean'] === 1,
		'epoch' => (int)$row['wagc_generation'],
		'cycle' => (int)$incoming['n'] > 0,
	];
};
$gate = static fn ( mysqli $c ): bool => $read( $c, 1, 2 )['clean'];

// Test-only candidate protocol. All staged graph writes take the control
// row and advance its epoch; all covered source writes insert a dirty
// key in the same transaction. The old snapshot alone cannot suffice.
// Lock BOTH non-control key ranges, including an empty range: absence
// must exclude a future insertion by a different parent (a phantom).
// This is an expensive conservative trial, not a production API.
$lock = static function ( mysqli $c, array $proof ) use ( $first, $query, $controlColumns, $control, $valid ): string {
	if ( !$proof['clean'] || $proof['cycle'] ) {
		return 'unavailable';
	}
	try {
		$row = $first( $c, "SELECT $controlColumns FROM wk_argument_graph_change
			WHERE $control FOR UPDATE" );
		if ( !$valid( $row ) || (int)$row['wagc_generation'] !== $proof['epoch'] ) {
			return 'changed';
		}
		foreach ( [ 'wagc_namespace < -1', 'wagc_namespace >= 0' ] as $range ) {
			$rows = $query( $c, "SELECT wagc_namespace,wagc_title,wagc_page
				FROM wk_argument_graph_change FORCE INDEX (PRIMARY) WHERE $range FOR UPDATE" );
			if ( $rows->num_rows !== 0 ) {
				return 'dirty';
			}
		}
		return 'locked';
	} catch ( mysqli_sql_exception|RuntimeException $e ) {
		// With innodb_snapshot_isolation ON MariaDB may reject a current
		// locking read from an older snapshot. The caller must roll back;
		// do not continue a transaction after this result.
		if ( (int)$e->getCode() === 1020 ) {
			return 'snapshot-conflict';
		}
		throw $e;
	}
};
$reconcileFixture = static function ( bool $edge ) use ( $db, $commit, $contract, $until, $now ): void {
	// This fixture knows the expected tiny graph independently. A real
	// repair must instead reconstruct and audit the actual wikicode.
	$commit();
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $contract, $until, $now, $edge ): void {
		$epoch = Journal::epoch( $db, true );
		$db->delete( GraphStore::EDGES, [ 'wage_parent' => 1 ], __METHOD__ );
		$rows = [];
		if ( $edge ) {
			$rows[] = [
				'wage_type' => RelationRows::JUSTIFICATION, 'wage_position' => 1,
				'wage_target_raw' => 'Fixture_2', 'wage_target_title' => 'Fixture_2',
				'wage_target_page' => 2, 'wage_target_revision' => 2, 'wage_child' => 2,
				'wage_resolution' => 'argument', 'wage_trace' => null,
			];
			$db->insert( GraphStore::EDGES, [ 'wage_parent' => 1 ] + $rows[0], __METHOD__ );
		}
		$db->update( GraphStore::PAGES, [ 'wagp_edges_hash' => GraphStore::edgeHash( $rows ) ],
			[ 'wagp_page' => 1 ], __METHOD__ );
		Journal::advance( $db, $epoch );
		foreach ( Journal::pending( $db ) as $entry ) {
			check( Journal::acknowledge( $db, $entry ), 'Fixture exact-token acknowledgement' );
		}
		check( Journal::checkpoint( $db, Journal::epoch( $db, true ), $contract, $until, $now ),
			'Fixture-only checkpoint after reconciliation' );
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
};

try {
	foreach ( [ 'OFF', 'ON' ] as $mode ) {
		foreach ( $connections as $c ) {
			$query( $c, 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
			$query( $c, "SET SESSION innodb_snapshot_isolation=$mode" );
			$query( $c, 'SET SESSION innodb_lock_wait_timeout=5' );
			$settings = $first( $c, 'SELECT @@transaction_isolation AS isolation_mode, @@innodb_snapshot_isolation AS snapshot_mode' );
			same( 'REPEATABLE-READ', $settings['isolation_mode'], 'Actual repeatable-read setting' );
			same( $mode === 'ON' ? 1 : 0, (int)$settings['snapshot_mode'], 'Actual snapshot-isolation setting' );
		}
		$query( $writer, 'UPDATE page SET page_latest=page_id WHERE page_id=1' );
		$reconcileFixture( false );
		check( $gate( $observer ), 'Clean experimental graph before write-fence trial' );

		// Probe an unrelated new dirty identity and the exceptional global
		// marker. Both must wait while the empty journal ranges are held.
		// Release the proof transaction before reaping; then roll back the
		// competing operation, leaving exactly the original committed state.
		$blocked = [];
		foreach ( [
			'ordinary' => "UPDATE page SET page_touched='20010102000000' WHERE page_id=3",
			'global' => "INSERT INTO page_restrictions (pr_page,pr_type,pr_level,pr_cascade,pr_expiry)
				VALUES (3,'edit','sysop',0,'infinity')",
		] as $kind => $sql ) {
			check( $writer->begin_transaction(), 'Start proof holder' );
			same( 'locked', $lock( $writer, $read( $writer, 1, 2 ) ), 'Lock clean checkpoint and empty ranges' );
			check( $stale->begin_transaction(), 'Start unrelated mutation' );
			check( $stale->query( $sql, MYSQLI_ASYNC ) === true, 'Launch asynchronous mutation' );
			$r = [ $stale ];
			$e = $x = [];
			$ready = mysqli_poll( $r, $e, $x, 0, 300000 );
			check( $writer->rollback(), 'Release proof holder' );
			if ( $ready === 0 ) {
				$r = [ $stale ];
				$e = $x = [];
				same( 1, mysqli_poll( $r, $e, $x, 6, 0 ), 'Mutation completes after proof release' );
			}
			check( $stale->reap_async_query() === true, 'Competing mutation actually executes' );
			same( 1, $pending( $stale ), 'Competing mutation creates one local or global token' );
			check( $stale->rollback(), 'Competing mutation rolled back' );
			same( 0, $ready, "New $kind journal key must wait for the range lock" );
			check( $gate( $observer ), 'Rollback leaves clean committed graph' );
			$blocked[$kind] = true;
		}

		// Reciprocal proposals from different existing pages. No incoming
		// row exists in either reverse set, so locking only observed nodes
		// cannot establish the absence of a later incoming edge.
		check( $writer->begin_transaction(), 'Start first proposal' );
		check( $stale->begin_transaction(), 'Start second proposal' );
		check( $late->begin_transaction(), 'Start third old snapshot' );
		$p = $read( $writer, 1, 2 );
		$q = $read( $stale, 2, 1 );
		$old = $read( $late, 2, 1 );
		check( $p['clean'] && !$p['cycle'] && $q['clean'] && !$q['cycle'] && $old === $q,
			'Both reciprocal proposals appear cycle-free in the original snapshot' );
		same( 'locked', $lock( $writer, $p ), 'First proposal holds the trial write fence' );
		$revision = $mode === 'OFF' ? 101 : 102;
		$query( $writer, "INSERT INTO revision (rev_id,rev_page,rev_comment_id,rev_actor,rev_timestamp,rev_deleted)
			VALUES ($revision,1,0,0,'20010102000000',0)" );
		$query( $writer, "UPDATE page SET page_latest=$revision WHERE page_id=1" );
		same( 1, $writer->affected_rows, 'First mutation changes current revision pointer' );
		check( !$gate( $writer ) && $gate( $observer ), 'Own token visible before commit; observer sees old graph' );
		check( $writer->commit(), 'Commit first mutation' );
		same( $revision, $latest( $observer, 1 ), 'Actual current revision published' );
		check( !$gate( $observer ), 'Committed mutation vetoes stale staged graph' );
		same( $q, $read( $stale, 2, 1 ), 'NEGATIVE CONTROL: old snapshot still says clean/no incoming edge' );
		$dirtyResult = $lock( $stale, $q );
		check( in_array( $dirtyResult, [ 'dirty', 'snapshot-conflict' ], true ),
			'Final locking observation must reject stale clean proof while journal is dirty' );
		check( $stale->rollback(), 'Rejected second proposal rolls back' );
		same( 2, $latest( $observer, 2 ), 'Second current revision unchanged' );

		$reconcileFixture( true );
		check( $gate( $observer ), 'Synthetic repair drains queue and publishes newer epoch' );
		same( $old, $read( $late, 2, 1 ), 'NEGATIVE CONTROL: old proof can outlive a complete repair' );
		$epochResult = $lock( $late, $old );
		check( in_array( $epochResult, [ 'changed', 'snapshot-conflict' ], true ),
			'Old epoch must not authorize write even after journal becomes clean' );
		check( $late->rollback(), 'Reject old epoch and discard transaction' );
		check( $read( $observer, 2, 1 )['cycle'], 'Fresh reverse lookup detects reciprocal cycle after repair' );
		$walk = GraphTraversal::walk( $db, 2, 'up', 100000, $contract, $now );
		same( 'candidate', $walk['status'], 'Existing shared traversal reads repaired synthetic graph' );
		same( [ 1, 2 ], array_keys( $walk['nodes'] ), 'Existing traversal includes new incoming ancestor' );
		$commit();
		echo json_encode( [
			'experiment' => 'shared-write-fence-trial', 'snapshot_isolation' => $mode,
			'ordinary_and_global_insertions_blocked' => $blocked,
			'stale_dirty_result' => $dirtyResult, 'stale_repaired_result' => $epochResult,
			'fresh_reciprocal_path' => true, 'coverage_certified' => false,
		], JSON_THROW_ON_ERROR ) . "\n";
	}
} finally {
	foreach ( $connections as $c ) {
		$c->close();
	}
}
echo "OK: experimental write fence, incoming-edge phantom, empty dirty ranges, stale proof after repair and rollback\n";
