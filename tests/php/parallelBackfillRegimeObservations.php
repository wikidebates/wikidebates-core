<?php

require_once __DIR__ . '/../../src/Reading/CachePreparationQueue.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillRegimePolicy.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillRegimeObservations.php';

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
	$collect = static function (array $ctx) use (&$now, &$collections, &$fail, &$change, &$context): ?array {
		$collections++;
		if ($fail) { return null; }
		if ($change) { $context['graph_epoch']++; }
		$variants = ['vector', 'minerva_android', 'minerva_iphone', 'reading'];
		$row = ['context' => $ctx, 'mode' => 'html', 'complete' => true, 'profile_aware' => true,
			'seed' => 'sample-' . $collections, 'started_at' => $now, 'finished_at' => $now,
			'queues' => ['frwikidebates' => 10, 'enwikidebates' => 20],
			'groups' => ['arguments' => ['population' => 10000, 'selected' => 200, 'checked' => 200,
				'excluded_or_changed' => 0, 'variants' => array_fill_keys($variants, ['missing' => 200]),
				'joint' => ['all-admitted' => 0, 'some-admitted' => 0, 'none-admitted' => 200, 'uncertain' => 0]],
				'other' => ['population' => 0, 'selected' => 0, 'checked' => 0, 'excluded_or_changed' => 0,
					'variants' => [], 'joint' => ['all-admitted' => 0, 'some-admitted' => 0,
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
	$check($r['retained'] === 0 && $r['regime'] === 'maintenance', 'Changed graph breaks evidence chain');
	$now += 60;
	$r = $run();
	$check($r['retained'] === 1, 'New context first sample');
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
	unlink($path);
	symlink($root . '/target', $path);
	$thrown = false;
	try { $run(); } catch (RuntimeException $error) { $thrown = true; }
	$check($thrown && is_link($path) && !file_exists($root . '/target'), 'Symlink refused');
	echo "OK: $passed persistent cache regime observation assertions\n";
} finally {
	$cleanup($root);
}
