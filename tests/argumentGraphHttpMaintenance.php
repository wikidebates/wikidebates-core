<?php

/** Run real maintenance entrypoints only against the guarded disposable fixture. */
$state = getenv( 'WD_GRAPH_HTTP_STATE' );
if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!is_string( $state ) || !preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state ) ||
	realpath( $state ) !== $state ) {
	throw new RuntimeException( 'Not a guarded disposable CLI fixture' );
}
$cfg = json_decode( file_get_contents( $state . '/config.json' ), true, 32, JSON_THROW_ON_ERROR );
$coverage = $argv === [ $argv[0], 'coverage' ];
$localPreparation = ($argv[1] ?? null) === 'local-preparation-probe';
if ($localPreparation && (count($argv) !== 3 ||
	!preg_match('/\A--page-id=[1-9][0-9]*\z/D', $argv[2]))) {
	throw new RuntimeException('Invalid disposable local preparation probe');
}
$canonicalize = ( $argv[1] ?? null ) === 'canonicalize-fixture';
if ( $canonicalize && ( count( $argv ) !== 4 ||
	!preg_match( '/\A--after=[0-9]{1,9}\z/D', $argv[2] ) ||
	!in_array( $argv[3], [ '--preview', '--write' ], true ) ) ) {
	throw new RuntimeException( 'Invalid bounded disposable canonicalization fixture' );
}
$inventory = ($argv[1] ?? null) === 'literal-class-inventory';
if ($inventory && (getenv('CI') !== 'true' || getenv('GITHUB_ACTIONS') !== 'true' ||
	getenv('WD_TEST_LITERAL_FILE_CLASS') !== '1' || $cfg['language'] !== 'fr' || count($argv) !== 3 ||
	!preg_match('/\A--model-sha256=[a-f0-9]{64}\z/D', $argv[2]))) {
	throw new RuntimeException('Invalid disposable literal source inventory');
}
$fileEvent = ($argv[1] ?? null) === 'native-file-event';
$parentEvent = getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
	getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
	in_array($argv[3] ?? null, ['--event=parent-edit', '--event=parent-hide', '--event=parent-restore',
		'--event=message-edit', '--event=message-hide', '--event=message-hide-blocked',
		'--event=message-delete', '--event=message-delete-blocked', '--event=media-setup',
		'--event=media-old-delete', '--event=media-old-delete-blocked', '--event=media-delete',
		'--event=media-delete-blocked'], true);
$sourceCacheProbe = ($argv[1] ?? null) === 'native-source-cache-probe';
if ($sourceCacheProbe && (getenv('CI') !== 'true' || getenv('GITHUB_ACTIONS') !== 'true' ||
	getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') !== '1' || count($argv) !== 4 ||
	!in_array($argv[2], ['--mode=warm', '--mode=inspect', '--mode=cold'], true) ||
	!preg_match('/\A--actor-id=[1-9][0-9]*\z/D', $argv[3]))) {
	throw new RuntimeException('Invalid disposable native source cache probe');
}
$parserProbe = ($argv[1] ?? null) === 'parser-config-probe';
if ($parserProbe && (getenv('CI') !== 'true' || getenv('GITHUB_ACTIONS') !== 'true' ||
	getenv('WD_TEST_RENDER_CONFIG_FRESHNESS') !== '1' || count($argv) !== 3 ||
	!in_array($argv[2], ['--mode=warm', '--mode=observe'], true))) {
	throw new RuntimeException('Invalid disposable parser config probe');
}
if ($fileEvent && (getenv('WD_TEST_INDIRECT_FILE_RETENTION') !== '1' ||
	count($argv) !== 5 || !preg_match('/\A--page-id=[1-9][0-9]*\z/D', $argv[2]) ||
	(!$parentEvent && !in_array($argv[3], ['--event=purge', '--event=explicit-purge', '--event=null-save',
		'--event=save', '--event=template-edit',
		'--event=template-hide', '--event=template-restore', '--event=subject-hide',
		'--event=subject-restore', '--event=subject-delete', '--event=subject-undelete',
		'--event=subject-move', '--event=repair', '--event=subject-protect', '--event=subject-unprotect',
		'--event=subject-text-hide', '--event=subject-text-restore'], true)) ||
	!preg_match('/\A--actor-id=[1-9][0-9]*\z/D', $argv[4]))) {
	throw new RuntimeException('Invalid native file event fixture');
}
require_once __DIR__ . '/argumentGraphHttpFixtureIdentity.php';
if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
	!str_starts_with( basename( dirname( $cfg['socket'] ) ), 'wikidebates-lab-' ) ||
	filetype( $cfg['socket'] ) !== 'socket' ||
	!in_array( $cfg['language'], [ 'fr', 'en' ], true ) ||
	!preg_match( '~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $cfg['origin'] ) ||
	!is_file( $cfg['install'] . '/maintenance/run.php' ) ||
	realpath( $cfg['install'] . '/extensions/Wikidebates' ) !== realpath( dirname( __DIR__ ) ) ||
	( !$coverage && !$localPreparation && !$canonicalize && !$fileEvent && !$parserProbe && !$inventory && !$sourceCacheProbe && ( !in_array( $argv[1] ?? '', [ 'Wikidebates:prepareVectorViewCache',
		'MinervaFileCache:prewarm', 'Wikidebates:prepareReadingCache' ], true ) ||
		count( $argv ) < 3 || !preg_match( '/^--page-id=[1-9][0-9]*$/D', $argv[2] ) ) ) ) {
	throw new RuntimeException( 'Invalid disposable CLI fixture or command' );
}
// No caller-controlled settings, wiki selection, or arbitrary scripts.
foreach ( ($canonicalize || $fileEvent || $parserProbe || $inventory || $sourceCacheProbe) ? [] : array_slice( $argv, 3 ) as $arg ) {
	$mobilePacingOption = $argv[1] === 'MinervaFileCache:prewarm' &&
		in_array( $arg, ['--delay-ms=1500', '--pace-before-http'], true );
	if ( !$mobilePacingOption &&
		!in_array( $arg, [ '--json', '--device=android', '--device=iphone', '--skip-valid' ], true ) ) {
		throw new RuntimeException( 'Unapproved fixture maintenance option' );
	}
}
define( 'MW_INSTALL_PATH', $cfg['install'] );
define( 'MW_CONFIG_CALLBACK', 'wdGraphHttpSettings' );
putenv( 'MW_INSTALL_PATH=' . $cfg['install'] );
require_once __DIR__ . '/argumentGraphHttpSettings.php';
// A readable fixture config path prevents the ordinary runner from entering
// no-LocalSettings mode; the callback above supplies the actual settings.
if ( $coverage ) {
	// Fixed test entrypoint, never a caller-controlled path or script.
	define( 'WD_TEST_HTTP_COVERAGE_ENTRYPOINT', true );
	$argv[1] = __DIR__ . '/argumentGraphHttpCoverage.php';
} elseif ($localPreparation) {
	define('WD_TEST_HTTP_LOCAL_PREPARATION_ENTRYPOINT', true);
	$argv[1] = __DIR__ . '/argumentGraphHttpLocalPreparation.php';
} elseif ( $canonicalize ) {
	// Fixed script and fixture actor, exactly one candidate from the
	// private database already verified above. No caller-supplied path.
	$write = $argv[3] === '--write';
	$argv = [ $argv[0], dirname( __DIR__ ) . '/maintenance/CanonicalizeArgumentTargets.php',
		$argv[2], '--limit=1', '--all-pages', '--actor=WD native recent fixture',
		'--expected-wiki=' . $cfg['database'] ];
	if ( $write ) { $argv[] = '--write'; }
} elseif ($inventory) {
	$argv[1] = dirname(__DIR__) . '/maintenance/inspectLiteralArgumentFileClass.php';
	$argv[] = '--seed=literal-inventory-fixture';
} elseif ($parserProbe) {
	define('WD_TEST_HTTP_PARSER_CONFIG_ENTRYPOINT', true);
	$argv[1] = __DIR__ . '/argumentGraphHttpParserConfig.php';
} elseif ($sourceCacheProbe) {
	define('WD_TEST_HTTP_SOURCE_CACHE_ENTRYPOINT', true);
	$argv[1] = __DIR__ . '/argumentGraphHttpSourceCache.php';
} elseif ($fileEvent) {
	define('WD_TEST_HTTP_FILE_EVENT_ENTRYPOINT', true);
	$argv[1] = __DIR__ . '/argumentGraphHttpFileEvent.php';
}
$argv[] = '--conf=' . __DIR__ . '/argumentGraphHttpSettings.php';
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = count( $argv );
require $cfg['install'] . '/maintenance/run.php';
