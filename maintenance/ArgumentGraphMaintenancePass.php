<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof as Publication;
use Wikimedia\Rdbms\IDatabase;

/**
 * One periodic candidate-maintenance pass on an already validated private
 * experimental installation. The caller owns the installation named lock.
 * No cursor reset, table/trigger DDL, checkpoint or reader authority.
 */
final class ArgumentGraphMaintenancePass {
	/**
	 * Explicit one-shot exceptional pass through the SAME reviewed runner.
	 * Never called by ordinary periodic maintenance. No loop, renewal or
	 * compact-only fallback can acknowledge a global marker.
	 * Publication is already the checkpoint; do not renew it afterward.
	 */
	public static function recoverQuarantine( IDatabase $db, string $language, string $contract,
		int $inventoryLimit, int $seconds, callable $commit, callable $guard, callable $progress,
		ArgumentGraphDependencyObservationInstallation $observation ): array {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' || $db->trxLevel() ||
			$inventoryLimit < 1 || $inventoryLimit > 100000 || $seconds < 1 || $seconds > 300 ||
			$observation->reviewedContract() !== $contract ||
			GraphReadReview::configuredContract( $language ) !== $contract ) {
			throw new InvalidArgumentException( 'Expected explicit owned reader quarantine recovery' );
		}
		$started = hrtime( true );
		$guard();
		$commit();
		$pending = GraphChangeJournal::pending( $db, 1 );
		$before = self::pendingCount( $db );
		$commit();
		$blocked = [ 'status' => 'blocked', 'checkpoint_written' => false, 'acknowledged' => 0,
			'coverage_certified' => false ];
		$repair = null;
		$publication = null;
		if ( ( $pending[0]['namespace'] ?? null ) !== -2 ) {
			$publication = [ 'reason' => 'quarantine-absent' ] + $blocked;
		} else {
			$status = $observation->runLocked( 'status' );
			$seal = $status['seal'] ?? [];
			if ( !$status['ready'] || $status['scope_storage'] !== 'owned' ||
				!( $seal['ready'] ?? false ) || !( $seal['binding_available'] ?? false ) ||
				!( $seal['retained_candidate'] ?? false ) ) {
				$publication = [ 'reason' => 'quarantine-seal-unavailable' ] + $blocked;
			} else {
				$guard();
				$commit();
				$repair = GraphRepairBatch::repairQuarantine( $language, $inventoryLimit );
				$guard();
				$commit();
				$progress( 'maintenance-quarantine-repair', $repair );
				if ( !in_array( $repair['status'], [ 'quarantine-no-repair-needed',
					'quarantine-candidates-repaired' ], true ) ) {
					$publication = [ 'reason' => $repair['status'] ] + $blocked;
				} else {
					// Repeat the full audit; never trust a repair receipt.
					$publication = $observation->plannerSeal()->publishRecoveredQuarantine(
						$language, $inventoryLimit, $seconds, $guard );
				}
			}
		}
		$progress( 'maintenance-quarantine-publication', $publication );
		$pending = GraphChangeJournal::pending( $db, 1 );
		$after = self::pendingCount( $db );
		$success = $publication['status'] === 'quarantine-recovered' && !$pending &&
			GraphChangeJournal::matchesFence( $db, $contract, time() );
		$commit();
		return [
			'status' => $success ? 'processed' : 'blocked',
			'reason' => $success ? null : ( $publication['reason'] ?? 'superseded-after-publication' ),
			'checkpoint_written' => $publication['checkpoint_written'],
			'journal_pending_observed' => (bool)$pending,
			'global_pending_observed' => $pending && $pending[0]['namespace'] < 0,
			'pending_count_before_observed' => $before, 'pending_count_after_observed' => $after,
			'acknowledged' => $publication['acknowledged'],
			'processed_sources' => $repair['processed_sources'] ?? 0,
			'full_validation_performed' => $publication['checkpoint_written'],
			'coverage_certified' => false, 'quarantine_repair' => $repair,
			'quarantine_publication' => $publication,
			'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ),
		];
	}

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
		?ArgumentGraphDependencyObservationInstallation $observation = null ): array {
		if ( $rounds < 1 || $rounds > 100 || $renewLimit < 0 || $renewLimit > 100 ||
			$renewBefore < 0 || $renewBefore > 1209600 ) {
			throw new InvalidArgumentException( 'Invalid maintenance budget' );
		}
		if ( $observation !== null && ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' ) ) {
			throw new InvalidArgumentException( 'Observation maintenance requires reviewed CLI mode' );
		}
		$started = hrtime( true );
		$guard();
		$commit();
		$observationReport = null;
		$synchronize = $observePlan = $seal = null;
		$scopeRefusal = null;
		$scopeEnabled = false;
		if ( $observation !== null ) {
			$initial = $observation->runLocked( 'status' );
			$observationReport = [
				'format' => $initial['format'], 'schema_ready' => $initial['ready'],
				'indexed_chunks' => 0, 'unindexed_chunks' => 0, 'refused_chunks' => 0, 'last_refusal' => null,
				'step_status' => null, 'step_reason' => null, 'recheck_status' => null, 'recheck_reason' => null,
				'authoritative' => false, 'readers_enabled' => false,
				'planner_matching' => 0, 'planner_different' => 0, 'planner_unavailable' => 0, 'planner_skipped' => 0,
				'planner_last_status' => null, 'planner_last_reason' => null,
				'planner_scan_us' => 0, 'planner_index_us' => 0,
				'planner_scanned_states' => 0, 'planner_scanned_edges' => 0, 'planner_matched_rows' => 0,
				'planner_suppressed_chunks' => 0, 'index_write_attempts' => 0, 'index_write_us' => 0,
				'planner_indexed' => 0, 'planner_fallback' => 0, 'planner_guard_refusals' => 0,
				'planner_verified_index_us' => 0, 'planner_verified_matched_rows' => 0,
				'indexed_repair_ms' => 0, 'fallback_repair_ms' => 0,
				'seal' => $initial['seal'] ?? null, 'seal_audit_status' => null,
				'seal_audit_reason' => null, 'seal_audit_elapsed_ms' => null,
				'seal_audit_adopted_control' => null, 'seal_recovery' => null,
				'scope_storage' => $initial['scope_storage'], 'scope_prepared' => 0,
				'scope_published' => 0, 'scope_refused' => 0, 'scope_guard_refusals' => 0,
				'scope_last_reason' => null, 'scope_preparation_ms' => 0,
				'scope_publication_ms' => 0, 'scope_first_published_ms' => null,
				'equivalent_checkpoints' => 0,
				'scope_initial_activation_reason' => 'schema-not-ready',
			];
			if ( $initial['ready'] ) {
				if ( ( $initial['seal']['ready'] ?? false ) === true ) {
					$seal = $observation->plannerSeal();
					$scopeEnabled = $reviewedRenewal !== null && $initial['scope_storage'] === 'owned' &&
						Publication::enabledForContract( $reviewedRenewal['contract'] );
				}
				$observationReport['scope_initial_activation_reason'] = $scopeEnabled ? 'enabled' :
					( !( $initial['seal']['ready'] ?? false ) ? 'seal-not-ready' :
						( $reviewedRenewal === null ? 'reviewed-renewal-unavailable' :
							( $initial['scope_storage'] !== 'owned' ? 'storage-not-owned' : 'contract-not-enabled' ) ) );
				$observePlan = static function ( IDatabase $connection, int $epoch, array $changes,
					array $reference, int $scanUs ) use ( &$observationReport, &$scopeRefusal ): void {
					$result = ArgumentGraphDependencyIndex::comparePlanForObservation(
						$connection, $epoch, $changes, $reference, $scanUs );
					$observationReport['planner_' . $result['status']]++;
					$observationReport['planner_last_status'] = $result['status'];
					$observationReport['planner_last_reason'] = $result['reason'];
					foreach ( [ 'scan_us', 'index_us', 'scanned_states', 'scanned_edges', 'matched_rows' ] as $key ) {
						$observationReport['planner_' . $key] += $result[$key] ?? 0;
					}
					// A proven discrepancy/invalid row is not a harmless
					// budget refusal. Do not advance this optional index
					// with the next ordinary verified write. Its old
					// generation will become stale on real graph advance.
					// Partial builds and ordinary lookup budget refusals
					// still use the existing synchronizer.
					if ( $result['status'] === 'different' ||
						$result['reason'] === 'invalid-index-row' ) {
						$scopeRefusal = $result['reason'];
					}
				};
				// This is ONLY the existing verified writer, with an
				// optional shadow update inside the owning transaction.
				// Never adopt a stale generation or an absent build.
				$synchronize = static function ( IDatabase $connection, int $before, int $after,
					array $sources ) use ( &$observationReport, &$scopeRefusal, $seal ): void {
					if ( $scopeRefusal !== null ) {
						$result = $scopeRefusal;
						$observationReport['planner_suppressed_chunks']++;
					} else {
						$started = hrtime( true );
						$result = ArgumentGraphDependencyIndex::synchronizeForObservation( $connection, $before, $after, $sources );
						$observationReport['index_write_attempts']++;
						$observationReport['index_write_us'] += (int)round( ( hrtime( true ) - $started ) / 1000 );
					}
					$seal?->finish( $connection, $before, $after, $result === 'synchronized' );
					$key = $result === 'synchronized' ? 'indexed_chunks' : 'unindexed_chunks';
					$observationReport[$key]++;
					if ( !in_array( $result, [ 'synchronized', 'stale-or-absent' ], true ) ) {
						$observationReport['refused_chunks']++;
						$observationReport['last_refusal'] = $result;
					}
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
					if ( !$live && !GraphReadReview::enabled() ) {
						$remaining = array_merge( $remaining, $chunk );
						continue;
					}
					$guard();
					$commit();
					// Use the existing consistent preparation boundary for the
					// complete literal proof. Such rows leave the expiry queue
					// permanently; dynamic/unknown inputs retain private parsing.
					$sources = $db->doAtomicSection( __METHOD__, static function () use ( $chunk ): array {
						$sources = [];
						foreach ( $chunk as $id ) {
							$sources[] = GraphStore::preparePage( $id, false, true, true,
								GraphReadReview::enabled() );
						}
						return $sources;
					}, IDatabase::ATOMIC_CANCELABLE );
					$commit();
					$previous = null;
					$result = GraphStore::renewIdentical( $sources, $reviewedRenewal['language'],
						$reviewedRenewal['contract'], $epoch,
						$seal === null ? null : static function ( IDatabase $connection, int $generation, array $ids ) use ( $seal, &$previous ): bool {
							$previous = $seal->lockObservation( $connection, $generation, $ids );
							return $previous !== null;
						},
						$seal === null ? null : static function ( IDatabase $connection, int $before, int $after, array $ids ) use ( $seal, &$previous ): void {
							ArgumentGraphDependencyIndex::synchronize( $connection, $before, $after, $ids, $previous );
							$seal->finish( $connection, $before, $after, true );
						} );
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
			$seal?->resetPlan();
			$repair = null;
			if ( $seal !== null && $reviewedRenewal !== null ) {
				// Entirely neutral captures are already readable, including
				// a scope larger than the request's ten-source budget. Consume
				// their observations with the same unchanged-generation writer.
				$repair = ArgumentGraphDependencySeal::reconcileNeutralWorker();
				$commit();
				if ( $repair !== null ) {
					$observationReport['equivalent_checkpoints']++;
				}
			}
			if ( $scopeEnabled && $repair === null ) {
				require_once __DIR__ . '/ArgumentGraphNavigationImpact.php';
				$scopeStart = hrtime( true );
				$prepared = ArgumentGraphNavigationImpact::prepareReviewed( $observation, 10 );
				$observationReport['scope_preparation_ms'] += round( ( hrtime( true ) - $scopeStart ) / 1e6, 3 );
				$publication = $prepared;
				if ( $prepared['status'] === 'prepared' ) {
					$observationReport['scope_prepared']++;
					$reference = $prepared['reference'];
					$publicationStart = hrtime( true );
					$publication = $reference->publishReviewed();
					$publishedAt = hrtime( true );
					$observationReport['scope_publication_ms'] += round( ( $publishedAt - $publicationStart ) / 1e6, 3 );
					if ( $publication['status'] === 'published' ) {
						$observationReport['scope_published']++;
						// Diagnostic only: first successful publication since entry
						// to this pass, not since the edit or scheduler wake.
						$observationReport['scope_first_published_ms'] ??= round( ( $publishedAt - $started ) / 1e6, 3 );
						// No second parse or plan: the actual verified writer
						// consumes precisely the independently checked batch.
						$repair = $reference->runPublishedReviewed( 10, $synchronize );
						if ( ( $repair['equivalent_checkpoint'] ?? false ) === true ) {
							$observationReport['equivalent_checkpoints']++;
						}
					}
				}
				if ( $repair === null ) {
					$observationReport['scope_refused']++;
					$observationReport['scope_last_reason'] = $publication['reason'] ?? $publication['status'];
				}
			}
			if ( $repair === null ) {
				$seal?->resetPlan();
				$repair = GraphRepairBatch::runCampaign( 100, 10, false, 4000, null, true, true, true,
					$synchronize, $observePlan, $seal === null ? null : $seal->plan( ... ),
					$seal === null ? null : $seal->lockPlanned( ... ) );
			}
			if ( $seal !== null ) {
				$firstMs = round( ( hrtime( true ) - $repairStart ) / 1e6, 3 );
				if ( ( $repair['planner_mode'] ?? null ) === 'indexed' ) {
					$observationReport['planner_indexed']++;
					$observationReport['planner_verified_index_us'] += $repair['planner_elapsed_us'];
					$observationReport['planner_verified_matched_rows'] += $repair['planner_matched_rows'];
					$observationReport['indexed_repair_ms'] += $firstMs;
				} elseif ( ( $repair['planner_mode'] ?? null ) === 'scan-fallback' ) {
					$observationReport['planner_fallback']++;
					$observationReport['fallback_repair_ms'] += $firstMs;
				}
				// The witness changed after planning. No refused chunk was
				// written. Replan in this SAME pass, preserving the original
				// dirty entries and the remaining verified chunk budget.
				if ( in_array( $repair['status'], [ 'index-proof-superseded', 'scope-publication-unavailable' ], true ) ) {
					if ( $repair['status'] === 'scope-publication-unavailable' ) {
						$observationReport['scope_guard_refusals']++;
						$scopeEnabled = false;
					} else {
						$observationReport['planner_guard_refusals']++;
					}
					$remaining = 4000 - ( $repair['committed_chunks'] ?? 0 );
					if ( $remaining > 0 ) {
						$first = $repair;
						$seal->resetPlan();
						$guard();
						$commit();
						$fallbackStart = hrtime( true );
						$repair = GraphRepairBatch::runCampaign( 100, 10, false, $remaining, null, true, true, true,
							$synchronize, $observePlan );
						$observationReport['planner_fallback']++;
						$observationReport['fallback_repair_ms'] += round( ( hrtime( true ) - $fallbackStart ) / 1e6, 3 );
						foreach ( [ 'processed_sources', 'committed_chunks', 'verified', 'verified_exclusions',
							'deferred_terminal_occurrences' ] as $key ) {
							$repair[$key] = ( $repair[$key] ?? 0 ) + ( $first[$key] ?? 0 );
						}
						$repair['planner_mode'] = 'scan-fallback-after-guard';
					}
				}
			}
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
			if ( in_array( $reason, [ 'superseded-token', 'superseded-epoch', 'index-proof-superseded', 'scope-publication-unavailable' ], true ) ||
				( $reason === 'unavailable-source' && in_array( $repair['reason'] ?? '',
					[ 'changed-observation', 'source-changed-or-redirect' ], true ) ) ) {
				$status = 'pending';
				continue;
			}
			$status = 'blocked';
			break;
		}
		if ( $observation !== null ) {
			// Editorial work takes priority. A complete installed seal
			// can independently recertify retained rows in one snapshot;
			// without it the old bounded audit remains the safe fallback.
			// Neither path starts an empty fill or executes DDL.
			$pending = GraphChangeJournal::pending( $db, 1 );
			$commit();
			$observed = $observation->runLocked( 'status' );
			$build = $observed['build'] ?? null;
			$sealState = $observed['seal'] ?? [];
			$useRetainedSeal = $status !== 'blocked' && !$pending && $observed['ready'] &&
				( $sealState['ready'] ?? false ) && ( $sealState['binding_available'] ?? false ) &&
				( $sealState['retained_candidate'] ?? false ) && !$sealState['planner_current'];
			$canAudit = $useRetainedSeal && !$sealState['audit_parked'] &&
				$status === 'idle' && !$initialPending && !$counts['rounds'];
			if ( $canAudit && $reviewedRenewal !== null ) {
				// The production caller publishes/renews the global reader
				// checkpoint after this pass. Do not put an optional full
				// index audit ahead of repair completion or that publication.
				$canAudit = GraphChangeJournal::matchesFence(
					$db, $reviewedRenewal['contract'], time() + 30 );
				$commit();
			}
			if ( $canAudit ) {
				$observed = self::auditRetained( $observation, $observationReport, $commit, $guard,
					$reviewedRenewal !== null );
				$build = $observed['build'] ?? null;
			}
			// A refused or parked exact audit is not advanced by a
			// redundant bounded step. That would change the revision and
			// repeatedly wake the very same failed full audit. Retained
			// rows and tokens remain available for verified recovery.
			if ( !$useRetainedSeal && $status === 'idle' && !$initialPending && !$counts['rounds'] && !$pending &&
				$observed['ready'] && !$observed['generation_matches_observed'] &&
				( ( $build === null && $observed['retained_generation'] ) ||
					( $build !== null && $build['phase'] === 'audit' && !$build['epoch_matches_observed'] ) ) ) {
				$guard();
				$commit();
				$observed = $observation->runLocked( 'recheck' );
				$observationReport['recheck_status'] = $observed['detail']['status'];
				$observationReport['recheck_reason'] = $observed['detail']['reason'] ?? null;
				$build = $observed['build'] ?? null;
			}
			if ( !$useRetainedSeal && $status !== 'blocked' && !$pending && $observed['ready'] && $build &&
				$build['epoch_matches_observed'] && in_array( $build['phase'], [ 'build', 'audit' ], true ) ) {
				$guard();
				$commit();
				$step = $observation->runLocked( 'step', 100, true );
				$observationReport['step_status'] = $step['detail']['status'];
				$observationReport['step_reason'] = $step['detail']['reason'] ?? null;
				$observationReport['step_sources'] = $step['detail']['sources'] ?? 0;
				$observationReport['step_elapsed_ms'] = $step['elapsed_ms'];
				$observed = $step;
				$guard();
				$commit();
			}
			$observationReport['schema_ready'] = $observed['ready'];
			$observationReport['generation_matches_observed'] = $observed['generation_matches_observed'] ?? false;
			$observationReport['build'] = $observed['build'] ?? null;
			$observationReport['seal'] = $observed['seal'] ?? null;
			$observationReport['scope_enabled_at_end_of_pass'] = $scopeEnabled;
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

	/**
	 * An active wiki may never have an entirely idle pass. Only after the
	 * ordinary reviewed checkpoint is published, allow the same exact
	 * retained-index audit once, without delaying graph repair/publication.
	 * The audit itself locks the clean epoch and independently verifies
	 * the entire index; no previous observation is a certificate.
	 */
	public static function recertifyAfterCheckpoint( IDatabase $db, string $contract,
		array $maintenance, array $checkpoint, ArgumentGraphDependencyObservationInstallation $observation,
		callable $commit, callable $guard, callable $progress ): array {
		$report = $maintenance['dependency_observation'] ?? null;
		$seal = $report['seal'] ?? [];
		if ( $maintenance['status'] !== 'processed' || $maintenance['journal_pending_observed'] ||
			$checkpoint['status'] !== 'checkpoint-written' || !$checkpoint['checkpoint_written'] ||
			$observation->reviewedContract() !== $contract || !$report || !$report['schema_ready'] ||
			$report['seal_audit_status'] !== null || !( $seal['ready'] ?? false ) ||
			!( $seal['binding_available'] ?? false ) || !( $seal['retained_candidate'] ?? false ) ||
			$seal['planner_current'] || $seal['audit_parked'] ) {
			return $maintenance;
		}
		// A new edit or expiry after publication defers optional recovery.
		$live = GraphChangeJournal::matchesFence( $db, $contract, time() + 30 );
		$commit();
		if ( !$live ) {
			return $maintenance;
		}
		$observed = self::auditRetained( $observation, $report, $commit, $guard, true );
		$report['schema_ready'] = $observed['ready'];
		$report['generation_matches_observed'] = $observed['generation_matches_observed'] ?? false;
		$report['build'] = $observed['build'] ?? null;
		$report['seal'] = $observed['seal'] ?? null;
		$maintenance['dependency_observation'] = $report;
		// A distinct event avoids counting the original pass twice.
		$progress( 'maintenance-dependency-recertification', $report );
		return $maintenance;
	}

	private static function auditRetained( ArgumentGraphDependencyObservationInstallation $observation,
		array &$report, callable $commit, callable $guard, bool $recover ): array {
		$guard();
		$commit();
		$observed = $observation->runLocked( 'seal-audit', 50, false, true, $recover );
		$report['seal_audit_status'] = $observed['detail']['status'];
		$report['seal_audit_reason'] = $observed['detail']['reason'] ?? null;
		$report['seal_audit_elapsed_ms'] = $observed['elapsed_ms'];
		$report['seal_audit_adopted_control'] = $observed['detail']['adopted_control'] ?? null;
		$report['seal_recovery'] = $observed['detail']['recovery'] ?? null;
		$guard();
		$commit();
		return $observed;
	}

	private static function pendingCount( IDatabase $db ): int {
		return (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( GraphChangeJournal::TABLE )->where( 'wagc_namespace <> -1' )
			->caller( __METHOD__ )->fetchField();
	}
}
