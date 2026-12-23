<?php

/**
 * Measure only the output-time native static tooltip enhancement, using an
 * isolated MediaWiki 1.43 test wiki. No production HTTP, SQL or cache access.
 */
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\Wikidebates\StaticTooltipMarkup;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;

$fixtures = require __DIR__ . '/renderCases.php';
$cases = [];
$services = MediaWikiServices::getInstance();
foreach (['fr', 'en'] as $lang) {
	foreach (['debate', 'argument'] as $kind) {
		$name = 'complete ' . $kind . ' ' . $lang;
		$parser = $services->getParserFactory()->create();
		$output = $parser->parse($fixtures[$name], Title::newFromText('Tooltip benchmark'),
			ParserOptions::newFromAnon());
		$html = $output->getText();
		check(str_contains($html, 'data-wk-tooltip'), 'Expected native edit controls: ' . $name);
		$cases[$name] = [$html, $lang, true, 'real MediaWiki parser fixture'];
	}
}

// Scale ordinary markup independently of the number of tooltip candidates.
// Unique references and controls avoid measuring ambiguous duplicate IDs.
foreach ([10, 100, 1000] as $rows) {
	$plain = '<div class="mw-parser-output">';
	for ($i = 1; $i <= $rows; $i++) {
		$plain .= '<p><a href="/wiki/Example_' . $i . '">Argument ' . $i .
			'</a> A paragraph of ordinary debate content.</p>';
	}
	$cases['plain-' . $rows] = [$plain . '</div>', 'en', false, 'synthetic control'];
	$mixed = $plain;
	for ($i = 1; $i <= 8; $i++) {
		$mixed .= '<span class="wk-adddata-link bouton-modifier" data-wk-tooltip="Edit section">' .
			'<a href="/wiki/Special:AddData/Example/Topic_' . $i . '">&nbsp;</a></span>' .
			'<span class="wk-help-tooltip">Help<span class="wk-help-content">' .
			'<a href="/wiki/Help">Original help</a></span></span>' .
			'<sup id="cite_ref-A_' . $i . '" class="reference"><a href="#cite_note-A-' .
			$i . '">[' . $i . ']</a></sup>';
	}
	$mixed .= '<ol class="references">';
	for ($i = 1; $i <= 8; $i++) {
		$mixed .= '<li id="cite_note-A-' . $i . '"><span class="reference-text">' .
			'<a href="/wiki/Source_' . $i . '">Original source</a></span></li>';
	}
	$mixed .= '</ol></div>';
	$cases['mixed-' . $rows] = [$mixed, 'en', true, 'synthetic scaling'];
}

function tooltipPercentile(array $samples, float $p): float {
	sort($samples, SORT_NUMERIC);
	return $samples[max(0, (int)ceil(count($samples) * $p) - 1)];
}

// Exercise the exact output modes, with deterministic native header and mobile fixtures.
$header = '<span id="bouton-renommer" style="display: none;"><a href="/wiki/Special:MovePage/Example">Rename</a></span>';
$section = '<h2 class="section-heading section-modifiable"><span class="mw-headline" id="Topic">Topic' .
	'<span class="wk-adddata-link bouton-modifier" data-wk-tooltip="Edit section">' .
	'<a href="/wiki/Special:AddData/Example/Topic">&nbsp;</a></span></span></h2>' .
	'<section id="mf-section-1"><p>Content</p></section>';
foreach (['fr', 'en'] as $lang) {
	foreach (['vector', 'minerva'] as $mode) {
		$cases['native-' . $mode . '-' . $lang] = [
			'<div class="mw-parser-output">' . $header . $section . '</div>',
			$lang, true, 'synthetic native output controls', $mode
		];
	}
}

$results = [];
$repeats = 25;
$warmups = 3;
foreach ($cases as $name => $case) {
	[$html, $lang, $expectChange, $source] = $case;
	$mode = $case[4] ?? 'tooltip-only';
	$expectedControls = $mode === 'tooltip-only' ? null : [];
	$expected = StaticTooltipMarkup::enhance($html, $lang, $expectedControls, $mode === 'minerva');
	if ($mode !== 'tooltip-only') {
		check(isset($expectedControls['bouton-renommer']), 'Native header capture: ' . $name);
		check(str_contains($expected, 'wk-native-section-editor') === ($mode === 'minerva'),
			'Mobile section transformation: ' . $name);
	}
	check(($expected !== $html) === $expectChange, 'Expected transformation: ' . $name);
	$secondControls = $mode === 'tooltip-only' ? null : [];
	same($expected, StaticTooltipMarkup::enhance($expected, $lang, $secondControls, $mode === 'minerva'), 'Idempotence: ' . $name);
	$times = [];
	$peaks = [];
	for ($i = -$warmups; $i < $repeats; $i++) {
		$controls = $mode === 'tooltip-only' ? null : [];
		memory_reset_peak_usage();
		$startMemory = memory_get_usage();
		$start = hrtime(true);
		$result = StaticTooltipMarkup::enhance($html, $lang, $controls, $mode === 'minerva');
		$elapsed = (hrtime(true) - $start) / 1e6;
		$peak = max(0, memory_get_peak_usage() - $startMemory);
		same($expected, $result, 'Stable result: ' . $name);
		same($expectedControls, $controls, 'Stable header capture: ' . $name);
		unset($result, $controls);
		if ($i >= 0) {
			$times[] = $elapsed;
			$peaks[] = $peak;
		}
	}
	$results[] = [
		'case' => $name,
		'input' => $source,
		'language' => $lang,
		'mode' => $mode,
		'captured_header_controls' => count($expectedControls ?? []),
		'input_bytes' => strlen($html),
		'output_bytes' => strlen($expected),
		'added_bytes' => strlen($expected) - strlen($html),
		'median_ms' => tooltipPercentile($times, 0.5),
		'p95_ms' => tooltipPercentile($times, 0.95),
		'median_incremental_peak_php_bytes' => tooltipPercentile($peaks, 0.5),
		'samples_ms' => $times,
	];
}

echo json_encode([
	'php' => PHP_VERSION,
	'mediawiki' => MW_VERSION,
	'opcache_cli' => ini_get('opcache.enable_cli'),
	'warmups' => $warmups,
	'repeats' => $repeats,
	'scope' => 'Output-time transform only; parser fixtures prepared outside measurement. Not save time, TTFB, transfer or production memory.',
	'cases' => $results,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
