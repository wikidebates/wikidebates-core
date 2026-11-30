<?php

use MediaWiki\Extension\Wikidebates\RecentDebatePortal;
use MediaWiki\Extension\Wikidebates\Tests\RecentDebateSourceCandidate;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Settings\SettingsBuilder;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
require_once __DIR__ . '/../tests/benchmarks/RecentDebateSourceCandidate.php';

/** Bounded CLI comparison. No edits, parser saves, purges or persistent result cache. */
class BenchmarkRecentDebates extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Compare exact recent human source samples and shared/independent parent reads.' );
		$this->requireExtension( 'Wikidebates' );
		$this->requireExtension( 'SemanticMediaWiki' );
		$this->addOption( 'repeats', 'Number of paired iterations, 1-5 (default 3)', false, true );
	}

	public function finalSetup( SettingsBuilder $settingsBuilder ) {
		parent::finalSetup( $settingsBuilder );
		$settingsBuilder->overrideConfigValues( [
			'Profiler' => [ 'class' => ProfilerSectionOnly::class, 'cliEnable' => true, 'sampling' => 1, 'output' => [] ],
		] );
	}

	private static function sql(): array {
		$calls = 0;
		$ms = 0.0;
		foreach ( Profiler::instance()->getFunctionStats() as $row ) {
			if ( preg_match( '/^(?:role-primary:\s*)?SELECT\b/i', $row['name'] ) ) {
				$calls += $row['calls'];
				$ms += $row['real'];
			}
		}
		return [ $calls, $ms ];
	}

	private static function measure( callable $read ): array {
		$before = self::sql();
		memory_reset_peak_usage();
		$memory = memory_get_usage();
		$start = hrtime( true );
		$value = $read();
		$wall = ( hrtime( true ) - $start ) / 1e6;
		$peak = max( 0, memory_get_peak_usage() - $memory );
		$after = self::sql();
		return [
			$value,
			[ 'wall_ms' => round( $wall, 3 ), 'selects' => $after[0] - $before[0],
				'sql_ms' => round( $after[1] - $before[1], 3 ), 'peak_bytes' => $peak ],
		];
	}

	private function emit( array $value ): void {
		$this->output( json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
	}

	public function execute() {
		$repeats = (int)$this->getOption( 'repeats', 3 );
		if ( $repeats < 1 || $repeats > 5 ) {
			$this->fatalError( 'Expected 1-5 paired iterations.' );
		}
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$names = RecentDebatePortal::names( $lang );
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$before = self::sql();
		$db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )->limit( 1 )->caller( __METHOD__ )->fetchField();
		if ( self::sql()[0] <= $before[0] ) {
			$this->fatalError( 'Unable to verify native SQL profiler.' );
		}
		$this->emit( [ 'type' => 'environment', 'wiki_language' => $lang, 'php' => PHP_VERSION,
			'smw' => SMW_VERSION, 'database' => $db->getType(), 'repeats' => $repeats,
			'scope' => 'CLI SELECT reads with profiling; warm process/DB state may vary; no HTTP timing, no atomic snapshot.' ] );
		$timeline = static function ( int $limit ) use ( $services, $names ): array {
			$result = [];
			foreach ( RecentDebatePortal::scanHumanSources( $services, $names ) as $key ) {
				$result[] = $key;
				if ( count( $result ) >= $limit ) {
					break;
				}
			}
			return $result;
		};
		$context = static fn () => RecentDebatePortal::newReadContext( $services, $names );
		$mismatches = 0;
		for ( $i = 0; $i < $repeats; $i++ ) {
			foreach ( [ 150, 250 ] as $limit ) {
				$readers = [
					'timeline' => static fn () => $timeline( $limit ),
					'page_first' => static fn () => RecentDebateSourceCandidate::read( $services, $names, $limit ),
				];
				if ( $i % 2 ) {
					$readers = array_reverse( $readers, true );
				}
				$values = $metrics = [];
				foreach ( $readers as $key => $read ) {
					[ $values[$key], $metrics[$key] ] = self::measure( $read );
				}
				$equal = $values['timeline'] === $values['page_first'];
				$mismatches += (int)!$equal;
				$this->emit( [ 'type' => 'source_comparison', 'iteration' => $i + 1, 'limit' => $limit,
					'exact_match' => $equal, 'counts' => array_map( 'count', $values ), 'metrics' => $metrics ] );
			}
			$readers = [
				'independent' => static fn () => [ $context()->parents( 150 ), $context()->parents( 250 ) ],
				'shared' => static function () use ( $context ): array {
					$ctx = $context();
					return [ $ctx->parents( 150 ), $ctx->parents( 250 ) ];
				},
			];
			if ( $i % 2 ) {
				$readers = array_reverse( $readers, true );
			}
			$values = $metrics = [];
			foreach ( $readers as $key => $read ) {
				[ $values[$key], $metrics[$key] ] = self::measure( $read );
			}
			$equal = $values['independent'] === $values['shared'];
			$mismatches += (int)!$equal;
			$this->emit( [ 'type' => 'context_comparison', 'iteration' => $i + 1, 'exact_match' => $equal,
				'counts' => array_map( 'count', $values['independent'] ), 'metrics' => $metrics ] );
		}
		$this->emit( [ 'type' => 'summary', 'wiki_language' => $lang, 'mismatches' => $mismatches,
			'note' => 'Do not select a SQL strategy if ordered results differ. Concurrent edits can invalidate a pair.' ] );
		if ( $mismatches ) {
			$this->fatalError( 'Comparison mismatch.' );
		}
	}
}

$maintClass = BenchmarkRecentDebates::class;
require_once RUN_MAINTENANCE_IF_MAIN;
