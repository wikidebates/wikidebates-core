<?php

require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\Wikidebates\Reading\FragmentService;
use MediaWiki\Extension\Wikidebates\StaticTooltipMarkup;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;

check(class_exists(\PFNativeInfo::class), 'The pinned PageForms implementation must actually be loaded');
check(!ExtensionRegistry::getInstance()->isLoaded('SemanticMediaWiki'), 'No SMW in cutover test');
$lang = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
$legacy = $lang === 'fr' ? 'infos' : 'info';
$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
$output = $parser->parse('{{#' . $legacy . ':Legacy help|warning}} {{#pfinfo:Read [[Main Page|the guide]]|note}}',
	Title::newFromText('Native PageForms fragment fixture'), ParserOptions::newFromAnon());
$raw = $output->getText();
check(substr_count($raw, 'data-pf-info-pending') === 2, 'Real PageForms parser functions, including legacy alias');
check(!in_array('ext.smw.tooltip', $output->getModules(), true), 'Parser never requests SMW JS');

$reflection = new ReflectionClass(FragmentService::class);
$enhancer = $reflection->getMethod('enhancePageFormsHelp');
$fresh = StaticTooltipMarkup::enhance($enhancer->invoke(null, $raw), $lang);
$cached = $reflection->getMethod('cachedResult');
foreach ([[], ['_static_tooltips' => 1]] as $oldMetadata) {
	$entry = ['body' => $raw, 'metadata' => $oldMetadata + ['revision' => 12]];
	$result = $cached->invoke(null, $entry);
	same($fresh, $result['html'], 'Old fragment with or without static marker receives the same native help');
	same(12, $result['revision'], 'Fragment identity metadata preserved');
	same('fragment-cache', $result['source'], 'Existing cache hit remains a cache hit');
	check(!isset($result['_static_tooltips']), 'Internal metadata not exposed');
	same($raw, $entry['body'], 'Original cached input not rewritten');
}
same($fresh, $enhancer->invoke(null, $fresh), 'Already enhanced fragment remains byte-identical');
$doc = new DOMDocument();
$doc->loadHTML('<?xml encoding="UTF-8">' . $fresh, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
$xp = new DOMXPath($doc);
same(2, $xp->query('//button[contains(@class,"pf-native-info-trigger")]')->length, 'Two real browser-native controls');
same(1, $xp->query('//*[@data-pf-info-popover]//a[contains(.,"the guide")]')->length, 'Original link preserved');
foreach ($xp->query('//button[@popovertarget]') as $button) {
	$id = $button->getAttribute('popovertarget');
	check($button->getAttribute('aria-label') !== '', 'Accessible label is present');
	same(1, $xp->query('//*[@id="' . $id . '" and @data-wk-popover="help" and @popover="auto"]')->length,
		'One native target compatible with the reader ID scoper');
}
echo "OK: $lang actual PageForms #pfinfo and legacy alias, cached and new fragments without SMW\n";
