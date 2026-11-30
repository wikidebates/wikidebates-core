<?php

require dirname(__DIR__, 2) . '/src/Reading/CachePreparationQueue.php';

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
	if (!$ok) { throw new RuntimeException($message); }
	$checks++;
};
$throws = static function (callable $callback, string $message) use ($check): void {
	try {
		$callback();
	} catch (InvalidArgumentException | RuntimeException $e) {
		$check(true, $message);
		return;
	}
	throw new RuntimeException('Expected rejection: ' . $message);
};

$config = json_decode(file_get_contents(dirname(__DIR__, 2) . '/extension.json'),
	true, 512, JSON_THROW_ON_ERROR);
$check(($config['config']['WikidebatesCachePreparationDirectory']['value'] ?? null) === false,
	'Direct-edit queue is disabled by default');

$root = sys_get_temp_dir() . '/wd-preparation-queue-unit-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) { throw new RuntimeException('Cannot initialize private test root'); }
try {
	$fr = new CachePreparationQueue($root, 'fr');
	$en = new CachePreparationQueue($root, 'en');
	$check($fr->dailyCursor() === 0 && $en->dailyCursor() === 0,
			'A fresh sweep begins at page zero for both wikis');
		$workerLock = $fr->tryLockWorker();
		$fr->saveDailyCursor(123);
		$check((new CachePreparationQueue($root, 'fr'))->dailyCursor() === 123 &&
			$en->dailyCursor() === 0, 'Cursor persists across runs and is partitioned by wiki');
		$fr->saveDailyCursor(0);
	$check($fr->dailyCursor() === 0, 'Completed sweep may restart at page zero');
		$throws(static fn() => $fr->saveDailyCursor(-1), 'Negative cursor is rejected');
		fclose($workerLock);
		$cursorPath = $root . '/' . hash('sha256', 'fr') . '/daily-cursor.json';
		file_put_contents($cursorPath, '{"version":1,"after":"bad"}');
		$throws(static fn() => $fr->dailyCursor(), 'Malformed cursor must fail closed');
		unlink($cursorPath);
	$check($fr->pending() === [] && $fr->current(42) === null,
		'A never-used queue has no pending pages');
	$check($fr->enqueue(42, 100), 'Initial direct revision is persisted');
	$check(!$fr->enqueue(42, 100), 'Repeated edit notification is deduplicated');
	$check(!$fr->enqueue(42, 99), 'Delayed older notification cannot replace a newer revision');
	$check($fr->current(42)['revisionId'] === 100 &&
		preg_match('/\A[a-f0-9]{32}\z/D', $fr->current(42)['generation']) === 1,
		'Direct edits persist a non-repeating generation fence');
	$check($fr->enqueue(42, 101), 'Next direct edit replaces the pending revision');
	$check(!$fr->acknowledge(42, 100, $fr->current(42)['generation']),
		'Worker cannot acknowledge a revision it did not prepare');
	$check($fr->current(42)['revisionId'] === 101, 'Newer edit survives stale acknowledgement');

	$frReopened = new CachePreparationQueue($root, 'fr');
	$check($frReopened->pending()[0]['revisionId'] === 101 &&
		$frReopened->pending()[0]['generation'] === $fr->current(42)['generation'],
		'Queue generation survives process reconstruction and restart');
	$check($en->pending() === [], 'English wiki has an independent queue');
	$check($en->enqueue(42, 10), 'Identical numeric page ID is valid on another wiki');
	$check($en->current(42)['revisionId'] === 10 &&
		$fr->current(42)['revisionId'] === 101, 'Both wiki identities stay isolated');

	$check($fr->enqueue(51, 1000), 'Second page enters queue');
	$check(count($fr->pending(1)) === 1 && count($fr->pending(2)) === 2,
		'Batch snapshots are bounded, without loading the whole queue');
	$throws(static fn() => $fr->pending(0), 'Zero batch size is rejected');
	$throws(static fn() => $fr->pending(10001), 'Unbounded batch size is rejected');
	$throws(static fn() => $fr->enqueue(0, 100), 'Invalid page ID is rejected');
	$throws(static fn() => $fr->enqueue(5, 0), 'Invalid revision ID is rejected');
	$throws(static fn() => new CachePreparationQueue('relative/cache', 'fr'),
		'Relative storage path is rejected');
	$throws(static fn() => new CachePreparationQueue($root, ''),
		'Missing wiki identity is rejected');

	$beforeSemantic = $fr->current(42);
	$touchTarget = '20261122130001';
	$firstBarrier = $fr->enqueueInvalidation(42, 101, $touchTarget);
	$afterSemantic = $fr->current(42);
	$check($afterSemantic['schema'] === 3 && !$afterSemantic['ready'] &&
		$afterSemantic['generation'] === $firstBarrier,
		'Semantic invalidation remains blocked until deferred page_touched completes');
	$check(!$fr->acknowledge(42, 101, $firstBarrier),
		'No worker can acknowledge a blocked semantic request');
	$check(!$fr->confirmTouched(42, 101, $firstBarrier, '20261122130000'),
		'Primary page_touched older than target cannot open the barrier');
	$check($fr->confirmTouched(42, 101, $firstBarrier, $touchTarget) &&
		$fr->current(42)['ready'],
		'Observed primary page_touched opens only the verified generation');
	$check($afterSemantic['revisionId'] === 101 &&
		$afterSemantic['generation'] !== $beforeSemantic['generation'],
		'Semantic change supersedes pending work at the same page revision');
	$check(!$fr->acknowledge(42, 101, $beforeSemantic['generation']),
		'Worker cannot erase a same-revision semantic event with an obsolete generation');
	$check(!$fr->acknowledge(42, 101),
		'Schema-2 records cannot be acknowledged by legacy revision-only consumers');
	$check(!$fr->enqueue(42, 101) &&
		$fr->current(42)['generation'] === $afterSemantic['generation'],
		'Duplicate direct hooks do not erase a pending semantic invalidation');
	$nextBarrier = $fr->enqueueInvalidation(42, 99, '20261122130002');
	$afterOlderSemantic = $fr->current(42);
	$check(!$fr->confirmTouched(42, 101, $firstBarrier, '20261122140000') &&
		!$fr->acknowledge(42, 101, $nextBarrier),
		'Stale callbacks cannot release another blocked same-revision invalidation');
	$check($fr->confirmTouched(42, 101, $nextBarrier, '20261122130002'),
		'Only the newest pending semantic generation becomes available');
	$check($afterOlderSemantic['revisionId'] === 101 &&
		$afterOlderSemantic['generation'] !== $afterSemantic['generation'],
		'A delayed SMW event preserves a newer direct revision while fencing work again');

	$check($fr->acknowledge(42, 101, $afterOlderSemantic['generation']),
		'Worker removes exactly the prepared revision and generation');
	$check($fr->current(42) === null && count($fr->pending()) === 1,
		'Completed page disappears and other pages remain queued');
	$check(!$fr->acknowledge(42, 101, $afterOlderSemantic['generation']),
		'Acknowledging the same generation twice has no effect');

	// Legacy schema-1 files remain readable and can be acknowledged without a token.
	$legacyPath = $root . '/' . hash('sha256', 'fr') . '/51.json';
	file_put_contents($legacyPath,
		json_encode(['schema' => 1, 'pageId' => 51, 'revisionId' => 1000,
			'queuedAt' => time()], JSON_THROW_ON_ERROR));
	$check($fr->current(51)['schema'] === 1 && $fr->acknowledge(51, 1000),
		'Existing schema-1 records can be drained during migration');
	$check($fr->enqueue(51, 1001) && $fr->current(51)['schema'] === 2,
		'Next edit upgrades legacy records to generation-fenced schema 2');
	$fr->enqueueInvalidation(51, 1001, '20261122150000');
	$check($fr->enqueue(51, 1002) &&
		!$fr->confirmTouched(51, 1001, $fr->current(51)['generation'], '20261122160000'),
		'A newer direct edit can supersede an in-flight deferred callback');


	// Manual recovery never sets a stale generation ready. It atomically renews
	// only the exact blocked schema-3 entry, with a strictly advancing touch.
	$beforeRetry = $fr->enqueueInvalidation(61, 701, '20261122170000');
	$check($fr->retryBlockedInvalidation(61, 702, $beforeRetry, '20261122170001') === null,
		'Wrong revision cannot replace a blocked semantic generation');
	$check($fr->retryBlockedInvalidation(61, 701, str_repeat('a', 32),
		'20261122170001') === null,
		'Wrong generation cannot replace a blocked semantic request');
	$throws(static fn() => $fr->retryBlockedInvalidation(61, 701, $beforeRetry,
		'20261122170000'), 'Recovery timestamp must advance the old touch barrier');
	$afterRetry = $fr->retryBlockedInvalidation(61, 701, $beforeRetry, '20261122170002');
	$check(is_string($afterRetry) && $afterRetry !== $beforeRetry &&
		!$fr->current(61)['ready'] &&
		$fr->current(61)['touchAfter'] === '20261122170002',
		'Manual retry renews exactly the blocked generation without opening it');
	$check(!$fr->confirmTouched(61, 701, $beforeRetry, '20261122180000') &&
		!$fr->acknowledge(61, 701, $afterRetry),
		'Late original callback and early worker cannot clear the replacement');
	$check($fr->retryBlockedInvalidation(61, 701, $beforeRetry,
		'20261122170003') === null,
		'A second operator with a stale snapshot cannot overwrite new recovery work');
	$check($fr->confirmTouched(61, 701, $afterRetry, '20261122170002') &&
		$fr->retryBlockedInvalidation(61, 701, $afterRetry, '20261122170003') === null,
		'Ready requests cannot be sent through manual recovery again');
	$check($fr->acknowledge(61, 701, $afterRetry),
		'Only the confirmed replacement generation is acknowledgeable');
	$fr->enqueueInvalidation(62, 702, '20261122180000');
	$third = $fr->current(62)['generation'];
	$fr->enqueue(62, 703);
	$check($fr->retryBlockedInvalidation(62, 702, $third, '20261122180001') === null &&
		$fr->current(62)['revisionId'] === 703,
		'A direct edit preserves its newer revision against manual recovery');

	// An exhaustive summary is independent of the bounded pending-page sample.
	$summaryQueue = new CachePreparationQueue($root, 'summary');
	$emptySummary = ['total' => 0, 'schema_1' => 0, 'schema_2' => 0,
		'legacy_ready' => 0, 'legacy_blocked' => 0, 'disappeared' => 0];
	$check($summaryQueue->summary() === $emptySummary, 'A missing wiki directory has an empty journal');
	$summaryQueue->enqueue(1, 100);
	$summaryQueue->enqueue(2, 200);
	$summaryQueue->enqueueInvalidation(3, 300, '20261122180000');
	$readyGeneration = $summaryQueue->enqueueInvalidation(4, 400, '20261122180000');
	$check($summaryQueue->confirmTouched(4, 400, $readyGeneration, '20261122180000'),
		'Fixture contains a ready legacy entry');
	$summaryRoot = $root . '/' . hash('sha256', 'summary');
	file_put_contents($summaryRoot . '/5.json', json_encode([
		'schema' => 1, 'pageId' => 5, 'revisionId' => 500, 'queuedAt' => 1
	], JSON_THROW_ON_ERROR));
	$before = [];
	foreach (range(1, 5) as $id) { $before[$id] = file_get_contents($summaryRoot . '/' . $id . '.json'); }
	$check(count($summaryQueue->pending(1)) === 1 && count($summaryQueue->pending(100, true)) === 3,
		'Normal inspection can be bounded and direct workers exclude legacy entries');
	$check($summaryQueue->summary() === [
		'total' => 5, 'schema_1' => 1, 'schema_2' => 2,
		'legacy_ready' => 1, 'legacy_blocked' => 1, 'disappeared' => 0
	], 'Summary counts every schema, including both legacy states');
	foreach ($before as $id => $bytes) {
		$check(file_get_contents($summaryRoot . '/' . $id . '.json') === $bytes, 'Summary does not modify any record');
	}
	$check($en->summary()['total'] === 1, 'Summary remains isolated per wiki');
	mkdir($summaryRoot . '/6.json');
	$throws(static fn() => $summaryQueue->summary(), 'A numeric directory must not be counted as an absent record');
	rmdir($summaryRoot . '/6.json');
	symlink($summaryRoot . '/1.json', $summaryRoot . '/6.json');
	$throws(static fn() => $summaryQueue->summary(), 'A symlink cannot hide a historical journal record');
	unlink($summaryRoot . '/6.json');
	file_put_contents($summaryRoot . '/6.json', '{"schema":3}');
	$throws(static fn() => $summaryQueue->summary(), 'Corruption prevents an apparently complete summary');
	unlink($summaryRoot . '/6.json');

	// Corrupt entries must not be interpreted as valid pending edits.
	$frRoot = $root . '/' . hash('sha256', 'fr');
	file_put_contents($frRoot . '/51.json', '{"schema":2,"pageId":51,"revisionId":1001,"queuedAt":1,"generation":"bad"}');
	$throws(static fn() => $fr->pending(), 'Malformed persisted revisions fail closed');
	$check($en->current(42)['revisionId'] === 10,
		'Corruption in one wiki does not poison the other');

	// The directory must remain private. Restore before recursive cleanup.
	chmod($root, 0755);
	$throws(static fn() => new CachePreparationQueue($root, 'fr'),
		'World-readable preparation directory is rejected');
	chmod($root, 0700);
	$check($en->acknowledge(42, 10, $en->current(42)['generation']),
		'English queue remains usable');
	echo json_encode(['assertions' => $checks, 'result' => 'PASS']) . "\n";
} finally {
	@chmod($root, 0700);
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($iterator as $path) {
		$path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
	}
	rmdir($root);
}
