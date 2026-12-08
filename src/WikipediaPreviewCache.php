<?php

namespace MediaWiki\Extension\Wikidebates;

use Wikimedia\ObjectCache\WANObjectCache;

/** Keep remote work outside page rendering and share sanitized extracts across the farm. */
final class WikipediaPreviewCache {
	private const TTL = 86400;
	private const MISSING_TTL = 300;
	private const FAILURE_TTL = 30;
	private const UNAVAILABLE = [ 'unavailable' => true ];

	public function __construct( private WANObjectCache $cache ) {
	}

	/**
	 * The transport callback is called only on a cache miss. It receives the fixed
	 * Wikipedia URL and may return false on transport failure or throw a rate-limit error.
	 */
	public function get( string $language, string $article, callable $fetch ): array {
		$article = WikipediaPreview::normalizeArticle( $article );
		if ( $article === null || !in_array( $language, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid Wikipedia target' );
		}
		// Versioned because older entries held plaintext, not sanitized HTML.
		$key = $this->cache->makeGlobalKey( 'wikidebates', 'wikipedia-preview', '3', $language, sha1( $article ) );
		$value = $this->cache->getWithSetCallback( $key, self::TTL,
			static function ( $oldValue, &$ttl ) use ( $fetch, $language, $article ) {
				$body = $fetch( WikipediaPreview::requestUrl( $language, $article ) );
				$result = is_string( $body ) ? WikipediaPreview::decodeResponse( $body ) : null;
				if ( $result === null ) {
					$ttl = self::FAILURE_TTL;
					return self::UNAVAILABLE;
				}
				if ( !$result ) {
					$ttl = self::MISSING_TTL;
				}
				return $result;
			}, [
				// These external results have explicit freshness budgets. The default
				// WAN lottery can otherwise refresh popular entries well before expiry.
				'lowTTL' => 0,
				'hotTTR' => 0,
				'lockTSE' => 10,
				// Unlike lockTSE alone, busyValue also coalesces a fully cold key.
				// Do not queue or launch another external request on contention.
				'busyValue' => self::UNAVAILABLE
			] );
		return is_array( $value ) ? $value : self::UNAVAILABLE;
	}
}
