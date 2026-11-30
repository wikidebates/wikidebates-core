<?php
namespace MediaWiki\Extension\DebatePHP;

/** Shared warning-label resolution. Localized labels and aliases map to canonical keys. */
trait WarningLabels {
	/** @param list<string> $keys @return array<string, string> */
	protected function buildSummaryLabelLookup($lang = null, array $keys = []): array {
		$lookup = [];
		foreach ($keys as $key) {
			$label = trim($this->subMsg($lang, $key . '_label'), NativeText::ASCII_WHITESPACE);
			if ($label !== '') {
				$lookup[$label] = $key;
			}
		}
		return $lookup;
	}

	/** @param list<string> $keys @return array<string, string> */
	protected function buildBannerLabelLookup($lang = null, array $keys = []): array {
		$lookup = [];
		foreach ($keys as $key) {
			$label = trim($this->bannerMsg($lang, $key . '_label'), NativeText::ASCII_WHITESPACE);
			if ($label !== '') {
				$lookup[$label] = $key;
			}
		}
		return $lookup;
	}

	/** Subsection warnings also accept aliases and exact canonical keys. */
	protected function resolveKeyFromLookup($raw = null, array $lookup = [], array $allowedKeys = [], array $aliases = []): string {
		$raw = trim(NativeText::field($raw), NativeText::ASCII_WHITESPACE);
		if ($raw === '') {
			return '';
		}
		$key = $lookup[$raw] ?? '';
		if ($key !== '') {
			return $key;
		}
		if (isset($aliases[$raw])) {
			return $aliases[$raw];
		}
		return in_array($raw, $allowedKeys, true) ? $raw : '';
	}

	/** Page-level banners accept localized labels only. */
	protected function resolveBannerKeyFromLookup($raw = null, array $lookup = []): string {
		$raw = trim(NativeText::field($raw), NativeText::ASCII_WHITESPACE);
		return $raw === '' ? '' : ($lookup[$raw] ?? '');
	}

	protected function renderSubsectionBanner($pv = null, $lang = null, $key = null, ?array $opts = null, ?array &$cats = null) {
		$key = NativeText::field($key);
		if (($key === '')) {
			return '';
		}
		$isReorg = (($opts['reorg'] ?? false) === true);
		$linkHtml = '';
		$title = '';
		$text = '';
		if ($isReorg) {
			$formName = NativeText::field($opts['form'] ?? null);
			$tooltip = NativeText::field($opts['tooltip'] ?? null);
			$linkLabel = NativeText::field($opts['link_label'] ?? null);
			if (($linkLabel === '')) {
				$linkLabel = $this->L($lang, 'text', 'reorganize_link_label');
			}
			if (($formName !== '')) {
				$linkHtml = $this->addDataLink($formName, $pv['rawTitle'], $linkLabel, $tooltip);
			}
		}
		if (($isReorg && ($linkHtml !== ''))) {
			$title = $this->subMsg($lang, ($key . '_title'));
			$title = trim(NativeText::field($title), NativeText::ASCII_WHITESPACE);
			if (($title !== '')) {
				$title = ($title . '&nbsp;' . $linkHtml);
			}
			else {
				$title = $linkHtml;
			}
		}
		else {
			$title = $this->subMsg($lang, ($key . '_title'), $pv['rawTitle']);
		}
		$text = $this->subMsg($lang, ($key . '_text'), $pv['rawTitle']);
		if ((($title === '') && ($text === ''))) {
			return '';
		}
		$html = ('<div class="bandeau-avertissement wk-icon-before wk-icon-sensible">' . $title . '<span class="smw-highlighter smwttinline wk-icon-before wk-icon-help mw-no-invert" data-state="inline">' . '<div class="smwttcontent">' . $text . '</div>' . '</span>' . '</div>');
		$cat = $this->subMsg($lang, ($key . '_category'));
		if ($cats !== null && $cat !== '') {
			$cats[] = ('[[Category:' . $cat . ']]');
		}
		return $html;
	}

	protected function renderReferenceItemBanners($itemWarnings = null, $pv = null, $lang = null, ?array &$cats = null, ?array &$out = null) {
		$warnsRef = trim(NativeText::field($itemWarnings), NativeText::ASCII_WHITESPACE);
		if (($warnsRef === '')) {
			return null;
		}
		$lookup = $this->buildSummaryLabelLookup($lang, $this->REFERENCE_WARNING_BANNER_KEYS);
		foreach ($this->csvValues($warnsRef, ',') as $_ => $x) {
			$key = $this->resolveKeyFromLookup($x, $lookup, $this->REFERENCE_WARNING_BANNER_KEYS);
			if (($key !== '')) {
				$fragment = $this->renderSubsectionBanner($pv, $lang, $key, null, $cats);
				if ($fragment !== null) { $out[] = $fragment; }
			}
		}
	}

	protected function renderMetaWarningHtml(array $params = []) {
		$color = NativeText::field($params['color'] ?? null);
		$icon = NativeText::field($params['icon'] ?? null);
		$title = NativeText::field($params['title'] ?? null);
		$text = NativeText::field($params['text'] ?? null);
		return ('<div class="bandeau bandeau-' . $color . ' wk-icon-before ' . $icon . ' navigation-not-searchable">' . '<div class="bandeau-titre">' . $title . '</div>' . '<div class="bandeau-texte">' . $text . '</div>' . '</div>');
	}

	protected function renderBannerByKey($pv = null, $lang = null, $key = null, ?array &$cats = null) {
		$key = NativeText::field($key);
		if (($key === '')) {
			return '';
		}
		$color = $this->bannerMsg($lang, ($key . '_color'));
		$icon = $this->bannerMsg($lang, ($key . '_icon'));
		$title = $this->bannerMsg($lang, ($key . '_title'), $pv['rawTitle']);
		$text = $this->bannerMsg($lang, ($key . '_text'), $pv['rawTitle']);
		if ((((($color === '') && ($icon === '')) && ($title === '')) && ($text === ''))) {
			return '';
		}
		$html = $this->renderMetaWarningHtml(['color' => $color, 'icon' => $icon, 'title' => $title, 'text' => $text]);
		$cat = $this->bannerMsg($lang, ($key . '_category'));
		if ($cats !== null && $cat !== '') {
			$cats[] = ('[[Category:' . $cat . ']]');
		}
		return $html;
	}
}
