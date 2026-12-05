<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Resolve deployment presets once at registration, not during search requests. */
final class NativeSearchSettings {
	public const BACKEND = 'WikidebatesTypedCirrusSearch';
	public const HYBRID_FLAGS = [
		'WikidebatesNativeSearchEnabled',
		'WikidebatesNativeSearchResultsEnabled',
		'WikidebatesNativeSearchSemanticArgumentsEnabled',
		'WikidebatesNativeSearchSemanticDebatesEnabled',
		'WikidebatesNativeSearchArgumentRankingV2Enabled',
	];

	/** Explicit legacy values take precedence; null selects the preset default. */
	public static function resolve( mixed $mode, array $overrides ): array {
		$hybrid = in_array( $mode, [ 'hybrid', 'indexing', 'full' ], true );
		$defaults = array_fill_keys( self::HYBRID_FLAGS, $hybrid );
		$defaults['WikidebatesNativeSearchTypeIndexEnabled'] = in_array( $mode, [ 'indexing', 'full' ], true );
		$defaults['WikidebatesNativeSearchTypeFiltersEnabled'] = $mode === 'full';
		foreach ( $defaults as $key => $value ) {
			$defaults[$key] = (bool)( $overrides[$key] ?? $value );
		}
		return $defaults;
	}

	/** Preserve other alternatives, and keep typed URLs usable during filter rollback. */
	public static function alternatives( ?array $alternatives, bool $indexEnabled,
		mixed $defaultBackend, bool $cirrusLoaded ): ?array {
		if ( !$indexEnabled || !$cirrusLoaded || $defaultBackend !== 'CirrusSearch' ) {
			return $alternatives;
		}
		$alternatives ??= [];
		if ( !in_array( self::BACKEND, $alternatives, true ) ) {
			$alternatives[] = self::BACKEND;
		}
		return $alternatives;
	}
}
