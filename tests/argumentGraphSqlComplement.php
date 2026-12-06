<?php

/**
 * Disposable MariaDB experiment ONLY. No runtime or maintenance installer.
 *
 * Supplement the experimental pre-commit PHP hooks with transactional
 * capture of page identity/current revision and existing revision changes.
 * This deliberately does not claim coverage of every table or operation.
 */
function installGraphSqlComplement( string $socket, string $database, bool $dirtyOnly = false ): void {
	checkIsolatedSocket( $socket );
	if ( !preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $database ) ) {
		throw new RuntimeException( 'Expected the disposable graph test database' );
	}
	$connection = new mysqli( 'localhost', 'root', '', $database, 0, $socket );
	$actual = $connection->query( 'SELECT DATABASE() AS db' )->fetch_assoc()['db'];
	same( $database, $actual, 'Trigger experiment database identity' );
	$control = $connection->query( "SELECT COUNT(*) AS n FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" )->fetch_assoc();
	same( 1, (int)$control['n'], 'Experimental journal already initialized' );

	foreach ( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture::complement( $dirtyOnly ) as $name => $definition ) {
		check( $connection->query(
			\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture::statement( $name, $definition )
		) === true, 'Install disposable complement trigger ' . $name );
	}
	$connection->close();
}
