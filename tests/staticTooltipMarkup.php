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
