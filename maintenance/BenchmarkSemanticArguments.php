<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

// Load the experimental candidate engine before extension autoloading, so this
// maintenance comparison works from the private clone without deployment.
foreach ( [ 'SemanticSearchClient', 'SemanticCandidateRanking', 'ArgumentCandidatePolarity', 'ArgumentCandidates' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\' . $name;
	if ( !class_exists( $class, false ) ) {
		require_once dirname( __DIR__ ) . '/src/' . $name . '.php';
	}
}

/** Compare both real candidate paths in a CLI process; no page edits or config changes. */
class BenchmarkSemanticArguments extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only paired comparison of lexical and hybrid argument suggestions.' );
		$this->addOption( 'queries', 'JSON array of cases (or an object containing queries), with lang and query/title.', true, true );
		$this->addOption( 'socket', 'Absolute private Unix socket path.', true, true );
		$this->addOption( 'output', 'New private JSON report file; never overwrite.', true, true );
		$this->addOption( 'min-score', 'Experimental E5 threshold, default 0.90.', false, true );
		$this->addOption( 'rounds', 'Paired rounds, default 2 (1..4).', false, true );
		$this->addOption( 'limit', 'Maximum cases per wiki, default 100 (1..500).', false, true );
	}

	private static function stats( array $values ): ?array {
		if ( !$values ) {
			return null;
		}
		sort( $values, SORT_NUMERIC );
		$p = static fn ( float $q ): float => round( $values[(int)ceil( $q * count( $values ) ) - 1], 3 );
		return [
			'n' => count( $values ), 'median_ms' => $p( 0.5 ), 'p95_ms' => $p( 0.95 ),
			'max_ms' => $p( 1.0 ),
		];
	}

	private static function summarize( array $rows, string $mode ): array {
		$times = [];
		$missing = [];
		$degraded = 0;
		$statuses = [];
		$counts = 0;
		$empty = 0;
		foreach ( $rows as $row ) {
			$r = $row[$mode];
			$times[] = $r['ms'];
			$statuses[$r['status']] = ( $statuses[$r['status']] ?? 0 ) + 1;
			$degraded += (int)!$r['complete'];
			if ( $r['status'] === 'missing' ) {
				$missing[] = $r['ms'];
				$counts += count( $r['items'] );
				$empty += (int)!$r['items'];
			}
		}
		return [
			'all' => self::stats( $times ), 'missing' => self::stats( $missing ),
			'statuses' => $statuses, 'incomplete' => $degraded,
			'mean_suggestions_missing' => $missing ? round( $counts / count( $missing ), 3 ) : null,
			'empty_missing' => $empty,
		];
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$wiki = WikiMap::getCurrentWikiId();
		$expected = [ 'fr' => 'frwikidebates', 'en' => 'enwikidebates' ];
		$socket = (string)$this->getOption( 'socket' );
		$output = (string)$this->getOption( 'output' );
		$threshold = $this->getOption( 'min-score', '0.90' );
		$rounds = (int)$this->getOption( 'rounds', 2 );
		$limit = (int)$this->getOption( 'limit', 100 );
		$config = AutoParentLink::supportedConfig( $lang );
		if ( !isset( $expected[$lang] ) || $wiki !== $expected[$lang] || $config === null ||
			!str_starts_with( $socket, '/' ) || !is_numeric( $threshold ) ||
			!is_finite( (float)$threshold ) || (float)$threshold < -1 || (float)$threshold > 1 ||
			$rounds < 1 || $rounds > 4 || $limit < 1 || $limit > 500 ||
			file_exists( $output ) || is_link( $output ) ) {
			$this->fatalError( 'Invalid wiki, socket, options or existing output.' );
		}
		$source = dirname( __DIR__ ) . '/src/ArgumentCandidates.php';
		if ( realpath( ( new ReflectionClass( ArgumentCandidates::class ) )->getFileName() ) !== realpath( $source ) ) {
			$this->fatalError( 'Experimental candidate engine was not loaded from the requested checkout.' );
		}
		$input = json_decode( file_get_contents( $this->getOption( 'queries' ) ), true, 64, JSON_THROW_ON_ERROR );
		$cases = $input['queries'] ?? $input;
		if ( !is_array( $cases ) || !array_is_list( $cases ) ) {
			$this->fatalError( 'Expected a JSON list or an object containing a queries list.' );
		}
		$selected = [];
		foreach ( $cases as $i => $case ) {
			if ( !is_array( $case ) ) {
				$this->fatalError( 'Invalid query record.' );
			}
			$language = $case['lang'] ?? $case['wiki'] ?? null;
			if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
				$this->fatalError( 'Query record lacks a supported lang/wiki field.' );
			}
			if ( $language !== $lang ) {
				continue;
			}
			$query = $case['query'] ?? $case['title'] ?? null;
			if ( !is_string( $query ) || trim( $query ) === '' || strlen( $query ) > 255 ) {
				$this->fatalError( 'Invalid query text.' );
			}
			$selected[] = [ 'input_index' => $i, 'case_id' => $case['id'] ?? $i, 'query' => $query ];
		}
		$available = count( $selected );
		$selected = array_slice( $selected, 0, $limit );
		if ( !$selected ) {
			$this->fatalError( 'No queries for current wiki.' );
		}
		$context = new RequestContext();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		// Retrieval comparison only, not a simulation of attachment or parent
		// authorization. The sentinel excludes no real page from either ranking.
		$sentinel = Title::newFromText( 'WD semantic comparison ' . bin2hex( random_bytes( 12 ) ) );
		if ( !$sentinel || $sentinel->getArticleID( IDBAccessObject::READ_LATEST ) !== 0 ) {
			$this->fatalError( 'Unable to construct unused comparison context.' );
		}
		$parent = [ 'title' => $sentinel, 'config' => $config ];
		$settings = [
			'lexical' => [ 'socket' => false, 'timeout' => 150, 'minimum' => (float)$threshold ],
			'hybrid' => [ 'socket' => $socket, 'timeout' => 150, 'minimum' => (float)$threshold ],
		];
		$run = static function ( string $query, string $mode ) use ( $context, $parent, $settings ): array {
			$t = hrtime( true );
			$result = ArgumentCandidates::find( $context, $query, $parent, $settings[$mode] );
			$ms = ( hrtime( true ) - $t ) / 1e6;
			$items = $result['exact'] ? [ $result['exact'] ] : $result['similar'];
			$publicItem = static fn ( array $item ): array => [
				'page_id' => (int)explode( ':', $item['selection'], 2 )[0], 'title' => $item['title'],
			];
			return [
				'ms' => round( $ms, 3 ), 'status' => $result['status'],
				'complete' => $result['searchAvailable'] && ( $result['cacheable'] ?? true ),
				// Historical evaluators keep interpreting items as visible results (max 5).
				'items' => array_map( $publicItem, $items ),
				'additional_items' => array_map( $publicItem, $result['additionalSimilar'] ?? [] ),
			];
		};
		$rows = [];
		for ( $round = 0; $round < $rounds; $round++ ) {
			foreach ( $selected as $i => $case ) {
				$row = $case + [ 'round' => $round + 1 ];
				// Alternate the order to reduce systematic warm-cache bias.
				$order = ( $i + $round ) % 2 === 0 ? [ 'lexical', 'hybrid' ] : [ 'hybrid', 'lexical' ];
				foreach ( $order as $mode ) {
					$row[$mode] = $run( $case['query'], $mode );
				}
				$rows[] = $row;
				$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				usleep( 20000 );
			}
		}
		$summary = [
			'wiki' => $lang, 'available_cases' => $available, 'cases' => count( $selected ),
			'rounds' => $rounds, 'threshold' => (float)$threshold,
			'lexical' => self::summarize( $rows, 'lexical' ),
			'hybrid' => self::summarize( $rows, 'hybrid' ),
		];
		// The phase-3 gold labels are deliberately not inferred from field names.
		// Input indices allow a separate, explicit evaluation of those labels.
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.hybrid-' );
		if ( $tmp === false ) {
			$this->fatalError( 'Unable to create report.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) || !link( $tmp, $output ) ) {
				$this->fatalError( 'Unable to publish complete report.' );
			}
		} finally {
			unlink( $tmp );
		}
		$this->output( json_encode( $summary, JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = BenchmarkSemanticArguments::class;
require_once RUN_MAINTENANCE_IF_MAIN;
