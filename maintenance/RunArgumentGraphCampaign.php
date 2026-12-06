<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/**
 * One dedicated process per wiki; no web registration or first checkpoint.
 * Run on a private CLI checkout, never switch the live extension directory.
 */
class RunArgumentGraphCampaign extends Maintenance {
	private string $statePath;
	private GraphInstallation $installation;

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Explicit resumable MariaDB staging installation, rebuild, repair and validation; no reader activation.' );
		$this->addOption( 'mode', 'status (default), preflight, run, rollback', false, true );
		$this->addOption( 'language', 'Expected wiki language (fr/en)', true, true );
		$this->addOption( 'campaign-id', 'Private 32-hex identifier, retained for rollback', true, true );
		$this->addOption( 'expected-database', 'Expected selected database SHA-256 from the same campaign preflight', false, true );
		$this->addOption( 'state', 'Absolute state JSON path in a private 0700 directory', false, true );
		$this->addOption( 'confirm', 'install-experiment for run; rollback-experiment for rollback', false, true );
		$this->addOption( 'restart-scan', 'Explicitly discard the saved scan cursor (not the journal or tables)' );
		$this->addOption( 'repair-rounds', 'Maximum targeted repair campaigns per run (default 100)', false, true );
		$this->addOption( 'pause-ms', 'Pause after committed batches of 50 IDs (default 50)', false, true );
	}

	private function emit( string $event, array $data = [] ): void {
		$this->output( json_encode( [ 'event' => $event, 'coverage_certified' => false,
			'readers_enabled' => false ] + $data, JSON_THROW_ON_ERROR ) . "\n" );
	}

	private function commit(): void {
		MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	}

	private function number( string $name, int $default, int $min, int $max ): int {
		$n = filter_var( $this->getOption( $name, $default ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => $min, 'max_range' => $max ] ] );
		if ( $n === false ) {
			throw new RuntimeException( 'Invalid --' . $name );
		}
		return $n;
	}

	private function stateFile(): void {
		$this->statePath = (string)$this->getOption( 'state', '' );
		$parent = dirname( $this->statePath );
		if ( !str_starts_with( $this->statePath, '/' ) || !is_dir( $parent ) ||
			realpath( $parent ) !== $parent || ( fileperms( $parent ) & 0777 ) !== 0700 ||
			is_link( $this->statePath ) || ( file_exists( $this->statePath ) &&
				( !is_file( $this->statePath ) || ( fileperms( $this->statePath ) & 0777 ) !== 0600 ) ) ) {
			throw new RuntimeException( 'Expected a private absolute state path (0700 directory, 0600 file)' );
		}
	}

	private function saveState( array $state ): void {
		$old = umask( 0077 );
		$tmp = null;
		try {
			$tmp = tempnam( dirname( $this->statePath ), '.graph-state-' );
			if ( $tmp === false || !chmod( $tmp, 0600 ) ) {
				throw new RuntimeException( 'Cannot create private state file' );
			}
			$file = fopen( $tmp, 'wb' );
			if ( !$file ) {
				throw new RuntimeException( 'Cannot open state file' );
			}
			try {
				$bytes = json_encode( $state, JSON_THROW_ON_ERROR ) . "\n";
				if ( fwrite( $file, $bytes ) !== strlen( $bytes ) || !fflush( $file ) || !fsync( $file ) ) {
					throw new RuntimeException( 'Cannot persist committed scan cursor' );
				}
			} finally {
				fclose( $file );
			}
			if ( !rename( $tmp, $this->statePath ) ) {
				throw new RuntimeException( 'Cannot replace state file' );
			}
			$tmp = null;
		} finally {
			umask( $old );
			if ( is_string( $tmp ) && is_file( $tmp ) ) {
				unlink( $tmp );
			}
		}
	}

	/** Refuse mixed graph/projection checkouts, including for rollback. */
	private function bindCode( bool $parse ): void {
		$root = dirname( __DIR__ );
		foreach ( glob( "$root/src/ArgumentGraph/*.php" ) as $file ) {
			$class = 'MediaWiki\\Extension\\Wikidebates\\ArgumentGraph\\' . basename( $file, '.php' );
			if ( !class_exists( $class, false ) ) {
				require_once $file;
			}
			if ( !class_exists( $class, false ) ||
				( new ReflectionClass( $class ) )->getFileName() !== realpath( $file ) ) {
				throw new RuntimeException( 'Mixed graph checkouts: ' . $class );
			}
		}
		if ( $parse ) {
			GraphSnapshot::bindExportCode();
		}
	}

	public function execute() {
		$mode = $this->getOption( 'mode', 'status' );
		$language = $this->getOption( 'language' );
		$token = $this->getOption( 'campaign-id' );
		$services = MediaWikiServices::getInstance();
		if ( !in_array( $mode, [ 'status', 'preflight', 'run', 'rollback' ], true ) ||
			!in_array( $language, [ 'fr', 'en' ], true ) ||
			$services->getContentLanguage()->getCode() !== $language ||
			( $mode === 'run' && $this->getOption( 'confirm' ) !== 'install-experiment' ) ||
			( $mode === 'rollback' && $this->getOption( 'confirm' ) !== 'rollback-experiment' ) ) {
			$this->fatalError( 'Invalid mode, wiki language or explicit confirmation' );
		}
		$this->bindCode( in_array( $mode, [ 'preflight', 'run' ], true ) );
		$db = GraphStore::database();
		$this->installation = new GraphInstallation( $db, $token );
		if ( $mode === 'status' ) {
			$this->emit( 'status', $this->installation->status() );
			$this->commit();
			return;
		}
		if ( $mode === 'preflight' ) {
			$runtime = $this->runtimePreflight( $language );
			$this->emit( 'preflight', $this->installation->readiness() + [
				'runtime_sha256' => $runtime['runtime_sha256'],
			] );
			return;
		}
		$this->installation->acquire();
		$failed = false;
		try {
			$this->installation->configure();
			if ( $this->hasOption( 'expected-database' ) &&
				$this->installation->identity() !== $this->getOption( 'expected-database' ) ) {
				throw new RuntimeException( 'Selected database changed since campaign preflight' );
			}
			$this->commit();
			if ( $mode === 'rollback' ) {
				$this->emit( 'rolled-back', $this->installation->rollback() );
				return;
			}
			$this->stateFile();
			$this->runCampaign( $language, $token );
		} catch ( Throwable $error ) {
			$failed = true;
			$this->emit( 'stopped', [ 'error_class' => get_class( $error ),
				'detail' => $error instanceof RuntimeException && !($error instanceof \Wikimedia\Rdbms\DBError) ?
					$error->getMessage() : 'See private CLI error log; no authority granted' ] );
			throw $error;
		} finally {
			$this->installation->release( $failed );
		}
	}

	private function runtimePreflight( string $language ): array {
		if ( MediaWikiServices::getInstance()->getMainConfig()->get( 'EnableParserLimitReporting' ) !== true ) {
			throw new RuntimeException( 'Private projection requires EnableParserLimitReporting=true before installation' );
		}
		$runtime = GraphValidationContext::runtime();
		$models = GraphLiteralEvidence::inspectModels( $language );
		if ( $runtime['status'] !== 'runtime-observed' || $models['status'] !== 'compatible-models' ) {
			throw new RuntimeException( 'Runtime or model contract unavailable; no installation attempted' );
		}
		$this->commit();
		return $runtime;
	}

	private function runCampaign( string $language, string $token ): void {
		$db = GraphStore::database();
		$pause = $this->number( 'pause-ms', 50, 0, 1000 );
		$rounds = $this->number( 'repair-rounds', 100, 1, 1000 );
		$runtime = $this->runtimePreflight( $language );
		$status = $this->installation->status();
		$previous = is_file( $this->statePath ) ?
			json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR ) : null;
		if ( $previous !== null && ( !is_array( $previous ) ||
			( $previous['campaign_id'] ?? null ) !== $token || ( $previous['language'] ?? null ) !== $language ||
			( $previous['database_sha256'] ?? null ) !== $status['database_sha256'] || !$status['tables'] ) ) {
			throw new RuntimeException( 'State belongs to a different or removed installation' );
		}
		$installed = $status['tables'] ? $this->installation->verifyInstalled() : $this->installation->install();
		$this->emit( 'installed', $installed );
		$binding = [
			'campaign_id' => $token, 'language' => $language, 'database_sha256' => $installed['database_sha256'],
			'capture_sha256' => $installed['capture']['metadata_sha256'],
			'schema_sha256' => $installed['schema_sha256'], 'runtime_sha256' => $runtime['runtime_sha256'],
		];
		if ( $previous !== null && $this->hasOption( 'restart-scan' ) ) {
			// A changed private checkout requires a full rescan, never a
			// resumed cursor. The installation/schema identity must still match.
			$previous['runtime_sha256'] = $binding['runtime_sha256'];
		}
		if ( $previous !== null && array_intersect_key( $previous, $binding ) !== $binding ) {
			throw new RuntimeException( 'Installation/runtime binding changed; no saved cursor accepted' );
		}
		$state = $previous;
		if ( $state === null || $this->hasOption( 'restart-scan' ) ) {
			$state = $binding + [ 'through' => GraphInventory::upperBound( $db, true ),
				'after' => 0, 'scan_complete' => false ];
			$this->commit();
			$this->saveState( $state );
		}
		if ( !is_int( $state['through'] ?? null ) || !is_int( $state['after'] ?? null ) ||
			$state['after'] < 0 || $state['through'] < $state['after'] || !is_bool( $state['scan_complete'] ?? null ) ) {
			throw new RuntimeException( 'Invalid scan state' );
		}
		$this->emit( 'rebuild-start', [ 'after' => $state['after'], 'through' => $state['through'],
			'scan_complete' => $state['scan_complete'] ] );
		if ( !$state['scan_complete'] ) {
			while ( true ) {
				$this->installation->assertLock();
				$ids = GraphInventory::nextIds( $db, true, $state['after'], $state['through'], 50 );
				$this->commit();
				if ( !$ids ) {
					break;
				}
				$writes = [];
				foreach ( $ids as $id ) {
					// Observe and commit the read snapshot before acquiring
					// writer locks. Retry only a concurrently changed source.
					for ( $attempt = 0; $attempt < 3; $attempt++ ) {
						$source = GraphStore::preparePage( $id, false, true );
						$this->commit();
						if ( !GraphStore::actionable( $source ) && $source['status'] !== 'changed-observation' ) {
							// Export only the fixed diagnostic codes, never titles or source text.
							$this->emit( 'rebuild-source-unavailable', [
								'source_id' => $id, 'status' => $source['status'],
								'parser_limit_issues' => $source['parser_limit_issues'] ?? [],
							] );
							throw new RuntimeException( 'Unresolved reconstruction source ' . $id . ': ' . $source['status'] );
						}
						$this->installation->assertLock();
						$this->commit();
						$result = GraphStore::applyPrepared( $source );
						$this->commit();
						if ( in_array( $result, [ 'staged', 'unchanged-edges', 'excluded-cleared' ], true ) ) {
							break;
						}
					}
					if ( !in_array( $result, [ 'staged', 'unchanged-edges', 'excluded-cleared' ], true ) ) {
						throw new RuntimeException( 'Concurrent reconstruction source did not stabilize: ' . $id );
					}
					$writes[$result] = ( $writes[$result] ?? 0 ) + 1;
					$state['after'] = $id;
				}
				// Only persist the cursor after every source in this batch
				// committed. An interrupted batch is harmlessly replayed.
				$this->saveState( $state );
				$this->emit( 'rebuild-progress', [ 'after' => $state['after'], 'through' => $state['through'],
					'writes' => $writes ] );
				if ( $pause ) {
					usleep( $pause * 1000 );
				}
			}
			$state['scan_complete'] = true;
			$this->saveState( $state );
		}
		$this->emit( 'rebuild-complete', [ 'after' => $state['after'], 'through' => $state['through'] ] );
		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$this->drain( $rounds );
			$observed = $this->installation->verifyInstalled();
			if ( $observed['capture']['metadata_sha256'] !== $binding['capture_sha256'] ||
				$observed['schema_sha256'] !== $binding['schema_sha256'] ) {
				throw new RuntimeException( 'Installation metadata changed during campaign' );
			}
			$report = GraphStoredAudit::run( $language, 100000, 10, function ( array $report ): void {
				if ( $report['sources'] % 500 === 0 ) {
					$this->installation->assertLock();
					$this->commit();
					$this->emit( 'validation-progress', $report );
				}
			}, true, true, true );
			$this->emit( 'validation', $report );
			if ( $report['status'] === 'observations-match' &&
				(int)( $report['literal_unwitnessed_by_kind']['nonargument'] ?? 0 ) ===
					$report['literal_sources_without_agreement'] ) {
				$this->emit( 'complete', [ 'status' => 'experimental-observations-match',
					'literal_unknown_negatives' => $report['literal_sources_without_agreement'] ] );
				return;
			}
			if ( $report['status'] !== 'journal-not-stable' ) {
				throw new RuntimeException( 'Stored validation did not match; review report before restart or rollback' );
			}
		}
		throw new RuntimeException( 'Concurrent changes prevented a clean validation boundary; resume or rollback' );
	}

	private function drain( int $rounds ): void {
		for ( $i = 1; $i <= $rounds; $i++ ) {
			$this->installation->assertLock();
			$this->commit();
			$result = GraphRepairBatch::runCampaign( 100, 25, false, 4000, null, true );
			$this->emit( 'repair', [ 'round' => $i ] + $result );
			if ( $result['status'] === 'empty' ) {
				return;
			}
			if ( !in_array( $result['status'], [ 'reconciled-candidates', 'superseded-token' ], true ) ) {
				throw new RuntimeException( 'Repair stopped without clearing unresolved journal: ' . $result['status'] );
			}
		}
		throw new RuntimeException( 'Repair budget exhausted; journal retained for resume' );
	}
}

$maintClass = RunArgumentGraphCampaign::class;
require_once RUN_MAINTENANCE_IF_MAIN;
