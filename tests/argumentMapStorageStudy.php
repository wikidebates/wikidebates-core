<?php

use MediaWiki\Extension\DebatePHP\ArgumentMapMarkup;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\SerializedData;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;

/** Diagnostic only: quantify whether the stored full map is derivable. */
final class ArgumentMapStorageStudy {
	private static function names(string $lang): array {
		$i18n = I18n::bundled();
		$names = [];
		foreach (['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'] as $key) {
			$names[$key] = str_replace(' ', '_', $i18n->message('ArgumentMap.props', $lang, $key));
		}
		$names['debate_name'] = str_replace(' ', '_', $i18n->message('Debate.props', $lang, 'debate_name'));
		$names['arg_page_name'] = str_replace(' ', '_', $i18n->message('Argument.props', $lang, 'arg_page_name'));
		return $names;
	}

	/** The producer's original wrapper, link spelling, whitespace and empty messages. */
	public static function reconstruct(string $lang, string $kind, string $left, string $right): string {
		$bodies = [];
		foreach ([$left, $right] as $list) {
			$cards = [];
			foreach (SerializedData::mapItems($list, $kind === 'debate' ? '-;-' : '⟭') as $item) {
				$cards[] = ArgumentMapMarkup::card('[[' . $item['page'] . '|' . $item['title'] . ']]');
			}
			$bodies[] = implode("\n", $cards);
		}
		return self::compose($lang, $kind, $bodies);
	}

	public static function compose(string $lang, string $kind, array $bodies): string {
		$debate = $kind === 'debate';
		$i18n = I18n::bundled();
		$domain = $debate ? 'Debate.text' : 'Argument.text';
		$heads = $debate ? ['arg_map_pro_label', 'arg_map_con_label'] : ['justifications_title', 'objections_title'];
		$empty = $debate ? ['none_pro_args_msg_short', 'none_con_args_msg_short'] :
			['none_justifications_short_msg', 'none_objections_short_msg'];
		$emptyClass = $debate ? 'carte-vide' : 'argument-title--map carte-vide';
		$columns = [];
		foreach ($bodies as $i => $body) {
			if ($body === '') {
				$body = '<div class="' . $emptyClass . '">' . $i18n->message($domain, $lang, $empty[$i]) . '</div>';
			}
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
			// The retained page name alone is not residual map storage.
			if (!array_filter(array_intersect_key($fields,
				array_fill_keys(['arg_map', 'pro_list', 'con_list', 'justifs_list', 'objs_list'], true)))) {
				continue;
			}
			$hasDebate = $fields['debate_name'] !== [];
			$hasArgument = $fields['arg_page_name'] !== [];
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


	/** Diagnostic only: a literal projection, never execute wiki templates.
	 * The actual template definitions must be verified before adoption.
	 */
	public static function fromSource(string $source, string $contentLanguage): array {
		$source = str_replace(["\r\n", "\r"], "\n", $source);
		$roots = TemplateSyntax::templates($source);
		if (count($roots) !== 1) {
			return ['status' => 'multiple-or-unparsed-root'];
		}
		$root = $roots[0];
		$name = mb_strtolower(str_replace('_', ' ', trim($root['name'])));
		$kind = match ($name) {
			'argument', '#argument:render' => 'argument',
			'débat', 'debate', '#debate:render' => 'debate',
			default => null
		};
		if ($kind === null) {
			return ['status' => 'unknown-root'];
		}
		$fields = self::namedFields($root);
		if ($fields === null) {
			return ['status' => 'ambiguous-parameters'];
		}
		$langArgs = str_starts_with($name, '#') ? array_filter(
			array_intersect_key($fields, ['lang' => true, 'language' => true]),
			static fn(string $value): bool => $value !== '') : [];
		foreach ($langArgs as $value) {
			if (!preg_match('/^[a-zA-Z]+(?:-[a-zA-Z0-9]+)*$/D', $value)) {
				return ['status' => 'dynamic-language'];
			}
		}
		$lang = I18n::bundled()->language($langArgs, $contentLanguage);
		if ($kind === 'argument') {
			$keys = ['justifications', 'objections'];
			$children = [['justification'], ['objection']];
		} elseif ($name === 'débat') {
			$keys = ['arguments-pour', 'arguments-contre'];
			$children = [['argument pour'], ['argument contre']];
		} else {
			$keys = ['pro-arguments', 'con-arguments'];
			$children = [['pro argument', 'argument pour'], ['con argument', 'argument contre']];
		}
		$lists = [];
		foreach ($keys as $i => $key) {
			$items = self::literalItems($fields[$key] ?? '', $children[$i], $kind === 'argument');
			if ($items === null) {
				return ['status' => 'dynamic-or-unrecognized-list', 'field' => $key];
			}
			$lists[] = implode($kind === 'debate' ? ' -;- ' : '⟭', array_map(
				static fn(array $item): string => SerializedData::mapItem($item['page'], $item['title']), $items));
		}
		return ['status' => 'candidate', 'kind' => $kind, 'language' => $lang,
			'left' => $lists[0], 'right' => $lists[1],
			'map' => self::reconstruct($lang, $kind, $lists[0], $lists[1])];
	}

	private static function namedFields(array $template): ?array {
		$fields = [];
		foreach (array_slice($template['parts'], 1) as $part) {
			$equal = TemplateSyntax::equalsOffset($part);
			if ($equal === null) {
				return null;
			}
			$key = trim(substr($part, 0, $equal));
			if ($key === '' || strpbrk($key, '{}<>[]') !== false) {
				return null;
			}
			$fields[$key] = trim(substr($part, $equal + 1));
		}
		return $fields;
	}

	private static function literalItems(string $value, array $allowed, bool $argument): ?array {
		if (!str_contains($value, '{{') && !str_contains($value, '<')) {
			return SerializedData::argumentItems($value, $argument);
		}
		$templates = TemplateSyntax::templates($value);
		if (!$templates) {
			return null;
		}
		$expanded = '';
		$offset = 0;
		foreach ($templates as $template) {
			if (trim(substr($value, $offset, $template['start'] - $offset)) !== '') {
				return null;
			}
			$name = mb_strtolower(str_replace('_', ' ', trim($template['name'])));
			$fields = self::namedFields($template);
			if (!in_array($name, $allowed, true) || $fields === null ||
				array_diff(array_keys($fields), ['page', 'titre-affiché', 'displayed-title', 'avertissements', 'warnings'])) {
				return null;
			}
			if ((isset($fields['titre-affiché']) && isset($fields['displayed-title'])) ||
				(isset($fields['avertissements']) && isset($fields['warnings']))) {
				return null;
			}
			foreach ($fields as $field) {
				if (strpbrk($field, '{}<>') !== false || str_contains($field, '⟬') || str_contains($field, '⟭')) {
					return null;
				}
			}
			$expanded .= ($fields['page'] ?? '') . '⟬' .
				($fields['titre-affiché'] ?? $fields['displayed-title'] ?? '') . '⟬' .
				($fields['avertissements'] ?? $fields['warnings'] ?? '') . '⟭';
			$offset = $template['end'];
		}
		if (trim(substr($value, $offset)) !== '') {
			return null;
		}
		return SerializedData::argumentItems($expanded, $argument);
	}

	/** SMW is only the independent oracle, not the source of the candidate. */
	public static function compareSource(array $properties, array $candidate, array $observation): string {
		if ($candidate['status'] !== 'candidate') {
			return $candidate['status'];
		}
		if ($candidate['kind'] !== $observation['kind'] || $candidate['language'] !== $observation['language']) {
			return 'kind-or-language-mismatch';
		}
		$names = self::names($candidate['language']);
		$pair = $candidate['kind'] === 'debate' ? ['pro_list', 'con_list'] : ['justifs_list', 'objs_list'];
		foreach (['arg_map' => 'map', $pair[0] => 'left', $pair[1] => 'right'] as $key => $field) {
			$values = $properties[$names[$key]] ?? [];
			if (count($values) > 1 || ($values !== [] && $values[0][0] !== 2)) {
				return 'multiple-or-nontext';
			}
			if (($values[0][1] ?? '') !== $candidate[$field]) {
				return 'different-' . $field;
			}
		}
		return 'exact';
	}

	/**
	 * Native storage is an ordered list, not the historical serialized string.
	 * Require exact full-map markup and identical decoded items in both columns.
	 * Keep byte-exact and equivalent results distinct in audit reports.
	 */
	public static function compareNative(array $properties, array $candidate, array $observation): string {
		$status = self::compareSource($properties, $candidate, $observation);
		if (!in_array($status, ['different-left', 'different-right'], true) ||
			$observation['status'] !== 'exact') {
			return $status;
		}
		$fields = self::differences($properties, $candidate, $observation);
		foreach (['left', 'right'] as $side) {
			if ($fields[$side]['status'] !== 'exact' && ($fields[$side]['same_ordered_items'] ?? false) !== true) {
				return $status;
			}
		}
		return 'equivalent-ordered-items';
	}

	/** Compare every field, not just the first mismatch. Bounded Unicode-safe diagnostic. */
	public static function differences(array $properties, array $candidate, array $observation): array {
		if ($candidate['status'] !== 'candidate' || $candidate['kind'] !== $observation['kind'] ||
			$candidate['language'] !== $observation['language']) {
			return [];
		}
		$names = self::names($candidate['language']);
		$pair = $candidate['kind'] === 'debate' ? ['pro_list', 'con_list'] : ['justifs_list', 'objs_list'];
		$result = [];
		foreach (['arg_map' => 'map', $pair[0] => 'left', $pair[1] => 'right'] as $key => $field) {
			$values = $properties[$names[$key]] ?? [];
			if (count($values) > 1 || ($values !== [] && $values[0][0] !== 2)) {
				$result[$field] = ['status' => 'multiple-or-nontext'];
				continue;
			}
			$stored = $values[0][1] ?? '';
			$current = $candidate[$field];
			if ($stored === $current) {
				$result[$field] = ['status' => 'exact'];
				continue;
			}
			$a = mb_str_split($stored, 1, 'UTF-8');
			$b = mb_str_split($current, 1, 'UTF-8');
			$offset = 0;
			$length = min(count($a), count($b));
			while ($offset < $length && $a[$offset] === $b[$offset]) {
				$offset++;
			}
			$start = max(0, $offset - 80);
			$result[$field] = [
				'status' => 'different', 'stored_bytes' => strlen($stored),
				'native_bytes' => strlen($current), 'first_difference_character' => $offset,
				'context_start_character' => $start,
				'stored_context' => implode('', array_slice($a, $start, 320)),
				'native_context' => implode('', array_slice($b, $start, 320))
			];
			if ($field !== 'map') {
				$separator = $candidate['kind'] === 'debate' ? '-;-' : '⟭';
				$oldItems = iterator_to_array(SerializedData::mapItems($stored, $separator));
				$newItems = iterator_to_array(SerializedData::mapItems($current, $separator));
				$result[$field]['stored_items'] = count($oldItems);
				$result[$field]['native_items'] = count($newItems);
				$result[$field]['same_ordered_items'] = $oldItems === $newItems;
			}
		}
		return $result;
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
			'lists-fr' => '~Liste\s+des\s+(?:arguments\s+(?:pour|contre)|justifications|objections)\b~iu',
			'lists-en' => '~(?:Pro|Con|Justification|Objection)\s+list\b~iu',
			'native-map-call' => '~#\s*argumentmap\s*:~iu',
			'legacy-map-module' => '~(?:#\s*invoke|module)\s*:\s*argumentmap\b~iu',
			'map-api' => '~wikidebatesargumentmap\b~iu',
			'legacy-template-fr' => "~\{\{\s*(?:(?:safe)?subst\s*:\s*)?(?:(?:Modèle|Template)\s*:\s*)?(?:Résultat\s+de\s+recherche|Débat\s+répertorié|Carte\s+des\s+arguments|Survol\s+de\s+carte\s+des\s+arguments|Contenu\s+d['’]argument(?:\s+à\s+évaluer)?)\s*(?=[|}])~iu",
			'legacy-template-en' => '~\{\{\s*(?:(?:safe)?subst\s*:\s*)?(?:Template\s*:\s*)?(?:Argument\s+map\s+hover|Argument\s+content)\s*(?=[|}])~iu',
			'legacy-hover-markup' => '~\b(?:wk-tpl-hover-map|hover-link)\b~iu'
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
