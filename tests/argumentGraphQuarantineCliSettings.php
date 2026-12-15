<?php

/** LocalSettings exclusively for a child of the disposable recovery CLI test. */
$fixture = getenv( 'WD_GRAPH_QUARANTINE_CLI_CONFIG' );
if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!is_string( $fixture ) || !preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/recovery-cli/config\.json$~D', $fixture ) ||
	realpath( $fixture ) !== $fixture || ( fileperms( dirname( $fixture ) ) & 0777 ) !== 0700 ||
	( fileperms( $fixture ) & 0777 ) !== 0600 || filesize( $fixture ) > 16384 ) {
	throw new RuntimeException( 'Only the private disposable recovery CLI fixture is allowed' );
}
$cfg = json_decode( file_get_contents( $fixture ), true, 32, JSON_THROW_ON_ERROR );
$socket = getenv( 'WD_TEST_MARIADB_SOCKET' );
$identity = getenv( 'WD_TEST_GRAPH_IDENTITY_USER' );
$identityReview = getenv( 'WD_TEST_GRAPH_IDENTITY_REVIEW' );
if ( !is_string( $socket ) || !str_starts_with( basename( dirname( $socket ) ), 'wikidebates-lab-' ) ||
	filetype( $socket ) !== 'socket' || $cfg['socket'] !== $socket ||
	!preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
	$identity !== 'wd_graph_' . substr( $cfg['database'], -16 ) ||
	!is_string( $identityReview ) || !preg_match( '/^[a-f0-9]{64}$/D', $identityReview ) ||
	!in_array( $cfg['language'], [ 'fr', 'en' ], true ) || $cfg['language'] !== getenv( 'WD_TEST_LANGUAGE' ) ) {
	throw new RuntimeException( 'Invalid isolated recovery CLI database or identity' );
}
$probe = new mysqli( 'localhost', 'root', '', $cfg['database'], 0, $socket );
if ( (int)$probe->query( 'SELECT @@skip_networking' )->fetch_row()[0] !== 1 ) {
	throw new RuntimeException( 'Recovery CLI requires a socket-only server' );
}
$probe->close();

$wgServer = 'https://example.test';
$wgScriptPath = '/w';
$wgArticlePath = '/wiki/$1';
$wgSitename = 'Wikidebates tests';
$wgLanguageCode = $cfg['language'];
$wgDBtype = 'mysql';
$wgDBserver = 'localhost:' . $socket;
$wgDBuser = $identity;
$wgDBpassword = '';
$wgDBname = $cfg['database'];
$wgDBprefix = '';
$wgSecretKey = 'isolated-wikidebates-tests';
$wgCacheDirectory = dirname( $fixture );
$wgMainCacheType = CACHE_NONE;
$wgMessageCacheType = CACHE_NONE;
$wgParserCacheType = CACHE_NONE;
$wgUseDatabaseMessages = false;
$wgJobRunRate = 0;
$wgEnableParserLimitReporting = true;
$wgWikidebatesNativeGraphReadReview = $cfg['review'] ?? false;
$wgWikidebatesNativeGraphScopedReadContract = $cfg['contract'] ?? false;
$wgWikidebatesNativeGraphDependencyIdentityReview = $identityReview;
$wgShowExceptionDetails = true;
wfLoadSkin( 'Vector' );
wfLoadExtension( 'Wikidebates', dirname( __DIR__ ) . '/extension.json' );
