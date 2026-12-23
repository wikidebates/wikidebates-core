<?php

// Real PHP client, private Unix socket only; no MediaWiki bootstrap or writes.
require_once __DIR__ . '/../src/SemanticSearchClient.php';

use MediaWiki\Extension\Wikidebates\SemanticSearchClient;

if ( $argc !== 8 ) {
	exit( 2 );
}
[ , $socket, $timeout, $count, $interval, $seed, $mode, $stagger ] = $argv;
$timeout = (int)$timeout;
$count = (int)$count;
$interval = (int)$interval;
$seed = (int)$seed;
$stagger = (int)$stagger;
if ( !in_array( $mode, [ 'search', 'native-search', 'mixed' ], true ) ||
	$timeout !== 150 || $count < 1 || $count > 24 ||
	$interval < 0 || $interval > 1000 || $seed < 0 || $seed > 3 ||
	$stagger < 0 || $stagger > 100 ) {
	exit( 2 );
}
$client = new SemanticSearchClient( $socket, $timeout );
$queries = [
	'search' => [
		'fr' => [
			'Le revenu universel améliore les conditions de travail',
			'Le télétravail réduit les déplacements quotidiens',
			'Les enfants devraient participer aux décisions qui les concernent',
			'La liberté de parole est nécessaire au fonctionnement de la démocratie',
		],
		'en' => [
			'Universal basic income improves working conditions',
			'Renewable energy reduces dependence on fossil fuels',
			'Education helps reduce social inequalities',
			'Public transport is more efficient in densely populated cities',
		],
	],
	'native-search' => [
		'fr' => [
			'Les prisons devraient-elles disparaître ?',
			'La police doit-elle être abolie ?',
			'Le cannabis doit-il être légalement accessible ?',
			'Une taxe carbone est-elle souhaitable ?',
		],
		'en' => [
			'Should teenagers be kept off social networks?',
			'Should voting be compulsory?',
			'Is democracy superior to other political systems?',
			'Should governments pay everyone a guaranteed income?',
		],
	],
];
$combos = [
	[ 'fr', 'search' ], [ 'en', 'native-search' ],
	[ 'en', 'search' ], [ 'fr', 'native-search' ],
];
if ( trim( (string)fgets( STDIN ) ) !== 'go' ) {
	exit( 2 );
}
$rows = [];
$start = hrtime( true ) + $seed * $stagger * 1000000;
for ( $i = 0; $i < $count; $i++ ) {
	$due = $start + $i * $interval * 1000000;
	$remaining = $due - hrtime( true );
	if ( $remaining > 0 ) {
		usleep( (int)ceil( $remaining / 1000 ) );
	}
	if ( $mode === 'mixed' ) {
		[ $wiki, $action ] = $combos[( $i + $seed ) % 4];
	} else {
		$wiki = ( $i + $seed ) % 2 === 0 ? 'fr' : 'en';
		$action = $mode;
	}
	$titles = $queries[$action][$wiki];
	$title = $titles[( intdiv( $i, 2 ) + $seed ) % count( $titles )];
	$t = hrtime( true );
	$result = $action === 'search' ? $client->search( $wiki, $title, 20 ) :
		$client->searchNative( $wiki, $title, 20 );
	$ms = ( hrtime( true ) - $t ) / 1000000;
	$argumentStatus = $result['status'];
	$debateStatus = $action === 'native-search' ? $result['debate_status'] : null;
	$status = $argumentStatus;
	if ( $status === 'ok' && $debateStatus !== null && $debateStatus !== 'ok' ) {
		$status = 'debate_' . $debateStatus;
	}
	if ( $status === 'ok' && ( !$result['candidates'] ||
		( $action === 'native-search' && ( count( $result['results'] ) !== 3 ||
			in_array( [], $result['results'], true ) ) ) ) ) {
		$status = 'empty_index';
	}
	$rows[] = [
		'worker' => $seed, 'iteration' => $i, 'wiki' => $wiki,
		'action' => $action, 'status' => $status,
		'argument_status' => $argumentStatus, 'debate_status' => $debateStatus,
		'ms' => $ms, 'lateness_ms' => max( 0, ( $t - $due ) / 1000000 ),
		'count' => count( $result['candidates'] ),
	];
	// A refused request is expected; unexpected failures stop this worker.
	if ( !in_array( $status, [ 'ok', 'busy' ], true ) ) {
		break;
	}
}
echo json_encode( $rows, JSON_THROW_ON_ERROR ) . "\n";
