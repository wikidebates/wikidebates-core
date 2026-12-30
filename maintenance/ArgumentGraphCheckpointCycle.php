<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof;
use Wikimedia\Rdbms\IDatabase;

/**
 * Owned experimental checkpoint lifecycle. Its domain-separated contract
 * is not a production deployment or permission contract. No web reader
 * may use it as authority. The caller must own the installation lock.
 */
final class ArgumentGraphCheckpointCycle {
	public static function contract( array $state ): string {
		if ( ( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
			( $state['scan_complete'] ?? null ) !== true ||
			!in_array( $state['language'] ?? null, [ 'fr', 'en' ], true ) ||
			!is_string( $state['campaign_id'] ?? null ) ||
			!preg_match( '/^[0-9a-f]{32}$/D', $state['campaign_id'] ) ) {
			throw new RuntimeException( 'Expected completed verified migration for experimental checkpoint' );
		}
		$parts = [ 'wikidebates-graph-experimental-checkpoint-v1', $state['language'], $state['campaign_id'] ];
		foreach ( [ 'runtime_sha256', 'database_sha256', 'capture_sha256' ] as $key ) {
			if ( !is_string( $state[$key] ?? null ) || !preg_match( '/^[0-9a-f]{64}$/D', $state[$key] ) ) {
				throw new RuntimeException( 'Invalid experimental checkpoint binding' );
			}
			$parts[] = $state[$key];
		}
		$schema = $state['schema_sha256'] ?? null;
		if ( !is_array( $schema ) || count( $schema ) !== 3 ) {
			throw new RuntimeException( 'Invalid experimental checkpoint schema binding' );
		}
		foreach ( [ 'wk_argument_graph_change', 'wk_argument_graph_edge', 'wk_argument_graph_page' ] as $key ) {
			if ( !is_string( $schema[$key] ?? null ) || !preg_match( '/^[0-9a-f]{64}$/D', $schema[$key] ) ) {
				throw new RuntimeException( 'Invalid experimental checkpoint schema hash' );
			}
			$parts[] = $schema[$key];
		}
		return hash( 'sha256', serialize( $parts ) );
	}

	/** Revoke only our checkpoint; preserve every dirty entry and graph row. */
	public static function revoke( IDatabase $db, string $contract, ?string $previousContract = null,
		bool $preserveEpoch = false ): string {
		if ( !preg_match( '/^[0-9a-f]{64}$/D', $contract ) || $db->trxLevel() ||
			( $preserveEpoch && $previousContract !== null ) ||
			( $previousContract !== null && ( $previousContract === $contract ||
				!preg_match( '/^[0-9a-f]{64}$/D', $previousContract ) ) ) ) {
			throw new InvalidArgumentException( 'Expected fresh primary and exact experimental contract' );
		}
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $contract, $previousContract, $preserveEpoch ): string {
			$epoch = GraphChangeJournal::epoch( $db, true );
			$control = $db->newSelectQueryBuilder()
				->select( [ 'wagc_checkpoint', 'wagc_contract', 'wagc_valid_until' ] )
				->from( GraphChangeJournal::TABLE )
				->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
				->forUpdate()->caller( __METHOD__ )->fetchRow();
			if ( $control && $control->wagc_checkpoint === null && $control->wagc_contract === null &&
				(int)$control->wagc_valid_until === 0 ) {
				return 'absent';
			}
			if ( !$control || (int)$control->wagc_checkpoint !== $epoch || $control->wagc_contract === null ||
				!in_array( $control->wagc_contract, [ $contract, $previousContract ], true ) ||
				(int)$control->wagc_valid_until <= 0 ) {
				throw new RuntimeException( 'Refusing to revoke foreign or inconsistent checkpoint' );
			}
			if ( $preserveEpoch ) {
				// An exact retained-relation deployment suspends authority, not data.
				$db->newUpdateQueryBuilder()->update( GraphChangeJournal::TABLE )
					->set( [ 'wagc_checkpoint' => null, 'wagc_contract' => null, 'wagc_valid_until' => 0 ] )
					->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
					->caller( __METHOD__ )->execute();
			} else {
				GraphChangeJournal::advance( $db, $epoch );
			}
			return 'revoked';
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * A superseding ordinary edit is not evidence that the previous graph
	 * baseline is corrupt. Keep it only for the existing opt-in scoped
	 * producer to independently prove a subsequent exact batch. Pending
	 * entries still veto every global read, and a scoped read must bind
	 * the whole live journal. This does not publish or extend any lease.
	 * Global/non-main/oversized changes and contract handoffs keep the
	 * original conservative revocation path.
	 */
	private static function deferLocalPending( IDatabase $db, string $contract,
		?string $previousContract ): bool {
		if ( PHP_SAPI !== 'cli' || $previousContract !== null || !GraphReadReview::enabled() ||
			!GraphScopedNavigationProof::enabledForContract( $contract ) ) {
			return false;
		}
		$epoch = GraphChangeJournal::epoch( $db );
		$pending = GraphChangeJournal::pending( $db, 101 );
		if ( !$pending || count( $pending ) > 100 ) {
			return false;
		}
		foreach ( $pending as $entry ) {
			if ( $entry['namespace'] !== NS_MAIN ) {
				return false;
			}
		}
		$baseline = $db->newSelectQueryBuilder()->select( 'wagc_valid_until' )
			->from( GraphChangeJournal::TABLE )->where( [
				'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
				'wagc_generation' => $epoch, 'wagc_checkpoint' => $epoch,
				'wagc_contract' => $contract, 'wagc_valid_until>' . $db->addQuotes( time() ),
			] )->caller( __METHOD__ )->fetchField();
		return $baseline !== false && (int)$baseline > time();
	}

	/**
	 * Finish bounded verified maintenance. The publication primitive
	 * repeats the compact audit and takes the atomic clean-epoch boundary.
	 * Guard checks exact installed metadata and initialized runtime.
	 * The caller must revoke its owned checkpoint after any failed guard.
	 */
	public static function finish( IDatabase $db, string $language, string $contract, int $seconds,
		array $maintenance, callable $commit, callable $guard, ?string $previousContract = null,
		bool $relationOnly = false ): array {
		if ( $seconds < 1 || $seconds > 3600 ) {
			throw new InvalidArgumentException( 'Invalid experimental checkpoint lifetime' );
		}
		$guard();
		$commit();
		if ( !in_array( $maintenance['status'], [ 'idle', 'processed' ], true ) ||
			$maintenance['journal_pending_observed'] ) {
			$defer = $maintenance['status'] === 'pending' && $maintenance['journal_pending_observed'] &&
				self::deferLocalPending( $db, $contract, $previousContract );
			$commit();
			$revoked = $defer ? 'retained-local-pending' : self::revoke( $db, $contract, $previousContract );
			$commit();
			return [ 'status' => 'blocked', 'reason' => 'maintenance-not-clean',
				'checkpoint_written' => false, 'revocation' => $revoked ];
		}
		$epoch = GraphChangeJournal::epoch( $db );
		$commit();
		$result = ArgumentGraphCheckpointAssessment::publishReviewed(
			$db, $language, $contract, $epoch, $seconds, $previousContract, $relationOnly );
		$commit();
		$guard();
		$commit();
		if ( $result['checkpoint_written'] && !GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
			$result['status'] = 'blocked';
			$result['reason'] = 'superseded-after-publication';
		}
		$commit();
		if ( $result['status'] === 'blocked' ) {
			$defer = in_array( $result['reason'], [ 'pending', 'superseded-after-publication' ], true ) &&
				self::deferLocalPending( $db, $contract, $previousContract );
			$commit();
			$result['revocation'] = $defer ? 'retained-local-pending' : self::revoke( $db, $contract, $previousContract );
			$commit();
		}
		return $result;
	}
}
