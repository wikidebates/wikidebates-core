<?php

use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Request\FauxRequest;
use Wikimedia\ScopedCallback;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;

require_once __DIR__ . '/argumentMapDom.php';

function fsArgumentMapCases(): void {
	fsRetiredArgumentMapFixtures();
	fsNativeArgumentMapCases();
	fsArgumentMapRedirectCases();
	fsArgumentMapHtmlApiCases();
	fsArgumentMapBatchIdentityCases();
	fsNativeArgumentMapBenchmark();
}

/** Persist obsolete fields only to prove the native transports ignore them. */
function fsRetiredArgumentMapFixtures(): void {
	$i18n = I18n::bundled();
	$mapItems = \MediaWiki\Extension\DebatePHP\SerializedData::class;
	same([['page' => 'A', 'title' => 'A'], ['page' => 'B', 'title' => '0'],
		['page' => 'C', 'title' => 'label⟬tail']], iterator_to_array($mapItems::mapItems(' A -;- B⟬0 -;- C⟬label⟬tail -;- ', '-;-')),
		'Shared structured map projection preserves bare titles, zero and extra field markers');
	same('A', $mapItems::mapItem('A', 'A'), 'Shared serialization omits redundant labels');
	same('A⟬B', $mapItems::mapItem('A', 'B'), 'Shared serialization preserves different labels');
	fsSave('WD Map source', 'Source');
	fsSave('WD Map other', 'Other');
	foreach (['fr', 'en'] as $lang) {
		$properties = [];
		foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $key) {
			$properties[$key] = $i18n->message('ArgumentMap.props', $lang, $key);
			fsSave('Property:' . $properties[$key], '[[Has type::Text]]');
		}
		$page = 'WD Map fixture ' . $lang;
		$values = [
			'arg_map' => 'WD Map stored fallback',
			'pro_list' => 'WD_Map_source⟬Source alias-;-WD Map other⟬Other label',
			'con_list' => 'WD Map redlink⟬Missing',
			'justifs_list' => 'WD Map other⟬0⟭WD_Map_source⟬Source alias⟭WD Map été + 100%⟬Encoded source',
			'objs_list' => 'WD Map other'
		];
		$assign = [];
		foreach ($values as $key => $value) {
			$assign[] = $properties[$key] . '=' . $value;
		}
		fsSave($page, '{{#set:' . implode('|', $assign) . '}}');
		fsFlush();
		same(5, count(array_intersect_key(fsStored($page)['properties'], fsRetiredMapKeys())),
			'All five retired fields really exist on the disposable legacy-only page');
	}
	if (in_array(SMW_VERSION, ['7.3.1', '7.4.1'], true)) {
		fsArgumentMapStorageAuditMaintenance();
	}
}

/** Measure real MediaWiki API payloads rather than a synthetic JSON estimate. */
function fsArgumentMapApiEnvelope(string $page, string $source, string $kind, string $lang): void {
	$call = static function(string $text, bool $compact): array {
		$params = ['action' => 'parse', 'text' => $text, 'contentmodel' => 'wikitext',
			'formatversion' => 2, 'usearticle' => 1, 'redirects' => 1, 'uselang' => $GLOBALS['wgLanguageCode']];
		if ($compact) {
			$params['prop'] = 'text';
			$params['disablelimitreport'] = 1;
		}
		$api = new ApiMain(new FauxRequest($params, true));
		$api->execute();
		return $api->getResult()->getResultData([], ['Strip' => 'all']);
	};
	$visible = static function(array $response): string {
		$html = $response['parse']['text'] ?? null;
		check(is_string($html), 'Actual API response contains HTML');
		// The browser already discards comments; ignore whitespace only between tags.
		return trim(preg_replace('/>\s+</', '><', preg_replace('/<!--[\s\S]*?-->/', '', $html)));
	};
	foreach (['full', $kind] as $mode) {
		$text = '{{#argumentmap:render|' . rawurlencode($page) . '|' .
			rawurlencode($mode === 'full' ? '' : $source) . '|' . ($mode === 'debate' ? 'debate' : '') .
			'|encoding=uri|lang=' . $lang . '}}';
		$original = $call($text, false);
		$compact = $call($text, true);
		$typedParams = ['action' => 'wikidebatesargumentmap', 'page' => $page,
			'source' => $mode === 'full' ? '' : $source,
			'mode' => $mode, 'lang' => $lang,
			'formatversion' => 2, 'uselang' => $GLOBALS['wgLanguageCode']];
		$typedCall = static function() use ($typedParams): array {
			$typed = new ApiMain(new FauxRequest($typedParams, false));
			$typed->execute();
			return $typed->getResult()->getResultData([], ['Strip' => 'all']);
		};
		$typedResponse = $typedCall();
		check(str_contains($visible($compact), 'wk-arg-map'), 'Transport comparison renders a real native map: ' . $page . '/' . $mode);
		check(str_contains($visible($compact), 'Third label'), 'Native map contains the fixture items');
		same($mode !== 'full', str_contains($visible($compact), '<b>Third label</b>'),
			'Native map contextualizes only the selected source');
		same(fsArgumentMapDom($compact['parse']['text']), fsArgumentMapDom($typedResponse['wikidebatesargumentmap']['html']),
			'Typed API keeps map HTML: ' . $lang . '/' . $mode);
		same($visible($original), $visible($compact), 'Compact API keeps map HTML: ' . $lang . '/' . $mode);
		check(isset($original['parse']['links']) && !isset($compact['parse']['links']),
			'Compact request omits the default links payload');
		$before = strlen(json_encode($original, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		$after = strlen(json_encode($compact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		check($after < $before, 'Compact JSON is strictly smaller');
		$typedBytes = strlen(json_encode($typedResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
		echo 'ARGUMENTMAP_API_BYTES ' . json_encode(['lang' => $lang, 'mode' => $mode,
			'default' => $before, 'compact' => $after, 'typed' => $typedBytes], JSON_THROW_ON_ERROR) . "\n";

		// Measure the entire PHP API envelope (including JSON serialization),
		// not the network or the browser. Alternate order and clear only the
		// isolated SMW Store's internal state before each measured call.
		$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
		$times = ['compact' => [], 'typed' => []];
		for ($i = 0; $i < 12; $i++) {
			foreach ($i % 2 === 0 ? ['compact', 'typed'] : ['typed', 'compact'] as $transport) {
				$store->clear();
				$started = hrtime(true);
				$response = $transport === 'compact' ? $call($text, true) : $typedCall();
				json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
				$times[$transport][] = (hrtime(true) - $started) / 1000;
				same(fsArgumentMapDom($compact['parse']['text']), fsArgumentMapDom($transport === 'compact' ?
					$response['parse']['text'] : $response['wikidebatesargumentmap']['html']),
					'Measured transport retains visible map HTML');
			}
		}
		foreach ($times as &$samples) {
			sort($samples);
		}
		unset($samples);
		echo 'ARGUMENTMAP_API_TIMING ' . json_encode(['lang' => $lang, 'mode' => $mode,
			'read_mode' => 'native',
			'compact_median_us' => ($times['compact'][5] + $times['compact'][6]) / 2,
			'typed_median_us' => ($times['typed'][5] + $times['typed'][6]) / 2], JSON_THROW_ON_ERROR) . "\n";
	}
}

/** The storage inventory uses a real persisted subject, without changing it. */
function fsArgumentMapStorageAuditMaintenance(): void {
	require_once dirname(__DIR__) . '/maintenance/AuditArgumentMapStorage.php';
	$title = Title::newFromText('WD Map fixture fr');
	check($title && $title->exists(), 'Storage inventory fixture exists');
	$before = fsStored($title->getPrefixedText());
	$services = MediaWikiServices::getInstance();
	$revision = $services->getRevisionLookup()->getRevisionByTitle($title)->getId();
	foreach ([true, false] as $sourcesOnly) {
		$audit = new class extends AuditArgumentMapStorage {
			public array $records = [];
			protected function output($out, $channel = null) {
				$this->records[] = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);
			}
		};
		$options = ['after' => $title->getArticleID() - 1, 'limit' => 1, 'consumer-details' => true];
		if ($sourcesOnly) {
			$options['sources-only'] = true;
		}
		$audit->loadParamsAndArgs('AuditArgumentMapStorage', $options, []);
		$audit->execute();
		$records = array_column($audit->records, null, 'type');
		$summary = $records['summary'] ?? [];
		same(1, $summary['pages'], 'Bounded inventory reads one existing page');
		same(0, $summary['unreadable'], 'Public inventory fixture readable');
		same(0, $summary['errors'], 'Storage inventory succeeded');
		same($sourcesOnly, $summary['sources_only'], 'Inventory mode preserved');
		check(in_array('map-property-fr', $records['source-candidate']['signals'] ?? [], true),
			'Literal French property reference detected in a real revision');
		check(is_int($records['source-candidate']['direct_transclusions'] ?? null) &&
			($records['source-candidate']['matching_lines'] ?? 0) > 0,
			'Consumer details include actual incoming transclusions and source lines');
		if ($sourcesOnly) {
			same([], $summary['storage'], 'Source-only scan performs no semantic inspection');
		} else {
			same('unknown-or-mixed-kind', $records['storage-candidate']['status'] ?? null,
				'An arbitrary legacy map without a kind marker is not certified');
			check($summary['storage']['map_bytes'] > 0, 'Actual stored map byte count');
		}
	}
	same($before, fsStored($title->getPrefixedText()), 'Inventory preserves stored semantic values');
	same($revision, $services->getRevisionLookup()->getRevisionByTitle($title)->getId(),
		'Inventory preserves page revision');
	check(!$services->getJobQueueGroup()->queuesHaveJobs(), 'Inventory schedules no jobs');
	echo "OK: bounded argument-map storage and source audit on real persisted data\n";
}


/** The native audit runs the production projection and must not persist its ParserOutput. */
function fsArgumentMapNativeProjectionAuditMaintenance(string $page): void {
	require_once dirname(__DIR__) . '/maintenance/AuditArgumentMapStorage.php';
	$title = Title::newFromText($page);
	$before = fsStored($page);
	fsAssertNoRetiredMapFields($before, $page);
	$services = MediaWikiServices::getInstance();
	$record = $services->getRevisionLookup()->getRevisionByTitle($title);
	$revision = $record->getId();
	$audit = new class extends AuditArgumentMapStorage {
		public array $records = [];
		protected function output($out, $channel = null) {
			$this->records[] = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);
		}
	};
	$audit->loadParamsAndArgs('AuditArgumentMapStorage', [
		'after' => $title->getArticleID() - 1, 'limit' => 1, 'native-projection' => true
	], []);
	$audit->execute();
	$summary = array_column($audit->records, null, 'type')['summary'];
	same(1, $summary['pages'], 'Native audit reads one persisted subject');
	same(0, $summary['errors'], 'Native audit has no read errors');
	same([], $summary['native_projection'], 'Retired storage is absent after a normal page save');
	$content = $record->getContent(\MediaWiki\Revision\SlotRecord::MAIN, \MediaWiki\Revision\RevisionRecord::FOR_PUBLIC);
	$source = $content->getText();
	$projectionMethod = new ReflectionMethod(AuditArgumentMapStorage::class, 'nativeProjection');
	$candidate = $projectionMethod->invoke($audit, $source, $title, $revision);
	same('candidate', $candidate['status'], 'Current source still produces a portable map');
	// A synthetic legacy snapshot tests the migration diagnostic, not the native writer.
	$properties = [
		'Argument_map' => [[2, $candidate['map']]],
		'Pro_list' => [[2, $candidate['left']]],
		'Con_list' => [[2, $candidate['right']]],
		'Debate_number' => [[9, '42#0##']]
	];
	$observation = ArgumentMapStorageStudy::inspect($properties)[0];
	same('exact', ArgumentMapStorageStudy::compareSource($properties, $candidate, $observation),
		'Diagnostic fixture starts with an exact native projection');
	$equivalent = $candidate;
	$equivalent['left'] = str_replace(' -;- WD native map other -;- ',
		' -;- WD native map other⟬WD native map other -;- ', $candidate['left'], $count);
	same(1, $count, 'Diagnostic fixture includes one bare title');
	same('different-left', ArgumentMapStorageStudy::compareSource($properties, $equivalent, $observation),
		'Historical serialized strings remain strictly distinct');
	same('equivalent-ordered-items', ArgumentMapStorageStudy::compareNative($properties, $equivalent, $observation),
		'Identical ordered items and full map are certified independently of redundant serialization');
	$equivalent['right'] .= ' -;- Diagnostic extra item';
	same('different-left', ArgumentMapStorageStudy::compareNative($properties, $equivalent, $observation),
		'A real difference in the other column prevents equivalence');
	$candidate['map'] .= 'é';
	$candidate['left'] .= ' -;- Diagnostic extra item';
	$fields = ArgumentMapStorageStudy::differences($properties, $candidate, $observation);
	same('different', $fields['map']['status'], 'Report a map mismatch');
	same('different', $fields['left']['status'], 'Report a list mismatch independently of the map');
	same(false, $fields['left']['same_ordered_items'], 'Report changed ordered list items');
	same('exact', $fields['right']['status'], 'Report unchanged list');
	check(str_ends_with($fields['map']['native_context'], 'é'), 'Unicode difference context preserves multibyte text');
	same($before, fsStored($page), 'Private projection preserves stored semantic values');
	same($revision, $services->getRevisionLookup()->getRevisionByTitle($title)->getId(),
		'Private projection preserves page revision');
	check(!$services->getJobQueueGroup()->queuesHaveJobs(), 'Native audit schedules no jobs for native fixture');
	echo "OK: actual native projection audit on a persisted page\n";
}

/** Exercise the installed hook, without replacing it or injecting an oracle. */
function fsNativeArgumentMapCases(): void {
	$services = MediaWikiServices::getInstance();
	$render = static function(string $page, string $source, string $kind, string $lang) use ($services): string {
		$call = '{{#argumentmap:render|' . rawurlencode($page) . '|' . rawurlencode($source) . '|' .
			($kind === 'debate' ? 'debate' : '') . '|encoding=uri|lang=' . $lang . '}}';
		return $services->getParserFactory()->create()
			->parse($call, Title::newFromText('WD native map caller'), ParserOptions::newFromAnon())->getRawText();
	};
	$normalized = \MediaWiki\Extension\DebatePHP\ArgumentMapProjection::compact('argument', 'fr', [
		['page' => "\u{200E}Accents été\u{200E}\u{200E}", 'title' => "0\u{200E}"],
		['page' => 'Accents été', 'title' => "Mixed\u{200E}direction"],
		['page' => 'Accents été', 'title' => "Join\u{200D}er\u{200F}"]
	], []);
	same([
		['page' => 'Accents été', 'title' => '0'],
		['page' => 'Accents été', 'title' => "Mixed\u{200E}direction"],
		['page' => 'Accents été', 'title' => "Join\u{200D}er\u{200F}"]
	], $normalized['left'], 'Only boundary LRM marks are cleaned; preserve internal direction marks, joiners and duplicates');
	$existing = 'WD native argument été + 100%';
	$other = 'WD native map other';
	$redlink = 'WD native map not created';
	fsSave($existing, 'Public source');
	fsSave($other, 'Other argument');
	foreach (['fr', 'en'] as $lang) {
		foreach (['debate', 'argument'] as $kind) {
			$page = 'WD native map + 100% ' . $kind . ' ' . $lang;
			$fields = $kind === 'debate' ? ['pro-arguments', 'con-arguments'] : ['justifications', 'objections'];
			$left = $existing . "\u{200E}⟬First label\u{200E}⟬⟭" . $other . "⟬0\u{200E}⟬⟭" .
				$other . '⟬' . $other . '⟬⟭' . $existing . '⟬Second label⟬⟭';
			$right = $existing . "\u{200E}\u{200E}⟬Third label\u{200E}\u{200E}⟬⟭" . $redlink . '⟬Missing label⟬⟭';
			$text = '{{#' . $kind . ':render|lang=' . $lang . '|' .
				$fields[0] . '=' . $left . '|' . $fields[1] . '=' . $right . '}}';
			// Simulate a migrated page whose preceding revision still had historical fields.
			$props = [];
			foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $key) {
				$props[] = I18n::bundled()->message('ArgumentMap.props', $lang, $key) . '=Historical value';
			}
			fsSave($page, '{{#set:' . implode('|', $props) . '}}');
			fsFlush();
			same(5, count(array_intersect_key(fsStored($page)['properties'], fsRetiredMapKeys())),
				'Disposable subject has all five obsolete fields before native replacement');
			fsSave($page, $text);
			fsFlush();
			$snapshot = fsStored($page);
			fsAssertNoRetiredMapFields($snapshot, $page);
			foreach ($kind === 'debate' ? ['arg_pro', 'arg_con'] : ['justif', 'obj'] as $key) {
				$name = str_replace(' ', '_', I18n::bundled()->message('Argument.props', $lang, $key));
				check(!empty($snapshot['properties'][$name]), 'Real argument relation retained: ' . $name);
			}
			$full = $render($page, '', $kind, $lang);
			check(str_contains($full, 'wk-arg-map') && !str_contains($full, '<b>First label</b>'),
				'Default hook renders a full native map');
			$contextual = $render($page, $existing, $kind, $lang);
			foreach (['First', 'Second', 'Third'] as $label) {
				check(str_contains($contextual, '<b>' . $label . ' label</b>'),
					'Default hook highlights every matching source');
			}
			check(str_contains($contextual, '>0</a>'), 'Literal zero remains the displayed title');
			check(!str_contains($full, "\u{200E}") && !str_contains($contextual, "\u{200E}"),
				'Full and contextual native map discard stray title-field boundary marks');
			$missing = $render($page, $redlink, $kind, $lang);
			check(!str_contains($missing, '<b>Missing label</b>') && str_contains($missing, 'class="new"'),
				'Missing source remains a red link');
			$typed = new ApiMain(new FauxRequest(['action' => 'wikidebatesargumentmap',
				'page' => $page, 'source' => $existing, 'mode' => $kind, 'lang' => $lang,
				'formatversion' => 2], false));
			$typed->execute();
			$html = $typed->getResult()->getResultData([], ['Strip' => 'all'])['wikidebatesargumentmap']['html'] ?? '';
			check(str_contains($html, '<b>Third label</b>'), 'Default typed API uses the native reader');
			fsArgumentMapApiEnvelope($page, $existing, $kind, $lang);
			fsSave($page, str_replace('First label', 'Updated label', $text));
			fsFlush();
			fsAssertNoRetiredMapFields(fsStored($page), $page . '/edit');
			$updated = $render($page, $existing, $kind, $lang);
			check(str_contains($updated, '<b>Updated label</b>') && !str_contains($updated, 'First label'),
				'Default map hook reads new revisions');
		}
	}
	if (in_array(SMW_VERSION, ['7.3.1', '7.4.1'], true)) {
		fsArgumentMapNativeProjectionAuditMaintenance('WD native map + 100% debate en');
	}
	// Keep the legacy-only subjects persisted; neither installed transport
	// may query SMW or recover a map from these obsolete annotations.
	$queries = 0;
	$queryHook = $services->getHookContainer()->scopedRegister('SMW::Store::BeforeQueryResultLookupComplete',
		static function() use (&$queries): bool {
			$queries++;
			return true;
		});
	try {
		foreach (['fr', 'en'] as $lang) {
			$page = 'WD Map fixture ' . $lang;
			foreach (['full', 'debate', 'argument'] as $mode) {
				$source = $mode === 'full' ? '' : 'WD Map source';
				$html = $render($page, $source, $mode, $lang);
				$typed = new ApiMain(new FauxRequest(['action' => 'wikidebatesargumentmap',
					'page' => $page, 'source' => $source, 'mode' => $mode, 'lang' => $lang,
					'formatversion' => 2], false));
				$typed->execute();
				$apiHtml = $typed->getResult()->getResultData([], ['Strip' => 'all'])['wikidebatesargumentmap']['html'] ?? null;
				check(is_string($apiHtml), 'Typed API returns HTML for a legacy-only subject');
				foreach ([$html, $apiHtml] as $result) {
					check(!str_contains($result, 'wk-arg-map') && !str_contains($result, 'WD Map stored fallback') &&
						!str_contains($result, 'Source alias'), 'Installed reader never falls back to SMW: ' . $lang . '/' . $mode);
				}
			}
		}
	} finally {
		ScopedCallback::consume($queryHook);
	}
	same(0, $queries, 'Both native transports ignore obsolete SMW-only maps without querying SMW');
	// Empty native lists must still render the two normal empty columns.
	foreach (['fr', 'en'] as $lang) {
		foreach (['debate', 'argument'] as $kind) {
			$page = 'WD native empty ' . $kind . ' ' . $lang;
			fsSave($page, '{{#' . $kind . ':render|lang=' . $lang . '}}');
			fsFlush();
			$html = $render($page, '', $kind, $lang);
			check(str_contains($html, 'wk-arg-map') && substr_count($html, 'carte-vide') === 2,
				'An actual native page with empty lists retains both empty columns');
			fsAssertNoRetiredMapFields(fsStored($page), $page);
		}
	}

	$invalid = $render('WD Map]] OR [[+', $existing, 'debate', 'en');
	check(!str_contains($invalid, 'wk-arg-map'), 'Invalid title is rejected by the default hook');
	echo "OK: installed native map hook and typed API, FR/EN, both kinds, encoded titles, duplicates, zero, redlinks and edits\n";
}


/** Current page identity includes its direct, publicly readable local aliases. */
function fsArgumentMapRedirectCases(): void {
	$services = MediaWikiServices::getInstance();
	$current = "WD map redirect target l'été + 100% & texte";
	$other = 'WD map redirect unrelated';
	$alias = 'WD map former argument title';
	$otherAlias = 'WD map other alias';
	$double = 'WD map double redirect';
	$broken = 'WD map broken redirect';
	$hidden = 'WD map hidden redirect';
	fsSave($current, 'Current argument');
	fsSave($other, 'Unrelated argument');
	fsSave($alias, '#REDIRECT [[' . $current . ']]');
	fsSave($otherAlias, '#REDIRECT [[' . $other . ']]');
	fsSave($double, '#REDIRECT [[' . $alias . ']]');
	fsSave($broken, '#REDIRECT [[WD map missing destination]]');
	fsSave($hidden, '#REDIRECT [[' . $current . ']]');
	fsFlush();

	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$hiddenTitle = Title::newFromText($hidden);
	$hiddenRevision = $services->getRevisionLookup()->getRevisionByTitle($hiddenTitle)->getId();
	$visibility = static function(int $flags) use ($db, $hiddenRevision): void {
		$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => $flags])
			->where(['rev_id' => $hiddenRevision])->caller(__METHOD__)->execute();
	};
	$api = static function(string $page, string $source, string $mode, string $lang): string {
		$request = new ApiMain(new FauxRequest(['action' => 'wikidebatesargumentmap',
			'page' => $page, 'source' => $source, 'mode' => $mode, 'lang' => $lang,
			'formatversion' => 2], false));
		$request->execute();
		$html = $request->getResult()->getResultData([], ['Strip' => 'all'])['wikidebatesargumentmap']['html'] ?? null;
		check(is_string($html) && str_contains($html, 'wk-arg-map'), 'Real native API map');
		return $html;
	};
	$cases = [];
	foreach (['fr', 'en'] as $lang) {
		foreach (['debate', 'argument'] as $kind) {
			$page = 'WD map redirect ' . $kind . ' ' . $lang;
			$fields = $kind === 'debate' ? ['pro-arguments', 'con-arguments'] : ['justifications', 'objections'];
			$left = $current . '⟬Current label⟬⟭' . $alias . '⟬First alias label⟬⟭' .
				$otherAlias . '⟬Other alias label⟬⟭' . $double . '⟬Double alias label⟬⟭';
			$right = $alias . '⟬Second alias label⟬⟭' . $alias . '⟬⟬⟭' .
				$broken . '⟬Broken alias label⟬⟭' .
				$other . '⟬Same label as current page⟬⟭' . $hidden . '⟬Hidden alias label⟬⟭';
			fsSave($page, '{{#' . $kind . ':render|lang=' . $lang . '|' .
				$fields[0] . '=' . $left . '|' . $fields[1] . '=' . $right . '}}');
			fsFlush();
			fsAssertNoRetiredMapFields(fsStored($page), $page);
			$cases[] = [$page, $kind, $lang];
		}
	}

	try {
		$visibility(\MediaWiki\Revision\RevisionRecord::DELETED_TEXT |
			\MediaWiki\Revision\RevisionRecord::DELETED_RESTRICTED);
		foreach ($cases as [$page, $kind, $lang]) {
			$call = '{{#argumentmap:render|' . rawurlencode($page) . '|' . rawurlencode($current) . '|' .
				($kind === 'debate' ? 'debate' : '') . '|encoding=uri|lang=' . $lang . '}}';
			$output = $services->getParserFactory()->create()->parse($call,
				Title::newFromText('WD map redirect caller'), ParserOptions::newFromAnon());
			foreach ([$output->getRawText(), $api($page, $current, $kind, $lang)] as $html) {
				$literal = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
				check(str_contains($literal, '<b>Current label</b>') &&
					!str_contains($literal, '>Current label</a>'), 'Exact title match preserves its label');
				same(3, substr_count($literal, '<b>' . $current . '</b>'),
					'Each matching redirect displays its actual destination title in bold, including an omitted label');
				foreach (['First alias label', 'Second alias label', $alias] as $label) {
					check(!str_contains($literal, '<b>' . $label . '</b>') && !str_contains($literal, '>' . $label . '</a>'),
						'Redirect does not display its old label or a clickable link: ' . $label);
				}
				foreach (['Other alias label', 'Double alias label', 'Broken alias label',
					'Same label as current page', 'Hidden alias label'] as $label) {
					check(!str_contains($html, '<b>' . $label . '</b>') && str_contains($html, '>' . $label . '</a>'),
						'Unrelated, broken, double or hidden redirect remains a link: ' . $label);
				}
			}
			$aliasTitle = Title::newFromText($alias);
			$dependency = false;
			foreach ($output->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE) as $entry) {
				if ($entry['link']->getNamespace() === $aliasTitle->getNamespace() &&
					$entry['link']->getDBkey() === $aliasTitle->getDBkey()) {
					$dependency = (int)$entry['pageid'] === $aliasTitle->getArticleID() &&
						(int)$entry['revid'] === $services->getRevisionLookup()->getRevisionByTitle($aliasTitle)->getId();
				}
			}
			check($dependency, 'Highlighted redirect revision recorded as a dependency');
			$full = $api($page, '', 'full', $lang);
			check(str_contains($full, '>First alias label</a>') && str_contains($full, '>' . $alias . '</a>') &&
				!str_contains($full, '<b>First alias label</b>'),
				'Full map retains unchanged links and labels');
		}
	} finally {
		$visibility(0);
	}

	// Do not edit the map or clear its projection cache. A redirect retarget
	// must take effect on the next server response even with warm map lists.
	fsSave($alias, '#REDIRECT [[' . $other . ']]');
	fsFlush();
	foreach ($cases as [$page, $kind, $lang]) {
		$html = $api($page, $current, $kind, $lang);
		$literal = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		// The formerly hidden redirect is public again and still points
		// to the original destination. Only that alias should be bold.
		same(1, substr_count($literal, '<b>' . $current . '</b>'),
			'Restored public redirect displays the current destination title');
		check(str_contains($html, '<b>Current label</b>') &&
			!str_contains($html, '>Hidden alias label</a>') &&
			str_contains($html, '>First alias label</a>') &&
			str_contains($html, '>Second alias label</a>') &&
			str_contains($html, '>' . $alias . '</a>'),
			'Redirect retargeted away from current page becomes an ordinary link');
		$html = $api($page, $other, $kind, $lang);
		check(substr_count($html, '<b>' . $other . '</b>') === 4 &&
			str_contains($html, '<b>Same label as current page</b>') &&
			!str_contains($html, '<b>Current label</b>') &&
			!str_contains($html, '<b>First alias label</b>') && !str_contains($html, '<b>Other alias label</b>'),
			'Retargeted aliases display only the new destination; exact match keeps its label');
	}
	echo "OK: contextual map direct redirect identity, both kinds and languages, visibility and retargeting\n";
}


/** Real native reader benchmark: no forced purge and no semantic dependency. */
function fsNativeArgumentMapBenchmark(): void {
	require_once dirname(__DIR__) . '/maintenance/BenchmarkArgumentMap.php';
	$title = Title::newFromText('WD native map + 100% debate en');
	$before = fsStored($title->getPrefixedText());
	$benchmark = new class extends BenchmarkArgumentMap {
		public array $records = [];
		protected function output($out, $channel = null) {
			$this->records[] = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);
		}
	};
	$benchmark->loadParamsAndArgs('BenchmarkArgumentMap', [
		'ids' => (string)$title->getArticleID(), 'limit' => 1, 'rounds' => 3
	], []);
	$benchmark->execute();
	$summary = array_column($benchmark->records, null, 'type')['summary'];
	same(1, $summary['pages'], 'Native benchmark selected the requested page');
	same(0, $summary['errors'], 'Real native benchmark succeeds');
	same(0, $summary['unstable_pages'], 'Stable native benchmark result');
	same(3, array_sum($summary['read_origins']), 'All requested reads measured');
	same([], $summary['missing_ids'], 'All requested page identities found');
	$retention = $summary['retention_sample'];
	same(1, $retention['candidate_pages'], 'Retention sample counts the first stable candidate only');
	same(1, array_sum($retention['first_read_origins']), 'First origins exclude subsequent warm reads');
	same(1, $retention['parser_ttl_at_most_1h'] + $retention['parser_ttl_1h_to_24h'] +
		$retention['parser_ttl_over_24h'], 'Exactly one parser validity bucket');
	check($retention['serialized_list_bytes_total'] > 0, 'Retention sample measures serialized list size');
	foreach (['first' => 1, 'repeat' => 2] as $phase => $count) {
		same($count, array_sum(array_column($summary['timings'][$phase], 'count')),
			'Native benchmark measures every read in phase ' . $phase);
	}
	foreach (array_keys($summary['read_origins']) as $origin) {
		check(in_array($origin, ['wan', 'parser-cache', 'projection'], true),
			'Native benchmark measures a certified map, not the historical reader');
	}
	same($before, fsStored($title->getPrefixedText()), 'Benchmark leaves semantic data unchanged');
	echo "OK: real native map benchmark\n";
}


/** Real PRIMARY visibility parity and paired dependency lookup timings. */
function fsArgumentMapBatchIdentityCases(): void {
	$services = MediaWikiServices::getInstance();
	$titles = [];
	for ($i = 1; $i <= 40; $i++) {
		$name = 'Template:WD map batch dependency ' . $i;
		fsSave($name, 'Batch dependency ' . $i);
		$titles[] = Title::newFromText($name);
	}
	fsFlush();
	$missing = Title::newFromText('Template:WD map batch missing');
	$invalid = Title::newFromText('Special:Version');
	$first = $titles[0];
	$last = $titles[39];
	$identity = AnonymousCacheSafety::forTitle($first);
	check($identity !== null, 'Existing dependency is public');
	$batch = AnonymousCacheSafety::forTitles([$first, $missing, $last, $first, $invalid]);
	same([
		['status' => 'public', 'identity' => $identity],
		['status' => 'missing'],
		['status' => 'public', 'identity' => AnonymousCacheSafety::forTitle($last)],
		['status' => 'public', 'identity' => $identity],
		['status' => 'not-public']
	], $batch, 'Batch preserves ordering and duplicates and distinguishes invalid from missing');
	same([], AnonymousCacheSafety::forTitles([]), 'No dependency lookup for an empty batch');

	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$visibility = static function(int $flags) use ($db, $identity): void {
		$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => $flags])
			->where(['rev_id' => $identity['revisionId']])->caller(__METHOD__)->execute();
	};
	try {
		foreach ([\MediaWiki\Revision\RevisionRecord::DELETED_USER,
			\MediaWiki\Revision\RevisionRecord::DELETED_TEXT | \MediaWiki\Revision\RevisionRecord::DELETED_RESTRICTED] as $flags) {
			$visibility($flags);
			same(null, AnonymousCacheSafety::forTitle($first), 'Individual lookup rejects hidden revision');
			$batch = AnonymousCacheSafety::forTitles([$missing, $first, $last]);
			same('missing', $batch[0]['status'], 'Missing dependency is still missing');
			same('not-public', $batch[1]['status'], 'Hidden dependency must never be treated as missing');
			same('public', $batch[2]['status'], 'Unrelated public dependency remains readable');
		}
	} finally {
		$visibility(0);
	}
	fsSave($missing->getPrefixedText(), 'Created dependency');
	fsFlush();
	same('public', AnonymousCacheSafety::forTitles([$missing])[0]['status'],
		'Creation changes a missing dependency without a stale name cache');
	fsSave($first->getPrefixedText(), 'Changed dependency');
	fsFlush();
	$changed = AnonymousCacheSafety::forTitles([$first])[0]['identity'];
	check($changed['revisionId'] !== $identity['revisionId'] && $changed['fingerprint'] !== $identity['fingerprint'],
		'Batch identity observes new revision');
	same(AnonymousCacheSafety::forTitle($first), $changed, 'New identity agrees with individual check');

	// Individual identity queries are the unchanged baseline. Pair them
	// with batched lookups on the same database, not independent CI runs.
	foreach ([3, 12, 40] as $size) {
		$subset = array_slice($titles, 0, $size);
		$times = ['individual' => [], 'batch' => []];
		for ($round = 0; $round < 12; $round++) {
			$results = [];
			foreach ($round % 2 ? ['individual', 'batch'] : ['batch', 'individual'] as $mode) {
				$start = hrtime(true);
				$results[$mode] = $mode === 'individual'
					? array_map(static fn(Title $title): array =>
						['status' => 'public', 'identity' => AnonymousCacheSafety::forTitle($title)], $subset)
					: AnonymousCacheSafety::forTitles($subset);
				$times[$mode][] = (hrtime(true) - $start) / 1000000;
			}
			same($results['individual'], $results['batch'], 'Paired public identity lookups agree');
		}
		$stats = static function(array $samples): array {
			sort($samples, SORT_NUMERIC);
			return ['median_ms' => ($samples[5] + $samples[6]) / 2, 'p95_ms' => $samples[11]];
		};
		echo 'ARGUMENTMAP_DEPENDENCY_BATCH ' . json_encode([
			'database' => $services->getMainConfig()->get('DBtype'), 'dependencies' => $size,
			'individual' => $stats($times['individual']), 'batch' => $stats($times['batch']),
			// Structural count, not a claim about all queries issued by permission hooks.
			'individual_identity_selects' => $size, 'batch_identity_selects' => 1
		], JSON_THROW_ON_ERROR) . "\n";
	}
	echo "OK: batched PRIMARY identity parity, missing, masked, duplicates and revision changes\n";
}


/** Verify the actual installed API specializes only the eligible content. */
function fsArgumentMapHtmlApiCases(): void {
	$services = MediaWikiServices::getInstance();
	$target = 'WD HTML map target';
	$other = 'WD HTML map other';
	$page = 'WD HTML map plain';
	$complex = 'WD HTML map with formatting';
	$empty = 'WD HTML map empty';
	fsSave($target, 'Public source');
	fsSave($other, 'Public other');
	fsSave($page, '{{#debate:render|lang=en|pro-arguments=' .
		$target . '⟬Plain label⟬⟭' . $other . '⟬Other label⟬⟭}}');
	fsSave($complex, '{{#debate:render|lang=en|pro-arguments=' .
		$target . "⟬An ''italic'' label⟬⟭}}");
	fsSave($empty, '{{#debate:render|lang=en}}');
	fsFlush();

	$seen = [];
	$forceClassic = false;
	$hooks = $services->getHookContainer();
	$observer = $hooks->scopedRegister('ParserFirstCallInit',
		static function($parser) use (&$seen, &$forceClassic): void {
			$parser->setFunctionHook('argumentmap', static function($parser, $frame, $nodes) use (&$seen, &$forceClassic): array {
				$api = \MediaWiki\Extension\DebatePHP\ArgumentMapHtml::isEnabled($parser);
				if ($api && $forceClassic) {
					\MediaWiki\Extension\DebatePHP\ArgumentMapHtml::disable($parser);
				}
				$result = \MediaWiki\Extension\DebatePHP\ArgumentMap::render($parser, $frame, $nodes);
				$seen[] = [$api, $result['isHTML']];
				return $result;
			}, \MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
		});
	$call = static function(string $page, string $source, string $mode, string $lang = 'en'): string {
		$api = new ApiMain(new FauxRequest(['action' => 'wikidebatesargumentmap', 'page' => $page,
			'source' => $source, 'mode' => $mode, 'lang' => $lang, 'formatversion' => 2], false));
		$api->execute();
		$html = $api->getResult()->getResultData([], ['Strip' => 'all'])['wikidebatesargumentmap']['html'] ?? null;
		check(is_string($html), 'Installed map API returns HTML');
		return $html;
	};
	try {
		foreach ([
			[$page, '', 'full', 'en', true],
			[$page, $target, 'debate', 'en', true],
			[$page, 'WD HTML map missing', 'debate', 'en', true],
			[$empty, '', 'full', 'en', true],
			[$complex, '', 'full', 'en', false],
			[$complex, $target, 'debate', 'en', false],
			[$page, $target, 'argument', 'en', false],
			[$page, $target, 'debate', 'fr', false],
			['WD HTML map nonexistent', '', 'full', 'en', false]
		] as [$subject, $source, $mode, $lang, $expected]) {
			$seen = [];
			$forceClassic = false;
			$html = $call($subject, $source, $mode, $lang);
			same([[true, $expected]], $seen, 'Installed endpoint chose the expected path');
			$seen = [];
			$forceClassic = true;
			$classic = $call($subject, $source, $mode, $lang);
			same([[true, false]], $seen, 'Same API can be measured with classic renderer');
			same(fsArgumentMapDom($classic), fsArgumentMapDom($html), 'Complete DOM preserved for both API paths');
			$forceClassic = false;
		}

		// In an article or generic parse, no parser is marked for the HTML
		// specialization. Retain the original wikitext/link dependencies.
		$seen = [];
		$services->getParserFactory()->create()->parse(
			'{{#argumentmap:render|' . rawurlencode($page) . '||encoding=uri|lang=en}}',
			Title::newFromText('WD HTML map embedded caller'), ParserOptions::newFromAnon());
		same([[false, false]], $seen, 'Embedded map stays on the ordinary parser path');

		// Real local link-colour hooks must affect the fast path as well.
		$colours = $hooks->scopedRegister('GetLinkColours', static function($ids, &$classes, $title): bool {
			foreach ($ids as $key) {
				if ($key === 'WD_HTML_map_other') {
					$classes[$key] = 'wd-map-colour-test';
				}
			}
			return true;
		});
		try {
			$forceClassic = false;
			$coloured = $call($page, $target, 'debate');
			check(str_contains($coloured, 'wd-map-colour-test'), 'Fast path invokes link-colour hook');
			$forceClassic = true;
			same(fsArgumentMapDom($call($page, $target, 'debate')), fsArgumentMapDom($coloured),
				'Link-colour hook gives the same result in both paths');
		} finally {
			ScopedCallback::consume($colours);
		}
	} finally {
		ScopedCallback::consume($observer);
	}
	echo "OK: typed API direct rendering, wiki-markup dispatch, empty/mismatched/missing maps, embedded path and link colours\n";
}
