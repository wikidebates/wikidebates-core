<?php

use MediaWiki\Extension\DebatePHP\ArgumentMap;
use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserCache;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IDBAccessObject;

/** Exercise real native map cache reads against the same isolated Redis or DB backend. */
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
	$parserCache = new ParserCache('wd-map-experiment-parser', $backend, '20200101000000',
		$services->getHookContainer(), $services->getJsonCodec(), $services->getStatsFactory(),
		new \Psr\Log\NullLogger(), $services->getTitleFactory(), $services->getWikiPageFactory(),
		$services->getGlobalIdGenerator());
	$report = ['backend' => get_class($backend), 'cases' => []];
	$wan = new WANObjectCache(['cache' => $backend]);
	$production = new ArgumentMapCache($wan, $parserCache);
	$report['short_parser_validity'] = fsArgumentMapShortParserValidity($production, $wan, $parserCache);
	$report['native_cache_lifecycle'] = fsNativeArgumentMapCacheLifecycle($production);
	$report['retired_storage_consumer'] = fsArgumentMapWithoutStoredFields($production);
	foreach (['fr', 'en'] as $lang) {
		foreach (['debate', 'argument'] as $kind) {
			foreach (['complete', 'measured'] as $size) {
				$title = Title::newFromText('WD FS ' . $size . ' ' . $kind . ' ' . $lang);
				$stored = fsArgumentMapPreprocessStored($title);
				same('candidate', $stored['status'], 'Structured cache benchmark fixture');
				$data = $stored['structured'];
				if ( !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
					fsAssertNoRetiredMapFields( fsStored( $title->getPrefixedText() ), $title->getPrefixedText() );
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
						if ( $method === 'map_only' && !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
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

				$readers = [];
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
				for ($round = 0; $round < 7; $round++) {
					$order = array_keys($readers);
					if ($round % 2) { $order = array_reverse($order); }
					foreach ($order as $reader) {
						$start = hrtime(true);
						$readers[$reader]();
						$samples[$reader][] = (hrtime(true) - $start) / 1000000;
					}
				}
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


/** An existing short-lived ParserOutput must not acquire 24 hours of validity. */
function fsArgumentMapShortParserValidity(ArgumentMapCache $cache, WANObjectCache $wan,
	ParserCache $parserCache): array {
	$services = MediaWikiServices::getInstance();
	$title = Title::newFromText('WD FS map short parser validity');
	$source = '{{#debate:render|lang=en|topic=Short validity|pro-arguments=WD FS short item⟬Short label⟬⟭}}';
	fsSave($title->getPrefixedText(), $source);
	fsFlush();
	$identity = AnonymousCacheSafety::forTitle($title);
	$page = $services->getPageStore()->getPageById($identity['pageId'], IDBAccessObject::READ_LATEST);
	$options = ParserOptions::newFromAnon();
	$output = $services->getParserFactory()->create()
		->parse($source, $title, $options, true, true, $identity['revisionId']);
	$output->setCacheTime(wfTimestampNow());
	$output->setCacheRevisionId($identity['revisionId']);
	$output->updateCacheExpiry(120);
	$parserCache->save($output, $page, $options);
	$result = $cache->read($title);
	same('candidate', $result['status'], 'Short-lived parser output still yields a map');
	same('parser-cache', $result['origin'], 'Read the actual short-lived ParserCache entry');
	check($result['ttl'] > 0 && $result['ttl'] <= 120, 'Projection inherits remaining parser validity');
	$format = (new ReflectionClass(ArgumentMapCache::class))->getConstant('FORMAT');
	$key = $wan->makeKey('wd-map-lists', $format, $identity['pageId'], $identity['revisionId'],
		$identity['fingerprint'], $services->getMainConfig()->get('CacheEpoch'));
	$value = $wan->get($key, $ttl);
	check(is_array($value) && $ttl > 0 && $ttl <= $result['ttl'] + 1,
		'Stored WAN TTL is limited by the actual short parser validity');
	same('wan', $cache->read($title)['origin'], 'Short-lived map is reusable while valid');
	return ['parser_remaining_s' => $result['ttl'], 'wan_ttl_s' => $ttl];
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
	$snapshot = static fn () => defined( 'WD_TEST_NATIVE_ONLY' )
		? AnonymousCacheSafety::forTitle( $title )
		: fsStored( $title->getPrefixedText() );
	$before = $snapshot();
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
	same( $before, $snapshot(), 'Cold read leaves persisted page state unchanged' );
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
 * response. Compare the explicitly injected native reader with the installed hook.
 */
function fsArgumentMapConsumerStudy(ArgumentMapCache $cache, Title $target, array $data): array {
	$services = MediaWikiServices::getInstance();
	$lang = $data['language'];
	$mode = $data['kind'];
	$page = $target->getPrefixedText();
	$source = $data['left'][0]['page'] ?? $data['right'][0]['page'] ?? 'WD FS map unrelated';
	// Source existence was tested separately; use the actual fixture source.
	$contexts = ['full' => '', 'matching' => $source, 'missing' => 'WD FS map unrelated'];
	$read = static function(string $source) use ($services, $cache, $page, $mode, $lang): \MediaWiki\Parser\ParserOutput {
		$parser = $services->getParserFactory()->create();
		$parser->setFunctionHook('argumentmap', static fn($parser, $frame, $nodes) =>
			ArgumentMap::render($parser, $frame, $nodes, $cache),
			\MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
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
		$new = $read($source);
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
		$newHtml = $new->getRawText();
		$newApiHtml = $newApi['wikidebatesargumentmap']['html'] ?? null;
		check(is_string($newApiHtml), 'Real typed API returns native HTML');
		same($newApiHtml, $defaultApi['wikidebatesargumentmap']['html'] ?? null,
			'Actual installed hook equals the explicitly injected Redis reader');
		check(str_contains($newHtml, 'wk-arg-map'), 'Candidate renders the real map');
		$report[$context] = ['api_exact' => $newApiHtml === ($defaultApi['wikidebatesargumentmap']['html'] ?? null),
			'native_map' => true];
	}
	return $report;
}


/** Verify real native persistence and the third consumer with no legacy fields. */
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
	$i18n = I18n::bundled();
	$snapshot = static fn () => defined( 'WD_TEST_NATIVE_ONLY' )
		? AnonymousCacheSafety::forTitle( $title )
		: fsStored( $page );
	$without = $snapshot();
	if ( !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
		fsAssertNoRetiredMapFields( $without, $page );
		$relation = str_replace( ' ', '_', $i18n->message( 'Debate.props', 'en', 'arg_pro' ) );
		check( isset( $without['properties'][$relation] ), 'Real Page-valued pro argument relation is persisted' );
	}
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
	$volatile = $services->getHookContainer()->scopedRegister('ParserAfterParse', static function($parser): void {
		if (str_ends_with($parser->getTitle()->getText(), ' volatile')) {
			$parser->getOutput()->updateCacheExpiry(0);
		}
	});
	foreach ([
		'redirect' => ['#REDIRECT [[' . $page . ']]', true],
		'plain' => ['Ordinary public text', true],
		'nested' => ['{{#debate:render|lang=en|pro-arguments={{#argumentmap:render|' . $page . '}}}}', true],
		'ambiguous' => [str_repeat('{{#debate:render|lang=en}}', 2), false],
		'plain volatile' => ['Ordinary public text', false],
		'nested volatile' => ['{{#argumentmap:render|' . $page . '}}', false],
	] as $case => [$sourceText, $cacheable]) {
		$target = 'WD FS dedicated debate ' . $case;
		fsSave($target, $sourceText);
		fsFlush();
		$optional = $services->getParserFactory()->create()->parse(
			str_replace($page, $target, $consumerSource), $consumerTitle, ParserOptions::newFromAnon());
		check(str_contains($optional->getRawText(), $target) &&
			!str_contains($optional->getRawText(), 'encart-debat-detaille'),
			"Dedicated debate keeps its link without a partial map ($case)");
		same($cacheable, $optional->isCacheable(), "Optional map cacheability ($case)");
		$required = $services->getParserFactory()->create()->parse(
			'{{#argumentmap:render|' . $target . '}}', $consumerTitle, ParserOptions::newFromAnon());
		check(!$required->isCacheable(), "Required map remains uncacheable ($case)");
	}
	\Wikimedia\ScopedCallback::consume($volatile);
	if ( !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
		$articleData = fsSnapshot($article->getExtensionData(\SMW\ParserData::DATA_ID));
		$dedicatedProperty = str_replace(' ', '_', $i18n->message('Argument.props', 'en', 'detailed_debate'));
		check(isset($articleData['properties'][$dedicatedProperty]), 'Real Page-valued dedicated debate relation is retained');
	}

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
	same( $without, $snapshot(), 'Reading the new map preserves persisted page state' );
	fsFlush();
	return ['cold_projection' => true, 'wan_hit' => true, 'typed_api_bold' => true,
		'dedicated_debate' => true, 'dedicated_dependency' => true, 'missing_target_dependency' => true, 'missing_target_creation' => true,
		'persisted_page_state_preserved' => true];
}
