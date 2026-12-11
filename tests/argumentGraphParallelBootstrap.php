<?php

/**
 * Auto-prepend for the actual supervisor and every descendant maintenance
 * process in the isolated HTTP/MariaDB lab. Never load a real wiki config.
 */
$state = getenv('WD_GRAPH_HTTP_STATE');
if (PHP_SAPI !== 'cli' || getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' ||
	getenv('WD_TEST_REVIEWED_PARALLEL') !== '1' ||
	!is_string($state) || !preg_match('~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state) ||
	realpath($state) !== $state || (fileperms($state) & 0077) !== 0) {
	throw new RuntimeException('Not a guarded disposable parallel fixture');
}
$cfg = json_decode(file_get_contents($state . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
if (!preg_match('/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database']) ||
	!str_starts_with(basename(dirname($cfg['socket'])), 'wikidebates-lab-') ||
	filetype($cfg['socket']) !== 'socket' ||
	!in_array($cfg['language'], ['fr', 'en'], true) ||
	!preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $cfg['origin']) ||
	realpath($cfg['install'] . '/extensions/Wikidebates') !== realpath(dirname(__DIR__)) ||
	realpath($_SERVER['SCRIPT_FILENAME']) !== realpath($cfg['install'] . '/maintenance/run.php') ||
	!in_array($argv[1] ?? '', ['Wikidebates:prepareParallelCaches', 'Wikidebates:prepareDailyCaches',
		'Wikidebates:prepareVectorViewCache', 'MinervaFileCache:prewarm',
		'Wikidebates:prepareReadingCache'], true) ||
	!in_array('--wiki=' . $cfg['database'], $argv, true)) {
	throw new RuntimeException('Invalid guarded parallel fixture command');
}
foreach (array_slice($argv, 2) as $arg) {
	// Only the actual targeted mobile child may request deferred pacing.
	// Keep the isolated fixture's exact existing command and argument guards.
	if ($arg === '--pace-before-http' && ($argv[1] ?? '') === 'MinervaFileCache:prewarm' &&
		in_array('--skip-valid', $argv, true) && in_array('--retries=0', $argv, true) &&
		in_array('--delay-ms=250', $argv, true)) {
		continue;
	}
	if (!in_array($arg, [
		'--wiki=' . $cfg['database'], '--execute', '--status', '--stop', '--reviewed-graph',
		'--workers=3', '--minerva-devices=android,iphone', '--minerva-delay-ms=250',
		'--max-load=4', '--reserve-mb=2048', '--max-health-ms=2500', '--max-db-ms=500',
		'--max-seconds=600', '--health-title=Project:WD reviewed ordinary page',
		'--worker-queue', '--json', '--device=android', '--device=iphone', '--skip-valid',
		'--delay-ms=250', '--timeout=30', '--retries=0', '--repair-missing-toc',
		'--repair-legacy-shortdesc', '--force-view', '--existing-only', '--sleep-ms=0',
		'--progress-every=0', '--max-seconds=70', '--limit=1', '--queue-limit=0',
		'--max-seconds=480'
	], true) && !preg_match('/\A--(?:page-id|graph-epoch)=[1-9][0-9]*\z/D', $arg) &&
		!preg_match('/\A--session=[a-f0-9]{32}\z/D', $arg) &&
		!preg_match('/\A--worker-lane=[0-2]\z/D', $arg)) {
		throw new RuntimeException('Unexpected parallel lab maintenance option');
	}
}
define('MW_INSTALL_PATH', $cfg['install']);
define('MW_CONFIG_CALLBACK', 'wdGraphHttpSettings');
putenv('MW_INSTALL_PATH=' . $cfg['install']);
require_once __DIR__ . '/argumentGraphHttpSettings.php';
$argv[] = '--conf=' . __DIR__ . '/argumentGraphHttpSettings.php';
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = count($argv);
