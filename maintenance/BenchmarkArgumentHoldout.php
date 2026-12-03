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

/** Paired live comparison on the frozen new-query sample. No production settings are changed. */
class BenchmarkArgumentHoldout extends Maintenance {
	private const MODES = [ 'lexical', 'v1', 'v2' ];
	private const ORDERS = [
		[ 'lexical', 'v1', 'v2' ],
		[ 'lexical', 'v2', 'v1' ],
		[ 'v1', 'lexical', 'v2' ],
		[ 'v1', 'v2', 'lexical' ],
		[ 'v2', 'lexical', 'v1' ],
		[ 'v2', 'v1', 'lexical' ],
	];
	private const KINDS = [ 'prefix', 'keyword', 'question', 'paraphrase', 'orthography', 'name', 'negative' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Compare lexical search, argument ranking V1 and V2 on fresh queries.' );
		$this->addOption( 'socket', 'Private Unix socket.', true, true );
		$this->addOption( 'output', 'New private JSON report.', true, true );
	}

	private static function cases( string $language ): array {
		$fixture = json_decode( file_get_contents( dirname( __DIR__ ) .
			'/tests/fixtures/native-search-holdout-v1.json' ), true, 32, JSON_THROW_ON_ERROR );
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

	private static function reviewPool( array $case, array $results ): array {
		$pool = [];
		foreach ( self::MODES as $mode ) {
			foreach ( $results[$mode]['arguments'] as $item ) {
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

	private static function summarize( array $rows, string $mode ): array {
		$counts = [ 'ok' => 0, 'partial' => 0, 'unsupported' => 0, 'arguments' => 0,
			'queries_with_arguments' => 0, 'negative_nonempty' => 0, 'debates' => 0 ];
		$statuses = $times = $byKind = [];
		foreach ( $rows as $row ) {
			$r = $row['results'][$mode];
			$counts[$r['status']]++;
			$n = count( $r['arguments'] );
			$counts['arguments'] += $n;
			$counts['queries_with_arguments'] += (int)(bool)$n;
			$counts['debates'] += count( $r['debates'] );
			$counts['negative_nonempty'] += (int)( $row['kind'] === 'negative' && $n > 0 );
			$status = $r['argument_semantic_status'];
			$statuses[$status] = ( $statuses[$status] ?? 0 ) + 1;
			$kind = $row['kind'];
			$byKind[$kind] ??= [ 'cases' => 0, 'nonempty' => 0, 'arguments' => 0 ];
			$byKind[$kind]['cases']++;
			$byKind[$kind]['nonempty'] += (int)(bool)$n;
			$byKind[$kind]['arguments'] += $n;
			if ( $r['status'] === 'ok' ) {
				$times[] = $r['ms'];
			}
		}
		sort( $times, SORT_NUMERIC );
		return [ 'cases' => count( $rows ) ] + $counts + [
			'argument_semantic_statuses' => $statuses, 'by_kind' => $byKind,
			'median_ms' => $times ? $times[(int)ceil( count( $times ) * 0.5 ) - 1] : null,
			'p95_ms' => $times ? $times[(int)ceil( count( $times ) * 0.95 ) - 1] : null,
		];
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
		$cases = self::cases( $lang );
		$context = RequestContext::getMain();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		$client = new SemanticSearchClient( $socket, 150 );
		$rows = [];
		$failures = 0;
		foreach ( $cases as $i => $case ) {
			$order = self::ORDERS[$i % count( self::ORDERS )];
			$results = [];
			foreach ( $order as $mode ) {
				$start = hrtime( true );
				$result = GroupedSearch::find( $context, $case['query'], 5,
					$mode === 'lexical' ? null : $client, $mode !== 'lexical', false, null, $mode === 'v2' );
				$result['ms'] = round( ( hrtime( true ) - $start ) / 1e6, 3 );
				$results[$mode] = $result;
				$failures = $result['status'] === 'ok' ? 0 : $failures + 1;
				if ( $failures >= 3 ) {
					$this->fatalError( 'Three consecutive incomplete searches; stop rather than load a failing backend.' );
				}
				usleep( 250000 );
			}
			$rows[] = $case + [ 'order' => $order, 'review_pool' => self::reviewPool( $case, $results ),
				'results' => $results ];
		}
		$summary = [ 'wiki' => $lang, 'fixture_version' => 1, 'cases' => count( $rows ), 'modes' => [] ];
		foreach ( self::MODES as $mode ) {
			$summary['modes'][$mode] = self::summarize( $rows, $mode );
		}
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.argument-holdout-' );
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

$maintClass = BenchmarkArgumentHoldout::class;
require_once RUN_MAINTENANCE_IF_MAIN;
