<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopedFence as Fence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopePublication as Publication;
use Wikimedia\Rdbms\IDatabase;

/**
 * Trusted LAB publisher. The only constructor is the real impact
 * computation with independent index parity and private projections.
 * No method accepts a caller-selected scope for publication.
 * No production hook, runner, table installer or cache caller.
 */
final class ArgumentGraphScopedPublication {
	private function __construct( private readonly array $witness, private readonly int $until ) {
	}

	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	/**
	 * Expensive preparation outside the short writer-lock boundary.
	 * Use the real primary and a caller-owned fresh observation. Commit
	 * that observation before invoking publishFixture.
	 */
	public static function prepareFixture( IDatabase $db, string $contract ): array {
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ) {
			return self::unavailable( 'fresh-cli-preparation-required' );
		}
		$started = time();
		$impact = ArgumentGraphNavigationImpact::observe( $db, $contract, true );
		if ( $impact['status'] !== 'candidate' ) {
			return $impact;
		}
		$witness = $impact['witness'];
		$until = min( $witness['valid_until'], $started + Publication::MAX_AGE );
		if ( $until <= time() || Publication::payload( $witness ) === null ||
			Fence::indexedPredicate( $db, null, $contract, $witness, time() ) === '1=0' ) {
			return self::unavailable( 'invalid-or-expired-preparation' );
		}
		return [
			'status' => 'prepared', 'authoritative' => false,
			'publication' => new self( $witness, $until ),
			'impact_count' => count( $witness['impact'] ),
			'repair_batch' => $impact['repair_batch'], 'prepared_sources' => $impact['prepared_sources'],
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
			$fields = [
				'wsp_nonce' => bin2hex( random_bytes( 16 ) ),
				'wsp_digest' => hash( 'sha256', $payload ), 'wsp_until' => $this->until,
				'wsp_payload' => $payload,
			];
			$db->upsert( Publication::TABLE, [ 'wsp_id' => 1 ] + $fields, [ [ 'wsp_id' ] ],
				$fields, __METHOD__ );
			return [ 'status' => 'published', 'authoritative' => false,
				'impact_count' => count( $this->witness['impact'] ), 'valid_until' => $this->until ];
		}, IDatabase::ATOMIC_CANCELABLE );
	}
}
