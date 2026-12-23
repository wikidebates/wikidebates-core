<?php

/**
 * Measure ONLY the exceptional journal/state locking boundary on a
 * disposable MariaDB database. Synthetic staged states, no actual wiki
 * pages, source parsing, dependency index audit or checkpoint authority.
 * Cardinalities approximate small and large wiki inventories; payload
 * sizes are chosen fixtures, not a measured distribution of production.
 */
if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected isolated MariaDB boundary benchmark' );
}
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

checkIsolatedSocket( $testSocket );
check( preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $testDatabase ) === 1,
	'Fresh isolated database' );
$db = GraphStore::database();
same( 'mysql', $db->getType(), 'Actual MariaDB adapter' );
$services = MediaWikiServices::getInstance();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
foreach ( [ 'page', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . "/sql/mysql/argument-graph-$table.sql" );
}
Journal::initialize( $db );
$commit();
$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
$epoch = Journal::epoch( $db );
$entries = Journal::pending( $db );
$commit();
same( -2, $entries[0]['namespace'] ?? null, 'Actual journal quarantine' );
$until = time() + 3600;
$state = static function ( int $id ) use ( $until ): array {
	$deps = [];
	// Deterministic varied payloads of roughly 0.5-2 KiB. These
	// dependency bytes are synthetic and never reach a reader.
	for ( $i = 0; $i < 3 + $id % 8; $i++ ) {
		$deps[] = [
			'namespace' => NS_TEMPLATE, 'title' => 'WD_Benchmark_Model_' . $i,
			'page' => $i + 1, 'revision' => $i + 101, 'fingerprint' => str_repeat( 'a', 64 ),
		];
	}
	return [
		'wagp_page' => $id, 'wagp_revision' => $id + 100000,
		'wagp_title' => 'WD_boundary_fixture_' . $id, 'wagp_touched' => '20010101000000',
		'wagp_fingerprint' => hash( 'sha256', (string)$id ), 'wagp_kind' => 0,
		'wagp_language' => 'en', 'wagp_status' => 'no-native-call',
		'wagp_format' => 'fixture-only', 'wagp_valid_until' => $until,
		'wagp_dependencies' => json_encode( $deps, JSON_THROW_ON_ERROR ),
		'wagp_edges_hash' => hash( 'sha256', '[]' ),
	];
};
$scan = static function ( int $limit ) use ( $db, $commit, $epoch, $entries ): array {
	$started = hrtime( true );
	$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	try {
		same( 'quarantine-locked', Journal::lockQuarantineEpoch( $db, $epoch, $entries ),
			'Real final journal boundary' );
		$scanStart = hrtime( true );
		$digest = GraphStoredAudit::lockedQuarantineStateDigest( $db, $limit );
		$scanMs = ( hrtime( true ) - $scanStart ) / 1e6;
	} finally {
		$db->cancelAtomic( __METHOD__ );
		$commit();
	}
	return [ 'digest' => $digest, 'state_ms' => round( $scanMs, 3 ),
		'boundary_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ) ];
};
$results = [];
$previous = 0;
foreach ( [ 1000, 8000, 25000 ] as $count ) {
	$rows = [];
	for ( $id = $previous + 1; $id <= $count; $id++ ) {
		// Noncontiguous keys exercise the keyset gaps too.
		$rows[] = $state( 2 * $id );
		if ( count( $rows ) === 250 || $id === $count ) {
			$db->insert( GraphStore::PAGES, $rows, __METHOD__ );
			$commit();
			$rows = [];
		}
	}
	$previous = $count;
	$bytes = (int)$db->newSelectQueryBuilder()->select( 'SUM(OCTET_LENGTH(wagp_dependencies))' )
		->from( GraphStore::PAGES )->caller( __METHOD__ )->fetchField();
	$commit();
	$warmup = $scan( $count );
	check( is_string( $warmup['digest'] ), 'Complete initial state digest' );
	$trials = [];
	for ( $i = 0; $i < 5; $i++ ) {
		$trial = $scan( $count );
		same( $warmup['digest'], $trial['digest'], 'Stable exact state digest' );
		unset( $trial['digest'] );
		$trials[] = $trial;
	}
	same( null, $scan( $count - 1 )['digest'], 'Budget refuses a truncated inventory' );
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => $until + 1 ],
		[ 'wagp_page' => 2 * $count ], __METHOD__ );
	$commit();
	check( $warmup['digest'] !== $scan( $count )['digest'], 'Late last-row change detected' );
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => $until ],
		[ 'wagp_page' => 2 * $count ], __METHOD__ );
	$commit();
	same( $warmup['digest'], $scan( $count )['digest'], 'Restored bytes agree' );
	$times = array_column( $trials, 'state_ms' );
	sort( $times, SORT_NUMERIC );
	$bounds = array_column( $trials, 'boundary_ms' );
	sort( $bounds, SORT_NUMERIC );
	$results[] = [
		'states' => $count, 'dependency_bytes' => $bytes,
		'trials' => $trials, 'state_median_ms' => $times[2], 'state_max_ms' => $times[4],
		'boundary_median_ms' => $bounds[2], 'boundary_max_ms' => $bounds[4],
	];
}

// Actual concurrent UPDATE and tail INSERT, not simulated lock assertions.
// Deliberate 100 ms hold is a separate contention test, not a timing sample.
$conn = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$conn->query( 'SET SESSION innodb_lock_wait_timeout=5' );
$table = GraphStore::PAGES;
$last = 2 * $previous;
$writers = [
	'last-update' => "UPDATE $table SET wagp_valid_until=wagp_valid_until+1 WHERE wagp_page=$last",
	'tail-insert' => "INSERT INTO $table SELECT wagp_page+1,wagp_revision,wagp_title,
		wagp_touched,wagp_fingerprint,wagp_kind,wagp_language,wagp_status,wagp_format,
		wagp_valid_until,wagp_dependencies,wagp_edges_hash FROM $table WHERE wagp_page=$last",
];
try {
	foreach ( $writers as $kind => $sql ) {
		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			same( 'quarantine-locked', Journal::lockQuarantineEpoch( $db, $epoch, $entries ), 'Lock journal' );
			check( is_string( GraphStoredAudit::lockedQuarantineStateDigest( $db, $previous ) ), 'Lock full state inventory' );
			check( $conn->begin_transaction(), 'Begin independent writer' );
			check( $conn->query( $sql, MYSQLI_ASYNC ) === true, 'Launch actual state mutation' );
			$read = [ $conn ];
			$error = $reject = [];
			$ready = mysqli_poll( $read, $error, $reject, 0, 100000 );
		} finally {
			$db->cancelAtomic( __METHOD__ );
			$commit();
		}
		try {
			if ( $ready === 0 ) {
				$read = [ $conn ];
				$error = $reject = [];
				same( 1, mysqli_poll( $read, $error, $reject, 6, 0 ), 'Writer resumes after release' );
			}
			check( $conn->reap_async_query() === true, 'Actual writer completes' );
			same( 1, $conn->affected_rows, 'Actual writer affects one row' );
			same( 0, $ready, "State lock prevents $kind during final boundary" );
		} finally {
			$conn->rollback();
		}
	}
} finally {
	$conn->close();
}
same( $entries, Journal::pending( $db ), 'No token acknowledged by benchmark' );
same( $epoch, Journal::epoch( $db ), 'No publication epoch advance' );
$commit();
echo 'WD_GRAPH_QUARANTINE_STATE_BENCHMARK ' . json_encode( [
	'profiles' => $results, 'contended_writes_blocked' => array_keys( $writers ),
	'peak_rss_kib' => getrusage()['ru_maxrss'], 'synthetic_states' => true,
	'full_recovery_measured' => false, 'publication_authorized' => false,
], JSON_THROW_ON_ERROR ) . "\n";
echo "WD_GRAPH_QUARANTINE_STATE_BENCHMARK=PASS mysql\n";
