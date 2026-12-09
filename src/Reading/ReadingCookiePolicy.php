<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Explicitly reviewed external cookie names for REPLAY ONLY.
 * The native chronology marker is a separate, single-primary-only exception.
 * Never authenticate, alter a header, bypass a proxy, or authorize storage
 * using this policy. No prefix, wildcard, or automatically learned names.
 */
final class ReadingCookiePolicy {
	public const CONFIG = 'WikidebatesReadingReviewedCookieNames';

	public static function allows(mixed $header, mixed $approved, array $varyCookies,
		bool $singlePrimaryChronology = false): bool {
		if (!is_string($header) || $header === '' || strlen($header) > 8192 ||
			!is_array($approved) || !array_is_list($approved) || $approved === [] || count($approved) > 8) {
			return false;
		}
		$allowed = [];
		foreach ($approved as $name) {
			if (!is_string($name) ||
				!preg_match('/\A(?:cf_clearance|_ga|_ga_[A-Z0-9]{1,32})\z/D', $name) ||
				isset($allowed[$name]) || in_array($name, $varyCookies, true)) {
				return false;
			}
			$allowed[$name] = true;
		}
		$seen = [];
		foreach (explode(';', $header) as $pair) {
			// Conservative RFC 6265 cookie-octets; reject quoting, ambiguous
			// delimiters, encoded names, duplicate names and empty values.
			if (!preg_match('/\A([A-Za-z0-9_]+)=([\x21\x23-\x2b\x2d-\x3a\x3c-\x5b\x5d-\x7e]+)\z/D',
				trim($pair, " \t"), $match) ||
				isset($seen[$match[1]])) {
				return false;
			}
			if ($match[1] === 'cpPosIndex') {
				// MW 1.43 encodes @ and # in its non-raw Set-Cookie.
				// Not a configurable external name or an auth token.
				if (!$singlePrimaryChronology || in_array('cpPosIndex', $varyCookies, true) ||
					!preg_match('/\A[1-9][0-9]{0,18}(?:@|%40)[1-9][0-9]{0,18}(?:#|%23)[a-f0-9]{32}\z/D', $match[2])) {
					return false;
				}
			} elseif (!isset($allowed[$match[1]])) {
				return false;
			}
			$seen[$match[1]] = true;
		}
		return $seen !== [];
	}
}
