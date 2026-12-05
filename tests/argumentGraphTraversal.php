<?php

/** Read staged synthetic graphs using the real MediaWiki database adapter. */
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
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

// Broken state and wrong role fail closed, not a shorter plausible graph.
$addEdge( 23, 999, 3 );
same( 'missing-or-invalid-state', $walk( 23, 'down' )['reason'], 'Dangling resolved child blocks walk' );
same( 'missing-or-invalid-state', $direct( 23, 'down' )['reason'], 'Dangling resolved child blocks direct read' );
$db->delete( GraphStore::EDGES, [ 'wage_parent' => 23 ], __METHOD__ );
$addEdge( 23, 10, 1 );
same( 'invalid-edge', $walk( 23, 'down' )['reason'], 'Argument cannot own pro relation' );
same( 'invalid-edge', $direct( 23, 'down' )['reason'], 'Invalid direct role rejected' );
echo "OK: {$db->getType()} $checks independent bidirectional comparisons, typed parents, shortest paths, cycles, high IDs, missing state and row budgets\n";
