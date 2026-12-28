<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCoverage;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use Wikimedia\Rdbms\IDatabase;

/**
 * Compact read-only assessment of the existing verified migration.
 * The caller owns the installation lock and checks exact runtime and
 * capture metadata before and after the snapshot. Observation is read-only;
 * the separate publication primitive requires a reviewed caller. Neither
 * an observation nor the SQL primitive alone certifies production coverage.
 */
final class ArgumentGraphCheckpointAssessment {
	/** Cumulative expiry counts, including negative/no-native-call states. */
	public static function expiry( IDatabase $db, int $now ): array {
		if ( $now < 1 ) {
			throw new InvalidArgumentException( 'Invalid assessment clock' );
		}
		$fields = [
			'sources' => 'COUNT(*)',
			'min_valid_until' => 'MIN(wagp_valid_until)',
			'max_valid_until' => 'MAX(wagp_valid_until)',
		];
		$windows = [ 'expired' => 0, 'within_5m' => 300, 'within_1h' => 3600,
			'within_6h' => 21600, 'within_24h' => 86400, 'within_7d' => 604800, 'within_14d' => 1209600 ];
		foreach ( $windows as $name => $seconds ) {
			$fields[$name] = 'COALESCE(SUM(CASE WHEN wagp_valid_until <= ' .
				$db->addQuotes( $now + $seconds ) . ' THEN 1 ELSE 0 END), 0)';
		}
		$row = $db->newSelectQueryBuilder()->select( $fields )->from( GraphStore::PAGES )
			->caller( __METHOD__ )->fetchRow();
		$result = [ 'sources' => (int)$row->sources,
			'min_valid_until' => $row->min_valid_until === null ? null : (int)$row->min_valid_until,
			'max_valid_until' => $row->max_valid_until === null ? null : (int)$row->max_valid_until ];
		foreach ( $windows as $name => $seconds ) {
			$result[$name] = (int)$row->$name;
		}
		return $result;
	}

	/**
	 * Read a fresh RR snapshot, then take the short current clean-epoch
	 * lock. Do all compact scans BEFORE locking the dirty-key ranges.
	 * A concurrently committed graph write or dirty token vetoes the
	 * observation. The caller must commit immediately after return.
	 * This intentionally does not repair or acknowledge any tokens.
	 */
	public static function observe( IDatabase $db, string $language, int $maxSeconds = 300 ): array {
		return self::check( $db, $language, $maxSeconds, null, null, null );
	}

	/**
	 * Atomic publication primitive for a separately reviewed contract.
	 * The future caller must own the installation lock, independently
	 * verify deployment, migration provenance, capture, runtime and
	 * permission contract, and commit immediately. An old JSON report
	 * cannot serve as authority. Not exposed by the experimental CLI;
	 * its only caller today is the disposable installation test.
	 */
	public static function publishReviewed( IDatabase $db, string $language, string $contract,
		int $expectedEpoch, int $maxSeconds = 300, ?string $previousContract = null, bool $relationOnly = false ): array {
		if ( !preg_match( '/^[0-9a-f]{64}$/D', $contract ) || $expectedEpoch < 1 ||
			( $previousContract !== null && ( $previousContract === $contract ||
				!preg_match( '/^[0-9a-f]{64}$/D', $previousContract ) ) ) ) {
			throw new InvalidArgumentException( 'Expected reviewed contract pair and positive epoch' );
		}
		// Only the existing persistent reviewed scope may use the actual
		// evidence lifetime instead of a scheduled maintenance lease.
		if ( $relationOnly && ( $previousContract !== null || !GraphRenderCache::semanticEnabled() ||
			!GraphScopedNavigationProof::enabledForContract( $contract ) ) ) {
			throw new InvalidArgumentException( 'Persistent checkpoint requires the installed semantic scope' );
		}
		return self::check( $db, $language, $maxSeconds, $contract, $expectedEpoch, $previousContract, null, $relationOnly );
	}

	/**
	 * Internal continuation of the owned quarantine transaction. The caller
	 * has independently audited all sources, locked the original journal
	 * and mutation seal, and acknowledged those exact tokens. The outer
	 * transaction MUST roll back if this assessment refuses publication.
	 * An exported audit report is never an input to this primitive.
	 */
	public static function publishQuarantineLocked( IDatabase $db, string $language, string $contract,
		int $expectedEpoch, int $maxSeconds, int $freshDeadline ): array {
		if ( PHP_SAPI !== 'cli' || !$db->trxLevel() || $expectedEpoch < 1 ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) || $freshDeadline < 1 ) {
			throw new InvalidArgumentException( 'Expected owned quarantine publication transaction' );
		}
		return self::check( $db, $language, $maxSeconds, $contract, $expectedEpoch, null, $freshDeadline );
	}

	private static function check( IDatabase $db, string $language, int $maxSeconds,
		?string $contract, ?int $expectedEpoch, ?string $previousContract, ?int $freshDeadline = null,
		bool $relationOnly = false ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $maxSeconds < 1 || $maxSeconds > 3600 ||
			( $freshDeadline === null ? (bool)$db->trxLevel() : !$db->trxLevel() ) ) {
			throw new InvalidArgumentException( 'Expected a fresh dedicated primary and bounded assessment' );
		}
		$started = time();
		$start = hrtime( true );
		$result = $db->doAtomicSection( __METHOD__, static function () use (
			$db, $language, $maxSeconds, $started, $contract, $expectedEpoch, $previousContract, $freshDeadline, $relationOnly
		): array {
			$epoch = GraphChangeJournal::epoch( $db );
			$pending = GraphChangeJournal::pending( $db, 1 );
			$phase = hrtime( true );
			$expiry = self::expiry( $db, $started );
			$phases = [ 'expiry' => round( ( hrtime( true ) - $phase ) / 1e6, 3 ) ];
			$report = [
				'epoch' => $epoch, 'observed_at' => $started, 'expiry' => $expiry,
				'pending_count' => (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
					->from( GraphChangeJournal::TABLE )->where( 'wagc_namespace <> -1' )
					->caller( __METHOD__ )->fetchField(),
				'potential_valid_until' => null, 'coverage_certified' => false,
				'full_validation_performed' => false, 'checkpoint_written' => false,
				'assessment_phases_ms' => $phases,
			];
			if ( $expectedEpoch !== null && $epoch !== $expectedEpoch ) {
				return [ 'status' => 'blocked', 'reason' => 'superseded-epoch' ] + $report;
			}
			if ( $pending ) {
				return [ 'status' => 'blocked', 'reason' => $pending[0]['namespace'] < 0 ?
					'global-pending' : 'pending' ] + $report;
			}
			if ( !$expiry['sources'] || $expiry['min_valid_until'] === null ) {
				return [ 'status' => 'blocked', 'reason' => 'empty-inventory' ] + $report;
			}
			$phase = hrtime( true );
			$report['structural_gaps'] = GraphCoverage::inspect( $db, $language, $started );
			$report['assessment_phases_ms']['structural'] = round( ( hrtime( true ) - $phase ) / 1e6, 3 );
			$phase = hrtime( true );
			$unresolved = GraphCoverage::unresolvedEdges( $db );
			$report['unresolved_sample_count'] = count( $unresolved['unresolved_sample'] );
			$report['unresolved_sample_truncated'] = $unresolved['unresolved_sample_truncated'];
			$report['assessment_phases_ms']['unresolved'] = round( ( hrtime( true ) - $phase ) / 1e6, 3 );
			$phase = hrtime( true );
			$report['terminal_coverage'] = GraphStoredAudit::terminalCoverageCompact( $db, $language, $started );
			$report['assessment_phases_ms']['terminal'] = round( ( hrtime( true ) - $phase ) / 1e6, 3 );
			if ( $expiry['expired'] || $report['structural_gaps']['source_gap'] !== null ||
				$report['structural_gaps']['obsolete_state'] !== null ||
				$report['structural_gaps']['orphan_edge'] !== null ||
				$report['unresolved_sample_count'] || $report['terminal_coverage']['status'] !== 'observations-match' ) {
				return [ 'status' => 'blocked', 'reason' => 'coverage-or-expiry' ] + $report;
			}
			$boundaryStart = hrtime( true );
			$boundary = GraphChangeJournal::lockCleanEpoch( $db, $epoch );
			$report['boundary'] = $boundary;
			$report['boundary_ms'] = round( ( hrtime( true ) - $boundaryStart ) / 1e6, 3 );
			if ( $boundary !== 'locked' ) {
				return [ 'status' => 'blocked', 'reason' => $boundary ] + $report;
			}
			$until = min( $relationOnly ? PHP_INT_MAX : $started + $maxSeconds,
				$expiry['min_valid_until'], $freshDeadline ?? PHP_INT_MAX );
			if ( $until <= time() ) {
				return [ 'status' => 'blocked', 'reason' => 'expired-during-assessment' ] + $report;
			}
			if ( $contract !== null ) {
				// The current control row and dirty ranges are already
				// locked. Do not overwrite another contract or adopt an
				// inconsistent pre-existing publication.
				$control = $db->newSelectQueryBuilder()
					->select( [ 'wagc_checkpoint', 'wagc_contract', 'wagc_valid_until' ] )
					->from( GraphChangeJournal::TABLE )
					->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
					->forUpdate()->caller( __METHOD__ )->fetchRow();
				$empty = $control && $control->wagc_checkpoint === null &&
					$control->wagc_contract === null && (int)$control->wagc_valid_until === 0;
				$owned = $control && (int)$control->wagc_checkpoint === $epoch &&
					$control->wagc_contract === $contract && (int)$control->wagc_valid_until > 0;
				$predecessor = $control && $previousContract !== null && $control->wagc_contract === $previousContract &&
					(int)$control->wagc_checkpoint === $epoch && (int)$control->wagc_valid_until > 0;
				if ( !$empty && !$owned && !$predecessor ) {
					return [ 'status' => 'blocked', 'reason' => 'foreign-or-inconsistent-checkpoint' ] + $report;
				}
				$now = time();
				if ( $until <= $now ) {
					return [ 'status' => 'blocked', 'reason' => 'expired-during-assessment' ] + $report;
				}
				// Replace only an approved predecessor, within this transaction.
				// Advance even on rollback so old cache proofs cannot revive.
				if ( $predecessor ) {
					GraphChangeJournal::advance( $db, $epoch );
					$epoch++;
					$report['epoch'] = $epoch;
				}
				if ( $previousContract !== null ) {
					$report['handoff'] = $predecessor ? 'transferred' : ( $owned ? 'already-current' : 'unsealed' );
				}
				if ( !GraphChangeJournal::checkpoint( $db, $epoch, $contract, $until, $now ) ) {
					// Under the locked boundary this is unexpected.
					// Abort rather than return a possibly changed gate.
					throw new RuntimeException( 'Locked checkpoint publication failed' );
				}
				$report['checkpoint_written'] = true;
				$report['potential_valid_until'] = $until;
				return [ 'status' => 'checkpoint-written', 'reason' => null ] + $report;
			}
			$report['potential_valid_until'] = $until;
			return [ 'status' => 'observed-clean', 'reason' => null ] + $report;
		}, IDatabase::ATOMIC_CANCELABLE );
		return $result + [ 'assessment_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ) ];
	}
}
