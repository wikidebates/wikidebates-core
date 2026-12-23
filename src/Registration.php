<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\Wikidebates\Search\NativeSearchSettings;
use MediaWiki\Extension\WikidebatesLuaArchive\ArchiveHooks;
use MediaWiki\Registration\ExtensionRegistry;

/** Resolve site defaults before MediaWiki initializes its services. */
final class Registration {
	public static function onRegistration(): void {
		global $wgLanguageCode, $wgSearchType, $wgSearchTypeAlternatives;

		$mode = $GLOBALS['wgWikidebatesNativeSearchMode'] ?? 'native';
		$overrides = [];
		foreach ( NativeSearchSettings::resolve( $mode, [] ) as $key => $unused ) {
			$overrides[$key] = $GLOBALS['wg' . $key] ?? null;
		}
		$flags = NativeSearchSettings::resolve( $mode, $overrides );
		foreach ( $flags as $key => $enabled ) {
			$GLOBALS['wg' . $key] = $enabled;
		}
		$wgSearchTypeAlternatives = NativeSearchSettings::alternatives( $wgSearchTypeAlternatives,
			$flags['WikidebatesNativeSearchTypeIndexEnabled'], $wgSearchType,
			ExtensionRegistry::getInstance()->isLoaded( 'CirrusSearch' ) );

		// Only cold Wikipedia preview requests count against this limit.
		// Sites may override the limits in LocalSettings.php.
		$GLOBALS['wgRateLimits']['wikidebateswikipediapreview'] ??= [
			'anon' => [ 20, 60 ],
			'user' => [ 60, 60 ],
			'ip' => [ 30, 60 ],
			'subnet' => [ 100, 60 ],
		];

		$historicalWiki = in_array( $wgLanguageCode, [ 'fr', 'en' ], true );

		if ( $historicalWiki ) {
			ArchiveHooks::registerWithCore();
		}
	}
}
