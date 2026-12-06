<?php

/**
 * Additional, disposable-only negative-control experiment. An in-place
 * change of supposedly immutable revision content must NOT be treated as
 * an ordinary page edit: revision/blob/parser caches can retain old data.
 * The global dirty marker is deliberately not drained by targeted repair.
 */
function installGraphSqlQuarantine( string $socket, string $database ): void {
	checkIsolatedSocket( $socket );
	if ( !preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $database ) ) {
		throw new RuntimeException( 'Expected a disposable graph database' );
	}
	$conn = new mysqli( 'localhost', 'root', '', $database, 0, $socket );
	same( $database, $conn->query( 'SELECT DATABASE() AS db' )->fetch_assoc()['db'], 'Fixture identity' );
	$control = $conn->query( "SELECT COUNT(*) AS n FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" )->fetch_assoc();
	same( 1, (int)$control['n'], 'Experimental journal exists' );
	foreach ( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture::quarantine() as $name => $definition ) {
		check( $conn->query(
			\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture::statement( $name, $definition )
		) === true, 'Install disposable quarantine trigger ' . $name );
	}
	$conn->close();
}
