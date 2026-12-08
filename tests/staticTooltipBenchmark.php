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

$results = [];
$repeats = 25;
$warmups = 3;
foreach ($cases as $name => [$html, $lang, $expectChange, $source]) {
	$expected = StaticTooltipMarkup::enhance($html, $lang);
	check(($expected !== $html) === $expectChange, 'Expected transformation: ' . $name);
	same($expected, StaticTooltipMarkup::enhance($expected, $lang), 'Idempotence: ' . $name);
	$times = [];
	$peaks = [];
	for ($i = -$warmups; $i < $repeats; $i++) {
		memory_reset_peak_usage();
		$startMemory = memory_get_usage();
		$start = hrtime(true);
		$result = StaticTooltipMarkup::enhance($html, $lang);
		$elapsed = (hrtime(true) - $start) / 1e6;
		$peak = max(0, memory_get_peak_usage() - $startMemory);
		same($expected, $result, 'Stable result: ' . $name);
		unset($result);
		if ($i >= 0) {
			$times[] = $elapsed;
			$peaks[] = $peak;
		}
	}
	$results[] = [
		'case' => $name,
		'input' => $source,
		'language' => $lang,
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
