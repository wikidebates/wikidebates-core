<?php

namespace MediaWiki\Extension\DebatePHP;

/**
 * Identical helpers for both native renderers. The concrete renderer owns its
 * language, context and render lifetime; shared decoding stays invocation-local.
 */
trait RendererSupport {
	private ?DecodedReferences $decodedReferences = null;

	/** Quote visible wikitext in the content language without changing its value. */
	protected function quotedText(string $text, string $language): string {
		return $this->context->message('Common.text', $language, 'quoted_text', $text);
	}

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
		return SerializedData::csvValues($text, $separator);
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

	protected function wkBuildDiscussionUrl($pv = null, $lang = null) {
		return $this->wkBuildWikiUrlFromText($lang, 'discussion_prefix', $pv['rawTitle']);
	}

	protected function wkBuildQuoteAuthorValue($raw = null) {
		$out = [];
		foreach ($this->csvValues(NativeText::field($raw), ',') as $author) {
			$out[count($out) + 1] = ['@type' => 'Person', 'name' => $author];
		}
		return count($out) === 1 ? $out[1] : ($out ?: null);
	}

	/** Concatenate references in caller-supplied format/section order. */
	protected function wkBuildSchemaCitations(array $references): array {
		$citations = [];
		foreach ($references as [$builder, $raw]) {
			foreach ($this->$builder((string)$raw) as $node) {
				$citations[count($citations) + 1] = $node;
			}
		}
		return $citations;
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

	protected function getArgs($frame = null): array { return $this->context->arguments(); }

	protected function detectLang(array $args): string { return $this->context->language($args); }

	protected function computePageVars(): array { return $this->context->pageVars(); }

	protected function wkDbKey($page = null) { return $this->context->dbKey($page); }

	protected function wkSeoSet(array $data) { $this->context->seoSet($data); }


	protected function wkEncodePathSegment($s = null) {
		return NativeText::pathSegment($s);
	}

	protected function wkAddDataPath($formName = null, $pageTitle = null) {
		$form = $this->wkEncodePathSegment($this->wkDbKey($formName));
		$page = $this->wkEncodePathSegment($this->wkDbKey($pageTitle));
		return ('Special:AddData/' . $form . '/' . $page);
	}

	protected function wkRunQueryPath($formName = null) {
		$form = $this->wkEncodePathSegment($this->wkDbKey($formName));
		return ('Special:RunQuery/' . $form);
	}

	/**
	 * Live supported wikis render the direct native URL. Other languages and
	 * contexts without a valid saved parent retain their original form link.
	 */
	protected function wkArgumentEntryUrl( string $form, array $query ): ?string {
		if ( $this->context instanceof ArgumentEntryContext ) {
			$direct = $this->context->argumentEntryUrl( $form, $query );
			if ( $direct !== null ) {
				return $direct;
			}
		}
		return $this->context->localUrl( $this->wkRunQueryPath( $form ), $query );
	}

	protected function wkBuildAboutAndMentions($args, int $aboutLimit) {
		$about = [];
		$mentions = [];
		$keywords = $this->csvValues(($args['keywords'] ?? ''), ',');
		$count = count($keywords);
		for ($i = 1; $i <= $count; $i++) {
			$kw = trim(NativeText::field($keywords[$i]), NativeText::ASCII_WHITESPACE);
			if (($kw !== '')) {
				$node = ['@type' => 'Thing', 'name' => $kw];
				if (($i <= $aboutLimit)) {
					$about[count($about) + 1] = $node;
				}
				else {
					$mentions[count($mentions) + 1] = $node;
				}
			}
		}
		return [$about, $mentions];
	}

	protected function wkBuildBreadcrumbNode($pv, $lang, string $portalLabel) {
		$homeLabel = $this->L($lang, 'urls', 'home_label');
		$homeUrl = $this->L($lang, 'urls', 'home');
		$sectionLabel = $this->L($lang, 'urls', $portalLabel);
		$sectionUrl = $this->wkBuildWikiUrl($lang, 'portal_prefix', $portalLabel);
		return ['@type' => 'BreadcrumbList', '@id' => ($pv['pageUrl'] . '#breadcrumb'), 'itemListElement' => [1 => ['@type' => 'ListItem', 'position' => 1, 'item' => ['@id' => $homeUrl, 'name' => $homeLabel]], 2 => ['@type' => 'ListItem', 'position' => 2, 'item' => ['@id' => $sectionUrl, 'name' => $sectionLabel]], 3 => ['@type' => 'ListItem', 'position' => 3, 'item' => ['@id' => $pv['pageUrl'], 'name' => $pv['rawTitle']]]]];
	}

	protected function wkRenderArgumentLi($pv, $lang, $it, string $idPrefix, $idx, ?array &$cats = null) {
		$page = NativeText::field($it['page']);
		$titleShown = NativeText::field($it['title']);
		if (($titleShown === '')) {
			$titleShown = $page;
		}
		$aId = $this->anchorId($titleShown);
		$warnings = NativeText::field($it['warnings']);
		$banners = $this->renderArgumentItemBanners($warnings, $pv, $lang, $cats);
		return ('<li id="' . $idPrefix . (string)$idx . '" class="argument level-1">' . '<div id="' . $this->escapeAttr($aId) . '" class="argument-title wk-icon-before wk-icon-argument wk-icon-after wk-carret">' . '[[' . $page . '|' . $titleShown . ']]' . implode('', $banners) . '</div>' . '</li>');
	}
}
