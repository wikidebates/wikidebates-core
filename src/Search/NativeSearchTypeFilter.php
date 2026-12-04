<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use CirrusSearch\Query\Builder\ContextualFilter;
use CirrusSearch\Query\Builder\FilterBuilder;
use CirrusSearch\Search\SearchQuery;
use Elastica\Query\Term;

/** A non-scoring, host-wiki-only restriction on an already parsed native query. */
final class NativeSearchTypeFilter implements ContextualFilter {
	public function __construct( private string $type ) {
		if ( !self::supports( $type ) ) {
			throw new \InvalidArgumentException( 'Unknown indexed search type.' );
		}
	}

	public static function supports( ?string $type ): bool {
		return in_array( $type, [ IndexedSearchType::DEBATE, IndexedSearchType::ARGUMENT,
			IndexedSearchType::OTHER ], true );
	}

	public function populate( FilterBuilder $builder ): void {
		$builder->must( new Term( [ IndexedSearchType::FIELD => $this->type ] ) );
	}

	public function requiredNamespaces(): ?array {
		// In particular, do not add NS_MAIN when an advanced search excludes it.
		return null;
	}

	public static function apply( SearchQuery $query, ?string $type ): SearchQuery {
		if ( !self::supports( $type ) ) {
			return $query;
		}
		$filters = $query->getContextualFilters();
		$filters[IndexedSearchType::FIELD] = new self( $type );
		// SearchQuery is immutable in the pinned CirrusSearch 1.43 revision.
		// Preserve every constructor parameter, including parsed syntax,
		// profiles, rewrites, prefix filters, namespaces and result extraction.
		return new SearchQuery(
			$query->getParsedQuery(),
			$query->getInitialNamespaces(),
			$query->getInitialCrossSearchStrategy(),
			$filters,
			$query->getSearchEngineEntryPoint(),
			$query->getSort(),
			$query->getRandomSeed(),
			$query->getForcedProfiles(),
			$query->getOffset(),
			$query->getLimit(),
			$query->getDebugOptions(),
			$query->getSearchConfig(),
			$query->isWithDYMSuggestion(),
			$query->isAllowRewrite(),
			$query->getProfileContextParameters(),
			$query->getExtraFieldsToExtract(),
			$query->shouldProvideAllSnippets()
		);
	}
}
