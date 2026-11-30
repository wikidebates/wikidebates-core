<?php

/** Paired private-parser initialization experiment. Never loaded in production. */
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjectionBeforeInit;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Title\Title;

function perfProjectionInitContract(ParserOutput $output): array {
	$dependencies = [];
	foreach ($output->getLinkList(ParserOutputLinkTypes::TEMPLATE) as $entry) {
		$dependencies[] = [$entry['link']->getNamespace(), $entry['link']->getDBkey(),
			(int)$entry['pageid'], (int)$entry['revid']];
	}
	$options = $output->getUsedOptions();
	sort($options);
	return [
		'projection' => ArgumentMapProjection::fromOutput($output),
		'dependencies' => $dependencies, 'options' => $options,
		'expiry' => $output->getCacheExpiry(), 'revision' => $output->getCacheRevisionId()
	];
}

function perfProjectionInitStudy(string $source, Title $title, int $revisionId,
	string $lang, string $kind, int $count, int $pass): array {
	require_once getenv('WD_MAP_PROJECTION_BASELINE');
	// Unrelated native fields can have parser-local effects. Keep their
	// expansion: this fixture defines a variable before the map label reads it.
	$fields = $kind === 'debate' ? ['topic', 'pro-arguments'] : ['summary', 'justifications'];
	$sideEffectSource = '{{#' . $kind . ':render|lang=' . $lang . '|' .
		$fields[0] . '={{#vardefine:WDMapInitStudy|Side effect retained}}|' .
		$fields[1] . '=WD perf child 1⟬{{#var:WDMapInitStudy|Missing effect}}⟬⟭}}';
	$base = static fn(string $text, ParserOptions $options): ParserOutput =>
		ArgumentMapProjectionBeforeInit::parse($text, $title, $revisionId, $options);
	$candidate = static fn(string $text, ParserOptions $options): ParserOutput =>
		ArgumentMapProjection::parse($text, $title, $revisionId, $options);
	$oldEffect = perfProjectionInitContract($base($sideEffectSource, ParserOptions::newFromAnon()));
	$newEffect = perfProjectionInitContract($candidate($sideEffectSource, ParserOptions::newFromAnon()));
	same($oldEffect['projection'], $newEffect['projection'], 'Map-only parse keeps unrelated field effects');
	same('candidate', $newEffect['projection']['status'], 'Side-effect fixture is portable');
	same('Side effect retained', $newEffect['projection']['data']['left'][0]['title'],
		'Do not lazily skip non-map field expansion');

	$times = ['before' => [], 'after' => []];
	$services = MediaWikiServices::getInstance();
	for ($round = 0; $round < 13; $round++) {
		$contracts = [];
		foreach (($round + $pass) % 2 ? ['before', 'after'] : ['after', 'before'] as $variant) {
			\SMW\Services\ServicesFactory::getInstance()->getStore()->clear();
			$options = ParserOptions::newFromAnon();
			$start = hrtime(true);
			$output = ($variant === 'before' ? $base : $candidate)($source, $options);
			$ms = perfMs($start);
			$contracts[$variant] = perfProjectionInitContract($output);
			if ($round > 0) {
				$times[$variant][] = $ms;
			}
		}
		// Adaptive expiry may vary with measured runtime. Do not ignore
		// differences in zero/nonzero cache eligibility.
		$before = $contracts['before'];
		$after = $contracts['after'];
		same($before['expiry'] > 0, $after['expiry'] > 0, 'Cache eligibility unchanged');
		unset($before['expiry'], $after['expiry']);
		same($before, $after, 'Projection, template dependencies, options and revision agree');
		same('candidate', $after['projection']['status'], 'Paired parse produced a map');
	}
	$stats = static function(array $samples): array {
		sort($samples, SORT_NUMERIC);
		return ['median_ms' => ($samples[5] + $samples[6]) / 2, 'p95_ms' => $samples[11]];
	};
	$row = ['lang' => $lang, 'kind' => $kind, 'items' => $count, 'pass' => $pass,
		'before' => $stats($times['before']), 'after' => $stats($times['after']),
		'raw_samples' => $times, 'side_effect_preserved' => true];
	echo 'WD_MAP_PROJECTION_INIT ' . json_encode($row, JSON_THROW_ON_ERROR) . "\n";
	return $row;
}
