<?php

/** Read staged synthetic graphs using the real MediaWiki database adapter. */
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;

$db = GraphStore::database();
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$nodes = $edges = $positions = [];
$addNode = static function ( int $id, int $kind = RelationRows::ARGUMENT, ?string $title = null )
	use ( $db, &$nodes ): void {
	$title ??= 'Node_' . $id;
	$nodes[$id] = [ 'kind' => $kind, 'title' => $title ];
	$db->insert( GraphStore::PAGES, [
		'wagp_page' => $id, 'wagp_revision' => $id, 'wagp_title' => $title,
		'wagp_touched' => '20010101000000', 'wagp_fingerprint' => str_repeat( 'a', 64 ),
		'wagp_kind' => $kind, 'wagp_language' => 'fr', 'wagp_status' => 'candidate',
		'wagp_format' => ArgumentMapProjection::DATA_KEY, 'wagp_valid_until' => time() + 600,
		'wagp_dependencies' => '[]', 'wagp_edges_hash' => str_repeat( 'b', 64 ),
	], __METHOD__ );
};
$addEdge = static function ( int $parent, ?int $child, int $role ) use ( $db, &$edges, &$positions, &$nodes ): void {
	$position = ( $positions[$parent][$role] ?? 0 ) + 1;
	$positions[$parent][$role] = $position;
	$title = $child === null ? 'Missing' : ( $nodes[$child]['title'] ?? 'Unstaged' );
	$db->insert( GraphStore::EDGES, [
		'wage_parent' => $parent, 'wage_type' => $role, 'wage_position' => $position,
		'wage_target_raw' => $title, 'wage_target_title' => $title,
		'wage_target_page' => $child, 'wage_target_revision' => $child,
		'wage_child' => $child, 'wage_resolution' => $child === null ? 'missing' : 'argument',
		'wage_trace' => null,
	], __METHOD__ );
	if ( $child !== null ) {
		$edges[] = [ $parent, $child, $role ];
	}
};
$walk = static fn ( int $id, string $direction = 'up', int $limit = 100000 ): array =>
	GraphTraversal::walk( $db, $id, $direction, $limit );
$direct = static fn ( int $id, string $direction = 'up', int $limit = 100000 ): array =>
	GraphTraversal::direct( $db, $id, $direction, $limit );

$addNode( 1, RelationRows::DEBATE, 'Zulu' );
$addNode( 2, RelationRows::DEBATE, 'Alpha_debate' );
$addNode( 3, RelationRows::DEBATE, 'Alpha-debate' );
foreach ( range( 10, 22 ) as $id ) {
	$addNode( $id );
}
// Three roots at distances 1, 2, 4 from subject 10.
foreach ( [
	[ 1, 10, 1 ], [ 1, 10, 1 ], [ 1, 10, 2 ],
	[ 2, 11, 1 ], [ 11, 10, 3 ],
	[ 3, 12, 2 ], [ 12, 13, 3 ], [ 13, 14, 4 ], [ 14, 10, 3 ],
	[ 10, 15, 3 ], [ 15, 10, 4 ], [ 10, 10, 4 ],
	[ 10, null, 3 ],
	// Deep chain with equal-depth roots 2 and 3. The canonical
	// space in "Alpha debate" sorts before the hyphen.
	[ 2, 16, 1 ], [ 3, 16, 1 ], [ 16, 17, 3 ],
	[ 17, 18, 3 ], [ 18, 19, 3 ],
	// Equal paths to the same root; insertion order must not win.
	[ 1, 21, 1 ], [ 1, 20, 1 ], [ 21, 22, 3 ], [ 20, 22, 3 ],
] as $edge ) {
	$addEdge( ...$edge );
}
$result = $walk( 10 );
same( 'candidate', $result['status'], 'Successful diagnostic walk' );
same( false, $result['authoritative'], 'No accidental certification' );
same( [ 1 => 1, 2 => 2, 3 => 4 ], $result['roots'], 'Every reachable debate and shortest distance' );
same( [ 1 => [ 1, 10 ], 2 => [ 2, 11, 10 ] ], $result['selected_paths'], 'All nearby roots, no deep root' );
same( true, $result['cycle_member'], 'Return to subject via cycle detected' );
same( [ 1 => [ 1 ], 2 => [ 1 ], 3 => [ 11, 14 ], 4 => [ 10, 15 ] ], $result['direct'],
	'Roles independent and duplicate occurrences collapsed' );
same( $result['direct'], $direct( 10 )['direct'], 'Direct indexed query agrees with CTE' );
$navigation = GraphParentNavigation::observe( $db, 10, 'fr' );
same( 'candidate', $navigation['status'], 'One reverse CTE supplies a candidate navigation' );
same( false, $navigation['authoritative'], 'No authority from a complete-looking walk' );
$lists = $navigation['navigation'];
same( [ 'Zulu' ], $lists->proDebates, 'Pro debate parents' );
same( [ 'Zulu' ], $lists->conDebates, 'Con debate parents retain overlap' );
same( [ 'Node 11', 'Node 14' ], $lists->justificationParents, 'Canonical justification parents' );
same( [ 'Node 10', 'Node 15' ], $lists->objectionParents, 'Objection parents and existing cycle' );
same( [ 'Zulu', 'Alpha debate' ], $lists->breadcrumbDebates, 'Nearby roots only' );
same( [ 'Zulu⟭Node 10', 'Alpha debate⟭Node 11⟭Node 10' ], $lists->breadcrumbChains,
	'Complete selected chains including subject' );
same( 'not-argument', GraphParentNavigation::observe( $db, 1, 'fr' )['reason'], 'Debate is not an argument subject' );
same( 'unsupported-navigation-title-or-language', GraphParentNavigation::observe( $db, 10, 'en' )['reason'],
	'Wrong language refuses navigation' );
same( 'row-budget', GraphParentNavigation::observe( $db, 10, 'fr', 1 )['reason'], 'No partial navigation' );
same( 'unavailable', GraphParentNavigation::observe( $db, 999, 'fr' )['status'], 'Absent subject is not empty' );
same( [ 2 => [ 2, 16, 17, 18, 19 ] ], $walk( 19 )['selected_paths'], 'Deep root tie uses canonical text' );
same( [ 1 => [ 1, 20, 22 ] ], $walk( 22 )['selected_paths'], 'Equal shortest path uses deterministic ID order' );
same( [ 1 => [ 1 ] ], $walk( 1 )['selected_paths'], 'Debate itself has distance zero' );
same( [], $walk( 19, 'down' )['roots'], 'Downward walk has no breadcrumb selection' );
same( 'row-budget', $walk( 10, 'up', 1 )['reason'], 'Oversized walk is not truncated silently' );
same( 'row-budget', $direct( 10, 'up', 1 )['reason'], 'Oversized direct query is not truncated silently' );
same( 'missing-or-invalid-state', $walk( 999 )['reason'], 'Absent subject not an empty graph' );
same( 'missing-or-invalid-state', $direct( 999 )['reason'], 'Absent direct subject not empty' );
$addNode( 23 );
same( [ 23 => 0 ], $walk( 23 )['distances'], 'Staged zero-edge source differs from absent source' );
same( false, $walk( 23 )['cycle_member'], 'Isolated page not cyclic' );
$empty = GraphParentNavigation::observe( $db, 23, 'fr' );
same( 'candidate', $empty['status'], 'An observed isolated argument is distinct from absence' );
same( [], $empty['navigation']->breadcrumbChains, 'No selected path in observed graph' );
same( false, $empty['authoritative'], 'Observed emptiness is not a certified negative' );
$addNode( 24, RelationRows::ARGUMENT, 'Title⟭with_separator' );
same( 'unsupported-navigation-title-or-language', GraphParentNavigation::observe( $db, 24, 'fr' )['reason'],
	'Literal breadcrumb delimiter cannot be confused with a path' );

// Independent shortest-distance oracle: repeated edge relaxation,
// not another implementation of the CTE or of the breadth-first search.
$oracle = static function ( int $start, string $direction ) use ( &$nodes, &$edges ): array {
	$distance = [ $start => 0 ];
	for ( $i = 0; $i < count( $nodes ); $i++ ) {
		$changed = false;
		foreach ( $edges as [ $parent, $child ] ) {
			[ $a, $b ] = $direction === 'up' ? [ $child, $parent ] : [ $parent, $child ];
			if ( isset( $distance[$a] ) && ( !isset( $distance[$b] ) || $distance[$a] + 1 < $distance[$b] ) ) {
				$distance[$b] = $distance[$a] + 1;
				$changed = true;
			}
		}
		if ( !$changed ) {
			break;
		}
	}
	ksort( $distance, SORT_NUMERIC );
	$cycle = false;
	$roles = [ 1 => [], 2 => [], 3 => [], 4 => [] ];
	foreach ( $edges as [ $parent, $child, $role ] ) {
		[ $a, $b ] = $direction === 'up' ? [ $child, $parent ] : [ $parent, $child ];
		$cycle = $cycle || ( $b === $start && isset( $distance[$a] ) );
		if ( $a === $start ) {
			$roles[$role][$b] = true;
		}
	}
	foreach ( $roles as &$neighbors ) {
		$neighbors = array_keys( $neighbors );
		sort( $neighbors, SORT_NUMERIC );
	}
	unset( $neighbors );
	return [ $distance, $cycle, $roles ];
};

// Fixed-seed, sparse graph with cycles, duplicates, high unsigned IDs
// and multiple roots; no production export or source text.
mt_srand( 20261206 );
$random = range( 100, 179 );
$random[] = 3000000000;
foreach ( $random as $id ) {
	$addNode( $id );
}
$randomParents = [ 1, 2, 3, ...$random ];
for ( $i = 0; $i < 155; $i++ ) {
	$parent = $randomParents[mt_rand( 0, count( $randomParents ) - 1 )];
	$child = $random[mt_rand( 0, count( $random ) - 1 )];
	$role = $parent < 10 ? mt_rand( 1, 2 ) : mt_rand( 3, 4 );
	$addEdge( $parent, $child, $role );
}
$addEdge( 100, 3000000000, 3 );
$addEdge( 3000000000, 101, 4 );
$checks = 0;
foreach ( array_keys( $nodes ) as $id ) {
	foreach ( [ 'up', 'down' ] as $direction ) {
		[ $distances, $cycle, $roles ] = $oracle( $id, $direction );
		$actual = $walk( $id, $direction );
		same( 'candidate', $actual['status'], "Walk $id $direction available" );
		if ( $db->getType() === 'mysql' ) {
			same( $actual, GraphTraversal::walk( $db, $id, $direction, 100000, null, null, true ),
				'Frontier-first and legacy plans yield exactly the same payload' );
		}
		same( $distances, $actual['distances'], 'All shortest distances agree with independent oracle' );
		same( $cycle, $actual['cycle_member'], 'Cycle membership agrees with independent oracle' );
		same( $roles, $actual['direct'], 'Typed immediate neighbors agree with independent oracle' );
		same( $roles, $direct( $id, $direction )['direct'], 'Direct indexed query agrees with oracle' );
		if ( $direction === 'up' ) {
			$roots = array_filter( $distances, static fn ( int $node ): bool =>
				$nodes[$node]['kind'] === RelationRows::DEBATE, ARRAY_FILTER_USE_KEY );
			same( $roots, $actual['roots'], 'All reachable roots agree with oracle' );
			$near = array_filter( $roots, static fn ( int $depth ): bool => $depth <= 3 );
			if ( $near ) {
				same( array_keys( $near ), array_keys( $actual['selected_paths'] ), 'Every nearby root selected' );
			} elseif ( $roots ) {
				same( 1, count( $actual['selected_paths'] ), 'Only one deep root selected' );
				same( min( $roots ), $roots[array_key_first( $actual['selected_paths'] )], 'Deep root is nearest' );
			} else {
				same( [], $actual['selected_paths'], 'No root means no breadcrumb' );
			}
			foreach ( $actual['selected_paths'] as $root => $path ) {
				same( $root, $path[0], 'Path starts at root' );
				same( $id, end( $path ), 'Path ends at subject' );
				same( $distances[$root], count( $path ) - 1, 'Path is shortest' );
				same( count( $path ), count( array_unique( $path ) ), 'Path never repeats a vertex' );
				for ( $i = 1; $i < count( $path ); $i++ ) {
					$matches = array_filter( $edges, static fn ( array $edge ): bool =>
						$edge[0] === $path[$i - 1] && $edge[1] === $path[$i] );
					check( (bool)$matches, 'Each path step is an actual edge' );
				}
			}
		}
		$checks++;
	}
}

// Batch closure shares the same roots for every source, including debates
// themselves, an isolated argument, cycles, diamonds and high IDs.
$batchIds = array_reverse( array_keys( $nodes ) );
$batch = GraphTraversal::walkUpBatch( $db, $batchIds );
same( 'candidate', $batch['status'], 'Complete batch closure available' );
same( $batchIds, array_keys( $batch['selected_roots'] ), 'Preserve supplied source order' );
foreach ( $batchIds as $id ) {
	$single = $walk( $id );
	same( array_intersect_key( $single['roots'], $single['selected_paths'] ),
		$batch['selected_roots'][$id], 'Batch and single selected roots agree' );
}
same( [], $batch['selected_roots'][23], 'Known isolated source is empty' );
foreach ( [ 1, 2, 3 ] as $root ) {
	$batchWithPath = GraphTraversal::walkUpBatch( $db, $batchIds, 100000, null, null, null, 1000000, $root );
	$expectedHops = [];
	foreach ( $batchIds as $id ) {
		$single = $walk( $id );
		if ( isset( $single['selected_paths'][$root] ) ) {
			$path = $single['selected_paths'][$root];
			$expectedHops[$id] = count( $path ) > 2 ? $path[1] : null;
		}
	}
	same( $expectedHops, $batchWithPath['selected_first_hops'], 'Root-specific first hop matches deterministic single walk' );
}
same( 'unavailable', GraphTraversal::walkUpBatch( $db, [ 10, 999 ] )['status'],
	'Missing source cannot become empty or partially ranked' );
same( 'row-budget', GraphTraversal::walkUpBatch( $db, [ 10, 23 ], 1 )['reason'],
	'Batch row budget refuses whole result' );
same( 'work-budget', GraphTraversal::walkUpBatch( $db, [ 10, 23 ], 100000, null, null, null, 1 )['reason'],
	'Batch PHP work budget refuses whole result' );

// Check the actual single-statement fenced traversal, not merely a
// separate journal preflight. All checkpoints in this fixture are
// synthetic, deliberately not issued by a production validator.
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/argument-graph-change.sql' );
Journal::initialize( $db );
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$commit();
$now = time();
$contract = hash( 'sha256', 'fixture-only fenced traversal contract' );
$guarded = static fn ( string $method, int $id = 10, string $direction = 'up',
	?string $hash = null, ?int $clock = null ): array =>
	GraphTraversal::$method( $db, $id, $direction, 100000, $hash ?? $contract, $clock ?? $now );
$assertClosed = static function ( string $label ) use ( $guarded ): void {
	foreach ( [ 'direct', 'walk' ] as $method ) {
		$result = $guarded( $method );
		same( 'unavailable', $result['status'], "$label ($method)" );
		same( false, $result['authoritative'], 'No accidental authority' );
		check( !isset( $result['nodes'] ) && !isset( $result['direct'] ) && !isset( $result['selected_paths'] ),
			'Closed gate returns no graph payload' );
	}
};
$assertOpen = static function ( string $label ) use ( $guarded, $direct, $walk ): void {
	foreach ( [ 'direct' => $direct, 'walk' => $walk ] as $method => $unguarded ) {
		$result = $guarded( $method );
		same( true, $result['fence_matched'], "$label ($method)" );
		unset( $result['fence_matched'] );
		same( $unguarded( 10 ), $result, 'Same graph result when experimental fence is open' );
	}
};
$publish = static function () use ( $db, $commit, $contract, $now ): void {
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, $now + 600, $now ), 'Fixture-only publication' );
	$commit();
};
$reach = static fn ( int $from, int $to, int $expanded = 250, int $rows = 1500,
	?int $epoch = null, ?string $hash = null, ?int $clock = null ): array =>
	GraphTraversal::reachability( $db, $from, $to, $hash ?? $contract, $clock ?? $now, $expanded, $rows, $epoch );
$noReach = static function ( array $result, string $label ): void {
	same( 'unavailable', $result['status'], $label );
	same( false, $result['authoritative'], 'No authority from unavailable observation' );
	check( !array_key_exists( 'reachable', $result ), 'Unavailable result has no negative or positive verdict' );
};
$assertClosed( 'No checkpoint' );
same( 'unavailable', GraphTraversal::walkUpBatch( $db, [ 10, 23 ], 100000, $contract, $now )['status'],
	'No checkpoint refuses entire batch' );
$noReach( $reach( 23, 10 ), 'No checkpoint blocks adaptive lookup' );
$commit();
$publish();
$assertOpen( 'Matching checkpoint' );
same( true, GraphTraversal::walkUpBatch( $db, [ 10, 23 ], 100000, $contract, $now )['fence_matched'],
	'Batch anchors use the same checkpoint' );
$proofEpoch = $reach( 23, 10 )['repair_epoch'];
same( 'candidate', GraphTraversal::walk( $db, 10, 'up', 100000, $contract, $now, false, $proofEpoch )['status'],
	'Expected epoch binds recursive walk' );
same( 'unavailable', GraphTraversal::walk( $db, 10, 'up', 100000, $contract, $now, false, $proofEpoch + 1 )['status'],
	'Old or different epoch cannot bind recursive walk' );
same( false, $reach( 10, 23 )['reachable'], 'Complete reverse frontier proves disjoint resolved components' );
same( [ 'down' => 0, 'up' => 1 ], $reach( 10, 23 )['expanded'], 'Isolated reverse endpoint requires one expansion' );
same( true, $reach( 10, 15 )['reachable'], 'Direct path found' );
same( true, $reach( 12, 15 )['reachable'], 'Indirect path found' );
same( true, $reach( 10, 10 )['reachable'], 'Known identical endpoint is reachable without an edge' );
same( false, $reach( 23, 10, 1, 1 )['reachable'], 'Truncated reverse side does not prevent complete forward proof' );
$noReach( $reach( 10, 19, 1, 1 ), 'Both directions exhausted their budget, not proof of absence' );
$noReach( $reach( 999, 23 ), 'Missing start is not an isolated node' );
$noReach( $reach( 23, 999 ), 'Missing end is not an isolated node' );
$noReach( $reach( 999, 999 ), 'Missing identical endpoint is not a known path' );
$noReach( $reach( 10, 23, 250, 1500, $proofEpoch + 1 ), 'Wrong repair epoch closes reachability' );
$noReach( $reach( 10, 23, 250, 1500, null, hash( 'sha256', 'wrong contract' ) ), 'Wrong contract closes reachability' );
$noReach( $reach( 10, 23, 250, 1500, null, null, $now + 600 ), 'Expired checkpoint closes reachability' );

// Use the independent repeated edge-relaxation oracle above, including
// cycles, duplicates, high IDs, debates, disconnected pairs and bounds.
// An exhausted small-budget search may be unavailable, never wrong.
$reachChecks = $limitedChecks = $limitedUnavailable = 0;
foreach ( [ 1, 3, 10, 12, 15, 19, 23, 100, 110, 125, 179, 3000000000 ] as $from ) {
	[ $distances ] = $oracle( $from, 'down' );
	foreach ( [ 1, 10, 15, 19, 23, 100, 125, 3000000000 ] as $to ) {
		$expected = isset( $distances[$to] );
		$actual = $reach( $from, $to, 250, 1500, $proofEpoch );
		same( 'candidate', $actual['status'], 'Full bounded adaptive result available on fixture' );
		same( $expected, $actual['reachable'], 'Adaptive reachability matches independent oracle' );
		same( false, $actual['authoritative'], 'Staged graph cannot certify a cycle decision' );
		$reachChecks++;
		foreach ( [ 1, 2, 4 ] as $budget ) {
			$bounded = $reach( $from, $to, $budget, $budget * 4, $proofEpoch );
			if ( $bounded['status'] === 'candidate' ) {
				same( $expected, $bounded['reachable'], 'Bounded determinate result matches exact oracle' );
			} else {
				$noReach( $bounded, 'Bounded search is unavailable, never safe by default' );
				$limitedUnavailable++;
			}
			$limitedChecks++;
		}
	}
}
check( $limitedUnavailable > 0 && $limitedUnavailable < $limitedChecks, 'Small budgets exercise both outcomes' );
echo "OK: {$db->getType()} $reachChecks exact and $limitedChecks bounded adaptive reachability comparisons ($limitedUnavailable unavailable)\n";
foreach ( array_keys( $nodes ) as $id ) {
	foreach ( [ 'up', 'down' ] as $direction ) {
		foreach ( [ 'direct' => $direct, 'walk' => $walk ] as $method => $unguarded ) {
			$actual = $guarded( $method, $id, $direction );
			same( true, $actual['fence_matched'], 'Open gate on every staged node' );
			unset( $actual['fence_matched'] );
			same( $unguarded( $id, $direction ), $actual, 'Fenced and unfenced traversal identical' );
			if ( $method === 'walk' && $db->getType() === 'mysql' ) {
				same( $actual + [ 'fence_matched' => true ],
					GraphTraversal::walk( $db, $id, $direction, 100000, $contract, $now, true ),
					'Same fenced payload under both MariaDB plans' );
			}
		}
	}
}
foreach ( [ 'direct', 'walk' ] as $method ) {
	same( 'unavailable', $guarded( $method, 10, 'up', hash( 'sha256', 'wrong contract' ) )['status'],
		'Changed contract closes gate' );
	same( 'unavailable', $guarded( $method, 10, 'up', null, $now + 600 )['status'], 'Expired fence closes gate' );
	same( 'unavailable', $guarded( $method, 999 )['status'], 'Absent subject never becomes authoritative empty' );
	$isolated = $guarded( $method, 23 );
	same( true, $isolated['fence_matched'], 'Known isolated source is distinct from closed gate' );
	same( [ 1 => [], 2 => [], 3 => [], 4 => [] ], $isolated['direct'], 'Actual empty fixture result' );
}
$commit();
$entry = [ 'namespace' => NS_MAIN, 'title' => 'Node_10', 'page' => 10 ];
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
Journal::record( $db, [ $entry ] );
$assertClosed( 'Writer sees its own dirty token' );
$noReach( $reach( 23, 10 ), 'Own dirty token blocks adaptive lookup' );
$db->cancelAtomic( __METHOD__ );
$commit();
$assertOpen( 'Rolled-back token' );
$commit();
$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ $entry ] ), IDatabase::ATOMIC_CANCELABLE );
$commit();
$assertClosed( 'Committed dirty token' );
same( 'unavailable', GraphTraversal::walkUpBatch( $db, [ 10, 23 ], 100000, $contract, $now )['status'],
	'Any dirty token refuses batch even for unrelated source' );
$noReach( $reach( 23, 10 ), 'Unrelated dirty token blocks adaptive lookup' );
$pending = Journal::pending( $db );
$db->doAtomicSection( __METHOD__, static function () use ( $db, $pending ): void {
	check( Journal::acknowledge( $db, $pending[0] ), 'Fixture-only acknowledgement' );
}, IDatabase::ATOMIC_CANCELABLE );
$commit();
$assertClosed( 'Empty queue without new checkpoint' );
$noReach( $reach( 23, 10 ), 'Empty queue without checkpoint blocks adaptive lookup' );
$commit();
$publish();
$assertOpen( 'Fixture revalidation' );
$noReach( $reach( 23, 10, 250, 1500, $proofEpoch ), 'Old proof epoch remains unavailable after repair' );
same( false, $reach( 23, 10 )['reachable'], 'New epoch permits a new staged observation' );
$commit();

if ( $db->getType() === 'mysql' ) {
	// Real page mutation and trigger in a second MariaDB connection.
	// An old RR snapshot may still see the internally consistent old
	// fence; only a fresh snapshot is eligible for a future runtime caller.
	require __DIR__ . '/argumentGraphSqlComplement.php';
	$db->insert( 'page', [
		'page_id' => 10, 'page_namespace' => NS_MAIN, 'page_title' => 'Node_10',
		'page_random' => 0.1, 'page_touched' => '20010101000000', 'page_latest' => 10,
		'page_len' => 10, 'page_content_model' => 'wikitext',
	], __METHOD__ );
	$commit();
	installGraphSqlComplement( $testSocket, $testDatabase, true );
	$writer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$writer->begin_transaction();
	$writer->query( "UPDATE page SET page_touched='20010102000000' WHERE page_id=10" );
	$assertOpen( 'Uncommitted source mutation invisible in reader snapshot' );
	$commit();
	$writer->rollback();
	$assertOpen( 'Independent source rollback' );
	$commit();
	$db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ', __METHOD__ );
	$commit();
	$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	$assertOpen( 'Explicit old snapshot initially clean' );
	$writer->query( "UPDATE page SET page_touched='20010103000000' WHERE page_id=10" );
	$assertOpen( 'Existing RR snapshot remains old but internally consistent' );
	same( false, $reach( 23, 10 )['reachable'], 'Adaptive lookup also observes consistent old snapshot, not write authority' );
	$db->endAtomic( __METHOD__ );
	$commit();
	$assertClosed( 'Fresh snapshot sees committed source mutation' );
	$noReach( $reach( 23, 10 ), 'Fresh adaptive lookup sees dirty journal' );
	$commit();
	$writer->close();
}
echo "OK: {$db->getType()} one-statement gated direct and recursive traversal, expiry, contract, dirty queue, rollback and snapshot boundaries\n";

// Real EN 9424 discrepancy: both deep roots are valid, but stored SMW
// parent chains omitted the closer root. Select the actual shortest one,
// even when its ID sorts after the longer root.
foreach ( [ 25, 26 ] as $root ) {
	$addNode( $root, RelationRows::DEBATE );
}
foreach ( range( 30, 37 ) as $id ) {
	$addNode( $id );
}
foreach ( [
	[ 25, 30, 1 ], [ 30, 31, 3 ], [ 31, 32, 3 ], [ 32, 35, 3 ],
	[ 26, 33, 1 ], [ 33, 34, 3 ], [ 34, 35, 3 ],
	[ 35, 36, 3 ], [ 36, 37, 4 ],
] as $edge ) {
	$addEdge( ...$edge );
}
$shortest = $walk( 37 );
same( [ 25 => 6, 26 => 5 ], $shortest['roots'], 'Both deep debate roots are reachable' );
same( [ 26 => [ 26, 33, 34, 35, 36, 37 ] ], $shortest['selected_paths'], 'Use nearer root rather than older longer chain' );

// Broken state and wrong role fail closed, not a shorter plausible graph.
$addEdge( 23, 999, 3 );
same( 'missing-or-invalid-state', $walk( 23, 'down' )['reason'], 'Dangling resolved child blocks walk' );
same( 'missing-or-invalid-state', $direct( 23, 'down' )['reason'], 'Dangling resolved child blocks direct read' );
$db->delete( GraphStore::EDGES, [ 'wage_parent' => 23 ], __METHOD__ );
$addEdge( 23, 10, 1 );
same( 'invalid-edge', $walk( 23, 'down' )['reason'], 'Argument cannot own pro relation' );
same( 'invalid-edge', GraphTraversal::walk( $db, 23, 'down', 100000, null, null, true )['reason'],
	'Legacy plan rejects the same invalid edge' );
same( 'invalid-edge', $direct( 23, 'down' )['reason'], 'Invalid direct role rejected' );
echo "OK: {$db->getType()} $checks independent bidirectional comparisons, typed parents, shortest paths, cycles, high IDs, missing state and row budgets\n";
