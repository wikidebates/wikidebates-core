<?php

/** Run real maintenance entrypoints only against the guarded disposable fixture. */
$state = getenv( 'WD_GRAPH_HTTP_STATE' );
if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!is_string( $state ) || !preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state ) ||
	realpath( $state ) !== $state ) {
	throw new RuntimeException( 'Not a guarded disposable CLI fixture' );
}
$cfg = json_decode( file_get_contents( $state . '/config.json' ), true, 32, JSON_THROW_ON_ERROR );
if ( !preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
	!str_starts_with( basename( dirname( $cfg['socket'] ) ), 'wikidebates-lab-' ) ||
	filetype( $cfg['socket'] ) !== 'socket' ||
	!in_array( $cfg['language'], [ 'fr', 'en' ], true ) ||
	!preg_match( '~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $cfg['origin'] ) ||
	!is_file( $cfg['install'] . '/maintenance/run.php' ) ||
	realpath( $cfg['install'] . '/extensions/Wikidebates' ) !== realpath( dirname( __DIR__ ) ) ||
	!in_array( $argv[1] ?? '', [ 'Wikidebates:prepareVectorViewCache',
		'MinervaFileCache:prewarm', 'Wikidebates:prepareReadingCache' ], true ) ||
	count( $argv ) < 3 || !preg_match( '/^--page-id=[1-9][0-9]*$/D', $argv[2] ) ) {
	throw new RuntimeException( 'Invalid disposable CLI fixture or command' );
}
// No caller-controlled settings, wiki selection, or arbitrary scripts.
foreach ( array_slice( $argv, 3 ) as $arg ) {
	if ( !in_array( $arg, [ '--json', '--device=android', '--device=iphone', '--skip-valid' ], true ) ) {
		throw new RuntimeException( 'Unapproved fixture maintenance option' );
	}
}
define( 'MW_INSTALL_PATH', $cfg['install'] );
define( 'MW_CONFIG_CALLBACK', 'wdGraphHttpSettings' );
putenv( 'MW_INSTALL_PATH=' . $cfg['install'] );
require_once __DIR__ . '/argumentGraphHttpSettings.php';
// A readable fixture config path prevents the ordinary runner from entering
// no-LocalSettings mode; the callback above supplies the actual settings.
$argv[] = '--conf=' . __DIR__ . '/argumentGraphHttpSettings.php';
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = count( $argv );
// Failure diagnostics stay within the synthetic fixture. Inspect the same
// lookup after the real command (never change the command's acceptance).
register_shutdown_function( static function () use ( $state, $argv ): void {
	try {
		$s = \MediaWiki\MediaWikiServices::getInstance();
		$c = $s->getMainConfig();
		$id = (int)substr( $argv[2], strlen( '--page-id=' ) );
		$title = \MediaWiki\Title\Title::newFromID( $id );
		if ( !$title ) { return; }
		$i = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $title );
		$contract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::configuredContract( $c->get( 'LanguageCode' ) );
		$env = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::environmentDigest( $c );
		$review = $c->get( 'WikidebatesNativeGraphHtmlProfileReview' );
		$skin = $argv[1] === 'MinervaFileCache:prewarm' ? 'minerva' : $c->get( 'DefaultSkin' );
		$ua = $skin === 'minerva' ?
			\MediaWiki\Extension\MinervaFileCache\Prewarm::userAgent( in_array( '--device=iphone', $argv, true ) ? 'iphone' : 'android' ) :
			\MediaWiki\Extension\Wikidebates\Reading\VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$exact = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::prewarmVariant(
			$title->getFullURL(), $c->get( 'Server' ), $c->get( 'LanguageCode' ), $skin, $ua );
		$profile = $exact !== null && $contract !== null ?
			\MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::forPrewarm( $c, $title, $skin, $contract, $exact ) : null;
		$store = \MediaWiki\Extension\MinervaFileCache\Hooks::store( $c );
		$identity = $i ? [ 'format' => \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::FORMAT,
			'pageid' => $i['pageId'], 'revision' => $i['revisionId'], 'touched' => $i['touched'],
			'epoch' => (string)$c->get( 'MinervaFileCacheEpoch' ), 'coreEpoch' => $c->get( 'CacheEpoch' ),
			'contract' => $contract, 'skin' => $skin ] : null;
		$entry = $profile !== null && $identity !== null ?
			$store->readIfPresent( $title->getPrefixedDBkey(), $profile, $identity )['entry'] : null;
		$local = $i && \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::prewarmLocalHit(
			$title, $i['pageId'], $i['revisionId'], $i['touched'], $skin, $title->getFullURL(), $ua );
		$parts = [];
		foreach ( [ 'LanguageCode', 'DefaultSkin', 'DefaultUserOptions', 'PageLanguageUseDB',
			'MFAutodetectMobileView', 'MFMobileHeader', 'MFShowMobileViewToTablets', 'MFEnableBeta',
			'MFAdvancedMobileContributions', 'CSPHeader', 'CSPReportOnlyHeader' ] as $name ) {
			$parts[$name] = hash( 'sha256', json_encode( $c->get( $name ), JSON_THROW_ON_ERROR ) );
		}
		fwrite( STDERR, 'WD_CLI_DIAG ' . json_encode( [ 'command' => $argv[1],
			'wiki' => \MediaWiki\WikiMap\WikiMap::getCurrentWikiId(), 'environment_matches' => $env === ( $review['environment_sha256'] ?? null ),
			'parts' => $parts, 'contract_matches' => $contract === ( $review['graph_contract'] ?? null ),
			'profile_key' => $profile !== null ? hash( 'sha256', $profile ) : null,
			'identity' => $identity, 'entry' => $entry !== null, 'local' => (bool)$local,
			'url' => $title->getFullURL(), 'page_language' => $title->getPageLanguage()->getCode() ], JSON_THROW_ON_ERROR ) . "\n" );
	} catch ( \Throwable $e ) {
		fwrite( STDERR, 'WD_CLI_DIAG_ERROR ' . get_class( $e ) . ': ' . $e->getMessage() . "\n" );
	}
} );
require $cfg['install'] . '/maintenance/run.php';
