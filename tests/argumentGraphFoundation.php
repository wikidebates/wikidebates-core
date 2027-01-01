<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;

$records = [
	'A' => [ 'status' => 'argument', 'id' => 11, 'revision' => 101 ],
	'B' => [ 'status' => 'argument', 'id' => 12, 'revision' => 102 ],
	'Alias' => [ 'status' => 'redirect', 'id' => 13, 'revision' => 103, 'redirect' => 'A' ],
	'Loop' => [ 'status' => 'redirect', 'id' => 14, 'revision' => 104, 'redirect' => 'Loop' ],
	'Broken' => [ 'status' => 'redirect', 'id' => 15, 'revision' => 105, 'redirect' => 'Absent' ],
	'Foreign' => [ 'status' => 'redirect', 'id' => 16, 'revision' => 106, 'redirect' => null ],
	'Debate' => [ 'status' => 'wrong-kind', 'id' => 17, 'revision' => 107 ],
	'Unknown' => [ 'status' => 'unverified' ],
	'123' => [ 'status' => 'argument', 'id' => 99, 'revision' => 999 ],
];
for ( $i = 1; $i <= 6; $i++ ) {
	$records['R' . $i] = [ 'status' => 'redirect', 'id' => 20 + $i, 'revision' => 200 + $i,
		'redirect' => $i < 6 ? 'R' . ( $i + 1 ) : 'A' ];
}
$normalize = static fn ( string $raw ): ?string => $raw === '' || strlen( $raw ) > 255 ? null : str_replace( ' ', '_', $raw );
$calls = [];
$lookup = static function ( string $key ) use ( $records, &$calls ): array {
	$calls[$key] = ( $calls[$key] ?? 0 ) + 1;
	return $records[$key] ?? [ 'status' => 'missing' ];
};
$items = static fn ( array $pages ): array => array_map( static fn ( string $page ): array =>
	[ 'page' => $page, 'title' => 'Different visible label' ], $pages );
foreach ( [ 'fr', 'en' ] as $language ) {
	foreach ( [ 'argument', 'debate' ] as $kind ) {
		$data = [
			'language' => $language, 'kind' => $kind,
			'left' => $items( [ 'A', 'Alias', 'A', 'Absent', str_repeat( 'x', 256 ), 'Loop' ] ),
			'right' => $items( [ 'Broken', 'Foreign', 'Debate', 'Unknown', 'R1', 'R2', 'B' ] ),
		];
		$calls = [];
		$result = RelationRows::build( $data, $language, $normalize, $lookup );
		same( $kind === 'debate' ? 1 : 2, $result['kind'], 'Kind is language independent' );
		$batch = [];
		$single = [];
		$batched = RelationRows::build( $data, $language, $normalize,
			static function ( string $key ) use ( $records, &$single ): array {
				$single[] = $key;
				return $records[$key] ?? [ 'status' => 'missing' ];
			}, static function ( array $keys ) use ( $records, &$batch ): array {
				$batch[] = $keys;
				return array_combine( $keys, array_map( static fn ( string $key ): array =>
					$records[$key] ?? [ 'status' => 'missing' ], $keys ) );
			} );
		same( $result, $batched, 'Batched direct identities preserve all rows and redirect traces' );
		same( [ [ 'A', 'Alias', 'Absent', 'Loop', 'Broken', 'Foreign', 'Debate', 'Unknown', 'R1', 'R2', 'B' ] ],
			$batch, 'One batch of distinct normalized direct names' );
		same( [ 'R3', 'R4', 'R5', 'R6' ], $single, 'Only unobserved redirect hops read separately' );
		$numeric = [ 'language' => $language, 'kind' => $kind, 'left' => $items( [ '123' ] ), 'right' => [] ];
		$numericLookup = static fn ( string $key ): array => $records[$key];
		$numericResult = RelationRows::build( $numeric, $language, $normalize, $numericLookup,
			static fn ( array $keys ): array => array_combine( $keys, array_map( $numericLookup, $keys ) ) );
		same( 99, $numericResult['edges'][0]['wage_child'], 'Numeric wiki title survives associative batching' );
		$edges = $result['edges'];
		same( 13, count( $edges ), 'Every occurrence retained' );
		same( [ 1, 2, 3, 4, 5, 6, 1, 2, 3, 4, 5, 6, 7 ],
			array_column( $edges, 'wage_position' ), 'Per-role order, including duplicates' );
		$first = $kind === 'debate' ? 1 : 3;
		same( [ ...array_fill( 0, 6, $first ), ...array_fill( 0, 7, $first + 1 ) ],
			array_column( $edges, 'wage_type' ), 'All four relation roles' );
		same( [ 'argument', 'argument', 'argument', 'missing', 'invalid', 'redirect-cycle',
			'broken-redirect', 'invalid-redirect', 'wrong-kind', 'unverified', 'redirect-limit', 'argument', 'argument' ],
			array_column( $edges, 'wage_resolution' ), 'Resolution statuses are not conflated' );
		same( [ 11, 11, 11, null, null, null, null, null, null, null, null, 11, 12 ],
			array_column( $edges, 'wage_child' ), 'Only observed arguments have a resolved child' );
		same( 13, $edges[1]['wage_target_page'], 'Original redirect identity retained' );
		same( 103, $edges[1]['wage_target_revision'], 'Original redirect revision retained' );
		same( [ 'Alias', 'A' ], array_column( json_decode( $edges[1]['wage_trace'], true ), 'title' ),
			'Intermediate redirect identities retained' );
		same( null, $edges[0]['wage_trace'], 'Direct trace reconstructed without JSON duplication' );
		same( 'A', $edges[0]['wage_target_raw'], 'Never use the displayed label as the target' );
		same( str_repeat( 'x', 256 ), $edges[4]['wage_target_raw'], 'Invalid title is not silently discarded' );
		same( 1, $calls['A'], 'Repeated title and redirect lookup memoized within a candidate' );
		same( [ 'kind' => $result['kind'], 'edges' => [] ],
			RelationRows::build( array_replace( $data, [ 'left' => [], 'right' => [] ] ), $language, $normalize, $lookup ),
			'Valid empty projection differs from unavailable projection' );
		same( null, RelationRows::build( array_replace( $data, [ 'left' => [ 1 => $data['left'][0] ] ] ),
			$language, $normalize, $lookup ), 'Reject non-list projection' );
		same( null, RelationRows::build( $data, 'de', $normalize, $lookup ), 'Unsupported language rejected' );
		$observations = RelationRows::targetObservations( $edges );
		check( $observations !== null, 'Every direct and redirected observation reconstructible' );
		same( count( $calls ), count( $observations ), 'All consulted names checked once' );
		$current = array_map( static fn ( array $entry ): array => [
			'status' => $entry['status'],
			'identity' => [ 'pageId' => $entry['id'], 'revisionId' => $entry['revision'] ],
		], $observations );
		check( RelationRows::observationsMatch( $observations, $current ), 'Same target observations accepted' );
		foreach ( $observations as $index => $entry ) {
			$changed = $current;
			$changed[$index] = $entry['status'] === 'public' ?
				[ 'status' => 'public', 'identity' => [ 'pageId' => $entry['id'], 'revisionId' => $entry['revision'] + 1 ] ] :
				[ 'status' => 'public', 'identity' => [ 'pageId' => 123, 'revisionId' => 456 ] ];
			check( !RelationRows::observationsMatch( $observations, $changed ), 'Every consulted identity is required' );
		}
		$contradictory = $edges[0];
		$contradictory['wage_target_revision']++;
		same( null, RelationRows::targetObservations( [ ...$edges, $contradictory ] ),
			'Reject conflicting observations of the same target' );
		$db = new PDO( 'sqlite::memory:' );
		foreach ( [ 'page', 'edge' ] as $table ) {
			$db->exec( file_get_contents( dirname( __DIR__ ) . "/sql/sqlite/argument-graph-$table.sql" ) );
		}
		$columns = [ 'wage_parent', ...array_keys( $edges[0] ) ];
		$insert = $db->prepare( 'INSERT INTO wk_argument_graph_edge (' . implode( ',', $columns ) .
			') VALUES (' . implode( ',', array_fill( 0, count( $columns ), '?' ) ) . ')' );
		foreach ( $edges as $row ) {
			$insert->execute( [ 1, ...array_values( $row ) ] );
		}
		same( 13, (int)$db->query( 'SELECT COUNT(*) FROM wk_argument_graph_edge' )->fetchColumn(), 'Schema preserves occurrences' );
		same( 4, (int)$db->query( 'SELECT COUNT(*) FROM wk_argument_graph_edge WHERE wage_child=11' )->fetchColumn(),
			'Reverse index includes direct and redirected duplicates' );
		same( 1, (int)$db->query( "SELECT COUNT(*) FROM wk_argument_graph_edge WHERE wage_target_title='Absent'" )->fetchColumn(),
			'Missing target remains indexed by title' );
	}
}
echo "OK: FR/EN typed occurrences, empty vs unavailable, bounded redirects, compact traces and SQLite schema\n";


use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;

$binding = [ 'campaign_id' => str_repeat( 'a', 32 ), 'language' => 'fr',
	'database_sha256' => str_repeat( 'b', 64 ), 'capture_sha256' => str_repeat( 'c', 64 ),
	'schema_sha256' => [ 'table' => str_repeat( 'd', 64 ) ], 'runtime_sha256' => str_repeat( 'e', 64 ) ];
$old = array_replace( $binding, [ 'runtime_sha256' => str_repeat( 'f', 64 ) ] ) +
	[ 'through' => 100, 'after' => 100, 'scan_complete' => true ];
$migration = GraphInventory::migrationState( $old, $binding, 120 );
same( 0, $migration['after'], 'Explicit new runtime begins a new verified pass' );
same( 120, $migration['through'], 'New inventory bound' );
same( $old['runtime_sha256'], $migration['previous_runtime_sha256'], 'Previous binding retained' );
$migration['after'] = 40;
same( $migration, GraphInventory::migrationState( $migration, $binding, 130 ), 'Resume exact bound verified pass' );
rejects( static fn () => GraphInventory::migrationState( $migration,
	array_replace( $binding, [ 'runtime_sha256' => str_repeat( '1', 64 ) ] ), 130 ), 'Changed runtime cannot adopt unfinished cursor' );
rejects( static fn () => GraphInventory::migrationState( $old,
	array_replace( $binding, [ 'database_sha256' => str_repeat( '2', 64 ) ] ), 130 ), 'Wrong database cannot adopt migration' );
$newBinding = array_replace( $binding, [ 'runtime_sha256' => str_repeat( '1', 64 ) ] );
$restarted = GraphInventory::migrationState( $migration, $newBinding, 130, true );
same( 0, $restarted['after'], 'Explicit verified restart resets only cursor' );
same( 130, $restarted['through'], 'Explicit restart obtains current inventory bound' );
same( $binding['runtime_sha256'], $restarted['previous_runtime_sha256'], 'Previous attempted runtime retained' );
same( false, $restarted['scan_complete'], 'Restart requires verification again' );
rejects( static fn () => GraphInventory::migrationState( $migration,
	array_replace( $newBinding, [ 'database_sha256' => str_repeat( '2', 64 ) ] ), 130, true ),
	'Even explicit restart refuses a different database' );
rejects( static fn () => GraphInventory::migrationState(
	array_replace( $old, [ 'scan_complete' => false ] ), $newBinding, 130, true ),
	'Do not adopt an unfinished unverified reconstruction' );
echo "OK: explicit migration binding, resume, controlled restart and wrong-runtime/database refusal\n";

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;

$a = [ 'wage_type' => 3, 'wage_position' => 1, 'wage_child' => 11, 'wage_trace' => null ];
$b = array_replace( $a, [ 'wage_position' => 2, 'wage_child' => 12 ] );
$c = array_replace( $a, [ 'wage_type' => 4, 'wage_child' => 13 ] );
$changed = array_replace( $b, [ 'wage_child' => 14, 'wage_trace' => 'changed' ] );
$added = array_replace( $a, [ 'wage_position' => 3 ] );
same( [ 'delete' => [], 'update' => [], 'insert' => [] ], GraphStore::edgeDelta( [ $a, $b ], [ $a, $b ] ),
	'Identical relations cause no writes' );
same( [ 'delete' => [ 4 => [ 1 ] ], 'update' => [ $changed ], 'insert' => [ $added ] ],
	GraphStore::edgeDelta( [ $a, $b, $c ], [ $a, $changed, $added ] ), 'Only removed, changed and new occurrences' );
same( [ 'delete' => [], 'update' => [ [ 'wage_type' => 3, 'wage_position' => 2, 'wage_trace' => 'evidence' ] ], 'insert' => [] ],
	GraphStore::edgeDelta( [ $a, $b ], [ $a, array_replace( $b, [ 'wage_trace' => 'evidence' ] ) ] ),
	'Only changed evidence column is rewritten' );
echo "OK: exact relation row delta\n";
