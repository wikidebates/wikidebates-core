<?php

require dirname(__DIR__, 2) . '/src/Reading/CachePreparationQueue.php';
require __DIR__ . '/legacyJournalFixture.php';
require dirname(__DIR__, 2) . '/src/Reading/CachePreparationCoordinator.php';
require dirname(__DIR__, 2) . '/src/Reading/CachePreparationResults.php';
require dirname(__DIR__, 2) . '/src/Reading/VectorCacheEligibility.php';
require dirname(__DIR__, 2) . '/src/Reading/GraphHtmlCache.php';
require dirname(__DIR__, 2) . '/src/Reading/ReconstructionGraphWindow.php';
require dirname(__DIR__, 2) . '/src/Reading/CachePreparationCommands.php';
require dirname(__DIR__, 2) . '/src/Reading/DailyCacheDeferral.php';
require dirname(__DIR__, 2) . '/src/Reading/ParallelBackfillFailures.php';

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCommands;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCoordinator;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationResults;
use MediaWiki\Extension\Wikidebates\Reading\VectorCacheEligibility;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache;

if (!defined('SMW_NS_PROPERTY')) { define('SMW_NS_PROPERTY', 102); }
if (!defined('SMW_NS_CONCEPT')) { define('SMW_NS_CONCEPT', 108); }

$checks = 0;
$check = static function ($condition, string $message) use (&$checks): void {
	if (!$condition) { throw new RuntimeException($message); }
	$checks++;
};
$root = sys_get_temp_dir() . '/wd-coordinator-unit-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) { throw new RuntimeException('Cannot create queue fixture'); }

try {
	$check(VectorCacheEligibility::hasLegacyShortDescription(
		'<html><head><script>RLCONF={"wgShortDesc":"Public description"};</script></head><body></body></html>'
	), 'Old ShortDescription JavaScript configuration is detected');
	$check(!VectorCacheEligibility::hasLegacyShortDescription(
		'<html><head></head><body><span class="ext-shortdesc shortdescription">Native</span></body></html>'
	), 'Native ShortDescription needs no repair');
	$check(!VectorCacheEligibility::hasLegacyShortDescription(
		'<html><head></head><body><pre>"wgShortDesc":</pre></body></html>'
	), 'Documentation in the article body is not legacy configuration');
	$check(VectorCacheEligibility::hasSmwSpecialArticle((int)constant('SMW_NS_PROPERTY')) &&
		VectorCacheEligibility::hasSmwSpecialArticle((int)constant('SMW_NS_CONCEPT')),
		'Exact SMW Property and Concept namespace constants are dynamically recognized');
	foreach ([0, 1, 4, 6, 14] as $ordinaryNamespace) {
		$check(!VectorCacheEligibility::hasSmwSpecialArticle($ordinaryNamespace),
			'Normal article, talk, project, file and category namespaces are not excluded');
	}

	$check(VectorCacheEligibility::reviewedSameOrigin('https://fr.example.test',
		'https://fr.example.test/wiki/Test'), 'Reviewed prewarm uses the configured origin');
	foreach (['https://other.example.test/wiki/Test', 'http://fr.example.test/wiki/Test',
		'https://fr.example.test:8443/wiki/Test', 'https://u@fr.example.test/wiki/Test',
		'https://fr.example.test/wiki/Test#section'] as $url) {
		$check(!VectorCacheEligibility::reviewedSameOrigin('https://fr.example.test', $url),
			'Reviewed prewarm rejects a noncanonical origin');
	}
	$expectedVariant = [GraphHtmlCache::FORMAT, 'vector-2022', '/wiki/Test?curid=99',
		'https', 'https://fr.example.test:8443', 'fr', 'fr.example.test:8443',
		VectorCacheEligibility::REVIEWED_DESKTOP_UA, 'fr', false];
	$check(json_decode(GraphHtmlCache::prewarmVariant('https://fr.example.test:8443/wiki/Test?curid=99',
		'https://fr.example.test:8443', 'fr', 'vector-2022', VectorCacheEligibility::REVIEWED_DESKTOP_UA),
		true) === $expectedVariant, 'Reviewed local variant uses the exact HTTP origin, path, language and headers');
	$check(GraphHtmlCache::prewarmVariant('https://other.example.test/wiki/Test',
		'https://fr.example.test', 'fr', 'minerva', 'ua') === null, 'A foreign origin cannot produce a local key');
	$check(GraphHtmlCache::prewarmVariant('https://fr.example.test/wiki/Test',
		'https://fr.example.test', 'fr', 'monobook', 'ua') === null, 'Unsupported skins have no local key');
	$transport = 'private, no-store, max-age=0';
	$vectorHtml = '<html><body class="mw-page skin-vector-2022">view</body></html>';
	$check(VectorCacheEligibility::reviewedResponseState(200, 'MISS', $transport,
		$vectorHtml, 'vector-2022') === 'CREATED', 'Only a published reviewed HTTP MISS creates a file');
	$check(VectorCacheEligibility::reviewedResponseState(200, 'HIT', $transport,
		$vectorHtml, 'vector-2022') === 'REUSED', 'Reviewed HTTP HIT is an admitted replay');
	foreach ([
		[200, 'BYPASS; reason=not-stored', $transport, $vectorHtml, 'vector-2022', false],
		[200, '', $transport, $vectorHtml, 'vector-2022', false],
		[429, 'HIT', $transport, $vectorHtml, 'vector-2022', false],
		[304, 'HIT', $transport, $vectorHtml, 'vector-2022', false],
		[200, 'HIT', 'public, max-age=60', $vectorHtml, 'vector-2022', false],
		[200, 'HIT', $transport, $vectorHtml, 'vector', false],
		[200, 'HIT', $transport, '<html><body class="skin-minerva"></body></html>', 'vector-2022', false],
		[200, 'HIT', $transport, $vectorHtml, 'vector-2022', true],
	] as $args) {
		$check(VectorCacheEligibility::reviewedResponseState(...$args) === 'RETRY_REVIEWED_RESPONSE',
			'Non-admitted, legacy, conditional or wrong-skin HTTP cannot acknowledge preparation');
	}
	$check(CachePreparationResults::interpret('vector', 99, 0,
		'{"pageId":99,"state":"REUSED","mode":"reviewed-http"}') === ['ok' => true, 'status' => 'HTTP_HIT'],
		'A reviewed remote hit is distinguished from a legacy local reuse for HTTP pacing');
	$check(CachePreparationResults::interpret('vector', 99, 0,
		'{"pageId":99,"state":"REUSED"}') === ['ok' => true, 'status' => 'REUSED'],
		'A legacy local check still has no HTTP cost');
	$check(CachePreparationResults::interpret('vector', 99, 0,
		'{"pageId":99,"state":"LOCAL_HIT","mode":"reviewed-local"}') === ['ok' => true, 'status' => 'LOCAL_HIT'],
		'A reviewed local hit needs no HTTP pacing');
	$check(!CachePreparationResults::interpret('vector', 99, 0,
		'{"pageId":99,"state":"LOCAL_HIT"}')['ok'], 'Unmarked local hit cannot acknowledge');
	$check(CachePreparationResults::knownVectorFailure(99,
		'{"pageId":99,"state":"RETRY_REVIEWED_RESPONSE"}') === 'RETRY_REVIEWED_RESPONSE',
		'Queue retains the bounded reviewed failure reason');

	$chronologyCookie = 'cpPosIndex=1%401796745990%23' . str_repeat('a', 32) .
		'; expires=Wed, 09 Dec 2026 12:00:00 GMT; path=/; HttpOnly';
	foreach ([
		['BYPASS; reason=header-set-cookie', [$chronologyCookie], 'RETRY_REVIEWED_COOKIE_CHRONOLOGY'],
		['BYPASS; reason=header-set-cookie', [$chronologyCookie, 'private=DO_NOT_LOG_FIXTURE'], 'RETRY_REVIEWED_COOKIE_OTHER'],
		['BYPASS; reason=header-set-cookie', ['cpPosIndex=DO_NOT_LOG_FIXTURE'], 'RETRY_REVIEWED_COOKIE_OTHER'],
		['BYPASS; reason=header-set-cookie', [], 'RETRY_REVIEWED_COOKIE_UNOBSERVED'],
		['BYPASS; reason=graph-proof', [], 'RETRY_REVIEWED_GRAPH_PROOF'],
		['BYPASS; reason=parser-proof-mixed', [], 'RETRY_REVIEWED_PARSER_PROOF'],
		['BYPASS; reason=retained-file', [], 'RETRY_REVIEWED_RETAINED_FILE'],
		['BYPASS; reason=security-fence', [], 'RETRY_REVIEWED_SECURITY_FENCE'],
		['BYPASS; reason=vector-profile', [], 'RETRY_REVIEWED_PROFILE'],
		['BYPASS; reason=profile-changed', [], 'RETRY_REVIEWED_PROFILE'],
		['BYPASS; reason=retained-file; detail=DO_NOT_LOG_FIXTURE', [], 'RETRY_REVIEWED_BYPASS'],
		['BYPASS; reason=parser-expiry', [], 'RETRY_REVIEWED_PARSER_EXPIRY'],
		['BYPASS; reason=parser-deadline-elapsed', [], 'RETRY_REVIEWED_PARSER_DEADLINE'],
		['BYPASS; reason=not-stored', [], 'RETRY_REVIEWED_NOT_STORED'],
		['', [], 'RETRY_REVIEWED_NO_HEADER'],
		['BYPASS; reason=DO_NOT_LOG_FIXTURE', [], 'RETRY_REVIEWED_BYPASS'],
		['DO_NOT_LOG_FIXTURE', [], 'RETRY_REVIEWED_RESPONSE'],
		['HIT', [], 'RETRY_REVIEWED_RESPONSE'],
	] as [$diagnostic, $cookies, $expected]) {
		$failure = VectorCacheEligibility::reviewedResponseFailure($diagnostic, $cookies);
		$check($failure === $expected, 'Reviewed Vector failure classification is bounded');
		$json = json_encode(['pageId' => 99, 'state' => $failure], JSON_THROW_ON_ERROR);
		$check(CachePreparationResults::knownVectorFailure(99, $json) === $expected,
			'The same diagnostic survives a failed child process');
		$check(!CachePreparationResults::interpret('vector', 99, 0, $json)['ok'],
			'No diagnostic failure can acknowledge a page, even on exit zero');
		$check(!str_contains($json, 'DO_NOT_LOG_FIXTURE') && !str_contains($json, $chronologyCookie),
			'Neither private response values nor arbitrary diagnostics enter reports');
	}

	$queue = new CachePreparationQueue($root, 'fr');
	$coordinator = new CachePreparationCoordinator($queue);
	$lock = $queue->tryLockWorker();
	$check(is_resource($lock), 'First worker owns its per-wiki lock');
	$check($queue->tryLockWorker() === false, 'Second worker cannot overlap');
	fclose($lock);
	$lock = $queue->tryLockWorker();
	$check(is_resource($lock), 'Stopped worker releases the durable lock');
	fclose($lock);

	$queue->enqueue(11, 100);
	$calls = [];
	$prepare = static function (string $phase, int $pageId) use (&$calls): array {
		$calls[] = [$phase, $pageId];
		return ['ok' => true, 'status' => 'HIT'];
	};
	$done = $coordinator->process($queue->current(11),
		static fn(int $id): ?int => 100, $prepare);
	$check($done['state'] === 'acknowledged' && count($done['phases']) === 3,
		'Revision acknowledged only after all three successful phases');
	$check(array_column($calls, 0) === CachePreparationCoordinator::PHASES,
		'The three caches run sequentially in the declared order');
	$check($queue->current(11) === null, 'Completed record is removed');

	// A persistent cooldown is not a cache hit, even across a worker restart.
	$coolQueue = new CachePreparationQueue($root, 'cooldown');
	$coolQueue->enqueue(21, 100);
	$coolQueue->enqueue(22, 200);
	$coolCoordinator = new CachePreparationCoordinator($coolQueue);
	$oldRequest = $coolQueue->current(21);
	$coolCalls = [];
	$refusal = static function (string $phase) use (&$coolCalls): array {
		$coolCalls[] = $phase;
		return ['ok' => $phase !== 'minerva',
			'status' => $phase === 'minerva' ? 'BYPASS-parser-revision' : 'REUSED'];
	};
	$coolLatest = static fn(int $id): ?int => $id === 21 ? 100 : 200;
	$public = static fn(int $id): ?string => 'public-identity';
	$check($coolCoordinator->process($oldRequest, $coolLatest, $refusal, $public)['state'] === 'retry' &&
		$coolCalls === ['vector', 'minerva'], 'A real refusal remains an incomplete request');
	$marked = $coolQueue->current(21);
	$check($marked['generation'] === $oldRequest['generation'] &&
		$marked['revisionId'] === 100 && CachePreparationQueue::retryDeferred($marked),
		'The exact original generation receives a bounded retry marker');
	$at = $marked['retryAt'];
	$check(CachePreparationQueue::retryDeferred($marked, $at + 899) &&
		!CachePreparationQueue::retryDeferred($marked, $at + 900) &&
		!CachePreparationQueue::retryDeferred($marked, $at - 1),
		'Cooldown expires at 15 minutes and cannot become infinite after clock rollback');
	$check($coolQueue->deferRetry($oldRequest, 'BYPASS-parser-revision', $at + 30) &&
		$coolQueue->current(21) === $marked, 'Repeated reports do not extend an existing delay');
	$reopened = new CachePreparationQueue($root, 'cooldown');
	$coolCoordinator = new CachePreparationCoordinator($reopened);
	$coolCalls = [];
	$check($coolCoordinator->process($oldRequest, $coolLatest, $refusal, $public)['state'] === 'retry-cooldown' &&
		$coolCalls === [] && $reopened->current(21) === $marked,
		'Reopened worker checks fresh durable scheduling state and does not render or acknowledge');
	$check(count($reopened->pending(2, true)) === 2 &&
		array_column($reopened->pending(1, true, true), 'pageId') === [22],
		'Preview sees deferred records; due-only selection does not let them starve later work');
	$check($coolCoordinator->processUnqueued(21, 100, $coolLatest, $refusal, $public)['state'] === 'retry-cooldown' &&
		$coolCalls === [] && $reopened->current(21) === $marked,
		'Historical scan cannot repeat or complete a queued cooling page');
	$closedWindow = new CachePreparationCoordinator($reopened, static fn(): ?Closure => null);
	$check($closedWindow->process($marked, $coolLatest, $refusal, $public)['state'] === 'graph-deferred' &&
		$coolCalls === [], 'Existing graph gate still takes precedence');
	$check($reopened->recordRestoredPage(21, $coolLatest) &&
		!CachePreparationQueue::retryDeferred($reopened->current(21)) &&
		!$reopened->deferRetry($marked, 'BYPASS-parser-revision'),
		'Restoration at identical revision cannot inherit a previous generation cooldown');
	$check(!$reopened->deferRetry($reopened->current(21), 'HTTP_429') &&
		!$reopened->deferRetry($reopened->current(21), 'BYPASS-extension-veto'),
		'Unknown and transient failures retain existing handling');
	foreach (['BYPASS-parser-proof-missing', 'BYPASS-mobile-profile'] as $reason) {
		$check($reopened->deferRetry($reopened->current(21), $reason, time() - 901) &&
			!CachePreparationQueue::retryDeferred($reopened->current(21)),
			'Explicit refusal expires normally: ' . $reason);
	}
	$check($coolCoordinator->process($reopened->current(21), $coolLatest,
		static fn(): array => ['ok' => true, 'status' => 'REUSED'], $public)['state'] === 'acknowledged' &&
		$reopened->current(21) === null, 'An expired delay permits real preparation and exact acknowledgement');

	// The daily and parallel cursors must not immediately repeat a known
	// refusal just because the renderer found the page outside the queue.
	$scanQueue = new CachePreparationQueue($root, 'scan-cooldown');
	$scanFailures = new \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures($scanQueue);
	$scanDeferral = new \MediaWiki\Extension\Wikidebates\Reading\DailyCacheDeferral($scanQueue, $scanFailures);
	$scanCoordinator = new CachePreparationCoordinator($scanQueue);
	$scanLatest = static fn(): int => 100;
	$scanResult = $scanCoordinator->processUnqueued(31, 100, $scanLatest,
		static fn(): array => ['ok' => false, 'status' => 'RETRY_REVIEWED_RETAINED_FILE'], $public);
	$check($scanResult['state'] === 'retry' && $scanQueue->current(31) === null,
		'A scan refusal is not a cache success or an edit acknowledgement');
	$check($scanDeferral->enqueue(31, $scanLatest, 'RETRY_REVIEWED_RETAINED_FILE', true, $scanResult) &&
		CachePreparationQueue::retryDeferred($scanQueue->current(31)) &&
		$scanFailures->summary()['open'] === 1,
		'The first daily refusal is durably queued with its failure and cooldown');
	$scanQueue = new CachePreparationQueue($root, 'scan-cooldown');
	$check($scanQueue->pending(10, true, true) === [] &&
		count($scanQueue->pending(10, true)) === 1,
		'Worker restart preserves the cooldown without losing the queued page');
	$scanResult['pageId'] = 32;
	$check($scanQueue->enqueueAfterScanFailure(32, 100, $scanResult) &&
		CachePreparationQueue::retryDeferred($scanQueue->current(32)),
		'Parallel deferral can publish the same atomic retry marker');
	$scanResult['pageId'] = 33;
	$check($scanQueue->enqueueAfterScanFailure(33, 101, $scanResult) &&
		!CachePreparationQueue::retryDeferred($scanQueue->current(33)),
		'A newer primary revision must not inherit the previous revision refusal');
	$scanQueue->enqueue(34, 100);
	$originalScanRequest = $scanQueue->current(34);
	$scanResult['pageId'] = 34;
	$check(!$scanQueue->enqueueAfterScanFailure(34, 100, $scanResult) &&
		$scanQueue->current(34) === $originalScanRequest,
		'An edit or restoration that arrived during a scan keeps its exact generation and remains due');
	$scanResult['pageId'] = 35;
	$scanResult['phases'] = ['minerva' => 'HTTP_429'];
	$check($scanQueue->enqueueAfterScanFailure(35, 100, $scanResult) &&
		!CachePreparationQueue::retryDeferred($scanQueue->current(35)),
		'Transient service failures do not inherit page-local scheduling policy');
	$scanResult['pageId'] = 36;
	$scanResult['phases'] = ['vector' => 'RETRY_REVIEWED_PARSER_EXPIRY'];
	$scanResult['state'] = 'graph-deferred';
	$check($scanQueue->enqueueAfterScanFailure(36, 100, $scanResult) &&
		!CachePreparationQueue::retryDeferred($scanQueue->current(36)),
		'A graph refusal does not establish a page-local cooldown');

	// The bounded direct batch can leave due records for the daily scan.
	$scanCoordinator = new CachePreparationCoordinator($scanQueue);
	$scanQueue->enqueue(37, 100);
	$due = $scanQueue->current(37);
	$check($scanQueue->deferRetry($due, 'RETRY_REVIEWED_RETAINED_FILE', time() - 901),
		'Fixture uses an expired marker');
	$reject = static fn(): array => ['ok' => false, 'status' => 'RETRY_REVIEWED_RETAINED_FILE'];
	$check($scanCoordinator->processUnqueued(37, 100, $scanLatest, $reject, $public)['state'] === 'retry' &&
		CachePreparationQueue::retryDeferred($scanQueue->current(37)) &&
		$scanQueue->current(37)['generation'] === $due['generation'],
		'An actual daily retry renews the expired delay without changing generation');
	$scanQueue->enqueue(38, 100);
	$oldScanGeneration = $scanQueue->current(38)['generation'];
	$restoreDuringScan = static function () use ($scanQueue, $scanLatest, $reject): array {
		$scanQueue->recordRestoredPage(38, $scanLatest);
		return $reject();
	};
	$check($scanCoordinator->processUnqueued(38, 100, $scanLatest, $restoreDuringScan, $public)['state'] === 'retry' &&
		$scanQueue->current(38)['generation'] !== $oldScanGeneration &&
		!CachePreparationQueue::retryDeferred($scanQueue->current(38)),
		'A same-revision restoration during the scan must remain due');
	$scanQueue->enqueue(39, 100);
	$primary = 100;
	$currentPrimary = static function () use (&$primary): int { return $primary; };
	$changeDuringScan = static function () use (&$primary, $reject): array {
		$primary = 101;
		return $reject();
	};
	$check($scanCoordinator->processUnqueued(39, 100, $currentPrimary, $changeDuringScan, $public)['state'] === 'retry' &&
		!CachePreparationQueue::retryDeferred($scanQueue->current(39)),
		'A changed primary revision must not receive the old retry marker');

	// A full queue of expired page-local refusals must not starve older
	// unattempted work merely because it appears later in the directory.
	$fairQueue = new CachePreparationQueue($root, 'fair-due');
	$fixtureNow = time();
	for ($id = 1; $id <= 61; $id++) {
		$fairQueue->enqueue($id, 100);
		$record = $fairQueue->current($id);
		$record['queuedAt'] = $fixtureNow - ($id === 61 ? 1800 : 3600);
		$fixturePath = $root . '/' . hash('sha256', 'fair-due') . '/' . $id . '.json';
		file_put_contents($fixturePath, json_encode($record, JSON_THROW_ON_ERROR));
		if ($id !== 61) {
			$check($fairQueue->deferRetry($record, 'RETRY_REVIEWED_BYPASS', $fixtureNow - 1000),
				'An expired reviewed refusal remains an exact-generation pending request');
		}
	}
	$fairQueue = new CachePreparationQueue($root, 'fair-due');
	$firstBatch = array_column($fairQueue->pending(50, true, true), 'pageId');
	$check(count($firstBatch) === 50 && $firstBatch[0] === 61 && !in_array(60, $firstBatch, true),
		'An older unattempted edit precedes even expired refusals; bounded batch is deterministic');
	$fairCoordinator = new CachePreparationCoordinator($fairQueue);
	$attempted = $fairQueue->current(61);
	$vectorRefuses = static fn(string $phase): array =>
		['ok' => false, 'status' => 'RETRY_REVIEWED_PARSER_PROOF'];
	$check($fairCoordinator->process($attempted, static fn(): int => 100, $vectorRefuses, $public)['state'] === 'retry' &&
		CachePreparationQueue::retryDeferred($fairQueue->current(61)),
		'A reviewed Vector parser refusal cools down but is not acknowledged');
	$check($fairQueue->current(61)['generation'] === $attempted['generation'] &&
		!in_array(61, array_column($fairQueue->pending(50, true, true), 'pageId'), true),
		'The persisted marker keeps the original generation and lets other work advance');

	// A full reconstruction may acquire a new page generation, never a new contract.
	$windowClass = \MediaWiki\Extension\Wikidebates\Reading\ReconstructionGraphWindow::class;
	$oldFence = ['contract' => 'contract-a', 'epoch' => 7];
	$newFence = ['contract' => 'contract-a', 'epoch' => 8];
	$otherFence = ['contract' => 'contract-b', 'epoch' => 8];
	$check($windowClass::matchesExpected($oldFence, $oldFence, false) &&
		!$windowClass::matchesExpected($newFence, $oldFence, false) &&
		$windowClass::matchesExpected($newFence, $oldFence, true) &&
		!$windowClass::matchesExpected($otherFence, $oldFence, true) &&
		!$windowClass::matchesExpected(null, $oldFence, true),
		'Rolling page admission accepts only a clean new generation of the original contract');

	// Exercise the real queue and coordinator with a changing graph window.
	// An unavailable seal must not mark a page prepared, or issue any GET.
	$guardQueue = new CachePreparationQueue($root, 'reviewed-fr');
	$guardQueue->enqueue(11, 100);
	$original = $guardQueue->current(11);
	$generation = 7;
	$available = false;
	$guarded = new CachePreparationCoordinator($guardQueue,
		static function () use (&$generation, &$available): ?Closure {
			if (!$available) { return null; }
			$expected = $generation;
			return static function () use (&$generation, &$available, $expected): bool {
				return $available && $generation === $expected;
			};
		});
	$latest = static fn(int $id): ?int => 100;
	$identity = static fn(int $id): ?string => 'public-identity';
	$guardCalls = [];
	$guardPrepare = static function (string $phase) use (&$guardCalls): array {
		$guardCalls[] = $phase;
		return ['ok' => true, 'status' => 'REUSED'];
	};
	$check($guarded->process($original, $latest, $guardPrepare, $identity)['state'] === 'graph-deferred' &&
		$guardCalls === [] && $guardQueue->current(11) === $original,
		'Unavailable graph neither renders nor acknowledges a direct edit');
	$check($guarded->processUnqueued(12, 100, $latest, $guardPrepare, $identity)['state'] === 'graph-deferred' &&
		$guardCalls === [], 'Unavailable graph cannot complete a historical page');
	$available = true;
	$changeDuringPhase = static function (string $phase) use (&$generation, $guardPrepare): array {
		$result = $guardPrepare($phase);
		$generation++;
		return $result;
	};
	$check($guarded->process($original, $latest, $changeDuringPhase, $identity)['state'] === 'graph-deferred' &&
		$guardCalls === ['vector'] && $guardQueue->current(11) === $original,
		'New graph generation during Vector defers remaining phases and retains exact queue record');
	$guardCalls = [];
	$check($guarded->processUnqueued(12, 100, $latest, $changeDuringPhase, $identity)['state'] === 'graph-deferred' &&
		$guardCalls === ['vector'], 'Generation change cannot complete or checkpoint historical page');
	$guardCalls = [];
	$check($guarded->process($original, $latest, $guardPrepare, $identity)['state'] === 'acknowledged' &&
		$guardQueue->current(11) === null && $guardCalls === CachePreparationCoordinator::PHASES,
		'Next clean generation resumes the same record with all normal checks');
	$guardCalls = [];
	$check($guarded->processUnqueued(12, 100, $latest, $guardPrepare, $identity)['state'] === 'complete' &&
		$guardCalls === CachePreparationCoordinator::PHASES,
		'Next clean generation rechecks the interrupted historical page from its unchanged frontier');

	$scanCalls = [];
	$scanPrepare = static function (string $phase, int $id) use (&$scanCalls): array {
		$scanCalls[] = $phase;
		return ['ok' => true, 'status' => 'REUSED'];
	};
	$scanDone = $coordinator->processUnqueued(99, 100,
		static fn(int $id): ?int => 100, $scanPrepare,
		static fn(int $id): ?string => 'public-identity');
	$check($scanDone['state'] === 'complete' &&
		$scanCalls === CachePreparationCoordinator::PHASES,
		'Historic page runs all phases exactly once in the correct order');
	$scanCalls = [];
	$scanSkipped = $coordinator->processUnqueued(99, 100,
		static fn(int $id): ?int => 100, $scanPrepare,
		static fn(int $id): ?string => null);
	$check($scanSkipped['state'] === 'skipped-nonpublic' && $scanCalls === [],
		'Nonpublic historic pages cannot generate HTML or block the cursor');
	$scanCalls = [];
	$GLOBALS['dailyScanRevision'] = 101;
	$scanChanged = $coordinator->processUnqueued(99, 100,
		static fn(int $id): ?int => $GLOBALS['dailyScanRevision'],
		$scanPrepare,
		static fn(int $id): ?string => 'public-identity');
	$check($scanChanged['state'] === 'retry-page-changed' && $scanCalls === [],
		'No page render is launched if its initial primary revision differs');
	$GLOBALS['dailyScanRevision'] = 100;
	$scanChanged = $coordinator->processUnqueued(99, 100,
		static fn(int $id): ?int => $GLOBALS['dailyScanRevision'],
		static function (string $phase) use (&$scanCalls): array {
			$scanCalls[] = $phase;
			$GLOBALS['dailyScanRevision'] = 101;
			return ['ok' => true, 'status' => 'CREATED'];
		},
		static fn(int $id): ?string => 'public-identity');
	$check($scanChanged['state'] === 'retry-page-changed' &&
		$scanCalls === ['vector'], 'Concurrent edit stops sweep after its first renderer');
	$scanCalls = [];
	$scanRate = $coordinator->processUnqueued(99, 100,
		static fn(int $id): ?int => 100,
		static function (string $phase) use (&$scanCalls): array {
			$scanCalls[] = $phase;
			return ['ok' => $phase !== 'minerva', 'status' => $phase === 'minerva' ? 'HTTP_429' : 'REUSED'];
		},
		static fn(int $id): ?string => 'public-identity');
	$check($scanRate['state'] === 'retry' && $scanCalls === ['vector', 'minerva'],
		'Rate limiting stops a historic sweep before fragment preparation');

	// The production historical callers now supply a single fresh
	// combined reader. Assert every boundary (including final) and
	// that neither legacy read is silently repeated between them.
	foreach (range(0, 7) as $failBoundary) {
		$guardReads = 0;
		$baselineReads = 0;
		$phases = [];
		$joined = $coordinator->processUnqueued(99, 100,
			static function (): never { throw new RuntimeException('Unexpected separate revision read'); },
			static function (string $phase) use (&$phases): array {
				$phases[] = $phase;
				return ['ok' => true, 'status' => 'REUSED'];
			},
			static function (int $id) use (&$baselineReads): ?string {
				$baselineReads++;
				return $id === 99 ? 'public-identity' : null;
			},
			static function (int $id, int $rev, string $token) use (&$guardReads, $failBoundary): bool {
				$guardReads++;
				return $id === 99 && $rev === 100 && $token === 'public-identity' &&
					$guardReads !== $failBoundary;
			});
		$expectedPhases = $failBoundary === 0 ? 3 : intdiv($failBoundary, 2);
		$check($baselineReads === 1 && $guardReads === ($failBoundary ?: 7) &&
			count($phases) === $expectedPhases &&
			$joined['state'] === ($failBoundary === 0 ? 'complete' : 'retry-page-changed'),
			'Combined PRIMARY guard retains every historical boundary and fails closed at ' . $failBoundary);
	}
	$guardCalls = [];
	$guardReads = 0;
	$joinedGraph = $guarded->processUnqueued(12, 100, $latest, $changeDuringPhase, $identity,
		static function () use (&$guardReads): bool { $guardReads++; return true; });
	$check($joinedGraph['state'] === 'graph-deferred' && $guardReads === 1 && $guardCalls === ['vector'],
		'Combined identity reader never substitutes for the graph fence');

	$queue->enqueue(12, 200);
	$failure = $coordinator->process($queue->current(12),
		static fn(int $id): ?int => 200,
		static fn(string $phase, int $id): array => $phase === 'minerva'
			? ['ok' => false, 'status' => 'HTTP_429'] : ['ok' => true, 'status' => 'REUSED']);
	$check($failure['state'] === 'retry' && !isset($failure['phases']['reading']),
		'Rate limiting stops this page before a reading render');
	$check($queue->current(12)['revisionId'] === 200,
		'Partial preparation does not acknowledge a queued revision');
	$done = $coordinator->process($queue->current(12),
		static fn(int $id): ?int => 200, $prepare);
	$check($done['state'] === 'acknowledged',
		'After retry the successfully prepared revision can be acknowledged');

	$queue->enqueue(13, 300);
	$GLOBALS['unitLatestRevision'] = 300;
	$changed = $coordinator->process($queue->current(13),
		static fn(int $id): ?int => $GLOBALS['unitLatestRevision'],
		static function (string $phase, int $id) use ($queue): array {
			if ($phase === 'vector') {
				$queue->enqueue(13, 301);
				$GLOBALS['unitLatestRevision'] = 301;
			}
			return ['ok' => true, 'status' => 'CREATED'];
		});
	$check($changed['state'] === 'revision-changed-or-deleted' &&
		$queue->current(13)['revisionId'] === 301,
		'Concurrent edit during a cache render cannot be acknowledged');
	$check(count($changed['phases']) === 1,
		'Later phases are not launched after revision drift');

	$queue->enqueue(14, 400);
	$late = $coordinator->process($queue->current(14),
		static fn(int $id): ?int => 401, $prepare);
	$check($late['state'] === 'revision-changed-or-deleted' &&
		$queue->current(14)['revisionId'] === 401,
		'Primary database revision repairs a missed direct-edit event');
	$queue->enqueue(15, 500);
	$calls = [];
	$deleted = $coordinator->process($queue->current(15),
		static fn(int $id): ?int => null, $prepare);
	$check($deleted['state'] === 'discarded-deleted' && $deleted['phases'] === [] &&
		$queue->current(15) === null && $calls === [],
		'Confirmed deletion removes the exact request without rendering or acknowledging caches');
	$queue->enqueue(15, 500);
	$sample = $queue->current(15);
	$reads = 0;
	$restoredDuringCheck = $coordinator->process($sample,
		static function (int $id) use (&$reads): ?int {
			return ++$reads === 1 ? null : 500;
		}, $prepare);
	$check($restoredDuringCheck['state'] === 'revision-changed-or-deleted' &&
		$queue->current(15) === $sample && $reads === 2 && $calls === [],
		'Page restored before the locked primary check retains its request');
	$check($queue->recordRestoredPage(15, static fn(int $id): ?int => 500),
		'Restoration publishes a fresh generation even for the same revision');
	$restored = $queue->current(15);
	$check($restored['generation'] !== $sample['generation'] &&
		$queue->reconcileRevision(15, 500, $sample['generation'],
			static fn(int $id): ?int => null) === 'superseded' &&
		$queue->current(15) === $restored,
		'A stale deletion cannot remove a new restoration generation');
	$lower = $coordinator->process($restored, static fn(int $id): ?int => 499, $prepare);
	$check($lower['state'] === 'revision-changed-or-deleted' &&
		$queue->current(15)['revisionId'] === 499 && $calls === [],
		'An authoritative older restored revision replaces the stale request without rendering');
	$beforeError = $queue->current(15);
	$reads = 0;
	$dbFailure = $coordinator->process($beforeError,
		static function (int $id) use (&$reads): ?int {
			if (++$reads === 1) { return null; }
			throw new RuntimeException('Primary read failed');
		}, $prepare);
	$check($dbFailure['state'] === 'retry' && $queue->current(15) === $beforeError &&
		$calls === [], 'Database errors must never be treated as deletion');
	$zero = $coordinator->process($beforeError, static fn(int $id): ?int => 0, $prepare);
	$check($zero['state'] === 'revision-changed-or-deleted' &&
		$queue->current(15) === $beforeError, 'A row with an invalid revision is not a missing row');
	$queue->enqueue(16, 600);
	$beforeSuperseded = $queue->current(16);
	$queue->enqueue(16, 601);
	$superseded = $coordinator->process($beforeSuperseded,
		static fn(int $id): ?int => 601, $prepare);
	$check($superseded['state'] === 'superseded', 'Superseded snapshot is skipped');

	$queue->enqueue(18, 700);
	$oldDirect = $queue->current(18);
	$legacyMutation = $coordinator->process($oldDirect,
		static fn(int $id): ?int => 700,
		static function (string $phase, int $id) use ($root): array {
			if ($phase === 'vector') {
				// Simulate a leftover older process publishing the historical format.
				writeLegacyJournalFixture($root, 'fr', $id, 700);
			}
			return ['ok' => true, 'status' => 'CREATED'];
		});
	$check($legacyMutation['state'] !== 'acknowledged' &&
		count($legacyMutation['phases']) === 1 &&
		$queue->current(18)['revisionId'] === 700 &&
		$queue->current(18)['generation'] !== $oldDirect['generation'],
		'A replaced generation still fences an in-flight renderer');
	foreach ([false, true] as $ready) {
		$legacy = writeLegacyJournalFixture($root, 'fr', 18, 700, $ready);
		$rejected = $coordinator->process($legacy,
			static fn(int $id): ?int => 700,
			static function (): never {
				throw new RuntimeException('Retired record must not trigger rendering');
			});
		$check($rejected['state'] === 'retired-semantic-record' &&
			$rejected['phases'] === [] && $queue->current(18) === $legacy,
			'Both historical states remain untouched and cannot start queue preparation');
		$check(!in_array(18, array_column($queue->pending(100, true), 'pageId'), true),
			'Direct-edit preparation excludes retired journals');
		$check(in_array(18, array_column($queue->pending(100), 'pageId'), true),
			'Inspection still sees retired journals');
	}
	$queue->enqueue(18, 701);
	$normalRetry = $coordinator->process($queue->current(18),
		static fn(int $id): ?int => 701, $prepare);
	$check($normalRetry['state'] === 'acknowledged' && $queue->current(18) === null,
		'A subsequent direct edit follows the normal preparation path');

	// A page can lose public-read access, have a revision suppressed, or be
	// moved without changing its page_latest. The independent primary/ACL
	// identity must therefore be checked before, between and after phases.
	$queue->enqueue(19, 701);
	$unsafeCalls = 0;
	$unsafe = $coordinator->process($queue->current(19),
		static fn(int $id): ?int => 701,
		static function () use (&$unsafeCalls): array {
			$unsafeCalls++;
			return ['ok' => true, 'status' => 'HIT'];
		},
		static fn(int $id): ?string => null);
	$check($unsafe['state'] === 'unsafe-for-anonymous-cache' &&
		$unsafeCalls === 0 && $queue->current(19) !== null,
		'Unreadable or suppressed page cannot start any HTML cache writer');

	$queue->enqueue(20, 702);
	$publicToken = 'public-identity-1';
	$publicCalls = [];
	$prewarmBlocked = $coordinator->process($queue->current(20),
		static fn(int $id): ?int => 702,
		static function (string $phase) use (&$publicCalls, &$publicToken): array {
			$publicCalls[] = $phase;
			$publicToken = null; // Read permission revoked during Vector render.
			return ['ok' => true, 'status' => 'CREATED'];
		},
		static function (int $id) use (&$publicToken): ?string { return $publicToken; });
	$check($prewarmBlocked['state'] === 'unsafe-for-anonymous-cache' &&
		$publicCalls === ['vector'] && $queue->current(20) !== null,
		'Mid-render anonymous permission revocation prevents subsequent phases and acknowledgement');

	$queue->enqueue(21, 703);
	$publicToken = 'before-move';
	$phaseCalls = 0;
	$move = $coordinator->process($queue->current(21),
		static fn(int $id): ?int => 703,
		static function () use (&$phaseCalls, &$publicToken): array {
			$phaseCalls++;
			$publicToken = 'after-move';
			return ['ok' => true, 'status' => 'CREATED'];
		},
		static function (int $id) use (&$publicToken): ?string { return $publicToken; });
	$check($move['state'] === 'public-identity-changed' && $phaseCalls === 1 &&
		$queue->current(21)['revisionId'] === 703,
		'Move or page_touched drift without a new revision cannot be acknowledged');

	$queue->enqueue(22, 704);
	$publicCalls = [];
	$stable = $coordinator->process($queue->current(22),
		static fn(int $id): ?int => 704,
		static function (string $phase) use (&$publicCalls): array {
			$publicCalls[] = $phase;
			return ['ok' => true, 'status' => 'REUSED'];
		},
		static fn(int $id): ?string => 'still-public');
	$check($stable['state'] === 'acknowledged' &&
		count($publicCalls) === 3 && $queue->current(22) === null,
		'Public page remains eligible after every stable primary/ACL check');

	$queue->enqueue(23, 705);
	$accessCalls = 0;
	$lastMoment = $coordinator->process($queue->current(23),
		static fn(int $id): ?int => 705,
		static fn(string $phase, int $id): array => ['ok' => true, 'status' => 'REUSED'],
		static function () use (&$accessCalls): ?string {
			$accessCalls++;
			// Baseline, 3 preflight checks, 3 postflight checks, final check.
			return $accessCalls >= 8 ? null : 'public';
		});
	$check($lastMoment['state'] === 'unsafe-for-anonymous-cache' &&
		$queue->current(23) !== null,
		'Permission revocation immediately before acknowledgement preserves the pending request');

	$vector = static fn(int $id, string $status): string =>
		json_encode(['pageId' => $id, 'state' => $status], JSON_THROW_ON_ERROR);
	$check(CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'CREATED'))['ok'],
		'Valid native Vector view is accepted');
	$check(CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'REUSED'))['ok'],
		'Valid pre-existing Vector file is accepted');
	$check(CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'SKIPPED_SMW_ARTICLE')) ===
		['ok' => true, 'status' => 'SKIPPED_SMW_ARTICLE'],
		'SMW custom Article pages have an explicit safe Vector no-cache status');
	$check(!CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'REJECTED_SHORT_OUTPUT'))['ok'],
		'A short HTML capture remains an error on all other Vector pages');
	$check(!CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'SKIPPED_UNKNOWN'))['ok'],
		'Unrecognized Vector skip statuses remain rejected');

	$check(CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'SKIPPED_CACHE_POLICY'))
		=== ['ok' => true, 'status' => 'SKIPPED_CACHE_POLICY'],
		'An explicit Vector policy veto is a completed skip, not a retry loop');
	$check(CachePreparationResults::interpret('vector', 17, 0,
		$vector(17, 'SKIPPED_REDIRECT_OR_INVALID'))['ok'],
		'An intentional Vector redirect exclusion must not stall other cache preparation');
	$queue->enqueue(24, 706);
	$policyPhases = [];
	$policySkip = $coordinator->process($queue->current(24),
		static fn(int $id): ?int => 706,
		static function (string $phase, int $id) use (&$policyPhases): array {
			$policyPhases[] = $phase;
			return $phase === 'vector'
				? CachePreparationResults::interpret('vector', $id, 0,
					json_encode(['pageId' => $id, 'state' => 'SKIPPED_CACHE_POLICY'], JSON_THROW_ON_ERROR))
				: ['ok' => true, 'status' => 'REUSED'];
		});
	$check($policySkip['state'] === 'acknowledged' &&
		$policyPhases === CachePreparationCoordinator::PHASES && $queue->current(24) === null,
		'Vector cache exclusion still prepares Minerva and Lecture before acknowledging');
	$check(!CachePreparationResults::interpret('vector', 17, 0, $vector(17, 'WRITE_FAILED'))['ok'],
		'Failed Vector publication is rejected');
	$check(!CachePreparationResults::interpret('vector', 17, 0, $vector(18, 'CREATED'))['ok'],
		'Wrong target page ID is rejected');
	$reading = static fn(int $id, int $count, array $statuses): string =>
		json_encode(['target_page_id' => $id, 'complete' => true,
			'inspected' => $count, 'statuses' => $statuses], JSON_THROW_ON_ERROR);
	$check(CachePreparationResults::interpret('reading', 17, 0,
		$reading(17, 1, ['already-valid' => 1]))['ok'],
		'Reused fragment is accepted');
	$check(CachePreparationResults::interpret('reading', 17, 0,
		$reading(17, 0, []))['ok'], 'A nonargument page skips the reading phase');
	$check(CachePreparationResults::interpret('reading', 17, 0,
		$reading(17, 1, ['deferred-no-html' => 1])) ===
		['ok' => true, 'status' => 'deferred-no-html'],
		'No full HTML available defers unattended fragment preparation without parsing');
	$check(CachePreparationResults::interpret('reading', 17, 0,
		$reading(17, 1, ['deferred-reviewed-html' => 1])) ===
		['ok' => false, 'status' => 'deferred-reviewed-html'],
		'Missing reviewed HTML retains the pending queue record');
	$check(!CachePreparationResults::interpret('reading', 17, 0,
		$reading(17, 1, ['not-stored' => 1]))['ok'],
		'Failed fragment storage preserves the pending queue record');

	$minerva = static fn(array $statuses): string =>
		'Starting Minerva prewarm: wiki=fr' . "\n" .
		'Completed 1 pages; ' . json_encode($statuses, JSON_THROW_ON_ERROR) . "\n";
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['HIT' => 1, 'bypassReasons' => []]))['ok'],
		'Validated Minerva HIT is accepted');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['LOCAL_HIT' => 1, 'bypassReasons' => []])) ===
		['ok' => true, 'status' => 'LOCAL_HIT'],
		'Exact local Minerva hit avoids anonymous HTTP and is accepted');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['SKIPPED_SMW_ARTICLE' => 1, 'bypassReasons' => []])) ===
		['ok' => true, 'status' => 'SKIPPED_SMW_ARTICLE'],
		'Explicit SMW custom Article classification is a safe no-HTTP exclusion');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['SKIPPED_FLOW_BOARD' => 1, 'bypassReasons' => []])) ===
		['ok' => true, 'status' => 'SKIPPED_FLOW_BOARD'],
		'Explicit Flow board content model reports safe no-HTTP Minerva exclusion');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['MISS' => 1, 'bypassReasons' => []]))['ok'],
		'Validated Minerva MISS publication is accepted');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['not-public' => 1]]))['ok'],
		'Explicit nonpublic veto skips storing without retry');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['page' => 1]]))['ok'],
		'Intentional mobile redirect/page exclusion is a completed skip');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['redirect' => 1]]))['ok'],
		'Mobile redirect after rendering must not block the preparation queue');
	$check(!CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['storage-error' => 1]]))['ok'],
		'Storage error cannot be acknowledged as a safe Minerva bypass');
	$check(!CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['SKIPPED_UNKNOWN_ARTICLE' => 1, 'bypassReasons' => []]))['ok'],
		'Unknown explicit skip labels remain untrusted and must stop the scan');
	$check(!CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['NO_HEADER' => 1, 'bypassReasons' => []]))['ok'],
		'Missing diagnostics cannot silently become completion');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['NO_HEADER' => 1, 'bypassReasons' => []])) ===
		['ok' => false, 'status' => 'NO_HEADER'],
		'A missing diagnostic header is reported without acknowledging the page');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['UNKNOWN_HEADER' => 1, 'bypassReasons' => []])) ===
		['ok' => false, 'status' => 'UNKNOWN_HEADER'],
		'Unknown Minerva header is reported and blocks the cursor');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['HTTP_404' => 1, 'bypassReasons' => []])) ===
		['ok' => false, 'status' => 'HTTP_404'],
		'HTTP 404 is distinguishable from a cache HIT without being accepted');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['header-set-cookie' => 1]])) ===
		['ok' => true, 'status' => 'BYPASS-header-set-cookie'],
		'A Set-Cookie output is never cached; daily scans must safely skip it');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['header-authorization' => 1]])) ===
		['ok' => false, 'status' => 'BYPASS-header-authorization'],
		'Unknown response headers remain retryable, never broaden header exceptions');
	$scanCookieCalls = [];
	$scanCookie = $coordinator->processUnqueued(11, 100,
		static fn(int $id): ?int => 100,
		static function (string $phase) use (&$scanCookieCalls, $minerva): array {
			$scanCookieCalls[] = $phase;
			return $phase === 'minerva'
				? CachePreparationResults::interpret('minerva', 11, 0,
					$minerva(['BYPASS' => 1, 'bypassReasons' => ['header-set-cookie' => 1]]))
				: ['ok' => true, 'status' => $phase === 'vector' ? 'SKIPPED_NONCONTENT' : 'not-an-argument'];
		},
		static fn(int $id): ?string => 'public-identity');
	$scanSmw = $coordinator->processUnqueued(17, 29,
		static fn(int $id): ?int => 29,
		static fn(string $phase, int $id): array => [
			'ok' => true, 'status' => $phase === 'minerva' ? 'SKIPPED_SMW_ARTICLE' : 'REUSED'
		],
		static fn(int $id): ?string => 'public-identity');
	$check($scanSmw['state'] === 'complete' &&
		($scanSmw['phases']['minerva'] ?? null) === 'SKIPPED_SMW_ARTICLE',
		'Resumable scan skips SMW Property and Concept mobile HTML without masking other phases');
	$scanFlow = $coordinator->processUnqueued(17, 29,
		static fn(int $id): ?int => 29,
		static fn(string $phase, int $id): array => [
			'ok' => true, 'status' => $phase === 'minerva' ? 'SKIPPED_FLOW_BOARD' :
				($phase === 'reading' ? 'not-an-argument' : 'SKIPPED_NONCONTENT')
		],
		static fn(int $id): ?string => 'public-identity');
	$check($scanFlow['state'] === 'complete' &&
		($scanFlow['phases']['minerva'] ?? null) === 'SKIPPED_FLOW_BOARD',
		'Resumable scan advances past Flow board without a fabricated anonymous cache');
	$check($scanCookie['state'] === 'complete' &&
		($scanCookie['phases']['minerva'] ?? null) === 'BYPASS-header-set-cookie' &&
		$scanCookieCalls === CachePreparationCoordinator::PHASES,
		'The scan can advance past an uncachable cookie-setting response without saving Minerva HTML');
	$deadline = CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['parser-deadline-elapsed' => 1]]));
	$check($deadline === ['ok' => false, 'status' => 'BYPASS-parser-deadline-elapsed'],
		'An elapsed deadline must preserve the pending queue, not be acknowledged as a no-cache policy');
	$check(!CachePreparationCoordinator::hasExplicitNoCachePolicy([
		'vector' => 'SKIPPED_CACHE_POLICY', 'minerva' => $deadline['status']
	]), 'A transient mobile deadline cannot complete a no-cache race');
	$check(!CachePreparationCoordinator::hasExplicitNoCachePolicy([
		'vector' => 'SKIPPED_CACHE_POLICY',
		'minerva' => 'android=BYPASS-parser-expiry;iphone=BYPASS-parser-deadline-elapsed'
	]), 'Mixed mobile outcomes cannot prove an explicit no-cache policy');
	$check(CachePreparationCoordinator::hasExplicitNoCachePolicy([
		'vector' => 'SKIPPED_CACHE_POLICY', 'minerva' => 'BYPASS-parser-expiry'
	]), 'Existing explicit legacy no-cache classification is preserved');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['storage-error' => 1]])) ===
		['ok' => false, 'status' => 'BYPASS-storage-error'],
		'Storage failures remain fatal and expose a bounded safe reason');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['busy' => 1]])) ===
		['ok' => false, 'status' => 'BYPASS-busy'],
		'Concurrent cache fills are not acknowledged as completed');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['BYPASS' => 1, 'bypassReasons' => ['unsafe\nvalue' => 1]])) ===
		['ok' => false, 'status' => 'BYPASS-invalid-reason'],
		'Untrusted bypass labels never appear unescaped in logs');
	$check(CachePreparationResults::interpret('minerva', 17, 0,
		$minerva(['HTTP_200' => 1, 'MISS' => 1, 'bypassReasons' => []])) ===
		['ok' => false, 'status' => 'minerva-not-prepared'],
		'Multiple conflicting statuses cannot be accepted or reported as one result');
	$check(!CachePreparationResults::interpret('minerva', 17, 7,
		$minerva(['HIT' => 1, 'bypassReasons' => []]))['ok'],
		'Nonzero process exit always rejects even an apparently successful body');

	mkdir($root . '/maintenance', 0700);
	$script = <<<'PHP'
<?php
$pageId = 0;
foreach ($argv as $arg) {
	if (str_starts_with($arg, '--page-id=')) { $pageId = (int)substr($arg, 10); }
}
if ($pageId === 99) { exit(2); }
if ($pageId === 98) {
	echo json_encode(['pageId' => 98, 'state' => 'RETRY_REVIEWED_COOKIE_CHRONOLOGY']), "\n";
	exit(1);
}
switch ($argv[1] ?? '') {
	case 'Wikidebates:prepareVectorViewCache':
		echo json_encode(['pageId' => $pageId, 'state' => 'REUSED']), "\n";
		break;
	case 'Wikidebates:prepareReadingCache':
		echo json_encode(['target_page_id' => $pageId, 'complete' => true,
			'inspected' => 1, 'statuses' => ['already-valid' => 1]]), "\n";
		break;
	case 'MinervaFileCache:prewarm':
		if ($pageId === 96 || $pageId === 95) {
			$iphone = in_array('--device=iphone', $argv, true);
			$paced = in_array('--pace-before-http', $argv, true);
			if ($paced !== ($iphone && $pageId === 96)) { exit(7); }
			$state = $iphone || $pageId === 95 ? 'LOCAL_HIT' : 'MISS';
			echo 'Completed 1 pages; ', json_encode([$state => 1, 'bypassReasons' => []]), "\n";
			break;
		}
		if (in_array('--pace-before-http', $argv, true)) { exit(7); }
		echo 'Completed 1 pages; ', json_encode(['HIT' => 1, 'bypassReasons' => []]), "\n";
		break;
	default:
		exit(5);
}
PHP;
	file_put_contents($root . '/maintenance/run.php', $script);
	$commands = new CachePreparationCommands($root, 'fr', 250, 10);
	foreach (CachePreparationCoordinator::PHASES as $phase) {
		$check($commands->prepare($phase, 17)['ok'],
			'Real shell-free subprocess runner accepts correct ' . $phase . ' report');
		$check(!$commands->prepare($phase, 99)['ok'],
			'Real shell-free subprocess runner rejects failing ' . $phase . ' exit');
	}
	$check($commands->prepare('vector', 98) === ['ok' => false, 'status' => 'RETRY_REVIEWED_COOKIE_CHRONOLOGY'],
		'Failed Vector subprocess preserves only a known bounded JSON diagnostic');
	$dual = new CachePreparationCommands($root, 'fr', 250, 10, ['android', 'iphone']);
	$dualStarted = microtime(true);
	$dualResult = $dual->prepare('minerva', 17);
	$check($dualResult ===
		['ok' => true, 'status' => 'android=HIT;iphone=HIT'],
		'Two distinct mobile variants are coordinated within a single Minerva phase');
	$check(microtime(true) - $dualStarted >= 0.2,
		'Coordinated variants with actual HTTP output are spaced before the second GET');
	// Keep the real old-Farm fallback above. Advertise the new versioned
	// class only after testing that path, without requiring the Farm update.
	if (!defined(\MediaWiki\Extension\MinervaFileCache\TargetedHttpPacing::class . '::VERSION')) {
		class TestTargetedHttpPacingCapability { public const VERSION = 1; }
		class_alias(TestTargetedHttpPacingCapability::class,
			\MediaWiki\Extension\MinervaFileCache\TargetedHttpPacing::class);
	}
	$modern = new CachePreparationCommands($root, 'fr', 1500, 10, ['android', 'iphone']);
	$started = hrtime(true);
	$check($modern->prepare('minerva', 96) ===
		['ok' => true, 'status' => 'android=MISS;iphone=LOCAL_HIT'],
		'After a first-device HTTP request, only the second child receives deferred pacing');
	$localPairMs = (hrtime(true) - $started) / 1000000;
	$check($modern->prepare('minerva', 95) ===
		['ok' => true, 'status' => 'android=LOCAL_HIT;iphone=LOCAL_HIT'],
		'Two local hits request no pacing at all');
	echo json_encode(['type' => 'mobile_pacing_routing_fixture',
		'configured_delay_ms' => 1500, 'mock_miss_then_local_ms' => round($localPairMs, 2)],
		JSON_THROW_ON_ERROR) . "\n";
	try {
		new CachePreparationCommands($root, 'fr', 250, 10, ['android', 'android']);
		throw new RuntimeException('Duplicate mobile variant accepted');
	} catch (InvalidArgumentException $e) {
		$check(true, 'Duplicate mobile variant selection is rejected');
	}
	$check((new CachePreparationQueue($root, 'en'))->pending() === [],
		'No subprocess can accidentally alter the other wiki queue');

	echo json_encode(['assertions' => $checks, 'result' => 'PASS'], JSON_THROW_ON_ERROR) . "\n";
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
