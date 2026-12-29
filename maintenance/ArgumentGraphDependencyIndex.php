<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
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
	public const BUILD = 'wd_lab_graph_dependency_build';
	private const MAX_BATCH_ROWS = 5000;
	private const MAX_STATES = 100000;
	private const MAX_EDGES = 250000;
	// The persistent row budget is separate from the full-memory fixture budget.
	private const MAX_ROWS = 300000;
	private const MAX_FIXTURE_ROWS = 150000;
	private const MAX_MATCHES = 20000;
	private const MAX_RECOVERY_ROWS = 256;
	private const MAX_RECOVERY_SOURCES = 32;
	// Exceptional operator recovery only; ordinary cron keeps its original limits.
	private const MAX_EXPLICIT_RECOVERY_ROWS = 4096;
	private const MAX_EXPLICIT_RECOVERY_SOURCES = 1024;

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
		$limit = $sources === null ? self::MAX_FIXTURE_ROWS : self::MAX_BATCH_ROWS;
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

	/** Shared exact-key deletion for both ordinary maintenance and recovery. */
	private static function deleteRows( IDatabase $db, array $rows ): void {
		foreach ( $rows as $row ) {
			$db->delete( self::TABLE, [
				'wdi_source' => $row['source'], 'wdi_namespace' => $row['namespace'],
				'wdi_title' => $row['title'], 'wdi_page' => $row['page'], 'wdi_reason' => $row['reason'],
			], __METHOD__ );
			if ( $db->affectedRows() !== 1 ) {
				throw new RuntimeException( 'Dependency deletion mismatch' );
			}
		}
	}

	/** Apply only changed keys of the already locked source rows. */
	private static function synchronizeRows( IDatabase $db, array $old, array $expected ): void {
		$wanted = [];
		foreach ( $expected as $row ) {
			$wanted[self::key( $row )] = $row;
		}
		self::deleteRows( $db, array_diff_key( $old, $wanted ) );
		self::insertRows( $db, array_diff_key( $wanted, $old ) );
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
			foreach ( [ self::TABLE => 'wdi_source', self::GENERATION => 'wdg_id', self::BUILD => 'wdb_id' ] as $table => $column ) {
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

	/** All backfill steps own a short primary transaction, never a caller snapshot. */
	private static function backfillTransaction( IDatabase $db, callable $step ): array {
		if ( $db->trxLevel() ) {
			throw new LogicException( 'Backfill requires a fresh dedicated primary transaction' );
		}
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $step ): array {
			$epoch = Journal::epoch( $db, true );
			// A completed generation is never implicitly replaced or deleted.
			if ( $db->newSelectQueryBuilder()->select( 'wdg_id' )->from( self::GENERATION )
				->limit( 1 )->forUpdate()->caller( __METHOD__ )->fetchField() !== false ) {
				return self::unavailable( 'generation-already-exists' );
			}
			return $step( $epoch );
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	private static function buildControl( IDatabase $db ): ?object {
		$row = $db->newSelectQueryBuilder()->select( '*' )->from( self::BUILD )
			->where( [ 'wdb_id' => 1 ] )->forUpdate()->caller( __METHOD__ )->fetchRow();
		return $row ?: null;
	}

	/** Stored graph rows only, including orphaned edges. Not page inventory. */
	private static function inventoryTables( bool $includeIndex ): array {
		$tables = [ GraphStore::PAGES => 'wagp_page', GraphStore::EDGES => 'wage_parent' ];
		return $includeIndex ? $tables + [ self::TABLE => 'wdi_source' ] : $tables;
	}

	private static function upperBound( IDatabase $db, bool $includeIndex ): int {
		$upper = 0;
		foreach ( self::inventoryTables( $includeIndex ) as $table => $column ) {
			if ( $db->newSelectQueryBuilder()->select( $column )->from( $table )
				->where( $db->expr( $column, '<', 1 ) )->limit( 1 )
				->caller( __METHOD__ )->fetchField() !== false ) {
				throw new RuntimeException( 'backfill-invalid-source' );
			}
			$id = (int)$db->newSelectQueryBuilder()->select( $column )->from( $table )
				->orderBy( $column, 'DESC' )->limit( 1 )->caller( __METHOD__ )->fetchField();
			if ( !self::validId( $id, true ) ) {
				throw new RuntimeException( 'backfill-invalid-source' );
			}
			$upper = max( $upper, $id );
		}
		return $upper;
	}

	/** Keyset union; at most 100 distinct source IDs, not a whole-graph scan. */
	private static function nextSources( IDatabase $db, int $after, int $through,
		int $limit, bool $includeIndex ): array {
		$ids = [];
		foreach ( self::inventoryTables( $includeIndex ) as $table => $column ) {
			$query = $db->newSelectQueryBuilder()->select( $column )->from( $table )->where( [
				$db->expr( $column, '>', $after ), $db->expr( $column, '<=', $through ),
			] )->groupBy( $column )->orderBy( $column )->limit( $limit )->caller( __METHOD__ );
			foreach ( $query->fetchFieldValues() as $id ) {
				$ids[(int)$id] = true;
			}
		}
		$ids = array_keys( $ids );
		sort( $ids, SORT_NUMERIC );
		return array_slice( $ids, 0, $limit );
	}

	/**
	 * Start only an empty disposable shadow build. No reader generation
	 * exists while filling or auditing. The control row binds the cursor
	 * to the exact graph epoch. Caller commits EACH returned step.
	 */
	public static function startBackfillFixture( IDatabase $db ): array {
		return self::backfillTransaction( $db, static function ( int $epoch ) use ( $db ): array {
			if ( self::buildControl( $db ) ||
				$db->newSelectQueryBuilder()->select( 'wdi_source' )->from( self::TABLE )
					->limit( 1 )->forUpdate()->caller( __METHOD__ )->fetchField() !== false ) {
				return self::unavailable( 'backfill-not-empty' );
			}
			$through = self::upperBound( $db, false );
			$db->insert( self::BUILD, [
				'wdb_id' => 1, 'wdb_epoch' => $epoch, 'wdb_phase' => 'build',
				'wdb_after' => 0, 'wdb_through' => $through, 'wdb_rows' => 0,
				'wdb_checked' => 0,
			], __METHOD__ );
			return [ 'status' => 'building', 'epoch' => $epoch, 'authoritative' => false ];
		} );
	}

	/**
	 * Explicitly recheck retained rows after an unindexed epoch advance
	 * (including checkpoint revocation during a reviewed deployment).
	 * Never restamp a stale generation. Retire its marker and restart
	 * the existing exact, bounded audit from zero, in one transaction.
	 * A stale audit may restart too; a stale partial fill is NOT complete.
	 * No dependency row is changed here, no full scan, and no authority.
	 */
	public static function recheckRetainedRows( IDatabase $db ): array {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' || $db->trxLevel() ) {
			throw new LogicException( 'Recheck requires a fresh reviewed MariaDB transaction' );
		}
		return $db->doAtomicSection( __METHOD__, static function () use ( $db ): array {
			$epoch = Journal::epoch( $db, true );
			$generations = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
				->from( self::GENERATION )->limit( 2 )->forUpdate()->caller( __METHOD__ )->fetchResultSet(), false );
			$builds = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
				->from( self::BUILD )->limit( 2 )->forUpdate()->caller( __METHOD__ )->fetchResultSet(), false );
			if ( count( $generations ) > 1 || count( $builds ) > 1 || ( $generations && $builds ) ) {
				return self::unavailable( 'recheck-control-conflict' );
			}
			$generation = $generations[0] ?? null;
			$build = $builds[0] ?? null;
			if ( !$generation && !$build ) {
				return self::unavailable( 'recheck-no-retained-generation' );
			}
			if ( $generation ) {
				$old = (int)$generation->wdg_epoch;
				$rows = (int)$generation->wdg_rows;
				if ( (int)$generation->wdg_id !== 1 || $old < 1 || $old > $epoch ||
					$rows < 0 || $rows > self::MAX_ROWS ) {
					return self::unavailable( 'recheck-invalid-generation' );
				}
				if ( $old === $epoch ) {
					return [ 'status' => 'current', 'rows' => $rows, 'authoritative' => false ];
				}
			} else {
				$old = (int)$build->wdb_epoch;
				$rows = (int)$build->wdb_rows;
				$checked = (int)$build->wdb_checked;
				$after = (int)$build->wdb_after;
				$through = (int)$build->wdb_through;
				if ( (int)$build->wdb_id !== 1 || $old < 1 || $old > $epoch ||
					!in_array( $build->wdb_phase, [ 'build', 'audit', 'audit-failed' ], true ) ||
					!self::validId( $after, true ) || !self::validId( $through, true ) || $after > $through ||
					$rows < 0 || $rows > self::MAX_ROWS || $checked < 0 || $checked > $rows ||
					( $build->wdb_phase === 'build' && $checked !== 0 ) ) {
					return self::unavailable( 'recheck-invalid-build' );
				}
				if ( $old === $epoch && $build->wdb_phase !== 'audit-failed' ) {
					return [ 'status' => 'active', 'rows' => $rows, 'checked' => $checked, 'authoritative' => false ];
				}
				if ( !in_array( $build->wdb_phase, [ 'audit', 'audit-failed' ], true ) ) {
					return self::unavailable( 'recheck-incomplete-fill' );
				}
			}
			// Include existing index-only IDs so an extra/orphaned row
			// can never hide beyond the current graph's upper boundary.
			$through = self::upperBound( $db, true );
			$fields = [
				'wdb_epoch' => $epoch, 'wdb_phase' => 'audit', 'wdb_after' => 0,
				'wdb_through' => $through, 'wdb_rows' => $rows, 'wdb_checked' => 0,
			];
			if ( $generation ) {
				$db->delete( self::GENERATION, [ 'wdg_id' => 1, 'wdg_epoch' => $old ], __METHOD__ );
				if ( $db->affectedRows() !== 1 ) {
					throw new RuntimeException( 'recheck-generation-conflict' );
				}
				$db->insert( self::BUILD, [ 'wdb_id' => 1 ] + $fields, __METHOD__ );
			} else {
				$db->update( self::BUILD, $fields, [ 'wdb_id' => 1, 'wdb_epoch' => $old,
					'wdb_phase' => $build->wdb_phase ], __METHOD__ );
				if ( $db->affectedRows() !== 1 ) {
					throw new RuntimeException( 'recheck-build-conflict' );
				}
			}
			return [ 'status' => 'auditing', 'rows' => $rows, 'checked' => 0, 'authoritative' => false ];
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Resume a bounded build or verification chunk. Indexed writers can
	 * advance the build epoch atomically with their exact changed sources.
	 * An UNINDEXED epoch advance still makes the build stale. Never adopt
	 * an epoch or cursor without the corresponding maintained rows.
	 * The second pass walks the union of graph AND index sources and
	 * checks exact row keys, catching missing/extra rows at equal counts.
	 * The only completed-generation insert occurs after that pass, under
	 * the same control lock as the final cursor/epoch check.
	 *
	 * This assumes the reviewed graph writers advance the epoch and only
	 * this lab protocol writes its shadow tables. Same-epoch corruption
	 * after an already verified chunk is not an authenticated proof.
	 */
	public static function backfillFixtureStep( IDatabase $db, int $limit = 50, bool $parkFailedAudit = false ): array {
		if ( $limit < 1 || $limit > 100 ) {
			throw new InvalidArgumentException( 'Invalid backfill source budget' );
		}
		return self::backfillTransaction( $db, static function ( int $epoch ) use ( $db, $limit, $parkFailedAudit ): array {
			$build = self::buildControl( $db );
			if ( !$build || !in_array( $build->wdb_phase, [ 'build', 'audit' ], true ) ) {
				return self::unavailable( 'no-active-backfill' );
			}
			if ( (int)$build->wdb_epoch !== $epoch ) {
				return self::unavailable( 'backfill-stale-epoch' );
			}
			$phase = $build->wdb_phase;
			$refuse = static function ( string $reason ) use ( $db, $epoch, $phase, $parkFailedAudit ): array {
				// Durable refusal for the periodic path only. Preserve every
				// retained row and cursor for diagnosis; an explicit recheck
				// may restart the exact audit from zero after correction.
				if ( $phase === 'audit' && $parkFailedAudit ) {
					$db->update( self::BUILD, [ 'wdb_phase' => 'audit-failed' ],
						[ 'wdb_id' => 1, 'wdb_epoch' => $epoch, 'wdb_phase' => 'audit' ], __METHOD__ );
					if ( $db->affectedRows() !== 1 ) {
						throw new RuntimeException( 'backfill-park-conflict' );
					}
				}
				return self::unavailable( $reason );
			};
			$after = (int)$build->wdb_after;
			$through = (int)$build->wdb_through;
			$rows = (int)$build->wdb_rows;
			$checked = (int)$build->wdb_checked;
			if ( !self::validId( $after, true ) || !self::validId( $through, true ) ||
				$after > $through || $rows < 0 || $rows > self::MAX_ROWS ||
				$checked < 0 || $checked > $rows || ( $phase === 'build' && $checked !== 0 ) ||
				self::upperBound( $db, true ) > $through ) {
				return $refuse( 'backfill-invalid-boundary' );
			}
			$ids = self::nextSources( $db, $after, $through, $limit, $phase === 'audit' );
			if ( !$ids ) {
				if ( $phase === 'build' ) {
					$db->update( self::BUILD, [ 'wdb_phase' => 'audit', 'wdb_after' => 0 ],
						[ 'wdb_id' => 1 ], __METHOD__ );
					return [ 'status' => 'auditing', 'rows' => $rows, 'authoritative' => false ];
				}
				// Check the physical cardinality once at completion. A row deleted
				// or added behind the audited cursor must not be hidden by credit
				// from earlier committed steps. Equal-count corruption still needs
				// an independent snapshot audit or a future mutation seal.
				$actual = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( self::TABLE )
					->caller( __METHOD__ )->fetchField();
				if ( $checked !== $rows || $actual !== $rows ) {
					return $refuse( 'backfill-count-mismatch' );
				}
				$db->insert( self::GENERATION, [
					'wdg_id' => 1, 'wdg_epoch' => $epoch, 'wdg_rows' => $rows,
				], __METHOD__ );
				$db->delete( self::BUILD, [ 'wdb_id' => 1 ], __METHOD__ );
				return [ 'status' => 'complete', 'epoch' => $epoch, 'rows' => $rows, 'authoritative' => false ];
			}
			$expected = self::expected( $db, $ids, true );
			if ( $expected['status'] !== 'candidate' ) {
				return $refuse( $expected['reason'] );
			}
			if ( $phase === 'build' ) {
				$count = count( $expected['rows'] );
				if ( !$count || $rows + $count > self::MAX_ROWS ) {
					return self::unavailable( 'backfill-row-budget' );
				}
				// Duplicate source rows are an error, not an upsert that
				// could silently reuse rows from a different build.
				self::insertRows( $db, $expected['rows'] );
				$rows += $count;
			} else {
				$wanted = array_fill_keys( array_map( [ self::class, 'key' ], $expected['rows'] ), true );
				$count = 0;
				foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
					->where( [ 'wdi_source' => $ids ] )->limit( self::MAX_BATCH_ROWS + 1 )
					->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
					$key = self::key( self::fromRow( $row ) );
					if ( ++$count > self::MAX_BATCH_ROWS || !isset( $wanted[$key] ) ) {
						return $refuse( 'backfill-row-mismatch' );
					}
					unset( $wanted[$key] );
				}
				if ( $wanted || $checked + $count > $rows ) {
					return $refuse( 'backfill-row-mismatch' );
				}
				$checked += $count;
			}
			$after = end( $ids );
			$db->update( self::BUILD, [
				'wdb_after' => $after, 'wdb_rows' => $rows, 'wdb_checked' => $checked,
			], [ 'wdb_id' => 1 ], __METHOD__ );
			return [ 'status' => $phase === 'build' ? 'building' : 'auditing',
				'sources' => count( $ids ), 'after' => $after, 'rows' => $rows,
				'checked' => $checked, 'authoritative' => false ];
		} );
	}

	/**
	 * Abandon only an unfinished lab build, in bounded deletes. A completed
	 * generation is never eligible. Once discard begins, no fill/audit
	 * resumes. A failed/interrupted discard can resume the same operation.
	 */
	public static function discardBackfillFixtureStep( IDatabase $db ): array {
		return self::backfillTransaction( $db, static function () use ( $db ): array {
			if ( !self::buildControl( $db ) ) {
				return self::unavailable( 'no-active-backfill' );
			}
			$db->update( self::BUILD, [ 'wdb_phase' => 'discard' ], [ 'wdb_id' => 1 ], __METHOD__ );
			$counts = [];
			$count = 0;
			$last = null;
			foreach ( $db->newSelectQueryBuilder()->select( 'wdi_source' )->from( self::TABLE )
				->orderBy( 'wdi_source' )->limit( self::MAX_BATCH_ROWS + 1 )
				->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$last = (int)$row->wdi_source;
				$counts[$last] = ( $counts[$last] ?? 0 ) + 1;
				$count++;
			}
			if ( !$counts ) {
				$db->delete( self::BUILD, [ 'wdb_id' => 1 ], __METHOD__ );
				return [ 'status' => 'discarded', 'authoritative' => false ];
			}
			// If the row limit truncated the last source, do not delete
			// it in this step. Every prior source is fully observed.
			if ( $count > self::MAX_BATCH_ROWS ) {
				unset( $counts[$last] );
			}
			$counts = array_slice( $counts, 0, 100, true );
			if ( !$counts ) {
				return self::unavailable( 'discard-row-budget' );
			}
			$db->delete( self::TABLE, [ 'wdi_source' => array_keys( $counts ) ], __METHOD__ );
			if ( $db->affectedRows() !== array_sum( $counts ) ) {
				throw new RuntimeException( 'backfill-discard-mismatch' );
			}
			return [ 'status' => 'discarding', 'rows' => array_sum( $counts ), 'authoritative' => false ];
		} );
	}

	/**
	 * Read back the exact changed rows under the writer's existing lock.
	 * This also rechecks replacements in the already verified audit prefix.
	 */
	private static function matchesSourceRows( IDatabase $db, array $sources, array $expected ): bool {
		$wanted = array_fill_keys( array_map( [ self::class, 'key' ], $expected ), true );
		$count = 0;
		foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
			->where( [ 'wdi_source' => $sources ] )->limit( self::MAX_BATCH_ROWS + 1 )
			->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$key = self::key( self::fromRow( $row ) );
			if ( ++$count > self::MAX_BATCH_ROWS || !isset( $wanted[$key] ) ) {
				return false;
			}
			unset( $wanted[$key] );
		}
		return !$wanted;
	}

	/**
	 * Keep a live incomplete build coherent with an explicit indexed
	 * writer, without resetting either cursor. During fill only the
	 * prefix already visited is maintained; future IDs will be scanned.
	 * During audit every changed source is replaced, and rows behind the
	 * audit cursor are checked again before their count is credited.
	 * Both the upper bound and epoch advance atomically. No generation
	 * is published by this method. Its input must be the exact source
	 * set of the owning graph write (the existing lab writer contract).
	 */
	private static function synchronizeBuild( IDatabase $db, object $build, int $before,
		int $after, array $sources ): void {
		$phase = $build->wdb_phase;
		$cursor = (int)$build->wdb_after;
		$through = (int)$build->wdb_through;
		$rows = (int)$build->wdb_rows;
		$checked = (int)$build->wdb_checked;
		if ( (int)$build->wdb_epoch !== $before || !in_array( $phase, [ 'build', 'audit' ], true ) ||
			!self::validId( $cursor, true ) || !self::validId( $through, true ) || $cursor > $through ||
			$rows < 0 || $rows > self::MAX_ROWS || $checked < 0 || $checked > $rows ||
			( $phase === 'build' && $checked !== 0 ) ) {
			throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-stale-build' );
		}
		$maintain = $phase === 'audit' ? $sources :
			array_values( array_filter( $sources, static fn ( int $id ): bool => $id <= $cursor ) );
		$through = max( $through, max( $sources ) );
		$old = $oldPrefix = 0;
		$oldRows = [];
		foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
			->where( [ 'wdi_source' => $sources ] )->limit( self::MAX_BATCH_ROWS + 1 )
			->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$id = (int)$row->wdi_source;
			if ( ++$old > self::MAX_BATCH_ROWS || ( $phase === 'build' && $id > $cursor ) ) {
				throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-build-write-budget-or-prefix' );
			}
			$oldPrefix += $id <= $cursor ? 1 : 0;
			$entry = self::fromRow( $row );
			$oldRows[self::key( $entry )] = $entry;
		}
		$replacement = [];
		if ( $maintain ) {
			$expected = self::expected( $db, $maintain, true );
			if ( $expected['status'] !== 'candidate' ) {
				throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-projection-unavailable' );
			}
			$replacement = $expected['rows'];
		}
		$newPrefix = 0;
		foreach ( $replacement as $row ) {
			$newPrefix += $row['source'] <= $cursor ? 1 : 0;
		}
		$count = $rows - $old + count( $replacement );
		$newChecked = $phase === 'audit' ? $checked - $oldPrefix + $newPrefix : 0;
		if ( $old > $rows || $count < 0 || $count > self::MAX_ROWS ||
			( $phase === 'audit' && $oldPrefix > $checked ) ||
			$newChecked < 0 || $newChecked > $count ) {
			throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-build-row-budget' );
		}
		if ( $maintain ) {
			self::synchronizeRows( $db, $oldRows, $replacement );
			if ( !self::matchesSourceRows( $db, $maintain, $replacement ) ) {
				throw new RuntimeException( 'fixture-index-build-row-mismatch' );
			}
		}
		$db->update( self::BUILD, [
			'wdb_epoch' => $after, 'wdb_through' => $through, 'wdb_rows' => $count,
			'wdb_checked' => $newChecked,
		], [ 'wdb_id' => 1, 'wdb_epoch' => $before, 'wdb_phase' => $phase,
			'wdb_after' => $cursor ], __METHOD__ );
		if ( $db->affectedRows() !== 1 ) {
			throw new RuntimeException( 'fixture-index-build-generation-mismatch' );
		}
	}

	/**
	 * Called only by explicit experimental direct writers or batches,
	 * after graph writes and any exact journal acknowledgements but
	 * BEFORE their owning commit. Sources come from the actual writes,
	 * never a subsequent dirty-journal scan. No parsing or full scan.
	 * Throw on refusal: the enclosing transaction must roll back ALL
	 * graph changes, acknowledgements, index rows and generation.
	 */
	public static function synchronize( IDatabase $db, int $before, int $after, array $sources,
		?array $previous = null ): void {
		if ( !$db->trxLevel() || $before < 1 || $after < $before ||
			Journal::epoch( $db, true ) !== $after ) {
			throw new RuntimeException( 'fixture-index-invalid-boundary' );
		}
		if ( !$sources || !array_is_list( $sources ) || count( $sources ) > 100 ||
			count( array_unique( $sources ) ) !== count( $sources ) ) {
			throw new RuntimeException( 'fixture-index-invalid-sources' );
		}
		foreach ( $sources as $id ) {
			if ( !self::validId( $id ) ) {
				throw new RuntimeException( 'fixture-index-invalid-sources' );
			}
		}
		$control = $db->newSelectQueryBuilder()->select( [ 'wdg_epoch', 'wdg_rows' ] )
			->from( self::GENERATION )->where( [ 'wdg_id' => 1 ] )
			->forUpdate()->caller( __METHOD__ )->fetchRow();
		$build = self::buildControl( $db );
		if ( !$control && $build && $after > $before ) {
			self::synchronizeBuild( $db, $build, $before, $after, $sources );
			return;
		}
		if ( !$control || $build || (int)$control->wdg_epoch !== $before ||
			(int)$control->wdg_rows < 0 || (int)$control->wdg_rows > self::MAX_ROWS ) {
			throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-stale-generation' );
		}
		$expected = self::expected( $db, $sources, true );
		if ( $expected['status'] !== 'candidate' ) {
			throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-projection-unavailable' );
		}
		if ( $after === $before ) {
			if ( $previous === null ) {
				if ( !self::matchesSourceRows( $db, $sources, $expected['rows'] ) ) {
					throw new RuntimeException( 'fixture-index-observation-changed-keys' );
				}
				return;
			}
			// A finite-to-literal conversion may discard parser-only
			// keys. Prove the exact old index and the exact new rows.
			if ( !self::matchesSourceRows( $db, $sources, $previous ) ) {
				throw new RuntimeException( 'fixture-index-observation-old-keys-mismatch' );
			}
			if ( self::matchesSourceRows( $db, $sources, $expected['rows'] ) ) {
				return;
			}
		}
		// Lock the exact old keys, not just their number. A neutral source
		// revision has the same dependency keys; preserve every such row.
		$old = 0;
		$oldRows = [];
		foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
			->where( [ 'wdi_source' => $sources ] )->limit( self::MAX_BATCH_ROWS + 1 )
			->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ++$old > self::MAX_BATCH_ROWS ) {
				throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-write-budget' );
			}
			$entry = self::fromRow( $row );
			$oldRows[self::key( $entry )] = $entry;
		}
		$count = (int)$control->wdg_rows - $old + count( $expected['rows'] );
		if ( $old > (int)$control->wdg_rows || $count < 0 || $count > self::MAX_ROWS ) {
			throw new ArgumentGraphDependencyObservationRefusal( 'fixture-index-row-budget' );
		}
		self::synchronizeRows( $db, $oldRows, $expected['rows'] );
		if ( !self::matchesSourceRows( $db, $sources, $expected['rows'] ) ) {
			throw new RuntimeException( 'fixture-index-generation-row-mismatch' );
		}
		$db->update( self::GENERATION, [ 'wdg_epoch' => $after, 'wdg_rows' => $count ],
			[ 'wdg_id' => 1, 'wdg_epoch' => $before ], __METHOD__ );
		if ( $db->affectedRows() !== 1 && !( $after === $before && $count === (int)$control->wdg_rows ) ) {
			throw new RuntimeException( 'fixture-index-generation-mismatch' );
		}
	}

	/**
	 * Optional lab fallback writer. Called AFTER the actual graph writes
	 * under their epoch lock. A stale/absent generation or incomplete
	 * discard must not block ordinary verified repair. Never adopt a
	 * missing epoch; actual synchronization failures still propagate
	 * and roll back the owning transaction.
	 */
	public static function synchronizeIfCurrent( IDatabase $db, int $before, int $after, array $sources ): bool {
		if ( !$db->trxLevel() || Journal::epoch( $db, true ) !== $after || $after <= $before ) {
			throw new RuntimeException( 'fixture-index-invalid-boundary' );
		}
		$generation = $db->newSelectQueryBuilder()->select( 'wdg_epoch' )->from( self::GENERATION )
			->where( [ 'wdg_id' => 1 ] )->forUpdate()->caller( __METHOD__ )->fetchField();
		$build = self::buildControl( $db );
		if ( $generation !== false ?
			( $build || (int)$generation !== $before ) :
			( !$build || (int)$build->wdb_epoch !== $before ||
				!in_array( $build->wdb_phase, [ 'build', 'audit' ], true ) ) ) {
			return false;
		}
		self::synchronize( $db, $before, $after, $sources );
		return true;
	}

	/**
	 * Observation-only repair extension. Known, bounded index refusals
	 * must not prevent the independently verified graph repair. Cancel
	 * only the optional nested section; the owning graph transaction
	 * retains its advanced epoch, so any old index is now stale.
	 *
	 * Unexpected DB errors, invalid writer boundaries, and post-write
	 * invariant failures are deliberately NOT caught. Never continue
	 * if cancelling the nested section itself failed.
	 */
	public static function synchronizeForObservation( IDatabase $db, int $before, int $after,
		array $sources ): string {
		try {
			return $db->doAtomicSection( __METHOD__, static fn (): string =>
				self::synchronizeIfCurrent( $db, $before, $after, $sources ) ?
					'synchronized' : 'stale-or-absent', IDatabase::ATOMIC_CANCELABLE );
		} catch ( ArgumentGraphDependencyObservationRefusal $error ) {
			// These are the reviewed pre-write budget/shape refusals.
			// The message is a fixed reason code, never source content.
			return $error->getMessage();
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
		$build = $db->tableName( self::BUILD );
		$row = $db->query( "SELECT 1 FROM $index AS wd_idx JOIN $journal AS wd_graph
			ON wd_graph.wagc_generation=wd_idx.wdg_epoch
			WHERE wd_idx.wdg_id=1 AND wd_graph.wagc_namespace=-1 AND wd_graph.wagc_title=''
				AND wd_graph.wagc_page=0 AND wd_graph.wagc_generation>0
				AND NOT EXISTS (SELECT 1 FROM $build)", __METHOD__ )->fetchRow();
		return (bool)$row;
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
	 * Use one consistent read snapshot (reviewed MariaDB REPEATABLE-READ)
	 * and walk the union of graph and index sources in bounded batches.
	 * An existing caller snapshot is preserved, not committed or refreshed.
	 */
	public static function audit( IDatabase $db, int $sourceLimit = 100 ): array {
		if ( $sourceLimit < 1 || $sourceLimit > 100 ) {
			throw new InvalidArgumentException( 'Invalid audit source budget' );
		}
		return $db->doAtomicSection( __METHOD__, static fn (): array =>
			self::auditSnapshot( $db, $sourceLimit ), IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Private recovery witness, derived in the SAME complete independent
	 * snapshot as the ordinary audit. Only a small exact delta is kept.
	 * Never return these dependency identities in maintenance receipts.
	 */
	public static function auditForRecovery( IDatabase $db, bool $explicit = false ): array {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' || !$db->trxLevel() ) {
			throw new LogicException( 'Recovery audit requires owning private snapshot' );
		}
		return self::auditSnapshot( $db, 100, true, $explicit );
	}

	private static function mergeRecovery( ?array $left, ?array $right, bool $explicit = false ): ?array {
		if ( $left === null || $right === null ) {
			return null;
		}
		$delta = [
			'insert' => array_merge( $left['insert'], $right['insert'] ),
			'delete' => array_merge( $left['delete'], $right['delete'] ),
		];
		$sources = array_unique( array_column( array_merge( $delta['insert'], $delta['delete'] ), 'source' ) );
		return count( $sources ) <= ( $explicit ? self::MAX_EXPLICIT_RECOVERY_SOURCES : self::MAX_RECOVERY_SOURCES ) &&
			count( $delta['insert'] ) + count( $delta['delete'] ) <=
				( $explicit ? self::MAX_EXPLICIT_RECOVERY_ROWS : self::MAX_RECOVERY_ROWS ) ? $delta : null;
	}

	private static function auditSnapshot( IDatabase $db, int $sourceLimit, bool $collectRecovery = false,
		bool $explicit = false ): array {
		try {
			$through = self::upperBound( $db, true );
		} catch ( RuntimeException $error ) {
			if ( $error->getMessage() !== 'backfill-invalid-source' ) {
				throw $error;
			}
			return self::unavailable( 'invalid-source' );
		}
		$after = $expected = $actual = $missing = $extra = $states = $edges = 0;
		$recovery = [ 'insert' => [], 'delete' => [] ];
		while ( $after < $through ) {
			$ids = self::nextSources( $db, $after, $through, $sourceLimit, true );
			if ( !$ids ) {
				break;
			}
			// A dense batch may exceed the replacement budget even though
			// each individual source fits. Split before crediting any rows.
			while ( true ) {
				$batch = self::auditSourceBatch( $db, $ids, $collectRecovery && $recovery !== null, $explicit );
				if ( $batch['status'] === 'candidate' ) {
					break;
				}
				if ( count( $ids ) === 1 ||
					!in_array( $batch['reason'], [ 'index-budget', 'edge-budget' ], true ) ) {
					return $batch;
				}
				$ids = array_slice( $ids, 0, intdiv( count( $ids ), 2 ) );
			}
			$after = end( $ids );
			$expected += $batch['expected'];
			$actual += $batch['actual'];
			$missing += $batch['missing'];
			$extra += $batch['extra'];
			$states += $batch['states'];
			$edges += $batch['edges'];
			if ( $collectRecovery && $recovery !== null ) {
				$recovery = self::mergeRecovery( $recovery, $batch['recovery'], $explicit );
			}
			if ( $expected > self::MAX_ROWS || $actual > self::MAX_ROWS ) {
				return self::unavailable( 'index-budget' );
			}
			if ( $states > self::MAX_STATES ) {
				return self::unavailable( 'state-budget' );
			}
			if ( $edges > self::MAX_EDGES ) {
				return self::unavailable( 'edge-budget' );
			}
		}
		return [ 'status' => $missing === 0 && $extra === 0 ? 'matching' : 'different',
			'authoritative' => false, 'expected' => $expected, 'actual' => $actual,
			'missing' => $missing, 'extra' => $extra ] +
			( $collectRecovery ? [ 'recovery' => $recovery ] : [] );
	}

	private static function auditSourceBatch( IDatabase $db, array $ids, bool $collectRecovery = false,
		bool $explicit = false ): array {
		$expected = self::expected( $db, $ids );
		if ( $expected['status'] !== 'candidate' ) {
			return $expected;
		}
		$wanted = [];
		foreach ( $expected['rows'] as $row ) {
			$wanted[self::key( $row )] = $collectRecovery ? $row : true;
		}
		$extraRows = [];
		$maxRecoveryRows = $explicit ? self::MAX_EXPLICIT_RECOVERY_ROWS : self::MAX_RECOVERY_ROWS;
		$extra = $count = 0;
		foreach ( $db->newSelectQueryBuilder()->select( self::fields() )->from( self::TABLE )
			->where( [ 'wdi_source' => $ids ] )->limit( self::MAX_BATCH_ROWS + 1 )
			->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ++$count > self::MAX_BATCH_ROWS ) {
				return self::unavailable( 'index-budget' );
			}
			try {
				$actualRow = self::fromRow( $row );
				$key = self::key( $actualRow );
			} catch ( JsonException ) {
				return self::unavailable( 'invalid-index-row' );
			}
			if ( !isset( $wanted[$key] ) ) {
				$extra++;
				if ( $collectRecovery && count( $extraRows ) < $maxRecoveryRows + 1 ) {
					$extraRows[] = $actualRow;
				}
			}
			unset( $wanted[$key] );
		}
		$result = [ 'status' => 'candidate', 'expected' => count( $expected['rows'] ), 'actual' => $count,
			'missing' => count( $wanted ), 'extra' => $extra,
			'states' => $expected['states'], 'edges' => $expected['edges'] ];
		if ( $collectRecovery ) {
			$result['recovery'] = count( $wanted ) + $extra > $maxRecoveryRows ? null :
				self::mergeRecovery( [ 'insert' => [], 'delete' => [] ],
					[ 'insert' => array_values( $wanted ), 'delete' => $extraRows ], $explicit );
		}
		return $result;
	}

	/**
	 * Called ONLY after the owning seal has compared the complete snapshot
	 * revision, locked the clean epoch and both retained controls. Refuse
	 * oversized work before writes. Do not repair the graph, rewrite a
	 * healthy index row or publish a reader checkpoint. The caller must
	 * also check the exact mutation-counter increment before stamping.
	 */
	public static function applyAuditedDelta( IDatabase $db, array $audit, bool $explicit = false ): ?array {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' || !$db->trxLevel() ) {
			throw new LogicException( 'Recovery delta requires owning private transaction' );
		}
		$delta = $audit['recovery'] ?? null;
		if ( $delta === null || $audit['actual'] === 0 && $audit['expected'] > 0 ||
			self::mergeRecovery( [ 'insert' => [], 'delete' => [] ], $delta, $explicit ) === null ||
			count( $delta['insert'] ) !== $audit['missing'] ||
			count( $delta['delete'] ) !== $audit['extra'] ||
			$audit['actual'] + $audit['missing'] - $audit['extra'] !== $audit['expected'] ||
			$audit['expected'] < 0 || $audit['expected'] > self::MAX_ROWS ) {
			return null;
		}
		$sources = array_values( array_unique( array_column(
			array_merge( $delta['insert'], $delta['delete'] ), 'source' ) ) );
		sort( $sources, SORT_NUMERIC );
		// Keep the existing per-batch budget, including for the larger explicit
		// delta. Establish all locked expectations before the first index write.
		$expectedBatches = [];
		foreach ( array_chunk( $sources, self::MAX_RECOVERY_SOURCES ) as $ids ) {
			$expected = self::expected( $db, $ids, true );
			if ( $expected['status'] !== 'candidate' ) {
				return null;
			}
			$expectedBatches[] = [ $ids, $expected['rows'] ];
		}
		self::deleteRows( $db, $delta['delete'] );
		self::insertRows( $db, $delta['insert'] );
		foreach ( $expectedBatches as [ $ids, $rows ] ) {
			if ( !self::matchesSourceRows( $db, $ids, $rows ) ) {
				throw new RuntimeException( 'Audited dependency repair mismatch' );
			}
		}
		return [ 'sources' => count( $sources ), 'inserted' => count( $delta['insert'] ),
			'deleted' => count( $delta['delete'] ) ];
	}

	/**
	 * Shadow comparison for the actual verified repair plan, never a
	 * replacement for it. The private reviewed maintenance caller owns a
	 * fresh MariaDB repeatable-read transaction and verified schema.
	 * Do not scan a second time, audit the full index, or lock dirty rows.
	 * No raw identity, reason set or source ID enters the report.
	 */
	public static function comparePlanForObservation( IDatabase $db, int $epoch, array $changes,
		array $reference, int $scanUs ): array {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' || !$db->trxLevel() || $scanUs < 0 ) {
			throw new LogicException( 'Expected reviewed private scope observation snapshot' );
		}
		if ( $reference['mode'] !== 'targeted' ) {
			return [ 'status' => 'skipped', 'reason' => 'reference-not-targeted' ];
		}
		if ( Journal::epoch( $db ) !== $epoch || !self::generationMatches( $db ) ) {
			return [ 'status' => 'skipped', 'reason' => 'generation-not-current' ];
		}
		$started = hrtime( true );
		$indexed = self::lookupUnverified( $db, $changes );
		$elapsed = (int)round( ( hrtime( true ) - $started ) / 1000 );
		if ( $indexed['status'] !== 'candidate' ) {
			return [ 'status' => 'unavailable', 'reason' => $indexed['reason'] ];
		}
		$matches = $reference['sources'] === $indexed['sources'];
		return [
			'status' => $matches ? 'matching' : 'different',
			'reason' => $matches ? null : 'scope-parity-mismatch',
			'scan_us' => $scanUs, 'index_us' => $elapsed,
			'scanned_states' => $reference['scanned']['states'],
			'scanned_edges' => $reference['scanned']['edges'],
			'matched_rows' => $indexed['matched_rows'],
		];
	}

	/**
	 * Caller owns a verified index observation for the current graph epoch.
	 * A missing consumer, or a consumer outside the independently known
	 * literal relation contract, must not be hidden by a model edit.
	 * The two existing reverse index keys avoid materializing all parents.
	 */
	public static function templateChangeIsNeutral( IDatabase $db, int $page, string $title,
		bool $sameDefinition ): bool {
		if ( !self::validId( $page ) || !self::validName( NS_TEMPLATE, $title ) ) {
			return false;
		}
		foreach ( [
			[ 'i.wdi_page' => $page ],
			[ 'i.wdi_namespace' => NS_TEMPLATE, 'i.wdi_title' => $title ],
		] as $identity ) {
			$query = $db->newSelectQueryBuilder()->select( 'i.wdi_source' )
				->from( self::TABLE, 'i' );
			if ( $sameDefinition ) {
				$literal = GraphCandidate::LITERAL_VALID_UNTIL;
				$namespace = NS_TEMPLATE;
				$query->leftJoin( GraphStore::PAGES, 'g', 'g.wagp_page=i.wdi_source' );
				$identity[] = "(i.wdi_reason<>'transclusion' OR i.wdi_namespace<>$namespace OR
					g.wagp_page IS NULL OR g.wagp_status<>'candidate' OR g.wagp_valid_until<>$literal)";
			}
			if ( $query->where( $identity )->limit( 1 )->caller( __METHOD__ )->fetchField() !== false ) {
				return false;
			}
		}
		return true;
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

/** Expected optional-index refusal before any replacement writes. */
final class ArgumentGraphDependencyObservationRefusal extends RuntimeException {
}
