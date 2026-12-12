<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Context\RequestContext;
use Wikimedia\Rdbms\ILoadBalancer;
use MediaWiki\Extension\MinervaFileCache\Hooks as FileHooks;
use MediaWiki\Extension\MinervaFileCache\Prewarm;
use MediaWiki\Extension\MinervaFileCache\Store as HtmlStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Candidate-pinned CLI diagnostic helper. Reuse the installed private validators
 * without calling read()/readIfPresent(), filling a file, or exposing its body.
 * No application call sites; not a new cache admission API.
 */
final class ReviewedCacheCoverage {
	private static function invoke(string $class, string $method, ?object $object, ...$args): mixed {
		return (new \ReflectionMethod($class, $method))->invoke($object, ...$args);
	}

	/** Refuse an unreviewed change to any directly reused validator. */
	public static function verifyRelease(): void {
		$blobs = [
			GraphReadReview::class => '92f5f9ae30c7ec5082d5e1cb702eecaccac0ea3b',
			GraphRenderCache::class => '7e3f95e845aa2ed6e14baece39d1432ad181a213',
			// Temporary compatibility bridge for the exact reviewed Farm #719.
			// The old Core still uses only its strict original identity and V1
			// admission. No new retained candidate API is enabled here.
			HtmlStore::class => ['707e456c5e3308972814729be2c897345e1c3c9b',
				'f0d034b5669467e98216e49c16d5887cc0e2857a'],
			FileHooks::class => ['6c0ed5cdfec9cb7c7c1cbe2d434c0613579ad7ca',
				'c90842bd3d8ce297b773a7841b69d7bb477702b4'],
			Prewarm::class => '23e182ff51ebf583779041a849b731db9601dd0d',
			GraphHtmlCache::class => 'dfeb65cedb27d73a2480ea0060955de16ac0ebd6',
			GraphHtmlProfile::class => '4dfc9f796878573b63baa575328219a2544495f7',
			GraphFileRetention::class => 'b058d176d362b5af1816ce11f02037c1f4758f5d',
			FragmentService::class => '7f18fbb754213d3363aa615d2716c2fe497b9cc0',
			FragmentStore::class => '706b49e846e6a9ea78ebae797772abcf81e350e1',
			VectorCacheEligibility::class => 'e903b427bac6d1c507d2e82afaa494f7cf7f16c8',
			AnonymousCacheSafety::class => 'aabbd675829cd63e32fa96fb117a4851c8b09b68',
			ArgumentCategory::class => '635fed3d0dff7fa5fe1ccc4b35b272e4c20d46c6',
			GraphPreparationWindow::class => 'b078c23bbf761aa7b30292a2b140f2635be0d99e',
		];
		$observed = [];
		foreach ($blobs as $class => $hash) {
			if (!class_exists($class)) {
				throw new \RuntimeException('Unavailable installed coverage validator: ' . $class);
			}
			$file = (new \ReflectionClass($class))->getFileName();
			$bytes = is_string($file) ? file_get_contents($file) : false;
			$actual = is_string($bytes) ? sha1('blob ' . strlen($bytes) . "\0" . $bytes) : null;
			if (!in_array($actual, (array)$hash, true)) {
				throw new \RuntimeException('Unsupported installed coverage validator: ' . $class);
			}
			$observed[$class] = $actual;
		}
		// Admit only the two exact Store/Hooks pairs, never a mixture.
		$pair = [$observed[HtmlStore::class], $observed[FileHooks::class]];
		if (!in_array($pair, [
			[$blobs[HtmlStore::class][0], $blobs[FileHooks::class][0]],
			[$blobs[HtmlStore::class][1], $blobs[FileHooks::class][1]],
		], true)) {
			throw new \RuntimeException('Unsupported installed coverage Store/Hooks pair');
		}
	}

	/** The caller releases this lock before any SQL proof validation. */
	private static function snapshot(object $store, string $page, string $variant, array $identity): array {
		$class = get_class($store);
		$dir = self::invoke($class, 'pageDirectory', $store, $page, false);
		$path = $store instanceof HtmlStore
			? self::invoke($class, 'variantPath', null, $dir, $variant, $identity)
			: $dir . '/' . hash('sha256', $variant) . '.cache';
		clearstatcache();
		if (!is_file($path)) { return ['missing', null]; }
		// Existing lock only; a missing, contested or corrupt lock never
		// authorizes an optimistic read or creates an empty replacement.
		$lock = @fopen($dir . '/page.lock', 'r');
		if (!$lock) { return ['unavailable', null]; }
		try {
			if (!flock($lock, LOCK_SH | LOCK_NB)) { return ['busy', null]; }
			$generation = @file_get_contents($dir . '/generation');
			if (!is_string($generation) || !preg_match('/\A[a-f0-9]{32}\z/D', $generation)) {
				return ['invalid', null];
			}
			if ($store instanceof HtmlStore) {
				$entry = self::invoke($class, 'decode', $store, $path);
				if (!self::invoke($class, 'validEntry', $store, $entry, $generation, $identity) ||
					($entry['variant'] ?? null) !== $variant) {
					return ['invalid', null];
				}
			} else {
				$entry = self::invoke($class, 'validatedEntry', $store, $path, $generation, $identity);
				if ($entry === null) { return ['invalid', null]; }
			}
			return ['candidate', $entry];
		} finally { fclose($lock); }
	}

	/** Observes canonical prewarm variants, not request-level cache eligibility. */
	private static function observe(Title $title, array $page, bool $argument): array {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$lang = $config->get('LanguageCode');
		$server = $config->get('Server');
		$contract = GraphReadReview::configuredContract($lang);
		if ($contract === null || !GraphRenderCache::enabled() ||
			!$config->get('UseFileCache') || !$config->get('MinervaFileCacheEnabled') ||
			!$config->get('WikidebatesReadingFragments') ||
			!self::invoke(GraphHtmlCache::class, 'supported', null, RequestContext::getMain()->getOutput())) {
			throw new \RuntimeException('Reviewed cache services unavailable');
		}
		$id = $page['pageId']; $rev = $page['revisionId']; $touched = $page['touched'];
		$key = $title->getPrefixedDBkey();
		$skin = $config->get('DefaultSkin');
		if (!in_array($skin, ['vector', 'vector-2022'], true)) {
			throw new \RuntimeException('Unsupported default Vector skin');
		}
		$url = $title->getFullURL();
		$html = FileHooks::store($config);
		$result = [];
		foreach ([
			'vector' => [$skin, VectorCacheEligibility::REVIEWED_DESKTOP_UA],
			'minerva_android' => ['minerva', Prewarm::userAgent('android')],
			'minerva_iphone' => ['minerva', Prewarm::userAgent('iphone')],
		] as $name => [$actualSkin, $ua]) {
			$variant = GraphHtmlCache::prewarmVariant($url, $server, $lang, $actualSkin, $ua);
			if ($variant === null) { $result[$name] = 'unavailable'; continue; }
			$identity = self::invoke(GraphHtmlCache::class, 'identity', null, $config, $contract,
				$actualSkin, $id, $rev, $touched);
			$variant = GraphHtmlProfile::forPrewarm($config, $title, $actualSkin, $contract, $variant, $identity) ?? $variant;
			[$state, $entry] = self::snapshot($html, $key, $variant, $identity);
			$result[$name] = $state === 'candidate' ?
				(self::invoke(GraphHtmlCache::class, 'admits', null, $entry, $title, $identity) ? 'admitted' : 'proof-refused')
				: $state;
		}
		if ($argument) {
			// This is the exact canonical no-cookie fragment identity for the
			// pinned FragmentService, not a call to its generating read().
			$parts = parse_url($server);
			if (!isset($parts['scheme'], $parts['host'])) {
				$result['reading'] = 'unavailable';
				return $result;
			}
			$host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
			$variant = json_encode([$lang, $server, $parts['scheme'], strtolower($host), ''], JSON_THROW_ON_ERROR);
			$identity = ['pageid' => $id, 'revision' => $rev, 'touched' => $touched,
				'epoch' => $config->get('WikidebatesReadingCacheEpoch'), 'coreEpoch' => $config->get('CacheEpoch'),
				'format' => 5, 'sourceEpoch' => $config->get('MinervaFileCacheEpoch'), 'graphContract' => $contract];
			$store = self::invoke(FragmentService::class, 'openStore', null, false);
			[$state, $entry] = $store ? self::snapshot($store, $key, $variant, $identity) : ['missing', null];
			$result['reading'] = $state === 'candidate' ?
				(self::invoke(FragmentService::class, 'graphEntryAdmitted', null, $entry, true, $title, $identity, $variant) ?
					'admitted' : 'proof-refused') : $state;
		}
		return $result;
	}

	/** Classify actual paired page admission, never infer it from marginals. */
	public static function jointState(array $result, bool $argument): string {
		$required = ['vector', 'minerva_android', 'minerva_iphone'];
		if ($argument) { $required[] = 'reading'; }
		if (count($result) !== count($required)) { return 'uncertain'; }
		$admitted = 0;
		foreach ($required as $variant) {
			$state = $result[$variant] ?? null;
			if (!in_array($state, ['admitted', 'missing', 'invalid', 'proof-refused'], true)) {
				return 'uncertain';
			}
			$admitted += (int)($state === 'admitted');
		}
		return $admitted === count($required) ? 'all-admitted' :
			($admitted === 0 ? 'none-admitted' : 'some-admitted');
	}

	/**
	 * Bounded stratified canonical cache observation. Never invoke a renderer,
	 * publish a file, or advance a checkpoint. Call under the Farm shared
	 * deployment lock, with the reviewed graph context checked before/after.
	 */
	public static function sampleHtml(string $seed, int $budget = 20): array {
		if (PHP_SAPI !== 'cli' || $budget < 1 || $budget > 60 ||
			!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $seed)) {
			throw new \InvalidArgumentException('Invalid bounded coverage sample');
		}
		self::verifyRelease();
		$size = 200;
		$started = microtime(true);
		$services = MediaWikiServices::getInstance();
		$db = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
		$category = ArgumentCategory::dbKey($services->getMainConfig());
		// Select only IDs and category membership. No parser, HTTP request,
		// revision text, random SQL sort, journal acknowledgement or cache fill.
		$rows = $db->newSelectQueryBuilder()->select(['page_id', 'cl_from'])->from('page')
			->leftJoin('categorylinks', null, 'cl_from=page_id AND cl_to=' . $db->addQuotes($category))
			->where(['page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
			->limit(100001)->caller(__METHOD__)->fetchResultSet();
		$sample = ['arguments' => [], 'other' => []];
		$population = ['arguments' => 0, 'other' => 0];
		foreach ($rows as $row) {
			$group = $row->cl_from === null ? 'other' : 'arguments';
			$population[$group]++;
			if (array_sum($population) > 100000) { throw new \RuntimeException('Population exceeds audit bound'); }
			$id = (int)$row->page_id;
			$rank = hash('sha256', $seed . ':' . $id) . ':' . $id;
			$sample[$group][$rank] = $id;
			if (count($sample[$group]) > $size) {
				ksort($sample[$group], SORT_STRING);
				array_pop($sample[$group]);
			}
		}
		$report = [];
		$work = [];
		foreach ($sample as $group => $items) {
			ksort($items, SORT_STRING);
			$report[$group] = ['population' => $population[$group], 'selected' => count($items),
				'checked' => 0, 'excluded_or_changed' => 0, 'variants' => [],
				'joint' => ['all-admitted' => 0, 'some-admitted' => 0, 'none-admitted' => 0, 'uncertain' => 0]];
			foreach ($items as $rank => $id) { $work[$rank] = [$group, $id]; }
		}
		ksort($work, SORT_STRING);
		$complete = true;
		foreach ($work as [$group, $id]) {
			if (microtime(true) - $started >= $budget) { $complete = false; break; }
			$row = $db->newSelectQueryBuilder()->select(['page_id', 'page_namespace', 'page_title',
				'page_latest', 'page_touched', 'page_is_redirect'])->from('page')
				->where(['page_id' => $id, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
				->caller(__METHOD__)->fetchRow();
			$title = $row ? Title::newFromRow($row) : null;
			$page = $title ? AnonymousCacheSafety::forTitle($title) : null;
			if (!$page || $page['pageId'] !== $id ||
				$page['revisionId'] !== (int)$row->page_latest || $page['touched'] !== (string)$row->page_touched ||
				ArgumentCategory::containsPage($db, $id, $category) !== ($group === 'arguments')) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$result = self::observe($title, $page, $group === 'arguments');
			if (AnonymousCacheSafety::forTitle($title) !== $page ||
				ArgumentCategory::containsPage($db, $id, $category) !== ($group === 'arguments')) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$report[$group]['checked']++;
			$report[$group]['joint'][self::jointState($result, $group === 'arguments')]++;
			foreach ($result as $variant => $state) {
				$report[$group]['variants'][$variant][$state] =
					($report[$group]['variants'][$variant][$state] ?? 0) + 1;
			}
		}
		return ['seed' => $seed, 'complete' => $complete, 'groups' => $report,
			'duration_seconds' => round(microtime(true) - $started, 3)];
	}
}
