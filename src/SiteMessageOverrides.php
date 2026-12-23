<?php

namespace MediaWiki\Extension\Wikidebates;

/**
 * Apply the reviewed site message overrides after native and extension
 * messages have been collected for the current fallback language.
 */
final class SiteMessageOverrides {
	public static function onLocalisationCacheRecacheFallback( $cache, $code, &$data ): void {
		if ( !in_array( $code, [ 'fr', 'en' ], true ) ) {
			return;
		}

		$path = __DIR__ . '/../i18n/site-overrides/' . $code . '.json';
		$messages = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		unset( $messages['@metadata'] );

		$data['messages'] = array_replace( $data['messages'] ?? [], $messages );
	}
}
