<?php

require __DIR__ . '/bootstrap.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphNavigationImpact.php';

$calculate = static function ( array $old, array $new, int $nodes = 10000, int $rows = 50000 ): array {
	return ArgumentGraphNavigationImpact::calculate( $new,
		static function ( array $frontier, int $limit ) use ( $old ): array {
			$result = [];
			foreach ( $frontier as $parent ) {
				foreach ( $old[$parent] ?? [] as $child ) {
					$result[] = [ $parent, $child ];
					if ( count( $result ) >= $limit ) {
						return $result;
					}
				}
			}
			return $result;
		}, $nodes, $rows );
};

$old = [ 1 => [ 2 ], 2 => [ 3, 3 ], 3 => [ 4 ], 4 => [ 2 ], 5 => [ 6 ], 7 => [ 8 ] ];
$result = $calculate( $old, [ 1 => [ 5 ] ] );
same( 'candidate', $result['status'], 'Replacement remains bounded' );
same( [ 1, 2, 3, 4, 5, 6 ], $result['ids'], 'Old and new descendants, duplicates and cycle' );
same( false, $result['authoritative'], 'No authority, including independent IDs' );
same( [ 1, 2, 3, 4 ], $calculate( $old, [ 1 => [] ] )['ids'], 'Removal must include all old descendants' );
same( [ 2, 3, 4, 5, 6, 9 ], $calculate( $old, [ 9 => [ 2, 5 ] ] )['ids'],
	'New source has no old edges but changes both formerly unrelated components' );
same( [ 1, 2, 3, 4, 5, 6, 7, 8 ], $calculate( $old, [ 1 => [ 5 ], 6 => [ 7 ] ] )['ids'],
	'Two concurrent new bridges, including old tails after the last new edge' );
same( 'node-budget', $calculate( $old, [ 1 => [ 5 ] ], 5 )['reason'], 'Budget overflow is not partial scope' );
same( 'row-budget', $calculate( $old, [ 1 => [ 5 ] ], 100, 2 )['reason'], 'Row overflow is not partial scope' );
same( 'invalid-transition', $calculate( $old, [ 1 => [ 0 ] ] )['reason'], 'Invalid child is not absence' );
same( 'invalid-old-edge', $calculate( [ 1 => [ '2' ] ], [ 1 => [] ] )['reason'], 'Malformed observation' );
same( 'old-edges-unavailable', ArgumentGraphNavigationImpact::calculate( [ 1 => [] ],
	static fn (): ?array => null )['reason'], 'Unknown old graph refuses candidate scope' );

// Exhaustively enumerate three-vertex directed graphs (including loops)
// and every replacement adjacency of a single source. Independently
// recompute complete ancestor sets in old/new graphs. For every subject
// outside the candidate impact, no ancestor identity may change and no
// modified source may have been an ancestor in either graph.
$graph = static function ( int $mask ): array {
	$result = [ 1 => [], 2 => [], 3 => [] ];
	for ( $parent = 1; $parent <= 3; $parent++ ) {
		for ( $child = 1; $child <= 3; $child++ ) {
			if ( $mask & ( 1 << ( ( $parent - 1 ) * 3 + $child - 1 ) ) ) {
				$result[$parent][] = $child;
			}
		}
	}
	return $result;
};
$ancestors = static function ( array $edges, int $subject ): array {
	$seen = [ $subject => true ];
	do {
		$size = count( $seen );
		foreach ( $edges as $parent => $children ) {
			foreach ( $children as $child ) {
				if ( isset( $seen[$child] ) ) {
					$seen[$parent] = true;
				}
			}
		}
	} while ( count( $seen ) !== $size );
	ksort( $seen, SORT_NUMERIC );
	return array_keys( $seen );
};
$cases = 0;
for ( $mask = 0; $mask < 512; $mask++ ) {
	$before = $graph( $mask );
	for ( $source = 1; $source <= 3; $source++ ) {
		for ( $replacement = 0; $replacement < 8; $replacement++ ) {
			$children = array_values( array_filter( [ 1, 2, 3 ], static fn ( int $id ): bool =>
				(bool)( $replacement & ( 1 << ( $id - 1 ) ) ) ) );
			$after = $before;
			$after[$source] = $children;
			$impact = $calculate( $before, [ $source => $children ] );
			same( 'candidate', $impact['status'], 'Small exhaustive impact computation' );
			foreach ( array_diff( [ 1, 2, 3 ], $impact['ids'] ) as $subject ) {
				$oldAncestors = $ancestors( $before, $subject );
				$newAncestors = $ancestors( $after, $subject );
				same( $oldAncestors, $newAncestors, 'No changed ancestor outside conservative scope' );
				check( !in_array( $source, $oldAncestors, true ) && !in_array( $source, $newAncestors, true ),
					'No modified vertex in either unaffected ancestor closure' );
			}
			$cases++;
		}
	}
}
same( 12288, $cases, 'Full finite single-source graph experiment' );

// Also exhaust all replacements of TWO sources on the same three-node
// graph. A new bridge can cross another new bridge before an old suffix.
$paired = 0;
for ( $mask = 0; $mask < 512; $mask++ ) {
	$before = $graph( $mask );
	foreach ( [ [ 1, 2 ], [ 1, 3 ], [ 2, 3 ] ] as [ $first, $second ] ) {
		for ( $a = 0; $a < 8; $a++ ) {
			for ( $b = 0; $b < 8; $b++ ) {
				$children = static fn ( int $replacement ): array => array_values( array_filter(
					[ 1, 2, 3 ], static fn ( int $id ): bool => (bool)( $replacement & ( 1 << ( $id - 1 ) ) ) ) );
				$proposed = [ $first => $children( $a ), $second => $children( $b ) ];
				$after = array_replace( $before, $proposed );
				$impact = $calculate( $before, $proposed );
				same( 'candidate', $impact['status'], 'Two simultaneous source replacements' );
				foreach ( array_diff( [ 1, 2, 3 ], $impact['ids'] ) as $subject ) {
					$oldAncestors = $ancestors( $before, $subject );
					same( $oldAncestors, $ancestors( $after, $subject ), 'Independent ancestor set unchanged' );
					check( !array_intersect( array_keys( $proposed ), $oldAncestors ), 'No changed ancestor escapes' );
				}
				$paired++;
			}
		}
	}
}
same( 98304, $paired, 'Full finite two-source graph experiment' );
echo "WD_NAVIGATION_IMPACT_MODEL=PASS single=$cases paired=$paired\n";
