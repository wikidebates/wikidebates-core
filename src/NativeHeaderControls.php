<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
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
		'bouton-modifier-interlangue' => true,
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
	public static function capture(string $html, array $nodes, array $candidates, array $edits, array $changes, string $language = 'en'): array {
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
			if ($id === 'bouton-modifier-interlangue') {
				// Preserve the exact existing form URL and its accessible title.
				// Both skins consume this same request-local, validated anchor.
				$text = trim(html_entity_decode(strip_tags(substr($html, $a['openEnd'],
					$a['endStart'] - $a['openEnd'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				$text = trim(str_replace("\u{00a0}", ' ', $text));
				$vectorAnchor = $anchor;
				$vectorAnchor['id'] = 'modifier-langues-lien';
				$vectorAnchor['class'] = trim(($anchor['class'] ?? '') . ' interlanguage-edit-link wk-icon-before wk-icon-edit');
				$vectorAnchor['rel'] = 'nofollow';
				$vectorAnchor['aria-label'] = $anchor['title'];
				$result[$id] = [
					'source' => $source,
					'vector' => Html::rawElement('div', ['class' => 'modifier-langues'],
						Html::element('a', $vectorAnchor, $text !== '' ? $text :
							MessageCatalog::plainMessage('wk-edit', $language, 'Edit'))),
					'minerva' => [
						'name' => 'wk-interlanguage-edit',
						'components' => [[
							'tag-name' => 'a',
							'label' => MessageCatalog::plainMessage('wk-interlanguage-label', $language, 'Languages'),
							'classes' => 'menu__item--page-actions-overflow-wk-interlanguage-edit',
							'data-icon' => ['icon' => 'language'],
							'array-attributes' => [
								['key' => 'id', 'value' => 'modifier-langues-lien'],
								['key' => 'href', 'value' => $href],
								['key' => 'title', 'value' => $anchor['title']],
								['key' => 'aria-label', 'value' => $anchor['title']],
								['key' => 'data-tooltip', 'value' => $anchor['title']],
							],
						]],
					],
				];
				continue;
			}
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

	/**
	 * MobileFrontend gives .mw-headline role=button and uses the next
	 * SECTION as its toggle target. Move only the existing native H2
	 * editor outside that label, within the SAME heading, before its JS
	 * starts. The section, heading ID and other heading content remain
	 * intact. Use the already indexed byte ranges, not another parser.
	 */
	public static function prepareMobileSections(string $html, array $nodes, array &$changes, array &$edits): void {
		$has = static fn(array $n, string $class): bool =>
			in_array($class, preg_split('/\s+/', trim($n['attrs']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), true);
		foreach ($nodes as $i => $heading) {
			if ($heading['name'] !== 'h2' || $heading['blocked'] || $heading['end'] === null ||
				!$has($heading, 'section-heading') || !$has($heading, 'section-modifiable') ||
				$has($heading, 'wk-native-editable-section') || $heading['parent'] === null) { continue; }
			$siblings = $nodes[$heading['parent']]['children'];
			$position = array_search($i, $siblings, true);
			$section = $position !== false && isset($siblings[$position + 1]) ? $nodes[$siblings[$position + 1]] : null;
			if ($section === null || $section['name'] !== 'section' ||
				!preg_match('/^mf-section-(\d+)$/D', $section['attrs']['id'] ?? '', $sectionId)) { continue; }
			$labels = array_values(array_filter($heading['children'],
				static fn($k) => $nodes[$k]['name'] === 'span' && $has($nodes[$k], 'mw-headline')));
			if (count($labels) !== 1) { continue; }
			$label = $nodes[$labels[0]];
			$controls = array_values(array_filter($label['children'], static fn($k) =>
				$nodes[$k]['name'] === 'span' && $has($nodes[$k], 'wk-adddata-link') && $has($nodes[$k], 'bouton-modifier')));
			if (count($controls) !== 1) { continue; }
			$k = $controls[0];
			$control = $nodes[$k];
			if ($control['blocked'] || $control['end'] === null || count($control['children']) !== 1) { continue; }
			$a = $control['children'][0];
			$link = $nodes[$a];
			if ($link['name'] !== 'a' || $link['blocked'] || $link['end'] === null ||
				$link['children'] !== []) { continue; }
			$anchor = self::attrs($link, $changes[$a] ?? []);
			$href = $anchor['href'] ?? '';
			if ((!str_starts_with($href, '/') && !str_starts_with($href, './')) ||
				str_starts_with($href, '//') || preg_match('/[\x00-\x20\\\\]/', $href) ||
				trim($anchor['aria-label'] ?? '') === '') { continue; }
			$onclick = $heading['attrs']['onclick'] ?? null;
			if ($onclick !== null && $onclick !== 'mfTempOpenSection(' . $sectionId[1] . ')') { continue; }
			$overlap = false;
			foreach ($edits as [$start, $length]) {
				if ($start < $control['end'] && $start + $length >= $control['start']) {
					$overlap = true;
					break;
				}
			}
			if ($overlap) { continue; }
			$attrs = self::attrs($control, $changes[$k] ?? []);
			$attrs['class'] = trim(($attrs['class'] ?? '') . ' wk-native-section-editor');
			$inner = substr($html, $link['openEnd'], $link['endStart'] - $link['openEnd']);
			$markup = Html::rawElement('span', $attrs, Html::rawElement('a', $anchor, $inner));
			unset($changes[$k], $changes[$a]);
			$changes[$i]['class'] = trim(($heading['attrs']['class'] ?? '') . ' wk-native-editable-section');
			// MobileFrontend's exact interim inline handler predates its
			// runtime's link exclusion. Give it the same guard; do not
			// add an independent section-toggle script or event handler.
			if ($onclick !== null) {
				$changes[$i]['onclick'] = "if (!event.target.closest('a[href]')) { mfTempOpenSection(" .
					$sectionId[1] . "); }";
			}
			$edits[] = [$control['start'], $control['end'] - $control['start'], ''];
			$edits[] = [$heading['endStart'], 0, $markup];
		}
	}

	/** Called by opted-in skins after their normal template data is complete. */
	public static function apply(array $data, OutputPage $out, string $skin): array {
		$controls = $out->getProperty(self::PROPERTY);
		$registered = $out->getUser()->isRegistered();
		if (is_array($controls)) {
			$data = self::place($data, $controls, $skin, $registered);
		}
		if ($skin === 'vector' || $skin === 'vector-2022') {
			return is_array($controls) && $controls !== [] ? self::markComplete($data) : $data;
		}
		// The anonymous watchstar is a separate final toolbar link, not a
		// user-menu item. Preserve the native CTA and all real watch actions.
		if ($skin === 'minerva' && !empty($data['wk-native-menu-stage']) && !$registered &&
			is_array($data['data-minerva-page-actions'] ?? null)) {
			$data['data-minerva-page-actions'] = GenericAuthNavigation::forMinervaPageActions(
				$data['data-minerva-page-actions'], $out->getContext()->getSkin()
			);
		}
		if ($skin !== 'minerva' || empty($data['wk-native-menu-stage']) || !$registered ||
			!$out->isArticle() || $out->getContext()->getActionName() !== 'view' ||
			$out->getRequest()->getRawVal('diff') ||
			!ExtensionRegistry::getInstance()->isLoaded('PageForms Wikidebates')) {
			return $data;
		}
		$title = $out->getTitle();
		if ($title === null) { return $data; }
		$metadata = $out->getProperty(Seo\Metadata::DATA_KEY);
		$kind = $title->inNamespace(NS_USER) ? 'user' :
			($title->inNamespace(NS_MAIN) && is_array($metadata) ? ($metadata['wd_kind'] ?? '') : '');
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$form = self::fullEditForm($kind, $language);
		if ($form === null) { return $data; }
		// Native PageForms title/alias generation, not a French substring
		// replacement. No form existence query or content read.
		$url = SpecialPage::getTitleFor('FormEdit', $form . '/' . $title->getPrefixedDBkey())->getLocalURL();
		$data = self::placeMinervaEdit($data, $url, $kind !== 'user');
		foreach ($data['data-minerva-page-actions']['toolbar'] ?? [] as $item) {
			foreach ($item['components'] ?? [] as $component) {
				$attrs = array_column($component['array-attributes'] ?? [], 'value', 'key');
				if (($attrs['id'] ?? '') === 'wk-ca-form-edit') {
					return self::markComplete($data);
				}
			}
		}
		return $data;
	}

	/** @internal Pure placement in the final, already generated template fields. */
	public static function place(array $data, array $controls, string $skin, bool $registered = false): array {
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
			if ($id === 'bouton-modifier-interlangue') {
				if ($mode === 'vector') {
					$dropdown = $data['data-lang-dropdown'] ?? null;
					// The modern skin explicitly declares a single rendered
					// template slot. Never consume a source for an absent menu.
					if (!is_array($dropdown) || empty($dropdown['wk-native-language-slot']) ||
						!empty($dropdown['html-wk-language-editor'])) { continue; }
					$data['data-lang-dropdown']['html-wk-language-editor'] = $markup;
				} else {
					$menu = $data['data-minerva-page-actions']['overflowMenu'] ?? null;
					if (!$registered || empty($data['wk-native-menu-stage']) ||
						!is_array($menu) || ($menu['listID'] ?? '') !== 'p-tb' ||
						!is_array($menu['items'] ?? null)) { continue; }
					if (in_array('wk-interlanguage-edit', array_column($menu['items'], 'name'), true)) { continue; }
					$data['data-minerva-page-actions']['overflowMenu']['items'][] = $markup;
				}
				$remove[$control['source']] = '';
				continue;
			}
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
	/**
	 * Explicit final-output signal. Old full-page caches and partially
	 * placed pages never get this attribute, so their existing client
	 * fallback still loads. Do not infer completion from page metadata.
	 * @internal
	 */
	public static function markComplete(array $data): array {
		$body = $data['html-body-content'] ?? null;
		$heading = $data['html-title-heading'] ?? null;
		if (!is_string($body) || !is_string($heading) ||
			str_contains($heading, 'data-wk-native-header-ready')) { return $data; }
		foreach (self::IDS as $id => $_) {
			if (str_contains($body, $id)) { return $data; }
		}
		$data['html-title-heading'] = preg_replace(
			'/^<h1\b(?=[^>]*\bid="firstHeading")/',
			'<h1 data-wk-native-header-ready="1"', $heading, 1
		) ?? $heading;
		return $data;
	}

	/** Full form names checked against the FR/EN technical form schema fixture. */
	public static function fullEditForm(string $kind, string $language): ?string {
		return match ($kind) {
			'debate' => $language === 'fr' ? 'Débat' : 'Debate',
			'argument' => 'Argument',
			'user' => MessageCatalog::siteNames($language, ['wk-form-user-page'])['wk-form-user-page'] ?? null,
			default => null,
		};
	}

	/** @internal Preserve only the edit action that Minerva actually offered. */
	public static function placeMinervaEdit(array $data, string $url, bool $article): array {
		$menu = $data['data-minerva-page-actions'] ?? null;
		if (!is_array($menu) || !is_array($menu['toolbar'] ?? null)) { return $data; }
		foreach ($menu['toolbar'] as &$item) {
			if (($item['name'] ?? '') !== 'page-actions-edit' || !is_array($item['components'] ?? null)) { continue; }
			foreach ($item['components'] as &$component) {
				if (!is_array($component['array-attributes'] ?? null)) { continue; }
				$attributes = array_column($component['array-attributes'], 'value', 'key');
				if (($attributes['id'] ?? '') !== 'ca-edit' || empty($attributes['href'])) { continue; }
				// MobileFrontend binds #ca-edit and appends section=0.
				// Use a dedicated ID, keeping the native toolbar/icon/layout,
				// but letting this real form URL navigate like any other link.
				$attributes['id'] = 'wk-ca-form-edit';
				$attributes['href'] = $url;
				unset($attributes['data-mw']);
				$attributes['data-wk-native-edit'] = '1';
				$component['array-attributes'] = [];
				foreach ($attributes as $key => $value) {
					$component['array-attributes'][] = ['key' => $key, 'value' => $value];
				}
				$component['classes'] = trim(preg_replace('/(?:^|\s)edit-page(?=\s|$)/', '', $component['classes'] ?? ''));
			}
			unset($component);
		}
		unset($item);
		if ($article && is_array($menu['overflowMenu']['items'] ?? null)) {
			foreach ($menu['overflowMenu']['items'] as &$item) {
				if (($item['name'] ?? '') !== 'page-actions-overflow-editfull') { continue; }
				foreach ($item['components'] as &$component) {
					if (($component['data-icon']['icon'] ?? '') === 'edit') {
						$component['data-icon']['icon'] = 'wikicode';
					}
				}
				unset($component);
			}
			unset($item);
		}
		$data['data-minerva-page-actions'] = $menu;
		return $data;
	}
}
