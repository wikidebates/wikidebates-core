<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Title\Title;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCoverage;
use Wikimedia\Rdbms\IDatabase;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
require_once __DIR__ . '/ArgumentGraphRuntimeBinding.php';
require_once __DIR__ . '/ArgumentGraphMaintenancePass.php';
require_once __DIR__ . '/ArgumentGraphCheckpointAssessment.php';
require_once __DIR__ . '/ArgumentGraphCheckpointCycle.php';
require_once __DIR__ . '/ArgumentGraphProductionCheckpoint.php';
require_once __DIR__ . '/ArgumentGraphReviewedMaintenance.php';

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
		$this->addOption( 'mode', 'status (default), preflight, run, migrate, reconcile, maintain, maintain-reviewed, assess, transition, navigation-checkpoint, dependency-observation, upgrade-touch-capture, upgrade-relation-capture, migrate-relation-binding, rollback', false, true );
		$this->addOption( 'relation-only-maintenance', 'Ordinary preflight: validate actual relations, not the historical runtime digest (automatic for ordinary positive reviewed reader maintenance)' );
		$this->addOption( 'observe-review-installation', 'Preflight only: observe exact graph schema, capture and seal presence without writes' );
		$this->addOption( 'observe-legacy-sql-version', 'Preflight only: replay the historical version in memory to compare legacy SQL bindings; grants no authority', false, true );
		$this->addOption( 'language', 'Expected wiki language (fr/en)', true, true );
		$this->addOption( 'campaign-id', 'Private 32-hex identifier, retained for rollback', true, true );
		$this->addOption( 'expected-database', 'Expected selected database SHA-256 from the same campaign preflight', false, true );
		$this->addOption( 'state', 'Absolute state JSON path in a private 0700 directory', false, true );
		$this->addOption( 'confirm', 'install-experiment for run; migrate-experiment for migrate; reconcile-experiment for reconcile; maintain-experiment for maintain; rollback-experiment for rollback', false, true );
		$this->addOption( 'experimental-checkpoint-seconds', 'Maintain only: publish an experimental checkpoint for 1-3600 seconds, or 0 to revoke only; never authorizes web readers', false, true );
		$this->addOption( 'reviewed-maintenance-file', 'Maintain-reviewed or dependency-observation: private reviewed descriptor JSON', false, true );
		$this->addOption( 'dependency-observation-action', 'Dependency-observation only: status, install, start, step, discard, audit, compare, recheck, rollback, seal-install, seal-audit, seal-recover, seal-rollback, scope-install, scope-rollback', false, true );
		$this->addOption( 'dependency-observation-limit', 'Dependency-observation step only: 1-100 sources (default 50)', false, true );
		$this->addOption( 'maintain-dependency-observation', 'Explicit reviewed maintenance only: synchronize an installed observation index and advance one bounded build step; no reader activation' );
		$this->addOption( 'recover-quarantine', 'Explicit one-shot reviewed reader recovery using the owned dependency seal; never a periodic default' );
		$this->addOption( 'quarantine-inventory-limit', 'Required with recover-quarantine: complete inventory budget, 1-100000 identities', false, true );
		$this->addOption( 'previous-reviewed-maintenance-file', 'Positive reviewed maintenance only: independently approved predecessor for a deployment handoff', false, true );
		$this->addOption( 'reviewed-checkpoint-seconds', 'Maintain-reviewed only: 1-3600 seconds, or 0 to revoke only; not a web-reader contract', false, true );
		$this->addOption( 'navigation-review-file', 'Navigation checkpoint only: private reviewed descriptor JSON, also retained for revocation', false, true );
		$this->addOption( 'navigation-checkpoint-seconds', 'Navigation checkpoint only: 1-300 seconds to publish, 0 to revoke', false, true );
		$this->addOption( 'transition-pages', 'Transition diagnostic: 1-30 explicit argument IDs instead of sampling', false, true );
		$this->addOption( 'sample-per-kind', 'Transition diagnostic: 1-30 sampled source IDs per kind (default 10)', false, true );
		$this->addOption( 'assess-seconds', 'Maximum prospective checkpoint lifetime, observation only (default 300)', false, true );
		$this->addOption( 'renew-limit', 'Maximum sources queued for expiry renewal per maintenance pass (default 50, zero disables)', false, true );
		$this->addOption( 'renew-before', 'Queue observations expiring within this many seconds (default 3600)', false, true );
		$this->addOption( 'verified-repair', 'Reconcile with the completed migration runtime and independently verified dirty batches' );
		$this->addOption( 'refresh-pages', 'Comma-separated known page IDs for explicit targeted reconciliation only', false, true );
		$this->addOption( 'restart-scan', 'Explicitly discard the saved scan cursor (not the journal or tables)' );
		$this->addOption( 'resume-initialized-runtime', 'Reviewed cold:initialized SHA-256 pair for a completed migration', false, true );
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
		$observationAction = $this->getOption( 'dependency-observation-action' );
		if ( !in_array( $mode, [ 'status', 'preflight', 'run', 'migrate', 'reconcile', 'maintain', 'maintain-reviewed', 'assess', 'transition', 'navigation-checkpoint', 'dependency-observation', 'upgrade-touch-capture', 'upgrade-relation-capture', 'migrate-relation-binding', 'rollback' ], true ) ||
			( $mode === 'dependency-observation' && (
				!in_array( $observationAction, [ 'status', 'install', 'start', 'step', 'discard', 'audit', 'compare', 'recheck', 'rollback',
					'seal-install', 'seal-audit', 'seal-recover', 'seal-rollback', 'scope-install', 'scope-rollback' ], true ) ||
				!$this->hasOption( 'expected-database' ) || !$this->hasOption( 'reviewed-maintenance-file' ) ||
				$this->getOption( 'confirm' ) !== 'dependency-observation-' . $observationAction ||
				$this->hasOption( 'repair-rounds' ) || $this->hasOption( 'pause-ms' ) ||
				( $observationAction !== 'step' && $this->hasOption( 'dependency-observation-limit' ) ) ) ) ||
			( $mode !== 'dependency-observation' && ( $this->hasOption( 'dependency-observation-action' ) ||
				$this->hasOption( 'dependency-observation-limit' ) ) ) ||
			( !in_array( $mode, [ 'preflight', 'status' ], true ) && $this->hasOption( 'observe-review-installation' ) ) ||
			( $this->hasOption( 'observe-legacy-sql-version' ) &&
				( $mode !== 'migrate-relation-binding' && ( $mode !== 'preflight' ||
					!$this->hasOption( 'observe-review-installation' ) ) ) ) ||
			( $this->hasOption( 'relation-only-maintenance' ) &&
				( !in_array( $mode, [ 'preflight', 'maintain-reviewed' ], true ) ||
					$this->hasOption( 'previous-reviewed-maintenance-file' ) || $this->hasOption( 'recover-quarantine' ) ||
					( $mode === 'maintain-reviewed' && (int)$this->getOption( 'reviewed-checkpoint-seconds', 0 ) <= 0 ) ) ) ||
			!in_array( $language, [ 'fr', 'en' ], true ) ||
			$services->getContentLanguage()->getCode() !== $language ||
			( $mode === 'run' && $this->getOption( 'confirm' ) !== 'install-experiment' ) ||
			( $mode === 'migrate' && $this->getOption( 'confirm' ) !== 'migrate-experiment' ) ||
			( $mode === 'reconcile' && $this->getOption( 'confirm' ) !== 'reconcile-experiment' ) ||
			( $mode === 'maintain' && ( $this->getOption( 'confirm' ) !== 'maintain-experiment' ||
				!$this->hasOption( 'expected-database' ) ) ) ||
			( in_array( $mode, [ 'assess', 'transition' ], true ) && !$this->hasOption( 'expected-database' ) ) ||
			( $mode === 'navigation-checkpoint' && ( !$this->hasOption( 'expected-database' ) ||
				!$this->hasOption( 'navigation-review-file' ) || !$this->hasOption( 'navigation-checkpoint-seconds' ) ||
				$this->hasOption( 'repair-rounds' ) || $this->hasOption( 'pause-ms' ) ) ) ||
			( $mode !== 'navigation-checkpoint' && ( $this->hasOption( 'navigation-review-file' ) ||
				$this->hasOption( 'navigation-checkpoint-seconds' ) ) ) ||
			( $mode !== 'transition' && ( $this->hasOption( 'sample-per-kind' ) || $this->hasOption( 'transition-pages' ) ) ) ||
			( $this->hasOption( 'sample-per-kind' ) && $this->hasOption( 'transition-pages' ) ) ||
			( $mode !== 'assess' && $this->hasOption( 'assess-seconds' ) ) ||
			( $mode !== 'maintain' && $this->hasOption( 'experimental-checkpoint-seconds' ) ) ||
			( !in_array( $mode, [ 'maintain', 'maintain-reviewed' ], true ) &&
				( $this->hasOption( 'renew-limit' ) || $this->hasOption( 'renew-before' ) ) ) ||
			( $mode === 'maintain-reviewed' && ( !$this->hasOption( 'expected-database' ) ||
				!$this->hasOption( 'reviewed-maintenance-file' ) || !$this->hasOption( 'reviewed-checkpoint-seconds' ) ||
				$this->hasOption( 'pause-ms' ) ) ) ||
			( !in_array( $mode, [ 'maintain-reviewed', 'dependency-observation', 'upgrade-touch-capture', 'upgrade-relation-capture', 'migrate-relation-binding' ], true ) &&
				$this->hasOption( 'reviewed-maintenance-file' ) ) ||
			( $mode !== 'maintain-reviewed' && $this->hasOption( 'reviewed-checkpoint-seconds' ) ) ||
			( !in_array( $mode, [ 'run', 'migrate' ], true ) && $this->hasOption( 'restart-scan' ) ) ||
			( $this->hasOption( 'resume-initialized-runtime' ) &&
				( $mode !== 'migrate' || $this->hasOption( 'restart-scan' ) ) ) ||
			( $mode !== 'reconcile' && ( $this->hasOption( 'refresh-pages' ) || $this->hasOption( 'verified-repair' ) ) ) ||
			( $mode === 'migrate-relation-binding' && ( !$this->hasOption( 'expected-database' ) ||
				!$this->hasOption( 'reviewed-maintenance-file' ) ||
				!in_array( $this->getOption( 'confirm' ), [ 'migrate-reviewed-relation-binding', 'verify-relocated-relation-binding' ], true ) ||
				( $this->getOption( 'confirm' ) === 'verify-relocated-relation-binding' && $this->hasOption( 'observe-legacy-sql-version' ) ) ||
				$this->hasOption( 'repair-rounds' ) || $this->hasOption( 'pause-ms' ) ||
				$this->hasOption( 'previous-reviewed-maintenance-file' ) ) ) ||
			( in_array( $mode, [ 'upgrade-touch-capture', 'upgrade-relation-capture' ], true ) && ( !$this->hasOption( 'expected-database' ) ||
				!$this->hasOption( 'reviewed-maintenance-file' ) ||
				$this->getOption( 'confirm' ) !== str_replace( 'upgrade-', 'upgrade-reviewed-', $mode ) ) ) ||
			( $mode === 'rollback' && $this->getOption( 'confirm' ) !== 'rollback-experiment' ) ) {
			$this->fatalError( 'Invalid mode, wiki language or explicit confirmation' );
		}
		$navigationSeconds = $mode === 'navigation-checkpoint' ?
			$this->number( 'navigation-checkpoint-seconds', 0, 0, 300 ) : null;
		if ( $navigationSeconds !== null && $this->getOption( 'confirm' ) !==
			( $navigationSeconds === 0 ? 'revoke-navigation-pilot' : 'publish-navigation-pilot' ) ) {
			$this->fatalError( 'Explicit navigation publication or revocation confirmation required' );
		}
		$reviewedSeconds = $mode === 'maintain-reviewed' ?
			$this->number( 'reviewed-checkpoint-seconds', 0, 0, 3600 ) : null;
		if ( $this->hasOption( 'previous-reviewed-maintenance-file' ) &&
			( $reviewedSeconds === null || $reviewedSeconds === 0 ) ) {
			$this->fatalError( 'A predecessor requires positive reviewed maintenance' );
		}
		$maintainObservation = $this->hasOption( 'maintain-dependency-observation' );
		if ( $maintainObservation && ( $reviewedSeconds === null || $reviewedSeconds === 0 ||
			$this->hasOption( 'previous-reviewed-maintenance-file' ) ) ) {
			$this->fatalError( 'Observation maintenance requires positive reviewed maintenance without handoff' );
		}
		$recoverQuarantine = $this->hasOption( 'recover-quarantine' );
		if ( $recoverQuarantine !== $this->hasOption( 'quarantine-inventory-limit' ) ||
			( $recoverQuarantine && ( !$maintainObservation || $reviewedSeconds === null ||
				$reviewedSeconds < 1 || $reviewedSeconds > 300 || $this->hasOption( 'repair-rounds' ) ||
				$this->hasOption( 'renew-limit' ) || $this->hasOption( 'renew-before' ) ) ) ) {
			$this->fatalError( 'Quarantine recovery requires explicit positive reviewed observation, inventory budget and no ordinary repair options' );
		}
		if ( $recoverQuarantine ) {
			$this->number( 'quarantine-inventory-limit', 0, 1, 100000 );
		}
		$suspendReviewed = $this->getOption( 'confirm' ) === 'suspend-reviewed-graph';
		if ( $suspendReviewed && ( $reviewedSeconds !== 0 || $recoverQuarantine ) ) {
			$this->fatalError( 'Suspension requires zero-second reviewed maintenance' );
		}
		if ( $reviewedSeconds !== null && $this->getOption( 'confirm' ) !==
			( $recoverQuarantine ? 'recover-reviewed-graph-quarantine' :
				( $reviewedSeconds === 0 ? ( $suspendReviewed ? 'suspend-reviewed-graph' : 'revoke-reviewed-graph' ) :
					( $maintainObservation ? 'maintain-reviewed-graph-observation' : 'maintain-reviewed-graph' ) ) ) ) {
			$this->fatalError( 'Explicit reviewed maintenance or revocation confirmation required' );
		}
		$this->bindCode( in_array( $mode, [ 'preflight', 'run', 'migrate', 'reconcile', 'maintain', 'assess', 'transition', 'dependency-observation', 'upgrade-touch-capture', 'upgrade-relation-capture', 'migrate-relation-binding' ], true ) ||
			( $reviewedSeconds !== null && $reviewedSeconds > 0 ) ||
			( $navigationSeconds !== null && $navigationSeconds > 0 ) );
		$db = GraphStore::database();
		$this->installation = new GraphInstallation( $db, $token );
		if ( $mode === 'status' ) {
			$this->emit( 'status', $this->hasOption( 'observe-review-installation' ) ?
				$this->installation->readiness( true ) + ArgumentGraphReviewedMaintenance::configuredReviewObservation( $language ) :
				$this->installation->status() );
			$this->commit();
			return;
		}
		if ( $mode === 'preflight' ) {
			if ( $this->hasOption( 'relation-only-maintenance' ) && GraphReadReview::configuredContract( $language ) !== null ) {
				$this->emit( 'preflight', $this->installation->readiness( $this->hasOption( 'observe-review-installation' ),
					$this->getOption( 'observe-legacy-sql-version', null ) ) +
					[ 'relation_only_maintenance' => true ] + ArgumentGraphReviewedMaintenance::configuredReviewObservation( $language ) );
				return;
			}
			$runtime = $this->runtimePreflight( $language );
			$this->emit( 'preflight', $this->installation->readiness( $this->hasOption( 'observe-review-installation' ),
					$this->getOption( 'observe-legacy-sql-version', null ) ) + [
				'runtime_sha256' => $runtime['runtime_sha256'],
				'maintenance_compatibility_sha256' => $runtime['maintenance_compatibility_sha256'],
				'runtime_parts' => $runtime['parts'],
				'hook_fingerprint_profile' => $runtime['hook_fingerprint_profile'],
				'unavailable_hook_descriptions' => $runtime['unavailable_hook_descriptions'],
				'before_models_sha256' => $runtime['before_models_sha256'],
				'before_parser_sha256' => $runtime['before_parser_sha256'],
				'initialization_changed_parts' => $runtime['initialization_changed_parts'],
				'parser_initialization_changed_parts' => $runtime['parser_initialization_changed_parts'],
			] + ArgumentGraphReviewedMaintenance::configuredReviewObservation( $language ) );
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
			if ( $mode === 'migrate-relation-binding' ) {
				$this->migrateRelationBinding( $language, $token );
				return;
			}
			if ( $mode === 'upgrade-touch-capture' || $mode === 'upgrade-relation-capture' ) {
				$review = $this->readMaintenanceReview( 'reviewed-maintenance-file', $language );
				$contract = ArgumentGraphReviewedMaintenance::contract( $review, $language );
				ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
				$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
				$installed = $this->installation->verifyInstalled( $contract, null, array_key_exists( 'relation_binding', $state ) );
				ArgumentGraphReviewedMaintenance::assertBinding( $state, $installed, $review, $language, $token );
				if ( $mode === 'upgrade-relation-capture' ) {
					if ( !isset( $state['relation_binding'] ) || !$installed['capture']['touch_aware'] ) {
						throw new RuntimeException( 'Stable relation binding and touch-aware capture required' );
					}
					$result = $this->installation->upgradeRelationCapture( $contract, $state['relation_binding']['capture_sha256'] );
					$after = $this->installation->verifyInstalled( $contract, null, true );
					ArgumentGraphReviewedMaintenance::assertBinding( $state, $after, $review, $language, $token );
					$this->emit( 'relation-capture-upgraded', $result );
				} elseif ( array_key_exists( 'relation_binding', $state ) && $installed['capture']['touch_aware'] ) {
					$this->emit( 'touch-capture-upgraded', [ 'status' => 'already-current', 'capture' => $installed['capture'] ] );
				} else {
					$this->emit( 'touch-capture-upgraded', $this->installation->upgradeTouchCapture( $contract, $review['capture_sha256'] ) );
				}
				return;
			}
			if ( $mode === 'dependency-observation' ) {
				$this->dependencyObservation( $language, $token, $observationAction );
				return;
			}
			if ( $navigationSeconds !== null ) {
				$this->navigationCheckpoint( $language, $token, $navigationSeconds );
				return;
			}
			if ( $mode === 'assess' ) {
				$this->assessCheckpoint( $language, $token );
				return;
			}
			if ( $mode === 'transition' ) {
				$this->probeTransition( $language, $token );
				return;
			}
			if ( in_array( $mode, [ 'reconcile', 'maintain', 'maintain-reviewed' ], true ) ) {
				$this->reconcileCampaign( $language, $token, false, $mode !== 'reconcile', $reviewedSeconds );
				return;
			}
			$this->runCampaign( $language, $token, $mode === 'migrate' );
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

	/**
	 * Private reviewed observation only, under the same actual campaign
	 * lock. No normal repair, seal publication, revocation or cursor
	 * rewrite is performed. A new deployment needs a new reviewed binding.
	 * One invocation executes at most one explicit action/build step.
	 */
	/** One durable cursor addition; never rewrite a reader descriptor or SQL seal. */
	private function migrateRelationBinding( string $language, string $token ): void {
		$review = $this->readMaintenanceReview( 'reviewed-maintenance-file', $language );
		$contract = ArgumentGraphReviewedMaintenance::contract( $review, $language );
		ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
		if ( GraphReadReview::configuredContract( $language ) !== $contract || !is_file( $this->statePath ) ) {
			throw new RuntimeException( 'Configured reviewed reader and completed cursor required for migration' );
		}
		$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
		$installed = $this->installation->verifyInstalled( $contract, null, true,
			$this->getOption( 'observe-legacy-sql-version', null ) );
		if ( $this->getOption( 'confirm' ) === 'verify-relocated-relation-binding' ) {
			$this->verifyRelocatedBinding( $state, $installed, $review, $language, $token, $contract );
			return;
		}
		$next = ArgumentGraphReviewedMaintenance::migrateBinding( $state, $installed, $review, $language, $token );
		$this->installation->assertLock();
		if ( $state !== $next ) {
			$this->saveState( $next );
		}
		$this->emit( 'relation-binding-migrated', [ 'status' => $state === $next ? 'already-current' : 'migrated',
			'relation_binding' => $next['relation_binding'], 'checkpoint_written' => false ] );
	}

	/** Only a genuine move requires this bounded, fresh, complete audit.
	 * No acknowledgement, graph repair, scope seal or certificate is written.
	 */
	private function verifyRelocatedBinding( array $state, array $installed, array $review,
		string $language, string $token, string $contract ): void {
		$next = ArgumentGraphReviewedMaintenance::relocationCandidate( $state, $installed, $review, $language, $token );
		if ( $next === $state ) {
			$this->emit( 'relation-continuity-verified', [ 'status' => 'already-current', 'checkpoint_written' => false ] );
			return;
		}
		$db = GraphStore::database();
		$report = GraphStoredAudit::run( $language, 100000, 10, function (): void {
			$this->installation->assertLock();
		}, true, true, true );
		$this->emit( 'relocation-audit', $report );
		if ( $report['status'] !== 'observations-match' ||
			(int)( $report['literal_unwitnessed_by_kind']['nonargument'] ?? 0 ) !== $report['literal_sources_without_agreement'] ||
			$report['epoch_start'] !== $installed['relation_epoch'] || $report['epoch_end'] !== $installed['relation_epoch'] ) {
			throw new RuntimeException( 'Fresh complete relocation proof did not match' );
		}
		$current = $this->installation->verifyInstalled( $contract, null, true );
		ArgumentGraphReviewedMaintenance::assertBinding( $next, $current, $review, $language, $token );
		if ( $current['relation_epoch'] !== $installed['relation_epoch'] ||
			$current['database_sha256'] !== $installed['database_sha256'] ||
			$current['capture']['metadata_sha256'] !== $installed['capture']['metadata_sha256'] ||
			$current['schema_sha256'] !== $installed['schema_sha256'] ) {
			throw new RuntimeException( 'Relocation installation changed during audit' );
		}
		$next['relation_binding']['epoch_floor'] = $current['relation_epoch'];
		$this->installation->assertLock();
		$this->commit();
		$db->doAtomicSection( __METHOD__, function () use ( $db, $current, $next ): void {
			if ( GraphChangeJournal::lockCleanEpoch( $db, $current['relation_epoch'] ) !== 'locked' ) {
				throw new RuntimeException( 'Relation changes appeared after relocation proof' );
			}
			$this->saveState( $next );
		}, IDatabase::ATOMIC_CANCELABLE );
		$this->commit();
		$this->emit( 'relation-continuity-verified', [ 'status' => 'verified',
			'relation_binding' => $next['relation_binding'], 'checkpoint_written' => false ] );
	}

	private function dependencyObservation( string $language, string $token, string $action ): void {
		require_once __DIR__ . '/ArgumentGraphDependencyObservationInstallation.php';
		$review = $this->readMaintenanceReview( 'reviewed-maintenance-file', $language );
		$contract = ArgumentGraphReviewedMaintenance::contract( $review, $language );
		ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
		if ( !is_file( $this->statePath ) ) {
			throw new RuntimeException( 'Completed reconstruction state required for observation' );
		}
		$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
		$runtime = null;
		$guard = function () use ( $state, $review, $language, $token, $contract, &$runtime ): array {
			$installed = $this->installation->verifyInstalled( $contract, null, array_key_exists( 'relation_binding', $state ) );
			ArgumentGraphReviewedMaintenance::assertBinding( $state, $installed, $review, $language, $token );
			$current = $this->runtimePreflight( $language );
			if ( !array_key_exists( 'relation_binding', $state ) ) {
				ArgumentGraphReviewedMaintenance::assertRuntime( $review, $current, $language );
			}
			if ( $runtime !== null && $runtime !== $current['runtime_sha256'] ) {
				throw new RuntimeException( 'Observation runtime changed during operation' );
			}
			$runtime = $current['runtime_sha256'];
			ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
			$this->commit();
			return $installed;
		};
		$installed = $guard();
		$observation = new ArgumentGraphDependencyObservationInstallation( GraphStore::database(), $token,
			$installed['database_sha256'], $contract );
		$report = $observation->runLocked( $action, $this->number( 'dependency-observation-limit', 50, 1, 100 ) );
		$guard();
		$this->emit( 'dependency-observation', $report );
	}

	/**
	 * Dedicated first-pilot operation; no automatic production renewal.
	 * Run in the reviewed deployment, not in the old producer checkout.
	 * The old maintenance worker must remain paused until revocation.
	 */
	private function navigationCheckpoint( string $language, string $token, int $seconds ): void {
		$path = (string)$this->getOption( 'navigation-review-file' );
		$parent = dirname( $path );
		if ( !str_starts_with( $path, '/' ) || realpath( $parent ) !== $parent ||
			!is_dir( $parent ) || ( fileperms( $parent ) & 0777 ) !== 0700 ||
			is_link( $path ) || !is_file( $path ) || ( fileperms( $path ) & 0777 ) !== 0600 ||
			filesize( $path ) > 16384 || !is_file( $this->statePath ) ) {
			throw new RuntimeException( 'Private reviewed descriptor and completed migration state required' );
		}
		$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
		$review = json_decode( file_get_contents( $path ), true, 32, JSON_THROW_ON_ERROR );
		$contract = GraphNavigationReview::contract( $review, $language );
		if ( !is_array( $state ) || $contract === null ) {
			throw new RuntimeException( 'Invalid navigation review or migration state' );
		}
		$db = GraphStore::database();
		$verifyInstallation = function () use ( $state, $review, $language, $token, $contract ): void {
			$installed = $this->installation->verifyInstalled( $contract );
			ArgumentGraphProductionCheckpoint::binding( $state, $installed, $review, $language, $token );
		};
		$revoke = function () use ( $db, $contract, $verifyInstallation ): string {
			MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->rollbackPrimaryChanges( __METHOD__ );
			$verifyInstallation();
			$this->commit();
			$result = ArgumentGraphCheckpointCycle::revoke( $db, $contract );
			$this->commit();
			return $result;
		};
		if ( $seconds === 0 ) {
			$result = [ 'status' => $revoke(), 'checkpoint_written' => false ];
		} else {
			$guard = function () use ( $db, $review, $language, $verifyInstallation ): void {
				$verifyInstallation();
				$config = MediaWikiServices::getInstance()->getMainConfig();
				$runtime = $this->runtimePreflight( $language );
				ArgumentGraphProductionCheckpoint::assertDeployment( $review, $runtime,
					$config->get( GraphNavigationReview::CONFIG ),
					$config->get( GraphNavigationCache::PILOT_CONTRACT ),
					$config->get( GraphNavigationCache::PILOT_TITLES ), $language );
				foreach ( $review['pilot_titles'] as $key ) {
					$title = Title::newFromText( $key, NS_MAIN );
					if ( !$title || $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
						$title->getFragment() !== '' || $title->getDBkey() !== $key ) {
						throw new RuntimeException( 'Pilot title must be a canonical main-namespace DB key' );
					}
				}
				$count = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::PAGES )
					->where( [ 'wagp_title' => $review['pilot_titles'], 'wagp_kind' => RelationRows::ARGUMENT,
						'wagp_language' => $language ] )->caller( __METHOD__ )->fetchField();
				if ( $count !== count( $review['pilot_titles'] ) ) {
					throw new RuntimeException( 'Pilot scope must contain only indexed arguments' );
				}
			};
			$result = ArgumentGraphProductionCheckpoint::publish( $db, $language, $contract,
				$seconds, fn () => $this->commit(), $guard, $revoke );
		}
		// The CLI cannot prove what a live PHP-FPM process or CDN serves.
		$this->output( json_encode( [ 'event' => 'navigation-checkpoint',
			'language' => $language, 'contract' => $contract, 'web_activation_verified' => false,
			'coverage_certified' => false ] + $result, JSON_THROW_ON_ERROR ) . "\n" );
	}

	private function probeTransition( string $language, string $token ): void {
		require_once __DIR__ . '/ArgumentGraphTransitionProbe.php';
		$db = GraphStore::database();
		$runtime = $this->runtimePreflight( $language );
		$installed = $this->installation->verifyInstalled();
		if ( !is_file( $this->statePath ) ) {
			throw new RuntimeException( 'Completed verified migration state required' );
		}
		$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
		if ( !is_array( $state ) || ( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
			( $state['scan_complete'] ?? null ) !== true ||
			( $state['campaign_id'] ?? null ) !== $token || ( $state['language'] ?? null ) !== $language ||
			( $state['database_sha256'] ?? null ) !== $installed['database_sha256'] ||
			( $state['schema_sha256'] ?? null ) !== $installed['schema_sha256'] ||
			( $state['capture_sha256'] ?? null ) !== $installed['capture']['metadata_sha256'] ||
			!is_string( $state['runtime_sha256'] ?? null ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $state['runtime_sha256'] ) ) {
			throw new RuntimeException( 'Transition requires the original completed installation binding' );
		}
		// Unlike repair or publication, a changed runtime is expected here.
		// Do not edit the migration cursor or accept it for the new runtime.
		$this->commit();
		$focus = null;
		if ( $this->hasOption( 'transition-pages' ) ) {
			$raw = (string)$this->getOption( 'transition-pages' );
			if ( !preg_match( '/^[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,29}$/D', $raw ) ) {
				throw new RuntimeException( 'Invalid transition pages' );
			}
			$focus = array_map( 'intval', explode( ',', $raw ) );
		}
		$report = ArgumentGraphTransitionProbe::run( $db, $language,
			$this->number( 'sample-per-kind', 10, 1, 30 ), fn () => $this->commit(), $focus );
		$after = $this->runtimePreflight( $language );
		$current = $this->installation->verifyInstalled();
		if ( $after['runtime_sha256'] !== $runtime['runtime_sha256'] ||
			$current['database_sha256'] !== $installed['database_sha256'] ||
			$current['schema_sha256'] !== $installed['schema_sha256'] ||
			$current['capture']['metadata_sha256'] !== $installed['capture']['metadata_sha256'] ) {
			throw new RuntimeException( 'Transition observation context changed' );
		}
		if ( $current['epoch'] !== $report['epoch'] || GraphChangeJournal::pending( $db, 1 ) ) {
			$report = [ 'status' => 'blocked', 'reason' => 'sample-superseded', 'epoch' => $report['epoch'] ];
		}
		$this->commit();
		$this->emit( 'transition-probed', $report + [
			'language' => $language, 'migration_runtime_sha256' => $state['runtime_sha256'],
			'candidate_runtime_sha256' => $runtime['runtime_sha256'], 'candidate_runtime_parts' => $runtime['parts'],
			'maintenance_compatibility_sha256' => $runtime['maintenance_compatibility_sha256'],
			'runtime_rebound' => false, 'checkpoint_written' => false, 'full_validation_performed' => false,
		] );
	}

	private function assessCheckpoint( string $language, string $token ): void {
		$db = GraphStore::database();
		$runtime = $this->runtimePreflight( $language );
		$installed = $this->installation->verifyInstalled();
		if ( !is_file( $this->statePath ) ) {
			throw new RuntimeException( 'Completed verified migration state required' );
		}
		$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
		if ( !is_array( $state ) || ( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
			( $state['scan_complete'] ?? null ) !== true ||
			( $state['campaign_id'] ?? null ) !== $token || ( $state['language'] ?? null ) !== $language ||
			( $state['database_sha256'] ?? null ) !== $installed['database_sha256'] ||
			( $state['schema_sha256'] ?? null ) !== $installed['schema_sha256'] ||
			( $state['capture_sha256'] ?? null ) !== $installed['capture']['metadata_sha256'] ||
			( $state['runtime_sha256'] ?? null ) !== $runtime['runtime_sha256'] ) {
			throw new RuntimeException( 'Assessment requires the original completed migration binding' );
		}
		$this->commit();
		$report = ArgumentGraphCheckpointAssessment::observe( $db, $language,
			$this->number( 'assess-seconds', 300, 1, 3600 ) );
		$this->commit();
		$after = $this->runtimePreflight( $language );
		$current = $this->installation->verifyInstalled();
		if ( $after['runtime_sha256'] !== $runtime['runtime_sha256'] ||
			$current['database_sha256'] !== $installed['database_sha256'] ||
			$current['schema_sha256'] !== $installed['schema_sha256'] ||
			$current['capture']['metadata_sha256'] !== $installed['capture']['metadata_sha256'] ) {
			throw new RuntimeException( 'Assessment context changed' );
		}
		// Never present an elapsed or superseded observation as a current
		// opportunity to publish. This is still NOT a publication CAS.
		if ( $report['status'] === 'observed-clean' &&
			( $report['potential_valid_until'] <= time() || $current['epoch'] !== $report['epoch'] ||
				GraphChangeJournal::pending( $db, 1 ) ) ) {
			$report['status'] = 'blocked';
			$report['reason'] = 'superseded-after-assessment';
			$report['potential_valid_until'] = null;
		}
		$this->commit();
		$this->emit( 'assessed', $report + [
			'language' => $language, 'runtime_sha256' => $runtime['runtime_sha256'],
			'database_sha256' => $installed['database_sha256'], 'schema_sha256' => $installed['schema_sha256'],
			'capture_sha256' => $installed['capture']['metadata_sha256'],
			'completed_migration_cursor' => true,
			'production_contract_reviewed' => false,
		] );
	}

	private function runtimePreflight( string $language ): array {
		if ( MediaWikiServices::getInstance()->getMainConfig()->get( 'EnableParserLimitReporting' ) !== true ) {
			throw new RuntimeException( 'Private projection requires EnableParserLimitReporting=true before installation' );
		}
		// Model/title inspection initializes namespace settings, then a
		// private parser constructor initializes ParserFirstCallInit hooks.
		// Bind new scans to the stable fully initialized environment.
		return ArgumentGraphRuntimeBinding::observe(
			[ GraphValidationContext::class, 'runtime' ],
			static fn (): array => GraphLiteralEvidence::inspectModels( $language ),
			fn () => $this->commit(),
			static function (): void {
				MediaWikiServices::getInstance()->getParserFactory()->create();
			}
		);
	}

	private function runCampaign( string $language, string $token, bool $migration = false ): void {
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
		if ( $migration && ( !$previous || !$status['tables'] ) ) {
			throw new RuntimeException( 'Migration requires the original completed installed campaign; no DDL allowed' );
		}
		if ( !$migration && isset( $previous['migration'] ) && !$this->hasOption( 'restart-scan' ) ) {
			throw new RuntimeException( 'Use migrate to resume a verified refresh' );
		}
		$installed = $status['tables'] ? $this->installation->verifyInstalled() : $this->installation->install();
		$this->emit( 'installed', $installed );
		$binding = [
			'campaign_id' => $token, 'language' => $language, 'database_sha256' => $installed['database_sha256'],
			'capture_sha256' => $installed['capture']['metadata_sha256'],
			'schema_sha256' => $installed['schema_sha256'], 'runtime_sha256' => $runtime['runtime_sha256'],
		];
		if ( $migration ) {
			if ( $this->hasOption( 'resume-initialized-runtime' ) ) {
				$next = ArgumentGraphRuntimeBinding::resumeInitialized( $previous, $binding, $runtime,
					(string)$this->getOption( 'resume-initialized-runtime' ) );
				if ( $next !== $previous ) {
					$this->saveState( $next );
					$this->emit( 'migration-runtime-initialized', [
						'previous_runtime_sha256' => $previous['runtime_sha256'],
						'runtime_sha256' => $next['runtime_sha256'],
						'after' => $next['after'], 'through' => $next['through'],
						'scan_complete' => true,
					] );
					$previous = $next;
				}
			}
			$next = GraphInventory::migrationState( $previous, $binding, GraphInventory::upperBound( $db, true ),
				$this->hasOption( 'restart-scan' ) );
			$this->commit();
			if ( $next !== $previous ) {
				$this->saveState( $next );
			}
			$previous = $next;
		}
		if ( !$migration && $previous !== null && $this->hasOption( 'restart-scan' ) ) {
			// A changed private checkout requires a full rescan, never a
			// resumed cursor. The installation/schema identity must still match.
			$previous['runtime_sha256'] = $binding['runtime_sha256'];
		}
		if ( $previous !== null && array_intersect_key( $previous, $binding ) !== $binding ) {
			throw new RuntimeException( 'Installation/runtime binding changed; no saved cursor accepted' );
		}
		$state = $previous;
		if ( $state === null || ( !$migration && $this->hasOption( 'restart-scan' ) ) ) {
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
				if ( $migration ) {
					$verified = $excluded = $deferred = 0;
					foreach ( array_chunk( $ids, 10 ) as $chunk ) {
						$report = $this->refreshChunk( $chunk, $language );
						foreach ( $report['writes'] as $kind => $number ) {
							$writes[$kind] = ( $writes[$kind] ?? 0 ) + $number;
						}
						$verified += $report['sources'];
						$excluded += $report['excluded'];
						$deferred += $report['deferred_terminal_occurrences'] ?? 0;
						$state['after'] = end( $chunk );
					}
					$this->saveState( $state );
					$this->emit( 'migration-progress', [ 'after' => $state['after'], 'through' => $state['through'],
						'writes' => $writes, 'verified_sources' => $verified, 'excluded_sources' => $excluded,
						'deferred_terminal_occurrences' => $deferred ] );
					if ( $pause ) {
						usleep( $pause * 1000 );
					}
					continue;
				}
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
		if ( $migration ) {
			$this->reconcileCampaign( $language, $token, true );
			return;
		}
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

	/**
	 * Refresh one bounded chunk. All projections are built outside writer
	 * locks; the exact SQL state, literal witness and traced input bytes
	 * are checked once before commit, using those same observations.
	 */
	private function refreshChunk( array $ids, string $language ): array {
		$db = GraphStore::database();
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$this->installation->assertLock();
			$this->commit();
			$prepared = [];
			foreach ( $ids as $id ) {
				$source = GraphStore::preparePage( $id, false, true, true );
				if ( !GraphStore::actionable( $source ) ) {
					$this->commit();
					if ( in_array( $source['status'], [ 'changed-observation', 'source-changed-or-redirect' ], true ) ) {
						continue 2;
					}
					$this->emit( 'migration-source-unavailable', [
						'source_id' => $id, 'status' => $source['status'],
						'parser_limit_issues' => $source['parser_limit_issues'] ?? [],
					] );
					throw new RuntimeException( 'Unresolved refresh source ' . $id . ': ' . $source['status'] );
				}
				$prepared[] = $source;
			}
			$this->commit();
			$this->installation->assertLock();
			$this->commit();
			try {
				$report = $db->doAtomicSection( __METHOD__, static function () use ( $prepared, $language ): array {
					$writes = [];
					foreach ( $prepared as $source ) {
						$result = GraphStore::applyPrepared( $source );
						if ( !in_array( $result, [ 'staged', 'unchanged-edges', 'excluded-cleared' ], true ) ) {
							throw new GraphRefreshRetry( 'Concurrent refresh source ' . $source['id'] );
						}
						$writes[$result] = ( $writes[$result] ?? 0 ) + 1;
					}
					return GraphStoredAudit::verifyPrepared( $prepared, $language, true ) + [ 'writes' => $writes ];
				}, IDatabase::ATOMIC_CANCELABLE );
				$this->commit();
				return $report;
			} catch ( GraphRefreshRetry $e ) {
				$this->commit();
			}
		}
		throw new RuntimeException( 'Concurrent refresh chunk did not stabilize: ' . implode( ',', $ids ) );
	}

	private function readMaintenanceReview( string $option, string $language ): array {
		$path = (string)$this->getOption( $option );
		$parent = dirname( $path );
		if ( !str_starts_with( $path, '/' ) || realpath( $parent ) !== $parent ||
			!is_dir( $parent ) || ( fileperms( $parent ) & 0777 ) !== 0700 ||
			is_link( $path ) || !is_file( $path ) || ( fileperms( $path ) & 0777 ) !== 0600 ||
			filesize( $path ) > 16384 ) {
			throw new RuntimeException( 'Private reviewed maintenance descriptor required' );
		}
		$review = json_decode( file_get_contents( $path ), true, 32, JSON_THROW_ON_ERROR );
		if ( ArgumentGraphReviewedMaintenance::contract( $review, $language ) === null ) {
			throw new RuntimeException( 'Invalid reviewed maintenance descriptor' );
		}
		return $review;
	}

	/**
	 * Catch up an existing completed reconstruction without repeating its
	 * inventory scan or issuing any checkpoint. A changed runtime is observed
	 * but does not silently rebind the reconstruction state.
	 */
	private function reconcileCampaign( string $language, string $token, bool $migration = false,
		bool $maintain = false, ?int $reviewedSeconds = null ): void {
		$verify = $migration || $maintain || $this->hasOption( 'verified-repair' );
		$db = GraphStore::database();
		$rounds = $this->number( 'repair-rounds', 100, 1, 1000 );
		$seconds = $reviewedSeconds ?? ( $maintain && $this->hasOption( 'experimental-checkpoint-seconds' ) ?
			$this->number( 'experimental-checkpoint-seconds', 0, 0, 3600 ) : null );
		$review = $previousReview = $previousContract = null;
		$sealKey = $reviewedSeconds === null ? 'experimental_checkpoint' : 'reviewed_maintenance_checkpoint';
		if ( $reviewedSeconds !== null ) {
			$review = $this->readMaintenanceReview( 'reviewed-maintenance-file', $language );
			if ( $this->hasOption( 'previous-reviewed-maintenance-file' ) ) {
				$previousReview = $this->readMaintenanceReview( 'previous-reviewed-maintenance-file', $language );
				$previousContract = ArgumentGraphReviewedMaintenance::previousContract( $previousReview, $review, $language );
				ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
			}
		}
		if ( $seconds === 0 && ( $this->hasOption( 'repair-rounds' ) || $this->hasOption( 'renew-limit' ) ||
			$this->hasOption( 'renew-before' ) ) ) {
			throw new RuntimeException( 'Checkpoint revocation is a separate pass; no repair options' );
		}
		if ( !is_file( $this->statePath ) ) {
			throw new RuntimeException( 'Completed reconstruction state required for reconciliation' );
		}
		$state = json_decode( file_get_contents( $this->statePath ), true, 32, JSON_THROW_ON_ERROR );
		$contract = $review !== null ? ArgumentGraphReviewedMaintenance::contract( $review, $language ) :
			( $seconds !== null && is_array( $state ) ? ArgumentGraphCheckpointCycle::contract( $state ) : null );
		$stableBinding = $review !== null && is_array( $state ) && array_key_exists( 'relation_binding', $state );
		$installed = $this->installation->verifyInstalled( $contract, $previousContract, $stableBinding );
		if ( !is_array( $state ) || ( $state['scan_complete'] ?? false ) !== true ||
			( $state['campaign_id'] ?? null ) !== $token || ( $state['language'] ?? null ) !== $language ||
			( $review === null && (
				( $state['database_sha256'] ?? null ) !== $installed['database_sha256'] ||
				( $state['capture_sha256'] ?? null ) !== $installed['capture']['metadata_sha256'] ||
				( $state['schema_sha256'] ?? null ) !== $installed['schema_sha256'] ) ) ) {
			throw new RuntimeException( 'Completed reconstruction does not match installed database and capture' );
		}
		if ( $review !== null ) {
			ArgumentGraphReviewedMaintenance::assertBinding( $state, $installed, $review, $language, $token );
		}
		if ( $previousReview !== null ) {
			ArgumentGraphReviewedMaintenance::assertBinding( $state, $installed, $previousReview, $language, $token );
		}
		// Revocation can remove our own old checkpoint even if the current
		// projection runtime no longer matches. It cannot acknowledge tokens.
		$verifyInstallation = function () use ( $installed, $contract, $previousContract, $stableBinding,
			$state, $review, $language, $token ): void {
			$current = $this->installation->verifyInstalled( $contract, $previousContract, $stableBinding );
			if ( $stableBinding ) {
				ArgumentGraphReviewedMaintenance::assertBinding( $state, $current, $review, $language, $token );
			}
			if ( $current['database_sha256'] !== $installed['database_sha256'] ||
				$current['schema_sha256'] !== $installed['schema_sha256'] ||
				$current['capture']['metadata_sha256'] !== $installed['capture']['metadata_sha256'] ) {
				throw new RuntimeException( 'Maintenance installation changed' );
			}
		};
		$revoke = function ( bool $preserveEpoch = false ) use ( $db, $contract, $previousContract, $verifyInstallation ): string {
			// Roll back failed operations before checking metadata again.
			MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->rollbackPrimaryChanges( __METHOD__ );
			$verifyInstallation();
			$this->commit();
			$result = ArgumentGraphCheckpointCycle::revoke( $db, $contract, $previousContract, $preserveEpoch );
			$this->commit();
			return $result;
		};
		if ( $seconds === 0 ) {
			$suspend = $this->getOption( 'confirm' ) === 'suspend-reviewed-graph';
			if ( $suspend ) {
				if ( !$stableBinding || $previousContract !== null ) {
					throw new RuntimeException( 'Suspension requires a stable unchanged reviewed relation binding' );
				}
				ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
			}
			$this->emit( 'maintained', [ 'status' => 'idle', 'checkpoint_written' => false,
				$sealKey => [ 'status' => $revoke( $suspend ) ], 'revocation_only' => true ] );
			return;
		}
		// The ordinary reader review binds this installation, not
		// the lifetime of unrelated parser or deployment settings. The existing
		// repair/audit path verifies actual source, model and target evidence.
		$relationOnly = $review !== null && $maintain && $seconds > 0 && $previousContract === null &&
			!$this->hasOption( 'recover-quarantine' ) && GraphReadReview::configuredContract( $language ) !== null;
		$runtime = null;
		try {
			if ( $relationOnly ) {
				ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
			} else {
				$runtime = $this->runtimePreflight( $language );
				if ( $review !== null ) {
					if ( !$stableBinding || $previousContract !== null ) {
						ArgumentGraphReviewedMaintenance::assertRuntime( $review, $runtime, $language );
					}
				} elseif ( $verify && ( ( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
					( $state['runtime_sha256'] ?? null ) !== $runtime['runtime_sha256'] ) ) {
					throw new RuntimeException( 'Verified refresh runtime changed before reconciliation' );
				}
			}
		} catch ( Throwable $error ) {
			if ( $contract !== null ) {
				$this->emit( 'checkpoint-revoked', [ 'status' => $revoke() ] );
			}
			throw $error;
		}
		$this->emit( 'reconciliation-start', [
			'runtime_matches_reconstruction' => $runtime === null ? null : $runtime['runtime_sha256'] === ( $state['runtime_sha256'] ?? null ),
			'relation_only_maintenance' => $relationOnly,
			'previous_scan_complete' => true,
			'reviewed_maintenance' => $review !== null,
			'metadata_sha256' => $installed['capture']['metadata_sha256'],
		] );
		if ( $maintain ) {
			$observation = null;
			if ( $this->hasOption( 'maintain-dependency-observation' ) ) {
				require_once __DIR__ . '/ArgumentGraphDependencyObservationInstallation.php';
				ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
				$observation = new ArgumentGraphDependencyObservationInstallation( $db, $token,
					$installed['database_sha256'], $contract );
			}
			// Keep the verified installation stable across bounded repair. Only
			// explicit release/recovery or legacy operations bind the runtime.
			$guard = function ( bool $acknowledged = false ) use (
				$db, $verifyInstallation, $runtime, $language, $previousContract, $review, $observation, $relationOnly
			): void {
				$verifyInstallation();
				// Reader authority loss may revoke the reader certificate, but
				// it cannot by itself invalidate every stored argument relation.
				if ( $relationOnly || $previousContract !== null || $observation !== null ) {
					ArgumentGraphReviewedMaintenance::assertHandoffConfiguration( $review, $language );
				}
				if ( $relationOnly ) {
					return;
				}
				try {
					$current = $this->runtimePreflight( $language );
					if ( $current['runtime_sha256'] !== $runtime['runtime_sha256'] ) {
						throw new RuntimeException( 'Maintenance runtime changed' );
					}
				} catch ( Throwable $error ) {
					if ( $acknowledged ) {
						// A runtime change after an acknowledged batch cannot
						// be treated as an ordinary clean journal. Quarantine
						// only the same verified installation, never a new one.
						$this->installation->assertLock();
						$this->commit();
						$db->doAtomicSection( __METHOD__, static fn () =>
							GraphChangeJournal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
						$this->commit();
						$this->emit( 'maintenance-quarantined', [ 'reason' => 'runtime-unverified-after-repair' ] );
					}
					throw $error;
				}
			};
			try {
				if ( $this->hasOption( 'recover-quarantine' ) ) {
					if ( $observation === null || $review === null || $previousContract !== null ||
						GraphReadReview::configuredContract( $language ) !== $contract ) {
						throw new RuntimeException( 'Quarantine recovery requires the installed reviewed reader contract' );
					}
					$result = ArgumentGraphMaintenancePass::recoverQuarantine( $db, $language, $contract,
						$this->number( 'quarantine-inventory-limit', 0, 1, 100000 ), $seconds,
						fn () => $this->commit(), $guard,
						fn ( string $event, array $data ) => $this->emit( $event, $data ), $observation );
					$result[$sealKey] = $result['quarantine_publication'];
				} else {
					$result = ArgumentGraphMaintenancePass::run( $db,
						$this->number( 'repair-rounds', 3, 1, 100 ),
						$this->number( 'renew-limit', 50, 0, 100 ),
						$this->number( 'renew-before', 3600, 0, 1209600 ),
						fn () => $this->commit(), $guard,
						fn ( string $event, array $data ) => $this->emit( $event, $data ),
						$review !== null && $previousContract === null && $contract !== null
							? [ 'language' => $language, 'contract' => $contract ] : null,
						$observation );
					if ( $contract !== null ) {
						$seal = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, $seconds,
							$result, fn () => $this->commit(), $guard, $previousContract, $relationOnly &&
								GraphScopedNavigationProof::enabledForContract( $contract ) );
						$result[$sealKey] = $seal;
						if ( $seal['status'] === 'blocked' ) {
							$result['status'] = 'blocked';
						} elseif ( $review !== null && $previousContract === null && $observation !== null ) {
							$result = ArgumentGraphMaintenancePass::recertifyAfterCheckpoint( $db, $contract,
								$result, $seal, $observation, fn () => $this->commit(), $guard,
								fn ( string $event, array $data ) => $this->emit( $event, $data ) );
						}
					}
				}
			} catch ( Throwable $error ) {
				if ( $contract !== null ) {
					$this->emit( 'checkpoint-revoked', [ 'status' => $revoke() ] );
				}
				throw $error;
			}
			$this->emit( 'maintained', $result );
			if ( $review !== null && $result['status'] === 'blocked' ) {
				throw new RuntimeException( 'Reviewed maintenance did not establish a clean checkpoint; inspect the maintenance report' );
			}
			return;
		}
		$refreshIds = [];
		if ( $this->hasOption( 'refresh-pages' ) ) {
			$raw = (string)$this->getOption( 'refresh-pages' );
			if ( !preg_match( '/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,99}\z/D', $raw ) ) {
				throw new RuntimeException( 'Invalid bounded refresh page IDs' );
			}
			$refreshIds = array_values( array_unique( array_map( 'intval', explode( ',', $raw ) ) ) );
			if ( max( $refreshIds ) > 4294967295 ) {
				throw new RuntimeException( 'Refresh page ID outside MediaWiki range' );
			}
			$this->commit();
			$result = $db->doAtomicSection( __METHOD__, static fn () =>
				GraphRepairBatch::requestRefresh( $db, $refreshIds ), IDatabase::ATOMIC_CANCELABLE );
			$this->commit();
			$this->emit( 'refresh-requested', $result );
		}
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$this->drain( $rounds, $verify );
			if ( $verify ) {
				$current = $this->runtimePreflight( $language );
				if ( $current['runtime_sha256'] !== $runtime['runtime_sha256'] ) {
					$this->emit( 'runtime-drift', [
						'expected_sha256' => $runtime['runtime_sha256'],
						'observed_sha256' => $current['runtime_sha256'],
						'changed_parts' => array_keys( array_diff_assoc( $current['parts'], $runtime['parts'] ) ),
					] );
					throw new RuntimeException( 'Initialized refresh runtime changed during reconciliation' );
				}
			}
			$observed = $this->installation->verifyInstalled();
			if ( $observed['schema_sha256'] !== $installed['schema_sha256'] ||
				$observed['capture']['metadata_sha256'] !== $installed['capture']['metadata_sha256'] ) {
				throw new RuntimeException( 'Installation metadata changed during reconciliation' );
			}
			// Only the short existing clean-epoch boundary is used. Do not
			// parse, repair or inspect the whole corpus under these locks.
			$epoch = GraphChangeJournal::epoch( $db );
			$this->commit();
			$boundaryStart = hrtime( true );
			$report = $db->doAtomicSection( __METHOD__, static function () use ( $db, $epoch, $language, $verify ): array {
				$terminal = [];
				if ( $verify ) {
					// Observe the complete terminal pass in the same primary
					// snapshot, BEFORE taking any dirty-range writer locks.
					if ( GraphChangeJournal::epoch( $db ) !== $epoch ) {
						return [ 'boundary' => 'superseded-epoch', 'epoch' => $epoch ];
					}
					$pending = GraphChangeJournal::pending( $db, 1 );
					if ( $pending ) {
						return [ 'boundary' => $pending[0]['namespace'] < 0 ? 'global-pending' : 'pending',
							'epoch' => $epoch ];
					}
					$start = hrtime( true );
					$terminal = [
						'terminal_coverage' => GraphStoredAudit::terminalCoverage( $db, $language, time() ),
						'terminal_scan_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ),
					];
				}
				// A changed repair epoch or a new dirty identity vetoes the
				// entire observation; the scan is never a separate certificate.
				$boundary = GraphChangeJournal::lockCleanEpoch( $db, $epoch );
				if ( $boundary !== 'locked' ) {
					return [ 'boundary' => $boundary, 'epoch' => $epoch ];
				}
				$gaps = GraphCoverage::inspect( $db, $language, time() );
				return [
					'boundary' => $boundary, 'epoch' => $epoch,
					'structural_gaps' => $gaps,
					'sources' => (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::PAGES )
						->caller( __METHOD__ )->fetchField(),
					'edges' => (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::EDGES )
						->caller( __METHOD__ )->fetchField(),
				] + GraphCoverage::unresolvedEdges( $db ) + $terminal;
			}, IDatabase::ATOMIC_CANCELABLE );
			$this->commit();
			$this->emit( 'reconciliation-boundary', [ 'attempt' => $attempt,
				'boundary_ms' => round( ( hrtime( true ) - $boundaryStart ) / 1e6, 3 ),
			] + $report );
			if ( $report['boundary'] !== 'locked' ) {
				if ( !in_array( $report['boundary'], [ 'pending', 'superseded-epoch' ], true ) ) {
					throw new RuntimeException( 'Reconciliation boundary unavailable: ' . $report['boundary'] );
				}
				continue;
			}
			// Independently re-observe only the unresolved sources. Even if
			// they have no valid terminal, retain the actual relation.
			$ids = array_values( array_unique( array_merge( $refreshIds,
				array_column( $report['unresolved_sample'], 'source_id' ) ) ) );
			foreach ( [ 'source_gap', 'obsolete_state', 'orphan_edge' ] as $kind ) {
				$id = $report['structural_gaps'][$kind];
				if ( $id !== null && !in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
			$evidenceFailures = [];
			foreach ( $ids as $id ) {
				$this->installation->assertLock();
				$this->commit();
				$stateExists = $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
					->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchField() !== false;
				if ( !$stateExists ) {
					$page = $db->newSelectQueryBuilder()->select( [ 'page_namespace', 'page_is_redirect' ] )->from( 'page' )
						->where( [ 'page_id' => $id ] )->caller( __METHOD__ )->fetchRow();
					$orphan = $db->newSelectQueryBuilder()->select( 'wage_parent' )->from( GraphStore::EDGES )
						->where( [ 'wage_parent' => $id ] )->limit( 1 )->caller( __METHOD__ )->fetchField() !== false;
					if ( !$orphan && ( !$page || (int)$page->page_namespace !== NS_MAIN || (int)$page->page_is_redirect !== 0 ) ) {
						$this->commit();
						$this->emit( 'reconciliation-source', [ 'source_id' => $id, 'status' => 'excluded-no-state' ] );
						continue;
					}
				}
				$evidence = GraphStoredAudit::inspectBatch( [ $id ], $language, time(), true, true, true );
				$this->commit();
				$this->emit( 'reconciliation-source', [ 'source_id' => $id ] + $evidence );
				if ( $evidence['status'] !== 'observations-match' ||
					( $evidence['fresh']['matching-candidate'] ?? 0 ) !== 1 ||
					( $evidence['template_witnessed_sources'] ?? 0 ) !== 1 ||
					array_diff_key( $evidence['literal_unwitnessed_by_kind'] ?? [], [ 'nonargument' => true ] ) ) {
					$evidenceFailures[] = $id;
				}
			}
			$gaps = $report['structural_gaps'];
			$blocked = $evidenceFailures || $report['unresolved_sample'] ||
				( $verify && ( $report['terminal_coverage']['status'] ?? null ) !== 'observations-match' ) ||
				$gaps['source_gap'] !== null ||
				$gaps['obsolete_state'] !== null || $gaps['orphan_edge'] !== null;
			$this->emit( $migration ? 'migrated' : 'reconciled', [
				'status' => $migration ?
					( $blocked ? 'experimental-migration-blocked' : 'experimental-migration-observed' ) :
					( $blocked ? 'experimental-reconciliation-blocked' : 'experimental-reconciliation-observed' ),
				'verified_refresh' => $verify,
				'full_validation_performed' => false,
				'epoch' => $epoch,
				'unresolved_sample_count' => count( $report['unresolved_sample'] ),
				'targeted_evidence_failures' => $evidenceFailures,
				'structural_gaps' => $gaps,
			] + ( $verify ? [ 'terminal_coverage' => $report['terminal_coverage'] ] : [] ) );
			return;
		}
		throw new RuntimeException( 'Concurrent changes prevented a short clean reconciliation boundary' );
	}

	private function drain( int $rounds, bool $verify = false ): void {
		for ( $i = 1; $i <= $rounds; $i++ ) {
			$this->installation->assertLock();
			$this->commit();
			$result = GraphRepairBatch::runCampaign( 100, $verify ? 10 : 25, false, 4000, null, true, $verify, $verify );
			$this->emit( 'repair', [ 'round' => $i ] + $result );
			if ( $result['status'] === 'empty' ) {
				return;
			}
			if ( $verify && ( $result['status'] === 'superseded-epoch' ||
				( $result['status'] === 'unavailable-source' &&
					in_array( $result['reason'] ?? 'changed-observation',
						[ 'changed-observation', 'source-changed-or-redirect' ], true ) ) ) ) {
				continue;
			}
			if ( !in_array( $result['status'], [ 'reconciled-candidates', 'superseded-token' ], true ) ) {
				throw new RuntimeException( 'Repair stopped without clearing unresolved journal: ' . $result['status'] );
			}
		}
		throw new RuntimeException( 'Repair budget exhausted; journal retained for resume' );
	}
}

/** Roll back only a concurrently changed refresh chunk before retry. */
final class GraphRefreshRetry extends RuntimeException {
}

$maintClass = RunArgumentGraphCampaign::class;
require_once RUN_MAINTENANCE_IF_MAIN;
