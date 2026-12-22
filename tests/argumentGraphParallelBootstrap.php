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
require_once __DIR__ . '/argumentGraphHttpFixtureIdentity.php';
if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
	!str_starts_with(basename(dirname($cfg['socket'])), 'wikidebates-lab-') ||
	filetype($cfg['socket']) !== 'socket' ||
	!in_array($cfg['language'], ['fr', 'en'], true) ||
	!preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $cfg['origin']) ||
	realpath($cfg['install'] . '/extensions/Wikidebates') !== realpath(dirname(__DIR__)) ||
	realpath($_SERVER['SCRIPT_FILENAME']) !== realpath($cfg['install'] . '/maintenance/run.php') ||
	!in_array($argv[1] ?? '', ['Wikidebates:prepareParallelCaches', 'Wikidebates:prepareDailyCaches',
		'Wikidebates:prepareVectorViewCache', 'MinervaFileCache:prewarm',
		'Wikidebates:prepareReadingCache'], true)) {
	throw new RuntimeException('Invalid guarded parallel fixture command');
}
$wikiOptions = array_values(array_filter(array_slice($argv, 2),
	static fn(string $arg): bool => str_starts_with($arg, '--wiki=')));
if (count($wikiOptions) !== 1) {
	throw new RuntimeException('Exactly one disposable fixture wiki is required');
}
$peerLanguage = $cfg['language'] === 'fr' ? 'en' : 'fr';
$peer = ($cfg['dual_wiki'] ?? false) === true && $wikiOptions[0] === '--wiki=' . $peerLanguage;
if ($peer) {
	// Only the fixed status probe and the empty peer queue coordinator.
	// No renderer, historical sweep or graph command may use the peer.
	$peerStatus = $argv[1] === 'Wikidebates:prepareParallelCaches' &&
		array_slice($argv, 2) === ['--wiki=' . $peerLanguage, '--status'];
	$peerDaily = $argv[1] === 'Wikidebates:prepareDailyCaches' &&
		array_slice($argv, 2) === ['--execute', '--queue-only', '--limit=1', '--queue-limit=1',
			'--max-seconds=480', '--minerva-delay-ms=250', '--json', '--wiki=' . $peerLanguage];
	if (!$peerStatus && !$peerDaily) {
		throw new RuntimeException('Unapproved named peer fixture command');
	}
	$cfg['language'] = $peerLanguage;
	$cfg['database'] = $peerLanguage . 'wikidebates';
	$cfg['fixture_peer'] = true;
	$cfg['review'] = false;
} elseif ($wikiOptions[0] !== '--wiki=' . $cfg['database']) {
	throw new RuntimeException('Unexpected fixture wiki selection');
}
foreach (array_slice($argv, 2) as $arg) {
	// Only the actual targeted mobile child may request deferred pacing.
	// Keep the isolated fixture's exact existing command and argument guards.
	if ($arg === '--pace-before-http' && ($argv[1] ?? '') === 'MinervaFileCache:prewarm' &&
		in_array('--skip-valid', $argv, true) && in_array('--retries=0', $argv, true) &&
		in_array('--delay-ms=250', $argv, true)) {
		continue;
	}
	// Admit only the new negative massive-reconstruction test in this
	// disposable fixture; the real CLI must reject the missing helper.
	if ($arg === '--regime=massive' && $argv[1] === 'Wikidebates:prepareParallelCaches' &&
		in_array('--full-sweep', $argv, true) && in_array('--execute', $argv, true) &&
		in_array('--reviewed-graph', $argv, true) && !in_array('--trial', $argv, true) &&
		getenv('WD_FARM_DEPLOY_LOCK_MODE') === false && getenv('WD_FARM_DEPLOY_LOCK_FD') === false) {
		continue;
	}
	// The collected-trial fixture starts a new supervisor cycle. These flags
	// are accepted only by that guarded disposable maintenance command.
	if ($argv[1] === 'Wikidebates:prepareParallelCaches' &&
		in_array($arg, ['--trial', '--new-cycle', '--full-sweep', '--scheduled-reconstruction', '--regime=maintenance',
			'--active-workers=2', '--active-workers=3'], true)) {
		continue;
	}
	if (!in_array($arg, [
		$wikiOptions[0], '--execute', '--status', '--stop', '--reviewed-graph',
		'--workers=3', '--minerva-devices=android,iphone', '--minerva-delay-ms=250',
		'--max-load=4', '--reserve-mb=2048', '--max-health-ms=2500', '--max-db-ms=500',
		'--max-seconds=600', '--health-title=Project:WD reviewed ordinary page',
		'--worker-queue', '--json', '--device=android', '--device=iphone', '--skip-valid',
		'--delay-ms=250', '--timeout=30', '--retries=0', '--repair-missing-toc',
		'--repair-legacy-shortdesc', '--force-view', '--existing-only', '--sleep-ms=0',
		'--progress-every=0', '--max-seconds=70', '--limit=1', '--queue-limit=0',
		'--max-seconds=480', '--queue-only', '--queue-limit=1'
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
