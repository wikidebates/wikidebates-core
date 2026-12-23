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

	/** Validate the same complete, private, exact desktop envelope for every outcome. */
	private static function reviewedResponseEnvelope(int $status, string $transport,
		string $html, string $skin, bool $legacyHeader): bool {
		return $status === 200 && !$legacyHeader && in_array($skin, ['vector', 'vector-2022'], true) &&
			$transport === 'private, no-store, max-age=0' &&
			preg_match('/<body\\b[^>]*\\bclass="([^"]*)"/i', $html, $match) &&
			in_array('skin-' . $skin, preg_split('/\\s+/', trim($match[1])), true) &&
			str_contains($html, '</html>');
	}

	/**
	 * Do not acknowledge an HTTP 200 without an actual reviewed publication
	 * or replay. A CDN, mobile redirect, legacy file, or dynamic response
	 * must never be treated as a successful Vector prewarm.
	 */
	public static function reviewedResponseState(int $status, string $diagnostic, string $transport,
		string $html, string $skin, bool $legacyHeader = false): string {
		if (!in_array($diagnostic, ['HIT', 'MISS'], true) ||
			!self::reviewedResponseEnvelope($status, $transport, $html, $skin, $legacyHeader)) {
			return 'RETRY_REVIEWED_RESPONSE';
		}
		return $diagnostic === 'HIT' ? 'REUSED' : 'CREATED';
	}

	/**
	 * A policy skip is not a cache hit, publication or permission to replay.
	 * Only an explicit zero-lifetime render with the exact native response
	 * envelope can skip this phase. The coordinator still runs Minerva and
	 * independently confirms its policy before skipping Reading.
	 */
	public static function reviewedNoCachePolicy(int $status, string $diagnostic, string $transport,
		string $html, string $skin, bool $legacyHeader, array $responseCookies): bool {
		// The native chronology cookie is transport-only. A policy skip never
		// writes or replays this response (nor changes the HIT/MISS acceptance).
		// Unknown, malformed or additional cookies still prevent the skip.
		return $diagnostic === 'BYPASS; reason=parser-expiry' &&
			($responseCookies === [] || self::reviewedResponseFailure(
				'BYPASS; reason=header-set-cookie', $responseCookies) === 'RETRY_REVIEWED_COOKIE_CHRONOLOGY') &&
			self::reviewedResponseEnvelope($status, $transport, $html, $skin, $legacyHeader);
	}

	/**
	 * Diagnostic only, called after the existing HTTP acceptance test failed.
	 * Never return a success, an arbitrary remote string or any cookie value.
	 * A chronology observation is not permission to store or replay a cookie.
	 *
	 * @param array $responseCookies All Set-Cookie field values, not the last one
	 */
	public static function reviewedResponseFailure(string $diagnostic, array $responseCookies): string {
		if ($diagnostic === 'BYPASS; reason=header-set-cookie') {
			if ($responseCookies === []) {
				return 'RETRY_REVIEWED_COOKIE_UNOBSERVED';
			}
			$cookie = count($responseCookies) === 1 ? reset($responseCookies) : null;
			if (is_string($cookie) && strlen($cookie) <= 8192 &&
				!preg_match('/[\r\n]/', $cookie) &&
				preg_match('/\AcpPosIndex=[1-9][0-9]{0,18}(?:@|%40)[1-9][0-9]{0,18}(?:#|%23)[a-f0-9]{32}(?:;|\z)/D', $cookie)) {
				return 'RETRY_REVIEWED_COOKIE_CHRONOLOGY';
			}
			return 'RETRY_REVIEWED_COOKIE_OTHER';
		}
		return match ($diagnostic) {
			'' => 'RETRY_REVIEWED_NO_HEADER',
			'BYPASS; reason=graph-proof', 'BYPASS; reason=contract' => 'RETRY_REVIEWED_GRAPH_PROOF',
			'BYPASS; reason=parser-proof-blocked' => 'RETRY_REVIEWED_PARSER_BLOCKED',
			'BYPASS; reason=parser-proof-missing', 'BYPASS; reason=parser-proof-mixed',
			'BYPASS; reason=parser-revision', 'BYPASS; reason=parser-output-missing' => 'RETRY_REVIEWED_PARSER_PROOF',
			// An authenticated original can be preserved without being admitted.
			// Distinguish this from unknown bypasses and from publication failure.
			'BYPASS; reason=retained-file' => 'RETRY_REVIEWED_RETAINED_FILE',
			'BYPASS; reason=security-fence' => 'RETRY_REVIEWED_SECURITY_FENCE',
			'BYPASS; reason=vector-profile', 'BYPASS; reason=profile-changed' => 'RETRY_REVIEWED_PROFILE',
			'BYPASS; reason=parser-expiry' => 'RETRY_REVIEWED_PARSER_EXPIRY',
			'BYPASS; reason=parser-deadline-elapsed' => 'RETRY_REVIEWED_PARSER_DEADLINE',
			'BYPASS; reason=not-stored', 'BYPASS; reason=storage-error',
			'BYPASS; reason=busy' => 'RETRY_REVIEWED_NOT_STORED',
			default => str_starts_with($diagnostic, 'BYPASS;') ?
				'RETRY_REVIEWED_BYPASS' : 'RETRY_REVIEWED_RESPONSE',
		};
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
