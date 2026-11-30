<?php

namespace MediaWiki\Extension\DebatePHP;

/**
 * Identical helpers for both native renderers. The concrete renderer owns its
 * language, context and render lifetime; shared decoding stays invocation-local.
 */
trait RendererSupport {
	private ?DecodedReferences $decodedReferences = null;
	private ?RenderData $renderData = null;

	protected function anchorId($s = null) {
		return NativeText::anchorId($s);
	}

	protected function normalizeTooltipText($s = null) {
		return NativeText::tooltip($s);
	}

	protected function escapeAttr($s = null) {
		return NativeText::attribute($s);
	}

	protected function nativeReferenceValues(string $format, ?string $raw): array {
		return ($this->decodedReferences ??= new DecodedReferences)->values($format, $raw);
	}

	/** Native one-based JSON lists; JsonData preserves the serialization contract. */
	protected function wkBuildNodesFromNativeItems(array $items, callable $builder): array {
		$out = [];
		foreach ($items as $item) {
			$node = $builder($item);
			if ($node === null) {
				continue;
			}
			$node = SchemaData::reference($node, $this->context);
			if (trim((string)($node['name'] ?? '')) !== '') {
				$out[count($out) + 1] = $node;
			}
		}
		return $out;
	}

	protected function csvValues(?string $text, ?string $separator = null): array {
		return ($this->renderData ??= new RenderData)->csvValues($text, $separator);
	}

	protected function wkSplit2($s = null, $sep = null) {
		return NativeText::splitOnce($s, $sep);
	}

	protected function listBreaker() {
		return '

<!--__WD_LIST_BREAK__-->';
	}

	protected function buildSeoKeywords($args = null, $lang = null) {
		return NativeText::seoKeywords(
			$this->csvValues(($args['keywords'] ?? null), ','),
			$this->csvValues(($args['sections'] ?? null), ',')
		);
	}

	protected function wkBuildWikiUrl($lang = null, $prefixKey = null, $labelKey = null) {
		return ($this->L($lang, 'urls', 'wiki_base') . $this->context->uriEncode(($this->L($lang, 'urls', $prefixKey) . $this->L($lang, 'urls', $labelKey)), 'WIKI'));
	}

	protected function wkBuildWikiUrlFromText($lang = null, $prefixKey = null, $text = null) {
		$text = trim(NativeText::field($text), NativeText::ASCII_WHITESPACE);
		if (($text === '')) {
			return '';
		}
		return ($this->L($lang, 'urls', 'wiki_base') . $this->context->uriEncode(($this->L($lang, 'urls', $prefixKey) . $text), 'WIKI'));
	}

	protected function wkBuildWebsiteNode($lang = null) {
		$homeUrl = $this->L($lang, 'urls', 'home');
		$siteName = $this->L($lang, 'seo', 'site_name');
		return ['@type' => 'WebSite', '@id' => ($homeUrl . '#website'), 'url' => $homeUrl, 'name' => $siteName];
	}

	protected function wkBuildOrganizationNode($lang = null) {
		$homeUrl = $this->L($lang, 'urls', 'home');
		$siteName = $this->L($lang, 'seo', 'site_name');
		return ['@type' => 'Organization', '@id' => ($homeUrl . '#organization'), 'name' => $siteName, 'url' => $homeUrl];
	}

	protected function wkBuildKeywords($args = null, $lang = null) {
		$out = [];
		$sections = $this->csvValues(($args['sections'] ?? ''), ',');
		$termSetId = $this->wkBuildWikiUrl($lang, 'category_prefix', 'sections_label');
		$stop3 = count($sections);
		for ($i = 1; $i <= $stop3; $i++) {
			if (($i > 4)) {
				break;
			}
			$section = trim(NativeText::field($sections[$i]), NativeText::ASCII_WHITESPACE);
			if (($section !== '')) {
				$out[count($out) + 1] = ['@type' => 'DefinedTerm', '@id' => $this->wkBuildWikiUrlFromText($lang, 'category_prefix', $section), 'name' => $section, 'inDefinedTermSet' => ['@id' => $termSetId]];
			}
		}
		return $out;
	}

	protected function wkBuildClaimCitationsFromBibliography($raw = null) {
		$raw = trim(NativeText::field($raw), NativeText::ASCII_WHITESPACE);
		if (($raw === '')) {
			return [];
		}
		$items = $this->nativeReferenceValues('bibliography', $raw);
		return $this->wkBuildNodesFromNativeItems($items, function($item = null) {
		$authors = $item['authors'];
		$article = $item['article'];
		$work = $item['work'];
		$volume = $item['volume'];
		$number = $item['number'];
		$publisher = $item['publisher'];
		$date = $item['date'];
		$link = $item['link'];
		$node = null;
		if (((($number !== '') && ($article !== '')) && ($work !== ''))) {
			$node = ['@type' => 'Article', 'name' => $article, 'isPartOf' => ['@type' => 'Periodical', 'name' => $work]];
			if (($volume !== '')) {
				$node['volumeNumber'] = $volume;
			}
			$node['issueNumber'] = $number;
		}
		else {
			if ((($publisher !== '') && ($work !== ''))) {
				$node = ['@type' => 'Book', 'name' => $work];
				if (($article !== '')) {
					$node['description'] = $article;
				}
				if (($volume !== '')) {
					$node['volumeNumber'] = $volume;
				}
				if (($number !== '')) {
					$node['issueNumber'] = $number;
				}
			}
			else {
				if ((($link !== '') && ($article !== ''))) {
					$node = ['@type' => 'WebPage', 'name' => $article];
					if (($work !== '')) {
						$node['isPartOf'] = ['@type' => 'WebSite', 'name' => $work];
					}
				}
			}
		}
		if ($node === null) {
			if ($article === '' && $work === '') {
				return null;
			}
			$node = ['@type' => 'CreativeWork', 'name' => $article !== '' ? $article : $work];
			if ($article !== '' && $work !== '') {
				$node['isPartOf'] = ['@type' => 'CreativeWork', 'name' => $work];
			}
			// Preserve ambiguous volume/number as literal identifiers.
			$identifiers = [];
			foreach (['volume' => $volume, 'number' => $number] as $key => $value) {
				if ($value !== '') {
					$identifiers[count($identifiers) + 1] = [
						'@type' => 'PropertyValue', 'propertyID' => $key, 'value' => $value
					];
				}
			}
			if ($identifiers !== []) {
				$node['identifier'] = $identifiers;
			}
		}
		$authorValue = $this->wkBuildQuoteAuthorValue($authors);
		if ($authorValue !== null) {
			$node['author'] = $authorValue;
		}
		if (($publisher !== '')) {
			$node['publisher'] = ['@type' => 'Organization', 'name' => $publisher];
		}
		if (($date !== '')) {
			$node['datePublished'] = $date;
		}
		if (($link !== '')) {
			$node['url'] = $link;
		}
		return $node;
		});
	}

	protected function wkBuildClaimCitationsFromWebliography($raw = null) {
		$raw = trim(NativeText::field($raw), NativeText::ASCII_WHITESPACE);
		if (($raw === '')) {
			return [];
		}
		$items = $this->nativeReferenceValues('webliography', $raw);
		return $this->wkBuildNodesFromNativeItems($items, function($item = null) {
		$page = $item['page'];
		$site = $item['site'];
		$link = $item['link'];
		$date = $item['date'];
		if ($page === '' && $site === '') {
			return null;
		}
		$node = ['@type' => 'WebPage', 'name' => $page !== '' ? $page : $site];
		if ($link !== '') {
			$node['url'] = $link;
		}
		if ($page !== '' && $site !== '') {
			$node['isPartOf'] = ['@type' => 'WebSite', 'name' => $site];
		}
		if (($date !== '')) {
			$node['datePublished'] = $date;
		}
		return $node;
		});
	}

	protected function wkBuildClaimCitationsFromVideography($raw = null) {
		$raw = trim(NativeText::field($raw), NativeText::ASCII_WHITESPACE);
		if (($raw === '')) {
			return [];
		}
		$items = $this->nativeReferenceValues('videography', $raw);
		return $this->wkBuildNodesFromNativeItems($items, function($item = null) {
		$title = $item['title'];
		$link = $item['link'];
		$authors = $item['authors'];
		if ($title === '') {
			return null;
		}
		$node = ['@type' => 'VideoObject', 'name' => $title];
		if ($link !== '') {
			$node['url'] = $link;
		}
		$authorValue = $this->wkBuildQuoteAuthorValue($authors);
		if ($authorValue !== null) {
			$node['author'] = $authorValue;
		}
		return $node;
		});
	}
}
