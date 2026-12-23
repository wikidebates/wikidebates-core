<?php

/** Standalone graph-only SQLite loader. No MediaWiki bootstrap or DB credentials. */
if ( PHP_SAPI !== 'cli' || $argc !== 3 ) {
	fwrite( STDERR, "Usage: php maintenance/LoadArgumentGraphSnapshot.php /absolute/input.jsonl /absolute/new.sqlite\n" );
	exit( 2 );
}
require_once dirname( __DIR__ ) . '/debatephp/src/ArgumentMapProjection.php';
foreach ( [ 'GraphStore', 'GraphCandidate', 'RelationRows', 'GraphSnapshot' ] as $class ) {
	require_once dirname( __DIR__ ) . "/src/ArgumentGraph/$class.php";
}
try {
	$result = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot::loadSqlite( $argv[1], $argv[2] );
	echo json_encode( $result, JSON_THROW_ON_ERROR ) . "\n";
} catch ( Throwable $e ) {
	// No record contents, titles, filenames or SQL values in diagnostics.
	fwrite( STDERR, 'Unable to load graph snapshot (' . get_class( $e ) . ").\n" );
	exit( 1 );
}
