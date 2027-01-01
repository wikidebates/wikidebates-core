<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\DebatePHP\HtmlBuilder;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\JsonData;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\DebatePHP\NativeTags;
use MediaWiki\Extension\DebatePHP\NativeText;
use MediaWiki\Extension\DebatePHP\Telemetry;
use MediaWiki\Extension\DebatePHP\TextEscaper;

require __DIR__ . '/seo.php';
require __DIR__ . '/debatePortal.php';
require __DIR__ . '/recentDebatePortal.php';
require __DIR__ . '/seoReferences.php';
require __DIR__ . '/bibliography.php';
require __DIR__ . '/bibliographyReconciliation.php';
require __DIR__ . '/bibliographyDailyAudit.php';
require __DIR__ . '/bibliographyCompatibility.php';
require __DIR__ . '/bibliographyStructure.php';
require __DIR__ . '/bibliographyStructurePlan.php';
require __DIR__ . '/bibliographyAuthorEnrichment.php';
require __DIR__ . '/bibliographySuggestions.php';
require __DIR__ . '/metadataProjection.php';
require __DIR__ . '/metadataSearchPresentation.php';
require __DIR__ . '/nativeMinervaMenu.php';
require __DIR__ . '/genericAuthNavigation.php';
require __DIR__ . '/wikipediaPreview.php';
require __DIR__ . '/interwikiExtractUsageAudit.php';
(static function(): void { require __DIR__ . '/php/reviewedCacheCoverage.php'; })();

$metadata = json_decode(file_get_contents(__DIR__ . '/../extension.json'), true, 512, JSON_THROW_ON_ERROR);
// Results of embedded SMW queries are snapshots of the owning page.
foreach ([
	'SMW::SQLStore::AfterDataUpdateComplete',
	'HTMLFileCache::useFileCache',
] as $obsoleteHook) {
	check(!isset($metadata['Hooks'][$obsoleteHook]),
		'No dependent-page semantic invalidation or Vector cache veto: ' . $obsoleteHook);
}
// The new postcommit move hook may only invalidate the old/new subject
// files. It must not restore the retired semantic dependency purge.
same('MediaWiki\\Extension\\Wikidebates\\Reading\\ReadingHooks::onPageMoveComplete',
	$metadata['Hooks']['PageMoveComplete'], 'Only direct file move invalidation is registered');
same(false, $metadata['config']['WikidebatesNativeGraphIndirectFileRetention']['value'],
	'Independent indirect retention approval disabled by default');
same(false, $metadata['config']['WikidebatesNativeGraphFileReplayReview']['value'],
	'Independent file replay approval disabled by default');
same('MediaWiki\\Extension\\Wikidebates\\ArgumentGraph\\GraphRenderCache::onParserAfterParse',
	$metadata['Hooks']['ParserAfterParse'], 'Only native graph provenance owns the parse completion hook');
same(false, $metadata['config']['WikidebatesNativeGraphCacheReuse']['value'],
	'Reviewed graph cache reuse disabled by default');
same(false, $metadata['config']['WikidebatesNativeGraphHtmlCacheReuse']['value'],
	'Reviewed full HTML reuse requires separate explicit approval');
// Only the opt-in graph pilot may reject navigation-dependent output.
// Do not reintroduce the old SMW query-dependency cache veto.
same('MediaWiki\\Extension\\Wikidebates\\ArgumentGraph\\GraphNavigationCache::onRejectParserCacheValue',
	$metadata['Hooks']['RejectParserCacheValue'], 'Only the native graph pilot owns this cache hook');
same([], $metadata['config']['WikidebatesNativeGraphCachePilotTitles']['value'],
	'Pilot cache isolation disabled by default');
same(false, $metadata['config']['WikidebatesNativeGraphCachePilotContract']['value'],
	'No graph cache contract granted by default');
same(false, $metadata['config']['WikidebatesNativeGraphNavigationReview']['value'],
	'No production graph reader approval by default');
check(isset($metadata['Hooks']['IsFileCacheable'], $metadata['Hooks']['TitleSquidURLs'],
	$metadata['Hooks']['ArticleRevisionVisibilitySet']),
	'Anonymous file visibility, ordinary page invalidation and RevDel remain protected');
check(isset($metadata['JobClasses']['wikidebatesSemanticCachePurge']),
	'Historic semantic job type is retained only for no-op acknowledgement');
check(!isset($metadata['config']['WikidebatesPageLocalCacheOnly']),
	'No additional page-local cache configuration parameter exists');

$entries = MessageCatalog::json('resources/i18n-map.json')['entries'];
foreach (['Debate', 'Argument'] as $kind) {
	check(!isset($entries[$kind]['categories']['creation_date_missing']), 'Obsolete category remains absent: ' . $kind);
}
$reference = I18n::bundled(false);
$optimized = I18n::bundled(true);
$messages = 0;
foreach ($entries as $component => $sections) {
	foreach ($sections as $section => $items) {
		$path = $component . '.' . $section;
		foreach (array_keys($items) as $key) {
			foreach (['en', 'fr', 'fr-CA', 'de'] as $language) {
				same($reference->message($path, $language, $key), $optimized->message($path, $language, $key), 'Translation ' . $path . '.' . $key);
				$messages++;
			}
		}
	}
}
same('fr', $reference->language(['lang' => ' FR-ca '], 'en'), 'Explicit language');
same('en', $reference->language([], 'de'), 'English fallback');
same('fr', $reference->language(['language' => 'fr'], 'en'), 'Secondary language parameter');
same('en', $reference->language(['lang' => 'en', 'language' => 'fr'], 'fr'), 'Primary language parameter takes precedence');
// Native wiki field conversions must not adopt PHP's falsey-zero semantics.
foreach ([[null, ''], [false, ''], [true, 'true'], [0, '0'], [0.0, '0'], [1.25, '1.25'],
	['0', '0'], ['', ''], ["\0é\0", "\0é\0"], ["\vA\f", "\vA\f"]] as [$value, $expected]) {
	same($expected, NativeText::field($value), 'Native text field preserves explicit scalar contract');
}
same("\0A\0", trim(" \t\v\0A\0\f\r\n", NativeText::ASCII_WHITESPACE), 'ASCII trim preserves NUL');
same(" A ", trim(" \t A \n", NativeText::ASCII_WHITESPACE), 'ASCII trim preserves NBSP');
same(['é', '0'], JsonData::value([1 => 'é', 2 => '0']), 'One-based arrays encode as JSON lists');
same('A_é', rawurldecode(TextEscaper::uriEncode('A é', 'WIKI')), 'Wiki URL encoding');
check(!str_contains(TextEscaper::nowiki('{{x}} [[y]] https://example.test', ['https://']), '{{'), 'Escape wikitext delimiters');
same('mailto&#58;test@example.test', TextEscaper::nowiki('mailto:test@example.test', ['mailto:']), 'Configured protocols');
$json = json_encode(['outer' => ['inner' => new stdClass], 'text' => '}}} "\\'], JSON_THROW_ON_ERROR);
check(!method_exists(TextEscaper::class, 'spaceStructuralClosures'), 'No obsolete JSON structural whitespace pass');
same('<a title="&quot;&lt;&amp;">text</a>', (string)HtmlBuilder::create('a')->attr('title', '"<&')->wikitext('text'), 'Attribute escaping');

$events = [];
$sink = static function(array $event) use (&$events): void { $events[] = $event; };
$telemetry = new Telemetry(false, false, [], $sink);
$telemetry->problem('render', 'exception', new RuntimeException('private text'));
$telemetry->report();
same([], $events, 'Telemetry is opt-in');
$telemetry = new Telemetry(true, true, ['module' => 'Debate'], $sink);
$started = $telemetry->start();
$telemetry->finish('render', $started);
$telemetry->problem('render', 'exception', new RuntimeException('private text'));
$telemetry->report();
same('diagnostic', $events[0]['event'], 'Diagnostic event');
same('profile', $events[1]['event'], 'Profile event');
check(!str_contains(json_encode($events), 'private text'), 'Diagnostics never log expanded text or exception messages');
$telemetry = new Telemetry(false, true, [], static function(): void { throw new RuntimeException('sink failure'); });
$telemetry->problem('render', 'test');

check(NativeTags::isSafeLinkTarget('/wiki/Topic?x=1&y=2'), 'Safe local link');
check(NativeTags::isSafeLinkTarget('https://example.test/wiki/Topic'), 'Safe HTTPS link');
check(NativeTags::isSafeLinkTarget('javascript:void(0)', true), 'Legacy internal navigation no-op retained');
check(!NativeTags::isSafeLinkTarget('javascript:void(0)'), 'No script URL in data-href');
check(!NativeTags::isSafeLinkTarget('javascript:alert(1)'), 'Executable protocol rejected');
check(!NativeTags::isSafeLinkTarget('java&#x73;cript:alert(1)'), 'Encoded script protocol rejected');
check(!NativeTags::isSafeLinkTarget('java&#x09;script:alert(1)'), 'Control character rejected');
check(!NativeTags::isSafeLinkTarget('data:text/html,unsafe'), 'Data URLs rejected');
foreach (['en', 'fr'] as $language) {
	$messagesFile = json_decode(file_get_contents(__DIR__ . '/../i18n/' . $language . '.json'), true, 512, JSON_THROW_ON_ERROR);
	check(!isset($messagesFile['htmltags-notagname']) && !isset($messagesFile['htmltags-unsupportedtag']), 'Obsolete HTML Tags messages removed');
}

echo "OK: $messages translation comparisons, catalogue, scalar compatibility, escaping and telemetry\n";
(static function(): void { require __DIR__ . '/i18n.php'; })();

require __DIR__ . '/luaUsageAudit.php';
foreach (['argument_adapter.php', 'i18n_bundle.php', 'telemetry.php', 'cache_fifo.php', 'native_collections.php', 'native_paths.php', 'native_reads.php', 'native_semantic_api.php', 'measured_candidates.php', 'render_reuse.php', 'db_error_propagation.php', 'database_boundaries.php', 'decoded_references.php'] as $test) {
	$command = [PHP_BINARY];
	if (php_ini_loaded_file()) { array_push($command, '-c', php_ini_loaded_file()); }
	$command[] = __DIR__ . '/../debatephp/tests/' . $test;
	$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
	check(is_resource($process) && proc_close($process) === 0, 'Upstream test: ' . $test);
}

// Keep MediaWiki doubles isolated from the renderer test process.
foreach ( [ 'autoParentLinkSyntax.php', 'semanticCandidates.php', 'nativeSearchCompletion.php', 'nativeSearchConfiguration.php', 'nativeSearchTypeFilter.php', 'readingFragments/unit.php', 'readingFragments/preparationQueue.php', 'readingFragments/coordinatedPreparation.php', 'readingFragments/invalidation.php', 'readingFragments/protectionRevision.php', 'readingFragments/redirectBoundary.php', 'readingFragments/lazyCapture.php', 'readingFragments/concurrency.php', 'readingFragments/semanticPurgesRetired.php', 'readingFragments/semanticQuerySnapshot.php', 'search-portal-contract.php', 'assessmentPilotCompatibility.php' ] as $test ) {
	$command = [ PHP_BINARY ];
	if ( php_ini_loaded_file() ) { array_push( $command, '-c', php_ini_loaded_file() ); }
	$command[] = __DIR__ . '/' . $test;
	$process = proc_open( $command, [ STDIN, STDOUT, STDERR ], $pipes );
	check( is_resource( $process ) && proc_close( $process ) === 0, 'Reliability regression: ' . $test );
}
