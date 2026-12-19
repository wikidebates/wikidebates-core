<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentTargetMaintenance;
use MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationGraphGate;
use MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationJournal;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Bounded, explicitly approved native bot cleanup. Never use as a cron. */
final class MigrateRedundantDisplayedTitles extends Maintenance {
	private const MAX_QUEUE = 100;
	private const WAIT_SECONDS = 180;
	private string $farm;
	private string $language;
	private string $wiki;
	private string $directory;
	private $deploymentLock;
	private $globalLock;
	private ArgumentTitleMigrationJournal $journal;
	private ArgumentTargetMaintenance $runner;
	private ArgumentTitleMigrationGraphGate $gate;
	private CachePreparationQueue $queue;

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Remove only proved redundant literal relation labels as Wikirobot. Status by default.' );
		$this->addOption( 'expected-wiki', 'Exact WikiMap ID: frwikidebates or enwikidebates.', true, true );
		$this->addOption( 'apply', 'Explicit approval: exact review_sha256 from PreviewRedundantDisplayedTitles.', false, true );
		$this->addOption( 'after', 'Exact durable cursor (default 0).', false, true );
		$this->addOption( 'limit', 'Scanned pages, 1–25 (default 1).', false, true );
		$this->addOption( 'recover', 'Verify an unresolved attempt; never re-edit it.' );
		$this->addOption( 'restart-scan', 'Explicitly begin another scan after a completed scan.' );
	}

	private function fail( string $message ): never {
		throw new RuntimeException( $message );
	}

	private function privateDirectory( string $path, bool $create ): void {
		if ( $create && !file_exists( $path ) && !is_link( $path ) && !mkdir( $path, 0700 ) ) {
			$this->fail( 'Cannot create private migration directory.' );
		}
		$info = lstat( $path );
		if ( !$info || ( $info['mode'] & 0170000 ) !== 0040000 || $info['uid'] !== posix_geteuid() ||
			( $info['mode'] & ( $create ? 0777 : 0022 ) ) !== ( $create ? 0700 : 0 ) ) {
			$this->fail( 'Unsafe migration journal directory.' );
		}
	}

	private function requireOperator(): void {
		$account = posix_getpwuid( posix_geteuid() );
		if ( !$account || $account['name'] !== 'webmaster' || PHP_SAPI !== 'cli' ) {
			$this->fail( 'Run only under the existing webmaster account.' );
		}
		$home = $account['dir'];
		$this->farm = dirname( __DIR__, 3 );
		if ( realpath( dirname( ( new ReflectionClass( ArgumentTargetMaintenance::class ) )->getFileName(), 2 ) ) !==
			realpath( dirname( __DIR__ ) ) ||
			realpath( $this->farm . '/extensions/Wikidebates' ) !== realpath( dirname( __DIR__ ) ) ) {
			$this->fail( 'Mismatched installed Core/Farm code.' );
		}
		$fd = getenv( 'WD_FARM_DEPLOY_LOCK_FD' );
		if ( getenv( 'WD_FARM_DEPLOY_LOCK_MODE' ) !== 'shared' || !preg_match( '/\A[1-9][0-9]{0,8}\z/D', $fd ?: '' ) ||
			(int)$fd < 3 ) {
			$this->fail( 'Invoke through Farm withFarmDeploymentLock.py --shared.' );
		}
		$named = lstat( $home . '/.cache/wikidebates-deploy-staging/.farm-git-deploy.lock' );
		$this->deploymentLock = fopen( 'php://fd/' . $fd, 'r+' );
		$actual = $this->deploymentLock ? fstat( $this->deploymentLock ) : false;
		if ( !$named || !$actual || ( $named['mode'] & 0177777 ) !== 0100600 ||
			$named['uid'] !== posix_geteuid() || $named['nlink'] !== 1 ||
			$actual['dev'] !== $named['dev'] || $actual['ino'] !== $named['ino'] ||
			!flock( $this->deploymentLock, LOCK_SH | LOCK_NB ) ) {
			$this->fail( 'Actual shared deployment lock not held.' );
		}
		umask( 0077 );
		$this->privateDirectory( $home . '/files', false );
		$this->directory = $home . '/files/wikidebates-redundant-title-migration';
		$this->privateDirectory( $this->directory, true );
		// One operator campaign at a time across FR and EN.
		$this->globalLock = new ArgumentTitleMigrationJournal( $this->directory . '/global.lock' );
		$this->journal = new ArgumentTitleMigrationJournal( $this->directory . '/' . $this->language . '.jsonl' );
		$dirHandle = fopen( $this->directory, 'r' );
		$parentHandle = fopen( dirname( $this->directory ), 'r' );
		if ( !$dirHandle || !$parentHandle || !fsync( $dirHandle ) || !fsync( $parentHandle ) ) {
			$this->fail( 'Cannot durably initialize the private journal directory.' );
		}
		fclose( $dirHandle );
		fclose( $parentHandle );
	}

	private function commandJson( array $command ): array {
		$process = proc_open( [ '/usr/bin/timeout', '30s', ...$command ],
			[ 0 => [ 'file', '/dev/null', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
			$pipes, $this->farm );
		if ( !is_resource( $process ) ) {
			$this->fail( 'Health subprocess unavailable.' );
		}
		$output = stream_get_contents( $pipes[1], 1024 * 1024 );
		fclose( $pipes[1] );
		if ( proc_close( $process ) !== 0 || !is_string( $output ) ) {
			$this->fail( 'Live health command failed.' );
		}
		return json_decode( trim( $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	/** Do not contend with an ongoing, failed or unknown parallel backfill. */
	private function hostHealthy(): bool {
		try {
			$load = sys_getloadavg();
			if ( !$load || $load[0] > 6 ) {
				return false;
			}
			$this->commandJson( [ '/usr/bin/python3', $this->farm . '/maintenance/inspectGraphRelease.py', '--cron-health' ] );
			foreach ( [ 'fr', 'en' ] as $language ) {
				$status = $this->commandJson( [ PHP_BINARY, $this->farm . '/maintenance/run.php',
					'Wikidebates:prepareParallelCaches', '--wiki=' . $language, '--status' ] );
				$checkpoint = $status['checkpoint'] ?? null;
				if ( ( $status['type'] ?? null ) !== 'wikidebates-parallel-backfill' ||
					( $status['wiki'] ?? null ) !== $language . 'wikidebates' ||
					( $status['mode'] ?? null ) !== 'status' ||
					!( in_array( $checkpoint['state'] ?? null, [ 'complete', 'retired' ], true ) ||
						( ( $checkpoint['state'] ?? null ) === 'trial-ended' && ( $checkpoint['trial'] ?? null ) === true ) ) ) {
					return false;
				}
			}
			$summary = $this->queue->summary();
			return $summary['total'] <= self::MAX_QUEUE && $summary['legacy_blocked'] === 0;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function record( array $event, array $state ): void {
		$this->journal->record( $event, $state );
		$this->output( json_encode( $event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE |
			JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	/** Observe, never acknowledge caches ourselves or launch a graph worker. */
	private function verifyAfter( int $revision ): bool {
		$state = $this->journal->state();
		$pending = $state['pending'];
		$attempt = $pending['attempt'];
		$id = $attempt['id'];
		$deadline = hrtime( true ) + self::WAIT_SECONDS * 1000000000;
		do {
			try {
				$entry = $this->queue->current( $id );
				if ( $entry !== null && ( $entry['revisionId'] !== $revision ||
					!in_array( $entry['schema'], [ 1, 2 ], true ) ) ) {
					return false;
				}
				if ( $entry !== null && !$pending['queue_observed'] ) {
					$pending['queue_observed'] = true;
					$state['pending'] = $pending;
					$this->record( [ 'type' => 'queue-observed', 'id' => $id, 'revision' => $revision ], $state );
				}
				if ( $entry === null && $pending['queue_observed'] &&
					$this->gate->verifyRecordedAfter( $pending['graph'], $id, $revision ) && $this->hostHealthy() ) {
					$native = $this->runner->inspectDisplayedTitleAttempt( $attempt );
					if ( $native !== [ 'status' => 'committed', 'revision' => $revision ] ||
						$this->queue->current( $id ) !== null ||
						!$this->gate->verifyRecordedAfter( $pending['graph'], $id, $revision ) ) {
						return false;
					}
					$state['cursor'] = $id;
					$state['pending'] = null;
					$this->record( [ 'type' => 'verified', 'id' => $id, 'revision' => $revision ], $state );
					return true;
				}
			} catch ( Throwable $error ) {
				return false;
			}
			sleep( 5 );
		} while ( hrtime( true ) < $deadline );
		return false;
	}

	public function execute() {
		try {
			$services = MediaWikiServices::getInstance();
			$this->wiki = WikiMap::getCurrentWikiId();
			$this->language = $services->getContentLanguage()->getCode();
			if ( !in_array( $this->language, [ 'fr', 'en' ], true ) ||
				$this->wiki !== $this->language . 'wikidebates' ||
				$this->wiki !== $this->getOption( 'expected-wiki' ) ) {
				$this->fail( 'Wrong wiki; no edit attempted.' );
			}
			$this->requireOperator();
			$context = new RequestContext();
			$actor = $services->getUserFactory()->newFromName( 'Wikirobot' );
			if ( !$actor ) {
				$this->fail( 'Existing Wikirobot is required.' );
			}
			$context->setUser( $actor );
			$this->runner = new ArgumentTargetMaintenance( $context, false, true );
			$this->gate = new ArgumentTitleMigrationGraphGate( $this->wiki );
			$cache = $services->getMainConfig()->get( 'WikidebatesCachePreparationDirectory' );
			if ( !is_string( $cache ) || $cache === '' ) {
				$this->fail( 'Native cache preparation journal is disabled.' );
			}
			$this->queue = new CachePreparationQueue( $cache, $this->wiki );
			$state = $this->journal->state();
			if ( (int)$this->hasOption( 'apply' ) + (int)$this->hasOption( 'recover' ) +
				(int)$this->hasOption( 'restart-scan' ) > 1 ) {
				$this->fail( 'Choose exactly one explicit operation.' );
			}
			if ( $this->hasOption( 'recover' ) ) {
				if ( $state['pending'] === null ) {
					$this->fail( 'No unresolved attempt.' );
				}
				$pending = $state['pending'];
				$native = $this->runner->inspectDisplayedTitleAttempt( $pending['attempt'] );
				if ( $native['status'] === 'not-saved' && empty( $pending['result']['new_revision'] ) ) {
					$state['pending'] = null;
					$this->record( [ 'type' => 'recovered-not-saved', 'id' => $pending['attempt']['id'] ], $state );
					return;
				}
				if ( $native['status'] !== 'committed' ||
					( isset( $pending['result']['new_revision'] ) && $pending['result']['new_revision'] !== $native['revision'] ) ||
					!$this->verifyAfter( $native['revision'] ) ) {
					$this->fail( 'Recovery refused: unresolved exact native, graph or cache evidence. No edit attempted.' );
				}
				return;
			}
			if ( $this->hasOption( 'restart-scan' ) ) {
				if ( !$state['end_reached'] || $state['pending'] !== null ) {
					$this->fail( 'Only a completed scan may be restarted.' );
				}
				$this->record( [ 'type' => 'restart-scan' ],
					[ 'cursor' => 0, 'pending' => null, 'end_reached' => false ] );
				return;
			}
			if ( !$this->hasOption( 'apply' ) ) {
				$this->output( json_encode( [ 'wiki' => $this->wiki, 'actor' => 'Wikirobot', 'state' => $state ],
					JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
				return;
			}
			$after = filter_var( $this->getOption( 'after', 0 ), FILTER_VALIDATE_INT,
				[ 'options' => [ 'min_range' => 0, 'max_range' => 4294967295 ] ] );
			$limit = filter_var( $this->getOption( 'limit', 1 ), FILTER_VALIDATE_INT,
				[ 'options' => [ 'min_range' => 1, 'max_range' => 25 ] ] );
			$digest = $this->getOption( 'apply' );
			if ( $after === false || $limit === false || $after !== $state['cursor'] ||
				$state['pending'] !== null || $state['end_reached'] ||
				!preg_match( '/\A[a-f0-9]{64}\z/D', $digest ) || !$this->hostHealthy() ) {
				$this->fail( 'Unresolved ledger, wrong cursor, invalid approval or unhealthy host; no edit attempted.' );
			}
			$review = $this->runner->previewDisplayedTitleBatch( $this->wiki, $after, $limit );
			if ( !hash_equals( $review['review_sha256'], $digest ) ) {
				$this->fail( 'Review changed; obtain a fresh preview.' );
			}
			$this->record( [ 'type' => 'approved-batch', 'review' => $review ], $state );
			$health = function ( string $phase, int $id, int $revision ): bool {
				if ( $phase === 'before' ) {
					return $this->hostHealthy() && $this->queue->current( $id ) === null &&
						( $this->gate = new ArgumentTitleMigrationGraphGate( $this->wiki ) )( 'before', $id, $revision );
				}
				return $this->verifyAfter( $revision );
			};
			$report = function ( array $event ): void {
				$state = $this->journal->state();
				if ( $event['type'] === 'attempt' ) {
					$graph = $this->gate->beforeEvidence();
					if ( !$graph || $state['pending'] !== null ) {
						$this->fail( 'Missing before proof or unresolved attempt.' );
					}
					$state['pending'] = [ 'attempt' => $event, 'graph' => $graph,
						'queue_observed' => false, 'result' => null ];
				} elseif ( $event['type'] === 'result' ) {
					if ( ( $state['pending']['attempt']['id'] ?? null ) !== $event['id'] ) {
						$this->fail( 'Native result does not match pending intent.' );
					}
					$state['pending']['result'] = $event;
					if ( isset( $event['new_revision'] ) ) {
						$entry = $this->queue->current( $event['id'] );
						$state['pending']['queue_observed'] = $entry !== null &&
							$entry['revisionId'] === $event['new_revision'] &&
							in_array( $entry['schema'], [ 1, 2 ], true );
					}
				} else {
					$this->fail( 'Unexpected native migration event.' );
				}
				$this->record( $event, $state );
			};
			$result = $this->runner->executeReviewedDisplayedTitleBatch( $this->wiki, $after, $limit, $digest, $health, $report );
			$state = $this->journal->state();
			if ( $result['status'] === 'complete' && $state['pending'] === null ) {
				$state['cursor'] = $result['resume_after'];
				$state['end_reached'] = $result['end_reached'];
			}
			$this->record( [ 'type' => 'batch-result' ] + $result, $state );
			if ( $result['status'] !== 'complete' ) {
				$this->fail( 'Batch stopped; inspect durable status and recover before a new approval.' );
			}
		} catch ( Throwable $error ) {
			$this->fatalError( $error->getMessage() );
		}
	}
}

$maintClass = MigrateRedundantDisplayedTitles::class;
require_once RUN_MAINTENANCE_IF_MAIN;
