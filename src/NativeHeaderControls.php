<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Html\Html;
use MediaWiki\Output\OutputPage;
use Skin;

/**
 * First stage: relocate existing rename, subject and category controls in final
 * Mustache data. Never modify ParserOutput, page titles, links or saved data.
 * The skin must explicitly opt in; old HTML and missing destinations keep the
 * original source and legacy client fallback. No second article tokenizer.
 */
final class NativeHeaderControls {
	public const PROPERTY = 'wikidebates-native-header-controls';
	public const IDS = [
		'bouton-renommer' => true,
		'bouton-modifier-sujet' => true,
		'bouton-modifier-categories' => true,
	];

	public static function supports(OutputPage $out, Skin $skin): bool {
		$data = $out->getProperty(Seo\Metadata::DATA_KEY);
		return method_exists($skin, 'wikidebatesNativeHeaderControls') &&
			$skin->wikidebatesNativeHeaderControls() &&
			$out->isArticle() && $out->getTitle()?->inNamespace(NS_MAIN) &&
			$skin->getContext()->getActionName() === 'view' &&
			!$skin->getRequest()->getRawVal('diff') &&
			is_array($data) && in_array($data['wd_kind'] ?? null, ['argument', 'debate'], true);
	}

	private static function attrs(array $node, array $changes): array {
		$attrs = $node['attrs'];
		foreach ($changes as $name => $value) {
			if ($value === null) { unset($attrs[$name]); }
			else { $attrs[$name] = $value; }
		}
		return $attrs;
	}

	/**
	 * Consume only the byte ranges and attribute updates already indexed by
	 * StaticTooltipMarkup. Ambiguous/malformed/non-native markers fail closed.
	 * @internal
	 */
	public static function capture(string $html, array $nodes, array $candidates, array $edits, array $changes): array {
		$result = [];
		foreach ($candidates as $id => $i) {
			if (!isset(self::IDS[$id]) || $i === null) { continue; }
			$n = $nodes[$i];
			if ($n['name'] !== 'span' || $n['blocked'] || $n['end'] === null ||
				!preg_match('/^\s*display:\s*none\s*;?\s*$/D', $n['attrs']['style'] ?? '')) { continue; }
			$links = [];
			$pending = $n['children'];
			$valid = true;
			while ($pending !== []) {
				$k = array_pop($pending);
				$child = $nodes[$k];
				if ($child['blocked'] || $child['end'] === null || !in_array($child['name'], ['span', 'a'], true)) {
					$valid = false;
					break;
				}
				if ($child['name'] === 'a') { $links[] = $k; }
				foreach ($child['children'] as $c) { $pending[] = $c; }
			}
			if (!$valid || count($links) !== 1) { continue; }
			$a = $nodes[$links[0]];
			$anchor = self::attrs($a, $changes[$links[0]] ?? []);
			$href = $anchor['href'] ?? '';
			// Only existing relative, same-site navigation links. No URL
			// synthesis and no permission query or external lookup.
			if ((!str_starts_with($href, '/') && !str_starts_with($href, './')) ||
				str_starts_with($href, '//') || preg_match('/[\x00-\x20\\\\]/', $href) ||
				trim($anchor['title'] ?? '') === '') { continue; }

			$source = substr($html, $n['start'], $n['end'] - $n['start']);
			// Edits are ordered right-to-left. Copy only edits entirely within
			// the candidate; overlapping edits cause the ordinary fallback.
			foreach ($edits as [$start, $length, $replacement]) {
				if ($start >= $n['end'] || $start + $length <= $n['start'] && $start < $n['start']) { continue; }
				if ($start < $n['start'] || $start + $length > $n['end']) {
					$valid = false;
					break;
				}
				$source = substr_replace($source, $replacement, $start - $n['start'], $length);
			}
			if (!$valid) { continue; }
			$attrs = self::attrs($n, $changes[$i] ?? []);
			$open = $attrs === $n['attrs'] ?
				substr($html, $n['start'], $n['openEnd'] - $n['start']) :
				'<span' . Html::expandAttributes($attrs) . '>';
			$end = substr($html, $n['endStart'], $n['end'] - $n['endStart']);
			if (!str_starts_with($source, $open) || !str_ends_with($source, $end)) { continue; }
			$inner = substr($source, strlen($open), strlen($source) - strlen($open) - strlen($end));
			$vectorInner = $inner;
			$mobileInner = $inner;
			if ($id === 'bouton-renommer') {
				// As in the historical skin adapter: Vector's icon has no
				// visible text; Minerva keeps its original label and spacing.
				if (trim($anchor['aria-label'] ?? '') === '') { continue; }
				$vectorInner = Html::rawElement('a', $anchor, '');
				if (!preg_match('/^\s/', $mobileInner)) { $mobileInner = ' ' . $mobileInner; }
			}
			$vector = $attrs;
			$mobile = $attrs;
			$vector['style'] = $id === 'bouton-modifier-sujet' ?
				'display: inline-flex; vertical-align: middle;' : 'display: inline;';
			$mobile['style'] = match ($id) {
				'bouton-renommer' => 'display: inline-flex;',
				'bouton-modifier-sujet' => 'float: right; display: inline;',
				default => 'display: inline;',
			};
			$result[$id] = [
				'source' => $source,
				'vector' => Html::rawElement('span', $vector, $vectorInner),
				'minerva' => Html::rawElement('span', $mobile, $mobileInner),
			];
		}
		return $result;
	}

	/** Called by opted-in skins after their normal template data is complete. */
	public static function apply(array $data, OutputPage $out, string $skin): array {
		$controls = $out->getProperty(self::PROPERTY);
		return is_array($controls) ? self::place($data, $controls, $skin) : $data;
	}

	/** @internal Pure placement in the final, already generated template fields. */
	public static function place(array $data, array $controls, string $skin): array {
		$mode = match ($skin) {
			'minerva' => 'minerva',
			'vector', 'vector-2022' => 'vector',
			default => null,
		};
		$body = $data['html-body-content'] ?? null;
		if ($mode === null || !is_string($body) || $controls === []) { return $data; }
		$remove = [];
		foreach (self::IDS as $id => $_) {
			$control = $controls[$id] ?? null;
			if (!is_array($control) || empty($control['source']) || empty($control[$mode]) ||
				substr_count($body, $control['source']) !== 1) { continue; }
			$markup = $control[$mode];
			$key = match ($id) {
				'bouton-renommer' => 'html-title-heading',
				'bouton-modifier-sujet' => $mode === 'minerva' ? 'html-minerva-tagline' : 'html-subtitle',
				'bouton-modifier-categories' => 'html-categories',
			};
			if (!array_key_exists($key, $data)) { continue; }
			$target = $data[$key];
			if ($id === 'bouton-renommer' && !empty($data['is-title-blank'])) { continue; }
			if ($id === 'bouton-modifier-sujet' && $mode === 'vector' && $target === null) { $target = ''; }
			if (!is_string($target) || str_contains($target, 'id="' . $id . '"')) { continue; }

			if ($id === 'bouton-modifier-categories') {
				$normal = strpos($target, 'id="mw-normal-catlinks"');
				if ($normal === false) { continue; }
				$end = strpos($target, '</li></ul>', $normal);
				// Core creates a flat list of category links. Use its last
				// item, never the hidden-category list or an invented portlet.
				if ($end === false) { continue; }
				$updated = substr_replace($target, $markup, $end, 0);
			} elseif ($id === 'bouton-modifier-sujet' && $mode === 'vector') {
				$updated = $target . $markup;
			} else {
				$close = $id === 'bouton-renommer' ? '</h1>' : '</div>';
				$trimmed = rtrim($target);
				if (!str_ends_with($trimmed, $close) ||
					($id === 'bouton-renommer' && !str_contains($target, 'id="firstHeading"')) ||
					($id === 'bouton-modifier-sujet' && !str_contains($target, 'class="tagline"'))) { continue; }
				$updated = substr_replace($target, $markup, strlen($trimmed) - strlen($close), 0);
			}
			$data[$key] = $updated;
			$remove[$control['source']] = '';
		}
		// Commit source removals only after a real destination was found.
		if ($remove !== []) { $data['html-body-content'] = strtr($body, $remove); }
		return $data;
	}
}
