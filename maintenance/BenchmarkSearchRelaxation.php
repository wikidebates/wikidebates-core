<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Search\GroupedSearch;
use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;
use MediaWiki\Extension\Wikidebates\Search\SearchProfile;
use MediaWiki\Extension\Wikidebates\Search\SearchRelaxationStudy;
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
foreach ( [ 'DebateCompletion', 'PublicSearchPage', 'NativeSearchRanking', 'SearchProfile', 'SearchPageClassifier', 'GroupedSearch', 'SearchRelaxationStudy' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\Search\\' . $name;
	$file = dirname( __DIR__ ) . '/src/Search/' . $name . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected experimental class path.' );
	}
}

/** Capture existing retrieval once and replay omission of relaxed sources. */
class BenchmarkSearchRelaxation extends Maintenance {
	private const FIXTURES = [ 'native-search-holdout-v1', 'native-debate-validation-v1' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Measure the contribution and gross cost of relaxed full-text searches.' );
		$this->addOption( 'socket', 'Private Unix socket.', true, true );
		$this->addOption( 'output', 'New private JSON report.', true, true );
	}

	private static function cases( string $lang ): array {
		$cases = $seen = [];
		foreach ( self::FIXTURES as $name ) {
			$file = dirname( __DIR__ ) . '/tests/fixtures/' . $name . '.json';
			$data = json_decode( file_get_contents( $file ), true, 32, JSON_THROW_ON_ERROR );
			if ( $data['version'] !== 1 || count( $data['wikis'][$lang] ?? [] ) !== 40 ) {
				throw new RuntimeException( 'Unexpected frozen fixture.' );
			}
			foreach ( $data['wikis'][$lang] as $case ) {
				if ( !is_string( $case['id'] ?? null ) || isset( $seen[$case['id']] ) ||
					!is_string( $case['query'] ?? null ) || !NativeSearchRanking::supports( $case['query'] ) ) {
					throw new RuntimeException( 'Invalid frozen case.' );
				}
				$seen[$case['id']] = true;
				$cases[] = $case + [ 'fixture' => $name ];
			}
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

	private static function summarize( array $rows ): array {
		$healthy = array_values( array_filter( $rows, static fn ( $row ) => $row['healthy'] ) );
		$counters = [ 'cirrus_text_calls' => 0, 'completion_calls' => 0 ];
		$relaxed = [];
		foreach ( [ 'debates', 'arguments' ] as $group ) {
			$relaxed[$group] = [ 'calls' => 0, 'empty_native' => 0, 'empty_relaxed' => 0, 'ms' => 0.0 ];
		}
		foreach ( $healthy as $row ) {
			$stages = $row['profile']['stages'];
			$counters['cirrus_text_calls'] += $stages['cirrus.text']['calls'] ?? 0;
			$counters['completion_calls'] += $stages['cirrus.completion']['calls'] ?? 0;
			foreach ( [ 'debates', 'arguments' ] as $group ) {
				$stage = $stages['lexical.' . $group . '.relaxed'] ?? null;
				if ( $stage !== null ) {
					$relaxed[$group]['calls'] += $stage['calls'];
					$relaxed[$group]['ms'] += $stage['ms'];
					$relaxed[$group]['empty_native'] += (int)!$row['sources'][$group]['native'];
					$relaxed[$group]['empty_relaxed'] += (int)!$row['sources'][$group]['relaxed'];
				}
			}
		}
		$modes = [];
		foreach ( SearchRelaxationStudy::MODES as $mode ) {
			$stats = [
				'comparable' => 0, 'requires_live_capture' => 0, 'changed_queries' => 0,
				'changed_groups' => [ 'debates' => 0, 'arguments' => 0 ],
				'top1_changed' => [ 'debates' => 0, 'arguments' => 0 ],
				'lost_all' => [ 'debates' => 0, 'arguments' => 0 ],
				'lost_items' => [ 'debates' => 0, 'arguments' => 0 ],
				'added_items' => [ 'debates' => 0, 'arguments' => 0 ],
				'negative_nonempty' => [ 'debates' => 0, 'arguments' => 0 ],
				'omitted_calls' => [ 'debates' => 0, 'arguments' => 0 ],
			];
			$saved = [];
			foreach ( $healthy as $row ) {
				$result = $row['modes'][$mode];
				if ( !$result['comparable'] ) {
					$stats['requires_live_capture']++;
					continue;
				}
				$stats['comparable']++;
				$saved[] = $result['gross_removed_ms'];
				foreach ( $result['omitted_groups'] as $group ) {
					$stats['omitted_calls'][$group]++;
				}
				$changed = false;
				foreach ( [ 'debates', 'arguments' ] as $group ) {
					$before = $row['result'][$group];
					$after = $result[$group];
					$changed = $changed || $before !== $after;
					$stats['changed_groups'][$group] += (int)( $before !== $after );
					$stats['top1_changed'][$group] += (int)( ( $before[0] ?? null ) !== ( $after[0] ?? null ) );
					$stats['lost_all'][$group] += (int)( $before && !$after );
					$a = array_column( $before, 'page_id' );
					$b = array_column( $after, 'page_id' );
					$stats['lost_items'][$group] += count( array_diff( $a, $b ) );
					$stats['added_items'][$group] += count( array_diff( $b, $a ) );
					$stats['negative_nonempty'][$group] += (int)( $row['kind'] === 'negative' && $after );
				}
				$stats['changed_queries'] += (int)$changed;
			}
			$modes[$mode] = $stats + [ 'gross_removed_stage_time' => self::distribution( $saved ) ];
		}
		return [
			'cases' => count( $rows ), 'healthy' => count( $healthy ), 'degraded' => count( $rows ) - count( $healthy ),
			'baseline_total' => self::distribution( array_column( $healthy, 'total_ms' ) ),
			'baseline_calls' => $counters, 'relaxed_stages' => $relaxed, 'modes' => $modes,
		];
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
		$rows = [];
		$consecutiveFailures = 0;
		foreach ( $cases as $case ) {
			$sources = null;
			$profile = new SearchProfile();
			$start = hrtime( true );
			$result = GroupedSearch::find( $context, $case['query'], 5, $client, true, true, null, true, null, $profile,
				'fast-memo', static function ( array $data ) use ( &$sources ) { $sources = $data; } );
			$total = ( hrtime( true ) - $start ) / 1000000;
			$measured = $profile->snapshot();
			$errors = array_filter( $measured['counters'],
				static fn ( $key ) => str_starts_with( $key, 'errors.' ), ARRAY_FILTER_USE_KEY );
			$healthy = $sources !== null && $result['status'] === 'ok' &&
				in_array( $result['semantic_status'], [ 'ok', 'skipped' ], true ) &&
				in_array( $result['argument_semantic_status'], [ 'ok', 'skipped' ], true ) && !array_sum( $errors );
			$modes = [];
			if ( $healthy ) {
				foreach ( SearchRelaxationStudy::MODES as $mode ) {
					$modes[$mode] = SearchRelaxationStudy::replay( $case['query'], $lang, $sources, $measured['stages'], $mode );
				}
				if ( !$modes['reference']['comparable'] ||
					$modes['reference']['debates'] !== $result['debates'] ||
					$modes['reference']['arguments'] !== $result['arguments'] ) {
					$this->fatalError( 'Reference replay differs from live output: ' . $case['id'] );
				}
			}
			$rows[] = $case + [
				'healthy' => $healthy, 'total_ms' => $total, 'profile' => $measured, 'result' => $result,
				'sources' => $sources, 'modes' => $modes,
			];
			$consecutiveFailures = $healthy ? 0 : $consecutiveFailures + 1;
			if ( $consecutiveFailures >= 3 ) {
				break;
			}
			usleep( 250000 );
		}
		$summary = [ 'wiki' => $lang, 'purpose' => 'offline-relaxation-replay', 'expected_cases' => count( $cases ) ]
			+ self::summarize( $rows );
		foreach ( self::FIXTURES as $name ) {
			$summary['by_fixture'][$name] = self::summarize(
				array_values( array_filter( $rows, static fn ( $row ) => $row['fixture'] === $name ) ) );
		}
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.relaxation-study-' );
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
		unset( $brief['by_fixture'] );
		$this->output( json_encode( $brief, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
		if ( $summary['healthy'] !== count( $cases ) ) {
			$this->fatalError( 'Incomplete or degraded capture; report retained.' );
		}
	}
}

$maintClass = BenchmarkSearchRelaxation::class;
require_once RUN_MAINTENANCE_IF_MAIN;
