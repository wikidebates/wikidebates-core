<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use CirrusSearch\CirrusSearch;
use MediaWiki\Specials\SpecialSearch;
use SearchEngine;

/** Configure only the engine instance used by the current Special:Search. */
final class NativeSearchTypeHooks {
	public static function enabled( SpecialSearch $special ): bool {
		$config = $special->getConfig();
		return $config->get( 'WikidebatesNativeSearchTypeIndexEnabled' ) &&
			$config->get( 'WikidebatesNativeSearchTypeFiltersEnabled' );
	}

	public static function onSpecialSearchSetupEngine( SpecialSearch $special, string $profile,
		SearchEngine $engine ): void {
		if ( !self::enabled( $special ) || !$engine instanceof CirrusSearch ) {
			return;
		}
		$fields = $engine->getFeatureData( CirrusSearch::EXTRA_FIELDS_TO_EXTRACT );
		$fields = is_array( $fields ) ? $fields : [];
		if ( !in_array( IndexedSearchType::FIELD, $fields, true ) ) {
			$fields[] = IndexedSearchType::FIELD;
		}
		$engine->setFeatureData( CirrusSearch::EXTRA_FIELDS_TO_EXTRACT, $fields );

		// The separately configured alternate backend avoids changing
		// $wgSearchType, which CirrusSearch checks for exact navigation and
		// namespace-prefix resolution. No request globals or query text changes.
		if ( !$engine instanceof TypedCirrusSearch ) {
			return;
		}
		$type = $special->getRequest()->getVal( 'wdtype' );
		if ( NativeSearchTypeFilter::supports( $type ) ) {
			$engine->setFeatureData( TypedCirrusSearch::FEATURE, $type );
			$special->setExtraParam( 'wdtype', $type );
		}
	}

	public static function activeFilter( SpecialSearch $special ): ?string {
		if ( !self::enabled( $special ) || !$special->getSearchEngine() instanceof TypedCirrusSearch ) {
			return null;
		}
		$type = $special->getSearchEngine()->getFeatureData( TypedCirrusSearch::FEATURE );
		return is_string( $type ) && NativeSearchTypeFilter::supports( $type ) ? $type : null;
	}
}
