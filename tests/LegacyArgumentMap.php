<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Title\Title;
use UtfNormal\Validator;

require_once __DIR__ . '/LegacyArgumentMapData.php';

/** Frozen SMW reader used only by the isolated historical compatibility tests. */
final class LegacyArgumentMap {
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
		return self::output(ArgumentMap::contextual(
			SerializedData::mapItems(ArgumentMapData::field($row['left'] ?? null), $separator),
			SerializedData::mapItems(ArgumentMapData::field($row['right'] ?? null), $separator),
			$sourceTitle, $debate, $lang
		));
	}

	private static function input(string $value, bool $encoded): string {
		return trim($encoded ? rawurldecode($value) : $value, NativeText::ASCII_WHITESPACE);
	}

	private static function localTitle(string $value): ?Title {
		$title = $value !== '' && preg_match('//u', $value) && !str_contains($value, "\0")
			? Title::newFromText($value) : null;
		return $title && !$title->isExternal() && $title->getNamespace() >= 0 ? $title : null;
	}

	private static function output(string $text): array {
		// Keep MediaWiki's normal link processing and HTML sanitization.
		return [Validator::cleanUp($text), 'noparse' => true, 'isHTML' => false];
	}
}
