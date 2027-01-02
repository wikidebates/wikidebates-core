<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Search\GroupedSearch;
use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;
use MediaWiki\Extension\Wikidebates\Search\SearchProfile;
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
foreach ( [ 'DebateCompletion', 'PublicSearchPage', 'NativeSearchRanking', 'SearchProfile', 'GroupedSearch' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\Search\\' . $name;
	$file = dirname( __DIR__ ) . '/src/Search/' . $name . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected experimental class path.' );
	}
}

/** Attribute grouped V2 latency to existing operations without changing ranking. */
class BenchmarkSearchProfile extends Maintenance {
	private const LEAVES = [
		'cirrus_text' => [ 'cirrus.text' ],
		'cirrus_completion' => [ 'cirrus.completion' ],
		'page_read' => [ 'page.read' ],
		'page_classify' => [ 'page.classify' ],
		'semantic_socket' => [ 'semantic.socket' ],
		'semantic_eligibility' => [ 'semantic.eligibility' ],
		'ranking' => [ 'rank.lexical', 'rank.debates', 'rank.arguments_v2' ],
	];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Measure grouped V2 search stages on frozen validation queries.' );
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
			$profile = new SearchProfile();
			$start = hrtime( true );
			$result = GroupedSearch::find( $context, $case['query'], 5, $client, true, true, null, true, null, $profile );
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
				!array_sum( $errors ) && $breakdown['other'] >= 0;
			$rows[] = $case + [
				'healthy' => $healthy, 'total_ms' => $total, 'breakdown_ms' => $breakdown,
				'profile' => $data, 'result' => $result,
			];
			$consecutiveFailures = $healthy ? 0 : $consecutiveFailures + 1;
			if ( $consecutiveFailures >= 3 ) {
				break;
			}
			usleep( 250000 );
		}
		$summary = self::summarize( $lang, $rows );
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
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
		$this->output( json_encode( $summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
		if ( $summary['healthy'] !== 40 ) {
			$this->fatalError( 'Incomplete or degraded profiling; report retained.' );
		}
	}
}

$maintClass = BenchmarkSearchProfile::class;
require_once RUN_MAINTENANCE_IF_MAIN;
