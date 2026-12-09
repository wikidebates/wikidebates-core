<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\MinervaFileCache\Hooks as FileHooks;
use MediaWiki\Extension\MinervaFileCache\Prewarm;
use MediaWiki\Extension\MinervaFileCache\Store as HtmlStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\Reading\FragmentService;
use MediaWiki\Extension\Wikidebates\Reading\FragmentStore;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache;
use MediaWiki\Extension\Wikidebates\Reading\VectorCacheEligibility;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Release-pinned, CLI diagnostic helper. Reuse the installed private validators
 * without calling read()/readIfPresent(), filling a file, or exposing its body.
 * No application call sites; not a new cache admission API.
 */
final class ReviewedCacheCoverage {
	private static function invoke(string $class, string $method, ?object $object, ...$args): mixed {
		return (new ReflectionMethod($class, $method))->invoke($object, ...$args);
	}

	public static function verifyRelease(bool $parser = false): void {
		$blobs = [
			GraphReadReview::class => '92f5f9ae30c7ec5082d5e1cb702eecaccac0ea3b',
			GraphRenderCache::class => '7e3f95e845aa2ed6e14baece39d1432ad181a213',
		];
		if ($parser) {
			$blobs += [
				\MediaWiki\Parser\ParserCache::class => '71fe4da361a9809bc4d8484205e2cb6e2b6a7528',
				\MediaWiki\Parser\ParserOptions::class => '55a11da62519b42a87de51f2a25e8ef8ff7ce33b',
				\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache::class => 'e63e53a39877b64d6c6399d999d4ed23f25d6992',
			];
		} else {
			$blobs += [
				HtmlStore::class => '6f76bfd2e2c408d972c51dda45c96e356efe5dd8',
				FileHooks::class => '6c0ed5cdfec9cb7c7c1cbe2d434c0613579ad7ca',
				Prewarm::class => '23e182ff51ebf583779041a849b731db9601dd0d',
				GraphHtmlCache::class => '961c64029de79e9fedcca8b31ced0614467d24b0',
				FragmentService::class => '681662eaa626a0ffb4b3ce3a378b3b9aea7d3db4',
				FragmentStore::class => '4cf60465b0c1d980e2c83c4eb0c57d312f756f31',
				VectorCacheEligibility::class => 'e903b427bac6d1c507d2e82afaa494f7cf7f16c8',
			];
		}
		foreach ($blobs as $class => $hash) {
			$file = (new ReflectionClass($class))->getFileName();
			$bytes = is_string($file) ? file_get_contents($file) : false;
			if (!is_string($bytes) || sha1('blob ' . strlen($bytes) . "\0" . $bytes) !== $hash) {
				throw new RuntimeException('Unsupported installed validator: ' . $class);
			}
		}
	}

	/**
	 * Canonical anonymous page-view lookup only, with the installed native
	 * expiration/revision/RejectParserCacheValue checks. No parser invocation
	 * or ParserCache::save. Normal cache-read metrics/backend effects apply;
	 * keep this separate from production traffic measurement.
	 */
	public static function observeParser(Title $title, array $identity): string {
		$services = MediaWikiServices::getInstance();
		$page = $services->getPageStore()->getPageByName($title->getNamespace(), $title->getDBkey(),
			\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST);
		if (!$page || !$page->exists() || $page->isRedirect() ||
			(int)$page->getId() !== $identity['pageId'] ||
			(int)$page->getLatest() !== $identity['revisionId'] ||
			(string)$page->getTouched() !== $identity['touched']) {
			return 'changed';
		}
		$options = \MediaWiki\Parser\ParserOptions::newFromAnon();
		$options->setRenderReason('page-view');
		$output = $services->getParserCache()->get($page, $options);
		return $output === false ? 'not-admitted' : 'admitted';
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
	public static function observe(Title $title, array $page, bool $argument): array {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$lang = $config->get('LanguageCode');
		$server = $config->get('Server');
		$contract = GraphReadReview::configuredContract($lang);
		if ($contract === null || !GraphRenderCache::enabled() ||
			!$config->get('UseFileCache') || !$config->get('MinervaFileCacheEnabled') ||
			!$config->get('WikidebatesReadingFragments') ||
			!self::invoke(GraphHtmlCache::class, 'supported', null, RequestContext::getMain()->getOutput())) {
			throw new RuntimeException('Reviewed cache services unavailable');
		}
		$id = $page['pageId']; $rev = $page['revisionId']; $touched = $page['touched'];
		$key = $title->getPrefixedDBkey();
		$skin = $config->get('DefaultSkin');
		if (!in_array($skin, ['vector', 'vector-2022'], true)) {
			throw new RuntimeException('Unsupported default Vector skin');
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
				(self::invoke(FragmentService::class, 'graphEntryAdmitted', null, $entry, true, $title, $identity) ?
					'admitted' : 'proof-refused') : $state;
		}
		return $result;
	}
}
