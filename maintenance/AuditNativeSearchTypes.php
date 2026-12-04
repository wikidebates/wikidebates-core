<?php

use CirrusSearch\CirrusSearch;
use CirrusSearch\SearchConfig;
use Elastica\Request;
use MediaWiki\Extension\Wikidebates\Search\IndexedSearchType;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/**
 * Read-only audit of local active page-index aliases. No writes, page
 * contents, per-hit lookups or index refreshes. Does not certify index/DB
 * parity or correctness of every classification; it checks field coverage.
 */
class AuditNativeSearchTypes extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Check type field mapping and coverage before enabling native search filters.' );
		$this->requireExtension( 'Wikidebates' );
		$this->requireExtension( 'CirrusSearch' );
		$this->addOption( 'require-ready', 'Exit unsuccessfully if the index coverage gate is not met.' );
	}

	private static function term( string $type ): array {
		return [ 'term' => [ IndexedSearchType::FIELD => $type ] ];
	}

	private static function not( array $query ): array {
		return [ 'bool' => [ 'must_not' => [ $query ] ] ];
	}

	private static function auditIndex( \Elastica\Client $client, string $alias ): array {
		$mapping = $client->request( $alias . '/_mapping', Request::GET )->getData();
		$mappingOk = $mapping !== [];
		foreach ( $mapping as $entry ) {
			$field = $entry['mappings']['properties'][IndexedSearchType::FIELD] ?? [];
			$mappingOk = $mappingOk && ( ( $field['type'] ?? null ) === 'keyword' ||
				( ( $field['type'] ?? null ) === 'text' &&
					( $field['analyzer'] ?? null ) === 'keyword' ) ) &&
				( $field['index'] ?? true ) !== false;
		}

		$types = [ IndexedSearchType::DEBATE, IndexedSearchType::ARGUMENT,
			IndexedSearchType::OTHER, IndexedSearchType::UNKNOWN ];
		$filters = [];
		foreach ( $types as $type ) {
			$filters[$type] = self::term( $type );
		}
		$exists = [ 'exists' => [ 'field' => IndexedSearchType::FIELD ] ];
		$filters['missing'] = self::not( $exists );
		$filters['invalid'] = [ 'bool' => [
			'filter' => [ $exists ],
			'must_not' => [ [ 'terms' => [ IndexedSearchType::FIELD => $types ] ] ],
		] ];
		$filters['non_main_not_other'] = [ 'bool' => [
			'must_not' => [ [ 'term' => [ 'namespace' => NS_MAIN ] ], self::term( IndexedSearchType::OTHER ) ],
		] ];

		// Keyword-analyzed text fields need no fielddata or terms aggregation.
		$data = $client->request( $alias . '/_search', Request::GET, [
			'size' => 0,
			'track_total_hits' => true,
			'timeout' => '15s',
			'aggs' => [ 'coverage' => [ 'filters' => [ 'filters' => $filters ] ] ],
		], [ 'allow_partial_search_results' => 'false' ] )->getData();

		$total = $data['hits']['total'] ?? [];
		$buckets = $data['aggregations']['coverage']['buckets'] ?? [];
		if ( ( $data['timed_out'] ?? true ) || ( $data['_shards']['failed'] ?? 1 ) !== 0 ||
			( $total['relation'] ?? null ) !== 'eq' || !is_int( $total['value'] ?? null ) ) {
			throw new RuntimeException( 'Incomplete index audit response.' );
		}
		$counts = [];
		foreach ( $filters as $key => $_ ) {
			$count = $buckets[$key]['doc_count'] ?? null;
			if ( !is_int( $count ) ) {
				throw new RuntimeException( 'Missing index audit bucket.' );
			}
			$counts[$key] = $count;
		}
		$partition = array_sum( array_intersect_key( $counts,
			array_fill_keys( array_merge( $types, [ 'missing', 'invalid' ] ), true ) ) );
		$ready = $mappingOk && $partition === $total['value'] &&
			$counts['missing'] === 0 && $counts['invalid'] === 0 &&
			$counts[IndexedSearchType::UNKNOWN] === 0 && $counts['non_main_not_other'] === 0;
		return [ 'alias' => $alias, 'mapping_ok' => $mappingOk, 'total' => $total['value'],
			'counts' => $counts, 'partition_ok' => $partition === $total['value'], 'ready' => $ready ];
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$engine = $services->getSearchEngineFactory()->create();
		if ( !$engine instanceof CirrusSearch ) {
			$this->fatalError( 'The default engine must be CirrusSearch.' );
		}
		$connection = $engine->getConnection();
		$base = $engine->getConfig()->get( SearchConfig::INDEX_BASE_NAME );
		$report = [
			'wiki' => WikiMap::getCurrentWikiId(),
			'language' => $services->getContentLanguage()->getCode(),
			'indexes' => [],
			'ready' => true,
		];
		try {
			$total = 0;
			foreach ( array_unique( $connection->getAllIndexSuffixes() ) as $suffix ) {
				$index = $connection->getIndex( $base, $suffix );
				$row = self::auditIndex( $connection->getClient(), $index->getName() );
				$report['indexes'][$suffix] = $row;
				$report['ready'] = $report['ready'] && $row['ready'];
				$total += $row['total'];
			}
			$report['ready'] = $report['ready'] && $total > 0;
		} catch ( Throwable $e ) {
			// Error category only: exception messages can contain backend URLs
			// or query details and do not belong in this shareable report.
			$report['ready'] = false;
			$report['error_class'] = get_class( $e );
		}
		$this->output( json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n" );
		return !$this->hasOption( 'require-ready' ) || $report['ready'];
	}
}

$maintClass = AuditNativeSearchTypes::class;
require_once RUN_MAINTENANCE_IF_MAIN;
