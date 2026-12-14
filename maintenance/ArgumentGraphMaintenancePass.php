<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use Wikimedia\Rdbms\IDatabase;

/**
 * One periodic candidate-maintenance pass on an already validated private
 * experimental installation. The caller owns the installation named lock.
 * No cursor reset, table/trigger DDL, checkpoint or reader authority.
 */
final class ArgumentGraphMaintenancePass {
	/** Earliest expiry first; no reparse or locking scan of wiki content. */
	public static function dueIds( IDatabase $db, int $cutoff, int $limit ): array {
		if ( $cutoff < 1 || $limit < 0 || $limit > 100 ) {
			throw new InvalidArgumentException( 'Invalid bounded expiry selection' );
		}
		if ( $limit === 0 ) {
			return [];
		}
		$ids = [];
		foreach ( $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
			->where( 'wagp_valid_until <= ' . $db->addQuotes( $cutoff ) )
			->orderBy( [ 'wagp_valid_until', 'wagp_page' ] )->limit( $limit )
			->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$ids[] = (int)$row->wagp_page;
		}
		return $ids;
	}

	/**
	 * Prefer actual mutations. If the journal was empty, enqueue at most one
	 * bounded expiry batch using the ordinary durable journal. Expiry is
	 * not proof of unchanged dependencies; use the same repair planner and
	 * independent literal/input/SQL witnesses as for real mutations.
	 *
	 * A round may contain a large template fanout: the existing repair
	 * worker splits it into verified ten-source transactions. Never clear
	 * a partial scope or retry its first chunk forever on a tiny time budget.
	 * An incomplete/global/unavailable scope is explicitly blocked.
	 */
	public static function run( IDatabase $db, int $rounds, int $renewLimit, int $renewBefore,
		callable $commit, callable $guard, callable $progress, ?array $reviewedRenewal = null,
		?string $experimentalScopeContract = null,
		?ArgumentGraphDependencyObservationInstallation $observation = null ): array {
		if ( $rounds < 1 || $rounds > 100 || $renewLimit < 0 || $renewLimit > 100 ||
			$renewBefore < 0 || $renewBefore > 1209600 ) {
			throw new InvalidArgumentException( 'Invalid maintenance budget' );
		}
		// Explicit private laboratory entry only. The maintenance CLI
		// and normal production scheduler never supply this parameter.
		if ( $experimentalScopeContract !== null ) {
			if ( PHP_SAPI !== 'cli' || !preg_match( '/^[0-9a-f]{64}$/D', $experimentalScopeContract ) ||
				( $reviewedRenewal !== null && $reviewedRenewal['contract'] !== $experimentalScopeContract ) ) {
				throw new InvalidArgumentException( 'Invalid private scoped maintenance trial' );
			}
			require_once __DIR__ . '/ArgumentGraphScopedMaintenanceTrial.php';
		}
		if ( $observation !== null && ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' ||
			$experimentalScopeContract !== null ) ) {
			throw new InvalidArgumentException( 'Observation maintenance requires an exclusive reviewed CLI mode' );
		}
		$started = hrtime( true );
		$guard();
		$commit();
		$observationReport = null;
		$synchronize = null;
		if ( $observation !== null ) {
			$initial = $observation->runLocked( 'status' );
			$observationReport = [
				'format' => $initial['format'], 'schema_ready' => $initial['ready'],
				'indexed_chunks' => 0, 'unindexed_chunks' => 0,
				'step_status' => null, 'authoritative' => false, 'readers_enabled' => false,
			];
			if ( $initial['ready'] ) {
				// This is ONLY the existing verified writer, with an
				// optional shadow update inside the owning transaction.
				// Never adopt a stale generation or an absent build.
				$synchronize = static function ( IDatabase $connection, int $before, int $after,
					array $sources ) use ( &$observationReport ): void {
					$key = ArgumentGraphDependencyIndex::synchronizeIfCurrent( $connection, $before, $after, $sources ) ?
						'indexed_chunks' : 'unindexed_chunks';
					$observationReport[$key]++;
				};
			}
		}
		$renewed = $identical = 0;
		$initialPending = self::pendingCount( $db );
		$pending = GraphChangeJournal::pending( $db, 1 );
		if ( !$pending ) {
			$ids = self::dueIds( $db, time() + $renewBefore, $renewLimit );
			$commit();
			if ( $ids && $reviewedRenewal !== null ) {
				// Do not queue synthetic dirty tokens for an observation that
				// can be revalidated byte-for-byte. Real edits always use the
				// original durable repair path. No new checkpoint is issued.
				$remaining = [];
				foreach ( array_chunk( $ids, 10 ) as $chunk ) {
					$epoch = GraphChangeJournal::epoch( $db );
					$live = GraphChangeJournal::matchesFence( $db, $reviewedRenewal['contract'], time() );
					$commit();
					if ( !$live ) {
						$remaining = array_merge( $remaining, $chunk );
						continue;
					}
					$guard();
					$commit();
					$sources = [];
					foreach ( $chunk as $id ) {
						$sources[] = GraphStore::preparePage( $id, false, true, true );
					}
					$commit();
					$result = GraphStore::renewIdentical( $sources, $reviewedRenewal['language'],
						$reviewedRenewal['contract'], $epoch );
					$commit();
					$guard( $result['renewed'] > 0 );
					$commit();
					$identical += $result['renewed'];
					$progress( 'maintenance-identical-renewal', [
						'selected' => count( $chunk ), 'renewed' => $result['renewed'],
						'status' => $result['status'], 'reason' => $result['reason'] ?? null,
					] );
					if ( $result['renewed'] !== count( $chunk ) ) {
						$remaining = array_merge( $remaining, $chunk );
					}
				}
				$ids = $remaining;
				// A real edit that arrived while preparing gets priority.
				// Remaining due IDs will be selected in a later pass.
				$pending = GraphChangeJournal::pending( $db, 1 );
				$commit();
				if ( $pending ) {
					$ids = [];
				}
			}
			if ( $ids ) {
				$guard();
				$commit();
				$requested = $db->doAtomicSection( __METHOD__, static fn () =>
					GraphRepairBatch::requestRefresh( $db, $ids ), IDatabase::ATOMIC_CANCELABLE );
				$commit();
				$renewed = count( $requested['recorded'] );
				$progress( 'maintenance-renewal', [
					'selected' => count( $ids ), 'queued' => $renewed,
					'absent' => count( $requested['absent'] ),
				] );
			}
		}
		$commit();
		$counts = [ 'renewal_queued' => $renewed, 'renewal_identical' => $identical, 'rounds' => 0, 'acknowledged' => 0,
			'processed_sources' => 0, 'coverage_certified' => false ];
		$status = 'idle';
		$reason = null;
		// No candidate reconstruction, whole-graph scope scan or repeated
		// runtime fingerprint on an idle pass. This remains an observation,
		// not a clean-epoch seal: a new edit can arrive immediately.
		$pending = GraphChangeJournal::pending( $db, 1 );
		$commit();
		for ( $i = 1; $pending && $i <= $rounds; $i++ ) {
			$guard();
			$commit();
			$repairStart = hrtime( true );
			$repair = $experimentalScopeContract === null ?
				GraphRepairBatch::runCampaign( 100, 10, false, 4000, null, true, true, true, $synchronize ) :
				ArgumentGraphScopedMaintenanceTrial::runRound( $db, $experimentalScopeContract,
					$commit, $guard, $progress );
			if ( $observationReport !== null && $synchronize === null ) {
				$observationReport['unindexed_chunks'] += $repair['committed_chunks'] ?? 0;
			}
			$repair['repair_elapsed_ms'] = round( ( hrtime( true ) - $repairStart ) / 1e6, 3 );
			// A runtime change observed after writes must stop this pass.
			// Nothing here authorizes serving any candidate, even on idle.
			$guard( ( $repair['acknowledged'] ?? 0 ) > 0 );
			$commit();
			$pending = GraphChangeJournal::pending( $db, 1 );
			$commit();
			if ( $repair['status'] === 'empty' ) {
				break;
			}
			$counts['rounds']++;
			$counts['acknowledged'] += $repair['acknowledged'] ?? 0;
			$counts['processed_sources'] += $repair['processed_sources'] ?? 0;
			$progress( 'maintenance-repair', [ 'round' => $i ] + $repair );
			if ( $repair['status'] === 'reconciled-candidates' ) {
				$status = 'processed';
				continue;
			}
			$reason = $repair['status'];
			if ( in_array( $reason, [ 'superseded-token', 'superseded-epoch' ], true ) ||
				( $reason === 'unavailable-source' && in_array( $repair['reason'] ?? '',
					[ 'changed-observation', 'source-changed-or-redirect' ], true ) ) ) {
				$status = 'pending';
				continue;
			}
			$status = 'blocked';
			break;
		}
		if ( $observation !== null ) {
			// Give editorial work priority. No full audit, auto-start,
			// reset, DDL, or unbounded filling in a periodic pass.
			// A single 100-source transaction advances an explicitly
			// started, still-current build after normal repair.
			$pending = GraphChangeJournal::pending( $db, 1 );
			$commit();
			$observed = $observation->runLocked( 'status' );
			$build = $observed['build'] ?? null;
			if ( $status !== 'blocked' && !$pending && $observed['ready'] && $build &&
				$build['epoch_matches_observed'] && in_array( $build['phase'], [ 'build', 'audit' ], true ) ) {
				$guard();
				$commit();
				$step = $observation->runLocked( 'step', 100 );
				$observationReport['step_status'] = $step['detail']['status'];
				$observationReport['step_sources'] = $step['detail']['sources'] ?? 0;
				$observationReport['step_elapsed_ms'] = $step['elapsed_ms'];
				$observed = $step;
				$guard();
				$commit();
			}
			$observationReport['schema_ready'] = $observed['ready'];
			$observationReport['generation_matches_observed'] = $observed['generation_matches_observed'] ?? false;
			$observationReport['build'] = $observed['build'] ?? null;
			$progress( 'maintenance-dependency-observation', $observationReport );
		}
		$pending = GraphChangeJournal::pending( $db, 1 );
		$due = self::dueIds( $db, time() + $renewBefore, 1 );
		$finalPending = self::pendingCount( $db );
		$commit();
		if ( $status !== 'blocked' ) {
			$status = $pending ? 'pending' : ( $counts['rounds'] || $identical ? 'processed' : 'idle' );
		}
		return [
			'status' => $status, 'reason' => $pending || $status === 'blocked' ? $reason : null,
			'journal_pending_observed' => (bool)$pending,
			'global_pending_observed' => $pending && $pending[0]['namespace'] < 0,
			'expiry_due_observed' => (bool)$due,
			'pending_count_before_observed' => $initialPending,
			'pending_count_after_observed' => $finalPending,
			'renewal_window_seconds' => $renewBefore,
			'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ),
			'full_validation_performed' => false,
		] + $counts + ( $observationReport === null ? [] : [ 'dependency_observation' => $observationReport ] );
	}

	private static function pendingCount( IDatabase $db ): int {
		return (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( GraphChangeJournal::TABLE )->where( 'wagc_namespace <> -1' )
			->caller( __METHOD__ )->fetchField();
	}
}
