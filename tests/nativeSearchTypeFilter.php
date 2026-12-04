<?php

// Focused adapter contract. Real CirrusSearch index and HTTP validation is
// separately required; these doubles do not claim to test Elasticsearch.
namespace Elastica\Query {
	abstract class AbstractQuery {}
	class Term extends AbstractQuery {
		public function __construct( public array $terms ) {}
	}
}

namespace CirrusSearch\Query\Builder {
	interface ContextualFilter {
		public function populate( FilterBuilder $builder );
		public function requiredNamespaces();
	}
	interface FilterBuilder {
		public function must( \Elastica\Query\AbstractQuery $query );
		public function mustNot( \Elastica\Query\AbstractQuery $query );
	}
}

namespace CirrusSearch\Search {
	class SearchQuery {
		public array $args;
		public function __construct( mixed ...$args ) { $this->args = $args; }
		public function getParsedQuery() { return $this->args[0]; }
		public function getInitialNamespaces() { return $this->args[1]; }
		public function getInitialCrossSearchStrategy() { return $this->args[2]; }
		public function getContextualFilters() { return $this->args[3]; }
		public function getSearchEngineEntryPoint() { return $this->args[4]; }
		public function getSort() { return $this->args[5]; }
		public function getRandomSeed() { return $this->args[6]; }
		public function getForcedProfiles() { return $this->args[7]; }
		public function getOffset() { return $this->args[8]; }
		public function getLimit() { return $this->args[9]; }
		public function getDebugOptions() { return $this->args[10]; }
		public function getSearchConfig() { return $this->args[11]; }
		public function isWithDYMSuggestion() { return $this->args[12]; }
		public function isAllowRewrite() { return $this->args[13]; }
		public function getProfileContextParameters() { return $this->args[14]; }
		public function getExtraFieldsToExtract() { return $this->args[15]; }
		public function shouldProvideAllSnippets() { return $this->args[16]; }
	}
}

namespace CirrusSearch {
	class CirrusSearch {
		private array $features = [];
		public function setFeatureData( $key, $value ) { $this->features[$key] = $value; }
		public function getFeatureData( $key ) { return $this->features[$key] ?? null; }
		public function executeFixture( \CirrusSearch\Search\SearchQuery $query ) { return $this->searchTextReal( $query ); }
		protected function searchTextReal( \CirrusSearch\Search\SearchQuery $query ) { return $query; }
	}
}

namespace {
	use CirrusSearch\Query\Builder\FilterBuilder;
	use CirrusSearch\Search\SearchQuery;
	use Elastica\Query\AbstractQuery;
	use MediaWiki\Extension\Wikidebates\Search\IndexedSearchType;
	use MediaWiki\Extension\Wikidebates\Search\NativeSearchTypeFilter;
	use MediaWiki\Extension\Wikidebates\Search\TypedCirrusSearch;

	require __DIR__ . '/bootstrap.php';

	$prefix = new \stdClass;
	$query = new SearchQuery( new \stdClass, [ 12, 2 ], new \stdClass,
		[ 'prefix' => $prefix ], 'searchText', 'relevance', 123, [ 'rescore' => 'profile' ],
		40, 20, new \stdClass, new \stdClass, true, true, [ 'language' => 'fr' ],
		[ 'some_existing_field', IndexedSearchType::FIELD ], true );

	$engine = new TypedCirrusSearch;
	same( $query, $engine->executeFixture( $query ), 'No filter preserves query identity' );
	foreach ( [ 'all', 'unknown', '', 'invalid' ] as $type ) {
		$engine->setFeatureData( TypedCirrusSearch::FEATURE, $type );
		same( $query, $engine->executeFixture( $query ), 'Invalid or all never changes the native query' );
	}
	foreach ( [ 'debate', 'argument', 'other' ] as $type ) {
		$engine->setFeatureData( TypedCirrusSearch::FEATURE, $type );
		$filtered = $engine->executeFixture( $query );
		$before = $query->args;
		$after = $filtered->args;
		$filter = $after[3][IndexedSearchType::FIELD];
		check( $filter instanceof NativeSearchTypeFilter, 'Type is attached as a contextual filter' );
		unset( $after[3][IndexedSearchType::FIELD] );
		same( $before, $after, 'All native query properties, prefix, namespaces and pagination preserved' );
		same( null, $filter->requiredNamespaces(), 'Type must not broaden namespaces' );
		$builder = new class implements FilterBuilder {
			public array $must = [];
			public array $mustNot = [];
			public function must( AbstractQuery $query ) { $this->must[] = $query; }
			public function mustNot( AbstractQuery $query ) { $this->mustNot[] = $query; }
		};
		$filter->populate( $builder );
		same( 1, count( $builder->must ), 'One positive exact type filter' );
		same( [ IndexedSearchType::FIELD => $type ], $builder->must[0]->terms, 'Correct exact term' );
		same( [], $builder->mustNot, 'Other is explicit, never a complement including missing fields' );
	}
	same( [ 'prefix' => $prefix ], $query->getContextualFilters(), 'Original query not mutated' );
	echo "Native search type filter adapter contract passed.\n";
}
