<?php

// Standalone worker for benchmark.py; no MediaWiki bootstrap or database writes.
require_once __DIR__ . '/../src/SemanticSearchClient.php';

use MediaWiki\Extension\Wikidebates\SemanticSearchClient;

if ( $argc !== 6 ) {
	exit( 2 );
}
[ , $socket, $timeout, $count, $interval, $seed ] = $argv;
$client = new SemanticSearchClient( $socket, (int)$timeout );
$queries = [
	[ 'fr', 'Le revenu universel améliore les conditions de travail' ],
	[ 'en', 'Universal basic income improves working conditions' ],
	[ 'fr', 'Les enfants devraient pouvoir participer aux décisions qui les concernent' ],
	[ 'en', 'Renewable energy reduces dependence on fossil fuels' ],
	[ 'fr', 'Le télétravail réduit les déplacements quotidiens' ],
	[ 'en', 'Education helps reduce social inequalities' ],
	[ 'fr', 'La liberté de parole est nécessaire au fonctionnement de la démocratie' ],
	[ 'en', 'Public transport is more efficient in densely populated cities' ],
];
$results = [];
// Parent starts workers simultaneously via a one-line barrier.
if ( trim( (string)fgets( STDIN ) ) !== 'go' ) {
	exit( 2 );
}
$start = hrtime( true );
for ( $i = 0; $i < (int)$count; $i++ ) {
	$due = $start + $i * (int)$interval * 1000000;
	$remaining = $due - hrtime( true );
	if ( $remaining > 0 ) {
		usleep( (int)ceil( $remaining / 1000 ) );
	}
	[ $wiki, $title ] = $queries[( $i + (int)$seed ) % count( $queries )];
	$t = hrtime( true );
	$result = $client->search( $wiki, $title );
	$results[] = [
		'status' => $result['status'],
		'ms' => ( hrtime( true ) - $t ) / 1000000,
		'count' => count( $result['candidates'] ),
	];
}
echo json_encode( $results, JSON_THROW_ON_ERROR ) . "\n";
