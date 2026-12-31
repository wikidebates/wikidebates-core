<?php

/** Router for the disposable graph fixture; never a production entry point. */
$state = getenv( 'WD_GRAPH_HTTP_STATE' );
$matchedFpm = PHP_SAPI === 'fpm-fcgi' && getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1' &&
	getenv( 'CI' ) === 'true' && getenv( 'GITHUB_ACTIONS' ) === 'true' &&
	getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1';
if ( ( PHP_SAPI !== 'cli-server' && !$matchedFpm ) || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!is_string( $state ) || !preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state ) ||
	( $_SERVER['REMOTE_ADDR'] ?? '' ) !== '127.0.0.1' ) {
	http_response_code( 403 );
	exit;
}
$cfg = json_decode( file_get_contents( $state . '/config.json' ), true, 512, JSON_THROW_ON_ERROR );
require_once __DIR__ . '/argumentGraphHttpFixtureIdentity.php';
if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
	!str_starts_with( basename( dirname( $cfg['socket'] ) ), 'wikidebates-lab-' ) ||
	filetype( $cfg['socket'] ) !== 'socket' ||
	!in_array( $cfg['language'], [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Not a marked private fixture' );
}
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( $matchedFpm && ( !isset( $cfg['fixture_matched_http_cache'] ) ||
	!preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
	!in_array( $path, [ '/ready', '/index.php' ], true ) ||
	!function_exists( 'opcache_get_status' ) || empty( opcache_get_status( false )['opcache_enabled'] ) ||
	!class_exists( \Redis::class ) ) ) {
	throw new RuntimeException( 'Matched FPM requires private fixture, active OPcache and Redis extension' );
}
if ( $path === '/ready' ) { echo $matchedFpm ? 'WD_GRAPH_FPM_OPCACHE_READY' : 'WD_GRAPH_HTTP_READY'; return; }
if ( getenv( 'WD_GRAPH_MATCHED_HTTP_PARALLEL' ) === '1' ) {
	// Accept only tagged loopback requests in the existing isolated matched
	// comparison. Never record titles, cookies, HTML or production traffic.
	$id = $_SERVER['HTTP_X_WD_LAB_REQUEST'] ?? '';
	if ( getenv( 'CI' ) !== 'true' || getenv( 'GITHUB_ACTIONS' ) !== 'true' ||
		getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) !== '1' ||
		!preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
		$path !== '/index.php' || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' ||
		!preg_match( '/^(single|transitive|stress|public)-(vector|minerva)-(startup|probe|warmup|2|4|8)-[0-4]-[0-7]$/D', $id ) ) {
		throw new RuntimeException( 'Only isolated matched parallel request IDs are accepted' );
	}
	$start = hrtime( true );
	$cpu = static function (): int {
		$r = getrusage();
		return 1000000 * ( $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] ) +
			$r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
	};
	$before = $cpu();
	register_shutdown_function( static function () use ( $state, $id, $start, $cpu, $before ) {
		file_put_contents( $state . '/matched-parallel.jsonl', json_encode( [
			'id' => $id, 'pid' => getmypid(), 'start_ns' => $start, 'end_ns' => hrtime( true ),
			'cpu_us' => $cpu() - $before,
		], JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND | LOCK_EX );
	} );
}
// A browser route interceptor disables the HTTP cache and can add
// Cache-Control: no-cache to the authenticated negotiation itself. Inject
// the failure at the disposable origin instead, leaving Chromium's actual
// successful request headers and native MediaWiki behavior unchanged.
$observeReading = $path === '/api.php' && getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
	getenv('WD_TEST_READING_REAL_BROWSER') === '1' &&
	is_file($state . '/reading-browser-observe') &&
	($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
	($_GET['action'] ?? null) === 'wikidebatesreading' &&
	($_GET['page'] ?? null) === 'WD native recent B child';
$blockPublic = $observeReading && is_file($state . '/reading-browser-public-blocked') &&
	($_GET['useskin'] ?? null) === 'vector' && !isset($_GET['publicfill']) &&
	empty($_SERVER['HTTP_COOKIE']) && empty($_SERVER['HTTP_AUTHORIZATION']);
if ($observeReading) {
	// Observe the actual wire headers at the origin, not DevTools'
	// asynchronous extra-info event. Never record cookie values or HTML.
	$facts = [
		'method' => 'GET', 'publicfill' => $_GET['publicfill'] ?? null,
		'skin' => $_GET['useskin'] ?? null, 'cookie' => !empty($_SERVER['HTTP_COOKIE']),
		'authorization' => !empty($_SERVER['HTTP_AUTHORIZATION']),
		'noCache' => preg_match('/no-cache|no-store/i', $_SERVER['HTTP_CACHE_CONTROL'] ?? '') === 1,
		'blocked' => $blockPublic
	];
	file_put_contents($state . '/reading-browser-transport.jsonl', json_encode($facts, JSON_THROW_ON_ERROR) . "\n",
		FILE_APPEND | LOCK_EX);
}
if ($blockPublic) {
	$body = 'WD disposable public producer unavailable';
	http_response_code(503);
	header('Cache-Control: private, no-store');
	header('Content-Type: text/plain; charset=UTF-8');
	header('Content-Length: ' . strlen($body));
	echo $body;
	return;
}
// ResourceLoader is needed only for the actual Chromium test. Use the
// native fixed load.php entrypoint, not arbitrary source paths or fixtures.
$entrypoints = [ '/index.php', '/api.php' ];
if (getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
	getenv('WD_TEST_READING_REAL_BROWSER') === '1') {
	$entrypoints[] = '/load.php';
}
if (!in_array($path, $entrypoints, true)) { http_response_code(404); return; }
define( 'MW_INSTALL_PATH', $cfg['install'] );
// Use the very same readable configuration file as maintenance --conf.
// MediaWiki derives CacheEpoch from its mtime when invalidation on settings
// changes is enabled. The two processes must not use different epochs.
define( 'MW_CONFIG_FILE', __DIR__ . '/argumentGraphHttpSettings.php' );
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

require_once __DIR__ . '/argumentGraphHttpSettings.php';
require $cfg['install'] . $path;
