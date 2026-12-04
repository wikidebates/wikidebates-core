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
foreach ( [ 'DebateCompletion', 'PublicSearchPage', 'NativeSearchRanking', 'SearchProfile', 'SearchPageClassifier', 'GroupedCompletion', 'GroupedSearch' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\Search\\' . $name;
	$file = dirname( __DIR__ ) . '/src/Search/' . $name . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected experimental class path.' );
	}
}

/** Paired live comparison of the selected hybrid search with optional strict prefix rescue. */
class BenchmarkDebatePrefix extends Maintenance {
	private const FIXTURES = [ 'native-search-holdout-v1', 'native-debate-validation-v1' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Measure debate prefix recovery and current semantic candidate verification.' );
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

	private static function capture( RequestContext $context, SemanticSearchClient $client, array $case, string $mode ): array {
		$sources = null;
		$profile = new SearchProfile();
		$start = hrtime( true );
		$result = GroupedSearch::find( $context, $case['query'], 5, $client, true, true, null, true, null, $profile,
			'fast-memo', static function ( array $data ) use ( &$sources ) { $sources = $data; }, 'deferred', $mode === 'prefix' );
		$total = ( hrtime( true ) - $start ) / 1000000;
		$measured = $profile->snapshot();
		$errors = array_filter( $measured['counters'],
			static fn ( $key ) => str_starts_with( $key, 'errors.' ), ARRAY_FILTER_USE_KEY );
		$healthy = $sources !== null && $result['status'] === 'ok' &&
			in_array( $result['semantic_status'], [ 'ok', 'skipped' ], true ) &&
			in_array( $result['argument_semantic_status'], [ 'ok', 'skipped' ], true ) && !array_sum( $errors );
		return [
			'healthy' => $healthy, 'total_ms' => $total, 'profile' => $measured,
			'result' => $result, 'sources' => $sources,
		];
	}

	private static function compare( array $rows ): array {
		$stats = [
			'cases' => count( $rows ), 'healthy_pairs' => 0, 'degraded_pairs' => 0,
			'status_differences' => 0, 'argument_source_differences' => 0,
			'argument_result_differences' => 0, 'debate_result_differences' => 0,
			'debate_membership_differences' => 0, 'debate_top1_changed' => 0,
			'debate_lost_items' => 0, 'debate_added_items' => 0, 'debate_lost_all' => 0,
			'negative_nonempty' => [ 'reference' => [ 'debates' => 0, 'arguments' => 0 ],
				'prefix' => [ 'debates' => 0, 'arguments' => 0 ] ],
			'differing_cases' => [], 'degraded_cases' => [],
			'prefix_attempted' => 0, 'prefix_recovered' => 0, 'prefix_results' => 0,
			'nonempty_debate_changed' => 0, 'debate_source_differences' => 0, 'source_call_differences' => 0,
			'recovered_cases' => [],
		];
		$times = [ 'reference' => [], 'prefix' => [] ];
		$calls = [ 'reference' => [], 'prefix' => [] ];
		$savings = $attemptedCosts = $recoveryCosts = [];
		$verification = [ 'reference' => [], 'prefix' => [] ];
		$keys = [ 'status', 'semantic_status', 'argument_semantic_status' ];
		foreach ( $rows as $row ) {
			$reference = $row['modes']['reference'];
			$candidate = $row['modes']['prefix'];
			if ( !$reference['healthy'] || !$candidate['healthy'] ) {
				$stats['degraded_pairs']++;
				$stats['degraded_cases'][] = $row['id'];
				continue;
			}
			$stats['healthy_pairs']++;
			$a = $reference['result'];
			$b = $candidate['result'];
			$statusChanged = false;
			foreach ( $keys as $key ) {
				$statusChanged = $statusChanged || $a[$key] !== $b[$key];
			}
			$argumentChanged = $a['arguments'] !== $b['arguments'];
			$sourceChanged = $reference['sources']['arguments'] !== $candidate['sources']['arguments'];
			$debateChanged = $a['debates'] !== $b['debates'];
			$oldDebateSources = $reference['sources']['debates'];
			$newDebateSources = $candidate['sources']['debates'];
			unset( $oldDebateSources['prefix'], $newDebateSources['prefix'] );
			$debateSourceChanged = $oldDebateSources !== $newDebateSources;
			$callChanged = false;
			foreach ( [ 'cirrus.text', 'cirrus.completion', 'semantic.socket' ] as $stage ) {
				$callChanged = $callChanged ||
					( $reference['profile']['stages'][$stage]['calls'] ?? 0 ) !==
					( $candidate['profile']['stages'][$stage]['calls'] ?? 0 );
			}
			$stats['debate_source_differences'] += (int)$debateSourceChanged;
			$stats['source_call_differences'] += (int)$callChanged;
			$stats['nonempty_debate_changed'] += (int)( $a['debates'] && $debateChanged );
			if ( !$a['debates'] && $b['debates'] ) {
				$stats['recovered_cases'][] = [
					'id' => $row['id'], 'query' => $row['query'], 'kind' => $row['kind'],
					'debates' => $b['debates'],
				];
			}
			$before = array_column( $a['debates'], 'page_id' );
			$after = array_column( $b['debates'], 'page_id' );
			$lost = count( array_diff( $before, $after ) );
			$added = count( array_diff( $after, $before ) );
			$stats['status_differences'] += (int)$statusChanged;
			$stats['argument_source_differences'] += (int)$sourceChanged;
			$stats['argument_result_differences'] += (int)$argumentChanged;
			$stats['debate_result_differences'] += (int)$debateChanged;
			$stats['debate_membership_differences'] += (int)( $lost || $added );
			$stats['debate_top1_changed'] += (int)( ( $a['debates'][0] ?? null ) !== ( $b['debates'][0] ?? null ) );
			$stats['debate_lost_items'] += $lost;
			$stats['debate_added_items'] += $added;
			$stats['debate_lost_all'] += (int)( $before && !$after );
			if ( $statusChanged || $argumentChanged || $debateChanged || $sourceChanged || $debateSourceChanged || $callChanged ) {
				$stats['differing_cases'][] = [
					'id' => $row['id'], 'statuses' => $statusChanged, 'arguments' => $argumentChanged,
					'argument_sources' => $sourceChanged, 'debates' => $debateChanged,
					'debate_sources' => $debateSourceChanged, 'source_calls' => $callChanged,
					'debates_lost' => $lost, 'debates_added' => $added,
				];
			}
			foreach ( $row['modes'] as $mode => $capture ) {
				$times[$mode][] = $capture['total_ms'];
				$stages = $capture['profile']['stages'];
				$counters = $capture['profile']['counters'];
				foreach ( [ 'debates', 'arguments' ] as $group ) {
					foreach ( [ 'received', 'verified' ] as $key ) {
						$name = 'semantic.' . $group . '.' . $key;
						$verification[$mode][$name] = ( $verification[$mode][$name] ?? 0 ) + ( $counters[$name] ?? 0 );
					}
				}
				foreach ( [ 'cirrus.text', 'cirrus.completion', 'lexical.debates.relaxed',
					'lexical.arguments.relaxed', 'semantic.socket' ] as $stage ) {
					$calls[$mode][$stage] = ( $calls[$mode][$stage] ?? 0 ) + ( $stages[$stage]['calls'] ?? 0 );
				}
				$calls[$mode]['page.cache_miss'] = ( $calls[$mode]['page.cache_miss'] ?? 0 ) +
					( $counters['page.cache_miss'] ?? 0 );
				if ( $row['kind'] === 'negative' ) {
					foreach ( [ 'debates', 'arguments' ] as $group ) {
						$stats['negative_nonempty'][$mode][$group] += (int)(bool)$capture['result'][$group];
					}
				}
			}
			$delta = $reference['total_ms'] - $candidate['total_ms'];
			$savings[] = $delta;
			$counters = $candidate['profile']['counters'];
			foreach ( [ 'attempted', 'recovered', 'results' ] as $key ) {
				$stats['prefix_' . $key] += $counters['prefix.' . $key] ?? 0;
			}
			if ( !empty( $counters['prefix.attempted'] ) ) {
				$attemptedCosts[] = $candidate['profile']['stages']['prefix.debates']['ms'];
			}
			if ( !empty( $counters['prefix.recovered'] ) ) {
				$recoveryCosts[] = -$delta;
			}
		}
		return $stats + [
			'latency' => array_map( [ self::class, 'distribution' ], $times ),
			'calls' => $calls,
			'paired_saved_ms' => self::distribution( $savings ),
			'verification' => $verification,
			'prefix_stage_ms' => self::distribution( $attemptedCosts ),
			'paired_extra_when_recovered_ms' => self::distribution( $recoveryCosts ),
			'faster_pairs' => count( array_filter( $savings, static fn ( $delta ) => $delta > 0 ) ),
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
		foreach ( $cases as $i => $case ) {
			$order = ( $i + ( $lang === 'en' ? 1 : 0 ) ) % 2 === 0
				? [ 'reference', 'prefix' ] : [ 'prefix', 'reference' ];
			$modes = [];
			foreach ( $order as $mode ) {
				$modes[$mode] = self::capture( $context, $client, $case, $mode );
				usleep( 250000 );
			}
			$healthy = $modes['reference']['healthy'] && $modes['prefix']['healthy'];
			$rows[] = $case + [ 'healthy' => $healthy, 'order' => $order, 'modes' => $modes ];
			$consecutiveFailures = $healthy ? 0 : $consecutiveFailures + 1;
			if ( $consecutiveFailures >= 3 ) {
				break;
			}
		}
		$summary = [ 'wiki' => $lang, 'purpose' => 'live-debate-prefix-comparison', 'expected_cases' => count( $cases ) ]
			+ self::compare( $rows );
		foreach ( self::FIXTURES as $name ) {
			$summary['by_fixture'][$name] = self::compare(
				array_values( array_filter( $rows, static fn ( $row ) => $row['fixture'] === $name ) ) );
		}
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.debate-prefix-' );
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
		if ( $summary['healthy_pairs'] !== count( $cases ) ) {
			$this->fatalError( 'Incomplete or degraded comparison; report retained.' );
		}
	}
}

$maintClass = BenchmarkDebatePrefix::class;
require_once RUN_MAINTENANCE_IF_MAIN;
