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
$launcherFixture = ( $cfg['launcher_fixture'] ?? false ) === true;
if ( $launcherFixture && ( getenv( 'GITHUB_ACTIONS' ) !== 'true' || getenv( 'CI' ) !== 'true' ||
	!preg_match( '~^/tmp/wikidebates-lab-[A-Za-z0-9]{8}/mariadb\.sock$~D', (string)$socket ) ) ) {
	throw new RuntimeException( 'Bilingual direct identity is restricted to the disposable CI server' );
}
$identity = $launcherFixture ? 'root' : getenv( 'WD_TEST_GRAPH_IDENTITY_USER' );
$identityReview = $launcherFixture ? false : getenv( 'WD_TEST_GRAPH_IDENTITY_REVIEW' );
if ( !is_string( $socket ) || !str_starts_with( basename( dirname( $socket ) ), 'wikidebates-lab-' ) ||
	filetype( $socket ) !== 'socket' || $cfg['socket'] !== $socket ||
	!preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
	( !$launcherFixture && ( $identity !== 'wd_graph_' . substr( $cfg['database'], -16 ) ||
		!is_string( $identityReview ) || !preg_match( '/^[a-f0-9]{64}$/D', $identityReview ) ) ) ||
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
$wgParserCacheExpireTime = 86400;
$wgUseDatabaseMessages = false;
$wgJobRunRate = 0;
$wgEnableParserLimitReporting = true;
$wgWikidebatesNativeGraphReadReview = $cfg['review'] ?? false;
if ( $launcherFixture && is_array( $wgWikidebatesNativeGraphReadReview ) ) {
	// Bind the actual configured review file, exactly as the production
	// companion expects; do not manufacture a matching preflight report.
	$reviewPath = dirname( $fixture ) . '/review.json';
	if ( realpath( $reviewPath ) !== $reviewPath || ( fileperms( $reviewPath ) & 0777 ) !== 0600 ||
		json_decode( file_get_contents( $reviewPath ), true, 32, JSON_THROW_ON_ERROR ) !==
			$wgWikidebatesNativeGraphReadReview ) {
		throw new RuntimeException( 'Unexpected shared fixture review' );
	}
	$wgWikidebatesNativeGraphReadReview = json_decode( file_get_contents( $reviewPath ), true, 32, JSON_THROW_ON_ERROR );
	define( 'WD_GRAPH_READ_REVIEW_SOURCE_SHA256', hash( 'sha256', $reviewPath ) );
}
$wgWikidebatesNativeGraphScopedReadContract = $cfg['contract'] ?? false;
if ( ( $cfg['ordinary_launcher_fixture'] ?? false ) === true ) {
	$wgWikidebatesNativeGraphParentFileRetention = true;
	$wgWikidebatesNativeGraphSemanticCacheReuse = false;
}

// Deliberate unrelated cache-configuration drift for the real semantic maintenance test.
if ( ( $cfg['semantic_maintenance'] ?? false ) === true ) {
	$wgWikidebatesNativeGraphCacheReuse = true;
	$wgWikidebatesNativeGraphSemanticCacheReuse = true;
	$wgParserCacheExpireTime = 234567;
}
$wgWikidebatesNativeGraphDependencyIdentityReview = $identityReview;
$wgShowExceptionDetails = true;
wfLoadSkin( 'Vector' );
wfLoadExtension( 'Wikidebates', dirname( __DIR__ ) . '/extension.json' );
