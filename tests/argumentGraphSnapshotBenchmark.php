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
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshotBenchmark;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
foreach ( [ GraphStore::PAGES, GraphStore::EDGES, Journal::TABLE ] as $table ) {
	check( !$db->tableExists( $table, __METHOD__ ), 'Benchmark needs fresh disposable graph tables' );
}
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( 'page' )
	->caller( __METHOD__ )->fetchField(), 'No real wiki pages in benchmark database' );
$commit();
if ( $temporaryTables ) {
	check( $db->getType() === 'mysql' && $testSocket !== null, 'Temporary trial requires isolated MariaDB harness' );
	// Real input may be of either language independently of fixture config.
	$input = fopen( $paths[0], 'rb' );
	try {
		$language = json_decode( fgets( $input ), true, 512, JSON_THROW_ON_ERROR )['language'];
	} finally {
		fclose( $input );
	}
	$summary = GraphSnapshotBenchmark::temporary( $services->getMainConfig(), $paths, $limit, $language, 0 );
} else {
	$started = hrtime( true );
	foreach ( [ 'page', 'edge', 'change' ] as $table ) {
		$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
	}
	$commit();
	$summary = GraphSnapshotBenchmark::measurePrepared( $db, $paths, $limit, $commit, $started );
}
echo json_encode( $summary, JSON_THROW_ON_ERROR ) . "\n";
