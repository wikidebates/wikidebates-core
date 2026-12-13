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
			// Only the two exact released/reviewed companion pairs. The
			// intermediate lab Store versions are not deployment candidates.
			HtmlStore::class => ['707e456c5e3308972814729be2c897345e1c3c9b',
				'f0d034b5669467e98216e49c16d5887cc0e2857a'],
			FileHooks::class => ['6c0ed5cdfec9cb7c7c1cbe2d434c0613579ad7ca', 'c90842bd3d8ce297b773a7841b69d7bb477702b4'],
			Prewarm::class => '23e182ff51ebf583779041a849b731db9601dd0d',
			GraphHtmlCache::class => '582a48d1ec5cafe7208a52c999ff8d4e87d3dd5c',
			GraphHtmlProfile::class => 'a40a3115ef95013644d29ed1a116baa7fc529e7c',
			GraphFileRetention::class => 'a719a4bbef3c41590756d91a0c2747aa0809ba38',
			FragmentService::class => 'd819244478f06fd73c5f343984cc59d2d55d23f4',
			FragmentStore::class => '363cfd5ff1b087238472d486a5b6323c6c307592',
			FileTransclusionWitness::class => 'fc5b9af76f45beadf8eb562df3000122e365c365',
			FileReplayPolicy::class => 'cf88c24601adc4115b04a01213cc94213bacafd6',
			LiteralFileReplayReview::class => '2d0c96ef61cb4d42deb0bf3f503f9b4b05750cc9',
			LiteralArgumentFilePublication::class => '9fad6fa6de655de6c344b5b53fb0462f444e2762',
			LiteralArgumentFileClass::class => 'be198c239a42e5f8290b2ea8f880321498791cce',
			FilePublicationSeal::class => '4f83c3a75ed7582d0d71f9ded2721836aef0c966',
			FileReplayIdentity::class => '5b521f0d3d4279ed1743054fae4b6fdb3f41a6e9',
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
		$pair = [$observed[HtmlStore::class], $observed[FileHooks::class]];
		if (!in_array($pair, [
			[$blobs[HtmlStore::class][0], $blobs[FileHooks::class][0]],
			[$blobs[HtmlStore::class][1], $blobs[FileHooks::class][1]],
		], true)) {
			throw new \RuntimeException('Unsupported installed coverage Store/Hooks pair');
		}
	}

	/**
	 * Diagnostic observations of a refused disk snapshot, not an admission
	 * predicate. Multiple signals can apply. Use the reviewed store helpers
	 * for format-specific checks, and never output identity values or bytes.
	 * Called only by the optional passive CLI coverage report.
	 */
	private static function diskSignals(object $store, ?array $entry, string $generation,
		string $variant, array $identity, bool $replay): array {
		if ($entry === null) { return ['decode-failed']; }
		$class = get_class($store);
		$html = $store instanceof HtmlStore;
		$signals = [];
		$old = $entry['identity'] ?? null;
		if (!is_array($old)) {
			$signals[] = 'identity-malformed';
		} elseif ($old !== $identity) {
			$start = count($signals);
			foreach ([
				'identity-format' => ['format'],
				'identity-subject' => ['pageid', 'revision'],
				'identity-touched' => ['touched'],
				'identity-render-epoch' => ['epoch', 'coreEpoch', 'sourceEpoch'],
				'identity-graph-contract' => ['contract', 'graphContract'],
				'identity-skin' => ['skin'],
			] as $signal => $fields) {
				foreach ($fields as $field) {
					if (array_key_exists($field, $old) !== array_key_exists($field, $identity) ||
						($old[$field] ?? null) !== ($identity[$field] ?? null)) {
						$signals[] = $signal;
						break;
					}
				}
			}
			if (count($signals) === $start || array_diff_key($old, $identity) ||
				array_diff_key($identity, $old)) {
				$signals[] = 'identity-other';
			}
		}
		if (($entry['generation'] ?? null) !== $generation) {
			$signals[] = 'write-generation-mismatch';
		}
		$metadata = $entry['metadata'] ?? null;
		$sourceBound = $html || (is_array($metadata) &&
			self::invoke($class, 'sourceBound', null, $metadata));
		$created = $entry['created'] ?? null;
		$expires = $entry['expires'] ?? null;
		$now = time();
		if (!is_int($created) || !is_int($expires)) {
			$signals[] = 'deadline-malformed';
		} else {
			if ($sourceBound && $expires <= $now) {
				$signals[] = 'stored-deadline-elapsed';
			}
			if (!self::invoke($class, 'hasPublicationDeadline', null, $entry) &&
				self::invoke($class, 'expiresAt', $store, $created) <= $now) {
				$signals[] = 'configured-ttl-elapsed';
			}
		}
		if (!is_string($entry['body'] ?? null) ||
			!is_array($html ? ($entry['headers'] ?? null) : $metadata)) {
			$signals[] = 'payload-shape-refused';
		}
		if ($html) {
			if (($entry['variant'] ?? null) !== $variant) {
				$signals[] = 'variant-mismatch';
			}
			$proof = $entry['reviewed_proof'] ?? null;
			if (!is_array($proof) || !self::invoke($class, 'proofMatches', null, $proof, $entry['body'] ?? null)) {
				$signals[] = 'html-proof-shape-or-digest';
			}
		}
		if (!array_key_exists('retention', $entry)) {
			$signals[] = 'seal-absent';
		} elseif (!self::invoke($class, 'supportedSeal', null, $entry['retention'])) {
			$signals[] = 'seal-shape-refused';
		}
		// This is an observation of the candidate route, not proof that
		// permitting replay would admit the entry.
		$signals[] = $replay ? 'sealed-candidate-refused' : 'replay-candidate-disabled';
		return $signals;
	}

	/** The caller releases this lock before any SQL proof validation. */
	private static function snapshot(object $store, string $page, string $variant, array $identity,
		?array &$signals = null): array {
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
				if ($signals !== null) { $signals = ['generation-unavailable']; }
				return ['invalid', null];
			}
			// Decode once under the same existing lock. Exact and sealed
			// candidate checks are the real Store validators, not copies.
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$replay = GraphFileRetention::mayReplayCandidate($config, $page, $identity);
			$retained = FileReplayPolicy::indirectEnabled()
				? self::invoke($class, 'retainedGeneration', $store, $dir, $generation) : null;
			$entry = self::invoke($class, 'decode', $store, $path);
			$original = $signals !== null ? $entry : null;
			if ($store instanceof HtmlStore) {
				if (self::invoke($class, 'validEntry', $store, $entry, $generation, $identity) &&
					($entry['variant'] ?? null) === $variant) {
					return ['candidate', $entry];
				}
				$entry = $replay ? self::invoke($class, 'validatedSealedCandidate', $store,
					$entry, $generation, $variant, $retained) : null;
			} else {
				$strict = self::invoke($class, 'validatedDecodedEntry', $store, $entry, $generation, $identity);
				if ($strict !== null) { return ['candidate', $strict]; }
				$entry = $replay ? self::invoke($class, 'validatedSealedCandidate', $store, $entry, $generation, $retained) : null;
			}
			if ($entry === null && $signals !== null) {
				$signals = self::diskSignals($store, $original, $generation, $variant, $identity, $replay);
			}
			return $entry !== null ? ['candidate', $entry] : ['invalid', null];
		} finally { fclose($lock); }
	}

	/** Observes canonical prewarm variants, not request-level cache eligibility. */
	private static function observe(Title $title, array $page, bool $argument, ?array &$diagnostics = null): array {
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
			$signals = $diagnostics !== null ? [] : null;
			[$state, $entry] = self::snapshot($html, $key, $variant, $identity, $signals);
			if ($diagnostics !== null && $signals) { $diagnostics[$name] = $signals; }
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
			$signals = $diagnostics !== null ? [] : null;
			[$state, $entry] = $store ? self::snapshot($store, $key, $variant, $identity, $signals) : ['missing', null];
			if ($diagnostics !== null && $signals) { $diagnostics['reading'] = $signals; }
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
	public static function sampleHtml(string $seed, int $budget = 20, bool $explainDisk = false): array {
		if (PHP_SAPI !== 'cli' || $budget < 1 || $budget > 60 ||
			!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $seed)) {
			throw new \InvalidArgumentException('Invalid bounded coverage sample');
		}
		self::verifyRelease();
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ((FileReplayPolicy::configured($config->get(FileReplayPolicy::CONFIG)) ||
			LiteralFileReplayReview::readBase($config) !== null) &&
			!method_exists(HtmlStore::class, 'validatedSealedCandidate')) {
			throw new \RuntimeException('Cross-release coverage requires the reviewed companion HTML Store');
		}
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
			if ($explainDisk) { $report[$group]['disk_refusal_signals'] = []; }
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
			$diagnostics = $explainDisk ? [] : null;
			$result = self::observe($title, $page, $group === 'arguments', $diagnostics);
			if (AnonymousCacheSafety::forTitle($title) !== $page ||
				ArgumentCategory::containsPage($db, $id, $category) !== ($group === 'arguments')) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$report[$group]['checked']++;
			$report[$group]['joint'][self::jointState($result, $group === 'arguments')]++;
			if ($diagnostics !== null) {
				foreach ($diagnostics as $variant => $signals) {
					foreach ($signals as $signal) {
						$report[$group]['disk_refusal_signals'][$variant][$signal] =
							($report[$group]['disk_refusal_signals'][$variant][$signal] ?? 0) + 1;
					}
				}
			}
			foreach ($result as $variant => $state) {
				$report[$group]['variants'][$variant][$state] =
					($report[$group]['variants'][$variant][$state] ?? 0) + 1;
			}
		}
		return ['seed' => $seed, 'complete' => $complete, 'groups' => $report,
			'duration_seconds' => round(microtime(true) - $started, 3)];
	}
}
