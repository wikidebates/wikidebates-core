<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Compute conservative reverse-navigation impact from a complete proposed
 * transition and its old graph. The reviewed producer uses the existing
 * sealed planner, exact owned publication schema and verified writer.
 * The older exhaustive reference remains a CLI-only diagnostic.
 */
final class ArgumentGraphNavigationImpact {
	private const MAX_SOURCES = 100;
	private const MAX_NODES = 10000;
	private const MAX_ROWS = 50000;
	private const CHUNK = 200;
	private const MAX_REFERENCE_AGE = Publication::MAX_AGE;

	// An in-process diagnostic witness, never a serializable capability,
	// persisted certificate, or caller-selected scope.
	private ?array $published = null;

	private function __construct( private readonly IDatabase $connection, private readonly array $witness,
		private readonly GraphRepairBatch $batch, private readonly array $sourceIds,
		private readonly int $evidenceUntil,
		private readonly ?ArgumentGraphDependencyObservationInstallation $installation = null,
		private readonly ?ArgumentGraphDependencySeal $seal = null, private readonly array $planner = [],
		private readonly bool $equivalent = false ) {
	}

	public function __serialize(): array {
		throw new LogicException( 'Diagnostic scope cannot be serialized' );
	}

	public function __unserialize( array $data ): void {
		throw new LogicException( 'Diagnostic scope cannot be deserialized' );
	}

	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	private static function validId( mixed $id ): bool {
		return is_int( $id ) && $id > 0 && $id <= 4294967295;
	}

	/**
	 * For every possibly changed source, include the source and ALL of its
	 * proposed resolved children as seeds. Walk old outgoing edges from
	 * these seeds. Old children are reached from their source, even if the
	 * new graph deletes them. Any path involving a new edge has its last
	 * new child seeded, so its remaining old-edge suffix is covered too.
	 *
	 * This only bounds the graph consequences IF every changed source and
	 * edge was supplied and the old graph is complete. It says nothing about
	 * capture coverage, hidden content, parser correctness or freshness.
	 * The old-edge callback must return all rows or the requested overflow
	 * sentinel, on the same consistent database snapshot.
	 *
	 * @param array $proposed Map of source ID to list of proposed child IDs
	 * @param callable $oldEdges Receives frontier IDs and maximum row count;
	 * returns list of [parent ID, child ID], retaining duplicate occurrences.
	 */
	public static function calculate( array $proposed, callable $oldEdges,
		int $maxNodes = self::MAX_NODES, int $maxRows = self::MAX_ROWS ): array {
		if ( $maxNodes < 1 || $maxNodes > self::MAX_NODES || $maxRows < 1 || $maxRows > self::MAX_ROWS ||
			!$proposed || count( $proposed ) > self::MAX_SOURCES ) {
			return self::unavailable( 'transition-budget' );
		}
		$seen = $queue = [];
		$add = static function ( int $id ) use ( &$seen, &$queue, $maxNodes ): bool {
			if ( isset( $seen[$id] ) ) {
				return true;
			}
			if ( count( $seen ) >= $maxNodes ) {
				return false;
			}
			$seen[$id] = true;
			$queue[] = $id;
			return true;
		};
		$rows = 0;
		foreach ( $proposed as $source => $children ) {
			if ( !self::validId( $source ) || !is_array( $children ) || !array_is_list( $children ) ) {
				return self::unavailable( 'invalid-transition' );
			}
			if ( !$add( $source ) ) {
				return self::unavailable( 'node-budget' );
			}
			foreach ( $children as $child ) {
				if ( !self::validId( $child ) ) {
					return self::unavailable( 'invalid-transition' );
				}
				if ( ++$rows > $maxRows ) {
					return self::unavailable( 'row-budget' );
				}
				if ( !$add( $child ) ) {
					return self::unavailable( 'node-budget' );
				}
			}
		}
		$seedCount = count( $queue );
		for ( $offset = 0; $offset < count( $queue ); $offset += count( $frontier ) ) {
			$frontier = array_slice( $queue, $offset, self::CHUNK );
			$allowed = array_fill_keys( $frontier, true );
			$edges = $oldEdges( $frontier, $maxRows - $rows + 1 );
			if ( !is_array( $edges ) || !array_is_list( $edges ) ) {
				return self::unavailable( 'old-edges-unavailable' );
			}
			foreach ( $edges as $edge ) {
				if ( !is_array( $edge ) || !array_is_list( $edge ) || count( $edge ) !== 2 ||
					!self::validId( $edge[0] ) || !isset( $allowed[$edge[0]] ) ||
					!self::validId( $edge[1] ) ) {
					return self::unavailable( 'invalid-old-edge' );
				}
				if ( ++$rows > $maxRows ) {
					return self::unavailable( 'row-budget' );
				}
				if ( !$add( $edge[1] ) ) {
					return self::unavailable( 'node-budget' );
				}
			}
		}
		sort( $queue, SORT_NUMERIC );
		return [
			'status' => 'candidate', 'authoritative' => false,
			'ids' => $queue, 'seeds' => $seedCount, 'examined_rows' => $rows,
		];
	}

	/**
	 * Independent reference preparation, not the normal repair path.
	 * The caller owns a consistent primary read snapshot. Every dirty
	 * identity must fit, and the old reviewed baseline must still exist.
	 * Audit the index and compare exact source AND reason sets before
	 * tracing each source once. Independently validate the literal
	 * content, target resolutions and storage. No writer or publisher is
	 * returned; private IDs are diagnostic only.
	 *
	 * Same-snapshot rechecks cannot see every later commit. A future
	 * publisher MUST acquire a fresh write boundary and recheck the
	 * exact witness before any consuming statement can use it.
	 * This intentionally expensive reference is not the final fast path.
	 */
	public static function observe( string $contract ): array {
		if ( PHP_SAPI !== 'cli' || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return self::unavailable( 'invalid-observation-context' );
		}
		$witness = $shared = null;
		$db = GraphStore::database();
		return $db->trxLevel() ? self::inspectReference( $db, $contract, $witness, $shared ) :
			$db->doAtomicSection( __METHOD__, static function () use ( $db, $contract, &$witness, &$shared ): array {
				return self::inspectReference( $db, $contract, $witness, $shared );
			}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Explicit CLI fixture reference. The preparation and consuming check
	 * own their primary transaction boundaries. Never pass a request
	 * connection or mix arbitrary caller writes into these methods.
	 * The ordinary observe() API continues to return aggregates only.
	 */
	public static function prepareFreshnessReference( string $contract ): array {
		return self::prepareFreshness( $contract );
	}

	/** Actual maintenance entry point, never a request-selected publisher. */
	public static function prepareReviewed( ArgumentGraphDependencyObservationInstallation $installation,
		?int $singleChunk = null ): array {
		$contract = $installation->reviewedContract();
		if ( PHP_SAPI !== 'cli' || !Publication::enabledForContract( $contract ) ||
			!$installation->scopedPublicationReady() ) {
			return self::unavailable( 'reviewed-publication-unavailable' );
		}
		$seal = $installation->plannerSeal();
		$seal->resetPlan();
		return self::prepareFreshness( $contract, $installation, $seal, $singleChunk );
	}

	/**
	 * Bounded, read-only preparation on the navigation reader's separate
	 * primary connection. No publication, graph write or renderer transaction.
	 * The exact witness is consumed only through the request-local fence.
	 */
	public static function prepareEditorialRead( DBConnRef $db, string $contract ): ?array {
		$services = \MediaWiki\MediaWikiServices::getInstance();
		if ( !GraphReadReview::enabled() || !Publication::enabledForContract( $contract ) ||
			$db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			return null;
		}
		require_once __DIR__ . '/ArgumentGraphDependencySeal.php';
		$review = $services->getMainConfig()->get( GraphReadReview::CONFIG );
		$seal = new ArgumentGraphDependencySeal( $db, $review['campaign_id'], $contract, true );
		$witness = $shared = null;
		$started = time();
		$result = $db->doAtomicSection( __METHOD__, static function () use (
			$db, $contract, &$witness, &$shared, $seal
		): array {
			return self::inspectReference( $db, $contract, $witness, $shared, $seal, 10, true );
		}, IDatabase::ATOMIC_CANCELABLE );
		if ( $result['status'] !== 'candidate' || !isset( $witness['directional']['local'] ) ||
			$db->trxLevel() ) {
			return null;
		}
		$witness['valid_until'] = min( $witness['valid_until'], $started + self::MAX_REFERENCE_AGE );
		return $witness['valid_until'] > time() && Publication::payload( $witness ) !== null ? $witness : null;
	}

	private static function prepareFreshness( string $contract,
		?ArgumentGraphDependencyObservationInstallation $installation = null,
		?ArgumentGraphDependencySeal $seal = null, ?int $singleChunk = null ): array {
		if ( $singleChunk !== null && ( $singleChunk < 1 || $singleChunk > 10 ) ) {
			throw new InvalidArgumentException( 'Expected bounded single verified repair chunk' );
		}
		if ( PHP_SAPI !== 'cli' || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return self::unavailable( 'invalid-observation-context' );
		}
		$db = GraphStore::database();
		if ( $db->trxLevel() || !in_array( $db->getType(), [ 'mysql', 'sqlite' ], true ) ) {
			return self::unavailable( 'fresh-preparation-required' );
		}
		$started = time();
		$witness = $shared = null;
		$result = $db->doAtomicSection( __METHOD__, static function () use ( $db, $contract, &$witness, &$shared, $seal, $singleChunk ): array {
			return self::inspectReference( $db, $contract, $witness, $shared, $seal, $singleChunk );
		}, IDatabase::ATOMIC_CANCELABLE );
		\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		if ( $result['status'] !== 'candidate' ) {
			return $result;
		}
		// The short publication deadline limits the concurrent repair witness;
		// it is not the lifetime of the independently verified graph.
		$evidenceUntil = $witness['valid_until'];
		$witness['valid_until'] = min( $evidenceUntil, $started + self::MAX_REFERENCE_AGE );
		if ( $witness['valid_until'] <= time() ) {
			return self::unavailable( 'expired-preparation' );
		}
		foreach ( $witness['entries'] as $entry ) {
			if ( !in_array( $entry['page'], $witness['impact'], true ) ) {
				return self::unavailable( 'uncovered-dirty-identity' );
			}
		}
		if ( Publication::payload( $witness ) === null ) {
			return self::unavailable( 'invalid-scope-payload' );
		}
		$planner = array_intersect_key( $shared, array_flip( [ 'planner_mode', 'planner_elapsed_us', 'planner_matched_rows' ] ) );
		return [ 'status' => 'prepared', 'authoritative' => false,
			'impact_count' => count( $witness['impact'] ),
			'local_adjacency' => isset( $witness['directional']['local'] ),
			'reused_sources' => count( array_filter( $shared['prepared'], static fn ( array $source ): bool =>
				( $source['origin'] ?? null ) === 'reviewed-reuse' ) ),
			'reference' => new self( $db, $witness, $shared['batch'], array_keys( $shared['source_reasons'] ),
				$evidenceUntil, $installation, $seal, $planner, ( $shared['equivalent'] ?? false ) === true ) ];
	}

	/**
	 * A one-statement diagnostic on a fresh primary observation. Bind the
	 * exact old seal, entire dirty identity/token set and current index
	 * generation to the observed subject row. No graph navigation data
	 * is returned. A subsequent statement MUST repeat its own guard.
	 * The CLI test caller still needs the real installation, capture,
	 * runtime, snapshot and permission contracts for any future reader.
	 */
	public function checkSubject( int $id ): array {
		$db = $this->connection;
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() || !self::validId( $id ) ) {
			return self::unavailable( 'fresh-subject-observation-required' );
		}
		$now = time();
		$w = $this->witness;
		// A local publication intentionally cannot certify an arbitrary subject
		// without reading its complete reverse closure.
		if ( isset( $w['directional']['local'] ) ) {
			return self::unavailable( 'local-adjacency-requires-reverse-witness' );
		}
		if ( $w['valid_until'] <= $now || in_array( $id, $w['impact'], true ) ) {
			return self::unavailable( 'expired-or-impacted-subject' );
		}
		$guard = Publication::predicate( $db, $id, $w['contract'], $w, $now, false );
		$row = $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
			->where( [ 'wagp_page' => $id, 'wagp_status' => 'candidate',
				'wagp_valid_until>' . $db->addQuotes( $now ), $guard ] )->caller( __METHOD__ )->fetchField();
		\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		if ( $row === false || $w['valid_until'] <= time() ) {
			return self::unavailable( 'superseded-or-unavailable-subject' );
		}
		return [ 'status' => 'matched', 'authoritative' => false ];
	}

	/**
	 * Publish only this independently prepared reference. The table exists
	 * only in disposable fixtures. Fresh epoch lock, exact token/seal/index
	 * checks, and one atomic singleton replacement. No graph/journal write.
	 * Dirty enqueues do not lock the control row; a later commit invalidates
	 * the consuming SELECT even if it races this publication.
	 */
	public function publishFixture(): array {
		return $this->installation === null ? $this->publish() : self::unavailable( 'fixture-only' );
	}

	public function publishReviewed(): array {
		if ( $this->installation === null || !Publication::enabledForContract( $this->witness['contract'] ) ||
			!$this->installation->scopedPublicationReady() ) {
			return self::unavailable( 'reviewed-publication-unavailable' );
		}
		return $this->publish();
	}

	private function publish(): array {
		$db = $this->connection;
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ) {
			return self::unavailable( 'fresh-publication-required' );
		}
		$installed = $db->tableExists( Publication::TABLE, __METHOD__ );
		\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		if ( !$installed ) {
			return self::unavailable( 'publication-table-unavailable' );
		}
		$w = $this->witness;
		$published = null;
		$seal = $this->seal;
		$result = $db->doAtomicSection( __METHOD__, static function () use ( $db, $w, &$published, $seal ): array {
			$epoch = Journal::epoch( $db, true );
			$now = time();
			$payload = Publication::payload( $w );
			if ( $epoch !== $w['epoch'] || $payload === null || $w['valid_until'] <= $now ) {
				return self::unavailable( 'superseded-preparation' );
			}
			if ( $seal !== null && ( !$seal->lockPlanned( $db, $epoch ) ||
				$seal->plannedScopeWitness( $epoch ) !== $w['index_seal'] ) ) {
				return self::unavailable( 'superseded-index-seal' );
			}
			$guard = Publication::predicate( $db, null, $w['contract'], $w, $now, false );
			$matched = $db->newSelectQueryBuilder()->select( 'wagc_generation' )->from( Journal::TABLE )
				->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $guard ] )
				->caller( __METHOD__ )->fetchField();
			if ( $matched === false || (int)$matched !== $epoch || $w['valid_until'] <= time() ) {
				return self::unavailable( 'superseded-preparation' );
			}
			$fields = self::publicationFields( $db, $w );
			$db->upsert( Publication::TABLE, [ 'wsp_id' => 1 ] + $fields, [ [ 'wsp_id' ] ], $fields, __METHOD__ );
			$published = self::publishedWitness( $w, $fields );
			return [ 'status' => 'published', 'authoritative' => false, 'impact_count' => count( $w['impact'] ) ];
		}, IDatabase::ATOMIC_CANCELABLE );
		\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$this->published = $published;
		return $result;
	}

	private static function publicationFields( IDatabase $db, array $witness ): array {
		$payload = Publication::payload( $witness );
		if ( $payload === null ) {
			throw new RuntimeException( 'invalid-scope-payload' );
		}
		return [ 'wsp_nonce' => bin2hex( random_bytes( 16 ) ), 'wsp_digest' => hash( 'sha256', $payload ),
			'wsp_until' => $witness['valid_until'], 'wsp_payload' => $db->encodeBlob( $payload ) ];
	}

	private static function publishedWitness( array $witness, array $fields ): array {
		return $witness + [ 'publication' => [ 'nonce' => $fields['wsp_nonce'],
			'digest' => $fields['wsp_digest'], 'until' => $fields['wsp_until'] ] ];
	}

	/**
	 * Consume only this object's own committed publication and its exact
	 * prepared batch. Reuse the independently traced candidates, never a
	 * new planner or caller-supplied source set. Keep the whole original
	 * impact throughout intermediate chunks. The final chunk retires the
	 * singleton. Only a single, independently verified, topology-identical
	 * reviewed batch can carry the old deadline forward; every other
	 * transition still requires ordinary global assessment.
	 * A refusal cannot acknowledge the unfinished batch.
	 */
	public function runPublishedFixture( int $chunkSize, ?callable $progress = null ): array {
		return $this->installation === null ? $this->runPublished( $chunkSize, null, $progress ) :
			self::unavailable( 'fixture-only' );
	}

	public function runPublishedReviewed( int $chunkSize, callable $writer, ?callable $progress = null ): array {
		if ( $this->installation === null || $this->seal === null ) {
			return self::unavailable( 'reviewed-publication-required' );
		}
		return $this->runPublished( $chunkSize, $writer, $progress );
	}

	private function runPublished( int $chunkSize, ?callable $reviewedWriter, ?callable $progress ): array {
		$db = $this->connection;
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() || $this->published === null ) {
			return self::unavailable( 'fresh-published-campaign-required' );
		}
		$current = $this->published;
		$this->published = null;
		$remaining = $this->sourceIds;
		$next = null;
		$nextRemaining = [];
		$carried = false;
		$seal = $this->seal;
		$guard = static function ( IDatabase $connection, int $before, array $ids, bool $final ) use (
			&$current, &$remaining, $seal
		): bool {
			if ( $current === null || $current['epoch'] !== $before ||
				array_slice( $remaining, 0, count( $ids ) ) !== $ids ||
				$final !== ( count( $ids ) === count( $remaining ) ) ||
				( isset( $current['directional']['local'] ) && !$final ) ) {
				return false;
			}
			if ( $seal !== null && ( !Publication::enabledForContract( $current['contract'] ) ||
				!$seal->lockPlanned( $connection, $before ) ||
				$seal->plannedScopeWitness( $before ) !== $current['index_seal'] ) ) {
				return false;
			}
			$predicate = Publication::predicate( $connection, null, $current['contract'], $current, time(), true );
			$row = $connection->newSelectQueryBuilder()->select( 'wagc_generation' )->from( Journal::TABLE )
				->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $predicate ] )
				->caller( __METHOD__ )->fetchField();
			return $row !== false && (int)$row === $before && $current['valid_until'] > time();
		};
		$synchronize = function ( IDatabase $connection, int $before, int $after, array $ids ) use (
			&$current, &$remaining, &$next, &$nextRemaining, &$carried, $reviewedWriter, $seal
		): void {
			if ( $reviewedWriter === null ) {
				ArgumentGraphDependencyIndex::synchronize( $connection, $before, $after, $ids );
			} else {
				// The ordinary maintenance synchronizer verifies exact
				// rows and carries the audited seal in this transaction.
				$reviewedWriter( $connection, $before, $after, $ids );
			}
			$nextSeal = $seal?->plannedScopeWitness( $after );
			$nextRemaining = array_slice( $remaining, count( $ids ) );
			$previous = [
				'wsp_id' => 1, 'wsp_nonce' => $current['publication']['nonce'],
				'wsp_digest' => $current['publication']['digest'], 'wsp_until' => $current['valid_until'],
				'wsp_payload' => $connection->encodeBlob( Publication::payload( $current ) ),
			];
			$next = null;
			if ( !$nextRemaining || $this->witness['valid_until'] <= time() ||
				( $seal !== null && $nextSeal === null ) ||
				Journal::pending( $connection, self::MAX_SOURCES + 1 ) !== $this->witness['entries'] ) {
				$connection->delete( Publication::TABLE, $previous, __METHOD__ );
			} else {
				$witness = $this->witness;
				$witness['epoch'] = $after;
				unset( $witness['directional'] );
				if ( $seal !== null ) {
					$witness['index_seal'] = $nextSeal;
				}
				$witness['continuation'] = [ 'origin_epoch' => $this->witness['epoch'], 'remaining' => $nextRemaining ];
				$fields = self::publicationFields( $connection, $witness );
				$connection->update( Publication::TABLE, $fields, $previous, __METHOD__ );
				$next = self::publishedWitness( $witness, $fields );
			}
			if ( $connection->affectedRows() !== 1 ) {
				throw new RuntimeException( 'scope-publication-write-conflict' );
			}
			// The exact old baseline and complete indexed dirty set were
			// locked by the guard. All new public projections have now been
			// verified and the exact tokens acknowledged by the real writer.
			// Admit only one fully equivalent chunk, never a partial repair,
			// new baseline, extended lease or concurrent unprocessed edit.
			$now = time();
			if ( $reviewedWriter !== null && $this->equivalent && !$nextRemaining &&
				$before === $this->witness['epoch'] && $ids === $this->sourceIds &&
				$nextSeal !== null && $this->witness['valid_until'] > $now &&
				Journal::lockCleanEpoch( $connection, $after ) === 'locked' ) {
				$until = $this->evidenceUntil;
				$now = time();
				if ( $until > $now ) {
					$carried = Journal::checkpoint( $connection, $after, $this->witness['contract'], $until, $now );
				}
			}
		};
		$committed = static function ( array $report ) use (
			&$current, &$remaining, &$next, &$nextRemaining, $progress
		): void {
			$current = $next;
			$remaining = $nextRemaining;
			if ( $progress !== null ) {
				$progress( $report );
			}
		};
		$result = $this->batch->runPreparedReferenceCampaign( $chunkSize, $guard, $synchronize, $committed );
		if ( $reviewedWriter !== null && $current !== null ) {
			// A refused or interrupted-by-budget campaign never leaves
			// its own publication active until the next periodic pass.
			// The exact nonce/bytes protect a newer publisher. A process
			// killed before cleanup still has a bounded expiry and guards.
			$db->delete( Publication::TABLE, [
				'wsp_id' => 1, 'wsp_nonce' => $current['publication']['nonce'],
				'wsp_digest' => $current['publication']['digest'],
				'wsp_until' => $current['valid_until'],
				'wsp_payload' => $db->encodeBlob( Publication::payload( $current ) ),
			], __METHOD__ );
			\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		}
		return $result + $this->planner + [ 'equivalent_checkpoint' => $carried ];
	}

	/**
	 * Narrow direct-edge equivalence against the sealed old graph, in the
	 * SAME consistent preparation snapshot. Revision/touched/expiry are
	 * allowed to advance; kind, title, dependencies, ordered direct edge
	 * identities and roles may not change. Terminal revision and compatible model observation changes do not
	 * alter canonical literal relations; retain exact redirect hop identity.
	 * Unknown candidates and larger batches fall back.
	 * No hash-only equality and no literal-text shortcut.
	 */
	public static function equivalentTopology( IDatabase $db, array $prepared ): bool {
		if ( !$prepared || count( $prepared ) > ( PHP_SAPI === 'cli' ? 100 : 10 ) ) {
			return false;
		}
		$candidates = [];
		foreach ( $prepared as $source ) {
			$candidate = $source['candidate'] ?? null;
			if ( !$candidate instanceof GraphCandidate ) {
				return false;
			}
			$candidates[$source['id']] = $candidate;
		}
		foreach ( $candidates as $id => $candidate ) {
			$expected = GraphStore::snapshotRows( $candidate );
			$row = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
				->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
			if ( !$row ) {
				return false;
			}
			$old = [];
			foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
				->where( [ 'wage_parent' => $id ] )->orderBy( [ 'wage_type', 'wage_position' ] )
				->limit( count( $expected['edges'] ) + 1 )->caller( __METHOD__ )->fetchResultSet() as $edge ) {
				$old[] = GraphStore::edgeFromRow( $edge );
			}
			if ( !GraphStore::equivalentLiteral( $row, $old, $candidate ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Directional proof for a complete small positive batch. The old
	 * reverse graph of an identity-stable source remains usable unless
	 * a changed typed edge can reach it (including through a cycle).
	 * The exact new public identity is carried separately from old edges.
	 * Other transitions retain the conservative original impact.
	 */
	private static function directionalImpact( IDatabase $db, array $prepared, array $changes,
		callable $oldEdges, array $redirects, bool &$renameEquivalent, bool $local = false ): ?array {
		if ( !$prepared || count( $prepared ) > 10 ) {
			return null;
		}
		$current = $seeds = $aliases = $moves = [];
		$orderedEquivalent = true;
		// Fresh redirect pages have no old outgoing graph state. Existing
		// redirects/exclusions are not silently treated as a native move.
		foreach ( $redirects as $id => $alias ) {
			if ( $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
				->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchField() !== false ||
				$db->newSelectQueryBuilder()->select( 'wage_parent' )->from( GraphStore::EDGES )
				->where( [ 'wage_parent' => $id ] )->limit( 1 )->caller( __METHOD__ )->fetchField() !== false ) {
				return null;
			}
			$aliases[$id] = $alias;
		}
		$relations = static function ( array $edges ): ?array {
			$set = [];
			foreach ( $edges as $edge ) {
				if ( $edge['wage_resolution'] !== 'argument' ||
					!self::validId( $edge['wage_child'] ) ) {
					return null;
				}
				$set[$edge['wage_type'] . ':' . $edge['wage_child']] = $edge['wage_child'];
			}
			return $set;
		};
		foreach ( $prepared as $source ) {
			$id = $source['id'];
			$candidate = $source['candidate'];
			if ( !$candidate instanceof GraphCandidate ) {
				if ( $source['status'] === 'redirect-source' && isset( $aliases[$id] ) ) {
					continue;
				}
				return null;
			}
			$state = GraphStore::snapshotRows( $candidate )['state'];
			$row = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
				->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
			if ( !$row || $row->wagp_status !== 'candidate' || (int)$row->wagp_valid_until <= time() ) {
				return null;
			}
			foreach ( [ 'wagp_kind', 'wagp_language', 'wagp_format', 'wagp_status' ] as $field ) {
				if ( (string)$row->$field !== (string)$state[$field] ) {
					return null;
				}
			}
			if ( $row->wagp_title !== $state['wagp_title'] ) {
				$matching = array_filter( $aliases, static fn ( array $alias ): bool =>
					$alias['title'] === $row->wagp_title && $alias['target'] === $state['wagp_title'] );
				if ( count( $matching ) !== 1 || $moves ) {
					return null;
				}
				$moves[array_key_first( $matching )] = $id;
			}
			$old = [];
			foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
				->where( [ 'wage_parent' => $id ] )->orderBy( [ 'wage_type', 'wage_position' ] )
				->limit( self::MAX_ROWS + 1 )->caller( __METHOD__ )->fetchResultSet() as $edge ) {
				$old[] = GraphStore::edgeFromRow( $edge );
			}
			if ( count( $old ) > self::MAX_ROWS || GraphStore::edgeHash( $old ) !== $row->wagp_edges_hash ) {
				return null;
			}
			$ordered = static fn ( array $edges ): array => array_map( static fn ( array $edge ): array =>
				[ $edge['wage_type'], $edge['wage_position'], $edge['wage_child'] ], $edges );
			$orderedEquivalent = $orderedEquivalent && $row->wagp_dependencies === $state['wagp_dependencies'] &&
				$ordered( $old ) === $ordered( $candidate->edges );
			$before = $relations( $old );
			$after = $relations( $candidate->edges );
			if ( $before === null || $after === null ) {
				return null;
			}
			foreach ( array_diff_key( $before, $after ) + array_diff_key( $after, $before ) as $child ) {
				$seeds[$child] = [];
			}
			$current[$id] = [ 'id' => $id, 'revision' => $candidate->identity['revisionId'],
				'touched' => $candidate->identity['touched'], 'title' => $state['wagp_title'] ];
		}
		// Every excluded source must be precisely the fresh alias of a moved positive source.
		if ( array_diff_key( $aliases, $moves ) ) {
			return null;
		}
		foreach ( $changes as $entry ) {
			if ( !isset( $current[$entry['page']] ) && !isset( $moves[$entry['page']] ) ) {
				return null;
			}
		}
		// In the union of old and proposed graphs, every affected path
		// starts at a changed child. Its suffix after the last newly added
		// edge consists entirely of old edges. Seed both additions and
		// removals; the existing bounded old-closure handles cycles.
		// Every first differing reverse edge starts at a node in the old
		// complete reverse witness. Checking ALL reached nodes on read is
		// equivalent to materializing the descendant closure on write.
		// Only a single atomic reviewed chunk can use this compact scope;
		// legacy/continuation publications keep the conservative closure.
		$direct = array_keys( $seeds );
		sort( $direct, SORT_NUMERIC );
		$affected = $local ? [ 'status' => 'candidate', 'ids' => $direct ] :
			( $seeds ? self::calculate( $seeds, $oldEdges ) : [ 'status' => 'candidate', 'ids' => [] ] );
		if ( $affected['status'] !== 'candidate' ) {
			return null;
		}
		$renameEquivalent = $moves !== [] && $orderedEquivalent && !$affected['ids'];
		ksort( $current, SORT_NUMERIC );
		return [ 'affected' => $affected['ids'], 'current' => array_values( $current ),
			'aliases' => array_keys( $moves ) ] + ( $local ? [ 'local' => true ] : [] );
	}

	private static function inspectReference( IDatabase $db, string $contract, ?array &$witness, ?array &$shared,
		?ArgumentGraphDependencySeal $seal = null, ?int $singleChunk = null, bool $readOnlyScope = false ): array {
		$witness = $shared = null;
		require_once __DIR__ . '/ArgumentGraphDependencyIndex.php';
		require_once __DIR__ . '/ArgumentGraphScopedEvidence.php';
		if ( !GraphStore::available( $db ) ) {
			return self::unavailable( 'graph-unavailable' );
		}
		foreach ( [ Journal::TABLE, ArgumentGraphDependencyIndex::TABLE,
			ArgumentGraphDependencyIndex::GENERATION, ArgumentGraphDependencyIndex::BUILD ] as $table ) {
			if ( !$db->tableExists( $table, __METHOD__ ) ) {
				return self::unavailable( 'index-unavailable' );
			}
		}
		$epoch = Journal::epoch( $db );
		$baseline = static function () use ( $db, $epoch, $contract ): ?int {
			$row = $db->newSelectQueryBuilder()->select( 'wagc_valid_until' )
				->from( Journal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
					'wagc_generation' => $epoch, 'wagc_checkpoint' => $epoch,
					'wagc_contract' => $contract, 'wagc_valid_until>' . $db->addQuotes( time() ),
				] )->caller( __METHOD__ )->fetchField();
			return $row === false ? null : (int)$row;
		};
		$until = $baseline();
		if ( $until === null ) {
			return self::unavailable( 'no-current-baseline' );
		}
		$limit = $readOnlyScope ? 10 : self::MAX_SOURCES;
		$changes = Journal::pending( $db, $limit + 1 );
		if ( !$changes || count( $changes ) > $limit ) {
			return self::unavailable( $changes ? 'journal-budget' : 'no-dirty-scope' );
		}
		foreach ( $changes as $entry ) {
			if ( $entry['namespace'] < 0 ) {
				return self::unavailable( 'global-change' );
			}
			if ( $entry['namespace'] !== NS_MAIN ) {
				return self::unavailable( 'nonlocal-change' );
			}
		}
		if ( !ArgumentGraphDependencyIndex::generationMatches( $db ) ||
			( $seal === null && ArgumentGraphDependencyIndex::audit( $db )['status'] !== 'matching' ) ) {
			return self::unavailable( 'index-unavailable' );
		}
		$shared = GraphRepairBatch::prepareCompleteReference( $limit,
			$seal === null ? null : $seal->plan( ... ),
			$seal !== null && $singleChunk !== null && GraphReadReview::enabled(),
			$readOnlyScope ? $db : null );
		if ( $shared['status'] !== 'prepared' ) {
			return self::unavailable( $shared['reason'] ?? $shared['status'] );
		}
		if ( $shared['epoch'] !== $epoch || $shared['changes'] !== $changes ) {
			return self::unavailable( 'superseded-observation' );
		}
		if ( $seal === null ) {
			$indexed = ArgumentGraphDependencyIndex::lookupUnverified( $db, $changes );
			if ( $indexed['status'] !== 'candidate' || $indexed['sources'] !== $shared['source_reasons'] ) {
				return self::unavailable( 'index-scope-mismatch' );
			}
		} elseif ( ( $shared['planner_mode'] ?? null ) !== 'indexed' || $seal->plannedScopeWitness( $epoch ) === null ) {
			return self::unavailable( 'sealed-scope-unavailable' );
		}
		$prepared = [];
		$proposed = [];
		foreach ( $shared['prepared'] as $source ) {
			$id = $source['id'];
			$candidate = $source['candidate'];
			// Only these two bounded exclusions can be independently
			// witnessed below. Their old descendants still belong to the
			// impact, even though their proposed outgoing list is empty.
			if ( $candidate === null && in_array( $source['status'],
				[ 'missing-source', 'redirect-source' ], true ) ) {
				$prepared[] = $source;
				$proposed[$id] = [];
				continue;
			}
			if ( !$candidate instanceof GraphCandidate ) {
				return self::unavailable( 'unsupported-source' );
			}
			if ( !GraphCandidate::preparedProjection( $source ) ||
				$candidate->identity['pageId'] !== $id || !$candidate->sourceStillCurrent() ||
				!$candidate->targetsStillCurrent() ) {
				return self::unavailable( 'changed-projection' );
			}
			$prepared[] = $source;
			$proposed[$id] = [];
			foreach ( $candidate->edges as $edge ) {
				if ( $edge['wage_resolution'] === 'argument' && self::validId( $edge['wage_child'] ) ) {
					$proposed[$id][] = $edge['wage_child'];
				} elseif ( $edge['wage_child'] !== null ||
					!in_array( $edge['wage_resolution'], [ 'missing', 'broken-redirect', 'wrong-kind' ], true ) ) {
					return self::unavailable( 'target-unavailable' );
				}
			}
		}
		$evidence = ArgumentGraphScopedEvidence::inspect( $db, $prepared,
			\MediaWiki\MediaWikiServices::getInstance()->getContentLanguage()->getCode(), $readOnlyScope );
		if ( $evidence['status'] !== 'verified' ) {
			return $evidence;
		}
		$shared['equivalent'] = $seal !== null && self::equivalentTopology( $db, $prepared );
		$oldEdges = static function ( array $frontier, int $limit ) use ( $db ): ?array {
			$edges = [];
			foreach ( $db->newSelectQueryBuilder()->select( [ 'wage_parent', 'wage_child', 'wage_resolution' ] )
				->from( GraphStore::EDGES )->where( [ 'wage_parent' => $frontier, 'wage_child IS NOT NULL' ] )
				->limit( $limit )->caller( __METHOD__ )->fetchResultSet() as $row ) {
				if ( $row->wage_resolution !== 'argument' ) {
					return null;
				}
				$edges[] = [ (int)$row->wage_parent, (int)$row->wage_child ];
			}
			return $edges;
		};
		$renameEquivalent = false;
		$local = $seal !== null && $singleChunk !== null && count( $prepared ) <= $singleChunk &&
			GraphReadReview::enabled();
		$directional = $seal === null ? null : self::directionalImpact( $db, $prepared, $changes, $oldEdges,
			$evidence['redirects'], $renameEquivalent, $local );
		if ( $readOnlyScope && !isset( $directional['local'] ) ) {
			return self::unavailable( 'nonlocal-editorial-scope' );
		}
		if ( isset( $directional['local'] ) ) {
			// In the local format impact only indexes the exact identities
			// and direct changed children. It must not be used as a closure
			// or converted into a conservative continuation.
			$ids = array_values( array_unique( array_merge( array_keys( $proposed ), $directional['affected'] ) ) );
			sort( $ids, SORT_NUMERIC );
			$result = count( $ids ) <= self::MAX_NODES ?
				[ 'status' => 'candidate', 'authoritative' => false, 'ids' => $ids,
					'seeds' => count( $ids ), 'examined_rows' => 0 ] : self::unavailable( 'node-budget' );
		} else {
			$result = self::calculate( $proposed, $oldEdges );
		}
		$shared['equivalent'] = $shared['equivalent'] || $renameEquivalent;
		if ( $result['status'] !== 'candidate' ) {
			return $result;
		}
		if ( Journal::epoch( $db ) !== $epoch || Journal::pending( $db, $limit + 1 ) !== $changes ||
			min( $until, $evidence['valid_until'] ) <= time() || $baseline() !== $until ||
			!ArgumentGraphDependencyIndex::generationMatches( $db ) ) {
			return self::unavailable( 'superseded-observation' );
		}
		$witness = [
			'epoch' => $epoch, 'contract' => $contract, 'baseline_until' => $until,
			'valid_until' => min( $until, $evidence['valid_until'] ),
			'entries' => $changes, 'impact' => $result['ids'],
		];
		if ( $seal !== null ) {
			$witness['index_seal'] = $seal->plannedScopeWitness( $epoch );
			if ( $directional !== null ) {
				$witness['directional'] = $directional;
			}
		}
		return $result + [
			'observed_sources' => count( $prepared ), 'observed_tokens' => count( $changes ),
			'preverified_sources' => $evidence['sources'], 'preverified_inputs' => $evidence['inputs'],
			'preverified_edges' => $evidence['edges'],
		];
	}
}
