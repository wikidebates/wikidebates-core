<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use Wikimedia\Rdbms\IDatabase;

/**
 * Disposable reverse-dependency index experiment. No production table is
 * installed by this class. Neither a populated index nor a successful
 * audit authorizes any reader; an independent atomic publication contract
 * is still needed. The caller owns a consistent read snapshot.
 */
final class ArgumentGraphDependencyIndex {
	public const TABLE = 'wd_lab_graph_dependency_index';
	public const GENERATION = 'wd_lab_graph_dependency_generation';
	private const MAX_BATCH_ROWS = 5000;
	private const MAX_STATES = 100000;
	private const MAX_EDGES = 250000;
	private const MAX_ROWS = 150000;
	private const MAX_MATCHES = 20000;

	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	private static function validId( mixed $id, bool $allowMissing = false ): bool {
		return is_int( $id ) && $id >= ( $allowMissing ? 0 : 1 ) && $id <= 4294967295;
	}

	private static function validName( mixed $namespace, mixed $title ): bool {
		return is_int( $namespace ) && $namespace >= 0 && is_string( $title ) &&
			$title !== '' && strlen( $title ) <= 255 && !str_contains( $title, "\0" ) &&
			preg_match( '//u', $title ) === 1;
	}

	private static function key( array $row ): string {
		return json_encode( [
			$row['source'], $row['namespace'], $row['title'], $row['page'], $row['reason'],
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Independent normalization of all stored dependency observations.
	 * Zero page means a missing name; empty title is reserved for an
	 * ID-only observation. Preserve namespace and role in the row key.
	 * A malformed input aborts the whole proposed index, not just its row.
	 */
	public static function expected( IDatabase $db, ?array $sources = null, bool $lock = false ): array {
		if ( $sources !== null ) {
			if ( !$sources || !array_is_list( $sources ) || count( $sources ) > 100 ) {
				return self::unavailable( 'source-budget' );
			}
			foreach ( $sources as $id ) {
				if ( !self::validId( $id ) ) {
					return self::unavailable( 'invalid-source' );
				}
			}
			if ( count( array_unique( $sources ) ) !== count( $sources ) ) {
				return self::unavailable( 'duplicate-source' );
			}
		}
		if ( $lock && !$db->trxLevel() ) {
			throw new LogicException( 'A current locked observation needs an owning transaction' );
		}
		$limit = $sources === null ? self::MAX_ROWS : self::MAX_BATCH_ROWS;
		$rows = [];
		$add = static function ( int $source, int $namespace, string $title, int $page,
			string $reason ) use ( &$rows, $limit ): void {
			if ( !self::validId( $source ) || !self::validId( $page, true ) ||
				( $title === '' ? ( $page === 0 || $namespace !== NS_MAIN ) :
					!self::validName( $namespace, $title ) ) ) {
				throw new UnexpectedValueException( 'invalid-observation' );
			}
			$row = compact( 'source', 'namespace', 'title', 'page', 'reason' );
			$rows[self::key( $row )] = $row;
			if ( count( $rows ) > $limit ) {
				throw new UnexpectedValueException( 'index-budget' );
			}
		};
		$states = $edges = 0;
		try {
			$stateQuery = $db->newSelectQueryBuilder()->select( [ 'wagp_page', 'wagp_title', 'wagp_dependencies' ] )
				->from( GraphStore::PAGES )->limit( self::MAX_STATES + 1 )->caller( __METHOD__ );
			if ( $sources !== null ) {
				$stateQuery->where( [ 'wagp_page' => $sources ] );
			}
			if ( $lock ) {
				$stateQuery->forUpdate();
			}
			foreach ( $stateQuery->fetchResultSet() as $row ) {
				if ( ++$states > self::MAX_STATES ) {
					return self::unavailable( 'state-budget' );
				}
				$id = (int)$row->wagp_page;
				if ( !self::validName( NS_MAIN, $row->wagp_title ) ) {
					return self::unavailable( 'invalid-source-title' );
				}
				$add( $id, NS_MAIN, $row->wagp_title, $id, 'stored-source' );
				try {
					$deps = json_decode( $row->wagp_dependencies, true, 512, JSON_THROW_ON_ERROR );
				} catch ( JsonException ) {
					return self::unavailable( 'invalid-dependencies' );
				}
				if ( !is_array( $deps ) || !array_is_list( $deps ) ) {
					return self::unavailable( 'invalid-dependencies' );
				}
				foreach ( $deps as $dep ) {
					if ( !is_array( $dep ) || !self::validName( $dep['namespace'] ?? null, $dep['title'] ?? null ) ||
						!self::validId( $dep['page'] ?? null, true ) || !is_int( $dep['revision'] ?? null ) ||
						!is_string( $dep['fingerprint'] ?? null ) ||
						( $dep['page'] === 0 ? ( $dep['revision'] !== 0 || $dep['fingerprint'] !== 'missing' ) :
							( $dep['revision'] < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $dep['fingerprint'] ) ) ) ) {
						return self::unavailable( 'invalid-dependencies' );
					}
					$add( $id, $dep['namespace'], $dep['title'], $dep['page'], 'transclusion' );
				}
			}
			$edgeLimit = $sources === null ? self::MAX_EDGES : self::MAX_BATCH_ROWS;
			$edgeQuery = $db->newSelectQueryBuilder()->select( [
				'wage_parent', 'wage_target_title', 'wage_target_page', 'wage_target_revision',
				'wage_child', 'wage_resolution', 'wage_trace',
			] )->from( GraphStore::EDGES )->limit( $edgeLimit + 1 )->caller( __METHOD__ );
			if ( $sources !== null ) {
				$edgeQuery->where( [ 'wage_parent' => $sources ] );
			}
			if ( $lock ) {
				$edgeQuery->forUpdate();
			}
			foreach ( $edgeQuery->fetchResultSet() as $row ) {
				if ( ++$edges > $edgeLimit ) {
					return self::unavailable( 'edge-budget' );
				}
				$id = (int)$row->wage_parent;
				$edge = (array)$row;
				foreach ( [ 'wage_target_page', 'wage_target_revision', 'wage_child' ] as $field ) {
					$edge[$field] = $edge[$field] === null ? null : (int)$edge[$field];
				}
				$add( $id, NS_MAIN, '', $id, 'stored-edge-source' );
				try {
					$observations = RelationRows::targetObservations( [ $edge ] );
				} catch ( JsonException ) {
					return self::unavailable( 'invalid-target-observation' );
				}
				if ( $observations === null ) {
					return self::unavailable( 'invalid-target-observation' );
				}
				foreach ( $observations as $observation ) {
					if ( !self::validName( NS_MAIN, $observation['title'] ) ) {
						return self::unavailable( 'invalid-target-observation' );
					}
					$add( $id, NS_MAIN, $observation['title'], $observation['id'] ?? 0,
						$edge['wage_trace'] === null ? 'target' : 'redirect-chain' );
				}
				if ( $edge['wage_child'] !== null ) {
					$add( $id, NS_MAIN, '', $edge['wage_child'], 'resolved-child' );
				}
			}
		} catch ( UnexpectedValueException $error ) {
			return self::unavailable( $error->getMessage() );
		}
		ksort( $rows, SORT_STRING );
		return [
			'status' => 'candidate', 'authoritative' => false,
			'rows' => array_values( $rows ), 'states' => $states, 'edges' => $edges,
		];
	}

	private static function insertRows( IDatabase $db, array $rows ): void {
		foreach ( array_chunk( $rows, 100 ) as $chunk ) {
			$db->insert( self::TABLE, array_map( static fn ( array $row ): array => [
				'wdi_source' => $row['source'], 'wdi_namespace' => $row['namespace'],
				'wdi_title' => $row['title'], 'wdi_page' => $row['page'], 'wdi_reason' => $row['reason'],
			], $chunk ), __METHOD__ );
		}
	}

	/**
	 * Initial generation for SMALL disposable fixtures. Full current scan
	 * under the repair lock is intentionally not a production migration
	 * strategy. DDL must have completed before this transaction starts.
	 * Never adopt an existing generation or silently replace its rows.
	 */
	public static function initializeFixture( IDatabase $db ): array {
		return $db->doAtomicSection( __METHOD__, static function () use ( $db ): array {
			$epoch = Journal::epoch( $db, true );
			foreach ( [ self::TABLE => 'wdi_source', self::GENERATION => 'wdg_id' ] as $table => $column ) {
				if ( $db->newSelectQueryBuilder()->select( $column )->from( $table )
					->limit( 1 )->forUpdate()->caller( __METHOD__ )->fetchField() !== false ) {
					throw new RuntimeException( 'fixture-index-not-empty' );
				}
			}
			$expected = self::expected( $db, null, true );
			if ( $expected['status'] !== 'candidate' ) {
				throw new RuntimeException( 'fixture-index-baseline-unavailable' );
			}
			self::insertRows( $db, $expected['rows'] );
			$db->insert( self::GENERATION, [
				'wdg_id' => 1, 'wdg_epoch' => $epoch, 'wdg_rows' => count( $expected['rows'] ),
			], __METHOD__ );
			return [ 'epoch' => $epoch, 'rows' => count( $expected['rows'] ), 'authoritative' => false ];
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Called only by the experimental batch path, after graph writes and
	 * exact journal acknowledgements but BEFORE their owning commit.
	 * Sources are supplied by the actual prepared batch, never by a
	 * subsequent dirty-journal scan. No parsing or full scan here.
	 * Throw on refusal: the enclosing transaction must roll back ALL
	 * graph changes, acknowledgements, index rows and generation.
	 */
	public static function synchronize( IDatabase $db, int $before, int $after, array $sources ): void {
		if ( !$db->trxLevel() || $before < 1 || $after <= $before ||
			Journal::epoch( $db, true ) !== $after ) {
			throw new RuntimeException( 'fixture-index-invalid-boundary' );
		}
		$control = $db->newSelectQueryBuilder()->select( [ 'wdg_epoch', 'wdg_rows' ] )
			->from( self::GENERATION )->where( [ 'wdg_id' => 1 ] )
			->forUpdate()->caller( __METHOD__ )->fetchRow();
		if ( !$control || (int)$control->wdg_epoch !== $before ||
			(int)$control->wdg_rows < 0 || (int)$control->wdg_rows > self::MAX_ROWS ) {
			throw new RuntimeException( 'fixture-index-stale-generation' );
		}
		$expected = self::expected( $db, $sources, true );
		if ( $expected['status'] !== 'candidate' ) {
			throw new RuntimeException( 'fixture-index-projection-unavailable' );
		}
		// Check the old batch size before deleting, and bound total
		// maintained rows. A source excluded by GraphStore has no state
		// or outgoing edges, so its obsolete index rows are just removed.
		$old = 0;
		foreach ( $db->newSelectQueryBuilder()->select( 'wdi_source' )->from( self::TABLE )
			->where( [ 'wdi_source' => $sources ] )->limit( self::MAX_BATCH_ROWS + 1 )
			->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ++$old > self::MAX_BATCH_ROWS ) {
				throw new RuntimeException( 'fixture-index-write-budget' );
			}
		}
		$count = (int)$control->wdg_rows - $old + count( $expected['rows'] );
		if ( $old > (int)$control->wdg_rows || $count < 0 || $count > self::MAX_ROWS ) {
			throw new RuntimeException( 'fixture-index-row-budget' );
		}
		$db->delete( self::TABLE, [ 'wdi_source' => $sources ], __METHOD__ );
		if ( $db->affectedRows() !== $old ) {
			throw new RuntimeException( 'fixture-index-delete-mismatch' );
		}
		self::insertRows( $db, $expected['rows'] );
		$db->update( self::GENERATION, [ 'wdg_epoch' => $after, 'wdg_rows' => $count ],
			[ 'wdg_id' => 1, 'wdg_epoch' => $before ], __METHOD__ );
		if ( $db->affectedRows() !== 1 ) {
			throw new RuntimeException( 'fixture-index-generation-mismatch' );
		}
	}

	/**
	 * Single-statement generation observation, not an authorization or
	 * protection for a later SELECT. Unindexed writers advance the real
	 * epoch; missing/stale generation cannot be used as current evidence.
	 * It does not detect arbitrary index corruption at the same epoch.
	 */
	public static function generationMatches( IDatabase $db ): bool {
		$index = $db->tableName( self::GENERATION );
		$journal = $db->tableName( Journal::TABLE );
		$row = $db->query( "SELECT 1 FROM $index AS wd_idx JOIN $journal AS wd_graph
			ON wd_graph.wagc_generation=wd_idx.wdg_epoch
			WHERE wd_idx.wdg_id=1 AND wd_graph.wagc_namespace=-1 AND wd_graph.wagc_title=''
				AND wd_graph.wagc_page=0 AND wd_graph.wagc_generation>0", __METHOD__ )->fetchField();
		return $row !== false;
	}

	private static function fields(): array {
		return [ 'wdi_source', 'wdi_namespace', 'wdi_title', 'wdi_page', 'wdi_reason' ];
	}

	private static function fromRow( object $row ): array {
		return [ 'source' => (int)$row->wdi_source, 'namespace' => (int)$row->wdi_namespace,
			'title' => $row->wdi_title, 'page' => (int)$row->wdi_page, 'reason' => $row->wdi_reason ];
	}

	/**
	 * Exact row-set audit, not a row count. The index is not trusted when
	 * deriving the expectation. No write, no persistent certificate.
	 */
	public static function audit( IDatabase $db ): array {
		$expected = self::expected( $db );
		if ( $expected['status'] !== 'candidate' ) {
			return $expected;
		}
		$wanted = [];
		foreach ( $expected['rows'] as $row ) {
			$wanted[self::key( $row )] = true;
		}
		$missing = $wanted;
		$extra = $count = 0;
		foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
			->limit( self::MAX_ROWS + 1 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ++$count > self::MAX_ROWS ) {
				return self::unavailable( 'index-budget' );
			}
			try {
				$key = self::key( self::fromRow( $row ) );
			} catch ( JsonException ) {
				return self::unavailable( 'invalid-index-row' );
			}
			if ( !isset( $missing[$key] ) ) {
				$extra++;
			}
			unset( $missing[$key] );
		}
		return [ 'status' => !$missing && $extra === 0 ? 'matching' : 'different',
			'authoritative' => false, 'expected' => count( $wanted ), 'actual' => $count,
			'missing' => count( $missing ), 'extra' => $extra ];
	}

	/**
	 * Indexed lookup over a laboratory table. It deliberately does NOT
	 * certify or audit that table on every call. Comparing results with
	 * the existing scan is the experiment; no runtime reader may use it.
	 */
	public static function lookupUnverified( IDatabase $db, array $changes ): array {
		if ( !$changes || count( $changes ) > 500 ) {
			return self::unavailable( 'change-budget' );
		}
		$ids = $names = $sources = [];
		$mark = static function ( int $id, string $reason ) use ( &$sources ): void {
			$sources[$id][$reason] = true;
		};
		foreach ( $changes as $entry ) {
			$namespace = $entry['namespace'] ?? null;
			$title = $entry['title'] ?? null;
			$id = $entry['page'] ?? null;
			if ( $namespace === -2 && $title === '' && $id === 0 ) {
				return self::unavailable( 'global-change' );
			}
			if ( !self::validName( $namespace, $title ) || !self::validId( $id ) ) {
				return self::unavailable( 'invalid-change' );
			}
			$ids[$id] = true;
			$names[$namespace][$title] = true;
			$mark( $id, 'changed-identity' );
		}
		// The same two identity domains as the existing full scan:
		// current IDs, current names, old IDs and old names.
		$where = $db->makeList( [
			$db->makeList( [ 'page_id' => array_keys( $ids ) ], IDatabase::LIST_AND ),
			$db->makeWhereFrom2d( $names, 'page_namespace', 'page_title' ),
		], IDatabase::LIST_OR );
		foreach ( $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )->where( $where )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$id = (int)$row->page_id;
			$ids[$id] = true;
			$names[(int)$row->page_namespace][$row->page_title] = true;
			$mark( $id, 'current-identity' );
		}
		// Separate indexed name and ID queries; a missing name has page 0,
		// which can never match a real dirty ID. Deduplicate their results.
		$examined = 0;
		foreach ( [
			[ 'wdi_page' => array_keys( $ids ) ],
			$db->makeWhereFrom2d( $names, 'wdi_namespace', 'wdi_title' ),
		] as $condition ) {
			foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
				->where( $condition )->limit( self::MAX_MATCHES - $examined + 1 )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				if ( ++$examined > self::MAX_MATCHES ) {
					return self::unavailable( 'match-budget' );
				}
				$record = self::fromRow( $row );
				$idOnly = in_array( $record['reason'], [ 'stored-edge-source', 'resolved-child' ], true );
				if ( !self::validId( $record['source'] ) || !self::validId( $record['page'], true ) ||
					( $idOnly ? ( $record['namespace'] !== NS_MAIN || $record['title'] !== '' || $record['page'] === 0 ) :
						( !in_array( $record['reason'], [ 'stored-source', 'transclusion', 'target', 'redirect-chain' ], true ) ||
							!self::validName( $record['namespace'], $record['title'] ) ) ) ) {
					return self::unavailable( 'invalid-index-row' );
				}
				$mark( $record['source'], $record['reason'] );
			}
		}
		ksort( $sources, SORT_NUMERIC );
		foreach ( $sources as &$reasons ) {
			$reasons = array_keys( $reasons );
			sort( $reasons, SORT_STRING );
		}
		unset( $reasons );
		return [ 'status' => 'candidate', 'authoritative' => false,
			'sources' => $sources, 'matched_rows' => $examined ];
	}
}
