<?php

require_once __DIR__ . '/../../src/Reading/CachePreparationQueue.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillState.php';
require_once __DIR__ . '/../../src/Reading/CachePreparationCoordinator.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillJournal.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillFailures.php';
require_once __DIR__ . '/legacyJournalFixture.php';

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillJournal;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillState;

function parallelAssert(bool $yes, string $message): void {
	if (!$yes) {
		throw new \RuntimeException($message);
	}
}

function mustReject(callable $action): void {
	try {
		$action();
	} catch (\InvalidArgumentException | \RuntimeException $e) {
		return;
	}
	throw new \RuntimeException('Invalid state unexpectedly accepted');
}

$root = sys_get_temp_dir() . '/wd-parallel-backfill-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
	throw new \RuntimeException('Cannot create private test root');
}
try {
	$signature = hash('sha256', 'known initial cache configuration');
	$queue = new CachePreparationQueue($root, 'testwikidebates');
	$journal = new ParallelBackfillJournal($queue, 'testwikidebates');
	parallelAssert($journal->snapshot() === null, 'Missing journal must be null');

	parallelAssert(ParallelBackfillJournal::safeFailureReason([
		'state' => 'retry-page-changed',
		'phases' => ['vector' => 'REUSED', 'minerva' => 'android=MISS;iphone=HIT']
	]) === 'retry-page-changed',
		'Composite successful device states must not hide an identity change');
	parallelAssert(ParallelBackfillJournal::safeFailureReason([
		'state' => 'retry', 'phases' => ['minerva' => 'HTTP_403']
	]) === 'HTTP_403', 'Direct safe HTTP error reason should remain visible');
	parallelAssert(ParallelBackfillJournal::safeFailureReason([
		'state' => 'unexpected::status', 'phases' => ['minerva' => 'private=secret;token=hidden']
	]) === 'invalid-outcome', 'Do not persist unknown composite diagnostics');



	$errors = new ParallelBackfillFailures($queue);
	$errors->record(104, 404, 'WRITE_FAILED');
	$errors->record(105, 405, 'HTTP_503');
	$summary = $errors->summary();
	parallelAssert($summary['open'] === 2 && $summary['resolved'] === 0 &&
		in_array(104, array_column($summary['recent'], 'page_id'), true) &&
		in_array(105, array_column($summary['recent'], 'page_id'), true),
		'Private ledger persists two real page errors');
	$initialSignature = $summary['signature'];
	$alertCalls = 0;
	$send = static function (array $report) use (&$alertCalls): bool {
		$alertCalls++;
		return $report['open'] >= 1;
	};
	parallelAssert($errors->alert(static fn(array $data): bool => false) === 'failed',
		'Mailer refusal must not acknowledge an unsent incident');
	parallelAssert($errors->alert($send) === 'sent' &&
		$errors->alert($send) === 'unchanged' && $alertCalls === 1,
		'An unchanged incident must not mail repeatedly');
	$errors->resolved(104);
	$summary = $errors->summary();
	parallelAssert($summary['open'] === 1 && $summary['resolved'] === 1 &&
		$summary['signature'] !== $initialSignature,
		'A successful later retry resolves the error without erasing history');
	parallelAssert($errors->alert($send) === 'rate-limited' && $alertCalls === 1,
		'A new error signature may not flood email within one hour');
	$errors->record(105, 406, 'PRIVATE/invalid;message');
	parallelAssert($errors->summary()['recent'][0]['reason'] === 'invalid-outcome',
		'Only allowlisted bounded reasons belong in durable alerts');

	$first = $journal->activate(100, 111, 3, $signature);
	$token1 = $first['run_id'];
	parallelAssert(count($first['lanes']) === 3, 'Three disjoint lanes');
	parallelAssert($first['desired_workers'] === 2, 'Conservative initial worker limit');

	$laneLock = $journal->tryLockLane(2);
	parallelAssert(is_resource($laneLock), 'First lane claim');
	parallelAssert($journal->tryLockLane(2) === false, 'Duplicate worker prevented');
	fclose($laneLock);

	$journal->completed($token1, 2, 109, 'complete', [
		'vector' => 'CREATED', 'minerva' => 'android=HIT;iphone=MISS',
		'reading' => 'already-valid'
	]);
	$journal->completed($token1, 2, 110, 'complete', []);
	$journal->completed($token1, 2, 111, 'complete', []);
	$journal->exhausted($token1, 2);
	$saved = $journal->snapshot();
	parallelAssert((new ParallelBackfillState($saved['lanes']))->contiguousAfter() === 100,
		'Finished later lane must not skip earlier pages');
	parallelAssert($saved['metrics']['cache_created'] === 2 &&
		$saved['metrics']['cache_reused'] === 2, 'Phase status counters');
	parallelAssert($saved['metrics']['by_phase']['vector']['created'] === 1 &&
		$saved['metrics']['by_phase']['minerva']['created'] === 1 &&
		$saved['metrics']['by_phase']['minerva']['reused'] === 1 &&
		$saved['metrics']['by_phase']['reading']['reused'] === 1,
		'Per-phase creation and reuse counters');


	mustReject(fn() => $journal->completed($token1, 0, 101, 'retry', []));
	mustReject(fn() => $journal->completed($token1, 2, 111, 'complete', []));
	mustReject(fn() => $journal->activate(100, 111, 4, $signature));
	mustReject(fn() => $journal->activate(101, 111, 3, $signature));
	mustReject(fn() => $journal->activate(100, 111, 3,
		hash('sha256', 'changed cache configuration')));
	mustReject(fn() => $journal->activate(100, 111, 3, $signature, true));

	$journal->cooldown($token1, 30);
	$cooldown = $journal->snapshot()['cooldown_until'];
	parallelAssert($cooldown >= time() + 29, 'Transient throttle must reach every lane');
	$journal->cooldown($token1, 10);
	parallelAssert($journal->snapshot()['cooldown_until'] === $cooldown,
		'Shorter throttle must not shorten the barrier');
	mustReject(fn() => $journal->cooldown($token1, 121));

	$journal->failed($token1, 0, 101, 'HTTP_503');
	$failed = $journal->snapshot();
	parallelAssert($failed['last_failure']['page_id'] === 101 &&
		$failed['state'] === 'failed' &&
		$failed['lanes'][0]['after'] === 100, 'Failure cannot advance cursor');
	$journal->failed($token1, 2, 111, 'HTTP_404');
	parallelAssert($journal->snapshot()['last_failure']['page_id'] === 101,
		'First failure reason must not be replaced');
	mustReject(fn() => $journal->completed($token1, 0, 101, 'complete', []));
	mustReject(fn() => $journal->exhausted($token1, 0));
	mustReject(fn() => $journal->cooldown($token1, 10));


	$resumed = $journal->activate(100, 999, 3, $signature);
	$token2 = $resumed['run_id'];
	parallelAssert($token2 !== $token1 && $resumed['high_watermark'] === 111 &&
		$resumed['lanes'][2]['done'], 'Restart resumes original bounds and completed lanes');
	parallelAssert($resumed['cooldown_until'] === 0,
		'Resume must clear old transient cooldown but keep completed lanes');

	mustReject(fn() => $journal->completed($token1, 0, 101, 'complete', []));
	mustReject(fn() => $journal->markComplete($token2));

	$journal->heartbeat($token2, 3);
	parallelAssert($journal->snapshot()['desired_workers'] === 3, 'Adaptive worker permits');
	mustReject(fn() => $journal->completed($token2, 0, 101,
		'skipped-cache-policy', ['vector' => 'CREATED']));
	$journal->completed($token2, 0, 101, 'skipped-cache-policy', [
		'vector' => 'SKIPPED_NONCONTENT',
		'minerva' => 'android=BYPASS-parser-expiry;iphone=BYPASS-parser-expiry',
		'reading' => 'skipped-cache-policy'
	]);
	parallelAssert($journal->snapshot()['metrics']['skipped'] === 1,
		'Explicit NOCACHE page is counted as skipped, not as created');
	$journal->completed($token2, 0, 102, 'complete', ['vector' => 'REUSED']);
	$journal->exhausted($token2, 0);
	parallelAssert((new ParallelBackfillState($journal->snapshot()['lanes']))->contiguousAfter() === 104,
		'Completed first lane allows frontier to reach its end');
	$journal->completed($token2, 1, 105, 'skipped-nonpublic', []);
	$journal->exhausted($token2, 1);
	parallelAssert((new ParallelBackfillState($journal->snapshot()['lanes']))->finished(),
		'All lanes exhausted');
	$journal->markComplete($token2);
	parallelAssert($journal->snapshot()['state'] === 'complete', 'Final state');
	mustReject(fn() => $journal->activate(100, 111, 3, $signature));
	$newCycle = $journal->activate(0, 111, 2, $signature, true);
	parallelAssert($newCycle['start_after'] === 0, 'New cycle explicitly resets lanes');
	$journal->stop();
	parallelAssert($journal->snapshot()['stop_requested'], 'Stop request persists');

	// Reviewed sessions start without render permits, and a graph pause
	// retains the exact lane frontier without recording a failure.
	$reviewRoot = $root . '/reviewed';
	if (!mkdir($reviewRoot, 0700)) { throw new RuntimeException('Cannot make reviewed fixture'); }
	$reviewQueue = new CachePreparationQueue($reviewRoot, 'reviewedwikidebates');
	$reviewJournal = new ParallelBackfillJournal($reviewQueue, 'reviewedwikidebates');
	$review = $reviewJournal->activate(100, 110, 3, $signature, false, true);
	$oldToken = $review['run_id'];
	parallelAssert($review['desired_workers'] === 0, 'No work before verified health sample');
	$reviewJournal->heartbeat($oldToken, 2);
	$reviewJournal->completed($oldToken, 0, 101, 'complete', ['vector' => 'LOCAL_HIT']);
	$reviewQueue->enqueue(102, 202);
	$pending = $reviewQueue->current(102);
	$reviewJournal->stopForGraph($oldToken);
	$reviewJournal->heartbeat($oldToken, 3);
	$stopped = $reviewJournal->snapshot();
	parallelAssert($stopped['stop_requested'] && $stopped['desired_workers'] === 0 &&
		$stopped['pause_reason'] === 'graph-deferred', 'A racing health sample cannot grant new permits');
	mustReject(fn() => $reviewJournal->completed($oldToken, 0, 102, 'graph-deferred', []));
	$recorded = false;
	parallelAssert(!$reviewJournal->completed($oldToken, 0, 102, 'complete', ['vector' => 'HTTP_HIT']) &&
		!$reviewJournal->exhausted($oldToken, 0) &&
		!$reviewJournal->deferred($oldToken, 0, 102, 'WRITE_FAILED', $reviewQueue,
			static function () use (&$recorded): void { $recorded = true; }) &&
		!$recorded && $reviewJournal->snapshot() === $stopped,
		'A racing completed page or failure cannot advance a lane after the atomic graph pause');
	$reviewJournal->markPaused($oldToken);
	$paused = $reviewJournal->snapshot();
	parallelAssert($paused['state'] === 'paused' && $paused['lanes'][0]['after'] === 101 &&
		$paused['metrics']['deferred'] === 0 && $paused['last_failure'] === null &&
		$reviewQueue->current(102) === $pending, 'Graph pause is not a page failure or acknowledgement');
	$next = $reviewJournal->activate(100, 120, 3, $signature, false, true);
	parallelAssert($next['run_id'] !== $oldToken && $next['state'] === 'running' &&
		$next['desired_workers'] === 0 && !isset($next['pause_reason']) &&
		$next['lanes'] === $paused['lanes'] && $next['high_watermark'] === 110,
		'New generation session resumes exact saved lanes and waits for health');
	mustReject(fn() => $reviewJournal->stopForGraph($oldToken));
	mustReject(fn() => $reviewJournal->markPaused($next['run_id']));
	parallelAssert(!$reviewJournal->snapshot()['stop_requested'],
		'Stale worker cannot stop new supervisor');

	// An incompatible checkpoint must never lend its cursor to a new
	// contract. Retire only the exact stopped snapshot after all locks
	// are free; preserve even a later lane's progress in the archive.
	$retireRoot = $root . '/retirement';
	if (!mkdir($retireRoot, 0700)) { throw new RuntimeException('Cannot make retirement fixture'); }
	$retireQueue = new CachePreparationQueue($retireRoot, 'retirewikidebates');
	$retireJournal = new ParallelBackfillJournal($retireQueue, 'retirewikidebates');
	$retireQueue->saveDailyCursor(100);
	$retireQueue->enqueue(103, 203);
	$retireRecord = $retireQueue->current(103);
	$retiring = $retireJournal->activate(100, 110, 2, $signature, false, true);
	$retireToken = $retiring['run_id'];
	$retireJournal->completed($retireToken, 0, 101, 'complete', ['vector' => 'CREATED']);
	$retireJournal->completed($retireToken, 1, 106, 'complete', ['vector' => 'LOCAL_HIT']);
	$runningRef = ParallelBackfillJournal::retirementReference($retireJournal->snapshot());
	mustReject(fn() => $retireJournal->retire($runningRef));
	$retireJournal->stopForGraph($retireToken);
	$retireJournal->markPaused($retireToken);
	$old = $retireJournal->snapshot();
	$ref = ParallelBackfillJournal::retirementReference($old);
	$changedSignature = hash('sha256', 'rotated reviewed contract');
	mustReject(fn() => $retireJournal->activate(100, 110, 2, $changedSignature));
	mustReject(fn() => $retireJournal->retire($runningRef));
	$workerLock = $retireQueue->tryLockWorker();
	parallelAssert(is_resource($workerLock), 'Daily worker lock fixture');
	mustReject(fn() => $retireJournal->retire($ref));
	fclose($workerLock);
	$orphan = $retireJournal->tryLockLane(63);
	parallelAssert(is_resource($orphan), 'Orphan edit-worker lock fixture');
	mustReject(fn() => $retireJournal->retire($ref));
	fclose($orphan);
	$orphan = $retireJournal->tryLockLane(1);
	mustReject(fn() => $retireJournal->retire($ref));
	fclose($orphan);
	parallelAssert($retireQueue->dailyCursor() === 100 &&
		$retireJournal->snapshot() === $old, 'Rejected retirements leave the checkpoint and cursor intact');
	$oldFile = $retireQueue->parallelDirectory() . '/checkpoint.json';
	$archiveFile = $retireQueue->parallelDirectory() . '/retired-' . $ref . '.json';
	$raw = file_get_contents($oldFile);
	file_put_contents($archiveFile, 'unexpected archive');
	chmod($archiveFile, 0600);
	mustReject(fn() => $retireJournal->retire($ref));
	parallelAssert($retireQueue->dailyCursor() === 100, 'Conflicting archive cannot advance recovery');
	unlink($archiveFile);
	// Simulate interruption after archival, before the final state write.
	parallelAssert(link($oldFile, $archiveFile), 'Pre-existing exact archive fixture');
	$retireQueue->saveDailyCursor(0);
	$retireJournal->retire($ref);
	$retired = $retireJournal->snapshot();
	parallelAssert($retired['state'] === 'retired' &&
		$retired['lanes'] === $old['lanes'] && $retired['metrics'] === $old['metrics'] &&
		$retired['retirement_reference'] === $ref &&
		file_get_contents($archiveFile) === $raw &&
		(fileperms($archiveFile) & 0077) === 0 &&
		$retireQueue->dailyCursor() === 0 && $retireQueue->current(103) === $retireRecord,
		'Retirement preserves the incomplete scan and pending edits, and rewinds only the cursor');
	parallelAssert(!ParallelBackfillJournal::blocksDailyScan($retired) &&
		ParallelBackfillJournal::blocksDailyScan($old),
		'Only explicit terminal retirement unblocks ordinary scanning');
	mustReject(fn() => $retireJournal->completed($retireToken, 0, 102, 'complete', []));
	$retireQueue->saveDailyCursor(7);
	$retireJournal->retire($ref);
	parallelAssert($retireQueue->dailyCursor() === 7, 'Retried retirement cannot rewind later daily work');
	mustReject(fn() => $retireJournal->activate(7, 120, 2, $changedSignature));
	$fresh = $retireJournal->activate(7, 120, 3, $changedSignature, true, true);
	parallelAssert($fresh['start_after'] === 7 && $fresh['metrics']['completed'] === 0 &&
		$fresh['run_id'] !== $retireToken && $fresh['desired_workers'] === 0 &&
		file_get_contents($archiveFile) === $raw,
		'New cycle follows the ordinary cursor and does not inherit obsolete completion metrics');
	mustReject(fn() => $retireJournal->retire($ref));

	// Separate session so the existing journal recovery assertions remain
	// unchanged: "deferred" is neither a cache hit nor a discarded page.
	$deferRoot = $root . '/deferred';
	if (!mkdir($deferRoot, 0700)) {
		throw new \RuntimeException('Cannot create isolated deferred journal directory');
	}
	$deferQueue = new CachePreparationQueue($deferRoot, 'deferredwikidebates');
	$deferJournal = new ParallelBackfillJournal($deferQueue, 'deferredwikidebates');
	$deferCycle = $deferJournal->activate(0, 4, 2, $signature);
	$deferToken = $deferCycle['run_id'];
	mustReject(fn() => $deferJournal->deferred($deferToken, 0, 1, 'WRITE_FAILED', $deferQueue));
	foreach ([false, true] as $ready) {
		$legacy = writeLegacyJournalFixture($deferRoot, 'deferredwikidebates', 1, 10, $ready);
		mustReject(fn() => $deferJournal->deferred($deferToken, 0, 1, 'WRITE_FAILED', $deferQueue));
		parallelAssert($deferJournal->snapshot()['lanes'][0]['after'] === 0 &&
			$deferQueue->current(1) === $legacy, 'Retired records cannot justify advancing the scan');
	}
	parallelAssert($deferQueue->enqueue(1, 11), 'Prepare a durable retry queue record');
	mustReject(fn() => $deferJournal->deferred($deferToken, 0, 1, 'WRITE_FAILED', $deferQueue,
		static function (): void { throw new RuntimeException('Fixture diagnostic write failed'); }));
	parallelAssert($deferJournal->snapshot()['lanes'][0]['after'] === 0,
		'Failed diagnostic write cannot advance the scan frontier');
	$recorded = false;
	parallelAssert($deferJournal->deferred($deferToken, 0, 1, 'WRITE_FAILED', $deferQueue,
		static function () use (&$recorded): void { $recorded = true; }) && $recorded,
		'Real failure diagnostic is retained before publishing deferred frontier');
	$deferred = $deferJournal->snapshot();
	parallelAssert($deferred['lanes'][0]['after'] === 1 &&
		$deferred['metrics']['deferred'] === 1 &&
		$deferred['metrics']['completed'] === 0 &&
		$deferQueue->current(1)['revisionId'] === 11,
		'Uncached failure can advance only after durable requeue');
	mustReject(fn() => $deferJournal->deferred($deferToken, 0, 1, 'WRITE_FAILED', $deferQueue));
	$deferJournal->exhausted($deferToken, 0);
	$deferJournal->exhausted($deferToken, 1);
	$deferJournal->markComplete($deferToken);
	parallelAssert($deferJournal->snapshot()['state'] === 'complete' &&
		$deferQueue->current(1) !== null,
		'Full scan can complete while a failed page remains retryable');

	// Trials require an existing historical checkpoint. A collected trial
	// preserves the ordinary cursor even if a later lane made progress.
	$trialRoot = $root . '/trial';
	if (!mkdir($trialRoot, 0700)) { throw new RuntimeException('Cannot make trial fixture'); }
	$trialQueue = new CachePreparationQueue($trialRoot, 'trialwikidebates');
	$trialJournal = new ParallelBackfillJournal($trialQueue, 'trialwikidebates');
	$trialQueue->saveDailyCursor(100);
	mustReject(fn() => $trialJournal->activate(100, 110, 2, $signature, false, true, true));
	$prior = $trialJournal->activate(100, 110, 2, $signature);
	$trialJournal->exhausted($prior['run_id'], 0);
	$trialJournal->exhausted($prior['run_id'], 1);
	$trialJournal->markComplete($prior['run_id']);
	mustReject(fn() => $trialJournal->activate(100, 110, 2, $signature, true, false, true));
	$trial = $trialJournal->activate(100, 110, 2, $signature, true, true, true);
	$trialToken = $trial['run_id'];
	parallelAssert($trial['trial'] && $trial['desired_workers'] === 0 &&
		ParallelBackfillJournal::blocksDailyScan($trial), 'Trial requires normal supervisor ownership');
	mustReject(fn() => $trialJournal->activate(100, 110, 2, $signature, false, true));
	mustReject(fn() => $trialJournal->markTrialEnded($trialToken));
	$trialJournal->completed($trialToken, 1, 106, 'complete', ['vector' => 'CREATED']);
	$trialQueue->enqueue(103, 203);
	$trialPending = $trialQueue->current(103);
	$trialJournal->stopForGraph($trialToken);
	$stoppedTrial = $trialJournal->snapshot();
	$orphan = $trialJournal->tryLockLane(63);
	parallelAssert(is_resource($orphan), 'Orphan edit lane fixture');
	mustReject(fn() => $trialJournal->markTrialEnded($trialToken));
	fclose($orphan);
	$trialQueue->saveDailyCursor(101);
	mustReject(fn() => $trialJournal->markTrialEnded($trialToken));
	$trialQueue->saveDailyCursor(100);
	parallelAssert($trialJournal->snapshot() === $stoppedTrial, 'Rejected trial ends preserve evidence');
	$trialJournal->markTrialEnded($trialToken);
	$ended = $trialJournal->snapshot();
	parallelAssert($ended['state'] === 'trial-ended' && $ended['trial_end_reason'] === 'graph-deferred' &&
		$ended['lanes'] === $stoppedTrial['lanes'] && $ended['metrics'] === $stoppedTrial['metrics'] &&
		$ended['desired_workers'] === 0 && !ParallelBackfillJournal::blocksDailyScan($ended) &&
		$trialQueue->dailyCursor() === 100 && $trialQueue->current(103) === $trialPending,
		'Collected graph interruption releases ordinary scan without claiming completion or losing queue');
	mustReject(fn() => $trialJournal->completed($trialToken, 0, 101, 'complete', []));
	mustReject(fn() => $trialJournal->activate(100, 110, 3, $signature, false, true, true));
	$secondTrial = $trialJournal->activate(100, 110, 3, $signature, true, true, true);
	$token = $secondTrial['run_id'];
	foreach ([0, 1, 2] as $lane) { $trialJournal->exhausted($token, $lane); }
	mustReject(fn() => $trialJournal->markComplete($token));
	$trialJournal->stop();
	$trialJournal->markTrialEnded($token);
	parallelAssert($trialJournal->snapshot()['trial_end_reason'] === 'range-exhausted' &&
		$trialQueue->dailyCursor() === 100, 'Exhausted trial still never resets the ordinary cursor');
	$thirdTrial = $trialJournal->activate(100, 110, 2, $signature, true, true, true);
	$trialJournal->stop();
	$trialJournal->markTrialEnded($thirdTrial['run_id']);
	parallelAssert($trialJournal->snapshot()['trial_end_reason'] === 'stop-requested',
		'Time budget or explicit stop is not full exhaustion');
	// A reconstruction trial may cover IDs before the ordinary cursor,
	// without rewinding it or adopting the trial's scanned frontier.
	$trialQueue->saveDailyCursor(103);
	mustReject(fn() => $trialJournal->activate(0, 110, 3, $signature, true, true, false, 103));
	mustReject(fn() => $trialJournal->activate(1, 110, 3, $signature, true, true, true, 103));
	mustReject(fn() => $trialJournal->activate(0, 110, 3, $signature, true, true, true, 102));
	$full = $trialJournal->activate(0, 110, 3, $signature, true, true, true, 103);
	parallelAssert($full['start_after'] === 0 && $full['trial_cursor_before'] === 103 &&
		$trialQueue->dailyCursor() === 103, 'Full trial starts at zero while ordinary cursor remains unchanged');
	$trialJournal->completed($full['run_id'], 0, 1, 'complete', ['vector' => 'CREATED']);
	mustReject(fn() => $trialJournal->activate(0, 110, 3, $signature, false, true, true));
	mustReject(fn() => $trialJournal->activate(0, 110, 3, $signature, false, true, true, 104));
	$fullResume = $trialJournal->activate(0, 120, 3, $signature, false, true, true, 103);
	parallelAssert($fullResume['lanes'] === $trialJournal->snapshot()['lanes'] &&
		$fullResume['lanes'][0]['after'] === 1 && $fullResume['high_watermark'] === 110 &&
		$fullResume['trial_cursor_before'] === 103 &&
		$fullResume['run_id'] !== $full['run_id'], 'Full trial resume preserves its own lanes and original cursor');
	$trialJournal->stop();
	$trialQueue->saveDailyCursor(104);
	mustReject(fn() => $trialJournal->markTrialEnded($fullResume['run_id']));
	$trialQueue->saveDailyCursor(103);
	$trialJournal->markTrialEnded($fullResume['run_id']);
	parallelAssert($trialJournal->snapshot()['state'] === 'trial-ended' &&
		$trialJournal->snapshot()['trial_cursor_before'] === 103 &&
		$trialQueue->dailyCursor() === 103 && $trialQueue->current(103) === $trialPending,
		'Collected full trial leaves ordinary cursor and queued edits intact');
	$trialQueue->saveDailyCursor(100);
	$failedTrial = $trialJournal->activate(100, 110, 2, $signature, true, true, true);
	$trialJournal->failed($failedTrial['run_id'], 0, 101, 'WRITE_FAILED');
	mustReject(fn() => $trialJournal->markTrialEnded($failedTrial['run_id']));
	parallelAssert(ParallelBackfillJournal::blocksDailyScan($trialJournal->snapshot()),
		'Failed trial must not clear the safety gate');

	// Durable reconstruction is not a collected trial. A clean stop
	// preserves the ranges and the independently held ordinary cursor.
	$rebuildQueue = new CachePreparationQueue($root, 'rebuildwikidebates');
	$rebuildJournal = new ParallelBackfillJournal($rebuildQueue, 'rebuildwikidebates');
	$rebuildQueue->saveDailyCursor(103);
	mustReject(fn() => $rebuildJournal->activate(0, 110, 3, $signature, false, true, false, null, 103));
	$prior = $rebuildJournal->activate(103, 110, 3, $signature);
	foreach ([0, 1, 2] as $lane) { $rebuildJournal->exhausted($prior['run_id'], $lane); }
	$rebuildJournal->markComplete($prior['run_id']);
	mustReject(fn() => $rebuildJournal->activate(0, 110, 3, $signature, true, true, true, 103, 103));
	mustReject(fn() => $rebuildJournal->activate(1, 110, 3, $signature, true, true, false, null, 103));
	mustReject(fn() => $rebuildJournal->activate(0, 110, 3, $signature, true, false, false, null, 103));
	mustReject(fn() => $rebuildJournal->activate(0, 110, 3, $signature, true, true, false, null, 104));
	$rebuild = $rebuildJournal->activate(0, 110, 3, $signature, true, true, false, null, 103);
	$token = $rebuild['run_id'];
	parallelAssert($rebuild['reconstruction_cursor_before'] === 103 && $rebuild['start_after'] === 0 &&
		!isset($rebuild['trial']) && $rebuildQueue->dailyCursor() === 103,
		'Durable full sweep starts independently of the ordinary scan');
	$rebuildJournal->completed($token, 0, 1, 'complete', ['vector' => 'CREATED']);
	$rebuildQueue->enqueue(103, 303);
	$pending = $rebuildQueue->current(103);
	$rebuildJournal->stopForGraph($token);
	$rebuildQueue->saveDailyCursor(104);
	mustReject(fn() => $rebuildJournal->markPaused($token));
	$rebuildQueue->saveDailyCursor(103);
	$rebuildJournal->markPaused($token);
	$paused = $rebuildJournal->snapshot();
	parallelAssert($paused['state'] === 'paused' && ParallelBackfillJournal::blocksDailyScan($paused) &&
		$paused['lanes'][0]['after'] === 1 && $paused['metrics']['completed'] === 1,
		'Graph pause retains reconstruction progress and blocks only ordinary historical scan locally');
	mustReject(fn() => $rebuildJournal->activate(0, 120, 3, $signature, false, true));
	mustReject(fn() => $rebuildJournal->activate(0, 120, 3, $signature, false, true, true, 103));
	mustReject(fn() => $rebuildJournal->activate(0, 120, 4, $signature, false, true, false, null, 103));
	mustReject(fn() => $rebuildJournal->activate(0, 120, 3, str_repeat('b', 64), false, true, false, null, 103));
	$rebuildQueue->saveDailyCursor(104);
	mustReject(fn() => $rebuildJournal->activate(0, 120, 3, $signature, false, true, false, null, 104));
	$rebuildQueue->saveDailyCursor(103);
	$rebuildJournal = new ParallelBackfillJournal($rebuildQueue, 'rebuildwikidebates');
	$resumed = $rebuildJournal->activate(0, 120, 3, $signature, false, true, false, null, 103);
	parallelAssert($resumed['lanes'] === $paused['lanes'] && $resumed['metrics'] === $paused['metrics'] &&
		$resumed['high_watermark'] === 110 && $resumed['run_id'] !== $token,
		'New bounded session keeps old range geometry, counters and high watermark');
	mustReject(fn() => $rebuildJournal->completed($token, 0, 2, 'complete', []));
	foreach ([0, 1, 2] as $lane) { $rebuildJournal->exhausted($resumed['run_id'], $lane); }
	mustReject(fn() => $rebuildJournal->markComplete($resumed['run_id']));
	$rebuildJournal->stop();
	$rebuildQueue->saveDailyCursor(104);
	mustReject(fn() => $rebuildJournal->markComplete($resumed['run_id']));
	$rebuildQueue->saveDailyCursor(103);
	$rebuildJournal->markComplete($resumed['run_id']);
	$done = $rebuildJournal->snapshot();
	parallelAssert($done['state'] === 'complete' && !ParallelBackfillJournal::blocksDailyScan($done) &&
		$rebuildQueue->dailyCursor() === 103 && $rebuildQueue->current(103) === $pending,
		'Exhausted full reconstruction preserves ordinary cursor and pending direct edits');

	$history = ParallelBackfillJournal::reconstructionHistory($done);
	parallelAssert(ParallelBackfillJournal::validReconstructionHistory($history) &&
		$history['cache_signature'] === $signature &&
		$history['completed_at'] === $done['heartbeat_at'] &&
		$history['cycle'] !== $done['run_id'] && $done['desired_workers'] === 0,
		'Completed reconstruction has a durable non-session completion identity');
	$oldFormat = $done;
	unset($oldFormat['last_reconstruction']);
	parallelAssert(ParallelBackfillJournal::reconstructionHistory($oldFormat) === $history,
		'Older completed reconstruction can supply its original identity');
	$afterRebuild = $rebuildJournal->activate(103, 110, 2, $signature, true, true, true);
	parallelAssert($afterRebuild['last_reconstruction'] === $history,
		'New measurement trial cannot erase previous completed reconstruction history');
	$rebuildJournal->stop();
	$rebuildJournal->markTrialEnded($afterRebuild['run_id']);
	$next = $rebuildJournal->activate(0, 120, 3, $signature, true, true, false, null, 103);
	parallelAssert($next['last_reconstruction'] === $history,
		'New incomplete reconstruction does not replace last completed one');
	$rebuildJournal->stop();
	$rebuildJournal->markPaused($next['run_id']);
	parallelAssert($rebuildJournal->snapshot()['last_reconstruction'] === $history,
		'Pause does not claim another completed reconstruction');
	$next = $rebuildJournal->activate(0, 120, 3, $signature, false, true, false, null, 103);
	foreach ([0, 1, 2] as $lane) { $rebuildJournal->exhausted($next['run_id'], $lane); }
	$rebuildJournal->stop();
	$rebuildJournal->markComplete($next['run_id']);
	$latestHistory = ParallelBackfillJournal::reconstructionHistory($rebuildJournal->snapshot());
	parallelAssert($latestHistory['cycle'] !== $history['cycle'] &&
		$latestHistory['cache_signature'] === $signature,
		'Only actual exhaustion and collected completion publish a new cycle identity');

	$scheduled = $rebuildJournal->activate(0, 120, 3, $signature, true, true, false, null, 103, true);
	parallelAssert($scheduled['scheduled_reconstruction'] === true, 'Scheduler owns only its own marked cycles');
	$rebuildJournal->stop();
	$rebuildJournal->markPaused($scheduled['run_id']);
	parallelAssert(!isset($rebuildJournal->snapshot()['manual_stop_requested']) &&
		$rebuildJournal->snapshot()['state'] === 'paused',
		'Graceful deployment yield leaves a scheduled reconstruction resumable, not manually stopped');
	// A temporary CPU load pause keeps the exact frontier and does not
	// become a sticky operator stop or a completed reconstruction.
	$loadResume = $rebuildJournal->activate(0, 120, 3, $signature, false, true, false, null, 103, true);
	$rebuildJournal->stopForPressure($loadResume['run_id']);
	$rebuildJournal->markPaused($loadResume['run_id']);
	$loadPaused = $rebuildJournal->snapshot();
	parallelAssert($loadPaused['state'] === 'paused' && $loadPaused['pause_reason'] === 'resource-pressure' &&
		$loadPaused['last_failure'] === null && $loadPaused['desired_workers'] === 0 &&
		!isset($loadPaused['manual_stop_requested']) && $loadPaused['lanes'] === $loadResume['lanes'] &&
		$loadPaused['reconstruction_cursor_before'] === 103,
		'Measured host load preserves exact resumable work and ordinary cursor');
	$rebuildJournal->requestManualStop();
	parallelAssert($rebuildJournal->snapshot()['manual_stop_requested'] === true,
		'Explicit operator stop prevents future scheduled resumes even when already paused');
	mustReject(fn() => $rebuildJournal->activate(0, 120, 3, $signature, false, true, false, null, 103, true));
	$manualResume = $rebuildJournal->activate(0, 120, 3, $signature, false, true, false, null, 103);
	parallelAssert(!isset($manualResume['manual_stop_requested']) && $manualResume['scheduled_reconstruction'] === true,
		'Only explicit operator resume clears the sticky stop');
	$rebuildJournal->stop();
	$rebuildJournal->markPaused($manualResume['run_id']);

	// Main-namespace full sweeps have an explicit, immutable historical
	// scope, independent of the direct-edit queue and ordinary cursor.
	if (!defined('NS_MAIN')) { define('NS_MAIN', 0); }
	$allScope = ParallelBackfillJournal::ALL_SCOPE;
	$mainScope = ParallelBackfillJournal::MAIN_SCOPE;
	parallelAssert(ParallelBackfillJournal::historicalConditions($allScope) === ['page_is_redirect' => 0] &&
		ParallelBackfillJournal::historicalConditions($mainScope) ===
			['page_is_redirect' => 0, 'page_namespace' => NS_MAIN],
		'Main scope excludes technical namespaces but the ordinary historical predicate is unchanged');
	mustReject(fn() => ParallelBackfillJournal::historicalConditions('unknown'));
	mustReject(fn() => ParallelBackfillJournal::historicalScope(['historical_scope' => null]));
	mustReject(fn() => ParallelBackfillJournal::historicalScope(['historical_scope' => 'all']));
	$scopeQueue = new CachePreparationQueue($root, 'scopewikidebates');
	$scopeJournal = new ParallelBackfillJournal($scopeQueue, 'scopewikidebates');
	$scopeQueue->saveDailyCursor(10);
	$scopeLegacy = $scopeJournal->activate(10, 30, 2, $signature);
	parallelAssert(!isset($scopeLegacy['historical_scope']) &&
		ParallelBackfillJournal::historicalScope($scopeLegacy) === $allScope,
		'Old checkpoints are still all-namespace checkpoints');
	foreach ([0, 1] as $lane) { $scopeJournal->exhausted($scopeLegacy['run_id'], $lane); }
	$scopeJournal->markComplete($scopeLegacy['run_id']);
	$mainSignature = hash('sha256', 'main scope fixture');
	mustReject(fn() => $scopeJournal->activate(10, 30, 2, $mainSignature, true, true, false,
		null, null, false, $mainScope));
	mustReject(fn() => $scopeJournal->activate(0, 30, 2, $mainSignature, true, true, true,
		10, null, false, 'unknown'));
	$scopeTrial = $scopeJournal->activate(0, 30, 2, $mainSignature, true, true, true,
		10, null, false, $mainScope);
	parallelAssert($scopeTrial['historical_scope'] === $mainScope &&
		$scopeJournal->snapshot() === $scopeTrial, 'Full trial persists exact main scope');
	mustReject(fn() => $scopeJournal->activate(0, 30, 2, $mainSignature, false, true, true, 10));
	parallelAssert($scopeJournal->snapshot() === $scopeTrial, 'Scope mismatch leaves journal untouched');
	$scopeJournal->stop();
	$scopeJournal->markTrialEnded($scopeTrial['run_id']);
	parallelAssert($scopeQueue->dailyCursor() === 10, 'Scoped trial cannot advance ordinary cursor');
	$scopeRebuild = $scopeJournal->activate(0, 30, 2, $mainSignature, true, true, false,
		null, 10, true, $mainScope);
	$scopeQueue->enqueue(29, 300);
	$scopePending = $scopeQueue->current(29);
	$scopeJournal->completed($scopeRebuild['run_id'], 0, 1, 'complete', ['vector' => 'CREATED']);
	$scopeJournal->stopForGraph($scopeRebuild['run_id']);
	$scopeJournal->markPaused($scopeRebuild['run_id']);
	$scopePaused = $scopeJournal->snapshot();
	mustReject(fn() => $scopeJournal->activate(0, 40, 2, $mainSignature, false, true, false,
		null, 10, true));
	mustReject(fn() => $scopeJournal->activate(0, 40, 2, $signature, false, true, false,
		null, 10, true, $mainScope));
	parallelAssert($scopeJournal->snapshot() === $scopePaused, 'Wrong scope or signature cannot adopt frontier');
	$scopeResume = $scopeJournal->activate(0, 40, 2, $mainSignature, false, true, false,
		null, 10, true, $mainScope);
	parallelAssert($scopeResume['historical_scope'] === $mainScope &&
		$scopeResume['lanes'] === $scopePaused['lanes'] && $scopeResume['high_watermark'] === 30,
		'Scoped reconstruction resume keeps its exact saved geometry');
	foreach ([0, 1] as $lane) { $scopeJournal->exhausted($scopeResume['run_id'], $lane); }
	$scopeJournal->stop();
	$scopeJournal->markComplete($scopeResume['run_id']);
	parallelAssert($scopeQueue->dailyCursor() === 10 && $scopeQueue->current(29) === $scopePending &&
		ParallelBackfillJournal::reconstructionHistory($scopeJournal->snapshot())['cache_signature'] === $mainSignature,
		'Scoped exhaustion preserves ordinary cursor, queue and scoped completion identity');

	$checkpointPath = $queue->parallelDirectory() . '/checkpoint.json';
	file_put_contents($checkpointPath, '{"version":1,"wiki":"testwikidebates","lanes":[]}');
	mustReject(fn() => $journal->snapshot());
	echo "OK: atomic journal, out-of-order lanes, restart, stale tokens and stop\n";
} finally {
	$iterator = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($iterator as $item) {
		if ($item->isDir()) {
			rmdir($item->getPathname());
		} else {
			unlink($item->getPathname());
		}
	}
	rmdir($root);
}
