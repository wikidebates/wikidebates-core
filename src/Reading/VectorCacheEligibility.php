<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * SMW installs custom Article handlers for Property and Concept namespaces.
 * They append live semantic lists that cannot be prepared as dependable
 * anonymous Vector HTML snapshots by the generic CLI file-cache rebuilder.
 */
final class VectorCacheEligibility {
	/**
	 * MediaWiki 1.43 FileCacheBase::cachePath() encodes the whole page key
	 * as ONE filename component, and adds .html[.gz]. The hash-depth
	 * setting only adds directories; it cannot shorten that filename.
	 *
	 * Linux filesystems such as ext4 accept at most 255 bytes in one
	 * filename component. A wiki title can fit MediaWiki's title limit
	 * yet exceed this after URL encoding. Native HTMLFileCache cannot
	 * read files renamed under a custom hash, so avoid an impossible
	 * write rather than changing the core cache format.
	 *
	 * @param string $pageKey Exact CacheKeyHelper::getKeyForPage() value
	 */
	public static function nativeViewFilenameTooLong(string $pageKey, bool $gzip): bool {
		$encoded = str_replace('.', '%2E', urlencode($pageKey));
		$filename = $encoded . '.html' . ($gzip ? '.gz' : '');
		return strlen($filename) > 255;
	}

	/** Detect the former ShortDescription JS configuration key in the HTML head. */
	public static function hasLegacyShortDescription(string $html): bool {
		$headEnd = strpos($html, '</head>');
		$key = strpos($html, '"wgShortDesc":');
		return $headEnd !== false && $key !== false && $key < $headEnd;
	}

	/** The reviewed HTTP prewarm uses an ordinary anonymous desktop variant. */
	public const REVIEWED_DESKTOP_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36';

	/** Only a canonical view on the configured wiki origin can be requested. */
	public static function reviewedSameOrigin(string $server, string $url): bool {
		$origin = parse_url($server);
		$target = parse_url($url);
		return is_array($origin) && is_array($target) &&
			in_array($origin['scheme'] ?? '', ['https', 'http'], true) &&
			isset($origin['host'], $target['host'], $target['path']) &&
			!array_intersect(['path', 'user', 'pass', 'query', 'fragment'], array_keys($origin)) &&
			!array_intersect(['user', 'pass', 'fragment'], array_keys($target)) &&
			$origin['scheme'] === ($target['scheme'] ?? null) &&
			strcasecmp($origin['host'], $target['host']) === 0 &&
			($origin['port'] ?? null) === ($target['port'] ?? null) &&
			str_starts_with($target['path'], '/');
	}

	/**
	 * Do not acknowledge an HTTP 200 without an actual reviewed publication
	 * or replay. A CDN, mobile redirect, legacy file, or dynamic response
	 * must never be treated as a successful Vector prewarm.
	 */
	public static function reviewedResponseState(int $status, string $diagnostic, string $transport,
		string $html, string $skin, bool $legacyHeader = false): string {
		if ($status !== 200 || $legacyHeader || !in_array($skin, ['vector', 'vector-2022'], true) ||
			!in_array($diagnostic, ['HIT', 'MISS'], true) || $transport !== 'private, no-store, max-age=0' ||
			!preg_match('/<body\\b[^>]*\\bclass="([^"]*)"/i', $html, $match) ||
			!in_array('skin-' . $skin, preg_split('/\\s+/', trim($match[1])), true) ||
			!str_contains($html, '</html>')) {
			return 'RETRY_REVIEWED_RESPONSE';
		}
		return $diagnostic === 'HIT' ? 'REUSED' : 'CREATED';
	}

	public static function hasSmwSpecialArticle(int $namespace): bool {
		foreach (['SMW_NS_PROPERTY', 'SMW_NS_CONCEPT'] as $constant) {
			if (defined($constant) && constant($constant) === $namespace) {
				return true;
			}
		}
		return false;
	}
}
