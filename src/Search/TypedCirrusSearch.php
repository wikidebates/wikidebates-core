<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use CirrusSearch\CirrusSearch;
use CirrusSearch\Search\SearchQuery;

/** Optional native search backend. The ordinary CirrusSearch backend remains unchanged. */
final class TypedCirrusSearch extends CirrusSearch {
	public const BACKEND = 'WikidebatesTypedCirrusSearch';
	public const FEATURE = 'wikidebates-type-filter';

	protected function searchTextReal( SearchQuery $query ) {
		$type = $this->getFeatureData( self::FEATURE );
		return parent::searchTextReal( NativeSearchTypeFilter::apply( $query, is_string( $type ) ? $type : null ) );
	}
}
