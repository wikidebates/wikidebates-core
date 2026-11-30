<?php

use MediaWiki\Content\TextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapData;
use MediaWiki\Extension\DebatePHP\ArgumentRenderer;
use MediaWiki\Extension\DebatePHP\DebateRenderer;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\MediaWikiContext;
use MediaWiki\Extension\DebatePHP\NativeText;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

/**
 * Test-only alternative to the literal source scanner. Execute actual template
 * expansion in a separate parser, intercept the two native render callbacks,
 * and reuse their existing list projection. Never render the full article or
 * persist this parser output. The corpus is isolated; this is not yet a safe
 * general-purpose production reader (other parser functions can still run).
 */
function fsArgumentMapPreprocess(string $source, Title $title, int $revisionId): array {
	$services = MediaWikiServices::getInstance();
	$parser = $services->getParserFactory()->create();
	$options = ParserOptions::newFromAnon();
	$options->setTimestamp('20261018000000');
	$normal = $options->getTemplateCallback();
	$options->setTemplateCallback(static function($title, $parser) use ($normal) {
		$value = $normal($title, $parser);
		if (is_string($value['text']) && $title->getNamespace() === NS_TEMPLATE) {
			$value['text'] = fsSource($value['text']);
		}
		return $value;
	});
	$parser->startExternalParse($title, $options, Parser::OT_HTML, true, $revisionId);
	$captures = [];
	foreach (['argument' => 'Argument', 'debate' => 'Debate'] as $kind => $module) {
		$parser->setFunctionHook($kind, static function($parser, $frame, $nodes) use ($kind, $module, &$captures): array {
			$entry = isset($nodes[0]) ? trim($frame->expand($nodes[0]), NativeText::ASCII_WHITESPACE) : '';
			if ($entry !== '' && $entry !== 'render') {
				return ['', 'noparse' => true, 'isHTML' => false];
			}
			unset($nodes[0]);
			$context = new MediaWikiContext($parser, $frame, $nodes, false, null, $module);
			$args = $context->arguments();
			$lang = $context->language($args);
			if ($kind === 'debate') {
				$renderer = new DebateRenderer($context);
				$maps = (new ReflectionMethod($renderer, 'computeArgumentMapsFromArgs'))->invoke($renderer, $args, $lang);
				$pair = [$maps['pro'], $maps['con']];
			} else {
				$renderer = new ArgumentRenderer($context);
				$maps = (new ReflectionMethod($renderer, 'computeArgumentMapsFromData'))->invoke($renderer, $args);
				$pair = [$maps['justif'], $maps['obj']];
			}
			$trim = static fn(string $text): string => trim($text, NativeText::ASCII_WHITESPACE);
			$items = static fn(array $column): array => array_map(
				static fn(array $item): array => ['page' => $item['page'], 'title' => $item['title']],
				$column['items']);
			$captures[] = [
				'structured' => ['kind' => $kind, 'language' => $lang,
					'left' => $items($pair[0]), 'right' => $items($pair[1])],
				'kind' => $kind, 'language' => $lang,
				'left' => $trim($pair[0]['argsVar']), 'right' => $trim($pair[1]['argsVar']),
				'map' => ArgumentMapStorageStudy::compose($lang, $kind,
					[$trim($pair[0]['mapHover']), $trim($pair[1]['mapHover'])])
			];
			return ['', 'noparse' => true, 'isHTML' => false];
		}, Parser::SFH_OBJECT_ARGS);
	}
	// Avoid recursing into the old SMW map reader while measuring this candidate.
	$parser->setFunctionHook('argumentmap', static fn() => ['', 'noparse' => true, 'isHTML' => false],
		Parser::SFH_OBJECT_ARGS);
	$parser->replaceVariables(fsSource($source));
	if (count($captures) !== 1) {
		return ['status' => 'multiple-or-no-native-call', 'calls' => count($captures)];
	}
	$candidate = $captures[0];
	foreach (['left', 'right', 'map'] as $key) {
		if (str_contains($candidate[$key], Parser::MARKER_SUFFIX)) {
			// A strip marker is meaningful only in this parser. The stored SMW
			// form uses a different escaping contract: do not certify raw parity.
			return ['status' => 'strip-markers'];
		}
	}
	$dependencies = [];
	$output = $parser->getOutput();
	foreach ($output->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE) as $entry) {
		$dependencies[] = [
			'namespace' => $entry['link']->getNamespace(),
			'title' => $entry['link']->getDBkey(),
			'page' => (int)$entry['pageid'],
			'revision' => (int)$entry['revid']
		];
	}
	return ['status' => 'candidate', 'dependencies' => $dependencies,
		'expiry' => $output->getCacheExpiry()] + $candidate;
}

function fsArgumentMapPreprocessStored(Title $title): array {
	$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle($title);
	$content = $revision?->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
	if (!$content instanceof TextContent || $content->getModel() !== CONTENT_MODEL_WIKITEXT) {
		return ['status' => 'no-public-wikitext'];
	}
	return fsArgumentMapPreprocess($content->getText(), $title, $revision->getId());
}

/** Compare warm current reads and source extraction on identical stored fixtures.
 * Scope: CLI read/projection only, not a complete HTML/HTTP benchmark.
 */
function fsArgumentMapPreprocessBenchmark(): array {
	$report = [];
	$i18n = I18n::bundled();
	foreach (['fr', 'en'] as $lang) {
		foreach (['debate', 'argument'] as $kind) {
			foreach (['complete', 'measured'] as $size) {
				$title = Title::newFromText('WD FS ' . ($size === 'complete' ?
					'complete ' . $kind . ' ' . $lang : 'measured ' . $kind . ' ' . $lang));
				check($title && $title->exists(), 'Stored map benchmark subject');
				$properties = $kind === 'debate' ? ['pro_list', 'con_list'] : ['justifs_list', 'objs_list'];
				$name = static fn(string $key): string => $i18n->message('ArgumentMap.props', $lang, $key);
				$readers = [
					'old_full' => static fn() => ArgumentMapData::read($title, ['map' => $name('arg_map')]),
					'old_contextual' => static fn() => ArgumentMapData::read($title,
						['left' => $name($properties[0]), 'right' => $name($properties[1])]),
					'preprocess' => static fn() => fsArgumentMapPreprocessStored($title)
				];
				$expected = $readers['old_full']() + $readers['old_contextual']();
				$candidate = $readers['preprocess']();
				$equivalent = $candidate['status'] === 'candidate';
				foreach (['map', 'left', 'right'] as $key) {
					$equivalent = $equivalent && ArgumentMapData::field($expected[$key] ?? null) === ($candidate[$key] ?? null);
				}
				$samples = array_fill_keys(array_keys($readers), []);
				for ($round = 0; $round < 7; $round++) {
					$order = array_keys($readers);
					if ($round % 2 !== 0) {
						$order = array_reverse($order);
					}
					foreach ($order as $reader) {
						$start = hrtime(true);
						$readers[$reader]();
						$samples[$reader][] = (hrtime(true) - $start) / 1000000;
					}
				}
				$medians = [];
				foreach ($samples as $reader => $times) {
					sort($times, SORT_NUMERIC);
					$medians[$reader] = round($times[3], 4);
				}
				$report[] = ['lang' => $lang, 'kind' => $kind, 'size' => $size, 'equivalent' => $equivalent,
					'status' => $candidate['status'], 'median_ms' => $medians, 'samples_ms' => $samples];
			}
		}
	}
	return $report;
}
