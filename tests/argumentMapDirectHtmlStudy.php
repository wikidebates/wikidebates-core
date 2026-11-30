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
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;

function perfDirectPlainLabel(string $label): bool {
	// Deliberately narrow experiment: no wikitext, HTML, entities, magic
	// links, URLs, controls, or whitespace that needs parser normalization.
	return $label !== '' && preg_match('/\A[\p{L}\p{M}\p{N} .,!?%()+\x{2019}\x{2013}\x{2014}\x{2026}\x{27}-]+\z/u', $label)
		&& !str_contains($label, "''") && !str_contains($label, '  ')
		&& trim($label) === $label && !preg_match('/\b(?:ISBN|RFC|PMID)\s/i', $label);
}

function perfDirectMap(string $page, string $source, string $mode, string $lang): ?string {
	$services = MediaWikiServices::getInstance();
	$result = ArgumentMapCache::newFromServices()->read(Title::newFromText($page));
	if ($result['status'] !== 'candidate') {
		return null;
	}
	$data = $result['data'];
	if ($data['language'] !== $lang || ($mode !== 'full' && $mode !== $data['kind'])) {
		return null;
	}
	$batch = $services->getLinkBatchFactory()->newLinkBatch();
	$batch->setCaller(__METHOD__);
	$linkCache = $services->getLinkCache();
	foreach (['left', 'right'] as $side) {
		foreach ($data[$side] as $item) {
			$title = Title::newFromText($item['page']);
			if (!$title || $title->isExternal() || $title->getNamespace() !== NS_MAIN ||
				$title->getFragment() !== '' || $title->equals(Title::newFromText('API')) ||
				!perfDirectPlainLabel($item['title'])) {
				return null;
			}
			$key = $title->getPrefixedDBkey();
			if (!$linkCache->getGoodLinkID($key) && !$linkCache->isBadLink($key)) {
				$batch->addObj($title);
			}
		}
	}
	if (!$batch->isEmpty()) {
		$batch->execute();
	}
	$renderer = $services->getLinkRenderer();
	// The production layout/contextualization remains shared. For this
	// controlled study the translated headings are the bundled fixtures.
	$render = static fn(Title $title, string $label, bool $highlighted = false): string =>
		$highlighted ? Html::element('b', [], $label) : $renderer->makeLink($title, $label);
	$markup = $mode === 'full'
		? ArgumentMapMarkup::full($data, static fn(array $item): string =>
			$render(Title::newFromText($item['page']), $item['title']))
		: ArgumentMap::contextual($data['left'], $data['right'], Title::newFromText($source),
			$mode === 'debate', $lang, null, $render);
	return Html::rawElement('div', ['class' => 'mw-parser-output'], $markup);
}

function perfParserMap(string $page, string $source, string $mode, string $lang): string {
	$text = '{{#argumentmap:render|' . rawurlencode($page) . '|' . rawurlencode($source) . '|' .
		($mode === 'debate' ? 'debate' : '') . '|encoding=uri|lang=' . $lang . '}}';
	$context = RequestContext::getMain();
	$options = ParserOptions::newFromContext($context);
	$options->setRenderReason('api-parse');
	$options->setWrapOutputClass('mw-parser-output');
	$output = MediaWikiServices::getInstance()->getParserFactory()->create()
		->parse($text, Title::newFromText('API'), $options);
	return $output->runOutputPipeline($options, [
		'allowClone' => false, 'wrapperDivClass' => 'mw-parser-output',
		'userLang' => $context->getLanguage(), 'includeDebugInfo' => false
	])->getContentHolderText();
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
	foreach (['full', $kind] as $mode) {
		$source = $mode === 'full' ? '' : 'WD perf child 1';
		foreach (['empty_redis', 'warm_redis'] as $state) {
			$samples = ['parser' => [], 'direct' => []];
			$matches = true;
			$example = null;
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
					$html[$renderer] = perfDirectMapVisible($value);
					$samples[$renderer][] = ['ms' => $ms, 'bytes' => strlen($value)];
				}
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
			$row = ['lang' => $lang, 'kind' => $kind, 'items' => $count, 'mode' => $mode,
				'state' => $state, 'pass' => $pass, 'html_equal' => $matches, 'difference' => $example,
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
