<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use Wikimedia\Rdbms\IDatabase;

/**
 * Diagnostic only. Compute a conservative reverse-navigation impact from
 * a complete transition proposal and its OLD graph, not from old incoming
 * edges alone. This is not a certificate, a reader fence or a cache stamp.
 * No HTTP caller, journal acknowledgement, SQL write or schema change.
 */
final class ArgumentGraphNavigationImpact {
	private const MAX_SOURCES = 100;
	private const MAX_NODES = 10000;
	private const MAX_ROWS = 50000;
	private const CHUNK = 200;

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
	 * Disposable maintenance experiment with the real dependency planner
	 * and newly reconstructed private projections. Caller owns the read
	 * transaction; no proof can outlive that snapshot. In particular a
	 * future reader would need atomic rechecks of ALL dirty tokens and
	 * epoch, plus independent source/target/dependency coverage evidence.
	 * Returned IDs are diagnostic and must not enter web output.
	 */
	public static function observe( IDatabase $db, string $contract, bool $requireIndexParity = false,
		bool $requireEvidence = false ): array {
		if ( $requireEvidence && !$requireIndexParity ) {
			return self::unavailable( 'scope-evidence-requires-index' );
		}
		if ( !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return self::unavailable( 'invalid-contract' );
		}
		$epoch = Journal::epoch( $db );
		// Do not pretend partially repaired rows still represent the old
		// graph. A graph write advances the epoch and revokes its baseline.
		// An ordinary source mutation retains the baseline but closes reads.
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
		$shared = null;
		$preparedById = [];
		if ( $requireIndexParity ) {
			// Retain the independent row-set audit and full planner as
			// the reference. The actual repair batch owns the one plan
			// and traced private preparation; do not repeat either.
			if ( !ArgumentGraphDependencyIndex::generationMatches( $db ) ||
				ArgumentGraphDependencyIndex::audit( $db )['status'] !== 'matching' ) {
				return self::unavailable( 'index-unavailable' );
			}
			$shared = GraphRepairBatch::prepareExperimentalScoped( $db, self::MAX_SOURCES );
			if ( $shared['status'] !== 'prepared' ) {
				return self::unavailable( $shared['reason'] ?? $shared['status'] );
			}
			if ( $shared['epoch'] !== $epoch ) {
				return self::unavailable( 'superseded-observation' );
			}
			$changes = $shared['changes'];
			$scope = [ 'sources' => $shared['source_reasons'] ];
			$preparedById = array_column( $shared['prepared'], null, 'id' );
			$indexed = ArgumentGraphDependencyIndex::lookupUnverified( $db, $changes );
			if ( $indexed['status'] !== 'candidate' || $indexed['sources'] !== $scope['sources'] ) {
				return self::unavailable( 'index-scope-mismatch' );
			}
			if ( array_keys( $preparedById ) !== array_keys( $scope['sources'] ) ) {
				return self::unavailable( 'incomplete-prepared-batch' );
			}
		} else {
			$changes = Journal::pending( $db, self::MAX_SOURCES + 1 );
			if ( !$changes || count( $changes ) > self::MAX_SOURCES ) {
				return self::unavailable( $changes ? 'journal-budget' : 'no-dirty-scope' );
			}
			$scope = GraphRepairScope::plan( $db, $changes );
			if ( $scope['mode'] !== 'targeted' || !$scope['sources'] ||
				count( $scope['sources'] ) > self::MAX_SOURCES ) {
				return self::unavailable( $scope['mode'] !== 'targeted' ? $scope['reason'] : 'source-budget' );
			}
		}
		$evidence = null;
		if ( $requireEvidence ) {
			require_once __DIR__ . '/ArgumentGraphScopedEvidence.php';
			$evidence = ArgumentGraphScopedEvidence::inspect( $db, $shared['prepared'],
				\MediaWiki\MediaWikiServices::getInstance()->getContentLanguage()->getCode() );
			if ( $evidence['status'] !== 'verified' ) {
				return $evidence;
			}
		}
		$proposed = [];
		foreach ( array_keys( $scope['sources'] ) as $id ) {
			$prepared = $shared === null ? GraphStore::preparePage( $id, true, true, true ) : $preparedById[$id];
			$candidate = $prepared['candidate'];
			$proposed[$id] = [];
			if ( !$candidate instanceof GraphCandidate ) {
				// Unknown, nonpublic or malformed input must never
				// be converted into a successful empty projection.
				if ( !in_array( $prepared['status'], [ 'missing-source', 'redirect-source' ], true ) ) {
					return self::unavailable( 'source-unavailable' );
				}
				continue;
			}
			if ( $prepared['origin'] !== 'private-projection' ||
				$candidate->identity['pageId'] !== $id || !$candidate->sourceStillCurrent() ||
				!$candidate->targetsStillCurrent() ) {
				return self::unavailable( 'changed-projection' );
			}
			foreach ( $candidate->edges as $edge ) {
				if ( $edge['wage_resolution'] === 'argument' && self::validId( $edge['wage_child'] ) ) {
					$proposed[$id][] = $edge['wage_child'];
				} elseif ( $edge['wage_child'] !== null ||
					!in_array( $edge['wage_resolution'], [ 'missing', 'broken-redirect', 'wrong-kind' ], true ) ) {
					return self::unavailable( 'target-unavailable' );
				}
			}
		}
		$result = self::calculate( $proposed, static function ( array $frontier, int $limit ) use ( $db ): ?array {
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
		} );
		if ( $result['status'] !== 'candidate' ) {
			return $result;
		}
		if ( Journal::epoch( $db ) !== $epoch || Journal::pending( $db, self::MAX_SOURCES + 1 ) !== $changes ||
			$until <= time() || $baseline() !== $until ||
			( $requireIndexParity && !ArgumentGraphDependencyIndex::generationMatches( $db ) ) ) {
			return self::unavailable( 'superseded-observation' );
		}
		return $result + [ 'observed_sources' => count( $proposed ), 'observed_tokens' => count( $changes ),
			// Private diagnostic witness only; never export tokens to web,
			// public logs, cache files or an authority certificate.
			'witness' => [
				'epoch' => $epoch, 'contract' => $contract, 'valid_until' => $until,
				'entries' => $changes, 'impact' => $result['ids'],
			] + ( $evidence === null ? [] : [ 'evidence' => 'literal-storage-v1' ] ),
		] + ( $shared === null ? [] : [
			// This is an in-process repair object, never SQL payload.
			'repair_batch' => $shared['batch'], 'prepared_sources' => $shared['sources'],
			'prepared_ids' => array_keys( $preparedById ),
		] ) + ( $evidence === null ? [] : [ 'preverified_sources' => $evidence['sources'],
			'preverified_inputs' => $evidence['inputs'], 'preverified_edges' => $evidence['edges'],
			'preverified_valid_until' => $evidence['valid_until'] ] );
	}
}
