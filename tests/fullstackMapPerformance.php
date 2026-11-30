<?php

/**
 * Real save/deferred-update and typed-map API benchmark on an isolated wiki.
 * Never load a production LocalSettings.php or connect to its database/cache.
 */
define('WD_FULLSTACK_TEST', true);
define('WD_TEST_MAP_PERFORMANCE', true);
putenv('WD_TEST_LANGUAGE=en');
putenv('WD_TEST_EXTENSIONS=ParserFunctions,Cite,SemanticMediaWiki,Variables,PageForms,ShortDescription,WikiSEO');

use MediaWiki\Api\ApiMain;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use SMW\Services\ServicesFactory;
use Wikimedia\ScopedCallback;

$variant = getenv('WD_MAP_PERF_VARIANT');
$pass = (int)getenv('WD_MAP_PERF_PASS');
$destination = getenv('WD_MAP_PERF_OUTPUT');
$socket = getenv('WD_MAP_PERF_REDIS_SOCKET');
if (!in_array($variant, ['old', 'native-with-smw', 'native-no-smw'], true) ||
	!in_array($pass, [1, 2], true) || !$destination ||
	getenv('WD_MAP_PERF_DISPOSABLE') !== '1' ||
	!$socket || !str_starts_with(dirname($socket), '/tmp/wd-map-perf.') ||
	basename($socket) !== 'redis.sock' || is_link($socket) || filetype($socket) !== 'socket') {
	throw new RuntimeException('Explicit disposable benchmark environment required');
}
// This socket belongs to the dedicated, port-disabled Redis started by CI.
$redis = new Redis();
if (!$redis->connect($socket) || !$redis->flushDB()) {
	throw new RuntimeException('Private Redis unavailable');
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';
require_once __DIR__ . '/argumentMapDom.php';

same('7.4.1', SMW_VERSION, 'Pinned SMW benchmark release');
$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check($store instanceof \SMW\SQLStore\SQLStore && $store->setup(false), 'Disposable real SQL store');
$schema = $GLOBALS;
(new \SMW\SetupFile)->loadSchema($schema);
\SMW\Globals::replace($schema);
check(\SMW\Site::isReady(), 'SMW ready');
$fsUser = \MediaWiki\User\User::newSystemUser('Wikidebates performance test', ['steal' => false]);
check($fsUser !== null, 'Synthetic writer');
check($services->getObjectCacheFactory()->getLocalClusterInstance() instanceof \Wikimedia\ObjectCache\RedisBagOStuff,
	'Real shared Redis backend');

$i18n = I18n::bundled();
$retiredKeys = fsRetiredMapKeys();
foreach (['fr', 'en'] as $lang) {
	foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $key) {
		fsSave('Property:' . $i18n->message('ArgumentMap.props', $lang, $key), '[[Has type::Text]]');
	}
	foreach (['arg_pro', 'arg_con', 'justif', 'obj', 'parent_debate'] as $key) {
		fsSave('Property:' . $i18n->message('Argument.props', $lang, $key), '[[Has type::Page]]');
	}
}
foreach (range(1, 12) as $index) {
	fsSave('WD perf child ' . $index, 'Existing child ' . $index);
}
fsFlush();

function perfMs(int $start): float {
	return (hrtime(true) - $start) / 1000000;
}

/** One real revision changes a label; every second edit also changes a relation. */
function perfSource(string $kind, string $lang, int $count, int $revision, int $relation): string {
	$columns = ['', ''];
	$split = (int)ceil($count / 2);
	foreach (range(1, $count) as $index) {
		$target = $index === $count && $relation ? 'WD perf replacement ' . $relation : 'WD perf child ' . $index;
		$label = $index === 1 ? 'Displayed 1 revision ' . $revision : 'Displayed ' . $index;
		$columns[$index <= $split ? 0 : 1] .= $target . '⟬' . $label . '⟬⟭';
	}
	$keys = $kind === 'debate' ? ['pro-arguments', 'con-arguments'] : ['justifications', 'objections'];
	return '{{#' . $kind . ':render|lang=' . $lang . '|creation-date=2026-01-01|' .
		($kind === 'debate' ? 'topic' : 'summary') . '=Performance fixture|' .
		$keys[0] . '=' . $columns[0] . '|' . $keys[1] . '=' . $columns[1] . '}}';
}

function perfCheckStored(string $name, string $kind, string $lang, int $count, int $relation): array {
	global $variant, $i18n, $retiredKeys;
	$snapshot = fsStored($name);
	$obsolete = array_intersect_key($snapshot['properties'], $retiredKeys);
	same($variant === 'native-no-smw' ? 0 : 3, count($obsolete), 'Expected historical fields: ' . $name);
	if ($variant === 'native-no-smw') {
		fsAssertNoRetiredMapFields($snapshot, $name);
	}
	$keys = $kind === 'debate' ? ['arg_pro', 'arg_con'] : ['justif', 'obj'];
	$relations = [];
	foreach ($keys as $index => $key) {
		$property = str_replace(' ', '_', $i18n->message('Argument.props', $lang, $key));
		$values = $snapshot['properties'][$property] ?? [];
		same($index === 0 ? (int)ceil($count / 2) : (int)floor($count / 2),
			count($values), 'Real Page relations retained: ' . $name . '/' . $key);
		foreach ($values as $value) {
			same(9, $value[0], 'Real Page data type');
		}
		$relations[$property] = $values;
	}
	$last = ($relation ? 'WD_perf_replacement_' . $relation : 'WD_perf_child_' . $count) . '#0##';
	check(in_array([9, $last], $relations[array_key_last($relations)], true), 'Current relation persisted');
	$bytes = 0;
	foreach ($obsolete as $values) {
		foreach ($values as $value) {
			$bytes += strlen($value[1]);
		}
	}
	return ['retired_fields' => count($obsolete), 'retired_bytes' => $bytes,
		'relations_sha256' => hash('sha256', json_encode($relations, JSON_THROW_ON_ERROR))];
}

function perfApi(string $page, string $kind, string $lang, string $mode, int $revision): array {
	$source = $mode === 'full' ? '' : 'WD perf child 1';
	$started = hrtime(true);
	$api = new ApiMain(new FauxRequest(['action' => 'wikidebatesargumentmap',
		'page' => $page, 'source' => $source, 'mode' => $mode === 'full' ? 'full' : $kind,
		'lang' => $lang, 'formatversion' => 2], false));
	$api->execute();
	$response = $api->getResult()->getResultData([], ['Strip' => 'all']);
	$wire = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	$ms = perfMs($started);
	$html = $response['wikidebatesargumentmap']['html'] ?? null;
	$label = 'Displayed 1 revision ' . $revision;
	check(is_string($html) && str_contains($html, 'wk-arg-map') && str_contains($html, $label),
		'Actual API renders current map: ' . $page . '/' . $mode);
	same($mode !== 'full', str_contains($html, '<b>' . $label . '</b>'), 'Context highlight is correct');
	$visible = trim(preg_replace('/>\s+</', '><', preg_replace('/<!--[\s\S]*?-->/', '', $html)));
	return ['ms' => $ms, 'html_sha256' => hash('sha256', $visible),
		'dom_sha256' => hash('sha256', serialize(fsArgumentMapDom($html))), 'response_bytes' => strlen($wire)];
}

$cases = [];
foreach (['fr', 'en'] as $lang) {
	foreach (['debate', 'argument'] as $kind) {
		foreach ([3, 40, 200] as $count) {
			$cases[] = [$lang, $kind, $count];
		}
	}
}
if ($pass === 2) {
	$cases = array_reverse($cases);
}
$rows = [];
foreach ($cases as [$lang, $kind, $count]) {
	$name = 'WD perf ' . $lang . ' ' . $kind . ' ' . $count;
	$title = Title::newFromText($name);
	$relation = 0;
	fsSave($name, perfSource($kind, $lang, $count, 0, $relation));
	fsFlush();
	perfCheckStored($name, $kind, $lang, $count, $relation);
	$saves = ['label' => [], 'relation' => []];
	// Two warm-up edits and eight measured edits (four of each type).
	for ($revision = 1; $revision <= 10; $revision++) {
		$edit = $revision % 2 ? 'label' : 'relation';
		if ($edit === 'relation') {
			$relation++;
		}
		$source = perfSource($kind, $lang, $count, $revision, $relation);
		$store->clear();
		$before = $services->getRevisionLookup()->getRevisionByTitle($title)->getId();
		$guard = DeferredUpdates::preventOpportunisticUpdates();
		try {
			$started = hrtime(true);
			fsSave($name, $source);
			$saveMs = perfMs($started);
			$pending = DeferredUpdates::pendingUpdatesCount();
			$started = hrtime(true);
			DeferredUpdates::doUpdates();
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
			$deferredMs = perfMs($started);
			$started = hrtime(true);
			$jobs = fsFlush();
			$jobMs = perfMs($started);
		} finally {
			ScopedCallback::consume($guard);
		}
		$after = $services->getRevisionLookup()->getRevisionByTitle($title)->getId();
		check($after > $before, 'Actual new revision, not a null edit');
		$stored = perfCheckStored($name, $kind, $lang, $count, $relation);
		if ($revision > 2) {
			$saves[$edit][] = ['save_ms' => $saveMs, 'deferred_ms' => $deferredMs,
				'job_drain_ms' => $jobMs, 'total_ms' => $saveMs + $deferredMs + $jobMs,
				'pending_after_save' => $pending, 'jobs' => $jobs] + $stored;
		}
	}
	// The final real revision is identical across variants.
	$revision = 10;
	$source = perfSource($kind, $lang, $count, $revision, $relation);
	$revisionId = $services->getRevisionLookup()->getRevisionByTitle($title)->getId();
	$render = [];
	for ($round = 0; $round < 6; $round++) {
		$store->clear();
		$parser = $services->getParserFactory()->create();
		$options = ParserOptions::newFromAnon();
		$started = hrtime(true);
		$output = $parser->parse($source, $title, $options, true, true, $revisionId);
		$elapsed = perfMs($started);
		check(str_contains($output->getRawText(), 'application/ld+json'), 'Real native page render');
		check($output->getExtensionData(\SMW\ParserData::DATA_ID) instanceof \SMW\SemanticData, 'Real semantic parser data');
		fsFlush();
		if ($round > 0) {
			$render[] = $elapsed;
		}
	}

	// Three empty-Redis openings and five warm-Redis openings per mode.
	// DB/OS and request-local MW caches are not cold. Clear the SMW Store's
	// own local state outside timing for both generations.
	$maps = [];
	foreach (['full', 'contextual'] as $mode) {
		$maps[$mode] = ['empty_redis' => [], 'warm_redis' => []];
		for ($round = 0; $round < 3; $round++) {
			check($redis->flushDB(), 'Only the disposable Redis is emptied');
			$services->getMainWANObjectCache()->clearProcessCache();
			$store->clear();
			$result = perfApi($name, $kind, $lang, $mode, $revision);
			$maps[$mode]['empty_redis'][] = $result;
			if ($variant !== 'old') {
				$reader = ArgumentMapCache::newFromServices()->read($title);
				same('candidate', $reader['status'], 'Actual native reader returns a map');
				same('wan', $reader['origin'], 'API seeded Redis; following warm calls are genuine hits');
			}
		}
		for ($round = 0; $round < 5; $round++) {
			$store->clear();
			$maps[$mode]['warm_redis'][] = perfApi($name, $kind, $lang, $mode, $revision);
		}
		$hashes = array_unique(array_column(array_merge($maps[$mode]['empty_redis'],
			$maps[$mode]['warm_redis']), 'html_sha256'));
		same(1, count($hashes), 'Cold and warm API HTML identical');
	}
	$retentionStudy = [];
	if ($variant === 'native-no-smw' && is_file(__DIR__ . '/argumentMapRetentionStudy.php')) {
		require_once __DIR__ . '/argumentMapRetentionStudy.php';
		$retentionStudy = perfMapRetentionStudy($redis, $title, $lang, $kind, $count, $pass);
	}
	$directStudy = [];
	if ($variant === 'native-no-smw' && is_file(__DIR__ . '/argumentMapDirectHtmlStudy.php')) {
		require_once __DIR__ . '/argumentMapDirectHtmlStudy.php';
		$directStudy = perfDirectHtmlStudy($redis, $name, $kind, $lang, $count, $pass);
	}
	$rows[] = ['lang' => $lang, 'kind' => $kind, 'items' => $count, 'retention_study' => $retentionStudy,
		'direct_html_study' => $directStudy,
		'saves' => $saves, 'render_ms' => $render, 'maps' => $maps,
		'final' => perfCheckStored($name, $kind, $lang, $count, $relation)];
	echo 'WD_MAP_PERF_CASE ' . $variant . ' ' . $pass . ' ' . $lang . '/' . $kind . '/' . $count . "\n";
}
fsAssertEmptyPerformanceQueue();
file_put_contents($destination, json_encode(['variant' => $variant, 'pass' => $pass,
	'php' => PHP_VERSION, 'smw' => SMW_VERSION, 'database' => $services->getMainConfig()->get('DBtype'),
	'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
echo "OK: isolated real save/deferred/API performance samples\n";
