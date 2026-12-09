<?php

/** Router for the disposable graph fixture; never a production entry point. */
$state = getenv( 'WD_GRAPH_HTTP_STATE' );
if ( PHP_SAPI !== 'cli-server' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!is_string( $state ) || !preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state ) ||
	( $_SERVER['REMOTE_ADDR'] ?? '' ) !== '127.0.0.1' ) {
	http_response_code( 403 );
	exit;
}
$cfg = json_decode( file_get_contents( $state . '/config.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( !preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
	!str_starts_with( basename( dirname( $cfg['socket'] ) ), 'wikidebates-lab-' ) ||
	filetype( $cfg['socket'] ) !== 'socket' ||
	!in_array( $cfg['language'], [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Not a marked private fixture' );
}
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( $path === '/ready' ) { echo 'WD_GRAPH_HTTP_READY'; return; }
if ( !in_array( $path, [ '/index.php', '/api.php' ], true ) ) { http_response_code( 404 ); return; }
define( 'MW_INSTALL_PATH', $cfg['install'] );
define( 'MW_CONFIG_CALLBACK', 'wdGraphHttpSettings' );
$_SERVER['SCRIPT_NAME'] = $path;
$_SERVER['PHP_SELF'] = $path;
if ( $path === '/api.php' ) {
	// Disposable server only. Measure before MW bootstrap through the first
	// shutdown callback, separately from client HTTP wall time. Do not retain
	// request URLs, response text, SQL, or timings from production.
	$started = hrtime( true );
	$usage = static function (): int {
		$r = getrusage();
		return 1000000 * ( $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] ) +
			$r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
	};
	$cpu = $usage();
	register_shutdown_function( static function () use ( $state, $started, $usage, $cpu ) {
		file_put_contents( $state . '/api-resources.json', json_encode( [
			'wall_ms' => ( hrtime( true ) - $started ) / 1e6,
			'cpu_us' => $usage() - $cpu,
			'peak_bytes' => memory_get_peak_usage( true ),
		], JSON_THROW_ON_ERROR ) );
	} );
}

function wdGraphHttpSettings( $settings ): void {
	global $state, $cfg;
	$settings->overrideConfigValues( [
		'Server' => $cfg['origin'], 'ScriptPath' => '', 'ArticlePath' => '/index.php?title=$1',
		'Sitename' => $cfg['sitename'], 'LanguageCode' => $cfg['language'],
		'MetaNamespace' => $cfg['meta_namespace'], 'MetaNamespaceTalk' => $cfg['meta_namespace_talk'],
		'DBtype' => 'mysql', 'DBserver' => 'localhost:' . $cfg['socket'],
		'DBuser' => 'root', 'DBpassword' => '', 'DBname' => $cfg['database'],
		'SecretKey' => 'disposable-reviewed-graph-http-only', 'CacheDirectory' => $state . '/cache',
		'MainCacheType' => CACHE_NONE, 'MessageCacheType' => CACHE_DB, 'ParserCacheType' => CACHE_DB,
		'SessionCacheType' => CACHE_DB, 'CachePrefix' => 'wd-graph-http-' . $cfg['database'] .
			( is_file( $state . '/chronology-cold' ) ? '-chronology-cold' : '' ),
		// Request-local non-SQL stash only for this single-primary diagnostic.
		// It exercises native cookie emission, not cross-request replication consistency.
		'MicroStashType' => is_file( $state . '/chronology-cold' ) ? CACHE_HASH : CACHE_ANYTHING,
		// A configured but unused external cluster must close the exception.
		'ExternalServers' => is_file( $state . '/chronology-external-cluster' ) ? [
			'wd_fixture_external' => [ [
				'host' => 'localhost:' . $cfg['socket'], 'dbname' => $cfg['database'],
				'user' => 'root', 'password' => '', 'type' => 'mysql', 'load' => 0,
			] ],
		] : [],
		'UseFileCache' => true, 'FileCacheDirectory' => $state . '/legacy', 'FileCacheDepth' => 0,
		'UseGzip' => false, 'DisableOutputCompression' => true, 'DefaultSkin' => 'vector',
		'CacheEpoch' => '20200101000000', 'JobRunRate' => 0,
		// MW intentionally marks responses as substitutes if database messages
		// are disabled. The baseline must exercise normal cacheable rendering.
		'UseDatabaseMessages' => !is_file( $state . '/veto-messages' ),
		'ShowExceptionDetails' => true,
		'DebugLogGroups' => [
			'WikidebatesReading' => $state . '/reading-debug.log',
			'exception' => $state . '/exception-debug.log',
			'WikidebatesGraphMove' => $state . '/move-readiness.log',
		],
		'WikidebatesNativeGraphReadReview' => $cfg['review'],
		'WikidebatesNativeGraphCacheReuse' => true,
		'WikidebatesNativeGraphHtmlCacheReuse' => !is_file( $state . '/disable-html' ),
		'WikidebatesReadingFragments' => true, 'WikidebatesReadingCacheDirectory' => $state . '/reading',
		'WikidebatesCachePreparationDirectory' => dirname( $state ),
		'WikidebatesReadingReviewedCookieNames' => is_file( $state . '/allow-reading-cookies' )
			? [ 'cf_clearance', '_ga', '_ga_TEST123' ] : [],
		'CacheVaryCookies' => is_file( $state . '/vary-reading-cookie' ) ? [ '_ga' ] :
			( is_file( $state . '/vary-chronology-cookie' ) ? [ 'cpPosIndex' ] : [] ),
		'MinervaFileCacheEnabled' => true, 'MinervaFileCacheDirectory' => $state . '/html',
		'MinervaFileCacheEpoch' => is_file( $state . '/rotate-domain' ) ? '2' : '1',
		'MinervaFileCacheTTL' => 0, 'MinervaFileCacheDebugHeaders' => true,
		'Hooks' => [
			// A test-only probe records the result of the same admission used by
			// maintenance, before the independent ordinary HTTP cache path runs.
			'BeforeInitialize' => [ static function ( $title, $unused, $out, $user, $request ) use ( $state, $cfg ) {
				// Exercise the real MovePage hook in an actual web response.
				// This route exists only on the guarded loopback disposable
				// fixture above; no production test action or authorization.
				if ( $request->getHeader( 'X-WD-Test-Move' ) === 'run' ) {
					// The canonical internal special page name is Blankpage
					// (not its English alias BlankPage). Check it explicitly
					// so an alias mismatch cannot become a silent no-op.
					if ( !$request->wasPosted() || !$title->isSpecial( 'Blankpage' ) ||
						!is_file( $state . '/move-request.json' ) ) {
						throw new RuntimeException( 'Invalid disposable HTTP move request' );
					}
					file_put_contents( $state . '/move-fixture.log', "move-request-received\n", FILE_APPEND );
					$move = json_decode( file_get_contents( $state . '/move-request.json' ),
						true, 512, JSON_THROW_ON_ERROR );
					unlink( $state . '/move-request.json' );
					$services = \MediaWiki\MediaWikiServices::getInstance();
					$actor = $services->getUserFactory()->newFromId( $move['actor'] );
					$from = \MediaWiki\Title\Title::newFromText( $move['from'] );
					$to = \MediaWiki\Title\Title::newFromText( $move['to'] );
					if ( !$actor->getId() || !$from || !$to ||
						!$services->getMovePageFactory()->newMovePage( $from, $to )
							->move( $actor, 'HTTP fixture capitalization move', true )->isOK() ) {
						throw new RuntimeException( 'Disposable HTTP move failed' );
					}
					file_put_contents( $state . '/move-fixture.log', "move-returned-success\n", FILE_APPEND );
				}
				if ( $request->getHeader( 'X-WD-Test-Coverage-Probe' ) === '1' ) {
					require_once dirname( __DIR__ ) . '/maintenance/ReviewedCacheCoverage.php';
					ReviewedCacheCoverage::verifyRelease();
					$inventory = static function () use ( $state ): array {
						$files = [];
						foreach ( [ 'html', 'reading' ] as $dir ) {
							$it = new RecursiveIteratorIterator(
								new RecursiveDirectoryIterator( $state . '/' . $dir, FilesystemIterator::SKIP_DOTS ),
								RecursiveIteratorIterator::SELF_FIRST );
							foreach ( $it as $file ) {
								$files[$file->getPathname()] = $file->isDir() ? 'directory' :
									hash_file( 'sha256', $file->getPathname() );
							}
						}
						ksort( $files );
						return $files;
					};
					$before = $inventory();
					$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $title );
					if ( $identity === null ) { throw new RuntimeException( 'Missing public audit fixture' ); }
					$observed = ReviewedCacheCoverage::observe( $title, $identity, true );
					if ( $inventory() !== $before ) { throw new RuntimeException( 'Coverage probe changed target cache' ); }
					file_put_contents( $state . '/coverage-probe.json', json_encode( $observed, JSON_THROW_ON_ERROR ) );
				}
				$reading = $request->getHeader( 'X-WD-Test-Reading-Probe' );
				if ( $reading === 'prepare' || $reading === 'read' ) {
					$context = new \MediaWiki\Context\RequestContext();
					$context->setTitle( $title );
					$services = \MediaWiki\MediaWikiServices::getInstance();
					$context->setUser( $services->getUserFactory()->newAnonymous() );
					$context->setLanguage( $services->getContentLanguage() );
					$context->setRequest( new class( [ 'action' => 'wikidebatesreading' ] ) extends \MediaWiki\Request\FauxRequest {
						public function getProtocol() {
							return parse_url( \MediaWiki\MediaWikiServices::getInstance()->getMainConfig()->get( 'Server' ),
								PHP_URL_SCHEME ) ?: 'http';
						}
					} );
					$preparation = [];
					\MediaWiki\Extension\Wikidebates\Reading\ReadingHooks::$warming = $reading === 'prepare';
					try {
						$result = \MediaWiki\Extension\Wikidebates\Reading\FragmentService::read(
							$context, $title->getPrefixedText(), 'vector', null, $preparation, $reading === 'read'
						);
						file_put_contents( $state . '/reading-probe.json', json_encode(
							[ 'preparation' => $preparation, 'result' => $result ], JSON_THROW_ON_ERROR
						) );
					} finally { \MediaWiki\Extension\Wikidebates\Reading\ReadingHooks::$warming = false; }
				}
				$skin = $request->getHeader( 'X-WD-Test-Local-Probe' );
				if ( !in_array( $skin, [ 'vector', 'minerva' ], true ) ) { return; }
				$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $title );
				$hit = $identity !== null && \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::prewarmLocalHit(
					$title, $identity['pageId'], $identity['revisionId'], $identity['touched'], $skin,
					$title->getFullURL(), (string)$request->getHeader( 'User-Agent' )
				);
				file_put_contents( $state . '/local-probe.json', json_encode( $hit, JSON_THROW_ON_ERROR ) );
			} ],
			'getUserPermissionsErrors' => [ static function ( $title, $user, $action, &$result ) use ( $state, $cfg ) {
				if ( $action === 'read' && !$user->isRegistered() && $title->getNamespace() === NS_MAIN &&
					$title->getDBkey() === $cfg['denied'] && is_file( $state . '/deny-parent' ) ) {
					$result = 'badaccess-group0';
					return false;
				}
			} ],
			'OutputPageParserOutput' => [ static function ( $out, $po ) use ( $state ) {
				$proof = $po->getExtensionData( 'wikidebates-graph-render-cache-v1' );
				file_put_contents( $state . '/proof-debug.log', json_encode( [
					'revision' => $po->getCacheRevisionId(), 'expiry' => $po->getCacheExpiry(),
					'cacheable' => $po->isCacheable(), 'proof' => $proof,
					'candidate' => \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::candidate( $out ),
				], JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND );
			} ],
			'IsFileCacheable' => [ static function ( $article ) use ( $state ) {
				return is_file( $state . '/veto-eligibility' ) ? false : null;
			} ],
			'BeforePageDisplay' => [ static function ( $out, $skin ) use ( $state ) {
				if ( is_file( $state . '/veto-output' ) ) {
					$out->disableClientCache();
				}
				if ( is_file( $state . '/chronology-extra-cookie' ) ) {
					setcookie( 'wd_fixture_other', 'fixture', time() + 10 );
				}
				if ( is_file( $state . '/chronology-fake-cookie' ) ) {
					setcookie( 'cpPosIndex', '1@' . time() . '#' . str_repeat( 'a', 32 ), time() + 10 );
				}
				if ( is_file( $state . '/chronology-body-marker' ) ) {
					$marker = \MediaWiki\MediaWikiServices::getInstance()->getChronologyProtector()->getClientId();
					$out->addHTML( '<span>' . htmlspecialchars( $marker ) . '</span>' );
				}
				file_put_contents( $state . '/renders.log', $skin->getSkinName() . "\n", FILE_APPEND );
			} ],
		],
	] );
	wfLoadSkin( 'Vector' );
	wfLoadSkin( 'MinervaNeue' );
	wfLoadExtension( 'MobileFrontend' );
	wfLoadExtension( 'MinervaFileCache' );
	wfLoadExtension( 'Wikidebates', dirname( __DIR__ ) . '/extension.json' );
}
require $cfg['install'] . $path;
