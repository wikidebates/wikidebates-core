<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopedFence as Fence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopePublication as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

/**
 * Trusted LAB publisher. The only constructor is the real impact
 * computation with independent index parity and private projections.
 * No method accepts a caller-selected scope for publication.
 * No production hook, runner, table installer or cache caller.
 */
final class ArgumentGraphScopedPublication {
	private function __construct( private readonly array $witness, private readonly int $until,
		private readonly GraphRepairBatch $batch, private readonly array $sources ) {
	}

	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	/**
	 * Expensive preparation outside the short writer-lock boundary.
	 * Use the real primary and a caller-owned fresh observation. Commit
	 * that observation before invoking publishFixture.
	 */
	public static function prepareFixture( IDatabase $db, string $contract, bool $requireEvidence = false ): array {
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ) {
			return self::unavailable( 'fresh-cli-preparation-required' );
		}
		$started = time();
		$impact = ArgumentGraphNavigationImpact::observe( $db, $contract, true, $requireEvidence );
		if ( $impact['status'] !== 'candidate' ) {
			return $impact;
		}
		$witness = $impact['witness'];
		$until = min( $witness['valid_until'], $started + Publication::MAX_AGE,
			$impact['preverified_valid_until'] ?? PHP_INT_MAX );
		if ( $until <= time() || Publication::payload( $witness ) === null ||
			Fence::indexedPredicate( $db, null, $contract, $witness, time() ) === '1=0' ) {
			return self::unavailable( 'invalid-or-expired-preparation' );
		}
		return [
			'status' => 'prepared', 'authoritative' => false,
			'publication' => new self( $witness, $until, $impact['repair_batch'], $impact['prepared_ids'] ),
			'impact_count' => count( $witness['impact'] ),
			'repair_batch' => $impact['repair_batch'], 'prepared_sources' => $impact['prepared_sources'],
		] + ( !$requireEvidence ? [] : [
			'preverified_sources' => $impact['preverified_sources'],
			'preverified_inputs' => $impact['preverified_inputs'], 'preverified_edges' => $impact['preverified_edges'],
		] );
	}

	/** Exact bytes and a new identity for each committed publication. */
	private static function fields( array $witness, int $until ): array {
		$payload = Publication::payload( $witness );
		if ( $payload === null ) {
			throw new RuntimeException( 'invalid-scope-payload' );
		}
		return [
			'wsp_nonce' => bin2hex( random_bytes( 16 ) ),
			'wsp_digest' => hash( 'sha256', $payload ), 'wsp_until' => $until,
			'wsp_payload' => $payload,
		];
	}

	/**
	 * Publish under the actual graph epoch lock in a short fresh primary
	 * transaction. Caller commits. Source edits do not take this lock;
	 * if a new token commits after the check, the consuming predicate
	 * refuses even the committed publication. No parsing under the lock.
	 * A stale prepared object cannot replace the valid singleton.
	 */
	public function publishFixture( IDatabase $db ): array {
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ) {
			return self::unavailable( 'fresh-cli-publication-required' );
		}
		return $db->doAtomicSection( __METHOD__, function () use ( $db ): array {
			$epoch = Journal::epoch( $db, true );
			$now = time();
			if ( $epoch !== $this->witness['epoch'] || $this->until <= $now ) {
				return self::unavailable( 'superseded-preparation' );
			}
			$condition = Fence::indexedPredicate( $db, null, $this->witness['contract'], $this->witness, $now );
			$matched = $db->newSelectQueryBuilder()->select( 'wagc_generation' )
				->from( Journal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $condition,
				] )->caller( __METHOD__ )->fetchField();
			if ( (int)$matched !== $epoch || $this->until <= time() ) {
				return self::unavailable( 'superseded-preparation' );
			}
			$payload = Publication::payload( $this->witness );
			if ( $payload === null ) {
				return self::unavailable( 'invalid-preparation' );
			}
			$fields = self::fields( $this->witness, $this->until );
			$db->upsert( Publication::TABLE, [ 'wsp_id' => 1 ] + $fields, [ [ 'wsp_id' ] ],
				$fields, __METHOD__ );
			return [ 'status' => 'published', 'authoritative' => false,
				'impact_count' => count( $this->witness['impact'] ), 'valid_until' => $this->until ];
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Lab-only in-process continuation of THIS publication and THIS exact
	 * prepared batch. All chunks retain the full original impact, even
	 * for already repaired sources: old/new edges never escape that
	 * conservative closure. Advance the index and local publication in
	 * the same real transaction, never the global checkpoint. A changed
	 * token, generation, publication or deadline closes the experiment.
	 * No persisted resume of a partially applied batch is authorized.
	 */
	public function runFixtureCampaign( IDatabase $db, int $chunkSize, ?callable $progress = null,
		?callable $afterPublicationWrite = null, bool $verify = false ): array {
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ) {
			return self::unavailable( 'fresh-cli-campaign-required' );
		}
		// Evidence-marked publications may only continue through the
		// existing independently verified write path.
		if ( isset( $this->witness['evidence'] ) && !$verify ) {
			return self::unavailable( 'verified-writes-required' );
		}
		$current = Publication::load( $db, $this->witness['contract'], time() );
		MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		if ( $current === null ||
			array_diff_key( $current, [ 'publication' => true ] ) !== $this->witness ||
			$current['publication']['until'] !== $this->until ) {
			return self::unavailable( 'publication-unavailable' );
		}
		$remaining = $this->sources;
		$next = null;
		$nextRemaining = [];
		$guard = function ( IDatabase $connection, int $before, array $ids, bool $final ) use (
			&$current, &$remaining
		): bool {
			return $current !== null && $current['epoch'] === $before &&
				array_slice( $remaining, 0, count( $ids ) ) === $ids &&
				$final === ( count( $ids ) === count( $remaining ) ) &&
				Publication::load( $connection, $this->witness['contract'], time() ) === $current;
		};
		$synchronize = function ( IDatabase $connection, int $before, int $after, array $ids ) use (
			&$current, &$remaining, &$next, &$nextRemaining, $afterPublicationWrite
		): void {
			ArgumentGraphDependencyIndex::synchronize( $connection, $before, $after, $ids );
			$nextRemaining = array_slice( $remaining, count( $ids ) );
			$previous = [
				'wsp_id' => 1, 'wsp_nonce' => $current['publication']['nonce'],
				'wsp_digest' => $current['publication']['digest'], 'wsp_until' => $this->until,
			];
			$next = null;
			if ( !$nextRemaining || $this->until <= time() ||
				Journal::pending( $connection, 101 ) !== $this->witness['entries'] ) {
				// Final chunk or superseded scope. Retire only OUR row.
				// The graph repair itself need not be discarded merely
				// because the optional local observation has expired.
				$connection->delete( Publication::TABLE, $previous, __METHOD__ );
			} else {
				$witness = $this->witness;
				$witness['epoch'] = $after;
				$witness['continuation'] = [
					'origin_epoch' => $this->witness['epoch'], 'remaining' => $nextRemaining,
				];
				$fields = self::fields( $witness, $this->until );
				$connection->update( Publication::TABLE, $fields, $previous, __METHOD__ );
				$next = $witness + [ 'publication' => [
					'nonce' => $fields['wsp_nonce'], 'digest' => $fields['wsp_digest'], 'until' => $this->until,
				] ];
			}
			if ( $connection->affectedRows() !== 1 ) {
				throw new RuntimeException( 'scope-publication-write-conflict' );
			}
			// Explicit disposable fault-injection seam, not a hook.
			// No callback may commit or publish any other authority.
			if ( $afterPublicationWrite !== null ) {
				$afterPublicationWrite( $connection, $before, $after, $ids );
			}
		};
		$committed = static function ( array $report ) use (
			&$current, &$remaining, &$next, &$nextRemaining, $progress
		): void {
			// Adopt the new local in-memory cursor only after the actual
			// primary transaction has committed successfully.
			$current = $next;
			$remaining = $nextRemaining;
			if ( $progress !== null ) {
				$progress( $report );
			}
		};
		return $this->batch->runExperimentalPreparedCampaign( $chunkSize, $guard, $synchronize, $committed, $verify );
	}
}
