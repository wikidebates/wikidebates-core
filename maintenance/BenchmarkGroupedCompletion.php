<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Search\GroupedCompletion;
use MediaWiki\Extension\Wikidebates\Search\GroupedSearch;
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
foreach ( [ 'DebateCompletion', 'PublicSearchPage', 'GroupedCompletion', 'NativeSearchRanking', 'GroupedSearch' ] as $name ) {
	$class = 'MediaWiki\\Extension\\Wikidebates\\Search\\' . $name;
	$file = dirname( __DIR__ ) . '/src/Search/' . $name . '.php';
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected experimental class path.' );
	}
}

class BenchmarkGroupedCompletion extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only CLI replay of grouped autocomplete or full search.' );
		$this->addOption( 'input', 'Complete previous lexical report for this wiki.', true, true );
		$this->addOption( 'output', 'New private JSON report.', true, true );
		$this->addOption( 'mode', 'completion (default), search, hybrid (debates), argument-hybrid or combined.', false, true );
		$this->addOption( 'socket', 'Private Unix socket; required in semantic modes.', false, true );
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$output = (string)$this->getOption( 'output' );
		$mode = $this->getOption( 'mode', 'completion' );
		$socket = $this->getOption( 'socket', '' );
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || WikiMap::getCurrentWikiId() !== $lang . 'wikidebates' ||
			file_exists( $output ) || is_link( $output ) || !in_array( $mode, [ 'completion', 'search', 'hybrid', 'argument-hybrid', 'combined' ], true ) ||
			( in_array( $mode, [ 'hybrid', 'argument-hybrid', 'combined' ], true ) ? !str_starts_with( $socket, '/' ) || str_contains( $socket, "\0" ) : $socket !== '' ) ) {
			$this->fatalError( 'Unexpected wiki or output path.' );
		}
		$report = json_decode( file_get_contents( $this->getOption( 'input' ) ), true, 64, JSON_THROW_ON_ERROR );
		if ( ( $report['complete'] ?? false ) !== true || ( $report['wiki'] ?? null ) !== $lang ||
			!is_array( $report['rows'] ?? null ) ) {
			$this->fatalError( 'Expected complete lexical report for this wiki.' );
		}
		$cases = [];
		foreach ( $report['rows'] as $row ) {
			if ( ( $row['mode'] ?? null ) !== ( $mode === 'completion' ? 'completion' : 'native' ) ) {
				continue;
			}
			$id = $row['id'] ?? null;
			$query = $row['query'] ?? null;
			if ( !is_string( $id ) || isset( $cases[$id] ) || !is_string( $query ) || strlen( $query ) > 255 ||
				( $row['status'] ?? null ) !== 'ok' || !is_array( $row['items'] ?? null ) ) {
				$this->fatalError( 'Invalid or duplicate baseline case.' );
			}
			$cases[$id] = $row;
		}
		if ( count( $cases ) !== 32 ) {
			$this->fatalError( 'Expected 32 cases.' );
		}
		$context = RequestContext::getMain();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		$client = in_array( $mode, [ 'hybrid', 'argument-hybrid', 'combined' ], true ) ? new SemanticSearchClient( $socket, 150 ) : null;
		$semanticArguments = in_array( $mode, [ 'argument-hybrid', 'combined' ], true );
		$semanticDebates = in_array( $mode, [ 'hybrid', 'combined' ], true );
		$rows = [];
		$times = [];
		$semanticStatuses = [];
		$argumentSemanticStatuses = [];
		$counts = [ 'ok' => 0, 'partial' => 0, 'unsupported' => 0, 'debates' => 0, 'arguments' => 0,
			'queries_with_debates' => 0, 'queries_with_arguments' => 0, 'negative_nonempty' => 0 ];
		foreach ( $cases as $case ) {
			$start = hrtime( true );
			$result = $mode === 'completion' ? GroupedCompletion::find( $context, $case['query'] ) :
				GroupedSearch::find( $context, $case['query'], 5, $client, $semanticArguments, $semanticDebates );
			$ms = round( ( hrtime( true ) - $start ) / 1e6, 3 );
			$rows[] = [ 'id' => $case['id'], 'query' => $case['query'], 'kind' => $case['kind'],
				'previous' => $case['items'], 'ms' => $ms ] + $result;
			$counts[$result['status']]++;
			if ( isset( $result['semantic_status'] ) ) {
				$status = $result['semantic_status'];
				$semanticStatuses[$status] = ( $semanticStatuses[$status] ?? 0 ) + 1;
			}
			if ( isset( $result['argument_semantic_status'] ) ) {
				$status = $result['argument_semantic_status'];
				$argumentSemanticStatuses[$status] = ( $argumentSemanticStatuses[$status] ?? 0 ) + 1;
			}
			if ( $result['status'] === 'ok' ) {
				$times[] = $ms;
			}
			foreach ( [ 'debates', 'arguments' ] as $group ) {
				$counts[$group] += count( $result[$group] );
				$counts['queries_with_' . $group] += (int)(bool)$result[$group];
			}
			$counts['negative_nonempty'] += (int)( $case['kind'] === 'negative' &&
				( $result['debates'] || $result['arguments'] ) );
			usleep( 250000 );
		}
		sort( $times, SORT_NUMERIC );
		$summary = [ 'wiki' => $lang, 'mode' => $mode, 'cases' => count( $rows ) ] + $counts + [
			'semantic_statuses' => $semanticStatuses,
			'argument_semantic_statuses' => $argumentSemanticStatuses,
			'first_ms' => $rows[0]['ms'],
			'median_ms' => $times ? $times[(int)ceil( count( $times ) * 0.5 ) - 1] : null,
			'p95_ms' => $times ? $times[(int)ceil( count( $times ) * 0.95 ) - 1] : null,
		];
		$json = json_encode( [ 'summary' => $summary, 'rows' => $rows ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.grouped-completion-' );
		if ( $tmp === false ) {
			$this->fatalError( 'Cannot create report.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) ||
				!link( $tmp, $output ) ) {
				$this->fatalError( 'Cannot publish new report.' );
			}
		} finally {
			unlink( $tmp );
		}
		$this->output( json_encode( $summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
	}
}

$maintClass = BenchmarkGroupedCompletion::class;
require_once RUN_MAINTENANCE_IF_MAIN;
