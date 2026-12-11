<?php

require_once __DIR__ . '/../../src/Reading/ParallelBackfillFarmGate.php';

use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFarmGate;

if (($argv[1] ?? null) === '--renderer') {
	// Disposable grandchild: bounded lifetime, no access to wiki data.
	$root = $argv[2];
	file_put_contents($root . '/renderer-ready', "ready\n");
	$deadline = microtime(true) + 15;
	while (!is_file($root . '/renderer-release') && microtime(true) < $deadline) {
		clearstatcache();
		usleep(20000);
	}
	exit(0);
}

if (($argv[1] ?? null) === '--child') {
	$gate = new ParallelBackfillFarmGate($argv[2], 'frwikidebates');
	$guard = $gate->tryWorker($argv[3]);
	if (!$guard) { exit(2); }
	if (($argv[4] ?? '') === 'renderer') {
		$renderer = proc_open([PHP_BINARY, __FILE__, '--renderer', $argv[2]],
			[['file', '/dev/null', 'r'], ['file', $argv[2] . '/renderer.log', 'w'],
				['file', $argv[2] . '/renderer.log', 'a']], $unused);
		if (!is_resource($renderer)) { exit(3); }
		$deadline = microtime(true) + 5;
		while (!is_file($argv[2] . '/renderer-ready') && microtime(true) < $deadline) {
			clearstatcache();
			usleep(20000);
		}
		if (!is_file($argv[2] . '/renderer-ready')) { exit(4); }
	}
	echo "LOCKED\n";
	fflush(STDOUT);
	fgets(STDIN);
	fclose($guard);
	exit(0);
}

$check = static function (bool $ok, string $message): void {
	if (!$ok) { throw new RuntimeException($message); }
};
$root = sys_get_temp_dir() . '/wd-farm-gate-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) { throw new RuntimeException('Cannot create gate fixture'); }
$lease = null;
$child = null;
$pipes = [];
try {
	$fr = new ParallelBackfillFarmGate($root, 'frwikidebates');
	$en = new ParallelBackfillFarmGate($root, 'enwikidebates');
	$session = str_repeat('a', 32);
	$check($fr->identity() === $en->identity(), 'Both wikis must observe the same workspace identity');
	$otherRoot = $root . '/different';
	mkdir($otherRoot, 0700);
	try {
		$other = new ParallelBackfillFarmGate($otherRoot, 'enwikidebates');
		$check($fr->identity() !== $other->identity(), 'Separate workspaces must not be mistaken for a shared gate');
	} finally {
		rmdir($otherRoot);
	}
	$check(ParallelBackfillFarmGate::fromConfig(false, 'fixture') === null,
		'Disabled gate must preserve existing fixture behavior');
	$check($fr->tryWorker($session) === false, 'Stale or absent owner is not a live supervisor');
	$peerDaily = $en->tryDaily();
	$check(is_resource($peerDaily), 'Ordinary coordinator may work when idle');
	$check($fr->trySupervisor() === null, 'Starting supervisor must detect active peer');
	fclose($peerDaily);
	$lease = $fr->trySupervisor();
	$check(is_array($lease) && count($lease) === 3, 'Supervisor reserves both guards before activation');
	$check($en->trySupervisor() === null && $fr->tryDaily() === false &&
		$en->tryDaily() === false && $fr->tryWorker($session) === false,
		'No workers may enter before journal activation');
	$fr->publishSupervisor($lease, $session);
	$check(count($lease) === 2 && $en->trySupervisor() === null &&
		$fr->tryDaily() === false && $en->tryWorker($session) === false &&
		$fr->tryWorker(str_repeat('b', 32)) === false, 'Only the current wiki and session may join');
	$peerDaily = $en->tryDaily();
	$check(is_resource($peerDaily), 'Peer ordinary coordinator may drain direct edits during a fill');
	fclose($peerDaily);

	$child = proc_open([PHP_BINARY, __FILE__, '--child', $root, $session],
		[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	$check(is_resource($child), 'Cannot start independent worker fixture');
	stream_set_timeout($pipes[1], 10);
	$check(fgets($pipes[1]) === "LOCKED\n", 'Independent child did not acquire the live guard');
	ParallelBackfillFarmGate::release($lease);
	$lease = null;
	$check($en->trySupervisor() === null, 'Orphan FR child must exclude a new EN supervisor');
	$check($fr->trySupervisor() === null, 'Orphan FR child must exclude a new FR supervisor');
	$check($fr->tryDaily() === false, 'Orphan FR child must exclude same-wiki daily work');
	$check($fr->tryWorker($session) === false, 'A child must not inherit owner liveness across exec');
	$peerDaily = $en->tryDaily();
	$check(is_resource($peerDaily), 'Peer edits remain available during orphan collection');
	fclose($peerDaily);
	fwrite($pipes[0], "exit\n");
	foreach ($pipes as $pipe) { fclose($pipe); }
	$pipes = [];
	$check(proc_close($child) === 0, 'Independent child did not exit cleanly');
	$child = null;
	$lease = $en->trySupervisor();
	$check(is_array($lease), 'Peer supervisor may start after child collection');
	$en->publishSupervisor($lease, str_repeat('b', 32));
	$check($fr->tryWorker($session) === false, 'Prior FR session must not join new EN supervisor');
	ParallelBackfillFarmGate::release($lease);
	$lease = null;

	// Real subprocess inheritance: only a local preparation guard must
	// outlive the worker, never the owner's exclusive farm lease.
	$lease = $fr->trySupervisor();
	$check(is_array($lease), 'Cannot start renderer-orphan fixture');
	$fr->publishSupervisor($lease, $session);
	$child = proc_open([PHP_BINARY, __FILE__, '--child', $root, $session, 'renderer'],
		[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	$check(is_resource($child), 'Cannot start renderer-owning worker');
	stream_set_timeout($pipes[1], 10);
	$check(fgets($pipes[1]) === "LOCKED\n", 'Renderer-owning worker was not ready');
	ParallelBackfillFarmGate::release($lease);
	$lease = null;
	// Kill only the disposable worker created by this test, leaving its
	// renderer alive until a bounded file-based release signal.
	proc_terminate($child, 9);
	foreach ($pipes as $pipe) { fclose($pipe); }
	$pipes = [];
	proc_close($child);
	$child = null;
	$check($en->trySupervisor() === null && $fr->tryDaily() === false,
		'Orphaned renderer must retain its inherited preparation guard');
	file_put_contents($root . '/renderer-release', "release\n");
	$deadline = microtime(true) + 5;
	do {
		$lease = $en->trySupervisor();
		if ($lease !== null) { break; }
		usleep(20000);
	} while (microtime(true) < $deadline);
	$check(is_array($lease), 'Renderer exit must release the inherited guard');
	ParallelBackfillFarmGate::release($lease);
	$lease = null;

	$path = $root . '/cache-farm-owner.lock';
	unlink($path);
	symlink($root . '/cache-farm-frwikidebates.lock', $path);
	$refused = false;
	try { $fr->trySupervisor(); } catch (RuntimeException $error) { $refused = true; }
	$check($refused, 'Symlinked lock must fail closed');
	echo "OK: common farm gate, independent child and renderer lifetime, peer edits and stale session exclusion\n";
} finally {
	if ($lease !== null) { ParallelBackfillFarmGate::release($lease); }
	foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
	if (is_resource($child)) { proc_terminate($child); proc_close($child); }
	if (is_file($root . '/renderer-ready')) {
		file_put_contents($root . '/renderer-release', "release\n");
	}
	foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
	rmdir($root);
}
