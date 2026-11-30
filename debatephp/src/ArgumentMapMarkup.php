<?php

namespace MediaWiki\Extension\DebatePHP;

/** Shared full and contextual map markup; callers own link resolution. */
final class ArgumentMapMarkup {
	public static function card(string $wikitext): string {
		return '<div class="argument-title--map wk-icon-before wk-icon-argument">' . $wikitext . '</div>';
	}

	public static function columns(array $bodies, array $heads, array $empty, string $emptyClass = 'carte-vide'): string {
		$columns = [];
		foreach ($bodies as $i => $body) {
			$columns[] = '<div class="wk-arg-map__col ' . ($i === 0 ? 'is-pro' : 'is-con') .
				'"><div class="wk-arg-map__th">' . $heads[$i] . '</div><div class="wk-arg-map__td">' .
				($body !== '' ? $body : '<div class="' . $emptyClass . '">' . $empty[$i] . '</div>') .
				'</div></div>';
		}
		return '<div class="wk-arg-map navigation-not-searchable">' . implode('', $columns) . '</div>';
	}

	/** Actual site messages, shared by both output formats. */
	public static function labels(bool $debate, bool $contextual, string $lang): array {
		$i18n = I18n::bundled();
		$domain = $contextual ? 'ArgumentMap.text' : ($debate ? 'Debate.text' : 'Argument.text');
		$text = static fn(string $key): string => $i18n->message($domain, $lang, $key);
		$heads = $debate ? ['arg_map_pro_label', 'arg_map_con_label'] :
			($contextual ? ['justifs_label', 'objs_label'] : ['justifications_title', 'objections_title']);
		$empty = $debate ? ['none_pro_args_msg_short', 'none_con_args_msg_short'] :
			($contextual ? ['none_justifications_msg', 'none_objections_msg'] :
				['none_justifications_short_msg', 'none_objections_short_msg']);
		return [array_map($text, $heads), array_map($text, $empty)];
	}

	/** Full hover and dedicated debate: same historical presentation, no SMW. */
	public static function full(array $projection, ?callable $renderLink = null): string {
		$debate = $projection['kind'] === 'debate';
		[$heads, $empty] = self::labels($debate, false, $projection['language']);
		$renderLink ??= static fn(array $item): string => '[[' . $item['page'] . '|' . $item['title'] . ']]';
		$bodies = [];
		foreach (['left', 'right'] as $side) {
			$bodies[] = implode("\n", array_map(static fn(array $item): string =>
				self::card($renderLink($item)), $projection[$side]));
		}
		return self::columns($bodies, $heads, $empty,
			$debate ? 'carte-vide' : 'argument-title--map carte-vide');
	}
}
