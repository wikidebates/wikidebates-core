<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Title\Title;
use UtfNormal\Validator;

/** Read-only argument map for the on-demand hover parser requests. */
final class ArgumentMap {
	public static function render(Parser $parser, PPFrame $frame, array $nodes): array {
		$entry = trim(isset($nodes[0]) ? $frame->expand($nodes[0]) : '');
		if ($entry !== 'render') {
			return self::output('');
		}
		unset($nodes[0]);
		$args = $frame->newChild($nodes, $frame->getTitle())->getArguments();
		$encoded = ($args['encoding'] ?? '') === 'uri';
		$page = self::input($args[1] ?? '', $encoded);
		$source = self::input($args[2] ?? '', $encoded);
		$target = self::localTitle($page);
		if (!$target || !$parser->incrementExpensiveFunctionCount()) {
			return self::output('');
		}
		// Each map message is read at most once; no per-render message memo is needed.
		$i18n = I18n::bundled();
		$lang = $i18n->language($args, MediaWikiServices::getInstance()->getContentLanguage()->getCode());
		$property = static fn(string $key): string => $i18n->message('ArgumentMap.props', $lang, $key);

		// A semantic subject is a page identity, not a fragment or a query.
		$target = Title::makeTitle($target->getNamespace(), $target->getDBkey());
		if ($source === '') {
			$row = ArgumentMapData::read($target, ['map' => $property('arg_map')]);
			return self::output(ArgumentMapData::field($row['map'] ?? null));
		}

		$sourceTitle = self::localTitle($source);
		$debate = trim($args[3] ?? '', NativeText::ASCII_WHITESPACE) !== '';
		$row = ArgumentMapData::read($target, $debate
			? ['left' => $property('pro_list'), 'right' => $property('con_list')]
			: ['left' => $property('justifs_list'), 'right' => $property('objs_list')]);
		$separator = $debate ? '-;-' : '⟭';
		return self::output(self::contextual(
			SerializedData::mapItems(ArgumentMapData::field($row['left'] ?? null), $separator),
			SerializedData::mapItems(ArgumentMapData::field($row['right'] ?? null), $separator),
			$sourceTitle, $debate, $lang
		));
	}

	/**
	 * Candidate entry point for the cache migration. The old hook is still
	 * registered until the real-consumer comparison and live inventory pass.
	 * No SMW fallback: an uncertified map is never published in an article cache.
	 */
	public static function renderCached(Parser $parser, PPFrame $frame, array $nodes, ?ArgumentMapCache $cache = null): array {
		$entry = trim(isset($nodes[0]) ? $frame->expand($nodes[0]) : '');
		if ($entry !== 'render') {
			return self::output('');
		}
		unset($nodes[0]);
		$args = $frame->newChild($nodes, $frame->getTitle())->getArguments();
		$encoded = ($args['encoding'] ?? '') === 'uri';
		$page = self::input($args[1] ?? '', $encoded);
		$source = self::input($args[2] ?? '', $encoded);
		$target = self::localTitle($page);
		if (!$target || !$parser->incrementExpensiveFunctionCount()) {
			return self::output('');
		}
		$lang = I18n::bundled()->language($args, MediaWikiServices::getInstance()->getContentLanguage()->getCode());
		$debate = trim($args[3] ?? '', NativeText::ASCII_WHITESPACE) !== '';
		$result = ($cache ?? ArgumentMapCache::newFromServices())->read($target);
		if ($result['status'] !== 'candidate') {
			// A temporary failure must not persist a missing map in the caller.
			$parser->getOutput()->updateCacheExpiry(0);
			return self::output('');
		}
		ArgumentMapCache::registerDependencies($parser, $result);
		$data = $result['data'];
		if ($source === '') {
			// Full maps keep the language of their target's native renderer.
			return self::output(ArgumentMapMarkup::full($data));
		}
		$sourceTitle = self::localTitle($source);
		if ($sourceTitle) {
			$parser->getOutput()->addLink($sourceTitle);
		}
		if ($debate !== ($data['kind'] === 'debate') || $lang !== $data['language']) {
			// The former fields belonged to a particular vocabulary and role.
			return self::output(self::contextual([], [], $sourceTitle, $debate, $lang));
		}
		return self::output(self::contextual($data['left'], $data['right'], $sourceTitle, $debate, $lang));
	}

	/** Contextualize ordered items; the current argument is deliberately not a link. */
	public static function contextual(iterable $left, iterable $right, ?Title $source, bool $debate, string $lang): string {
		$i18n = I18n::bundled();
		$text = static fn(string $key): string => $i18n->message('ArgumentMap.text', $lang, $key);
		$heads = $debate ? ['arg_map_pro_label', 'arg_map_con_label'] : ['justifs_label', 'objs_label'];
		$empty = $debate ? ['none_pro_args_msg_short', 'none_con_args_msg_short'] :
			['none_justifications_msg', 'none_objections_msg'];
		$sourceExists = null;
		return ArgumentMapMarkup::columns([
			self::cards($left, $source, $sourceExists),
			self::cards($right, $source, $sourceExists)
		], array_map($text, $heads), array_map($text, $empty));
	}

	private static function input(string $value, bool $encoded): string {
		return trim($encoded ? rawurldecode($value) : $value, NativeText::ASCII_WHITESPACE);
	}

	private static function localTitle(string $value): ?Title {
		$title = $value !== '' && preg_match('//u', $value) && !str_contains($value, "\0")
			? Title::newFromText($value) : null;
		return $title && !$title->isExternal() && $title->getNamespace() >= 0 ? $title : null;
	}

	private static function cards(iterable $items, ?Title $source, ?bool &$sourceExists): string {
		$cards = [];
		foreach ($items as $item) {
			$title = self::localTitle($item['page']);
			if (!$title) {
				continue;
			}
			$display = $item['title'];
			// Distinct live titles have distinct IDs. Do not follow redirects.
			if ($source && $title->equals($source) && ($sourceExists ??= $source->exists())) {
				$link = "'''" . $display . "'''";
			} else {
				$target = $title->getFullText();
				if (in_array($title->getNamespace(), [NS_FILE, NS_CATEGORY], true)) {
					$target = ':' . $target;
				}
				$link = '[[' . $target . '|' . $display . ']]';
			}
			$cards[] = ArgumentMapMarkup::card($link);
		}
		return implode('', $cards);
	}

	private static function output(string $text): array {
		// Keep MediaWiki's normal link processing and HTML sanitization.
		return [Validator::cleanUp($text), 'noparse' => true, 'isHTML' => false];
	}
}
