<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Html\Html;
use Wikimedia\RemexHtml\HTMLData;
use Wikimedia\RemexHtml\Tokenizer\Tokenizer;

/**
 * Presentation-only enhancement of already sanitized MediaWiki HTML.
 * No parsing of wikitext, semantic reads, new link destinations or duplicated
 * reference bodies. Preserve the bytes of all markup outside the edited tags.
 */
final class StaticTooltipMarkup {
	private const MAX_HTML = 4194304;
	public const STYLES = 'ext.wikidebates.staticTooltips.styles';

	public static function enhance(string $html, ?string $language = null, ?array &$headerControls = null, bool $mobileSections = false): string {
		if ($headerControls !== null) { $headerControls = []; }
		if ($html === '' || strlen($html) > self::MAX_HTML ||
			!class_exists(Tokenizer::class) ||
			(!str_contains($html, 'data-wk-tooltip') && !str_contains($html, 'bouton-renommer') &&
			!str_contains($html, 'wk-help-tooltip') && !str_contains($html, 'cite_note-'))) {
			return $html;
		}
		try {
			$language ??= \MediaWiki\MediaWikiServices::getInstance()->getContentLanguage()->getCode();
			$index = new StaticTooltipIndex();
			$tokenizer = new Tokenizer($index, $html, [
				'ignoreErrors' => true, 'ignoreNulls' => true, 'skipPreprocess' => true
			]);
			$tokenizer->execute(['fragmentNamespace' => HTMLData::NS_HTML, 'fragmentName' => 'body']);
			$nodes = $index->nodes;
			$changes = [];
			$edits = [];
			$used = [];
			$notes = [];
			$references = [];
			$headerCandidates = [];
			foreach ($nodes as $i => $node) {
				$id = $node['attrs']['id'] ?? '';
				if ($headerControls !== null && isset(NativeHeaderControls::IDS[$id])) {
					$headerCandidates[$id] = array_key_exists($id, $headerCandidates) ? null : $i;
				}
				if ($id !== '') {
					$used[$id] = true;
				}
				if ($node['blocked'] || $node['end'] === null) {
					continue;
				}
				if ($node['name'] === 'li' && str_starts_with($id, 'cite_note-')) {
					// Ambiguous note IDs keep their original, ordinary links.
					$notes[$id] = array_key_exists($id, $notes) ? null : $i;
				}
				if ($node['name'] === 'sup' && self::hasClass($node, 'reference')) {
					$references[] = $i;
				}
			}
			$serial = 0;
			$prefix = 'wk-popover-' . substr(hash('sha256', $html), 0, 12) . '-';
			$newId = static function () use (&$serial, &$used, $prefix): string {
				do { $id = $prefix . ++$serial; } while (isset($used[$id]));
				$used[$id] = true;
				return $id;
			};
			$helpLabel = null;
			$renameLabel = null;
			foreach ($nodes as $i => $node) {
				if ($node['blocked'] || $node['end'] === null) { continue; }
				$id = $node['attrs']['id'] ?? '';
				if ($node['name'] === 'span' && ($id === 'bouton-renommer' ||
					$id === 'bouton-modifier-interlangue' || self::hasClass($node, 'wk-adddata-link'))) {
					$tooltip = trim($node['attrs']['data-wk-tooltip'] ?? '');
					if ($id === 'bouton-renommer') {
						$renameLabel ??= MessageCatalog::plainMessage('wk-rename-page', $language, 'Rename page');
						$tooltip = $renameLabel;
					}
					if ($tooltip !== '') {
						$links = self::descendants($nodes, $i, static fn($n) => $n['name'] === 'a' && $n['end'] !== null);
						if (count($links) === 1 && isset($nodes[$links[0]]['attrs']['href'])) {
							$link = $links[0];
							$changes[$link]['title'] = $tooltip;
							$changes[$link]['data-tooltip'] = $tooltip;
							// The pencil and rename icons can have no visible text.
							$label = trim(html_entity_decode(strip_tags(self::inner($html, $nodes[$link])),
								ENT_QUOTES | ENT_HTML5, 'UTF-8'));
							if ($id !== '' || trim(str_replace("\u{00a0}", ' ', $label)) === '') {
								$changes[$link]['aria-label'] = $tooltip;
							}
							$changes[$i]['data-wk-tooltip'] = null;
						}
					}
				}
				if (!self::hasClass($node, 'wk-help-tooltip')) { continue; }
				$panels = array_values(array_filter($node['children'],
					static fn($k) => self::hasClass($nodes[$k], 'wk-help-content')));
				if (count($panels) !== 1) { continue; }
				$panelId = $panels[0];
				$panel = $nodes[$panelId];
				if ($panel['end'] === null || isset($panel['attrs']['popover']) || isset($panel['attrs']['id']) ||
					self::descendants($nodes, $panelId, static fn($n) => self::hasClass($n, 'wk-help-tooltip'))) { continue; }
				// Don't create a nested button inside an existing interactive trigger.
				if (!in_array($node['name'], ['span', 'div'], true) ||
					self::hasInteractiveAncestor($nodes, $i) || self::hasHelpAncestor($nodes, $i)) { continue; }
				$others = array_values(array_diff($node['children'], [$panelId]));
				$before = substr($html, $node['openEnd'], $panel['start'] - $node['openEnd']);
				$after = substr($html, $panel['end'], $node['endStart'] - $panel['end']);
				$labelHtml = $before . $after;
				$label = trim(html_entity_decode(strip_tags($labelHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				$move = !self::hasClass($node, 'wk-help-icon') &&
					($label !== '' || str_contains($labelHtml, '<img')) &&
					self::phrasing($nodes, $others);
				$target = $newId();
				$helpLabel ??= MessageCatalog::plainMessage('wikidebates-help-tooltip', $language, 'Help');
				$attrs = ['type' => 'button', 'class' => 'wk-native-help-trigger' . ($move ? ' wk-native-help-label' : ''), 'popovertarget' => $target];
				if (!$move || $label === '') { $attrs['aria-label'] = $helpLabel; }
				$button = Html::rawElement('button', $attrs, $move ? $labelHtml : 'ⓘ');
				if ($move) {
					$edits[] = [$node['openEnd'], $panel['start'] - $node['openEnd'], $button];
					$edits[] = [$panel['end'], $node['endStart'] - $panel['end'], ''];
				} else {
					$edits[] = [$panel['start'], 0, $button];
				}
				$changes[$panelId] = ['id' => $target, 'popover' => 'auto', 'data-wk-popover' => 'help'];
			}
			// A single native popover uses the existing reference-text element,
			// not a second copy of the note. Ordinary Cite links remain as fallback.
			$targets = [];
			foreach ($references as $i) {
				$node = $nodes[$i];
				$links = array_values(array_filter($node['children'], static fn($k) => $nodes[$k]['name'] === 'a'));
				if (count($links) !== 1 || self::hasInteractiveAncestor($nodes, $i) ||
					self::hasClass($node, 'wk-native-cite-ready')) { continue; }
				$link = $links[0];
				$href = $nodes[$link]['attrs']['href'] ?? '';
				if (!str_starts_with($href, '#cite_note-') || $nodes[$link]['end'] === null ||
					!self::phrasing($nodes, $nodes[$link]['children'])) { continue; }
				$note = $notes[rawurldecode(substr($href, 1))] ?? null;
				if ($note === null) { continue; }
				if (!isset($targets[$note])) {
					$panels = array_values(array_filter($nodes[$note]['children'],
						static fn($k) => $nodes[$k]['name'] === 'span' && self::hasClass($nodes[$k], 'reference-text')));
					if (count($panels) !== 1) { continue; }
					$panelId = $panels[0];
					$panel = $nodes[$panelId];
					if ($panel['end'] === null || isset($panel['attrs']['id']) || isset($panel['attrs']['popover'])) { continue; }
					$targets[$note] = $newId();
					$changes[$panelId] = ['id' => $targets[$note], 'popover' => 'auto', 'data-wk-popover' => 'reference'];
				}
				$changes[$i]['class'] = trim(($node['attrs']['class'] ?? '') . ' wk-native-cite-ready');
				$changes[$link]['class'] = trim(($nodes[$link]['attrs']['class'] ?? '') . ' wk-native-cite-fallback');
				$edits[] = [$nodes[$link]['end'], 0, Html::rawElement('button', [
					'type' => 'button', 'class' => 'wk-native-cite-trigger', 'popovertarget' => $targets[$note]
				], self::inner($html, $nodes[$link]))];
			}
			if ($mobileSections) {
				NativeHeaderControls::prepareMobileSections($html, $nodes, $changes, $edits);
			}
			foreach ($changes as $i => $attrs) {
				$node = $nodes[$i];
				$updated = $node['attrs'];
				foreach ($attrs as $name => $value) {
					if ($value === null) { unset($updated[$name]); }
					else { $updated[$name] = $value; }
				}
				if ($updated !== $node['attrs']) {
					$edits[] = [$node['start'], $node['openEnd'] - $node['start'],
						'<' . $node['name'] . Html::expandAttributes($updated) . '>'];
				}
			}
			// Apply ranges from right to left; never reserialize the entire page.
			usort($edits, static fn($a, $b) => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);
			$boundary = strlen($html);
			$parts = [];
			foreach ($edits as [$start, $length, $replacement]) {
				if ($start + $length > $boundary) { return $html; }
				$parts[] = substr($html, $start + $length, $boundary - $start - $length);
				$parts[] = $replacement;
				$boundary = $start;
			}
			if ($headerControls !== null && $headerCandidates !== []) {
				$headerControls = NativeHeaderControls::capture($html, $nodes, $headerCandidates, $edits, $changes, $language);
			}
			if ($parts === []) { return $html; }
			$parts[] = substr($html, 0, $boundary);
			return implode('', array_reverse($parts));
		} catch (\Throwable $e) {
			// Ordinary links and visible help content remain usable.
			wfDebugLog('Wikidebates', 'Static HTML enhancement failed: ' . get_class($e));
			return $html;
		}
	}

	private static function hasClass(array $node, string $class): bool {
		return in_array($class, preg_split('/\s+/', trim($node['attrs']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), true);
	}

	private static function inner(string $html, array $node): string {
		return substr($html, $node['openEnd'], $node['endStart'] - $node['openEnd']);
	}

	private static function descendants(array &$nodes, int $i, callable $predicate): array {
		$result = [];
		$pending = $nodes[$i]['children'];
		while ($pending !== []) {
			$k = array_pop($pending);
			if ($nodes[$k]['blocked']) { continue; }
			if ($predicate($nodes[$k])) { $result[] = $k; }
			foreach ($nodes[$k]['children'] as $child) { $pending[] = $child; }
		}
		return $result;
	}

	private static function phrasing(array &$nodes, array $pending): bool {
		while ($pending !== []) {
			$n = $nodes[array_pop($pending)];
			if ($n['blocked'] || $n['end'] === null || !in_array($n['name'],
				['span','b','strong','i','em','img','small','sup','sub','br','s','u','code','wbr'], true) ||
				array_intersect_key($n['attrs'], array_fill_keys(['tabindex','contenteditable','role','id','popover'], true)) ||
				self::hasClass($n, 'wk-help-tooltip')) { return false; }
			foreach ($n['children'] as $child) { $pending[] = $child; }
		}
		return true;
	}

	private static function hasHelpAncestor(array &$nodes, int $i): bool {
		while (($i = $nodes[$i]['parent']) !== null) {
			if (self::hasClass($nodes[$i], 'wk-help-tooltip')) { return true; }
		}
		return false;
	}

	private static function hasInteractiveAncestor(array &$nodes, int $i): bool {
		while (($i = $nodes[$i]['parent']) !== null) {
			if (in_array($nodes[$i]['name'], ['a','button','label','summary','textarea','select'], true)) { return true; }
		}
		return false;
	}
}
