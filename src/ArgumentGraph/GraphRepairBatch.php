<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Experimental bounded candidate reconciliation, not certification.
 * Prepare without writer locks; commit that read transaction before apply.
 * Only tests call apply for now. Large/global/unknown scopes remain pending.
 */
final class GraphRepairBatch {
	private function __construct(
		private readonly int $epoch,
		private readonly array $changes,
		private readonly array $prepared
	) {
	}

	/** The caller owns the primary read transaction; no checkpoint is published. */
	public static function prepare( int $identityLimit = 25, int $sourceLimit = 25,
		bool $parseMissing = false ): array {
		if ( $identityLimit < 1 || $identityLimit > 100 || $sourceLimit < 1 || $sourceLimit > 100 ) {
			throw new \InvalidArgumentException( 'Expected bounded repair batch' );
		}
		$db = GraphStore::database();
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
		if ( count( $plan['sources'] ) > $sourceLimit ) {
			return [ 'status' => 'scope-too-large' ] + $counts;
		}
		$prepared = [];
		foreach ( array_keys( $plan['sources'] ) as $id ) {
			$source = GraphStore::preparePage( $id, $parseMissing );
			if ( !GraphStore::actionable( $source ) ) {
				return [ 'status' => 'unavailable-source', 'reason' => $source['status'] ] + $counts;
			}
			$prepared[] = $source;
		}
		return [ 'status' => 'prepared', 'batch' => new self( $epoch, $changes, $prepared ) ] + $counts;
	}

	/**
	 * Use a fresh primary transaction after preparation. Hold control before
	 * source locks; acknowledge exact tokens last. Any rejected source or
	 * superseded token rolls back ALL changes, not just the last page.
	 * The caller commits the primary transaction after success.
	 */
	public function apply(): array {
		$db = GraphStore::database();
		try {
			return $db->doAtomicSection( __METHOD__, function () use ( $db ): array {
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
				foreach ( $this->changes as $entry ) {
					if ( !GraphChangeJournal::acknowledge( $db, $entry ) ) {
						throw new GraphRepairAbort( 'superseded-token' );
					}
				}
				return [
					'status' => 'reconciled-candidates', 'sources' => count( $this->prepared ),
					'acknowledged' => count( $this->changes ), 'writes' => $writes,
					'coverage_certified' => false,
				];
			}, IDatabase::ATOMIC_CANCELABLE );
		} catch ( GraphRepairAbort $e ) {
			return [ 'status' => $e->getMessage(), 'acknowledged' => 0, 'coverage_certified' => false ];
		}
	}
}

/** Internal cancellation of a bounded staging transaction. */
final class GraphRepairAbort extends \RuntimeException {
}
