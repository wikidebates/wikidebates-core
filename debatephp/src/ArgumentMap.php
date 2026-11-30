<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Title\Title;
use UtfNormal\Validator;
use Wikimedia\Rdbms\IDBAccessObject;

/** Read-only argument map for the on-demand hover parser requests. */
final class ArgumentMap {
	public static function render(Parser $parser, PPFrame $frame, array $nodes, ?ArgumentMapCache $cache = null): array {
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
		$result = ($cache ?? ArgumentMapCache::newFromServices())->readForParser($parser, $target);
		if ($result['status'] !== 'candidate') {
			return self::output('');
		}
		$data = $result['data'];
		if ($source === '') {
			// Preserve the requested vocabulary, as the former property did.
			return self::output($data['language'] === $lang ? ArgumentMapMarkup::full($data) : '');
		}
		$sourceTitle = self::localTitle($source);
		if ($sourceTitle) {
			$parser->getOutput()->addLink($sourceTitle);
		}
		if ($debate !== ($data['kind'] === 'debate') || $lang !== $data['language']) {
			// The former fields belonged to a particular vocabulary and role.
			return self::output(self::contextual([], [], $sourceTitle, $debate, $lang));
		}
		return self::output(self::contextual($data['left'], $data['right'], $sourceTitle, $debate, $lang, $parser));
	}

	/** Contextualize ordered items; the current argument is deliberately not a link. */
	public static function contextual(iterable $left, iterable $right, ?Title $source, bool $debate, string $lang, ?Parser $parser = null, ?callable $renderLink = null): string {
		$i18n = I18n::bundled();
		$text = static fn(string $key): string => $i18n->message('ArgumentMap.text', $lang, $key);
		$heads = $debate ? ['arg_map_pro_label', 'arg_map_con_label'] : ['justifs_label', 'objs_label'];
		$empty = $debate ? ['none_pro_args_msg_short', 'none_con_args_msg_short'] :
			['none_justifications_msg', 'none_objections_msg'];
		$sourceExists = null;
		$aliases = null;
		return ArgumentMapMarkup::columns([
			self::cards($left, $source, $sourceExists, $aliases, $parser, $renderLink),
			self::cards($right, $source, $sourceExists, $aliases, $parser, $renderLink)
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

	/**
	 * Find direct local redirects to the current page in one indexed lookup,
	 * not one redirect lookup per argument. Keep the compact map cache
	 * independent of the current page and of mutable redirect targets.
	 * The source must be a live nonredirect; broken, double, circular and
	 * interwiki redirects are not equivalent to it.
	 */
	private static function directAliases(Title $source): array {
		if ($source->isRedirect(IDBAccessObject::READ_LATEST)) {
			return [];
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$rows = $db->newSelectQueryBuilder()
			->select(['page_id', 'page_namespace', 'page_title', 'page_latest'])
			->from('redirect')
			->join('page', null, 'page_id = rd_from')
			->join('revision', null, 'rev_id = page_latest AND rev_page = page_id')
			->where([
				'rd_namespace' => $source->getNamespace(),
				'rd_title' => $source->getDBkey(),
				'page_is_redirect' => 1,
				'rev_deleted' => 0
			])
			->andWhere("(rd_interwiki IS NULL OR rd_interwiki = '')")
			->caller(__METHOD__)->fetchResultSet();
		$aliases = [];
		foreach ($rows as $row) {
			$aliases[$row->page_namespace . ':' . $row->page_title] = $row;
		}
		return $aliases !== [] && AnonymousCacheSafety::forTitle($source) === null ? [] : $aliases;
	}

	private static function matchesSource(Title $title, ?Title $source, ?bool &$sourceExists,
		?array &$aliases, ?Parser $parser): bool {
		if (!$source || !($sourceExists ??= $source->exists(IDBAccessObject::READ_LATEST))) {
			return false;
		}
		if ($title->equals($source)) {
			return true;
		}
		$aliases ??= self::directAliases($source);
		$key = $title->getNamespace() . ':' . $title->getDBkey();
		if (!isset($aliases[$key])) {
			return false;
		}
		$row = $aliases[$key];
		$alias = Title::newFromRow($row);
		$services = MediaWikiServices::getInstance();
		if (!$services->getPermissionManager()->userCan('read',
			$services->getUserFactory()->newAnonymous(), $alias)) {
			unset($aliases[$key]);
			return false;
		}
		if ($parser) {
			// A highlighted alias is no longer a visible link, but a change
			// to its redirect revision must invalidate any embedded map.
			$parser->getOutput()->addLink($alias);
			if (!$alias->equals($parser->getTitle())) {
				$parser->getOutput()->addTemplate($alias, (int)$row->page_id, (int)$row->page_latest);
			}
		}
		return true;
	}

	private static function cards(iterable $items, ?Title $source, ?bool &$sourceExists,
		?array &$aliases, ?Parser $parser, ?callable $renderLink): string {
		$cards = [];
		foreach ($items as $item) {
			$title = self::localTitle($item['page']);
			if (!$title) {
				continue;
			}
			$display = $item['title'];
			$highlighted = self::matchesSource($title, $source, $sourceExists, $aliases, $parser);
			$alias = $highlighted && !$title->equals($source);
			// A redirect displays the current destination; an exact match
			// preserves the label. Escape literal titles for the chosen output.
			if ($alias) {
				$display = $source->getPrefixedText();
			}
			if ($renderLink !== null) {
				$link = $renderLink($title, $display, $highlighted, $alias);
			} elseif ($highlighted) {
				$link = "'''" . ($alias ? wfEscapeWikiText($display) : $display) . "'''";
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
