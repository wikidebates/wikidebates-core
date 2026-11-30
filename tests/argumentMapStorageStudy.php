<?php

use MediaWiki\Extension\DebatePHP\ArgumentMapMarkup;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\SerializedData;

/** Diagnostic only: quantify whether the stored full map is derivable. */
final class ArgumentMapStorageStudy {
	private static function names(string $lang): array {
		$i18n = I18n::bundled();
		$names = [];
		foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $key) {
			$names[$key] = str_replace(' ', '_', $i18n->message('ArgumentMap.props', $lang, $key));
		}
		$names['debate_number'] = str_replace(' ', '_', $i18n->message('Debate.props', $lang, 'debate_number'));
		$names['arg_number'] = str_replace(' ', '_', $i18n->message('Argument.props', $lang, 'arg_number'));
		return $names;
	}

	/** The producer's original wrapper, link spelling, whitespace and empty messages. */
	public static function reconstruct(string $lang, string $kind, string $left, string $right): string {
		$debate = $kind === 'debate';
		$i18n = I18n::bundled();
		$domain = $debate ? 'Debate.text' : 'Argument.text';
		$heads = $debate ? ['arg_map_pro_label', 'arg_map_con_label'] : ['justifications_title', 'objections_title'];
		$empty = $debate ? ['none_pro_args_msg_short', 'none_con_args_msg_short'] :
			['none_justifications_short_msg', 'none_objections_short_msg'];
		$emptyClass = $debate ? 'carte-vide' : 'argument-title--map carte-vide';
		$columns = [];
		foreach ([$left, $right] as $i => $list) {
			$cards = [];
			foreach (SerializedData::mapItems($list, $debate ? '-;-' : '⟭') as $item) {
				$cards[] = ArgumentMapMarkup::card('[[' . $item['page'] . '|' . $item['title'] . ']]');
			}
			$body = $cards ? implode("\n", $cards) : '<div class="' . $emptyClass . '">' .
				$i18n->message($domain, $lang, $empty[$i]) . '</div>';
			$columns[] = '<div class="wk-arg-map__col ' . ($i === 0 ? 'is-pro' : 'is-con') .
				'"><div class="wk-arg-map__th">' . $i18n->message($domain, $lang, $heads[$i]) .
				'</div><div class="wk-arg-map__td">' . $body . '</div></div>';
		}
		return '<div class="wk-arg-map navigation-not-searchable">' . implode('', $columns) . '</div>';
	}

	/** Inspect the same typed serialization used by the frozen native contract.
	 * An empty list is legitimate; multiple or non-Text values are not certified.
	 * Do not infer the page kind from empty/nonempty lists.
	 */
	public static function inspect(array $properties): array {
		$observations = [];
		foreach (['fr', 'en'] as $lang) {
			$names = self::names($lang);
			$fields = [];
			foreach ($names as $key => $name) {
				$fields[$key] = $properties[$name] ?? [];
			}
			if (!array_filter($fields)) {
				continue;
			}
			$hasDebate = $fields['debate_number'] !== [];
			$hasArgument = $fields['arg_number'] !== [];
			$kind = $hasDebate === $hasArgument ? null : ($hasDebate ? 'debate' : 'argument');
			$bytes = static fn(array $values): int => array_sum(array_map(
				static fn(array $value): int => strlen($value[1]), $values));
			$listBytes = array_sum(array_map($bytes, array_intersect_key($fields,
				array_fill_keys(['pro_list', 'con_list', 'justifs_list', 'objs_list'], true))));
			$row = ['language' => $lang, 'kind' => $kind, 'map_bytes' => $bytes($fields['arg_map']),
				'list_bytes' => $listBytes];
			if ($kind === null) {
				$observations[] = $row + ['status' => 'unknown-or-mixed-kind'];
				continue;
			}
			if ($fields['arg_map'] === []) {
				$observations[] = $row + ['status' => 'missing-map'];
				continue;
			}
			$pair = $kind === 'debate' ? ['pro_list', 'con_list'] : ['justifs_list', 'objs_list'];
			$opposite = $kind === 'debate' ? ['justifs_list', 'objs_list'] : ['pro_list', 'con_list'];
			if ($fields[$opposite[0]] !== [] || $fields[$opposite[1]] !== []) {
				$observations[] = $row + ['status' => 'mixed-lists'];
				continue;
			}
			$selected = [$fields['arg_map'], $fields[$pair[0]], $fields[$pair[1]]];
			foreach ($selected as $values) {
				// TYPE_BLOB is 2 in the SMW typed snapshots.
				if (count($values) > 1 || ($values !== [] && $values[0][0] !== 2)) {
					$observations[] = $row + ['status' => 'multiple-or-nontext'];
					continue 2;
				}
			}
			$old = $selected[0][0][1];
			$new = self::reconstruct($lang, $kind, $selected[1][0][1] ?? '', $selected[2][0][1] ?? '');
			$observations[] = $row + ['status' => $new === $old ? 'exact' : 'different',
				'reconstructed_bytes' => strlen($new)];
		}
		return $observations;
	}

	/** Read only the seven relevant values per vocabulary, from one subject snapshot. */
	public static function snapshot(\SMW\SemanticData $data): array {
		$allowed = array_fill_keys([...array_values(self::names('fr')), ...array_values(self::names('en'))], true);
		$properties = [];
		foreach ($data->getProperties() as $property) {
			$key = $property->getKey();
			if (isset($allowed[$key])) {
				$properties[$key] = array_map(static fn($item): array =>
					[$item->getDIType(), $item->getSerialization()], $data->getPropertyValues($property));
			}
		}
		return $properties;
	}

	public static function sourceSignals(string $source): array {
		// A lexical inventory, not proof of execution or absence of dynamic references.
		$text = $source . "\n" . html_entity_decode(preg_replace('~<!--.*?-->~s', '', $source) ?? $source,
			ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace('_', ' ', $text);
		$patterns = [
			'map-property-fr' => "~Carte\s+des\s+arguments~iu",
			'map-property-en' => "~Argument\s+map~iu",
			'native-map-call' => '~#\s*argumentmap\s*:~iu',
			'legacy-map-module' => '~(?:#\s*invoke|module)\s*:\s*argumentmap\b~iu',
			'map-api' => '~wikidebatesargumentmap\b~iu'
		];
		$signals = [];
		foreach ($patterns as $key => $pattern) {
			$match = preg_match($pattern, $text);
			if ($match === false) {
				throw new RuntimeException('Invalid source scan');
			}
			if ($match === 1) {
				$signals[] = $key;
			}
		}
		return $signals;
	}

	public static function tally(array &$report, array $row): void {
		$status = $row['status'];
		$report['statuses'][$status] = ($report['statuses'][$status] ?? 0) + 1;
		foreach (['map_bytes', 'list_bytes'] as $key) {
			$report[$key] = ($report[$key] ?? 0) + $row[$key];
		}
		$report['observations'] = ($report['observations'] ?? 0) + 1;
	}
}
