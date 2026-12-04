<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Search\GroupedSearch;
use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;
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
foreach ( [ 'DebateCompletion', 'PublicSearchPage', 'NativeSearchRanking', 'GroupedSearch' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\Search\\' . $name;
	$file = dirname( __DIR__ ) . '/src/Search/' . $name . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected experimental class path.' );
	}
}

/** Capture once, replay debate ranking policies on identical verified candidates. */
class BenchmarkDebateRanking extends Maintenance {
	private const KINDS = [ 'prefix', 'keyword', 'question', 'paraphrase', 'orthography', 'name', 'negative' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Calibrate or validate frozen debate ranking policies, without changing production.' );
		$this->addOption( 'socket', 'Private Unix socket.', true, true );
		$this->addOption( 'output', 'New private JSON report.', true, true );
		$this->addOption( 'validation', 'Use fresh frozen queries and compare only lexical, reference and strict-consensus.' );
	}

	private static function cases( string $language, bool $validation ): array {
		$directory = dirname( __DIR__ ) . '/tests/fixtures/';
		$calibration = json_decode( file_get_contents( $directory . 'native-search-holdout-v1.json' ),
			true, 32, JSON_THROW_ON_ERROR );
		$fixture = $validation ? json_decode( file_get_contents( $directory . 'native-debate-validation-v1.json' ),
			true, 32, JSON_THROW_ON_ERROR ) : $calibration;
		$seen = [];
		if ( $validation ) {
			foreach ( $calibration['wikis'][$language] as $case ) {
				$seen[implode( ' ', \MediaWiki\Extension\Wikidebates\Search\DebateCompletion::tokens( $case['query'] ) )] = true;
			}
		}
		$cases = $fixture['wikis'][$language] ?? [];
		if ( $fixture['version'] !== 1 || count( $cases ) !== 40 ) {
			throw new RuntimeException( 'Unexpected holdout fixture.' );
		}
		$ids = $queries = $kinds = [];
		foreach ( $cases as $case ) {
			if ( !is_string( $case['id'] ?? null ) || isset( $ids[$case['id']] ) ||
				!is_string( $case['query'] ?? null ) || isset( $queries[$case['query']] ) ||
				!is_string( $case['intent'] ?? null ) || $case['intent'] === '' ||
				!in_array( $case['kind'] ?? null, self::KINDS, true ) ||
				!NativeSearchRanking::supports( $case['query'] ) ) {
				throw new RuntimeException( 'Invalid holdout case.' );
			}
			$normalized = implode( ' ', \MediaWiki\Extension\Wikidebates\Search\DebateCompletion::tokens( $case['query'] ) );
			if ( isset( $seen[$normalized] ) ) {
				throw new RuntimeException( 'Overlapping normalized query.' );
			}
			$seen[$normalized] = true;
			$ids[$case['id']] = $queries[$case['query']] = true;
			$kind = $case['kind'];
			$kinds[$kind] = ( $kinds[$kind] ?? 0 ) + 1;
		}
		foreach ( self::KINDS as $kind ) {
			if ( ( $kinds[$kind] ?? 0 ) !== ( $kind === 'negative' ? 4 : 6 ) ) {
				throw new RuntimeException( 'Unbalanced holdout fixture.' );
			}
		}
		return $cases;
	}

	private static function reviewPool( array $case, array $results, string $group = 'arguments' ): array {
		$pool = [];
		foreach ( $results as $result ) {
			foreach ( $result[$group] as $item ) {
				$id = $item['page_id'];
				if ( isset( $pool[$id] ) && $pool[$id]['title'] !== $item['title'] ) {
					throw new RuntimeException( 'Page title changed during paired comparison.' );
				}
				$pool[$id] = $item;
			}
		}
		// Stable source-independent order for a title-only assessor. No model or rank labels.
		uasort( $pool, static fn ( array $a, array $b ): int =>
			strcmp( hash( 'sha256', $case['id'] . ':' . $a['page_id'] ),
				hash( 'sha256', $case['id'] . ':' . $b['page_id'] ) ) ?: ( $a['page_id'] <=> $b['page_id'] ) );
		return array_values( $pool );
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$output = (string)$this->getOption( 'output' );
		$socket = (string)$this->getOption( 'socket' );
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || WikiMap::getCurrentWikiId() !== $lang . 'wikidebates' ||
			!str_starts_with( $socket, '/' ) || str_contains( $socket, "\0" ) ||
			$output === '' || file_exists( $output ) || is_link( $output ) || !is_dir( dirname( $output ) ) ) {
			$this->fatalError( 'Unexpected wiki, socket or output path.' );
		}
		$validation = $this->hasOption( 'validation' );
		$cases = self::cases( $lang, $validation );
		$context = RequestContext::getMain();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		$client = new SemanticSearchClient( $socket, 150 );
		$probe = $client->searchNative( $lang, $cases[0]['query'], 20 );
		if ( $probe['status'] !== 'ok' || $probe['debate_status'] !== 'ok' || !$probe['candidates'] ||
			count( $probe['results'] ) !== 3 || in_array( [], $probe['results'], true ) ) {
			$this->fatalError( 'Combined search not ready.' );
		}
		usleep( 250000 );
		$variants = $validation ? [ 'reference', 'strict-consensus' ] : NativeSearchRanking::DEBATE_VARIANTS;
		$modes = [ 'lexical', ...$variants ];
		$summary = [
			'wiki' => $lang, 'fixture_version' => 1, 'purpose' => $validation ? 'validation' : 'calibration',
			'fixture' => $validation ? 'native-debate-validation-v1' : 'native-search-holdout-v1',
			'cases' => count( $cases ), 'healthy' => 0, 'degraded' => 0,
			'semantic_statuses' => [], 'argument_semantic_statuses' => [],
			'semantic_received' => 0, 'semantic_verified' => 0, 'modes' => [],
		];
		foreach ( $modes as $mode ) {
			$summary['modes'][$mode] = [
				'cases' => 0, 'results' => 0, 'nonempty' => 0, 'negative_nonempty' => 0,
				'changed_from_reference' => 0, 'top1_changed' => 0, 'lost_all' => 0,
				'recovered' => 0, 'removed_reference_items' => 0, 'added_items' => 0,
			];
		}
		$rows = [];
		$failures = 0;
		foreach ( $cases as $case ) {
			$audit = null;
			$start = hrtime( true );
			$actual = GroupedSearch::find( $context, $case['query'], 5, $client, true, true, null, true,
				static function ( array $evidence ) use ( &$audit ): void {
					$audit = $evidence;
				} );
			$ms = round( ( hrtime( true ) - $start ) / 1e6, 3 );
			$status = $actual['semantic_status'];
			$argumentStatus = $actual['argument_semantic_status'];
			$summary['semantic_statuses'][$status] = ( $summary['semantic_statuses'][$status] ?? 0 ) + 1;
			$summary['argument_semantic_statuses'][$argumentStatus] =
				( $summary['argument_semantic_statuses'][$argumentStatus] ?? 0 ) + 1;
			$row = $case + [
				'status' => $actual['status'], 'semantic_status' => $status,
				'argument_semantic_status' => $argumentStatus, 'capture_ms' => $ms,
				'evidence' => $audit, 'actual_debates' => $actual['debates'],
				'results' => [], 'review_pool' => [],
			];
			$healthy = $audit !== null && $audit['lexical_complete'] && $audit['status'] === $status &&
				$actual['status'] === 'ok' && in_array( $status, [ 'ok', 'skipped' ], true ) &&
				in_array( $argumentStatus, [ 'ok', 'skipped' ], true );
			$row['healthy'] = $healthy;
			if ( !$healthy ) {
				$summary['degraded']++;
				$rows[] = $row;
				if ( ++$failures >= 3 ) {
					$this->fatalError( 'Three consecutive degraded captures; aborting benchmark.' );
				}
				usleep( 250000 );
				continue;
			}
			$failures = 0;
			$summary['healthy']++;
			$summary['semantic_received'] += $audit['semantic_received'];
			$summary['semantic_verified'] += array_sum( array_map( 'count', $audit['semantic'] ) );
			$native = $audit['native'];
			$relaxed = $audit['relaxed'];
			$semantic = $audit['semantic'];
			$query = $case['query'];
			$results = [ 'lexical' => [ 'debates' => NativeSearchRanking::rank( $query, $lang, $native, $relaxed, 5 ) ] ];
			foreach ( $variants as $mode ) {
				$results[$mode] = [ 'debates' =>
					NativeSearchRanking::rankDebates( $query, $lang, $native, $relaxed, $semantic, 5, $mode ) ];
			}
			if ( $results['reference']['debates'] !== $actual['debates'] ) {
				$this->fatalError( 'Reference replay differs from actual engine output.' );
			}
			$reference = array_column( $actual['debates'], 'page_id' );
			foreach ( $results as $mode => $result ) {
				$ids = array_column( $result['debates'], 'page_id' );
				$stats = &$summary['modes'][$mode];
				$stats['cases']++;
				$stats['results'] += count( $ids );
				$stats['nonempty'] += (int)(bool)$ids;
				$stats['negative_nonempty'] += (int)( $case['kind'] === 'negative' && (bool)$ids );
				$stats['changed_from_reference'] += (int)( $ids !== $reference );
				$stats['top1_changed'] += (int)( ( $ids[0] ?? null ) !== ( $reference[0] ?? null ) );
				$stats['lost_all'] += (int)( (bool)$reference && !$ids );
				$stats['recovered'] += (int)( !$reference && (bool)$ids );
				$stats['removed_reference_items'] += count( array_diff( $reference, $ids ) );
				$stats['added_items'] += count( array_diff( $ids, $reference ) );
				unset( $stats );
			}
			$row['results'] = $results;
			$row['review_pool'] = self::reviewPool( $case, $results, 'debates' );
			$rows[] = $row;
			usleep( 250000 );
		}
		if ( !$summary['healthy'] ) {
			$this->fatalError( 'No healthy captures.' );
		}
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.debate-ranking-' );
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
	}
}

$maintClass = BenchmarkDebateRanking::class;
require_once RUN_MAINTENANCE_IF_MAIN;
