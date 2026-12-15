<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\WikiMap\WikiMap;

/**
 * Experimental one-render witness. Observe EVERY actual ParserOutput added to
 * the selected OutputPage; finish only on its complete final output buffer.
 * Expected URLs must come independently from the reviewed canonical routes,
 * never from the HTML being tested. No hooks, cache writes or HIT-path calls.
 *
 * This establishes correspondence and the digest of the supplied final bytes,
 * NOT historical foreign provenance, graph admission or a publication lease.
 */
final class InterlanguageFinalOutputWitness {
	private bool $seen = false;
	private ?array $sources = null;
	private bool $finished = false;
	private const MAX_BYTES = 8388608;

	public function __construct(private readonly OutputPage $out, private readonly array $observation) {
	}

	/** A second output, even an identical one, permanently invalidates the witness. */
	public function observe(ParserOutput $output): void {
		if ($this->seen || $this->finished) {
			$this->sources = null;
			return;
		}
		$this->seen = true;
		try {
			$title = $this->out->getTitle();
			if ($title !== null) {
				$this->sources = FileTransclusionWitness::captureDirectInterlanguageSources(
					$output, $title, $this->observation);
			}
		} catch (\Throwable $error) {
			$this->sources = null;
		}
	}

	/** Read-only precondition for a separate, freshly composed projection. */
	public function readyForProjection(): bool {
		return !$this->finished && $this->seen && $this->sources !== null &&
			$this->matchesEffectiveOutput();
	}

	private function matchesEffectiveOutput(): bool {
		try {
			$out = $this->out;
			$pair = $this->observation;
			$source = $pair['source'];
			$title = $out->getTitle();
			return $title !== null && $title->getNamespace() === NS_MAIN &&
				$title->getDBkey() === $pair['title'] &&
				WikiMap::getCurrentWikiId() === $pair['wiki'] &&
				$out->getRevisionId() === $pair['revision'] &&
				$out->isRevisionCurrent() && $out->isArticle() && $out->getRedirect() === '' &&
				$out->getContext()->getActionName() === 'view' && $out->getContext()->getUser()->isAnon() &&
				$out->getLanguageLinks() === [$source['language'] . ':' . $source['title']] &&
				$out->getProperty('interlanguage_pages') === [$source['title'] => true] &&
				in_array('ext.Interlanguage', $out->getModules(), true) &&
				!in_array('ext.categoryTree', $out->getModules(), true) &&
				!in_array('ext.categoryTree.styles', $out->getModuleStyles(), true) &&
				!str_starts_with($out->getRobotPolicy(), 'noindex,');
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Single-use observation of the exact final body. The caller must separately
	 * enforce final/nonpartial buffer, status, headers, profile, graph stamp,
	 * permissions, source freshness and bilateral security fences.
	 */
	public function finish(string $html, string $canonical, string $peerUrl): ?array {
		if (!$this->readyForProjection()) {
			$this->finished = true;
			return null;
		}
		$this->finished = true;
		try {
			$source = $this->observation['source'];
			if (!self::matchesHead($html, $source['peer_language'], $canonical,
				$source['language'], $peerUrl)) {
				return null;
			}
			return ['body_sha256' => hash('sha256', $html), 'local_sources' => $this->sources];
		} catch (\Throwable $error) {
			return null;
		}
	}

	private static function url(string $url): bool {
		$parts = parse_url($url);
		return is_array($parts) && in_array($parts['scheme'] ?? '', ['https', 'http'], true) &&
			($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass']) &&
			!isset($parts['fragment']) && preg_match('~[\x00-\x20\x7f\\\\]~', $url) === 0;
	}

	private static function tokens(string $value, bool $robots = false): array {
		return preg_split($robots ? '/[\x09-\x0d\x20,]+/' : '/[\x09-\x0d\x20]+/',
			strtolower($value), -1, PREG_SPLIT_NO_EMPTY);
	}

	/**
	 * Strict positive two-edition canonical cluster. HTML5 DOM only (PHP 8.4);
	 * no regex parsing, network fetch, HTML rewrite or legacy parser fallback.
	 * Unrelated alternates such as feeds are not language annotations.
	 */
	public static function matchesHead(string $html, string $language, string $canonical,
		string $peerLanguage, string $peerUrl): bool {
		if ($html === '' || strlen($html) > self::MAX_BYTES || !preg_match('//u', $html) ||
			!class_exists(\Dom\HTMLDocument::class) ||
			!preg_match('/\A[a-z]{2}\z/D', $language) ||
			!preg_match('/\A[a-z]{2}\z/D', $peerLanguage) || $language === $peerLanguage ||
			!self::url($canonical) || !self::url($peerUrl) || $canonical === $peerUrl) {
			return false;
		}
		try {
			$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
			$heads = $document->getElementsByTagName('head');
			$head = $heads->item(0);
			if ($heads->length !== 1 || $head === null ||
				$document->getElementsByTagName('base')->length !== 0) { return false; }
			$expected = [$language => $canonical, $peerLanguage => $peerUrl];
			$found = [];
			$canonicals = 0;
			foreach ($document->getElementsByTagName('link') as $link) {
				$rel = self::tokens((string)$link->getAttribute('rel'));
				$isCanonical = in_array('canonical', $rel, true);
				$hasLanguage = $link->hasAttribute('hreflang');
				if (!$isCanonical && !$hasLanguage) { continue; }
				if ($link->parentNode !== $head) { return false; }
				$href = (string)$link->getAttribute('href');
				if ($isCanonical) {
					if ($rel !== ['canonical'] || $hasLanguage || $href !== $canonical || ++$canonicals !== 1) {
						return false;
					}
				} else {
					$code = (string)$link->getAttribute('hreflang');
					if ($rel !== ['alternate'] || !isset($expected[$code]) ||
						isset($found[$code]) || $href !== $expected[$code]) { return false; }
					$found[$code] = $href;
				}
			}
			foreach ($document->getElementsByTagName('meta') as $meta) {
				$name = strtolower((string)$meta->getAttribute('name'));
				if (strtolower((string)$meta->getAttribute('http-equiv')) === 'refresh' ||
					(in_array($name, ['robots', 'googlebot', 'bingbot'], true) &&
						array_intersect(['noindex', 'none'], self::tokens((string)$meta->getAttribute('content'), true)))) {
					return false;
				}
			}
			return $canonicals === 1 && count($found) === 2;
		} catch (\Throwable $error) {
			return false;
		}
	}
}
