<?php

/**
 * TEST ONLY: actual hourly maintenance class, coordinator, private file queue,
 * ledger and SQLite revision metadata. Only the graph-window and renderer
 * boundaries are simulated. No live graph certification or cache publication.
 */
define('WD_TEST_STRUCTURAL_QUEUE_WORKER', true);
require __DIR__ . '/queueStructuralCooldownMediaWiki.php';

use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCommands;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationResults;
use MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow;

final class WDHourlyGraphWindowFixture {
	public static bool $available = true;

	public static function open(?array $expected = null): ?Closure {
		return self::$available ? static fn(): bool => self::$available : null;
	}
}

final class WDHourlyRendererFixture {
	public static array $reasons = [];
	public static array $calls = [];

	public function __construct(string $root, string $wiki, int $delay, int $timeout, array $devices) {
		check($root === MW_INSTALL_PATH && $wiki === 'wikidebates_test',
			'Only the isolated fixture can instantiate this double');
	}

	public function prepare(string $phase, int $id): array {
		self::$calls[] = [$id, $phase];
		// Exercise the genuine child report interpreter, not a permissive
		// replacement of CachePreparationCoordinator's success criteria.
		$out = match ($phase) {
			'vector' => json_encode(['pageId' => $id, 'state' => 'LOCAL_HIT',
				'mode' => 'reviewed-local'], JSON_THROW_ON_ERROR),
			'reading' => json_encode(['target_page_id' => $id, 'complete' => true,
				'inspected' => 1, 'statuses' => ['already-valid' => 1]], JSON_THROW_ON_ERROR),
			'minerva' => 'Completed 1 pages; ' . json_encode(
				isset(self::$reasons[$id]) ? ['BYPASS' => 1,
					'bypassReasons' => [self::$reasons[$id] => 1]] : ['LOCAL_HIT' => 1],
				JSON_THROW_ON_ERROR),
			default => throw new RuntimeException('Unexpected fixture phase'),
		};
		return CachePreparationResults::interpret($phase, $id, 0, $out);
	}
}

check(!class_exists(GraphPreparationWindow::class, false) &&
	!class_exists(CachePreparationCommands::class, false), 'No replacing already loaded production services');
check(class_alias(WDHourlyGraphWindowFixture::class, GraphPreparationWindow::class, false),
	'Isolated graph-window fixture');
check(class_alias(WDHourlyRendererFixture::class, CachePreparationCommands::class, false),
	'Isolated renderer fixture');
(static function (): void {
	require_once dirname(__DIR__) . '/maintenance/prepareDailyCaches.php';
})();

final class WDHourlyMaintenanceFixture extends PrepareDailyCaches {
	public string $json = '';

	protected function output($out, $channel = null) {
		$this->json .= $out;
	}
}

$run = static function (bool $execute = true): array {
	$worker = new WDHourlyMaintenanceFixture();
	$worker->setOption('queue-only', true);
	$worker->setOption('limit', '50');
	$worker->setOption('queue-limit', '50');
	$worker->setOption('max-seconds', '840');
	$worker->setOption('delay-ms', '0');
	if ($execute) {
		$worker->setOption('execute', true);
	}
	check($worker->execute(), 'Actual maintenance method completed');
	$report = json_decode($worker->json, true, 512, JSON_THROW_ON_ERROR);
	same(73, $report['start_after'], 'No historical cursor movement at start');
	same(73, $report['last_page_id'], 'No historical cursor movement at end');
	same(0, $report['scan_processed'], 'No history scan');
	return $report;
};

// The real metadata fixture above is isolated and may be discarded here.
// Its earlier error ledger history remains; only open records are resolved.
foreach ($q->pending(100) as $record) {
	check($q->acknowledge($record['pageId'], $record['revisionId'], $record['generation']),
		'Clean only disposable fixture queue');
	$failures->resolved($record['pageId']);
}
$lock = $q->tryLockWorker();
check(is_resource($lock), 'Acquire actual worker lock for fixture cursor');
$q->saveDailyCursor(73);
fclose($lock);
$expectedHeld = [];
for ($id = 201; $id <= 222; $id++) {
	[$namespace, $model, $lang, $reason] = match ($id) {
		220 => [NS_MEDIAWIKI, 'css', $language, 'parser-proof-missing'],
		221 => [NS_MEDIAWIKI, 'javascript', $language, 'parser-proof-missing'],
		222 => [NS_HELP, 'wikitext', $other, 'mobile-profile'],
		default => [NS_FILE, 'wikitext', $language, 'parser-revision'],
	};
	$record = $insert($id, $namespace, $model, $lang);
	WDHourlyRendererFixture::$reasons[$id] = $reason;
	$expectedHeld[$id] = $record;
}
$first = $run();
same(22, $first['queue_processed'], 'All unmarked failures require actual attempt');
same(0, $first['queue_acknowledged'], 'No false success');
same(22, $first['queue_deferred'], 'All child refusals remain visible');
same(0, $first['queue_cooldown'], 'No old error implicitly deferred');
same(44, count(WDHourlyRendererFixture::$calls), 'Vector and Minerva attempted on each failure');
foreach ($expectedHeld as $id => $record) {
	same($record, $q->current($id), 'Exact failed request retained');
	check($failures->cooldownCandidate($id) !== null, 'Failure earns generation-bound marker');
}
$ledger = $failures->summary(30);
same(22, $ledger['open'], '22 unresolved failures');
WDHourlyRendererFixture::$calls = [];
$second = $run();
same(22, $second['queue_cooldown'], 'Next hourly pass holds all 22');
same(0, $second['queue_processed'], 'No simulated render on held entries');
same(0, $second['queue_acknowledged'], 'Held entries are not complete');
same([], WDHourlyRendererFixture::$calls, 'No renderer invocation on held entries');
same($ledger, $failures->summary(30), 'Held entries do not increment attempt count');
$preview = $run(false);
same(22, $preview['queue_processed'], 'Preview retains old selection behavior');
check(!array_key_exists('queue_cooldown', $preview), 'Preview never defers work');
same([], WDHourlyRendererFixture::$calls, 'Preview cannot render');

// No reliance on directory iteration order: with 72 entries every one
// of the 50 healthy requests must be processed, regardless of held order.
for ($id = 301; $id <= 350; $id++) {
	$insert($id, NS_MAIN, 'wikitext', $language);
}
$db->insert('categorylinks', ['cl_from' => 301, 'cl_to' => ArgumentCategory::dbKey($c),
	'cl_timestamp' => '20260101000000'], __METHOD__);
$third = $run();
same(50, $third['queue_processed'], 'Healthy pages retain full hourly quota');
same(50, $third['queue_acknowledged'], 'All simulated healthy reports acknowledged');
same(0, $third['queue_deferred'] ?? 0, 'No new errors');
same(22, count($q->pending(100)), 'Exactly original failed requests remain');
same($ledger, $failures->summary(30), 'No silent error resolution');
same(101, count(WDHourlyRendererFixture::$calls), '50 Vector, 50 Minerva, 1 Reading');
check(in_array([301, 'reading'], WDHourlyRendererFixture::$calls, true),
	'Argument still runs Reading phase');
foreach (WDHourlyRendererFixture::$calls as [$id, $phase]) {
	check($id >= 301 && $id <= 350, 'No held page was prepared');
}
WDHourlyRendererFixture::$calls = [];
$db->update('page', ['page_touched' => '20260202000000'], ['page_id' => 201], __METHOD__);
$fourth = $run();
same(21, $fourth['queue_cooldown'], 'Changed identity no longer held');
same(1, $fourth['queue_processed'], 'Only changed page attempted');
same(1, $fourth['queue_deferred'], 'Refusal recorded again');
same([[201, 'vector'], [201, 'minerva']], WDHourlyRendererFixture::$calls,
	'Only current changed page reached renderer');
same(2, $failures->cooldownCandidate(201)['attempts'], 'Actual retry increments ledger exactly once');
WDHourlyRendererFixture::$calls = [];
$record = $insert(401, NS_MAIN, 'wikitext', $language);
WDHourlyGraphWindowFixture::$available = false;
$fifth = $run();
same('graph-deferred', $fifth['stop_reason'], 'Graph unavailable stops ordinary work');
same(0, $fifth['queue_acknowledged'], 'No acknowledgement during graph outage');
same($record, $q->current(401), 'Ordinary request survives graph outage');
same([], WDHourlyRendererFixture::$calls, 'No renderer on graph outage');
same(22, $failures->summary(30)['open'], 'No false page failure on graph outage');
same(73, $q->dailyCursor(), 'Historical cursor preserved for all invocations');
echo "WD_STRUCTURAL_QUEUE_WORKER=PASS\n";
