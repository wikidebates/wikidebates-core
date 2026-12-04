<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Search\GroupedSearch;
use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;
use MediaWiki\Extension\Wikidebates\Search\SearchProfile;
use MediaWiki\Extension\Wikidebates\Search\SearchPageClassifier;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\Extension\Wikidebates\SemanticSearchClient;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

// Exercise the exact candidate from a private checkout before deployment.
$clientFile = dirname( __DIR__ ) . '/src/SemanticSearchClient.php';
if ( !class_exists( SemanticSearchClient::class, false ) ) {
	require_once $clientFile;
}
if ( realpath( ( new ReflectionClass( SemanticSearchClient::class ) )->getFileName() ) !== realpath( $clientFile ) ) {
	throw new RuntimeException( 'Unexpected semantic client path.' );
}
$templateFile = dirname( __DIR__ ) . '/src/TemplateSyntax.php';
if ( !class_exists( TemplateSyntax::class, false ) ) {
	require_once $templateFile;
}
if ( realpath( ( new ReflectionClass( TemplateSyntax::class ) )->getFileName() ) !== realpath( $templateFile ) ) {
	throw new RuntimeException( 'Unexpected template parser path.' );
}
foreach ( [ 'DebateCompletion', 'PublicSearchPage', 'NativeSearchRanking', 'SearchProfile', 'SearchCategoryLookup', 'SearchPageClassifier', 'GroupedSearch' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\Search\\' . $name;
	$file = dirname( __DIR__ ) . '/src/Search/' . $name . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected experimental class path.' );
	}
}

/** Paired live comparison of equivalent classification policies, not a ranking experiment. */
class BenchmarkSearchClassification extends Maintenance {
	private const LEAVES = [
		'cirrus_text' => [ 'cirrus.text' ],
		'cirrus_completion' => [ 'cirrus.completion' ],
		'page_read' => [ 'page.read' ],
		'page_classify' => [ 'page.classify' ],
		'category_lookup' => [ 'page.category_lookup' ],
		'semantic_socket' => [ 'semantic.socket' ],
		'semantic_eligibility' => [ 'semantic.eligibility' ],
		'ranking' => [ 'rank.lexical', 'rank.debates', 'rank.arguments_v2' ],
	];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Compare five parser and category classification policies on frozen validation queries.' );
		$this->addOption( 'socket', 'Private Unix socket.', true, true );
		$this->addOption( 'output', 'New private JSON report.', true, true );
	}

	private static function cases( string $lang ): array {
		$fixture = json_decode( file_get_contents( dirname( __DIR__ ) .
			'/tests/fixtures/native-debate-validation-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
		$cases = $fixture['wikis'][$lang] ?? [];
		if ( $fixture['version'] !== 1 || count( $cases ) !== 40 ) {
			throw new RuntimeException( 'Unexpected validation fixture.' );
		}
		$ids = [];
		foreach ( $cases as $case ) {
			if ( !is_string( $case['id'] ?? null ) || isset( $ids[$case['id']] ) ||
				!is_string( $case['query'] ?? null ) || !is_string( $case['kind'] ?? null ) ||
				!NativeSearchRanking::supports( $case['query'] ) ) {
				throw new RuntimeException( 'Invalid validation case.' );
			}
			$ids[$case['id']] = true;
		}
		return $cases;
	}

	private static function distribution( array $values ): array {
		if ( !$values ) {
			return [];
		}
		sort( $values, SORT_NUMERIC );
		$n = count( $values );
		return [
			'n' => $n, 'mean_ms' => array_sum( $values ) / $n,
			'median_ms' => $values[(int)ceil( .5 * $n ) - 1],
			'p95_ms' => $values[(int)ceil( .95 * $n ) - 1],
			'max_ms' => $values[$n - 1],
		];
	}

	private static function summarize( string $lang, array $rows ): array {
		$healthy = array_values( array_filter( $rows, static fn ( $row ) => $row['healthy'] ) );
		$n = count( $healthy );
		$times = array_column( $healthy, 'total_ms' );
		$total = array_sum( $times );
		$stages = $counters = $breakdown = $statuses = $argumentStatuses = [];
		foreach ( $rows as $row ) {
			$status = $row['result']['semantic_status'];
			$argumentStatus = $row['result']['argument_semantic_status'];
			$statuses[$status] = ( $statuses[$status] ?? 0 ) + 1;
			$argumentStatuses[$argumentStatus] = ( $argumentStatuses[$argumentStatus] ?? 0 ) + 1;
		}
		foreach ( $healthy as $row ) {
			foreach ( $row['profile']['stages'] as $name => $stage ) {
				$stages[$name] ??= [ 'calls' => 0, 'values' => [] ];
				$stages[$name]['calls'] += $stage['calls'];
				$stages[$name]['values'][] = $stage['ms'];
			}
			foreach ( $row['profile']['counters'] as $name => $value ) {
				$counters[$name] = ( $counters[$name] ?? 0 ) + $value;
			}
			foreach ( $row['breakdown_ms'] as $name => $value ) {
				$breakdown[$name] = ( $breakdown[$name] ?? 0.0 ) + $value;
			}
		}
		foreach ( $stages as &$stage ) {
			$values = $stage['values'];
			$sum = array_sum( $values );
			$stage['queries_present'] = count( $values );
			$stage['mean_ms_per_query'] = $sum / $n;
			$stage['mean_ms_per_call'] = $sum / $stage['calls'];
			$stage['when_present'] = self::distribution( $values );
			unset( $stage['values'] );
		}
		unset( $stage );
		foreach ( $breakdown as &$value ) {
			$value = [ 'mean_ms_per_query' => $value / $n, 'share_pct' => 100 * $value / $total ];
		}
		unset( $value );
		return [
			'wiki' => $lang, 'fixture' => 'native-debate-validation-v1',
			'expected_cases' => 40, 'cases' => count( $rows ), 'healthy' => $n,
			'degraded' => count( $rows ) - $n, 'total' => self::distribution( $times ),
			'semantic_statuses' => $statuses, 'argument_semantic_statuses' => $argumentStatuses,
			'nonoverlapping_breakdown' => $breakdown, 'stages_including_nested' => $stages,
			'counters' => $counters,
		];
	}

	private static function capture( RequestContext $context, SemanticSearchClient $client, array $case, string $mode ): array {
		$profile = new SearchProfile();
		$start = hrtime( true );
		$result = GroupedSearch::find( $context, $case['query'], 5, $client, true, true, null, true, null, $profile, $mode );
		$total = ( hrtime( true ) - $start ) / 1000000;
		$data = $profile->snapshot();
		$breakdown = [];
		foreach ( self::LEAVES as $name => $stages ) {
			$breakdown[$name] = 0.0;
			foreach ( $stages as $stage ) {
				$breakdown[$name] += $data['stages'][$stage]['ms'] ?? 0.0;
			}
		}
		$breakdown['other'] = $total - array_sum( $breakdown );
		$errors = array_filter( $data['counters'], static fn ( $key ) => str_starts_with( $key, 'errors.' ),
			ARRAY_FILTER_USE_KEY );
		$healthy = $result['status'] === 'ok' &&
			in_array( $result['semantic_status'], [ 'ok', 'skipped' ], true ) &&
			in_array( $result['argument_semantic_status'], [ 'ok', 'skipped' ], true ) &&
			!array_sum( $errors ) && $breakdown['other'] >= 0 &&
			!( $data['counters']['page.category_query_failed'] ?? 0 ) &&
			!( $data['counters']['page.category_unprepared'] ?? 0 ) &&
			!( $data['counters']['page.category_unavailable'] ?? 0 );
		return $case + [
			'healthy' => $healthy, 'total_ms' => $total, 'breakdown_ms' => $breakdown,
			'profile' => $data, 'result' => $result,
			'classification_total_ms' => $breakdown['page_classify'] + $breakdown['category_lookup'],
		];
	}

	private static function comparableCounts( array $row ): array {
		return [
			'counters' => array_filter( $row['profile']['counters'],
				static fn ( $key ) => !str_starts_with( $key, 'page.classification_' ) &&
					!str_starts_with( $key, 'page.category_' ), ARRAY_FILTER_USE_KEY ),
			'stage_calls' => array_map( static fn ( $stage ) => $stage['calls'],
				array_diff_key( $row['profile']['stages'], [ 'page.category_lookup' => true ] ) ),
		];
	}

	private static function comparison( string $lang, array $pairs ): array {
		$byMode = array_fill_keys( SearchPageClassifier::MODES, [] );
		$comparisons = [];
		$matched = 0;
		$healthy = 0;
		$resultDifferences = 0;
		$countDifferences = 0;
		foreach ( $pairs as $pair ) {
			foreach ( $pair['modes'] as $mode => $row ) {
				$byMode[$mode][] = $row;
			}
			$healthy += (int)$pair['healthy'];
			$matched += (int)$pair['comparable'];
			if ( $pair['healthy'] ) {
				$resultDifferences += (int)!$pair['same_results'];
				$countDifferences += (int)!$pair['same_counts'];
			}
		}

		$modes = [];
		foreach ( $byMode as $mode => $rows ) {
			$modes[$mode] = self::summarize( $lang, $rows );
			$modes[$mode]['classification_total'] = self::distribution( array_column(
				array_values( array_filter( $rows, static fn ( $row ) => $row['healthy'] ) ),
				'classification_total_ms' ) );
			if ( $mode === 'reference' ) {
				continue;
			}
			$stats = [
				'healthy_pairs' => 0, 'comparable' => 0, 'result_differences' => 0,
				'count_differences' => 0, 'faster_cases' => 0, 'differing_cases' => [],
			];
			$saved = $classifySaved = [];
			foreach ( $pairs as $pair ) {
				$reference = $pair['modes']['reference'];
				$row = $pair['modes'][$mode];
				$check = $pair['comparisons'][$mode];
				if ( !$check['healthy'] ) {
					continue;
				}
				$stats['healthy_pairs']++;
				$stats['result_differences'] += (int)!$check['same_results'];
				$stats['count_differences'] += (int)!$check['same_counts'];
				if ( !$check['comparable'] ) {
					$stats['differing_cases'][] = $pair['id'];
					continue;
				}
				$stats['comparable']++;
				$delta = $reference['total_ms'] - $row['total_ms'];
				$saved[] = $delta;
				$classifySaved[] = $reference['classification_total_ms'] - $row['classification_total_ms'];
				$stats['faster_cases'] += (int)( $delta > 0 );
			}
			$comparisons[$mode] = $stats + [
				'total_saved_ms' => self::distribution( $saved ),
				'classification_saved_ms' => self::distribution( $classifySaved ),
			];
		}
		return [
			'wiki' => $lang, 'fixture' => 'native-debate-validation-v1', 'expected_cases' => 40,
			'cases' => count( $pairs ), 'healthy' => $healthy, 'comparable' => $matched,
			'result_differences' => $resultDifferences, 'count_differences' => $countDifferences,
			'modes' => $modes, 'paired_comparison' => $comparisons,
		];
	}

	/** Ten counterbalanced orders, each policy appears twice in each position. */
	private static function order( int $i, string $lang ): array {
		$modes = SearchPageClassifier::MODES;
		$n = count( $modes );
		$index = ( $i + ( $lang === 'en' ? 5 : 0 ) ) % ( 2 * $n );
		$indices = [ 0, 1, 4, 2, 3 ];
		$order = array_map( static fn ( $offset ) => $modes[( $offset + $index ) % $n], $indices );
		return $index >= $n ? array_reverse( $order ) : $order;
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$socket = (string)$this->getOption( 'socket' );
		$output = (string)$this->getOption( 'output' );
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || WikiMap::getCurrentWikiId() !== $lang . 'wikidebates' ||
			!str_starts_with( $socket, '/' ) || str_contains( $socket, "\0" ) ||
			$output === '' || file_exists( $output ) || is_link( $output ) || !is_dir( dirname( $output ) ) ) {
			$this->fatalError( 'Unexpected wiki, socket or output path.' );
		}
		$cases = self::cases( $lang );
		$context = RequestContext::getMain();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		$client = new SemanticSearchClient( $socket, 150 );
		$probe = $client->searchNative( $lang, $cases[0]['query'], 20 );
		if ( $probe['status'] !== 'ok' || $probe['debate_status'] !== 'ok' || !$probe['candidates'] ||
			count( $probe['results'] ) !== 3 || in_array( [], $probe['results'], true ) ) {
			$this->fatalError( 'Combined search not ready.' );
		}
		usleep( 250000 );
		$pairs = [];
		$consecutiveFailures = 0;
		foreach ( $cases as $i => $case ) {
			$order = self::order( $i, $lang );
			$modes = [];
			foreach ( $order as $mode ) {
				$modes[$mode] = self::capture( $context, $client, $case, $mode );
				usleep( 250000 );
			}
			$reference = $modes['reference'];
			$healthy = $sameResults = $sameCounts = true;
			$checks = [];
			foreach ( $modes as $mode => $row ) {
				$pairHealthy = $reference['healthy'] && $row['healthy'];
				$resultsEqual = $row['result'] === $reference['result'];
				$countsEqual = self::comparableCounts( $row ) === self::comparableCounts( $reference );
				$healthy = $healthy && $pairHealthy;
				$sameResults = $sameResults && $resultsEqual;
				$sameCounts = $sameCounts && $countsEqual;
				if ( $mode !== 'reference' ) {
					$checks[$mode] = [
						'healthy' => $pairHealthy, 'same_results' => $resultsEqual, 'same_counts' => $countsEqual,
						'comparable' => $pairHealthy && $resultsEqual && $countsEqual,
					];
				}
			}
			$comparable = $healthy && $sameResults && $sameCounts;
			$pairs[] = $case + [
				'order' => $order, 'modes' => $modes, 'healthy' => $healthy,
				'same_results' => $sameResults, 'same_counts' => $sameCounts, 'comparable' => $comparable,
				'comparisons' => $checks,
			];
			$consecutiveFailures = $healthy ? 0 : $consecutiveFailures + 1;
			if ( $consecutiveFailures >= 3 ) {
				break;
			}
		}
		$summary = self::comparison( $lang, $pairs );
		$json = json_encode( [ 'summary' => $summary, 'rows' => $pairs ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.search-profile-' );
		if ( $tmp === false ) {
			$this->fatalError( 'Cannot create report.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) || !link( $tmp, $output ) ) {
				$this->fatalError( 'Cannot publish new report.' );
			}
		} finally {
			unlink( $tmp );
		}
		$brief = $summary;
		foreach ( $brief['modes'] as &$mode ) {
			$mode = [
				'healthy' => $mode['healthy'], 'total' => $mode['total'],
				'classification' => $mode['classification_total'],
				'category_lookup' => $mode['stages_including_nested']['page.category_lookup'] ?? [],
				'category_counters' => array_filter( $mode['counters'],
					static fn ( $key ) => str_starts_with( $key, 'page.category_' ), ARRAY_FILTER_USE_KEY ),
				'executed' => $mode['counters']['page.classification_executed'] ?? 0,
				'cache_hits' => $mode['counters']['page.classification_cache_hit'] ?? 0,
			];
		}
		unset( $mode );
		$this->output( json_encode( $brief, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
		if ( $summary['healthy'] !== 40 ||
			$summary['paired_comparison']['fast']['comparable'] !== 40 ||
			$summary['paired_comparison']['fast-memo']['comparable'] !== 40 ) {
			$this->fatalError( 'Incomplete, degraded or differing parser comparison; report retained.' );
		}
		// Category differences are the experiment's subject, not a harness failure.
		if ( $summary['comparable'] !== 40 ) {
			$this->output( "Category differences detected; do not enable this classification policy without review.\n" );
		}
	}
}

$maintClass = BenchmarkSearchClassification::class;
require_once RUN_MAINTENANCE_IF_MAIN;
