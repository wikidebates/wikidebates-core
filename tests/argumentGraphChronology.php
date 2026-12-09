<?php

/** Separate disposable HTTP fixture for native chronology response handling. */
if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	getenv( 'WD_TEST_GRAPH_HTTP' ) !== '1' || getenv( 'WD_TEST_GRAPH_CACHE_REUSE' ) !== '1' ) {
	throw new RuntimeException( 'Native chronology regression requires the isolated HTTP lab' );
}
putenv( 'WD_TEST_CHRONOLOGY_COLD=1' );
putenv( 'WD_TEST_TARGETED_REPLAY=0' );
require __DIR__ . '/argumentGraphRecentDebates.php';
