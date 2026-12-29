<?php

/**
 * Synthetic structural-coverage benchmark on real MW 1.43 schemas.
 * The harness creates a new disposable SQLite or MariaDB database.
 * Never use a production DB or exported page contents.
 */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCoverage;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
check( !GraphStore::available( $db ), 'Fresh experimental database' );
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'page' )
	->caller( __METHOD__ )->fetchField(), 'Synthetic fixture requires empty page table' );
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$large = $db->getType() === 'mysql';
$sourceCount = $large ? ( $language === 'fr' ? 24318 : 7941 ) : 200;
$totalCount = $large ? ( $language === 'fr' ? 33354 : 8883 ) : 250;
$edgeCount = $large ? ( $language === 'fr' ? 26817 : 8920 ) : 220;
$parentsWithEdges = $large ? ( $language === 'fr' ? 8185 : 3032 ) : 80;
$offset = 100000;
$now = time();
$touched = gmdate( 'YmdHis', $now - 60 );
// Existing persisted data must remain accepted even if the ParserOutput key changes.
$format = 'wikidebates-argument-map-v3';
same( $format, GraphStore::RELATION_FORMAT, 'Existing relation storage format stays stable' );
$title = static fn ( int $id ): string => 'WD_graph_fixture_' . $id . '_' . str_repeat( 'title_', 10 );
$flush = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$pages = $revisions = $states = [];
$insertBatch = static function () use ( $db, &$pages, &$revisions, &$states, $flush ): void {
	foreach ( [ 'page' => $pages, 'revision' => $revisions, GraphStore::PAGES => $states ] as $table => $rows ) {
		if ( $rows ) {
			$db->insert( $table, $rows, __METHOD__ );
		}
	}
	$pages = $revisions = $states = [];
	$flush();
};
for ( $i = 1; $i <= $totalCount; $i++ ) {
	$id = $offset + $i;
	$source = $i <= $sourceCount;
	$name = $title( $id );
	$latest = $id * 3;
	$pages[] = [
		'page_id' => $id, 'page_namespace' => $source || $i % 2 === 0 ? NS_MAIN : NS_TEMPLATE,
		'page_title' => $name, 'page_is_redirect' => !$source && $i % 2 === 0 ? 1 : 0,
		'page_random' => ( $i % 997 ) / 997, 'page_touched' => $touched,
		'page_latest' => $latest, 'page_len' => 1000, 'page_content_model' => 'wikitext',
	];
	// Arbitrary synthetic history depth; this is not a copy of the real revisions.
	for ( $j = 0; $j < 3; $j++ ) {
		$revisions[] = [
			'rev_id' => $latest - $j, 'rev_page' => $id,
			'rev_comment_id' => 0, 'rev_actor' => 0, 'rev_timestamp' => $touched,
		];
	}
	if ( $source ) {
		$states[] = [
			'wagp_page' => $id, 'wagp_revision' => $latest, 'wagp_title' => $name,
			'wagp_touched' => $touched, 'wagp_fingerprint' => hash( 'sha256', $name ),
			'wagp_kind' => $i <= 200 && $large ? 1 : 2, 'wagp_language' => $language,
			'wagp_status' => 'candidate', 'wagp_format' => $format, 'wagp_valid_until' => $now + 3600,
			'wagp_dependencies' => json_encode( [
				[ 'namespace' => NS_TEMPLATE, 'title' => 'Argument', 'page' => 1, 'revision' => 2,
					'fingerprint' => str_repeat( 'a', 64 ) ],
				[ 'namespace' => NS_TEMPLATE, 'title' => 'Justification', 'page' => 3, 'revision' => 4,
					'fingerprint' => str_repeat( 'b', 64 ) ],
			], JSON_THROW_ON_ERROR ),
			'wagp_edges_hash' => hash( 'sha256', 'fixture-' . $id ),
		];
	}
	if ( count( $pages ) === 100 ) {
		$insertBatch();
	}
}
$insertBatch();
$edges = [];
for ( $i = 0; $i < $edgeCount; $i++ ) {
	$parent = $offset + 1 + ( $i % $parentsWithEdges );
	$child = $offset + 1 + ( ( $i * 37 + 13 ) % $sourceCount );
	$edges[] = [
		'wage_parent' => $parent, 'wage_type' => 3,
		'wage_position' => 1 + intdiv( $i, $parentsWithEdges ),
		'wage_target_raw' => $title( $child ), 'wage_target_title' => $title( $child ),
		'wage_target_page' => $child, 'wage_target_revision' => $child * 3,
		'wage_child' => $child, 'wage_resolution' => 'argument', 'wage_trace' => null,
	];
	if ( count( $edges ) === 200 || $i === $edgeCount - 1 ) {
		$db->insert( GraphStore::EDGES, $edges, __METHOD__ );
		$edges = [];
		$flush();
	}
}
$clean = [ 'source_gap' => null, 'obsolete_state' => null, 'orphan_edge' => null, 'coverage_certified' => false ];
$inspect = static fn (): array => GraphCoverage::inspect( $db, $language, $now );
$sourceGap = static fn (): ?int => GraphCoverage::sourceGap( $db, $language, $now );
$assertClean = static function () use ( $inspect, $clean ): void {
	same( $clean, $inspect(), 'No structural discrepancy (never a certification)' );
};
$assertClean();
$last = $offset + $sourceCount;
$first = $offset + 1;
$stateRow = static function ( int $id ) use ( $db ): array {
	return (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
};
$mutate = static function ( string $table, string $field, $new, $old, array $where,
	string $expectedField, int $expected ) use ( $db, $inspect, $flush, $assertClean ): void {
	$db->update( $table, [ $field => $new ], $where, __METHOD__ );
	$flush();
	same( $expected, $inspect()[$expectedField], "$table.$field is detected" );
	$db->update( $table, [ $field => $old ], $where, __METHOD__ );
	$flush();
	$assertClean();
};
foreach ( [
	[ 'page', 'page_latest', $last * 3 - 1, $last * 3, [ 'page_id' => $last ], 'source_gap', $last ],
	[ 'page', 'page_title', 'Renamed_source', $title( $last ), [ 'page_id' => $last ], 'source_gap', $last ],
	[ 'page', 'page_touched', gmdate( 'YmdHis', $now ), $touched, [ 'page_id' => $last ], 'source_gap', $last ],
	[ 'page', 'page_content_model', 'json', 'wikitext', [ 'page_id' => $last ], 'source_gap', $last ],
	[ 'page', 'page_content_model', null, 'wikitext', [ 'page_id' => $last ], 'source_gap', $last ],
	[ 'page', 'page_is_redirect', 1, 0, [ 'page_id' => $last ], 'obsolete_state', $last ],
	[ 'page', 'page_namespace', NS_TEMPLATE, NS_MAIN, [ 'page_id' => $last ], 'obsolete_state', $last ],
	[ 'revision', 'rev_deleted', 1, 0, [ 'rev_id' => $last * 3 ], 'source_gap', $last ],
	[ 'revision', 'rev_page', $last + 1, $last, [ 'rev_id' => $last * 3 ], 'source_gap', $last ],
	[ GraphStore::PAGES, 'wagp_kind', 0, 2, [ 'wagp_page' => $last ], 'source_gap', $last ],
	[ GraphStore::PAGES, 'wagp_status', 'unknown', 'candidate', [ 'wagp_page' => $last ], 'source_gap', $last ],
	[ GraphStore::PAGES, 'wagp_format', 'obsolete-format', $format, [ 'wagp_page' => $last ], 'source_gap', $last ],
	[ GraphStore::PAGES, 'wagp_language', 'de', $language, [ 'wagp_page' => $last ], 'source_gap', $last ],
	[ GraphStore::PAGES, 'wagp_valid_until', $now, $now + 3600, [ 'wagp_page' => $last ], 'source_gap', $last ],
] as $case ) {
	$mutate( ...$case );
}

// A separately typed negative candidate covers a source structurally,
// but must have the empty edge digest and no actual outgoing rows.
$lastState = $stateRow( $last );
$db->update( GraphStore::PAGES, [
	'wagp_kind' => GraphCandidate::NO_NATIVE_CALL, 'wagp_status' => GraphCandidate::NO_CALL_STATUS,
	'wagp_edges_hash' => hash( 'sha256', '[]' ),
], [ 'wagp_page' => $last ], __METHOD__ );
$flush();
$assertClean();
$mutate( GraphStore::PAGES, 'wagp_edges_hash', str_repeat( 'c', 64 ), hash( 'sha256', '[]' ),
	[ 'wagp_page' => $last ], 'source_gap', $last );
$db->insert( GraphStore::EDGES, [
	'wage_parent' => $last, 'wage_type' => 3, 'wage_position' => 1,
	'wage_target_raw' => 'Missing', 'wage_target_title' => 'Missing',
	'wage_target_page' => null, 'wage_target_revision' => null, 'wage_child' => null,
	'wage_resolution' => 'missing', 'wage_trace' => null,
], __METHOD__ );
$flush();
same( $last, $sourceGap(), 'A negative state with an outgoing row is a gap' );
$db->delete( GraphStore::EDGES, [ 'wage_parent' => $last ], __METHOD__ );
$db->update( GraphStore::PAGES, [
	'wagp_kind' => $lastState['wagp_kind'], 'wagp_status' => $lastState['wagp_status'],
	'wagp_edges_hash' => $lastState['wagp_edges_hash'],
], [ 'wagp_page' => $last ], __METHOD__ );
$flush();
$assertClean();

// A previously unobserved page may be a new parent even if no staged edge
// anywhere points to it. Testing only the old reachable nodes misses it.
$new = $offset + $totalCount + 1;
$db->insert( 'page', [
	'page_id' => $new, 'page_namespace' => NS_MAIN, 'page_title' => $title( $new ),
	'page_is_redirect' => 0, 'page_random' => 0.1, 'page_touched' => $touched,
	'page_latest' => $new * 3, 'page_len' => 100, 'page_content_model' => 'wikitext',
], __METHOD__ );
$db->insert( 'revision', [
	'rev_id' => $new * 3, 'rev_page' => $new, 'rev_comment_id' => 0,
	'rev_actor' => 0, 'rev_timestamp' => $touched,
], __METHOD__ );
$flush();
same( $new, $sourceGap(), 'A new parent missing from all staged rows is detected' );
$db->delete( 'page', [ 'page_id' => $new ], __METHOD__ );
$db->delete( 'revision', [ 'rev_id' => $new * 3 ], __METHOD__ );
$flush();
$assertClean();

$oldFirst = $stateRow( $first );
$db->delete( GraphStore::PAGES, [ 'wagp_page' => $first ], __METHOD__ );
$flush();
same( $first, GraphCoverage::orphanEdge( $db ), 'Orphan edge is detected independently' );
$db->insert( GraphStore::PAGES, $oldFirst, __METHOD__ );
$flush();
$assertClean();

$measure = static function ( callable $read, $expected ) use ( $flush, $large ): array {
	$times = [];
	$warmup = 4;
	$rounds = $large ? 30 : 8;
	for ( $i = 0; $i < $warmup + $rounds; $i++ ) {
		$flush();
		$start = hrtime( true );
		$result = $read();
		$ms = ( hrtime( true ) - $start ) / 1e6;
		same( $expected, $result, 'Measured query must return correct result' );
		if ( $i >= $warmup ) {
			$times[] = $ms;
		}
	}
	sort( $times, SORT_NUMERIC );
	return [
		'n' => count( $times ),
		'median_ms' => round( ( $times[intdiv( $rounds - 1, 2 )] + $times[intdiv( $rounds, 2 )] ) / 2, 4 ),
		'p95_ms' => round( $times[(int)ceil( $rounds * .95 ) - 1], 4 ),
		'max_ms' => round( max( $times ), 4 ),
	];
};
$run = static function () use ( $db, $sourceGap, $inspect, $clean, $measure, $first, $last, $stateRow, $flush ): array {
	$report = [
		'complete_source_check' => $measure( $sourceGap, null ),
		'complete_three_checks' => $measure( $inspect, $clean ),
	];
	foreach ( [ 'low_id_gap' => $first, 'high_id_gap' => $last ] as $label => $id ) {
		$state = $stateRow( $id );
		$db->delete( GraphStore::PAGES, [ 'wagp_page' => $id ], __METHOD__ );
		$flush();
		$report[$label] = $measure( $sourceGap, $id );
		$db->insert( GraphStore::PAGES, $state, __METHOD__ );
		$flush();
	}
	return $report;
};
$result = [ 'baseline' => $run() ];
if ( $large ) {
	// Experiment only: a covering index might avoid reading page-state BLOBs.
	// Do not ship this index in the staging schema until measured.
	$table = $db->tableName( GraphStore::PAGES );
	$db->query( "CREATE INDEX wagp_coverage_trial ON $table
		(wagp_page, wagp_revision, wagp_title, wagp_touched, wagp_kind,
		 wagp_language, wagp_status, wagp_format, wagp_valid_until)", __METHOD__ );
	$flush();
	$result['covering_index_trial'] = $run();
	$db->query( "DROP INDEX wagp_coverage_trial ON $table", __METHOD__ );
	$flush();
}
$assertClean();

// Measure the actual background scope planner at the same cardinality.
// Two synthetic observed template dependencies per source; the number
// of dependencies on real pages is not claimed to match this fixture.
// Build the expected sources independently from the fixture's generation
// formula, rather than using a first call to the measured planner as
// the oracle. The extra rows exercise missing names and nested aliases.
$redName = 'WD_graph_planning_missing';
$aliasName = 'WD_graph_planning_alias';
$middleName = 'WD_graph_planning_intermediate';
$redId = $offset + $totalCount + 100;
$aliasId = $redId + 1;
$middleId = $redId + 2;
$extraEdges = [
	[
		'wage_parent' => $last, 'wage_type' => 3, 'wage_position' => 1,
		'wage_target_raw' => $redName, 'wage_target_title' => $redName,
		'wage_target_page' => null, 'wage_target_revision' => null,
		'wage_child' => null, 'wage_resolution' => 'missing', 'wage_trace' => null,
	],
	[
		'wage_parent' => $last, 'wage_type' => 3, 'wage_position' => 2,
		'wage_target_raw' => $aliasName, 'wage_target_title' => $aliasName,
		'wage_target_page' => $aliasId, 'wage_target_revision' => $aliasId * 3,
		'wage_child' => $first, 'wage_resolution' => 'argument',
		'wage_trace' => json_encode( [
			[ 'title' => $aliasName, 'id' => $aliasId, 'revision' => $aliasId * 3, 'status' => 'redirect' ],
			[ 'title' => $middleName, 'id' => $middleId, 'revision' => $middleId * 3, 'status' => 'redirect' ],
			[ 'title' => $title( $first ), 'id' => $first, 'revision' => $first * 3, 'status' => 'argument' ],
		], JSON_THROW_ON_ERROR ),
	],
];
$db->insert( GraphStore::EDGES, $extraEdges, __METHOD__ );
$flush();
$change = static fn ( int $id, string $name, int $namespace = NS_MAIN ): array =>
	[ 'namespace' => $namespace, 'title' => $name, 'page' => $id ];
$expectedFor = static function ( array $ids ) use ( $offset, $edgeCount, $parentsWithEdges, $sourceCount, $first, $last ): array {
	$wanted = array_fill_keys( $ids, true );
	$set = $wanted;
	for ( $i = 0; $i < $edgeCount; $i++ ) {
		$parent = $offset + 1 + ( $i % $parentsWithEdges );
		$child = $offset + 1 + ( ( $i * 37 + 13 ) % $sourceCount );
		if ( isset( $wanted[$child] ) ) {
			$set[$parent] = true;
		}
	}
	if ( isset( $wanted[$first] ) ) {
		$set[$last] = true;
	}
	ksort( $set, SORT_NUMERIC );
	return array_keys( $set );
};
$batchIds = range( $first, $first + 24 );
$cases = [
	'unreferenced-identity' => [ [ $change( $redId + 3, 'WD_graph_planning_unreferenced' ) ], [ $redId + 3 ] ],
	'ordinary-source' => [ [ $change( $first, $title( $first ) ) ], $expectedFor( [ $first ] ) ],
	'batch-25-sources' => [
		array_map( static fn ( int $id ): array => $change( $id, $title( $id ) ), $batchIds ),
		$expectedFor( $batchIds ),
	],
	'formerly-missing-target' => [ [ $change( $redId, $redName ) ], [ $last, $redId ] ],
	'intermediate-redirect' => [ [ $change( $middleId, $middleName ) ], [ $last, $middleId ] ],
	'shared-template' => [ [ $change( 1, 'Argument', NS_TEMPLATE ) ], array_merge( [ 1 ], range( $first, $last ) ) ],
];
$scan = [ 'states' => $sourceCount, 'edges' => $edgeCount + 2, 'redirect_traces' => 1 ];
foreach ( $cases as $label => [ $changes, $expectedIds ] ) {
	$plan = static fn (): array => GraphRepairScope::plan( $db, $changes );
	$read = static function () use ( $plan, $scan ): array {
		$actual = $plan();
		same( 'targeted', $actual['mode'], 'Measured plan must remain targeted' );
		same( $scan, $actual['scanned'], 'Measured plan scans complete bounded observation set' );
		return array_keys( $actual['sources'] );
	};
	$timing = $measure( $read, $expectedIds );
	$flush();
	$baseMemory = memory_get_usage();
	memory_reset_peak_usage();
	$actual = $read();
	$extraPeak = max( 0, memory_get_peak_usage() - $baseMemory );
	same( $expectedIds, $actual, 'Memory measurement also returns independent expected scope' );
	unset( $actual );
	$result['repair_scope'][$label] = $timing + [
		'dirty_identities' => count( $changes ), 'affected_sources' => count( $expectedIds ),
		'scanned' => $scan, 'php_peak_delta_bytes' => $extraPeak,
	];
}
$result['repair_scope_fixture'] = [
	'dependencies_per_state' => 2, 'dependency_observations' => 2 * $sourceCount,
	'extra_edges' => 2, 'scope_planning_only' => true,
];
$db->delete( GraphStore::EDGES, [ 'wage_parent' => $last, 'wage_position' => [ 1, 2 ] ], __METHOD__ );
$flush();
$assertClean();

// The previous structural fixture deliberately has some debate states
// with argument-role edges. Use isolated argument sources for the gate
// overhead benchmark: do not mistake invalid edges for fast successful
// reads. Measure both empty direct lookup and complete zero-edge walk
// at real table cardinalities, not a whole-graph performance claim.
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/argument-graph-change.sql' );
Journal::initialize( $db );
$flush();
$subject = $last + 1;
$state = $stateRow( $last );
$db->insert( GraphStore::PAGES, array_replace( $state, [
	'wagp_page' => $subject, 'wagp_title' => 'Isolated_gate_fixture',
	'wagp_kind' => 2, 'wagp_status' => 'candidate', 'wagp_edges_hash' => hash( 'sha256', '[]' ),
] ), __METHOD__ );
$flush();
$gateContract = hash( 'sha256', 'synthetic structural gate benchmark' );
check( Journal::checkpoint( $db, Journal::epoch( $db ), $gateContract, $now + 3600, $now ), 'Synthetic gate publication' );
$flush();
foreach ( [ 'direct', 'walk' ] as $method ) {
	$expected = GraphTraversal::$method( $db, $subject, 'up' );
	same( 'candidate', $expected['status'], 'Isolated traversal available' );
	$unfenced = static fn (): array => GraphTraversal::$method( $db, $subject, 'up' );
	$fenced = static fn (): array => GraphTraversal::$method( $db, $subject, 'up', 100000, $gateContract, $now );
	$result['gate_overhead'][$method] = [
		'ungated' => $measure( $unfenced, $expected ),
		'gated' => $measure( $fenced, $expected + [ 'fence_matched' => true ] ),
	];
}
if ( $large ) {
	// Compare actual production traversal SQL (including the PHP result
	// assembly) in one disposable DB with the same indexes and cardinality.
	// Add a four-node chain with valid roles and distinct IDs, separate from
	// the earlier synthetic structural rows. No real content is copied.
	$chain = range( $offset + $totalCount + 10, $offset + $totalCount + 13 );
	foreach ( $chain as $id ) {
		$db->insert( GraphStore::PAGES, array_replace( $state, [
			'wagp_page' => $id, 'wagp_title' => 'Traversal_chain_' . $id,
			'wagp_kind' => 2, 'wagp_status' => 'candidate', 'wagp_edges_hash' => hash( 'sha256', '[]' ),
		] ), __METHOD__ );
	}
	for ( $i = 1; $i < count( $chain ); $i++ ) {
		$child = $chain[$i];
		$db->insert( GraphStore::EDGES, [
			'wage_parent' => $chain[$i - 1], 'wage_type' => 3, 'wage_position' => 1,
			'wage_target_raw' => 'Traversal_chain_' . $child, 'wage_target_title' => 'Traversal_chain_' . $child,
			'wage_target_page' => $child, 'wage_target_revision' => (int)$state['wagp_revision'],
			'wage_child' => $child, 'wage_resolution' => 'argument', 'wage_trace' => null,
		], __METHOD__ );
	}
	$flush();
	foreach ( [
		'isolated-up' => [ $subject, 'up', 1 ], 'isolated-down' => [ $subject, 'down', 1 ],
		'chain-up' => [ end( $chain ), 'up', 4 ], 'chain-down' => [ $chain[0], 'down', 4 ],
	] as $label => [ $id, $direction, $expectedNodes ] ) {
		$read = static fn ( bool $legacy, bool $gate ): array => GraphTraversal::walk(
			$db, $id, $direction, 100000, $gate ? $gateContract : null, $gate ? $now : null, $legacy
		);
		$expected = $read( true, false );
		same( 'candidate', $expected['status'], "$label valid traversal" );
		same( $expectedNodes, count( $expected['nodes'] ), "$label expected component size" );
		same( $expected, $read( false, false ), "$label exact optimized result" );
		// Alternate the order on each iteration to reduce systematic warmup
		// and temporal bias. The first four pairs are discarded.
		foreach ( [ 'ungated' => false, 'gated' => true ] as $mode => $gate ) {
			$want = $expected + ( $gate ? [ 'fence_matched' => true ] : [] );
			$timings = [ 'legacy' => [], 'frontier_first' => [] ];
			for ( $i = 0; $i < 34; $i++ ) {
				foreach ( $i % 2 === 0 ? [ true, false ] : [ false, true ] as $legacy ) {
					$flush();
					$start = hrtime( true );
					$actual = $read( $legacy, $gate );
					$ms = ( hrtime( true ) - $start ) / 1e6;
					same( $want, $actual, 'Measured variant returns the same complete graph' );
					if ( $i >= 4 ) {
						$timings[$legacy ? 'legacy' : 'frontier_first'][] = $ms;
					}
				}
			}
			foreach ( $timings as $variant => $times ) {
				sort( $times, SORT_NUMERIC );
				$result['traversal_plan_trial'][$label][$mode][$variant] = [
					'n' => count( $times ), 'median_ms' => round( ( $times[14] + $times[15] ) / 2, 4 ),
					'p95_ms' => round( $times[28], 4 ), 'max_ms' => round( $times[29], 4 ),
					'explain' => GraphTraversal::explainWalk( $db, $id, $direction, 100000,
						$gate ? $gateContract : null, $gate ? $now : null, $variant === 'legacy' ),
				];
			}
		}
	}
	// Larger synthetic component: 600 children, compared to a known
	// isolated reverse endpoint. Also measure a path to an actual leaf.
	// Keep the full cardinality fixture and existing indexes in place.
	$wide = range( end( $chain ) + 1, end( $chain ) + 601 );
	$wideStates = $wideEdges = [];
	foreach ( $wide as $i => $id ) {
		$wideStates[] = array_replace( $state, [
			'wagp_page' => $id, 'wagp_title' => 'Traversal_wide_' . $id,
			'wagp_kind' => 2, 'wagp_status' => 'candidate', 'wagp_edges_hash' => hash( 'sha256', '[]' ),
		] );
		if ( $i > 0 ) {
			$wideEdges[] = [
				'wage_parent' => $wide[0], 'wage_type' => 3, 'wage_position' => $i,
				'wage_target_raw' => 'Traversal_wide_' . $id, 'wage_target_title' => 'Traversal_wide_' . $id,
				'wage_target_page' => $id, 'wage_target_revision' => (int)$state['wagp_revision'],
				'wage_child' => $id, 'wage_resolution' => 'argument', 'wage_trace' => null,
			];
		}
	}
	foreach ( array_chunk( $wideStates, 100 ) as $chunk ) {
		$db->insert( GraphStore::PAGES, $chunk, __METHOD__ );
	}
	foreach ( array_chunk( $wideEdges, 100 ) as $chunk ) {
		$db->insert( GraphStore::EDGES, $chunk, __METHOD__ );
	}
	$flush();
	foreach ( [
		'wide-disjoint' => [ $wide[0], $subject, false, 601 ],
		'wide-to-leaf' => [ $wide[0], end( $wide ), true, 601 ],
		'chain-to-root' => [ $chain[0], end( $chain ), true, 4 ],
	] as $label => [ $from, $to, $expectedReach, $expectedNodes ] ) {
		$readFull = static function () use ( $db, $from, $to, $gateContract, $now, $expectedNodes ): bool {
			$walk = GraphTraversal::walk( $db, $from, 'down', 100000, $gateContract, $now );
			same( 'candidate', $walk['status'], 'Full comparison traversal available' );
			same( $expectedNodes, count( $walk['nodes'] ), 'Known full component size' );
			return isset( $walk['nodes'][$to] );
		};
		$readAdaptive = static function () use ( $db, $from, $to, $gateContract, $now ): array {
			$proof = GraphTraversal::reachability( $db, $from, $to, $gateContract, $now );
			same( 'candidate', $proof['status'], 'Adaptive comparison available' );
			return $proof;
		};
		$proof = $readAdaptive();
		same( $expectedReach, $proof['reachable'], 'Known path result' );
		$result['adaptive_reachability'][$label] = [
			'full_down' => $measure( $readFull, $expectedReach ),
			'adaptive' => $measure( static fn (): bool => $readAdaptive()['reachable'], $expectedReach ),
			'full_nodes' => $expectedNodes, 'expanded' => $proof['expanded'],
			'rows_read' => $proof['rows_read'], 'queries' => $proof['queries'],
		];
	}
	$db->delete( GraphStore::EDGES, [ 'wage_parent' => $wide[0] ], __METHOD__ );
	$db->delete( GraphStore::PAGES, [ 'wagp_page' => $wide ], __METHOD__ );
	$db->delete( GraphStore::EDGES, [ 'wage_parent' => $chain ], __METHOD__ );
	$db->delete( GraphStore::PAGES, [ 'wagp_page' => $chain ], __METHOD__ );
}
$db->delete( GraphStore::PAGES, [ 'wagp_page' => $subject ], __METHOD__ );
$flush();
$assertClean();
echo json_encode( [
	'synthetic' => true, 'language' => $language, 'engine' => $db->getType(),
	'pages' => $totalCount, 'nonredirect_main_sources' => $sourceCount,
	'revisions' => 3 * $totalCount, 'edges' => $edgeCount,
	'coverage_certified' => false, 'results' => $result,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n";
