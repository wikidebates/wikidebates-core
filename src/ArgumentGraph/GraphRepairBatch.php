<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

/**
 * Experimental candidate reconciliation, not certification.
 * Prepare without writer locks; commit that read transaction before apply.
 * A large local scope can be staged in bounded transactions while keeping
 * all of its observed dirty tokens pending until the last transaction.
 * Only tests invoke these workers; global/unknown scopes remain pending.
 */
final class GraphRepairBatch {
	private function __construct(
		private readonly int $epoch,
		private readonly array $changes,
		private readonly array $prepared
	) {
	}

	private static function plan( IDatabase $db, int $identityLimit ): array {
		if ( !GraphStore::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return [ 'status' => 'not-installed' ];
		}
		// Read epoch before any graph/scope observation. Every competing
		// GraphStore write advances it, so a later repair cannot publish a
		// scope planned against older graph rows.
		$epoch = GraphChangeJournal::epoch( $db );
		$changes = GraphChangeJournal::pending( $db, $identityLimit );
		if ( !$changes ) {
			return [ 'status' => 'empty' ];
		}
		$plan = GraphRepairScope::plan( $db, $changes );
		$counts = [ 'identities' => count( $changes ), 'sources' => count( $plan['sources'] ) ];
		if ( $plan['mode'] !== 'targeted' ) {
			return [ 'status' => 'full-audit-required', 'reason' => $plan['reason'] ] + $counts;
		}
		return [
			'status' => 'planned', 'epoch' => $epoch, 'changes' => $changes,
			'ids' => array_keys( $plan['sources'] ),
		] + $counts;
	}

	private static function prepareSources( array $ids, bool $parseMissing ): array {
		$prepared = [];
		foreach ( $ids as $id ) {
			$source = GraphStore::preparePage( $id, $parseMissing );
			if ( !GraphStore::actionable( $source ) ) {
				return [ 'status' => 'unavailable-source', 'reason' => $source['status'] ];
			}
			$prepared[] = $source;
		}
		return [ 'status' => 'prepared', 'prepared' => $prepared ];
	}

	private static function validateBounds( int $identityLimit, int $sourceLimit ): void {
		if ( $identityLimit < 1 || $identityLimit > 100 || $sourceLimit < 1 || $sourceLimit > 100 ) {
			throw new \InvalidArgumentException( 'Expected bounded repair batch' );
		}
	}

	/** The caller owns the primary read transaction; no checkpoint is published. */
	public static function prepare( int $identityLimit = 25, int $sourceLimit = 25,
		bool $parseMissing = false ): array {
		self::validateBounds( $identityLimit, $sourceLimit );
		$plan = self::plan( GraphStore::database(), $identityLimit );
		if ( $plan['status'] !== 'planned' ) {
			return $plan;
		}
		$counts = [ 'identities' => $plan['identities'], 'sources' => $plan['sources'] ];
		if ( $plan['sources'] > $sourceLimit ) {
			return [ 'status' => 'scope-too-large' ] + $counts;
		}
		$source = self::prepareSources( $plan['ids'], $parseMissing );
		if ( $source['status'] !== 'prepared' ) {
			return $source + $counts;
		}
		return [
			'status' => 'prepared',
			'batch' => new self( $plan['epoch'], $plan['changes'], $source['prepared'] ),
		] + $counts;
	}

	/**
	 * Use a fresh primary transaction after preparation. Hold control before
	 * source locks; acknowledge exact tokens last. Any rejected source or
	 * superseded token rolls back this entire bounded write transaction.
	 * The caller commits the primary transaction after success.
	 */
	public function apply(): array {
		return $this->applyChunk( true );
	}

	private function applyChunk( bool $final ): array {
		$db = GraphStore::database();
		try {
			return $db->doAtomicSection( __METHOD__, function () use ( $db, $final ): array {
				if ( GraphChangeJournal::epoch( $db, true ) !== $this->epoch ) {
					throw new GraphRepairAbort( 'superseded-epoch' );
				}
				$writes = [];
				foreach ( $this->prepared as $source ) {
					$result = GraphStore::applyPrepared( $source );
					if ( !in_array( $result, [ 'staged', 'unchanged-edges', 'excluded-cleared' ], true ) ) {
						throw new GraphRepairAbort( 'unavailable-source' );
					}
					$writes[$result] = ( $writes[$result] ?? 0 ) + 1;
				}
				if ( $final ) {
					foreach ( $this->changes as $entry ) {
						if ( !GraphChangeJournal::acknowledge( $db, $entry ) ) {
							throw new GraphRepairAbort( 'superseded-token' );
						}
					}
				}
				return [
					'status' => $final ? 'reconciled-candidates' : 'staged-chunk',
					'sources' => count( $this->prepared ),
					'acknowledged' => $final ? count( $this->changes ) : 0,
					'writes' => $writes,
					// Observe the exact epoch INSIDE our write transaction.
					// Never adopt a competing worker's epoch after commit.
					'epoch' => GraphChangeJournal::epoch( $db, true ),
					'coverage_certified' => false,
				];
			}, IDatabase::ATOMIC_CANCELABLE );
		} catch ( GraphRepairAbort $e ) {
			return [ 'status' => $e->getMessage(), 'acknowledged' => 0, 'coverage_certified' => false ];
		}
	}

	/**
	 * Large local scope, bounded memory and lock duration. Owns the primary
	 * commit boundaries, so MUST run in a dedicated maintenance process
	 * starting outside any transaction. No arbitrary caller writes/locks
	 * may be mixed into it. Progress receives only committed aggregate counts.
	 *
	 * Keep the original in-memory scope (including sources whose dependency
	 * disappears after repair) and tokens for this invocation. Every chunk
	 * is independently committed. A failure/interruption retains all dirty
	 * entries and earlier candidate repairs; a retry builds a fresh scope.
	 * No persisted resume cursor or external certification is trusted.
	 */
	public static function runCampaign( int $identityLimit = 25, int $chunkSize = 25,
		bool $parseMissing = false, int $maxChunks = 1000, ?callable $progress = null ): array {
		self::validateBounds( $identityLimit, $chunkSize );
		if ( $maxChunks < 1 || $maxChunks > 10000 ) {
			throw new \InvalidArgumentException( 'Invalid campaign chunk budget' );
		}
		$db = GraphStore::database();
		if ( $db->trxLevel() ) {
			throw new \LogicException( 'Repair campaign requires a fresh dedicated primary connection' );
		}
		$commit = static function (): void {
			MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		};
		$plan = self::plan( $db, $identityLimit );
		$commit();
		if ( $plan['status'] !== 'planned' ) {
			return $plan + [ 'acknowledged' => 0, 'coverage_certified' => false ];
		}
		$epoch = $plan['epoch'];
		$total = $plan['sources'];
		$changes = $plan['changes'];
		$counts = [
			'planned_sources' => $total, 'processed_sources' => 0, 'committed_chunks' => 0,
			'identities' => $plan['identities'], 'writes' => [],
			'acknowledged' => 0, 'coverage_certified' => false,
		];
		for ( $offset = 0; $offset < $total && $counts['committed_chunks'] < $maxChunks; $offset += $chunkSize ) {
			// Nonlocking early aborts save unnecessary parsing. The locked
			// epoch CAS and final exact-token deletes remain authoritative.
			$status = GraphChangeJournal::epoch( $db ) !== $epoch ? 'superseded-epoch' :
				( GraphChangeJournal::matchesEntries( $db, $changes ) ? 'current' : 'superseded-token' );
			if ( $status !== 'current' ) {
				$commit();
				return [ 'status' => $status ] + $counts;
			}
			$source = self::prepareSources( array_slice( $plan['ids'], $offset, $chunkSize ), $parseMissing );
			$commit();
			if ( $source['status'] !== 'prepared' ) {
				return $source + $counts;
			}
			$final = $offset + count( $source['prepared'] ) === $total;
			$chunk = new self( $epoch, $changes, $source['prepared'] );
			$result = $chunk->applyChunk( $final );
			$commit();
			if ( !in_array( $result['status'], [ 'staged-chunk', 'reconciled-candidates' ], true ) ) {
				return [ 'status' => $result['status'] ] + $counts;
			}
			$epoch = $result['epoch'];
			$counts['processed_sources'] += $result['sources'];
			$counts['committed_chunks']++;
			$counts['acknowledged'] = $result['acknowledged'];
			foreach ( $result['writes'] as $kind => $number ) {
				$counts['writes'][$kind] = ( $counts['writes'][$kind] ?? 0 ) + $number;
			}
			if ( $progress !== null ) {
				$progress( $counts );
			}
			if ( $final ) {
				return [ 'status' => 'reconciled-candidates' ] + $counts;
			}
		}
		return [ 'status' => 'incomplete-campaign' ] + $counts;
	}
}

/** Internal cancellation of a bounded staging transaction. */
final class GraphRepairAbort extends \RuntimeException {
}
