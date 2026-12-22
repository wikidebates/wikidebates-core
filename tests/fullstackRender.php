<?php

/** Exercise the complete renderer corpus; old SMW comparisons are archival only. */
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\MediaWikiContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Title\Title;

require __DIR__ . '/nativeOptimizationSupport.php';
require_once __DIR__ . '/argumentMapStorageStudy.php';
require_once __DIR__ . '/argumentMapPreprocessStudy.php';
$resources = dirname(__DIR__) . '/debatephp/resources/';
$renderModes = ['optimized'];
// Public snapshots already retained in the repository; no live wiki is contacted.
foreach (['wiki-snapshot.xml', 'helpers.xml'] as $file) {
	$xml = simplexml_load_file(dirname(__DIR__) . '/debatephp/tests/fixtures/' . $file);
	foreach ($xml->page as $page) {
		if ((int)$page->ns !== NS_TEMPLATE) { continue; }
		$name = preg_replace('/^[^:]+:/', '', (string)$page->title);
		$source = (string)$page->revision->text;
		fsSave(Title::makeTitle(NS_TEMPLATE, $name)->getPrefixedText(), fsSource($source));
	}
}
foreach (['Débat' => 'Template-Debat.php.wikitext', 'Argument' => 'Template-Argument.php.wikitext'] as $name => $file) {
	fsSave(Title::makeTitle(NS_TEMPLATE, $name)->getPrefixedText(), file_get_contents($resources . $file));
}
fsFlush();

if ( !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
	// Real semantic parent graph, both languages, including a second level and a cycle.
	$i18n = I18n::bundled();
	foreach (['en', 'fr'] as $lang) {
		// Set actual map fields explicitly in both laboratories, before any render.
		foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $key) {
			fsSave('Property:' . $i18n->message('ArgumentMap.props', $lang, $key), '[[Has type::Text]]');
		}
		foreach (['arg_pro', 'arg_con', 'justif', 'obj', 'parent_debate'] as $key) {
			fsSave('Property:' . $i18n->message('Argument.props', $lang, $key), '[[Has type::Page]]');
		}
		foreach (['breadcrumb', 'argument_map'] as $key) {
			fsSave('Property:' . $i18n->message('Argument.props', $lang, $key), '[[Has type::Text]]');
		}
		$prop = static fn($key) => $i18n->message('Argument.props', $lang, $key);
		fsSave('WD FS parent debate ' . $lang, '{{#set:' . $prop('arg_pro') . '=WD FS related argument|'
			. $prop('arg_con') . '=WD FS related argument|' . $prop('breadcrumb') . '=WD FS parent debate ' . $lang . '}}');
		fsSave('WD FS parent argument ' . $lang, '{{#set:' . $prop('justif') . '=WD FS related argument|'
			. $prop('obj') . '=WD FS child argument|' . $prop('parent_debate') . '=WD FS parent debate ' . $lang
			. '|' . $prop('breadcrumb') . '=WD FS parent debate ' . $lang . '⟭WD FS parent argument ' . $lang . '}}');
		fsSave('WD FS child argument', '{{#set:' . $prop('obj') . '=WD FS related argument}}');
	}
	fsFlush();
}

function fsRender(string $title, string $source, string $mode, bool $profile = false, ?callable $parseObserver = null, ?int $seoRevision = null): array {
	if (str_starts_with($mode, 'before-')) { $GLOBALS['wgDebatePHPMode'] = 'optimized'; }
	$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
	$events = [];
	nativeOptimizationHooks($parser, $mode, $profile, $events);
	$options = ParserOptions::newFromAnon();
	$options->setTimestamp('20261018000000');
	$normal = $options->getTemplateCallback();
	$options->setTemplateCallback(static function($title, $parser) use ($normal) {
		$value = $normal($title, $parser);
		if (is_string($value['text']) && $title->getNamespace() === NS_TEMPLATE) {
			$value['text'] = fsSource($value['text']);
		}
		return $value;
	});
	$gcBefore = $parseObserver ? gc_status() : null;
	$start = hrtime(true);
	$out = $parser->parse(fsSource($source), Title::newFromText($title), $options, true, true, $seoRevision);
	$ms = (hrtime(true) - $start) / 1e6;
	if ($parseObserver) { $parseObserver($gcBefore, gc_status()); }
	check(!str_contains($out->getText(), 'scribunto-error'), 'Native renderer succeeds: ' . $title . '/' . $mode
		. (str_contains($out->getText(), 'scribunto-error') ? ' ' . substr(strip_tags($out->getText()), 0, 1200) : ''));
	check(str_contains($out->getText(), 'application/ld+json'), 'Real renderer emits JSON-LD: ' . $title . '/' . $mode);
	// Observe the projection of the real article parse, not a second source parse.
	// Keep test metadata outside the frozen before/after artifact.
	if ($mode === 'optimized') {
		$GLOBALS['wdMapProjectionObservation'] =
			\MediaWiki\Extension\DebatePHP\ArgumentMapProjection::fromOutput($out);
		$projection = $GLOBALS['wdMapProjectionObservation'];
		$nativeTopic = $out->getPageProperty(MediaWikiContext::DEBATE_TOPIC_PROPERTY);
		if ($projection['status'] === 'candidate' && $parser->getTitle()->getNamespace() === NS_MAIN) {
			if ($projection['data']['kind'] === 'debate') {
				check(is_string($nativeTopic), 'Native debate topic projection exists: ' . $title);
			} else {
				same(null, $nativeTopic, 'Argument has no native debate topic: ' . $title);
			}
		}
	}
	$semanticFields = [];
	if ( !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
		$data = $out->getExtensionData( \SMW\ParserData::DATA_ID );
		check( $data instanceof \SMW\SemanticData, 'Genuine SMW parser data: ' . $title . '/' . $mode );
		$semanticFields['semantic_snapshot'] = fsSnapshot( $data );
	} else {
		foreach ( array_merge( $out->getModules(), $out->getModuleStyles() ) as $module ) {
			check( !preg_match( '/^ext\.(?:smw|srf)(?:\.|$)/i', $module ), 'No retired module: ' . $module );
		}
	}
	$context = new MediaWikiContext($parser, $parser->getPreprocessor()->newFrame(), []);
	$templates = [];
	foreach ($out->getLinkList(ParserOutputLinkTypes::TEMPLATE) as $entry) {
		$templates[$entry['link']->getNamespace()][$entry['link']->getDBkey()] = [$entry['pageid'], $entry['revid']];
	}
	check(!isset($templates[828]), 'No dependency on historical modules: ' . $title);
	$variables = [];
	foreach (['MAX', 'AUTHORS', 'ARTICLES', 'WORKS', 'PUBLISHERS', 'PLACES'] as $key) {
		$variables[$key] = $context->variableGet('WD_QUOTES_' . $key);
	}
	return [
		'milliseconds' => $ms, 'html' => $out->getText(), 'categories' => $out->getCategoryMap(),
		'properties' => $out->getPageProperties(), 'templates' => $templates,
		'links' => array_map(static fn($entry) => [$entry['link']->getNamespace(), $entry['link']->getDBkey(), $entry['pageid']], $out->getLinkList(ParserOutputLinkTypes::LOCAL)),
		'externalLinks' => $out->getExternalLinks(), 'languageLinks' => $out->getLanguageLinks(),
		'modules' => $out->getModules(), 'flags' => $out->getAllFlags(), 'expiry' => $out->getCacheExpiry(),
		...$semanticFields, 'variables' => $variables, 'profiles' => $events,
		...($seoRevision !== null ? [
			'native_seo' => $out->getExtensionData(\MediaWiki\Extension\Wikidebates\Seo\Metadata::DATA_KEY)
		] : [])
	];
}

function fsSource(string $source): string {
	return str_replace(['{{#invoke:Debate|render', '{{#invoke:Argument|render'], ['{{#debate:render', '{{#argument:render'], $source);
}

$cases = json_decode(file_get_contents(dirname(__DIR__) . '/debatephp/tests/fixtures/debate-v070.json'), true, 512, JSON_THROW_ON_ERROR);
$cases = array_merge($cases, require __DIR__ . '/nativeOptimizationCases.php');
foreach ((static fn() => require __DIR__ . '/renderCases.php')() as $name => $text) {
	$cases[] = ['title' => 'WD FS ' . $name, 'text' => $text];
}
$report['skipped_argument_cases'] = [];
foreach (json_decode(file_get_contents(dirname(__DIR__) . '/debatephp/tests/fixtures/argument-cases.json'), true, 512, JSON_THROW_ON_ERROR) as $case) {
	if (!Title::newFromText($case['title']) || ($case['smw'] ?? true) === false || ($case['vars'] ?? true) === false) {
		$report['skipped_argument_cases'][] = ['name' => $case['name'], 'reason' => !Title::newFromText($case['title'])
			? 'Invalid MediaWiki title; covered by the standalone boundary tests'
			: 'Extension absence is covered by tests/mediawiki.php; this run requires the real extensions'];
		continue;
	}
	// The old synthetic ID may now resolve to an unrelated real lab page.
	// Keep the historical missing-parent scenario independent of ID allocation.
	if (isset($case['init_rows'])) {
		$case['args']['initialization'] = preg_replace('/123$/D', '2147483647', $case['args']['initialization']);
	}
	$text = '{{#argument:render';
	foreach ($case['args'] as $key => $value) { $text .= '|' . $key . '=' . str_replace('|', '{{!}}', $value); }
	$cases[] = ['title' => $case['title'], 'name' => 'argument ' . $case['name'], 'text' => $text . '}}<references/>'];
}
foreach (['en', 'fr'] as $lang) {
	$cases[] = ['title' => 'WD FS related argument', 'name' => 'semantic parent graph ' . $lang,
		'text' => '{{#argument:render|lang=' . $lang . '|summary=Related argument|justifications=WD FS child argument⟬Child⟬⟭|creation-date=2026-01-01}}'];
}
$quote = '{{#argument:render|lang=en|quotes=Quote⟬⟬⟬Author⟬⟬⟬Article⟬⟬⟬Book⟬⟬⟬1⟬⟬⟬2⟬⟬⟬Chapter⟬⟬⟬3⟬⟬⟬Publisher⟬⟬⟬Paris⟬⟬⟬2026⟬⟬⟬https://example.test⟬⟬⟬quote_translated⟭⟭⟭|creation-date=2026-01-01}}';
$cases[] = ['title' => 'WD FS repeated quotes', 'text' => $quote . $quote];
$results = [];
$nativeMapProjectionStudy = [];
$nativeMapProjections = [];
foreach ($cases as $case) {
	$seoSameDay = ($case['name'] ?? '') === 'argument init-today';
	if ($seoSameDay) {
		// The original fixture shares a title with many older arguments.
		// Give only this case its own genuinely same-day stored page.
		$case['title'] = 'WD FS same-day initialization';
	}
	$title = Title::newFromText($case['title']);
	if (!$title) { throw new RuntimeException('Invalid render fixture: ' . $case['title']); }
	if (!$title->exists()) {
		// A stable, genuine historical revision anchors the legacy and native
		// orphan grace-period comparison; the ordinary suite is unchanged.
		\MWTimestamp::setFakeTime($seoSameDay ? '20261018000000' : '20251018000000');
		try { fsSave($case['title'], 'Stable page identity for the isolated render comparison'); fsFlush(); }
		finally { \MWTimestamp::setFakeTime(false); }
	}
	$row = ['title' => $case['title'], 'name' => $case['name'] ?? $case['title'], 'full_stack' => true,
		'subject_id' => (int)$title->getArticleID(), 'source_sha256' => hash('sha256', $case['text']), 'variants' => []];
	$modes = getenv('WD_OPTIMIZATION_BASELINE') ? [...$renderModes, 'before-optimized'] : $renderModes;
	$record = $services->getWikiPageFactory()->newFromTitle($title)->getRevisionRecord();
	check($record && $record->getId(), 'Stored fixture revision: ' . $row['name']);
	$seoRevision = $record->getId();
	$row['seo_fixture'] = [
		'preview' => false,
		'modified' => wfTimestamp(TS_ISO_8601, $record->getTimestamp())
	];
	foreach ($modes as $mode) {
		$row['variants'][$mode] = fsRender($case['title'], $case['text'], $mode, false, null, $seoRevision);
		if ($mode === 'optimized') {
			// Four frozen fixtures refer to a non-existent dedicated debate.
			// Require the intentional new dependency before projecting only
			// that exact addition back to the historical comparison contract.
			$missingMapTarget = match ($row['name']) {
				'WD FS complete argument en', 'WD FS complete argument fr' => 'Main_debate',
				'argument dedicated', 'argument dedicated-map' => 'Débat_dédié',
				default => null
			};
			if ($missingMapTarget !== null) {
				$templates = &$row['variants'][$mode]['templates'];
				same([0, 0], $templates[NS_MAIN][$missingMapTarget] ?? null,
					'Intentional missing-map transclusion dependency: ' . $row['name']);
				unset($templates[NS_MAIN][$missingMapTarget]);
				if ($templates[NS_MAIN] === []) {
					unset($templates[NS_MAIN]);
				}
				unset($templates);
				$report['missing_map_dependency_migrations'][] = $row['name'];
			}
			$projection = $GLOBALS['wdMapProjectionObservation'];
			$nativeMapProjections[$row['name']] = $projection;
			$status = $projection['status'];
			$nativeMapProjectionStudy[$status] = ($nativeMapProjectionStudy[$status] ?? 0) + 1;
			if ( !defined( 'WD_TEST_NATIVE_ONLY' ) ) {
				fsAssertNoRetiredMapFields($row['variants'][$mode]['semantic_snapshot'], $row['name']);
				fsAssertNoRetiredNumberFields($row['variants'][$mode]['semantic_snapshot'], $row['name']);
				fsAssertNoRetiredTitleFields($row['variants'][$mode]['semantic_snapshot'], $row['name']);
				fsAssertNoRetiredSideAuthors($row['variants'][$mode]['semantic_snapshot'], $row['name']);
				fsAssertNoRetiredSections( $row['variants'][$mode]['semantic_snapshot'], $row['name'] );
				fsAssertNoRetiredTopics( $row['variants'][$mode]['semantic_snapshot'], $row['name'] );
				fsAssertNoRetiredMetadata( $row['variants'][$mode]['semantic_snapshot'], $row['name'] );
			}
		}
	}
	if (getenv('WD_OPTIMIZATION_BASELINE')) {
		$before = $row['variants']['before-optimized']; $after = $row['variants']['optimized'];
		unset($before['milliseconds'], $after['milliseconds']);
		$before['semantic_snapshot']['properties'] = array_diff_key($before['semantic_snapshot']['properties'], fsRetiredMapKeys(), fsRetiredNumberKeys(), fsRetiredSideAuthorKeys(), fsRetiredSectionKeys(), fsRetiredTopicKeys(), fsRetiredTitleKeys(), fsRetiredMetadataKeys());
		same($before, $after, 'Exact native before/after HTML, JSON-LD, semantics, variables and dependencies: ' . $row['name']);
	}
	if ( !defined( 'WD_TEST_NATIVE_ONLY' ) && str_contains($row['name'], 'semantic parent graph')) {
		$props = $row['variants']['optimized']['semantic_snapshot']['properties'];
		check(isset($props['Breadcrumb']) || isset($props["Fil_d'Ariane"]), 'Parent graph produces real breadcrumb properties');
	}
	$results[] = $row;
	echo 'Rendered real variants: ' . $row['name'] . "\n";
}

same(4, count($report['missing_map_dependency_migrations'] ?? []), 'All four known intentional missing-map dependency additions verified');
$report['argument_map_native_projection'] = $nativeMapProjectionStudy;
check(($nativeMapProjectionStudy['candidate'] ?? 0) >= 119, 'Real native projection covers the previously certified corpus');
echo 'ARGUMENT_MAP_NATIVE_PROJECTION ' . json_encode($nativeMapProjectionStudy, JSON_THROW_ON_ERROR) . "\n";

// Save actual rendered Debate/Argument pages, then compare their SQLStore data.
$persisted = 0;
foreach ($cases as $index => $case) {
	$name = $case['name'] ?? $case['title'];
	if (!str_contains($name, 'complete debate') && !str_contains($name, 'complete argument') && !str_contains($name, 'semantic parent graph') && !str_contains($name, 'rich native') && !str_contains($name, 'measured lists')) { continue; }
	$modes = getenv('WD_OPTIMIZATION_BASELINE') ? [...$renderModes, 'before-optimized'] : $renderModes;
	foreach ($modes as $mode) {
		fsSave($case['title'], 'Reset semantic state ' . $mode);
		fsFlush();
		if (str_starts_with($mode, 'before-')) { $GLOBALS['wgDebatePHPMode'] = 'optimized'; }
		$source = fsSource($case['text']);
		$isBefore = str_starts_with($mode, 'before-');
		if ($isBefore) {
			$GLOBALS['wdTestPersistBaseline'] = true;
			$installBefore($services->getParser());
		}
		try { fsSave($case['title'], $source); fsFlush(); }
		finally {
			if ($isBefore) {
				$GLOBALS['wdTestPersistBaseline'] = false;
				\MediaWiki\Extension\DebatePHP\Hooks::onParserFirstCallInit($services->getParser());
			}
		}
		if ( defined( 'WD_TEST_NATIVE_ONLY' ) ) {
			$title = Title::newFromText( $case['title'] );
			$storedRevision = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, \Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
			check( $storedRevision !== null, 'Stored native revision: ' . $name );
			same( $source, $storedRevision->getContent( \MediaWiki\Revision\SlotRecord::MAIN )->getText(), 'Exact persisted native source: ' . $name );
		} else {
			$stored = fsStored($case['title']);
			if (!$isBefore) {
				fsAssertNoRetiredMapFields($stored, $name . '/persisted');
				fsAssertNoRetiredNumberFields($stored, $name . '/persisted');
				fsAssertNoRetiredTitleFields($stored, $name . '/persisted');
				fsAssertNoRetiredSideAuthors($stored, $name . '/persisted');
				fsAssertNoRetiredSections( $stored, $name . '/persisted' );
				fsAssertNoRetiredTopics( $stored, $name . '/persisted' );
				fsAssertNoRetiredMetadata( $stored, $name . '/persisted' );
			}
			same($results[$index]['variants'][$mode]['semantic_snapshot'], $stored, 'Rendered properties persist unchanged: ' . $name . '/' . $mode);
			$results[$index]['variants'][$mode]['stored_semantics'] = $stored;
		}
		$persisted++;
	}
}
$literal = ArgumentMapStorageStudy::fromSource('{{Débat|arguments-pour={{Argument pour|page=Page A|titre-affiché=Titre A}}{{Argument pour|page=Page B|titre-affiché=0}}|arguments-contre=}}', 'fr');
same('candidate', $literal['status'], 'Literal nested models are recognized without evaluation');
same('Page A⟬Titre A -;- Page B⟬0', $literal['left'], 'Displayed titles and list order survive source reading');
same('', $literal['right'], 'Empty list preserved');
same('dynamic-or-unrecognized-list', ArgumentMapStorageStudy::fromSource(
	'{{Débat|arguments-pour={{Unknown template|page=X}}}}', 'fr')['status'],
	'Unknown list expansion is not silently interpreted as an empty map');
same('multiple-or-unparsed-root', ArgumentMapStorageStudy::fromSource(
	'{{Argument}}{{Argument}}', 'fr')['status'], 'Multiple parent renderers are not silently merged');
same(['lists-fr', 'lists-en'], ArgumentMapStorageStudy::sourceSignals(
	'?Liste_des_arguments_pour|?Liste des justifications|?Pro list|?Objection_list'),
	'Inventory includes all list property families');
same(['legacy-template-fr'], ArgumentMapStorageStudy::sourceSignals('{{subst:Modèle:Débat_répertorié|X}}'),
	'Inventory detects obsolete template invocations without a property name');
same(['map-property-en', 'legacy-template-en', 'legacy-hover-markup'], ArgumentMapStorageStudy::sourceSignals(
	'{{Template:Argument<!-- split --> map hover|X}} <span class="hover-link">X</span>'),
	'Inventory detects obsolete hover templates and markup even with split spellings');
// Compare the native projection with the separately intercepted preprocessor on the corpus.
$projectionChecks = 0;
foreach ($results as $index => $row) {
	$projection = $nativeMapProjections[$row['name']];
	if ($projection['status'] !== 'candidate') {
		continue;
	}
	$title = Title::newFromText($row['title']);
	$revision = $services->getRevisionLookup()->getRevisionByTitle($title);
	check($revision && $revision->getId(), 'Preprocessor comparison has a revision');
	$candidate = fsArgumentMapPreprocess($cases[$index]['text'], $title, $revision->getId());
	same('candidate', $candidate['status'], 'Previously certified native source remains portable: ' . $row['name']);
	same($projection['data'], $candidate['structured'], 'Full renderer and intercepted native lists agree: ' . $row['name']);
	$projectionChecks++;
}
check($projectionChecks >= 119, 'Native list parity exercised on the certified corpus');
$report['argument_map_retirement'] = ['parsed_cases' => count($results), 'persisted_cases' => $persisted,
	'projection_comparisons' => $projectionChecks];
echo 'ARGUMENT_MAP_RETIREMENT ' . json_encode($report['argument_map_retirement'], JSON_THROW_ON_ERROR) . "\n";
// Compare compact and existing native page caches using the same isolated DB backend.
require_once __DIR__ . '/argumentMapCacheStudy.php';
$report['argument_map_cache_study'] = fsArgumentMapCacheStudy();
echo 'ARGUMENT_MAP_CACHE_STUDY ' . json_encode($report['argument_map_cache_study'],
	JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
$report['persisted_render_variants'] = $persisted;
$report['render_cases'] = count($results);
$report['native_before_after_comparisons'] = getenv('WD_OPTIMIZATION_BASELINE') ? count($results) : 0;
if (getenv('WD_FULLSTACK_RENDER_OUTPUT')) {
	// Stream complete rows before the benchmarks: avoid duplicating the whole corpus.
	$artifact = fopen(getenv('WD_FULLSTACK_RENDER_OUTPUT'), 'wb');
	check(is_resource($artifact), 'Render comparison artifact opens');
	try {
		check(fwrite($artifact, '[') === 1, 'Render artifact starts');
		foreach ($results as $index => $row) {
			$json = ($index ? ',' : '') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			check(fwrite($artifact, $json) === strlen($json), 'Complete render row written');
		}
		check(fwrite($artifact, ']') === 1, 'Render artifact completes');
	} finally { fclose($artifact); }
}
unset($results, $row, $json, $before, $after);

// A genuine template edit changes its revision dependency and subsequent rendering.
fsSave('Template:WD FS cache', 'WD FS cache BEFORE');
fsFlush();
$cacheSource = '{{#debate:render|lang=en|topic={{WD FS cache}}|introduction=Intro⟬⟬⟬{{WD FS cache}}⟬⟬⟬⟭⟭⟭|creation-date=2026-01-01}}';
$cacheBefore = [];
foreach ($renderModes as $mode) { $cacheBefore[$mode] = fsRender('WD FS cache probe', $cacheSource, $mode); }
fsSave('Template:WD FS cache', 'WD FS cache AFTER');
fsFlush();
foreach ($renderModes as $mode) {
	$after = fsRender('WD FS cache probe', $cacheSource, $mode);
	$before = $cacheBefore[$mode];
	check(str_contains($before['html'], 'WD FS cache BEFORE') && str_contains($after['html'], 'WD FS cache AFTER'), 'Template update is rendered: ' . $mode);
	check($before['templates'][NS_TEMPLATE]['WD_FS_cache'] !== $after['templates'][NS_TEMPLATE]['WD_FS_cache'], 'Template revision dependency updated: ' . $mode);
	$report['template_edit'][$mode] = ['before' => $before['templates'][NS_TEMPLATE]['WD_FS_cache'], 'after' => $after['templates'][NS_TEMPLATE]['WD_FS_cache']];
}

// Warm parse-only measurements: real SMW stack, randomized order, same content.
$timings = [];
foreach (['debate' => $cases[1], 'argument' => ['title' => 'WD FS related argument', 'text' => $quote]] as $kind => $case) {
	foreach ($renderModes as $mode) { fsRender($case['title'], $case['text'], $mode); }
	for ($repeat = 0; $repeat < 9; $repeat++) {
		$modes = $renderModes;
		shuffle($modes);
		foreach ($modes as $mode) { $timings[$kind][$mode][] = fsRender($case['title'], $case['text'], $mode)['milliseconds']; }
	}
}
$report['parse_timings_ms'] = $timings;
if (getenv('WD_OPTIMIZATION_BASELINE')) { require __DIR__ . '/nativeOptimizationBenchmarks.php'; }
fsFlush();
$report['queues_empty'] = !MediaWikiServices::getInstance()->getJobQueueGroup()->queuesHaveJobs();
check($report['queues_empty'], 'All isolated job queues are empty at completion');
