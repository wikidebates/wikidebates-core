<?php

namespace MediaWiki\Extension\DebatePHP;

use HtmlArmor;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use UtfNormal\Validator;

/**
 * Plain-map specialization for the dedicated, isolated API parser only.
 * Keep MediaWiki's parser envelope, normal hooks, Tidy and output pipeline.
 * Do not interpret user wikitext as HTML or store a second HTML cache.
 */
final class ArgumentMapHtml {
	/** @var \WeakMap<Parser,bool>|null Explicit opt-in for one parser instance. */
	private static ?\WeakMap $enabled = null;

	public static function enable(Parser $parser): void {
		self::$enabled ??= new \WeakMap();
		self::$enabled[$parser] = true;
	}

	public static function isEnabled(Parser $parser): bool {
		return isset(self::$enabled[$parser]);
	}

	/** Used to compare the identical API envelope in the isolated test lab. */
	public static function disable(Parser $parser): void {
		if (self::$enabled !== null) {
			unset(self::$enabled[$parser]);
		}
	}

	private static function plain(string $text): bool {
		// Exclude wiki syntax, entities, controls, magic links and ambiguous
		// apostrophe runs. The normal renderer handles all other content.
		return $text !== '' && preg_match('/\A[\p{L}\p{M}\p{N} .,!?%()+\x{2019}\x{2013}\x{2014}\x{2026}\x{27}\x{AB}\x{BB}\x{2039}\x{203A}-]+\z/u', $text)
			&& !str_contains($text, "''") && !str_contains($text, '  ')
			&& !str_starts_with($text, "'") && !str_ends_with($text, "'")
			&& trim($text) === $text && !preg_match('/\b(?:ISBN|RFC|PMID)\s/i', $text);
	}

	/** Do not reinterpret special, relative, self or noncanonical targets. */
	private static function plainTarget(string $raw, Title $parseTitle): ?Title {
		if (!preg_match('/\A[\p{L}\p{M}\p{N} _.,!?%()+&\x{2019}\x{2013}\x{2014}\x{2026}\x{27}-]+\z/u', $raw)
			|| str_contains($raw, "''")) {
			return null;
		}
		$title = Title::newFromText($raw);
		return $title && !$title->isExternal() && $title->getNamespace() === NS_MAIN &&
			$title->canExist() && $title->getFragment() === '' && !$title->equals($parseTitle) &&
			str_replace('_', ' ', $raw) === $title->getPrefixedText() ? $title : null;
	}

	public static function render(Parser $parser, array $data, string $source, bool $debate, string $lang): ?string {
		$services = MediaWikiServices::getInstance();
		$parseTitle = $parser->getTitle();
		if ($parser->getOutputType() !== Parser::OT_HTML ||
			!in_array($parser->getTargetLanguage()->getCode(), ['fr', 'en'], true) ||
			$parser->getTargetLanguageConverter()->hasVariants() ||
			$services->getLanguageConverterFactory()->getLanguageConverter($parser->getContentLanguage())->hasVariants()) {
			return null;
		}
		$full = $source === '';
		if ($lang !== $data['language'] || (!$full && $debate !== ($data['kind'] === 'debate'))) {
			return null;
		}
		[$heads, $empty] = ArgumentMapMarkup::labels($data['kind'] === 'debate', !$full, $lang);
		foreach ([...$heads, ...$empty] as $text) {
			// A site can customize these messages in MediaWiki namespace.
			// Never inject those strings as trusted HTML.
			if (!self::plain($text)) {
				return null;
			}
		}
		$titles = [];
		foreach (['left', 'right'] as $side) {
			foreach ($data[$side] as $item) {
				$title = $titles[$item['page']] ?? self::plainTarget($item['page'], $parseTitle);
				if (!$title || !self::plain($item['title'])) {
					return null;
				}
				$titles[$item['page']] = $title;
			}
		}
		$sourceTitle = $full ? null : Title::newFromText($source);
		if (!$full && (!$sourceTitle || $sourceTitle->isExternal() || $sourceTitle->getNamespace() < 0)) {
			return null;
		}
		// All content is now classified. The source identity and redirect
		// dependencies are resolved by the same contextualizer as wikitext.
		if ($sourceTitle) {
			$parser->getOutput()->addLink($sourceTitle);
		}
		$links = [];
		$render = static function(Title $title, string $label, bool $highlighted = false) use (&$links): string {
			if ($highlighted) {
				return Html::element('b', [], $label);
			}
			$token = "\0wd-map-link-" . count($links) . "\0";
			$links[$token] = [$title, $label];
			return $token;
		};
		$markup = $full
			? ArgumentMapMarkup::full($data, static fn(array $item): string =>
				$render($titles[$item['page']], $item['title']))
			: ArgumentMap::contextual($data['left'], $data['right'], $sourceTitle, $debate, $lang, $parser, $render);
		$batch = $services->getLinkBatchFactory()->newLinkBatch();
		$batch->setCaller(__METHOD__);
		$linkCache = $services->getLinkCache();
		$unique = [];
		foreach ($links as [$title, $label]) {
			$key = $title->getPrefixedDBkey();
			if (isset($unique[$key])) {
				continue;
			}
			$unique[$key] = $title;
			if (!$title->isAlwaysKnown() && !$linkCache->getGoodLinkID($key) && !$linkCache->isBadLink($key)) {
				$batch->addObj($title);
			}
		}
		if (!$batch->isEmpty()) {
			$batch->execute();
		}
		$renderer = $parser->getLinkRenderer();
		$classes = [];
		$pagemap = [];
		$ids = [];
		foreach ($unique as $key => $title) {
			$id = $linkCache->getGoodLinkID((string)$key);
			$ids[$key] = $id;
			if ($title->isAlwaysKnown()) {
				$classes[$key] = '';
			} elseif ($id) {
				$classes[$key] = $renderer->getLinkClasses($title);
				$pagemap[$id] = (string)$key;
				$parser->getOutput()->addLink($title, $id);
			} else {
				$classes[$key] = 'new';
			}
		}
		if ($pagemap !== []) {
			$services->getHookContainer()->run('GetLinkColours', [$pagemap, &$classes, $parseTitle]);
		}
		$replacements = [];
		foreach ($links as $token => [$title, $label]) {
			$class = $classes[$title->getPrefixedDBkey()] ?? 'new';
			$text = new HtmlArmor(htmlspecialchars(Validator::cleanUp($label), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
			if ($class === 'new') {
				$linkCache->addBadLinkObj($title);
				$parser->getOutput()->addLink($title, 0);
				$replacements[$token] = $renderer->makeBrokenLink($title, $text);
			} else {
				$replacements[$token] = $renderer->makePreloadedLink($title, $text, $class);
			}
		}
		// The native isHTML return flag keeps the fully escaped link markup
		// intact until normal block-level processing and Tidy.
		return Validator::cleanUp(strtr($markup, $replacements));
	}
}
