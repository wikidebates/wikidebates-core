<?php
use MediaWiki\Extension\Wikidebates\StaticTooltipMarkup;

$source = '<div><span class="wk-adddata-link" data-wk-tooltip="Modifier &quot;é&quot; &amp; détail">' .
	'<a href="/wiki/Special:AddData/Example" class="external text" title="Former">&nbsp;</a></span>' .
	'<span id="bouton-renommer"><a href="/wiki/Special:MovePage/Example">Rename</a></span>' .
	'<span id="bouton-modifier-interlangue" data-wk-tooltip="Langues"><span class="wk-adddata-link">' .
	'<a href="/wiki/Language">Edit</a></span></span>' .
	'<span class="wk-help-tooltip"><i>Instructions</i><span class="wk-help-content">A <a href="/wiki/A">link</a></span></span>' .
	'<span class="wk-help-tooltip"><a href="/wiki/B">Existing link</a><span class="wk-help-content">More</span></span>' .
	'<span class="wk-help-tooltip"><span class="wk-help-content">One</span><span class="wk-help-content">Two</span></span>' .
	'<sup id="cite_ref-A_1-0" class="reference"><a href="#cite_note-A-1"><span>[1]</span></a></sup>' .
	'<sup id="cite_ref-A_1-1" class="reference"><a href="#cite_note-A-1">[1]</a></sup>' .
	'<ol class="references"><li id="cite_note-A-1"><span class="mw-cite-backlink">Back</span> ' .
	'<span class="reference-text"><a href="/wiki/Source">Original note</a></span></li></ol>' .
	'<sup class="reference"><a href="#cite_note-missing">[2]</a></sup>' .
	'<span class="hover-map"><a href="/wiki/Map" title="Map">Map</a></span>' .
	'<script type="application/ld+json">{"text":"<span data-wk-tooltip=\"fake\">not markup</span>"}</script></div>';
$enhanced = StaticTooltipMarkup::enhance($source, 'fr');
check($enhanced !== $source, 'Static tooltips are created in server HTML');
$doc = new DOMDocument();
$doc->loadHTML('<?xml encoding="UTF-8">' . $enhanced, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
$xp = new DOMXPath($doc);
same('Modifier "é" & détail', $xp->query('//a[@href="/wiki/Special:AddData/Example"]')->item(0)->getAttribute('title'), 'Exact decoded tooltip');
same('Modifier "é" & détail', $xp->query('//a[@href="/wiki/Special:AddData/Example"]')->item(0)->getAttribute('aria-label'), 'Icon has an accessible name');
same('Renommer la page', $xp->query('//span[@id="bouton-renommer"]/a')->item(0)->getAttribute('title'), 'Rename tooltip uses PHP message');
same('Langues', $xp->query('//a[@href="/wiki/Language"]')->item(0)->getAttribute('title'), 'Interlanguage tooltip is on the link');
same(2, $xp->query('//button[contains(@class,"wk-native-help-trigger")]')->length, 'Only valid help is enhanced');
same(1, $xp->query('//a[@href="/wiki/B"]')->length, 'Existing link is preserved outside the help button');
same(2, $xp->query('//button[contains(@class,"wk-native-cite-trigger")]')->length, 'Each valid reference gets a native trigger');
same(1, $xp->query('//*[@data-wk-popover="reference"]')->length, 'Repeated citations share one original note');
same(1, substr_count($enhanced, 'Original note'), 'No duplicated bibliography');
same(1, $xp->query('//a[@href="#cite_note-missing"]')->length, 'Missing note remains an ordinary link');
same('Map', $xp->query('//a[@href="/wiki/Map"]')->item(0)->getAttribute('title'), 'Dynamic previews are untouched');
check(str_contains($enhanced, '<script type="application/ld+json">{"text":"<span data-wk-tooltip=\"fake\">not markup</span>"}</script>'), 'Raw JSON-LD bytes preserved');
foreach ($xp->query('//button[@popovertarget]') as $button) {
	$target = $button->getAttribute('popovertarget');
	same(1, $xp->query('//*[@id="' . $target . '" and @popover="auto"]')->length, 'Each target resolves once');
}
same($enhanced, StaticTooltipMarkup::enhance($enhanced, 'fr'), 'Native markup enhancement is idempotent');
$nested = '<span class="wk-help-tooltip"><span class="wk-help-content"><span class="wk-help-tooltip"><span class="wk-help-content">Nested</span></span></span></span>';
same($nested, StaticTooltipMarkup::enhance($nested, 'fr'), 'Nested help remains readable without conflicting triggers');
same('<p>Ordinary article</p>', StaticTooltipMarkup::enhance('<p>Ordinary article</p>', 'fr'), 'No-op without markers');
echo "OK: native static HTML titles, help, references, fallback and preserved source bytes\n";

use MediaWiki\Extension\Wikidebates\NativeHeaderControls;

// Use the identical pass already responsible for titles, with capture opted in.
$headerSource = '<div class="mw-parser-output"><h2 class="section-modifiable">Pros' .
	'<span class="wk-adddata-link" data-wk-tooltip="Edit pros"><a href="/wiki/Special:AddData/Pros/T">&nbsp;</a></span></h2>' .
	'<section id="mf-section-1">Keep this body</section>' .
	'<span id="bouton-renommer" class="bouton-modifier" style="display: none;"><a href="/wiki/Special:MovePage/T">Rename</a></span>' .
	'<span id="bouton-modifier-sujet" style="display: none;"><span class="wk-adddata-link" data-wk-tooltip="Edit subject">' .
	'<a href="/wiki/Special:AddData/Debate_topic/T">&nbsp;</a></span></span>' .
	'<span id="bouton-modifier-categories" style="display: none;"><span class="wk-adddata-link" data-wk-tooltip="Edit sections">' .
	'<a href="/wiki/Special:AddData/Debate_sections/T">&nbsp;</a></span></span>' .
	'<span id="bouton-modifier-interlangue" style="display: none;"><a href="/wiki/Special:AddData/Languages/T">Edit</a></span></div>';
$controls = [];
$headerEnhanced = StaticTooltipMarkup::enhance($headerSource, 'en', $controls);
same(StaticTooltipMarkup::enhance($headerSource, 'en'), $headerEnhanced, 'Opt-in snapshot does not change ordinary output bytes');
same(['bouton-renommer','bouton-modifier-sujet','bouton-modifier-categories'], array_keys($controls), 'Unlabelled legacy language source is not captured');
foreach ($controls as $control) {
	same(1, substr_count($headerEnhanced, $control['source']), 'Exact source range after native title enhancement');
}
$recaptured = [];
same($headerEnhanced, StaticTooltipMarkup::enhance($headerEnhanced, 'en', $recaptured), 'Already enhanced cached content stays idempotent');
same($controls, $recaptured, 'Already enhanced source can be relocated without reparsing wikitext');
$baseData = [
	'html-title-heading' => '<h1 id="firstHeading">T</h1>',
	'html-title' => 'T',
	'is-title-blank' => false,
	'html-subtitle' => '<div id="mw-content-subtitle">Topic</div>',
	'html-minerva-tagline' => '<div class="tagline">Topic</div>',
	'html-categories' => '<div id="catlinks"><div id="mw-normal-catlinks"><ul><li>Normal one</li><li>Normal two</li></ul></div>' .
		'<div id="mw-hidden-catlinks"><ul><li>Hidden</li></ul></div></div>',
	'html-body-content' => '<div id="mw-content-text">' . $headerEnhanced . '</div>',
];
foreach (['vector', 'vector-2022', 'minerva'] as $skin) {
	$placed = NativeHeaderControls::place($baseData, $controls, $skin);
	same('T', $placed['html-title'], 'Never change plain or SEO title');
	check(str_contains($placed['html-title-heading'], 'id="bouton-renommer"'), 'Rename directly in H1');
	$subjectKey = $skin === 'minerva' ? 'html-minerva-tagline' : 'html-subtitle';
	check(str_contains($placed[$subjectKey], 'id="bouton-modifier-sujet"'), 'Subject in native skin target');
	check(str_contains($placed['html-categories'], '<li>Normal two<span id="bouton-modifier-categories"'), 'Append to last normal category');
	check(str_contains($placed['html-categories'], '<li>Hidden</li>'), 'Hidden categories untouched');
	foreach ($controls as $id => $control) {
		check(!str_contains($placed['html-body-content'], 'id="' . $id . '"'), 'Moved source removed exactly once');
	}
	check(str_contains($placed['html-body-content'], '<section id="mf-section-1">Keep this body</section>'), 'Section wrapper remains exact');
	check(str_contains($placed['html-body-content'], 'Special:AddData/Pros/T'), 'H2 edit link stays in content');
	check(str_contains($placed['html-body-content'], 'id="bouton-modifier-interlangue"'), 'Unmigrated language editor stays in content');
	same($placed, NativeHeaderControls::place($placed, $controls, $skin), 'Placement is idempotent');
}
$missing = $baseData;
unset($missing['html-categories']);
$placed = NativeHeaderControls::place($missing, $controls, 'minerva');
check(str_contains($placed['html-body-content'], 'id="bouton-modifier-categories"'), 'Missing destination retains legacy source');
$duplicate = $baseData;
$duplicate['html-body-content'] .= $controls['bouton-renommer']['source'];
$placed = NativeHeaderControls::place($duplicate, $controls, 'vector-2022');
same($baseData['html-title-heading'], $placed['html-title-heading'], 'Ambiguous source refuses relocation');
$dupControls = [];
StaticTooltipMarkup::enhance($headerSource . $controls['bouton-renommer']['source'], 'en', $dupControls);
check(!isset($dupControls['bouton-renommer']), 'Duplicate marker IDs refuse capture');
same($baseData, NativeHeaderControls::place($baseData, $controls, 'unsupported'), 'Unknown skin is unchanged');
echo "OK: native header control capture and final template data placement, including old-content fallback\n";


// MobileFrontend's actual legacy H2 shape: keep the label (future
// role=button) and section adjacency while moving only the edit anchor.
$mobileSection = '<div class="mw-parser-output"><h2 class="section-modifiable section-heading" onclick="mfTempOpenSection(1)">' .
	'<span class="indicator"></span><span class="mw-headline" id="Pros">Pros' .
	'<span class="wk-adddata-link bouton-modifier" data-wk-tooltip="Edit pros"><a href="/wiki/Special:AddData/Pros/T">&nbsp;</a></span>' .
	'</span></h2><section id="mf-section-1">Exact section content</section></div>';
$mobileControls = [];
$mobileEnhanced = StaticTooltipMarkup::enhance($mobileSection, 'en', $mobileControls, true);
$mobileDoc = new DOMDocument();
$mobileDoc->loadHTML('<?xml encoding="UTF-8">' . $mobileEnhanced, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
$mobileXp = new DOMXPath($mobileDoc);
same(1, $mobileXp->query('//h2/span[contains(@class,"wk-native-section-editor")]/a')->length,
	'Section editor is a direct sibling of toggle label');
same(0, $mobileXp->query('//*[@id="Pros"]//a')->length, 'No interactive link inside future toggle button');
same('Pros', trim($mobileXp->query('//*[@id="Pros"]')->item(0)->textContent), 'Heading ID and text unchanged');
same('Edit pros', $mobileXp->query('//h2/span[contains(@class,"wk-native-section-editor")]/a')->item(0)->getAttribute('aria-label'),
	'Original link has its accessible title');
same("if (!event.target.closest('a[href]')) { mfTempOpenSection(1); }",
	$mobileXp->query('//h2')->item(0)->getAttribute('onclick'), 'Interim toggler ignores editor links');
check(str_contains($mobileEnhanced, '</h2><section id="mf-section-1">Exact section content</section>'),
	'Section wrapper and adjacency are exact');
same($mobileEnhanced, StaticTooltipMarkup::enhance($mobileEnhanced, 'en', $mobileControls, true),
	'Mobile section placement is idempotent');
check(!str_contains(StaticTooltipMarkup::enhance($mobileSection, 'en'), 'wk-native-section-editor'),
	'Vector and reader fragment markup stay independent');
echo "OK: native Minerva H2 edit link independent of toggle, preserved anchor and section\n";


// Second stage: explicit menu destinations and native, localized form action.
$menuSource = '<span id="bouton-modifier-interlangue" style="display: none;" data-wk-tooltip="Edit languages">' .
	'<a href="/wiki/Special:FormEdit/Debate_interlanguage/T">Edit</a></span>';
$menuControls = [];
$menuHtml = StaticTooltipMarkup::enhance($menuSource, 'en', $menuControls);
same(1, count($menuControls), 'Capture the original native language link');
$vectorMenu = ['html-body-content' => $menuHtml,
	'data-lang-dropdown' => ['wk-native-language-slot' => true]];
$vectorPlaced = NativeHeaderControls::place($vectorMenu, $menuControls, 'vector-2022');
check(str_contains($vectorPlaced['data-lang-dropdown']['html-wk-language-editor'], 'id="modifier-langues-lien"'),
	'Vector uses explicit language menu slot');
check(str_contains($vectorPlaced['data-lang-dropdown']['html-wk-language-editor'], 'title="Edit languages"'),
	'Language menu preserves title');
same('', $vectorPlaced['html-body-content'], 'Remove source only after destination exists');
$minervaMenu = ['html-body-content' => $menuHtml, 'wk-native-menu-stage' => true,
	'data-minerva-page-actions' => ['overflowMenu' => ['listID' => 'p-tb', 'items' => []]]];
$minervaPlaced = NativeHeaderControls::place($minervaMenu, $menuControls, 'minerva', true);
same('wk-interlanguage-edit', $minervaPlaced['data-minerva-page-actions']['overflowMenu']['items'][0]['name'],
	'Minerva uses its native menu components');
same('', $minervaPlaced['html-body-content'], 'Minerva source removed once');
same($minervaMenu, NativeHeaderControls::place($minervaMenu, $menuControls, 'minerva', false),
	'Never add authenticated menu item to anonymous output');
same($menuHtml, NativeHeaderControls::place(['html-body-content' => $menuHtml], $menuControls, 'vector-2022')['html-body-content'],
	'Missing dropdown keeps old source');
same('Débat', NativeHeaderControls::fullEditForm('debate', 'fr'), 'French full debate form');
same('Debate', NativeHeaderControls::fullEditForm('debate', 'en'), 'English full debate form');
same('Argument', NativeHeaderControls::fullEditForm('argument', 'en'), 'English argument form');
same('Argument', NativeHeaderControls::fullEditForm('argument', 'fr'), 'French argument form');
$actionData = ['data-minerva-page-actions' => ['toolbar' => [
	['name' => 'page-actions-edit', 'components' => [[
		'classes' => 'edit-page menu__item--page-actions-edit',
		'array-attributes' => [['key'=>'id','value'=>'ca-edit'], ['key'=>'href','value'=>'/wiki/T?action=edit'],
			['key'=>'data-mw','value'=>'interface']],
	]]],
	['name' => 'page-actions-viewsource', 'components' => [['array-attributes' =>
		[['key'=>'id','value'=>'ca-viewsource'], ['key'=>'href','value'=>'/wiki/T?action=edit']]]]],
], 'overflowMenu' => ['items' => [
	['name'=>'page-actions-overflow-editfull','components'=>[['data-icon'=>['icon'=>'edit'],'array-attributes'=>[['key'=>'href','value'=>'/wiki/T?action=edit&section=all']]]]],
]]]];
$actionPlaced = NativeHeaderControls::placeMinervaEdit($actionData, '/wiki/Special:FormEdit/Debate/T', true);
$actionMenu = $actionPlaced['data-minerva-page-actions'];
$actionAttrs = array_column($actionMenu['toolbar'][0]['components'][0]['array-attributes'], 'value', 'key');
same('wk-ca-form-edit', $actionAttrs['id'], 'Form pencil is independent of MobileFrontend editor interception');
same('/wiki/Special:FormEdit/Debate/T', $actionAttrs['href'], 'Exact full form route');
same($actionData['data-minerva-page-actions']['toolbar'][1], $actionMenu['toolbar'][1], 'View-source action never replaced');
same('wikicode', $actionMenu['overflowMenu']['items'][0]['components'][0]['data-icon']['icon'], 'Wikicode overflow icon');
same($actionData['data-minerva-page-actions']['overflowMenu']['items'][0]['components'][0]['array-attributes'],
	$actionMenu['overflowMenu']['items'][0]['components'][0]['array-attributes'], 'Wikicode destination unchanged');
echo "OK: native language menu slots and independent full-form action, permission and fallback contract\n";


$complete = ['html-title-heading' => '<h1 id="firstHeading">Title</h1>',
	'html-body-content' => '<p>Ordinary article body</p>'];
$ready = NativeHeaderControls::markComplete($complete);
check(str_contains($ready['html-title-heading'], 'data-wk-native-header-ready="1"'), 'Explicit final native completion marker');
same($complete['html-body-content'], $ready['html-body-content'], 'Never alter article content for the marker');
same($ready, NativeHeaderControls::markComplete($ready), 'Completion marker is idempotent');
$incomplete = $complete;
$incomplete['html-body-content'] .= '<span id="bouton-modifier-categories"></span>';
same($incomplete, NativeHeaderControls::markComplete($incomplete), 'Unplaced marker preserves legacy startup');
echo "OK: explicit final native readiness, old cached and partial pages keep JS fallback\n";


// Optional cross-extension integration: the reader must be able to
// enhance pending PageForms help without defining a second #info handler.
$fragmentClass = new ReflectionClass(\MediaWiki\Extension\Wikidebates\Reading\FragmentService::class);
$fragmentHelper = $fragmentClass->getMethod('enhancePageFormsHelp');
$fragmentMarker = '<span class="pf-native-info" data-pf-info-pending="1"><span class="pf-native-info-content">Help</span></span>';
$fragmentHelp = $fragmentHelper->invoke(null, $fragmentMarker);
if (class_exists(\PFNativeInfo::class)) {
	check(str_contains($fragmentHelp, 'data-wk-popover="help"'), 'PageForms native help uses reader popover contract');
	check(str_contains($fragmentHelp, 'popovertarget='), 'PageForms native help is enhanced in fragments');
} else {
	same($fragmentMarker, $fragmentHelp, 'Older/absent PageForms leaves help text readable');
}
same('<p>Ordinary article</p>', $fragmentHelper->invoke(null, '<p>Ordinary article</p>'), 'No-op for ordinary fragments');
