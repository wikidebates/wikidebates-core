<?php

/**
 * Disposable experiment, not an API or parser hook. Compare the same native
 * list reader and contextualization, varying only the final rendering.
 */
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DebatePHP\ArgumentMap;
use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Extension\DebatePHP\ArgumentMapMarkup;
use MediaWiki\Html\Html;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\Parser\Sanitizer;
use UtfNormal\Validator;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;

function perfMapApiHtml(string $page, string $source, string $mode, string $lang, bool $direct): string {
	$services = MediaWikiServices::getInstance();
	$hook = $direct ? null : $services->getHookContainer()->scopedRegister('ParserFirstCallInit',
		static function($parser): void {
			$parser->setFunctionHook('argumentmap', static function($parser, $frame, $nodes): array {
				\MediaWiki\Extension\DebatePHP\ArgumentMapHtml::disable($parser);
				return ArgumentMap::render($parser, $frame, $nodes);
			}, \MediaWiki\Parser\Parser::SFH_OBJECT_ARGS);
		});
	try {
		$api = new \MediaWiki\Api\ApiMain(new \MediaWiki\Request\FauxRequest([
			'action' => 'wikidebatesargumentmap', 'page' => $page, 'source' => $source,
			'mode' => $mode, 'lang' => $lang, 'formatversion' => 2
		], false));
		$api->execute();
		$response = $api->getResult()->getResultData([], ['Strip' => 'all']);
		json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		return $response['wikidebatesargumentmap']['html'];
	} finally {
		if ($hook !== null) {
			\Wikimedia\ScopedCallback::consume($hook);
		}
	}
}

function perfDirectMap(string $page, string $source, string $mode, string $lang): string {
	return perfMapApiHtml($page, $source, $mode, $lang, true);
}

function perfParserMap(string $page, string $source, string $mode, string $lang): string {
	return perfMapApiHtml($page, $source, $mode, $lang, false);
}

function perfDirectMapVisible(string $html): string {
	return trim(preg_replace('/>\s+</', '><', preg_replace('/<!--[\s\S]*?-->/', '', $html)));
}

function perfDirectMapStats(array $values): array {
	sort($values, SORT_NUMERIC);
	$n = count($values);
	return ['median_ms' => ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2,
		'p95_ms' => $values[(int)ceil(.95 * $n) - 1], 'samples' => $n];
}

/** Real Redis, same revision, paired order; not HTTP or PHP-FPM timings. */
function perfDirectHtmlStudy(Redis $redis, string $page, string $kind, string $lang, int $count, int $pass): array {
	$services = MediaWikiServices::getInstance();
	$title = Title::newFromText($page);
	$rows = [];
	if ($count === 3) {
		perfDirectMapLabelCases($kind, $lang);
	}
	foreach (['full', $kind] as $mode) {
		$source = $mode === 'full' ? '' : 'WD perf child 1';
		foreach (['empty_redis', 'warm_redis'] as $state) {
			$samples = ['parser' => [], 'direct' => []];
			$matches = true;
			$domMatches = true;
			$example = null;
			$domExample = null;
			for ($round = 0; $round < 8; $round++) {
				$html = [];
				$order = ($round + $pass) % 2 ? ['parser', 'direct'] : ['direct', 'parser'];
				foreach ($order as $renderer) {
					if ($state === 'empty_redis') {
						check($redis->flushDB(), 'Only the disposable Redis is emptied');
						$services->getMainWANObjectCache()->clearProcessCache();
					} else {
						$seed = ArgumentMapCache::newFromServices()->read($title);
						same('candidate', $seed['status'], 'Warm direct study has a real native map');
						same('wan', ArgumentMapCache::newFromServices()->read($title)['origin'],
							'Warm direct study uses a genuine shared hit');
					}
					$services->getLinkCache()->clear();
					\SMW\Services\ServicesFactory::getInstance()->getStore()->clear();
					$start = hrtime(true);
					$value = $renderer === 'parser' ? perfParserMap($page, $source, $mode, $lang) :
						perfDirectMap($page, $source, $mode, $lang);
					$ms = perfMs($start);
					check(is_string($value) && str_contains($value, 'wk-arg-map'), 'Study renderer produced a real map');
					$html[$renderer] = $value;
					$samples[$renderer][] = ['ms' => $ms, 'bytes' => strlen($value)];
				}
				$parserDom = fsArgumentMapDom($html['parser']);
				$directDom = fsArgumentMapDom($html['direct']);
				if ($parserDom !== $directDom) {
					$domMatches = false;
					if ($domExample === null) {
						$oldDom = json_encode($parserDom, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
						$newDom = json_encode($directDom, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
						$offset = strspn($oldDom ^ $newDom, "\0");
						$domExample = ['offset' => $offset,
							'parser' => substr($oldDom, max(0, $offset - 40), 200),
							'direct' => substr($newDom, max(0, $offset - 40), 200)];
					}
				}
				$html = array_map('perfDirectMapVisible', $html);
				if ($html['parser'] !== $html['direct']) {
					$matches = false;
					if ($example === null) {
						$offset = strspn($html['parser'] ^ $html['direct'], "\0");
						$example = ['offset' => $offset,
							'parser' => substr($html['parser'], max(0, $offset - 30), 160),
							'direct' => substr($html['direct'], max(0, $offset - 30), 160)];
					}
				}
			}
			check($domMatches, 'Actual typed API preserves the complete DOM: ' . $page . '/' . $mode);
			$row = ['lang' => $lang, 'kind' => $kind, 'items' => $count, 'mode' => $mode,
				'state' => $state, 'pass' => $pass, 'html_equal' => $matches, 'difference' => $example,
				'dom_equal' => $domMatches, 'dom_difference' => $domExample,
				'parser' => perfDirectMapStats(array_column($samples['parser'], 'ms')),
				'direct' => perfDirectMapStats(array_column($samples['direct'], 'ms')),
				'raw_samples' => $samples];
			$rows[] = $row;
			unset($row['raw_samples']);
			echo 'WD_MAP_DIRECT_STUDY ' . json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
		}
	}
	return $rows;
}


/** Keep syntax-sensitive maps out of this limited direct rendering experiment. */
function perfDirectMapLabelCases(string $kind, string $lang): void {
	$target = "WD direct l'été + 100% & texte";
	$alias = 'WD direct former title';
	$other = 'WD direct other';
	$missing = 'WD direct missing link';
	$number = '123456789';
	fsSave($target, 'Public destination');
	fsSave($alias, '#REDIRECT [[' . $target . ']]');
	fsSave($other, 'Other target');
	fsSave($number, 'Numeric title');
	$fields = $kind === 'debate' ? ['pro-arguments', 'con-arguments'] : ['justifications', 'objections'];
	$page = 'WD direct label cases ' . $kind . ' ' . $lang;
	$prefix = '{{#' . $kind . ':render|lang=' . $lang . '|' . $fields[0] . '=';
	$right = $missing . '⟬C++ à 100%⟬⟭' . $number . "⟬L'été – 0⟬⟭";
	$left = $target . '⟬0⟬⟭' . $alias . '⟬Old alias⟬⟭' .
		$other . '⟬Question française ?⟬⟭' . $alias . '⟬Duplicate alias⟬⟭';
	fsSave($page, $prefix . $left . '|' . $fields[1] . '=' . $right . '}}');
	$marked = $page . ' markup';
	fsSave($marked, $prefix . $other . "⟬Un ''libellé'' particulier⟬⟭}}");
	$empty = $page . ' empty';
	fsSave($empty, $prefix . '|' . $fields[1] . '=}}');
	fsFlush();
	foreach (['full', $kind] as $mode) {
		$source = $mode === 'full' ? '' : $target;
		$parser = perfParserMap($page, $source, $mode, $lang);
		$direct = perfDirectMap($page, $source, $mode, $lang);
		check(is_string($direct), 'Plain special-character fixture is eligible');
		$equal = fsArgumentMapDom($parser) === fsArgumentMapDom($direct);
		echo 'WD_MAP_DIRECT_LABEL_CASE ' . json_encode([
			'lang' => $lang, 'kind' => $kind, 'mode' => $mode, 'plain_dom_equal' => $equal,
			'empty_dom_equal' => fsArgumentMapDom(perfParserMap($empty, $source, $mode, $lang)) ===
				fsArgumentMapDom(perfDirectMap($empty, $source, $mode, $lang)),
			'complex_dom_equal' => fsArgumentMapDom(perfDirectMap($marked, $source, $mode, $lang)) ===
				fsArgumentMapDom(perfParserMap($marked, $source, $mode, $lang)),
			'complex_parser_preserved' => str_contains(perfDirectMap($marked, $source, $mode, $lang), '<i>libellé</i>')
		], JSON_THROW_ON_ERROR) . "\n";
	}
}
