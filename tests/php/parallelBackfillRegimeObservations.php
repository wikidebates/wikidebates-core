<?php

require_once __DIR__ . '/../../src/Reading/CachePreparationQueue.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillRegimePolicy.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillRegimeObservations.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillJournal.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillReconstructionPolicy.php';

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillRegimeObservations;

$root = sys_get_temp_dir() . '/wd-regime-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$cleanup = static function (string $dir) use (&$cleanup): void {
	foreach (scandir($dir) as $entry) {
		if ($entry === '.' || $entry === '..') { continue; }
		$path = $dir . '/' . $entry;
		if (is_dir($path) && !is_link($path)) { $cleanup($path); }
		else { unlink($path); }
	}
	rmdir($dir);
};
$passed = 0;
$check = static function (bool $ok, string $message) use (&$passed): void {
	if (!$ok) { throw new RuntimeException($message); }
	$passed++;
};
try {
	$queue = new CachePreparationQueue($root, 'frwikidebates');
	$queue->saveDailyCursor(42);
	$context = ['wiki' => 'frwikidebates', 'signature' => str_repeat('a', 64), 'graph_epoch' => 1];
	$now = 20000;
	$collections = 0;
	$fail = false;
	$change = false;
	$pressure = false;
	$warm = false;
	$collect = static function (array $ctx) use (&$now, &$collections, &$fail, &$change, &$context, &$warm): ?array {
		$collections++;
		if ($fail) { return null; }
		if ($change) { $context['graph_epoch']++; }
		$variants = ['vector', 'minerva_android', 'minerva_iphone', 'reading'];
		$n = $warm ? 200 : 10;
		$row = ['context' => $ctx, 'mode' => 'html', 'complete' => true, 'profile_aware' => true,
			'seed' => 'sample-' . $collections, 'started_at' => $now, 'finished_at' => $now,
			'queues' => ['frwikidebates' => 10, 'enwikidebates' => 20],
			'groups' => ['arguments' => ['population' => 10000, 'selected' => 200, 'checked' => 200,
				'excluded_or_changed' => 0, 'variants' => array_fill_keys($variants, ['admitted' => $n, 'missing' => 200 - $n]),
				'admitted_durability' => array_fill_keys($variants, ['independent-elapsed' => $n]),
				'durable_joint' => ['all-durable' => $n, 'all-durable-source-elapsed' => $n],
				'joint' => ['all-admitted' => $n, 'some-admitted' => 0,
					'none-admitted' => 200 - $n, 'uncertain' => 0]],
				'other' => ['population' => 0, 'selected' => 0, 'checked' => 0, 'excluded_or_changed' => 0,
					'variants' => [], 'admitted_durability' => [],
					'durable_joint' => ['all-durable' => 0, 'all-durable-source-elapsed' => 0], 'joint' => ['all-admitted' => 0, 'some-admitted' => 0,
						'none-admitted' => 0, 'uncertain' => 0]]]];
		return $row;
	};
	$run = static function () use ($queue, &$context, &$now, &$pressure, $collect): array {
		// Independent store instance each time, as in successive cron batches.
		return (new ParallelBackfillRegimeObservations($queue, 'frwikidebates'))->refresh(
			static function () use (&$context) { return $context; }, $collect,
			static function () use (&$pressure) {
				return ['cpu_capacity' => 12, 'load_1m' => $pressure ? 12.0 : 1.0,
					'available_mb' => 50000, 'database_ms' => 5];
			}, static function () use (&$now) { return $now; });
	};
	$r = $run();
	$check($r['regime'] === 'maintenance' && $r['retained'] === 1 && !$r['execution_authorized'], 'First sample only');
	$now += 59;
	$r = $run();
	$check($collections === 1 && $r['collection'] === 'not-due', 'Persisted rate limit');
	$now++;
	$r = $run();
	$check($collections === 2 && $r['regime'] === 'massive' && $r['retained'] === 2 &&
		$r['execution_authorized'] === false, 'Two distinct recent samples recommend only');
	$pressure = true;
	$r = $run();
	$check($r['regime'] === 'maintenance' && $r['reason'] === 'resource-pressure-or-unavailable', 'Fresh health check');
	$pressure = false;
	$context['graph_epoch']++;
	$r = $run();
	$check($r['retained'] === 2 && $r['regime'] === 'massive', 'New clean generation preserves fresh advice');
	$now += 60;
	$r = $run();
	$check($r['retained'] === 2 && $r['regime'] === 'massive', 'Pair across clean generations remains usable');
	$context['signature'] = str_repeat('b', 64);
	$r = $run();
	$check($r['retained'] === 0 && $r['regime'] === 'maintenance', 'New release invalidates evidence');
	$now += 60;
	$r = $run();
	$check($r['retained'] === 1, 'New signature first sample');
	$now += 60;
	$fail = true;
	$r = $run();
	$check($r['retained'] === 0 && $r['collection'] === 'observation-unavailable', 'Failure clears evidence');
	$fail = false;
	$now += 60;
	$change = true;
	$r = $run();
	$check($r['regime'] === 'maintenance' && $r['collection'] === 'context-changed' && $r['retained'] === 0,
		'Context change during sampling refuses result');
	$change = false;
	$now += 60;
	$r = $run();
	$now += 60;
	$r = $run();
	$check($r['regime'] === 'massive', 'Fresh pair after failures');
	$dir = $queue->parallelDirectory();
	$path = $dir . '/regime-observations.json';
	$check((fileperms($path) & 0777) === 0600 && filesize($path) < 65536, 'Private bounded state');
	$lock = fopen($dir . '/regime-observations.lock', 'r+');
	flock($lock, LOCK_EX);
	$before = file_get_contents($path);
	$r = $run();
	$check($r['collection'] === 'busy' && $r['regime'] === 'maintenance' &&
		file_get_contents($path) === $before, 'Contended lock does not modify state');
	fclose($lock);
	$now += 2000;
	$r = $run();
	$check($r['retained'] === 1 && $r['regime'] === 'maintenance', 'Old observations cannot trigger massive');
	file_put_contents($path, '{broken');
	$r = $run();
	$check($r['retained'] === 1 && $r['regime'] === 'maintenance', 'Corrupt state cannot retain advice');
	$check($queue->dailyCursor() === 42 && !is_file($dir . '/checkpoint.json'), 'Cursor and work journal untouched');
	$peer = new CachePreparationQueue($root, 'enwikidebates');
	$check($peer->parallelDirectory() !== $dir, 'FR/EN observations isolated');
	$cacheSignature = str_repeat('c', 64);
	$checkpoint = ['wiki' => 'frwikidebates', 'state' => 'complete', 'cache_signature' => $cacheSignature,
		'last_reconstruction' => ['cycle' => str_repeat('d', 64), 'cache_signature' => $cacheSignature,
			'completed_at' => $now]];
	$health = ['cpu_capacity' => 12, 'load_1m' => 1.0, 'available_mb' => 50000, 'database_ms' => 5];
	$scheduleRun = static function () use ($queue, &$context, &$now, $collect, &$checkpoint, $cacheSignature, $health): array {
		return (new ParallelBackfillRegimeObservations($queue, 'frwikidebates'))->refresh(
			static function () use (&$context) { return $context; }, $collect,
			static fn(): array => $health, static function () use (&$now) { return $now; },
			static function () use (&$checkpoint, $cacheSignature): array {
				return ['checkpoint' => $checkpoint, 'cache_signature' => $cacheSignature];
			});
	};
	$now += 60;
	$scheduleRun();
	$now += 60;
	$r = $scheduleRun();
	$check($r['regime'] === 'massive' && $r['schedule']['action'] === 'maintenance' &&
		$r['schedule']['reason'] === 'already-reconstructed-without-new-loss', 'Completed cycle prevents repeated schedule');
	$warm = true;
	$now += 60;
	$scheduleRun();
	$now += 60;
	$r = $scheduleRun();
	$saved = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
	$check($r['reason'] === 'coverage-restored' && $saved['recovery']['at'] === $now &&
		$saved['recovery']['cycle'] === $checkpoint['last_reconstruction']['cycle'],
		'Recovery proof survives an independent cron invocation');
	$warm = false;
	$context['graph_epoch']++;
	$now += 60;
	$scheduleRun();
	$now += 60;
	$r = $scheduleRun();
	$check($r['schedule']['action'] === 'start' && $r['execution_authorized'] === false,
		'Later fresh loss after recovered coverage suggests a new cycle');
	$readPlan = static fn(array $cp, int $time): array =>
		(new ParallelBackfillRegimeObservations($queue, 'frwikidebates'))->schedule(
			$cp, $cacheSignature, $context, $health, $time);
	$before = file_get_contents($path);
	$check($readPlan($checkpoint, $now)['action'] === 'start' && file_get_contents($path) === $before,
		'Execution-side recheck reads evidence but never writes advice');
	$check($readPlan($checkpoint, $now + 301)['action'] !== 'start', 'Freshness is rechecked at admission');
	$checkpoint['last_reconstruction']['cycle'] = str_repeat('e', 64);
	$checkpoint['last_reconstruction']['completed_at'] = $now;
	$check($readPlan($checkpoint, $now)['action'] !== 'start', 'Another completed cycle invalidates previous advice');
	$now += 60;
	$scheduleRun();
	$saved = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
	$check($saved['recovery'] === null && $queue->dailyCursor() === 42 &&
		!is_file($dir . '/checkpoint.json'), 'Recovery state is separate from the work journal');
	$legacy = $saved;
	$legacy['schema'] = 1;
	unset($legacy['recovery']);
	file_put_contents($path, json_encode($legacy, JSON_THROW_ON_ERROR));
	$scheduleRun();
	$saved = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
	$check($saved['schema'] === 2 && $saved['recovery'] === null, 'Version one evidence migrates without inventing recovery');
	unlink($path);
	symlink($root . '/target', $path);
	$thrown = false;
	try { $run(); } catch (RuntimeException $error) { $thrown = true; }
	$check($thrown && is_link($path) && !file_exists($root . '/target'), 'Symlink refused');
	echo "OK: $passed persistent cache regime observation assertions\n";
} finally {
	$cleanup($root);
}
