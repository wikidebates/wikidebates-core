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

function perfDirectPlainLabel(string $label): bool {
	// Deliberately narrow experiment: no wikitext, HTML, entities, magic
	// links, URLs, controls, or whitespace that needs parser normalization.
	return $label !== '' && preg_match('/\A[\p{L}\p{M}\p{N} .,!?%()+\x{2019}\x{2013}\x{2014}\x{2026}\x{27}-]+\z/u', $label)
		&& !str_contains($label, "''") && !str_contains($label, '  ')
		&& !str_starts_with($label, "'") && !str_ends_with($label, "'")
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
	$parseTitle = Title::newFromText('API');
	foreach (['left', 'right'] as $side) {
		foreach ($data[$side] as $item) {
			$title = Title::newFromText($item['page']);
			if (!$title || $title->isExternal() || $title->getNamespace() !== NS_MAIN ||
				$title->getFragment() !== '' || $title->equals($parseTitle) ||
				!perfDirectPlainLabel($item['title'])) {
				return null;
			}
		}
	}
	// Collect only the links that really appear. The contextualizer can
	// replace an exact match or redirect by bold text instead of a link.
	$links = [];
	$render = static function(Title $title, string $label, bool $highlighted = false) use (&$links): string {
		if ($highlighted) {
			return Html::element('b', [], $label);
		}
		$token = "\0wd-map-link-" . count($links) . "\0";
		$links[$token] = [$title, $label];
		return $token;
	};
	$markup = $mode === 'full'
		? ArgumentMapMarkup::full($data, static fn(array $item): string =>
			$render(Title::newFromText($item['page']), $item['title']))
		: ArgumentMap::contextual($data['left'], $data['right'], Title::newFromText($source),
			$mode === 'debate', $lang, null, $render);
	$batch = $services->getLinkBatchFactory()->newLinkBatch();
	$batch->setCaller(__METHOD__);
	$linkCache = $services->getLinkCache();
	$unique = [];
	foreach ($links as [$title, $label]) {
		$key = $title->getPrefixedDBkey();
		$unique[$key] = $title;
		if (!$title->isAlwaysKnown() && !$linkCache->getGoodLinkID($key) && !$linkCache->isBadLink($key)) {
			$batch->addObj($title);
		}
	}
	if (!$batch->isEmpty()) {
		$batch->execute();
	}
	$renderer = $services->getLinkRendererFactory()->create();
	$classes = [];
	$pagemap = [];
	foreach ($unique as $key => $title) {
		$id = $linkCache->getGoodLinkID((string)$key);
		if ($title->isAlwaysKnown()) {
			$classes[$key] = '';
		} elseif ($id) {
			$classes[$key] = $renderer->getLinkClasses($title);
			$pagemap[$id] = (string)$key;
		} else {
			$classes[$key] = 'new';
		}
	}
	if ($pagemap !== []) {
		(new HookRunner($services->getHookContainer()))->onGetLinkColours($pagemap, $classes, $parseTitle);
	}
	$replacements = [];
	foreach ($links as $token => [$title, $label]) {
		$class = $classes[$title->getPrefixedDBkey()] ?? 'new';
		$text = new \HtmlArmor(htmlspecialchars(Validator::cleanUp($label), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		$replacements[$token] = $class === 'new' ? $renderer->makeBrokenLink($title, $text) :
			$renderer->makePreloadedLink($title, $text, $class);
	}
	$markup = Validator::cleanUp(strtr($markup, $replacements));
	// Keep the native HTML-only finalization, including nonbreaking French
	// spaces and the configured HTML tidy driver. No wikitext parse here.
	$markup = $services->getTidy()->tidy($markup, [Sanitizer::class, 'armorFrenchSpaces']);
	// Keep the wrapper language and direction of the API's actual parse title.
	$pageLanguage = Title::newFromText('API')->getPageLanguage();
	$dir = $pageLanguage->getDir();
	return Html::rawElement('div', ['class' => 'mw-content-' . $dir . ' mw-parser-output',
		'lang' => $pageLanguage->getHtmlCode(), 'dir' => $dir], $markup);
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

/** Decode entities and compare the actual DOM, including attributes and text. */
function perfDirectMapDom(string $html): array {
	$doc = new DOMDocument();
	$errors = libxml_use_internal_errors(true);
	try {
		check($doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' .
			$html . '</body></html>', LIBXML_NONET), 'Parse map HTML for DOM comparison');
	} finally {
		libxml_clear_errors();
		libxml_use_internal_errors($errors);
	}
	$walk = static function(DOMNode $node) use (&$walk): ?array {
		if ($node instanceof DOMText) {
			// Ignore indentation only at block-container boundaries. Preserve
			// text in links, labels, and inline elements, including NBSP.
			$parent = $node->parentNode;
			return trim($node->nodeValue) === '' && $parent instanceof DOMElement &&
				in_array($parent->tagName, ['body', 'div'], true) &&
				($node->previousSibling instanceof DOMElement && $node->previousSibling->tagName === 'div' ||
					$node->nextSibling instanceof DOMElement && $node->nextSibling->tagName === 'div')
				? null : ['text', $node->nodeValue];
		}
		if (!$node instanceof DOMElement) {
			return null;
		}
		$attributes = [];
		foreach ($node->attributes as $attribute) {
			$attributes[$attribute->nodeName] = $attribute->nodeValue;
		}
		ksort($attributes);
		$children = [];
		foreach ($node->childNodes as $child) {
			$value = $walk($child);
			if ($value !== null) {
				$children[] = $value;
			}
		}
		return [$node->tagName, $attributes, $children];
	};
	return $walk($doc->getElementsByTagName('body')->item(0));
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
				$parserDom = perfDirectMapDom($html['parser']);
				$directDom = perfDirectMapDom($html['direct']);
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
		$equal = perfDirectMapDom($parser) === perfDirectMapDom($direct);
		echo 'WD_MAP_DIRECT_LABEL_CASE ' . json_encode([
			'lang' => $lang, 'kind' => $kind, 'mode' => $mode, 'plain_dom_equal' => $equal,
			'empty_dom_equal' => perfDirectMapDom(perfParserMap($empty, $source, $mode, $lang)) ===
				perfDirectMapDom(perfDirectMap($empty, $source, $mode, $lang)),
			'complex_direct_ineligible' => perfDirectMap($marked, $source, $mode, $lang) === null,
			'complex_parser_preserved' => str_contains(perfParserMap($marked, $source, $mode, $lang), '<i>libellé</i>')
		], JSON_THROW_ON_ERROR) . "\n";
	}
}
