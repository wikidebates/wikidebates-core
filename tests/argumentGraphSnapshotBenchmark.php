<?php

/**
 * Benchmark a verified detached observation stream, NOT a live wiki.
 * mediawikiEnvironment always creates a fresh disposable database.
 * SQLite by default; MariaDB only through its existing isolated-socket guard.
 */
$args = array_slice( $argv, 1 );
$temporaryTables = ( $args[0] ?? null ) === '--temporary';
if ( $temporaryTables ) {
	array_shift( $args );
}
$source = array_shift( $args );
$limit = filter_var( array_shift( $args ) ?? '2000', FILTER_VALIDATE_INT,
	[ 'options' => [ 'min_range' => 1, 'max_range' => 2000 ] ] );
$paths = [ $source, ...$args ];
if ( PHP_SAPI !== 'cli' || $limit === false || count( $paths ) > 32 ) {
	throw new InvalidArgumentException( 'Usage: argumentGraphSnapshotBenchmark.php [--temporary] /absolute/input.jsonl [pairs-per-stratum=2000] [/absolute/next.jsonl ...]' );
}
foreach ( $paths as $path ) {
	if ( !is_string( $path ) || !str_starts_with( $path, '/' ) || !is_file( $path ) ) {
		throw new InvalidArgumentException( 'Expected absolute local stream paths' );
	}
}
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\MediaWikiServices;

$db = GraphStore::database();
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
foreach ( [ GraphStore::PAGES, GraphStore::EDGES, Journal::TABLE ] as $table ) {
	check( !$db->tableExists( $table, __METHOD__ ), 'Benchmark needs fresh disposable graph tables' );
}
if ( $temporaryTables && ( $db->getType() !== 'mysql' || $testSocket === null ) ) {
	throw new RuntimeException( 'Temporary-table trial requires the isolated MariaDB harness' );
}
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'page' )
	->caller( __METHOD__ )->fetchField(), 'No real wiki pages in benchmark database' );
$commit();
$loadStart = hrtime( true );
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$file = dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql";
	if ( !$temporaryTables ) {
		$db->sourceFile( $file );
		continue;
	}
	// The production table definition is used unchanged apart from
	// TEMPORARY and the explicit InnoDB engine. No permanent graph
	// tables or trigger installation on this trial connection.
	$name = 'wk_argument_graph_' . $table;
	check( $db->tableName( $name, 'raw' ) === $name, 'Unprefixed isolated table mapping' );
	$sql = file_get_contents( $file );
	$sql = str_replace( [ 'CREATE TABLE /*_*/', '/*i*/', '/*$wgDBTableOptions*/' ],
		[ 'CREATE TEMPORARY TABLE ', '', 'ENGINE=InnoDB' ], $sql );
	check( str_starts_with( $sql, 'CREATE TEMPORARY TABLE ' . $name . ' (' ), 'Expected temporary DDL' );
	$db->query( $sql, __METHOD__ );
}
$commit();
$nodes = $arguments = $adjacency = $resolutions = $dependencyCounts = [];
$edgeCount = $dangling = 0;
$batches = [ GraphStore::PAGES => [], GraphStore::EDGES => [] ];
$flush = static function ( string $table ) use ( &$batches, $db ): void {
	if ( $batches[$table] ) {
		$db->insert( $table, $batches[$table], __METHOD__ );
		$batches[$table] = [];
	}
};
$append = static function ( string $table, array $row ) use ( &$batches, $flush ): void {
	$batches[$table][] = $row;
	if ( count( $batches[$table] ) >= 100 ) {
		$flush( $table );
	}
};
// No intermediate PDO SQLite file. Every stream is checked by the
// same reader used by the standalone loader, with the final series
// boundary verified before any measurement checkpoint is installed.
// A failed read aborts this disposable process and drops its database.
$report = GraphSnapshot::visitSeries( $paths, static function ( array $state, array $rows )
	use ( &$nodes, &$arguments, &$adjacency, &$resolutions, &$dependencyCounts, &$edgeCount, $append ): void {
	$id = $state['wagp_page'];
	check( !isset( $nodes[$id] ), 'Duplicate observation source' );
	$nodes[$id] = $state['wagp_kind'];
	if ( $nodes[$id] === RelationRows::ARGUMENT ) {
		$arguments[] = $id;
	}
	$dependencyCounts[] = count( json_decode( $state['wagp_dependencies'], true, 512, JSON_THROW_ON_ERROR ) );
	$append( GraphStore::PAGES, $state );
	foreach ( $rows as $row ) {
		$edgeCount++;
		$resolution = $row['wage_resolution'];
		$resolutions[$resolution] = ( $resolutions[$resolution] ?? 0 ) + 1;
		if ( $row['wage_child'] !== null ) {
			$adjacency[$id][$row['wage_child']] = true;
		}
		$append( GraphStore::EDGES, [ 'wage_parent' => $id ] + $row );
	}
} );
$flush( GraphStore::PAGES );
$flush( GraphStore::EDGES );
$commit();
// The target may be in a later shard. Count occurrences (not merely
// distinct pairs) only after every state has been imported.
foreach ( $db->newSelectQueryBuilder()->select( 'wage_child' )->from( GraphStore::EDGES )
	->where( 'wage_child IS NOT NULL' )->caller( __METHOD__ )->fetchResultSet() as $row ) {
	if ( ( $nodes[(int)$row->wage_child] ?? null ) !== RelationRows::ARGUMENT ) {
		$dangling++;
	}
}
$commit();
same( $report['sources'], count( $nodes ), 'Every imported source retained' );
same( $report['edges'], $edgeCount, 'Every imported occurrence retained' );
same( $report['dependencies'], array_sum( $dependencyCounts ), 'Dependency observations retained' );
same( $report['edges'], (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::EDGES )
	->caller( __METHOD__ )->fetchField(), 'All edges copied to measured adapter' );
same( $report['sources'], (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::PAGES )
	->caller( __METHOD__ )->fetchField(), 'All states copied to measured adapter' );
Journal::initialize( $db );
$commit();
// Artificial fence for measuring the exact gated queries in a disposable
// database. NEVER a coverage claim; historical expiries stay unmodified.
$contract = hash( 'sha256', 'offline benchmark only:' . $report['stream_sha256'] );
$now = time();
$epoch = Journal::epoch( $db );
$commit();
check( Journal::checkpoint( $db, $epoch, $contract, $now + 3600, $now ), 'Disposable measurement fence' );
$commit();
$loadMs = ( hrtime( true ) - $loadStart ) / 1e6;

// Independent exhaustive traversal on the imported raw ID edge set,
// including dangling IDs. It proves nothing about omitted wiki relations.
// Use a stack, not the SQL CTE or the adaptive search implementation.
$oracle = static function ( int $start ) use ( $adjacency ): array {
	$seen = [ $start => true ];
	$stack = [ $start ];
	while ( $stack ) {
		$id = array_pop( $stack );
		foreach ( $adjacency[$id] ?? [] as $child => $_ ) {
			if ( !isset( $seen[$child] ) ) {
				$seen[$child] = true;
				$stack[] = $child;
			}
		}
	}
	return $seen;
};
$stats = static function ( array $values ): array {
	sort( $values, SORT_NUMERIC );
	$n = count( $values );
	return $n === 0 ? [ 'n' => 0 ] : [
		'n' => $n, 'median' => round( ( $values[intdiv( $n - 1, 2 )] + $values[intdiv( $n, 2 )] ) / 2, 4 ),
		'p95' => round( $values[(int)ceil( $n * .95 ) - 1], 4 ), 'max' => round( $values[$n - 1], 4 ),
	];
};
$random = new Random\Randomizer( new Random\Engine\Mt19937( 308 ) );
$withChildren = array_values( array_filter( $arguments, static fn ( int $id ): bool => isset( $adjacency[$id] ) ) );
$rank = [];
foreach ( array_slice( $random->shuffleArray( $withChildren ), 0, 256 ) as $id ) {
	$rank[$id] = count( $oracle( $id ) );
}
arsort( $rank, SORT_NUMERIC );
$large = array_slice( array_keys( $rank ), 0, min( 64, (int)ceil( count( $rank ) / 4 ) ) );

$summary = [
	'adapter' => $db->getType(), 'temporary_tables' => $temporaryTables,
	'snapshot' => $report, 'load_ms' => round( $loadMs, 3 ),
	'argument_nodes' => count( $arguments ), 'distinct_resolved_edges' => array_sum( array_map( 'count', $adjacency ) ),
	'resolutions' => $resolutions, 'dangling_or_wrong_kind_occurrences' => $dangling,
	'dependencies_per_state' => $stats( $dependencyCounts ), 'large_pool_descendants_including_self' => $stats( array_intersect_key( $rank, array_fill_keys( $large, true ) ) ),
	'seed' => 308, 'pairs_per_stratum_limit' => $limit, 'artificial_measurement_fence' => true,
	'coverage_certified' => false, 'authoritative' => false, 'strata' => [],
];
foreach ( [
	'uniform' => [ $arguments, $limit, false ],
	'large-child' => [ $large, $limit, false ],
	'known-path' => [ $withChildren, min( 500, $limit ), true ],
] as $label => [ $starts, $requested, $positiveOnly ] ) {
	$seenPairs = [];
	$expectedCounts = [ 'path' => 0, 'no_path' => 0 ];
	$fullSizes = [];
	$metrics = [];
	$methods = [
		'full-down' => static fn ( int $a, int $b ): array => GraphTraversal::walk( $db, $a, 'down', 100000, $contract, $now ),
		'full-up' => static fn ( int $a, int $b ): array => GraphTraversal::walk( $db, $b, 'up', 100000, $contract, $now ),
		'adaptive' => static fn ( int $a, int $b ): array => GraphTraversal::reachability( $db, $a, $b, $contract, $now, 250, 1500, $epoch ),
	];
	foreach ( $methods as $name => $method ) {
		$metrics[$name] = [ 'all_ms' => [], 'determinate_ms' => [], 'unavailable' => [], 'work' => [] ];
	}
	$target = min( $requested, count( $starts ) * max( 0, count( $arguments ) - 1 ) );
	for ( $attempt = 0; $starts && count( $seenPairs ) < $target && $attempt < max( 50, 20 * $target ); $attempt++ ) {
		$a = $starts[$random->getInt( 0, count( $starts ) - 1 )];
		$closure = $oracle( $a );
		$ends = $arguments;
		if ( $positiveOnly ) {
			$ends = [];
			foreach ( $closure as $id => $_ ) {
				if ( $id !== $a && ( $nodes[$id] ?? null ) === RelationRows::ARGUMENT ) {
					$ends[] = $id;
				}
			}
		}
		if ( !$ends ) {
			continue;
		}
		$b = $ends[$random->getInt( 0, count( $ends ) - 1 )];
		$key = "$a:$b";
		if ( $a === $b || isset( $seenPairs[$key] ) ) {
			continue;
		}
		$expected = isset( $closure[$b] );
		$expectedCounts[$expected ? 'path' : 'no_path']++;
		$fullSizes[] = count( $closure );
		$names = array_keys( $methods );
		// Rotate method order across pairs instead of always warming the
		// same algorithm. Measure each pair once; distributions are paired,
		// mixed workload costs, not repeated latency of one hot endpoint.
		$rotation = count( $seenPairs ) % count( $names );
		$seenPairs[$key] = true;
		$names = array_merge( array_slice( $names, $rotation ), array_slice( $names, 0, $rotation ) );
		foreach ( $names as $name ) {
			$t = hrtime( true );
			$result = $methods[$name]( $a, $b );
			$ms = ( hrtime( true ) - $t ) / 1e6;
			$metrics[$name]['all_ms'][] = $ms;
			same( false, $result['authoritative'], 'No benchmark result is authoritative' );
			if ( $result['status'] !== 'candidate' ) {
				check( !array_key_exists( 'reachable', $result ), 'Unavailable result is not a negative verdict' );
				$reason = $result['reason'];
				$metrics[$name]['unavailable'][$reason] = ( $metrics[$name]['unavailable'][$reason] ?? 0 ) + 1;
				continue;
			}
			$observed = $name === 'adaptive' ? $result['reachable'] :
				isset( $result['nodes'][$name === 'full-down' ? $b : $a] );
			// Do not leak IDs or titles in errors/reports.
			same( $expected, $observed, 'Determinate SQL result matches independent imported-edge oracle' );
			$metrics[$name]['determinate_ms'][] = $ms;
			$metrics[$name]['work'][] = $name === 'adaptive' ? array_sum( $result['expanded'] ) : count( $result['nodes'] );
		}
		$commit();
	}
	$summary['strata'][$label] = [
		'requested' => $requested, 'pairs' => count( $seenPairs ), 'oracle' => $expectedCounts,
		'downward_closure_nodes' => $stats( $fullSizes ), 'methods' => [],
	];
	foreach ( $metrics as $name => $values ) {
		$summary['strata'][$label]['methods'][$name] = [
			'all_ms' => $stats( $values['all_ms'] ), 'determinate_ms' => $stats( $values['determinate_ms'] ),
			'unavailable' => $values['unavailable'], 'expanded_or_returned_nodes' => $stats( $values['work'] ),
		];
	}
}
if ( $temporaryTables ) {
	// Independent connection must not observe permanent graph tables.
	// Its existence check is not performed through the writer's session.
	$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$permanent = (int)$observer->query( "SELECT COUNT(*) FROM information_schema.TABLES
		WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
			('wk_argument_graph_page','wk_argument_graph_edge','wk_argument_graph_change')" )->fetch_row()[0];
	$observer->close();
	same( 0, $permanent, 'No permanent graph tables after temporary-table measurement' );
	$summary['permanent_graph_tables'] = $permanent;
}
$summary['status'] = count( $arguments ) >= 2 ? 'measured-observations' : 'insufficient-endpoints';
echo json_encode( $summary, JSON_THROW_ON_ERROR ) . "\n";
