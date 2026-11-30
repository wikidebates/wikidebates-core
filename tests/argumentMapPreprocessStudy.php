<?php

use MediaWiki\Content\TextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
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
			$items = ArgumentMapProjection::items($context, $kind, $args);
			$structured = ArgumentMapProjection::compact($kind, $lang, $items['left'], $items['right']);
			$captures[] = ArgumentMapProjection::isPortable($structured)
				? ['status' => 'candidate', 'structured' => $structured]
				: ['status' => 'strip-markers'];
			return ['', 'noparse' => true, 'isHTML' => false];
		}, Parser::SFH_OBJECT_ARGS);
	}
	// Keep this independent test parser from recursively rendering nested maps.
	$parser->setFunctionHook('argumentmap', static fn() => ['', 'noparse' => true, 'isHTML' => false],
		Parser::SFH_OBJECT_ARGS);
	$parser->replaceVariables(fsSource($source));
	if (count($captures) !== 1) {
		return ['status' => 'multiple-or-no-native-call', 'calls' => count($captures)];
	}
	$candidate = $captures[0];
	if ($candidate['status'] !== 'candidate') {
		return $candidate;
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
