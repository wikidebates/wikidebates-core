<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Http\HttpRequestFactory;
use MWHttpRequest;

/** Bounded, anonymous transport for the fixed Wikipedia extract endpoint. */
final class WikipediaPreviewHttp {
	public static function fetch( HttpRequestFactory $factory, string $url ): array {
		$request = $factory->create( $url, [
			'timeout' => 4,
			'connectTimeout' => 2,
			'followRedirects' => false,
			'userAgent' => 'Wikidebates/1.0 (https://fr.wikidebates.org/; https://github.com/wikidebates/wikidebates-core)'
		], __METHOD__ );
		return self::read( $request );
	}

	/** @return array{body:?string,retry_after:int} */
	public static function read( MWHttpRequest $request ): array {
		$request->setHeader( 'Accept', 'application/json' );
		// MediaWiki 1.43's Guzzle transport decodes compressed responses.
		$request->setHeader( 'Accept-Encoding', 'gzip' );
		$body = '';
		$overflow = false;
		$request->setCallback( static function ( $resource, string $chunk ) use ( &$body, &$overflow ): int {
			$length = strlen( $chunk );
			if ( $overflow || $length > WikipediaPreview::MAX_RESPONSE_BYTES - strlen( $body ) ) {
				$overflow = true;
				// A short write aborts the HTTP transfer. Never decode partial JSON.
				return 0;
			}
			$body .= $chunk;
			return $length;
		} );
		$status = $request->execute();
		$code = $request->getStatus();
		$retry = self::retryDelay( $code, $request->getResponseHeader( 'Retry-After' ), $overflow ? '' : $body );
		return [
			'body' => !$overflow && $status->isOK() && $code === 200 ? $body : null,
			'retry_after' => $retry
		];
	}

	/**
	 * Wikimedia maxlag and rate-limit errors can use HTTP 200. A 503 may
	 * originate at the edge. Respect Retry-After without sleeping in PHP.
	 */
	public static function retryDelay( int $status, ?string $header, string $body, ?int $now = null ): int {
		$overloaded = in_array( $status, [ 429, 503 ], true );
		if ( !$overloaded && $status === 200 && str_contains( $body, '"error"' ) ) {
			$error = json_decode( $body, true )['error']['code'] ?? null;
			$overloaded = in_array( $error, [ 'maxlag', 'ratelimited' ], true );
		}
		if ( !$overloaded ) {
			return 0;
		}
		$now ??= time();
		$header = trim( $header ?? '' );
		$seconds = 30;
		if ( $header !== '' ) {
			if ( ctype_digit( $header ) ) {
				$seconds = (int)$header;
			} else {
				$date = strtotime( $header, $now );
				if ( $date !== false ) {
					$seconds = $date - $now;
				}
			}
		}
		// Bound a remote cooldown to one day; honor normal Retry-After values.
		return max( 5, min( 86400, $seconds ) );
	}
}
