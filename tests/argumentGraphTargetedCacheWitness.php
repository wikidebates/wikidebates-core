<?php

/**
 * TEST ONLY: can a closed reverse-relation witness survive an unrelated
 * certified generation change? No production cache admission or schema change.
 * Uses synthetic staged rows on an explicitly disposable MediaWiki/MariaDB.
 */
if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Disposable MariaDB required' );
}
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\MediaWikiServices;

$db = GraphStore::database();
same( 'mysql', $db->getType(), 'MariaDB adapter' );
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/mysql/argument-graph-' . $table . '.sql' );
}
Journal::initialize( $db );
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$node = static function ( int $id, int $kind = RelationRows::ARGUMENT ) use ( $db ): void {
	$db->insert( GraphStore::PAGES, [
		'wagp_page' => $id,
		'wagp_revision' => $id,
		'wagp_title' => 'Fixture_' . $id,
		'wagp_touched' => '20260101000000',
		'wagp_fingerprint' => str_repeat( 'a', 64 ),
		'wagp_kind' => $kind,
		'wagp_language' => 'fr',
		'wagp_status' => 'candidate',
		'wagp_format' => ArgumentMapProjection::DATA_KEY,
		'wagp_valid_until' => time() + 1800,
		'wagp_dependencies' => '[]',
		'wagp_edges_hash' => str_repeat( 'b', 64 ),
	], __METHOD__ );
};
$edge = static function ( int $parent, int $child, int $role ) use ( $db ): void {
	$db->insert( GraphStore::EDGES, [
		'wage_parent' => $parent,
		'wage_type' => $role,
		'wage_position' => 1,
		'wage_target_raw' => 'Fixture_' . $child,
		'wage_target_title' => 'Fixture_' . $child,
		'wage_target_page' => $child,
		'wage_target_revision' => $child,
		'wage_child' => $child,
		'wage_resolution' => 'argument',
		'wage_trace' => null,
	], __METHOD__ );
};
foreach ( [ 1, 2, 3, 4, 1000 ] as $id ) {
	$node( $id, RelationRows::DEBATE );
}
foreach ( [ 10, 11, 20, 21, 30 ] as $id ) {
	$node( $id );
}
$edge( 1, 10, 1 );
$edge( 10, 11, 3 );
$edge( 2, 20, 1 );
$edge( 20, 21, 3 );
foreach ( range( 1001, 1127 ) as $id ) {
	$node( $id );
	$edge( $id - 1, $id, $id === 1001 ? 1 : 3 );
}
$commit();
$contract = hash( 'sha256', 'fixture only closed reverse witness' );
$publish = static function () use ( $db, $commit, $contract ): int {
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, time() + 600, time() ),
		'Fixture-only clean generation' );
	$commit();
	return $epoch;
};
$epoch = $publish();
$mutate = static function ( callable $write ) use ( $db, $commit ): void {
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $write ): void {
		$epoch = Journal::epoch( $db, true );
		$write();
		Journal::advance( $db, $epoch );
	} );
	$commit();
};
$walk = static fn ( int $id, int $generation ): array =>
	GraphTraversal::walk( $db, $id, 'up', 10000, $contract, time(), false, $generation );
$ids = static function ( int $id, int $generation ) use ( $walk ): array {
	$result = $walk( $id, $generation );
	same( 'candidate', $result['status'], 'Complete reverse walk' );
	return array_keys( $result['nodes'] );
};

/**
 * The experiment compares only a previously complete reverse closure.
 * The current SQL index can retrieve every incoming resolved edge, even
 * an edge from a parent not in the old witness. LEFT JOIN preserves zero
 * incoming edges. All core-page identities, permissions, render contracts
 * and final live fence checks would STILL be required in real admission.
 * This is not a cache witness format or a production verifier.
 */
$observe = static function ( array $ids, int $generation, int $limit = 10000 ) use ( $db, $contract ): ?string {
	if ( $ids === [] || count( $ids ) > 2000 || $limit < 1 || $limit > 10000 ) {
		return null;
	}
	$expected = [];
	foreach ( $ids as $id ) {
		if ( !is_int( $id ) || $id < 1 || $id > 4294967295 || isset( $expected[$id] ) ) {
			return null;
		}
		$expected[$id] = true;
	}
	$list = implode( ',', $ids );
	$pages = $db->tableName( GraphStore::PAGES );
	$edges = $db->tableName( GraphStore::EDGES );
	$predicate = Journal::fencePredicate( $db, $contract, time(), $generation );
	$format = $db->addQuotes( ArgumentMapProjection::DATA_KEY );
	$now = time();
	$sql = "SELECT p.wagp_page, p.wagp_revision, p.wagp_title, p.wagp_touched,
			p.wagp_kind, p.wagp_fingerprint, e.wage_parent, e.wage_type, e.wage_resolution
		FROM $pages AS p
		LEFT JOIN $edges AS e FORCE INDEX (wage_child_parent) ON e.wage_child=p.wagp_page
		WHERE p.wagp_page IN ($list) AND p.wagp_status='candidate'
			AND p.wagp_language='fr' AND p.wagp_format=$format
			AND p.wagp_valid_until>$now AND ($predicate)
		ORDER BY p.wagp_page, e.wage_parent, e.wage_type, e.wage_position
		LIMIT " . ( $limit + 1 );
	$hash = hash_init( 'sha256' );
	$seen = [];
	$count = 0;
	foreach ( $db->query( $sql, __METHOD__ ) as $row ) {
		$id = (int)$row->wagp_page;
		$parent = $row->wage_parent === null ? null : (int)$row->wage_parent;
		if ( ++$count > $limit || !isset( $expected[$id] ) ||
			( $parent !== null && !isset( $expected[$parent] ) ) ) {
			return null;
		}
		$seen[$id] = true;
		// Exclude renewed expiry and generation; retain exact local content
		// identity and incoming role/resolution multiplicity.
		hash_update( $hash, serialize( [
			$id, (int)$row->wagp_revision, $row->wagp_title, $row->wagp_touched,
			(int)$row->wagp_kind, $row->wagp_fingerprint, $parent,
			$row->wage_type === null ? null : (int)$row->wage_type,
			$row->wage_resolution,
		] ) );
	}
	if ( count( $seen ) !== count( $expected ) ) {
		return null;
	}
	return hash_final( $hash );
};

$a = $ids( 11, $epoch );
$b = $ids( 21, $epoch );
$empty = $ids( 30, $epoch );
$baseline = $observe( $a, $epoch );
$baselineB = $observe( $b, $epoch );
$baselineEmpty = $observe( $empty, $epoch );
check( is_string( $baseline ) && is_string( $baselineB ) && is_string( $baselineEmpty ), 'Initial closure digests' );
same( $baseline, $observe( array_reverse( $a ), $epoch ), 'Canonical ordering independent of input order' );
same( null, $observe( $a, $epoch, 1 ), 'Row budget cannot return partial proof' );
same( null, $observe( [ ...$a, 999999 ], $epoch ), 'Missing node rejects whole witness' );
$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => time() + 2400 ], [ 'wagp_page' => $a ], __METHOD__ );
$commit();
same( $baseline, $observe( $a, $epoch ), 'Identical projection expiry renewal preserves digest' );

$old = $epoch;
$mutate( static fn () => $edge( 4, 20, 2 ) );
same( null, $observe( $a, $old ), 'Dirty or uncertified generation cannot validate' );
$epoch = $publish();
same( null, $observe( $a, $old ), 'Old fence cannot authorize a new generation' );
same( $baseline, $observe( $a, $epoch ), 'Independent debate mutation does not alter A' );
same( null, $observe( $b, $epoch ), 'New parent outside old closure detected on B' );
same( $baselineEmpty, $observe( $empty, $epoch ), 'Independent mutation preserves isolated witness' );

$mutate( static fn () => $edge( 3, 11, 2 ) );
$epoch = $publish();
same( null, $observe( $a, $epoch ), 'New direct parent detected without old parent revision change' );
check( in_array( 3, $ids( 11, $epoch ), true ), 'Full walk independently finds new parent' );
$mutate( static fn () => $db->delete( GraphStore::EDGES, [ 'wage_parent' => 3 ], __METHOD__ ) );
$epoch = $publish();
same( $baseline, $observe( $a, $epoch ), 'Restoring original topology restores the digest' );
$mutate( static fn () => $db->update( GraphStore::EDGES, [ 'wage_type' => 2 ],
	[ 'wage_parent' => 1 ], __METHOD__ ) );
$epoch = $publish();
check( $baseline !== $observe( $a, $epoch ), 'Role change with the same vertex set invalidates' );
$mutate( static fn () => $db->update( GraphStore::EDGES, [ 'wage_type' => 1 ],
	[ 'wage_parent' => 1 ], __METHOD__ ) );
$epoch = $publish();
same( $baseline, $observe( $a, $epoch ), 'Role restored' );
$mutate( static fn () => $edge( 3, 30, 1 ) );
$epoch = $publish();
same( null, $observe( $empty, $epoch ), 'Previously absent parent of isolated argument detected' );
$mutate( static fn () => $db->update( GraphStore::PAGES, [ 'wagp_title' => 'Renamed_fixture' ],
	[ 'wagp_page' => 10 ], __METHOD__ ) );
$epoch = $publish();
check( $baseline !== $observe( $a, $epoch ), 'Title change detected even with unchanged adjacency' );
$mutate( static fn () => $db->update( GraphStore::PAGES, [ 'wagp_revision' => 99999 ],
	[ 'wagp_page' => 11 ], __METHOD__ ) );
$epoch = $publish();
check( $baseline !== $observe( $a, $epoch ), 'Projection revision change detected' );

$results = [];
foreach ( [ 11, 1015, 1127 ] as $id ) {
	$known = $ids( $id, $epoch );
	$durations = [ 'indexed_digest' => [], 'reverse_walk' => [] ];
	for ( $i = 0; $i < 40; $i++ ) {
		foreach ( $i % 2 === 0 ? [ 'indexed_digest', 'reverse_walk' ] :
			[ 'reverse_walk', 'indexed_digest' ] as $mode ) {
			$start = hrtime( true );
			$result = $mode === 'indexed_digest' ? $observe( $known, $epoch ) : $walk( $id, $epoch );
			$durations[$mode][] = ( hrtime( true ) - $start ) / 1000000;
			check( $mode === 'indexed_digest' ? is_string( $result ) :
				$result['status'] === 'candidate', 'Benchmark observation complete' );
		}
	}
	$row = [ 'nodes' => count( $known ), 'samples_per_method' => 40 ];
	foreach ( $durations as $mode => $values ) {
		sort( $values, SORT_NUMERIC );
		$row[$mode] = [ 'p50_ms' => round( ( $values[19] + $values[20] ) / 2, 3 ),
			'p95_ms' => round( $values[37], 3 ) ];
	}
	$results[] = $row;
}
echo json_encode( [
	'type' => 'test-only-targeted-cache-witness',
	'status' => 'pass',
	'production_authority' => false,
	'synthetic_fixture' => true,
	'core_page_permissions_measured' => false,
	'results' => $results,
], JSON_THROW_ON_ERROR ) . "\n";
