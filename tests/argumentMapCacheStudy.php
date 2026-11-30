<?php

use MediaWiki\Extension\DebatePHP\ArgumentMapData;
use MediaWiki\Extension\DebatePHP\ArgumentMap;
use MediaWiki\Extension\DebatePHP\LegacyArgumentMap;
use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\ArgumentMapMarkup;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\SerializedData;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserCache;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Test-only compact cache. Store neither HTML nor contextual variants.
 * Restricted to the controlled corpus: the experimental preprocessor may
 * execute other parser functions, and not all dynamic dependencies are known.
 * No global hook, production cache write or new cache backend configuration.
 */
require_once __DIR__ . '/LegacyArgumentMap.php';

final class ArgumentMapCacheStudy {
	private const FORMAT = 1;
	public int $builds = 0;

	public function __construct(private WANObjectCache $cache) {}

	private static function currentDependencies(array $dependencies): ?array {
		$snapshot = [];
		foreach ($dependencies as $dependency) {
			$title = Title::makeTitle($dependency['namespace'], $dependency['title']);
			$current = AnonymousCacheSafety::forTitle($title);
			// A missing, inaccessible, moved or changed dependency is not
			// certified. Never extend the life of a stale shared result.
			if (!$current || $current['pageId'] !== $dependency['page'] ||
				$current['revisionId'] !== $dependency['revision']) {
				return null;
			}
			$snapshot[] = $current['fingerprint'];
		}
		return $snapshot;
	}

	public function read(Title $title): array {
		$identity = AnonymousCacheSafety::forTitle($title);
		if (!$identity) {
			return ['status' => 'not-public'];
		}
		$key = $this->cache->makeKey('wd-map-experiment', self::FORMAT,
			$identity['pageId'], $identity['revisionId'], $identity['fingerprint']);
		$cached = $this->cache->get($key);
		if (is_array($cached)) {
			$snapshot = self::currentDependencies($cached['dependencies']);
			if ($snapshot !== null && $snapshot === $cached['fingerprints']) {
				return ['status' => 'candidate', 'data' => $cached['data'], 'hit' => true];
			}
			$this->cache->delete($key, WANObjectCache::HOLDOFF_TTL_NONE);
		}
		++$this->builds;
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()
			->getRevisionById($identity['revisionId'], IDBAccessObject::READ_LATEST, $title);
		$content = $revision?->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
		if (!$revision || $revision->getPageId() !== $identity['pageId'] ||
			!$content instanceof \MediaWiki\Content\TextContent ||
			$content->getModel() !== CONTENT_MODEL_WIKITEXT || $content->isRedirect()) {
			return ['status' => 'not-current-wikitext'];
		}
		$projection = fsArgumentMapPreprocess($content->getText(), $title, $revision->getId());
		if ($projection['status'] !== 'candidate') {
			return ['status' => $projection['status']];
		}
		$snapshot = self::currentDependencies($projection['dependencies']);
		if ($snapshot === null || AnonymousCacheSafety::forTitle($title) !== $identity) {
			return ['status' => 'dependency-or-identity-changed'];
		}
		$value = ['data' => $projection['structured'], 'dependencies' => $projection['dependencies'],
			'fingerprints' => $snapshot];
		if ($projection['expiry'] > 0) {
			$this->cache->set($key, $value, min(3600, $projection['expiry']));
		}
		return ['status' => 'candidate', 'data' => $value['data'], 'hit' => false];
	}

	public static function full(array $data): string {
		return ArgumentMapMarkup::full($data);
	}

	public static function contextual(array $data, Title $source): string {
		return ArgumentMap::contextual($data['left'], $data['right'], $source,
			$data['kind'] === 'debate', $data['language']);
	}

}

function fsArgumentMapCacheHtml(string $text, ?string $candidate = null): string {
	$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
	if ($candidate !== null) {
		$parser->setFunctionHook('argumentmap', static fn() =>
			[$candidate, 'noparse' => true, 'isHTML' => false], \MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
	} else {
		$parser->setFunctionHook('argumentmap', [LegacyArgumentMap::class, 'render'],
			\MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
	}
	return $parser->parse($text, Title::newFromText('WD FS map request'),
		ParserOptions::newFromAnon())->getRawText();
}

/** Real edit and template-edit exercise; cached variants share one structured entry. */
function fsArgumentMapCacheLifecycle(ArgumentMapCacheStudy $cache): array {
	$services = MediaWikiServices::getInstance();
	$page = Title::newFromText('WD FS map cache lifecycle');
	$first = Title::newFromText('WD FS map cache first');
	$second = Title::newFromText('WD FS map cache second');
	$template = 'Template:WD FS map cache item';
	fsSave($first->getPrefixedText(), 'First existing argument');
	fsSave($second->getPrefixedText(), 'Second existing argument');
	fsSave($template, 'WD FS map cache first⟬First label⟬⟭WD FS map cache second⟬Second label⟬⟭');
	$source = '{{#debate:render|lang=en|topic=Cache study|pro-arguments={{WD FS map cache item}}|con-arguments=WD FS map cache first⟬Opposite label⟬⟭}}';
	fsSave($page->getPrefixedText(), $source);
	fsFlush();
	$old = $cache->read($page);
	same('candidate', $old['status'], 'Current public map can be cached');
	$builds = $cache->builds;
	$hit = $cache->read($page);
	check($hit['hit'] && $cache->builds === $builds, 'Second read does not expand source again');
	same($old['data'], $hit['data'], 'Compact cached data is exact');
	$call = '{{#argumentmap:render|' . $page->getPrefixedText();
	$full = fsArgumentMapCacheHtml($call . '|lang=en}}');
	same($full, fsArgumentMapCacheHtml($call . '|lang=en}}', ArgumentMapCacheStudy::full($hit['data'])),
		'Full cached map HTML matches current implementation');
	foreach ([$first, $second] as $argument) {
		$contextual = ArgumentMapCacheStudy::contextual($hit['data'], $argument);
		$query = $call . '|' . $argument->getPrefixedText() . '|debate|lang=en}}';
		same(fsArgumentMapCacheHtml($query), fsArgumentMapCacheHtml($query, $contextual),
			'Contextual cached map matches current HTML');
	}
	check(str_contains(ArgumentMapCacheStudy::contextual($hit['data'], $first), "'''First label'''") &&
		str_contains(ArgumentMapCacheStudy::contextual($hit['data'], $first), "'''Opposite label'''") &&
		str_contains(ArgumentMapCacheStudy::contextual($hit['data'], $second), "'''Second label'''"),
		'Highlight different sources and repeated arguments from a single cached list');
	same($builds, $cache->builds, 'No variant causes a new source extraction');

	$before = AnonymousCacheSafety::forTitle($page);
	fsSave($template, 'WD FS map cache first⟬Updated label⟬⟭');
	// Commit the edit, but deliberately do not drain dependent-page jobs yet.
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
	$updated = $cache->read($page);
	same('candidate', $updated['status'], 'Current template projection is usable');
	check(!$updated['hit'] && $cache->builds > $builds &&
		$updated['data']['left'][0]['title'] === 'Updated label' && count($updated['data']['left']) === 1,
		'Template edit invalidates cached list before draining dependency jobs');
	same($before['revisionId'], AnonymousCacheSafety::forTitle($page)['revisionId'],
		'Template edit does not change the subject revision');
	fsFlush();

	fsSave($page->getPrefixedText(), str_replace('Opposite label', 'Edited label', $source));
	fsFlush();
	$edited = $cache->read($page);
	check($edited['status'] === 'candidate' && !$edited['hit'] &&
		$edited['data']['right'][0]['title'] === 'Edited label', 'New page revision cannot reuse old lists');
	same(true, $cache->read($page)['hit'], 'New revision is shared again');

	// Simulate RevDel flags in the disposable DB, as in mediawikiRevisionVisibility.php.
	// No page_latest or page_touched change is necessary to suppress cached text.
	$identity = AnonymousCacheSafety::forTitle($page);
	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$setVisibility = static function(int $flags) use ($db, $identity): void {
		$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => $flags])
			->where(['rev_id' => $identity['revisionId']])->caller(__METHOD__)->execute();
	};
	try {
		$setVisibility(RevisionRecord::DELETED_TEXT | RevisionRecord::DELETED_RESTRICTED);
		same('not-public', $cache->read($page)['status'], 'Suppressed current text cannot leak through a warm cache');
	} finally {
		$setVisibility(0);
	}
	same($identity, AnonymousCacheSafety::forTitle($page), 'Public identity restored without a new revision');

	// Real MediaWiki move: the page ID survives, but MediaWiki writes a null
	// revision and changes the title. Do not serve the old identity.
	global $fsUser;
	$renamed = Title::newFromText('WD FS map cache lifecycle renamed');
	$move = $services->getMovePageFactory()->newMovePage($page, $renamed)
		->move($fsUser, 'Isolated map-cache move', true);
	check($move->isOK(), 'Real move succeeds: ' . $move->getWikiText());
	fsFlush();
	$renamedIdentity = AnonymousCacheSafety::forTitle($renamed);
	same($identity['pageId'], $renamedIdentity['pageId'], 'Move preserves page ID');
	same($move->getValue()['nullRevision']->getId(), $renamedIdentity['revisionId'],
		'Move creates a new current null revision');
	check($identity['fingerprint'] !== $renamedIdentity['fingerprint'], 'Move changes title-sensitive cache identity');
	$afterMove = $cache->read($renamed);
	check($afterMove['status'] === 'candidate' && !$afterMove['hit'], 'Renamed target is rebuilt');
	same($edited['data'], $afterMove['data'], 'Move preserves literal list content');
	check($cache->read(Title::newFromText($page->getPrefixedText()))['status'] !== 'candidate',
		'The old redirect cannot serve the previously cached map');
	$page = $renamed;
	same(true, $cache->read($page)['hit'], 'Renamed target is now shared');

	$record = $services->getPageStore()->getPageById($renamedIdentity['pageId'], IDBAccessObject::READ_LATEST);
	$deleted = $services->getDeletePageFactory()->newDeletePage($record, $fsUser)->deleteUnsafe('Isolated map-cache deletion');
	check($deleted->isOK(), 'Real deletion succeeds: ' . $deleted->getWikiText());
	fsFlush();
	same('not-public', $cache->read(Title::newFromText($page->getPrefixedText()))['status'],
		'Deleted target cannot serve the previously cached map');
	// Recreate the same title as a redirect. The former cache key must not
	// resurrect the old page content, even after the name becomes valid again.
	fsSave($page->getPrefixedText(), '#REDIRECT [[' . $first->getPrefixedText() . ']]');
	fsFlush();
	same('not-current-wikitext', $cache->read($page)['status'], 'Redirect never serves previously cached map');
	return ['full_html' => true, 'contextual_html' => 2, 'shared_contexts' => 3,
		'template_edit_before_jobs' => true, 'revision_edit' => true, 'suppressed_revision' => true,
		'real_move' => true, 'real_delete' => true, 'redirect_replacement' => true];
}

/** Compare both formats with the same isolated Redis or DB cache backend. */
function fsArgumentMapCacheStudy(): array {
	$services = MediaWikiServices::getInstance();
	$socket = getenv('WD_MAP_REDIS_SOCKET');
	if ($socket !== false) {
		check(extension_loaded('redis') && str_starts_with($socket, '/tmp/wd-map-redis.') &&
			basename($socket) === 'redis.sock' && filetype($socket) === 'socket',
			'Only a private, disposable Redis socket is accepted by the experiment');
		$backend = new \Wikimedia\ObjectCache\RedisBagOStuff([
			'servers' => [$socket], 'keyspace' => 'wd-map-test-' . getmypid(),
			'persistent' => false, 'automaticFailover' => false
		]);
	} else {
		$backend = $services->getObjectCacheFactory()->getInstance(CACHE_DB);
	}
	$cache = new ArgumentMapCacheStudy(new WANObjectCache(['cache' => $backend]));
	$parserCache = new ParserCache('wd-map-experiment-parser', $backend, '20200101000000',
		$services->getHookContainer(), $services->getJsonCodec(), $services->getStatsFactory(),
		new \Psr\Log\NullLogger(), $services->getTitleFactory(), $services->getWikiPageFactory(),
		$services->getGlobalIdGenerator());
	$report = ['backend' => get_class($backend), 'lifecycle' => fsArgumentMapCacheLifecycle($cache), 'cases' => []];
	$production = new ArgumentMapCache(new WANObjectCache(['cache' => $backend]), $parserCache);
	$report['native_cache_lifecycle'] = fsNativeArgumentMapCacheLifecycle($production);
	$report['retired_storage_consumer'] = fsArgumentMapWithoutStoredFields($production);
	foreach (['fr', 'en'] as $lang) {
		foreach (['debate', 'argument'] as $kind) {
			foreach (['complete', 'measured'] as $size) {
				$title = Title::newFromText('WD FS ' . $size . ' ' . $kind . ' ' . $lang);
				$projection = $cache->read($title);
				same('candidate', $projection['status'], 'Structured cache benchmark fixture');
				$data = $projection['data'];
				// A new reader has no in-memory state from the writer. Redis/SQL
				// must serve the same compact data without another extraction.
				$independent = new ArgumentMapCacheStudy(new WANObjectCache(['cache' => $backend]));
				$shared = $independent->read($title);
				check($shared['status'] === 'candidate' && $shared['hit'] && $independent->builds === 0,
					'Independent cache reader receives the shared data');
				same($data, $shared['data'], 'Independent reader preserves ordered lists');
				$stored = fsArgumentMapPreprocessStored($title);
				$separator = $kind === 'debate' ? '-;-' : '⟭';
				foreach (['left', 'right'] as $side) {
					same(iterator_to_array(SerializedData::mapItems($stored[$side], $separator), false),
						$data[$side], 'No separator conversion or label/order change in cache');
				}
				$identity = AnonymousCacheSafety::forTitle($title);
				$page = $services->getPageStore()->getPageById($identity['pageId'], IDBAccessObject::READ_LATEST);
				$revision = $services->getRevisionLookup()->getRevisionById($identity['revisionId']);
				$source = $revision->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC)->getText();
				$options = ParserOptions::newFromAnon();
				$output = $services->getParserFactory()->create()->parse($source, $title, $options, true, true, $revision->getId());
				// Compare actual native parses with map-only parses on the
				// same current revision, including the semantic side effects.
				$projectionTimes = ['full' => [], 'map_only' => []];
				foreach (range(0, 6) as $round) {
					$order = $round % 2 ? ['map_only', 'full'] : ['full', 'map_only'];
					foreach ($order as $method) {
						$opts = ParserOptions::newFromAnon();
						$started = hrtime(true);
						$result = $method === 'full'
							? $services->getParserFactory()->create()->parse($source, $title, $opts, true, true, $revision->getId())
							: ArgumentMapProjection::parse($source, $title, $revision->getId(), $opts);
						$projectionTimes[$method][] = (hrtime(true) - $started) / 1000000;
						same(['status' => 'candidate', 'data' => $data], ArgumentMapProjection::fromOutput($result),
							'Map-only and full article parse produce the same ordered lists');
						if ($method === 'map_only') {
							// SMW's parser hook can attach a SemanticData container
							// even without a native annotation. Assert actual values.
							$semantic = $result->getExtensionData(\SMW\ParserData::DATA_ID);
							same(['properties' => [], 'subobjects' => []],
								$semantic === null ? ['properties' => [], 'subobjects' => []] : fsSnapshot($semantic),
								'Map-only render produces no user-defined SMW annotations or subobjects');
						}
					}
				}
				$projectionMedians = [];
				foreach ($projectionTimes as $method => $samples) {
					sort($samples, SORT_NUMERIC);
					$projectionMedians[$method] = round($samples[3], 4);
				}
				$output->setExtensionData('wd-map-experiment', $data);
				$output->setCacheTime(wfTimestampNow());
				$output->setCacheRevisionId($revision->getId());
				$parserCache->save($output, $page, $options);
				$parserHit = $parserCache->get($page, $options);
				$parserAvailable = $parserHit && $parserHit->getExtensionData('wd-map-experiment') === $data;

				// Seed from the actual native render projection, not the lab's
				// extra extension-data value or the old SMW map properties.
				$start = hrtime(true);
				$native = $production->read($title);
				$seedMs = (hrtime(true) - $start) / 1000000;
				same('candidate', $native['status'], 'Native cache candidate is present');
				same('parser-cache', $native['origin'], 'Native projection reuses a real ParserCache hit');
				same($data, $native['data'], 'Native page projection matches source study');
				$secondReader = new ArgumentMapCache(new WANObjectCache(['cache' => $backend]), $parserCache);
				$sharedNative = $secondReader->read($title);
				same('wan', $sharedNative['origin'], 'Compact native cache serves an independent reader');
				same($data, $sharedNative['data'], 'Shared native cache retains exact ordered arguments');
				$consumerStudy = fsArgumentMapConsumerStudy($production, $title, $data);

				$i18n = I18n::bundled();
				$name = static fn(string $key): string => $i18n->message('ArgumentMap.props', $lang, $key);
				$fields = $kind === 'debate' ? ['pro_list', 'con_list'] : ['justifs_list', 'objs_list'];
				$readers = [
					'smw_full' => static fn() => ArgumentMapData::read($title, ['map' => $name('arg_map')]),
					'smw_lists' => static fn() => ArgumentMapData::read($title, ['left' => $name($fields[0]), 'right' => $name($fields[1])]),
					'wan_lists' => static function() use ($cache, $title, $data) {
						$result = $cache->read($title);
						check($result['status'] === 'candidate' && $result['hit'] && $result['data'] === $data,
							'WAN benchmark uses an actual correct cache hit');
					}
				];
				$readers['native_wan_lists'] = static function() use ($secondReader, $title, $data) {
					$result = $secondReader->read($title);
					check($result['status'] === 'candidate' && $result['origin'] === 'wan' && $result['data'] === $data,
						'Native reader measures a genuine shared compact cache hit');
				};
				if ($parserAvailable) {
					$readers['parser_output'] = static function() use ($services, $parserCache, $title, $options, $data) {
						$identity = AnonymousCacheSafety::forTitle($title);
						$page = $services->getPageStore()->getPageById($identity['pageId'], IDBAccessObject::READ_LATEST);
						$result = $parserCache->get($page, $options);
						check($result && $result->getExtensionData('wd-map-experiment') === $data,
							'ParserCache benchmark uses an actual correct cache hit');
					};
				}
				$samples = array_fill_keys(array_keys($readers), []);
				$builds = $cache->builds;
				for ($round = 0; $round < 7; $round++) {
					$order = array_keys($readers);
					if ($round % 2) { $order = array_reverse($order); }
					foreach ($order as $reader) {
						$start = hrtime(true);
						$readers[$reader]();
						$samples[$reader][] = (hrtime(true) - $start) / 1000000;
					}
				}
				same($builds, $cache->builds, 'All measured WAN reads were hits');
				$medians = [];
				foreach ($samples as $reader => $times) {
					sort($times, SORT_NUMERIC);
					$medians[$reader] = round($times[3], 4);
				}
				$report['cases'][] = ['language' => $lang, 'kind' => $kind, 'size' => $size,
					'items' => count($data['left']) + count($data['right']),
					'structured_json_bytes' => strlen(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
					'full_html_bytes' => strlen($output->getRawText()), 'parser_cache_hit' => (bool)$parserAvailable,
					'consumer_study' => $consumerStudy, 'native_parser_seed_ms' => round($seedMs, 4), 'parse_median_ms' => $projectionMedians, 'median_ms' => $medians, 'samples_ms' => $samples];
			}
		}
	}
	return $report;
}


/** Exercise real persisted subjects and the projection-only cold path. */
function fsNativeArgumentMapCacheLifecycle(ArgumentMapCache $cache): array {
	$services = MediaWikiServices::getInstance();
	$title = Title::newFromText('WD FS native map cache lifecycle');
	$template = 'Template:WD FS native map cache item';
	$source = '{{#debate:render|lang=en|topic=Cache study|pro-arguments={{WD FS native map cache item}}|con-arguments=WD FS native map other⟬Opposite⟬⟭}}';
	fsSave($template, 'WD FS native map item⟬Original label⟬⟭');
	fsSave($title->getPrefixedText(), $source);
	fsFlush();
	$before = fsStored($title->getPrefixedText());
	$revision = AnonymousCacheSafety::forTitle($title)['revisionId'];
	$nested = ArgumentMapProjection::parse('{{#debate:render|lang=en|pro-arguments={{#argumentmap:render|WD FS native map other}}}}',
		$title, $revision, ParserOptions::newFromAnon());
	same('nested-map', ArgumentMapProjection::fromOutput($nested)['status'], 'Recursive projection is not certified');
	same(0, $nested->getCacheExpiry(), 'A recursive projection cannot be cached');
	$multi = ArgumentMapProjection::parse($source . "\n" . $source, $title, $revision, ParserOptions::newFromAnon());
	same('multiple-or-no-native-call', ArgumentMapProjection::fromOutput($multi)['status'],
		'Multiple native calls remain explicitly ambiguous');
	$start = hrtime(true);
	$first = $cache->read($title);
	$coldMs = (hrtime(true) - $start) / 1000000;
	same('candidate', $first['status'], 'Real persisted page builds a native map on a cold miss');
	same('projection', $first['origin'], 'Cold native projection uses an isolated map-only parse');
	same('Original label', $first['data']['left'][0]['title'], 'Cold parse extracts the current title label');
	same($before, fsStored($title->getPrefixedText()), 'Cold read leaves the stored SMW data unchanged');
	check(!$services->getJobQueueGroup()->queuesHaveJobs(), 'Cold read schedules no jobs');
	same('wan', $cache->read($title)['origin'], 'Cold parse seeds compact shared cache');
	$warm = $cache->read($title);
	$consumer = $services->getParserFactory()->create();
	$consumer->startExternalParse(Title::newFromText('WD FS native map cache consumer'), ParserOptions::newFromAnon(),
		\MediaWiki\Parser\Parser::OT_HTML);
	ArgumentMapCache::registerDependencies($consumer, $warm);
	$dependencies = [];
	foreach ($consumer->getOutput()->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE) as $entry) {
		$dependencies[$entry['link']->getNamespace()][$entry['link']->getDBkey()] =
			[(int)$entry['pageid'], (int)$entry['revid']];
	}
	$subject = AnonymousCacheSafety::forTitle($title);
	same([$subject['pageId'], $subject['revisionId']], $dependencies[NS_MAIN][$title->getDBkey()],
		'Embedded map records the target revision as a transclusion dependency');
	$templateTitle = Title::newFromText($template);
	$templateIdentity = AnonymousCacheSafety::forTitle($templateTitle);
	same([$templateIdentity['pageId'], $templateIdentity['revisionId']], $dependencies[NS_TEMPLATE][$templateTitle->getDBkey()],
		'Embedded map propagates its template dependency');
	same($warm['ttl'], $consumer->getOutput()->getCacheExpiry(), 'Embedded map cannot outlive its parser data');
	$identity = AnonymousCacheSafety::forTitle($title);

	fsSave($template, 'WD FS native map item⟬Changed label⟬⟭');
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
	$updated = $cache->read($title);
	same('candidate', $updated['status'], 'Native cache rebuilds after a dependency edit');
	same('projection', $updated['origin'], 'Changed template invalidates the compact native entry');
	same('Changed label', $updated['data']['left'][0]['title'], 'Changed label visible before processing dependency jobs');
	same($identity['revisionId'], AnonymousCacheSafety::forTitle($title)['revisionId'], 'Template edit does not change page revision');
	fsFlush();

	fsSave($title->getPrefixedText(), str_replace('Opposite', 'Edited', $source));
	fsFlush();
	$edited = $cache->read($title);
	same('candidate', $edited['status'], 'New current revision can rebuild a native map');
	same('Edited', $edited['data']['right'][0]['title'], 'New page revision is read instead of old cached content');
	same('wan', $cache->read($title)['origin'], 'New revision is cached');
	$identity = AnonymousCacheSafety::forTitle($title);
	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$visibility = static function(int $flags) use ($db, $identity): void {
		$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => $flags])
			->where(['rev_id' => $identity['revisionId']])->caller(__METHOD__)->execute();
	};
	try {
		$visibility(RevisionRecord::DELETED_TEXT | RevisionRecord::DELETED_RESTRICTED);
		same('not-public', $cache->read($title)['status'], 'Native cache cannot expose suppressed current revision');
	} finally {
		$visibility(0);
	}
	fsSave($title->getPrefixedText(), '#REDIRECT [[WD FS native map other]]');
	fsFlush();
	same('not-current-wikitext', $cache->read($title)['status'], 'Native cache does not resurrect a redirect');
	return ['cold_parse_ms' => round($coldMs, 4), 'cold_read_only' => true, 'consumer_dependencies' => true, 'recursive_projection_rejected' => true,
		'multiple_native_calls_rejected' => true, 'template_edit_before_jobs' => true, 'revision_edit' => true, 'suppressed_revision' => true, 'redirect_replacement' => true];
}


/**
 * Exercise the real function arguments and typed API, not an injected HTML
 * response. The historical hook is registered only during the oracle
 * calls; the actual installed hook is compared as well.
 */
function fsArgumentMapConsumerStudy(ArgumentMapCache $cache, Title $target, array $data): array {
	$services = MediaWikiServices::getInstance();
	$lang = $data['language'];
	$mode = $data['kind'];
	$page = $target->getPrefixedText();
	$source = $data['left'][0]['page'] ?? $data['right'][0]['page'] ?? 'WD FS map unrelated';
	// Source existence was tested separately; use the actual fixture source.
	$contexts = ['full' => '', 'matching' => $source, 'missing' => 'WD FS map unrelated'];
	$read = static function(string $source, bool $candidate) use ($services, $cache, $page, $mode, $lang): \MediaWiki\Parser\ParserOutput {
		$parser = $services->getParserFactory()->create();
		if ($candidate) {
			$parser->setFunctionHook('argumentmap', static fn($parser, $frame, $nodes) =>
				ArgumentMap::render($parser, $frame, $nodes, $cache),
				\MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
		} else {
			$parser->setFunctionHook('argumentmap', [LegacyArgumentMap::class, 'render'],
				\MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
		}
		$call = '{{#argumentmap:render|' . rawurlencode($page) . '|' . rawurlencode($source) . '|' .
			($mode === 'debate' ? 'debate' : '') . '|encoding=uri|lang=' . $lang . '}}';
		return $parser->parse($call, Title::newFromText('WD FS real map consumer'), ParserOptions::newFromAnon());
	};
	$api = static function(string $source) use ($page, $mode, $lang): array {
		$request = new \MediaWiki\Request\FauxRequest(['action' => 'wikidebatesargumentmap',
			'page' => $page, 'source' => $source, 'mode' => $source === '' ? 'full' : $mode,
			'lang' => $lang, 'formatversion' => 2], false);
		$api = new \MediaWiki\Api\ApiMain($request);
		$api->execute();
		return $api->getResult()->getResultData([], ['Strip' => 'all']);
	};
	$report = [];
	foreach ($contexts as $context => $source) {
		$old = $read($source, false);
		$new = $read($source, true);
		$legacyHook = $services->getHookContainer()->scopedRegister('ParserFirstCallInit',
			static function($parser): void {
				$parser->setFunctionHook('argumentmap', [LegacyArgumentMap::class, 'render'],
					\MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
			});
		try {
			$oldApi = $api($source);
		} finally {
			\Wikimedia\ScopedCallback::consume($legacyHook);
		}
		$defaultApi = $api($source);
		$hook = $services->getHookContainer()->scopedRegister('ParserFirstCallInit',
			static function($parser) use ($cache): void {
				$parser->setFunctionHook('argumentmap', static fn($parser, $frame, $nodes) =>
					ArgumentMap::render($parser, $frame, $nodes, $cache),
					\MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
			});
		try {
			$newApi = $api($source);
		} finally {
			\Wikimedia\ScopedCallback::consume($hook);
		}
		$identity = AnonymousCacheSafety::forTitle($target);
		$recorded = false;
		foreach ($new->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE) as $entry) {
			if ($entry['link']->getNamespace() === $target->getNamespace() &&
				$entry['link']->getDBkey() === $target->getDBkey()) {
				$recorded = (int)$entry['pageid'] === $identity['pageId'] &&
					(int)$entry['revid'] === $identity['revisionId'];
			}
		}
		check($recorded, 'Real function invocation records target dependency');
		$oldHtml = $old->getRawText();
		$newHtml = $new->getRawText();
		$oldApiHtml = $oldApi['wikidebatesargumentmap']['html'] ?? null;
		$newApiHtml = $newApi['wikidebatesargumentmap']['html'] ?? null;
		check(is_string($oldApiHtml) && is_string($newApiHtml), 'Real typed API returns HTML for both readers');
		same($newApiHtml, $defaultApi['wikidebatesargumentmap']['html'] ?? null,
			'Actual installed hook equals the explicitly injected Redis reader');
		check(str_contains($newHtml, 'wk-arg-map'), 'Candidate renders the real map');
		$report[$context] = ['parser_exact' => $oldHtml === $newHtml, 'api_exact' => $oldApiHtml === $newApiHtml];
		if (!$report[$context]['parser_exact'] || !$report[$context]['api_exact']) {
			echo 'ARGUMENT_MAP_CONSUMER_DIFFERENCE ' . json_encode([
				'page' => $page, 'context' => $context, 'old_hash' => hash('sha256', $oldHtml),
				'new_hash' => hash('sha256', $newHtml), 'old_sample' => substr($oldHtml, 0, 1000),
				'new_sample' => substr($newHtml, 0, 1000), 'old_api_sample' => substr($oldApiHtml, 0, 1000),
				'new_api_sample' => substr($newApiHtml, 0, 1000)
			], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
		}
	}
	return $report;
}


/** Test the intended migration state without changing the native producers yet.
 * Remove the exact five map fields through SMW's own store API on one disposable
 * subject, then exercise a cold parse and actual typed API against that subject.
 */
function fsArgumentMapWithoutStoredFields(ArgumentMapCache $cache): array {
	$services = MediaWikiServices::getInstance();
	$page = 'WD FS map retired fields';
	$source = 'WD FS map retired fields argument';
	fsSave($source, 'Existing argument for retired-map test');
	fsSave($page, '{{#debate:render|lang=en|topic=Retired map fields|pro-arguments=' .
		$source . '⟬Retained display label⟬⟭}}');
	fsFlush();
	$title = Title::newFromText($page);
	$identity = AnonymousCacheSafety::forTitle($title);
	$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
	$store->clear();
	$data = $store->getSemanticData(\SMW\DataItems\WikiPage::newFromTitle($title));
	$before = fsSnapshot($data);
	$fields = [];
	$i18n = I18n::bundled();
	foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $name) {
		$key = str_replace(' ', '_', $i18n->message('ArgumentMap.props', 'en', $name));
		$fields[$key] = true;
	}
	check(count(array_intersect_key($before['properties'], $fields)) >= 2,
		'The persisted fixture genuinely had legacy map fields');
	foreach ($data->getProperties() as $property) {
		if (isset($fields[$property->getKey()])) {
			$data->removeProperty($property);
		}
	}
	$store->updateData($data);
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
	$without = fsStored($page);
	$expected = $before;
	$expected['properties'] = array_diff_key($before['properties'], $fields);
	same($expected, $without, 'Only map fields are removed from the disposable subject');
	same($identity['revisionId'], AnonymousCacheSafety::forTitle($title)['revisionId'],
		'Retiring the fields does not edit the source');
	$result = $cache->read($title);
	same('candidate', $result['status'], 'A page with no stored map fields still builds a map');
	same('projection', $result['origin'], 'Cold read uses source, not a previous map or ParserCache seed');
	same([['page' => $source, 'title' => 'Retained display label']], $result['data']['left'],
		'The exact list is recovered without SMW map fields');
	same('wan', $cache->read($title)['origin'], 'The regenerated list is shared through WAN');
	$api = new \MediaWiki\Api\ApiMain(new \MediaWiki\Request\FauxRequest([
		'action' => 'wikidebatesargumentmap', 'page' => $page, 'source' => $source,
		'mode' => 'debate', 'lang' => 'en', 'formatversion' => 2
	], false));
	$api->execute();
	$html = $api->getResult()->getResultData([], ['Strip' => 'all'])['wikidebatesargumentmap']['html'] ?? '';
	check(str_contains($html, '<b>Retained display label</b>'),
		'Installed typed API highlights the existing source without any stored map fields');

	// Exercise the actual third consumer: the dedicated debate in a native
	// argument article, with the old map fields still absent on its target.
	$consumerTitle = Title::newFromText('WD FS dedicated debate map consumer');
	$consumerSource = '{{#argument:render|lang=en|summary=Dedicated debate study|dedicated-debate=' . $page . '}}';
	$article = $services->getParserFactory()->create()->parse(
		$consumerSource, $consumerTitle, ParserOptions::newFromAnon());
	$html = $article->getRawText();
	check(str_contains($html, 'encart-debat-detaille') && str_contains($html, 'Retained display label'),
		'Native dedicated debate embeds the full cached map without SMW map fields');
	$dependency = false;
	foreach ($article->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE) as $entry) {
		if ($entry['link']->getNamespace() === $title->getNamespace() &&
			$entry['link']->getDBkey() === $title->getDBkey()) {
			$dependency = (int)$entry['pageid'] === $identity['pageId'] &&
				(int)$entry['revid'] === $identity['revisionId'];
		}
	}
	check($dependency, 'Dedicated debate registers the actual source revision');
	$articleData = fsSnapshot($article->getExtensionData(\SMW\ParserData::DATA_ID));
	$dedicatedProperty = str_replace(' ', '_', $i18n->message('Argument.props', 'en', 'detailed_debate'));
	check(isset($articleData['properties'][$dedicatedProperty]), 'Real Page-valued dedicated debate relation is retained');

	$missing = Title::newFromText('WD FS missing dedicated debate map');
	$missingSource = str_replace($page, $missing->getPrefixedText(), $consumerSource);
	$missingOutput = $services->getParserFactory()->create()->parse(
		$missingSource, $consumerTitle, ParserOptions::newFromAnon());
	check(!str_contains($missingOutput->getRawText(), 'encart-debat-detaille'), 'Missing debate has no map box');
	$registeredMissing = false;
	foreach ($missingOutput->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE) as $entry) {
		if ($entry['link']->getNamespace() === $missing->getNamespace() &&
			$entry['link']->getDBkey() === $missing->getDBkey()) {
			$registeredMissing = (int)$entry['pageid'] === 0 && (int)$entry['revid'] === 0;
		}
	}
	check($registeredMissing, 'Missing debate creation can invalidate the article');
	// Persist the same article with a missing target. Native LinksUpdate
	// must retain the transclusion dependency, not just a local page link.
	fsSave($consumerTitle->getPrefixedText(), $missingSource);
	fsFlush();
	$db = $services->getConnectionProvider()->getReplicaDatabase();
	check((bool)$db->newSelectQueryBuilder()->select('tl_from')->from('templatelinks')
		->join('linktarget', null, 'tl_target_id = lt_id')
		->where(['tl_from' => $consumerTitle->getArticleID(), 'lt_namespace' => NS_MAIN,
			'lt_title' => $missing->getDBkey()])->caller(__METHOD__)->fetchField(),
		'The persisted article records the missing debate in templatelinks');
	fsSave($missing->getPrefixedText(), '{{#debate:render|lang=en|pro-arguments=' .
		$source . '⟬Newly available debate label⟬⟭}}');
	fsFlush();
	$createdOutput = $services->getParserFactory()->create()->parse(
		$missingSource, $consumerTitle, ParserOptions::newFromAnon());
	check(str_contains($createdOutput->getRawText(), 'encart-debat-detaille') &&
		str_contains($createdOutput->getRawText(), 'Newly available debate label'),
		'An initially absent dedicated debate becomes visible when created');
	same($without, fsStored($page), 'Reading the new map does not restore retired semantic fields');
	fsFlush();
	return ['cold_projection' => true, 'wan_hit' => true, 'typed_api_bold' => true,
		'dedicated_debate' => true, 'dedicated_dependency' => true, 'missing_target_dependency' => true, 'missing_target_creation' => true,
		'remaining_semantic_fields_preserved' => true];
}
