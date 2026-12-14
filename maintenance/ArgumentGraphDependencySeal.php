<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard as Capture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IDatabase;

/**
 * Durable integrity proof for the reverse dependency planner, NOT a reader
 * checkpoint. The reviewed CLI owns the existing named campaign lock and
 * the verified schema/connection contract. No runtime request installs it.
 *
 * Every watched DML invalidates the proof transactionally. Adoption is only
 * after independent exact audit. A verified writer may carry the proof
 * forward from a locked, identical witness in its owning transaction.
 */
final class ArgumentGraphDependencySeal {
	private readonly string $owner;
	private ?array $planned = null;
	private ?array $plannedScopeMetadata = null;
	private bool $locked = false;

	public function __construct( private readonly IDatabase $db, string $token,
		private readonly string $contract ) {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			throw new InvalidArgumentException( 'Expected reviewed private dependency seal' );
		}
		$this->owner = Capture::owner( $token );
		foreach ( $this->tables() as $table ) {
			if ( $db->tableName( $table, 'raw' ) !== $table ) {
				throw new InvalidArgumentException( 'Unsupported dependency seal table mapping' );
			}
		}
	}

	private function tables(): array {
		return [ ...array_values( Capture::WATCHED ), Capture::TABLE ];
	}

	public function resetPlan(): void {
		$this->planned = null;
		$this->plannedScopeMetadata = null;
		$this->locked = false;
	}

	/**
	 * Private transport of the actual audited planner witness. A later
	 * publisher must lockPlanned() again, and consuming SQL must bind the
	 * exact revision, generation and physical/capture identities.
	 */
	public function plannedScopeWitness( int $epoch ): ?array {
		$row = $this->planned;
		if ( $row === null || $row['epoch'] !== $epoch || $this->plannedScopeMetadata === null ) {
			return null;
		}
		return [ 'revision' => $row['revision'], 'rows' => $row['rows'], 'binding' => $row['binding'] ] +
			$this->plannedScopeMetadata;
	}

	private function sameConnection( IDatabase $db ): bool {
		if ( !$db->trxLevel() || !$this->db->trxLevel() || $db->getDBname() !== $this->db->getDBname() ) {
			return false;
		}
		if ( $db === $this->db ) {
			return true;
		}
		// ConnectionProvider may return separate wrappers for the same
		// physical primary. Never carry trust across database sessions.
		$left = $db->query( 'SELECT CONNECTION_ID() AS connection_id', __METHOD__ )->fetchObject();
		$right = $this->db->query( 'SELECT CONNECTION_ID() AS connection_id', __METHOD__ )->fetchObject();
		return $left && $right && (string)$left->connection_id === (string)$right->connection_id;
	}

	private function inventory(): array {
		$storage = Capture::storageState( $this->db, $this->owner );
		$definitions = Capture::definitions();
		$observed = Capture::triggerRows( $this->db, $this->tables(), array_keys( $definitions ) );
		$conflict = $storage === 'conflict' || ( $storage === 'absent' && $observed );
		foreach ( $observed as $name => $row ) {
			if ( !isset( $definitions[$name] ) ||
				!Capture::matches( $row, $definitions[$name], $this->db->getDBname() ) ) {
				$conflict = true;
			}
		}
		return [ 'storage' => $storage, 'conflict' => (bool)$conflict,
			'missing' => array_diff_key( $definitions, $observed ), 'observed' => $observed,
			'ready' => !$conflict && $storage === 'owned' && count( $observed ) === count( $definitions ) ];
	}

	/**
	 * Physical table IDs detect TRUNCATE/recreate and rebuild DDL which
	 * do not execute row triggers. Do not acquire or request PROCESS
	 * privilege here. If the reviewed account cannot observe these IDs,
	 * the fast path is unavailable. Unexpected DB errors still propagate.
	 */
	private function physicalIds( array $tables, array $source ): ?array {
		$names = [];
		foreach ( $tables as $table ) {
			$names[] = $this->db->getDBname() . '/' . $table;
		}
		$list = implode( ',', array_map( fn ( string $name ): string => $this->db->addQuotes( $name ), $names ) );
		$caller = __METHOD__;
		$refusals = [ 1044, 1049, 1142, 1146, 1227, 1356, 1449 ];
		$read = function () use ( $source, $list, $names, $caller, $refusals ): ?array {
			$result = $this->db->query( "SELECT NAME AS name, TABLE_ID AS table_id, SPACE AS space_id
				FROM {$source['relation']} WHERE BINARY NAME IN ($list) AND ({$source['predicate']})",
				$caller, IDatabase::QUERY_SILENCE_ERRORS );
			if ( $result === false ) {
				if ( !in_array( (int)$this->db->lastErrno(), $refusals, true ) ) {
					throw new RuntimeException( 'Dependency seal physical identity query failed' );
				}
				return null;
			}
			$ids = [];
			foreach ( $result as $row ) {
				if ( !in_array( $row->name, $names, true ) || isset( $ids[$row->name] ) ||
					!preg_match( '/^[1-9][0-9]{0,19}$/D', (string)$row->table_id ) ||
					!preg_match( '/^(0|[1-9][0-9]{0,19})$/D', (string)$row->space_id ) ) {
					return null;
				}
				$ids[$row->name] = [ (string)$row->table_id, (string)$row->space_id ];
			}
			ksort( $ids, SORT_STRING );
			return count( $ids ) === count( $names ) ? $ids : null;
		};
		try {
			// MediaWiki 1.43 deliberately ignores QUERY_SILENCE_ERRORS
			// for errors that invalidate its transaction state. Isolate
			// this read-only optional query in a cancelable savepoint,
			// keeping all existing table metadata/epoch locks on success.
			// A permission refusal is handled ONLY after cancellation.
			return $this->db->trxLevel() ? $this->db->doAtomicSection(
				$caller . '-read', $read, IDatabase::ATOMIC_CANCELABLE
			) : $read();
		} catch ( DBQueryError $error ) {
			// Never swallow a failed savepoint/rollback, connection loss,
			// timeout, deadlock, unexpected SQL or another caller's error.
			if ( get_class( $error ) !== DBQueryError::class || $error->fname !== $caller ||
				!in_array( (int)$error->errno, $refusals, true ) ) {
				throw $error;
			}
			return null;
		}
	}

	/**
	 * In the consuming transaction take a bounded read of every actual table
	 * to hold metadata locks until commit. Recheck exact capture and table
	 * identities after opening them. No dependency or graph-wide scan.
	 */
	private function binding( ?array &$scopeMetadata = null ): ?string {
		$scopeMetadata = null;
		if ( !$this->db->trxLevel() ) {
			throw new LogicException( 'Dependency seal binding requires a transaction' );
		}
		if ( !$this->inventory()['ready'] ) {
			return null;
		}
		foreach ( $this->tables() as $table ) {
			$this->db->newSelectQueryBuilder()->select( '1' )->from( $table )->limit( 1 )
				->caller( __METHOD__ )->fetchRow();
		}
		$inventory = $this->inventory();
		if ( !$inventory['ready'] ) {
			return null;
		}
		$source = Capture::identitySource( $this->db );
		$ids = $source === null ? null : $this->physicalIds( $this->tables(), $source );
		if ( $ids === null ) {
			return null;
		}
		$schemas = [];
		foreach ( $this->tables() as $table ) {
			$schemas[$table] = (array)$this->db->query( "SHOW CREATE TABLE $table", __METHOD__ )->fetchRow();
			if ( !$schemas[$table] ) {
				return null;
			}
		}
		$physical = [];
		foreach ( $this->tables() as $table ) {
			$identity = $ids[$this->db->getDBname() . '/' . $table];
			$physical[$table] = [ 'table_id' => $identity[0], 'space_id' => $identity[1] ];
		}
		ksort( $physical, SORT_STRING );
		$triggers = [];
		foreach ( $inventory['observed'] as $name => $entry ) {
			// A trigger dropped/recreated around an unobserved write
			// must not inherit the previous publication. If creation
			// metadata is unavailable, the normal planner still works,
			// but the short-lived scoped publication is not available.
			if ( !is_string( $entry['created_at'] ?? null ) || $entry['created_at'] === '' ) {
				$triggers = null;
				break;
			}
			$triggers[$name] = array_intersect_key( $entry, array_flip( [
				'created_at', 'definer', 'sql_mode', 'client_charset',
				'connection_collation', 'database_collation',
			] ) );
			ksort( $triggers[$name], SORT_STRING );
		}
		if ( $triggers !== null ) {
			$scopeMetadata = [ 'physical' => $physical, 'triggers' => $triggers,
				'identity_review' => $source['review'] ];
		}
		return hash( 'sha256', serialize( [
			$this->contract, $this->owner, $source['review'], $ids, $schemas, $inventory['observed'],
		] ) );
	}

	private function row( bool $lock ): ?array {
		$query = $this->db->newSelectQueryBuilder()->select( '*' )->from( Capture::TABLE )
			->limit( 2 )->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		$rows = iterator_to_array( $query->fetchResultSet(), false );
		if ( count( $rows ) !== 1 || (int)$rows[0]->wds_id !== 1 ) {
			return null;
		}
		$row = $rows[0];
		// Treat integral fields as canonical decimal strings before casting,
		// and reserve the terminal integer so a proof cannot wrap.
		$out = [];
		foreach ( [ 'revision', 'verified_revision', 'epoch', 'rows' ] as $field ) {
			$value = (string)$row->{'wds_' . $field};
			if ( !preg_match( '/^(0|[1-9][0-9]*)$/D', $value ) ||
				(string)(int)$value !== $value || (int)$value >= PHP_INT_MAX ) {
				return null;
			}
			$out[$field] = (int)$value;
		}
		if ( $out['revision'] < 1 || $out['verified_revision'] > $out['revision'] ||
			$out['rows'] > 300000 || !is_string( $row->wds_binding ) ||
			( $row->wds_binding !== '' && !preg_match( '/^[0-9a-f]{64}$/D', $row->wds_binding ) ) ) {
			return null;
		}
		return $out + [ 'binding' => $row->wds_binding ];
	}

	private function generation( int $epoch, bool $lock ): ?int {
		$query = $this->db->newSelectQueryBuilder()->select( [ 'wdg_id', 'wdg_epoch', 'wdg_rows' ] )
			->from( ArgumentGraphDependencyIndex::GENERATION )->limit( 2 )->caller( __METHOD__ );
		$build = $this->db->newSelectQueryBuilder()->select( 'wdb_id' )
			->from( ArgumentGraphDependencyIndex::BUILD )->limit( 1 )->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
			$build->forUpdate();
		}
		$rows = iterator_to_array( $query->fetchResultSet(), false );
		if ( count( $rows ) !== 1 || (int)$rows[0]->wdg_id !== 1 ||
			(int)$rows[0]->wdg_epoch !== $epoch || $build->fetchField() !== false ) {
			return null;
		}
		$count = (int)$rows[0]->wdg_rows;
		return $count >= 0 && $count <= 300000 ? $count : null;
	}

	/**
	 * A retained generation, or an audit of already retained rows, may be
	 * independently recertified. Never adopt a partial fill/discard or
	 * conflicting controls. Read the entire singleton control, not a cursor
	 * count that could have been credited before an unobserved mutation.
	 */
	private function retainedControl( int $epoch, bool $lock ): ?array {
		$controls = [];
		foreach ( [
			'generation' => ArgumentGraphDependencyIndex::GENERATION,
			'build' => ArgumentGraphDependencyIndex::BUILD,
		] as $kind => $table ) {
			$query = $this->db->newSelectQueryBuilder()->select( '*' )->from( $table )
				->limit( 2 )->caller( __METHOD__ );
			if ( $lock ) {
				$query->forUpdate();
			}
			$rows = iterator_to_array( $query->fetchResultSet(), false );
			if ( count( $rows ) > 1 ) {
				return null;
			}
			if ( $rows ) {
				$controls[$kind] = $rows[0];
			}
		}
		if ( count( $controls ) !== 1 ) {
			return null;
		}
		$kind = array_key_first( $controls );
		$row = $controls[$kind];
		$prefix = $kind === 'generation' ? 'wdg_' : 'wdb_';
		$fields = [ 'id', 'epoch', 'rows' ];
		if ( $kind === 'build' ) {
			$fields = [ ...$fields, 'after', 'through', 'checked' ];
		}
		$result = [ 'kind' => $kind ];
		foreach ( $fields as $field ) {
			$value = (string)$row->{ $prefix . $field };
			if ( !preg_match( '/^(0|[1-9][0-9]*)$/D', $value ) ||
				(string)(int)$value !== $value || (int)$value >= PHP_INT_MAX ) {
				return null;
			}
			$result[$field] = (int)$value;
		}
		if ( $result['id'] !== 1 || $result['epoch'] < 1 || $result['epoch'] > $epoch ||
			$result['rows'] > 300000 ) {
			return null;
		}
		if ( $kind === 'build' ) {
			$result['phase'] = $row->wdb_phase;
			if ( !in_array( $result['phase'], [ 'audit', 'audit-failed' ], true ) ||
				$result['after'] > $result['through'] || $result['through'] > 4294967295 ||
				$result['checked'] > $result['rows'] ) {
				return null;
			}
		}
		return $result;
	}

	/**
	 * The full exact audit already matched these bytes. With the epoch,
	 * revision and control locked, replace ONLY obsolete control metadata.
	 * The mutation triggers must account for each control write. No index
	 * dependency row is changed, and no global reader seal is published.
	 */
	private function adoptRetainedControl( array $control, array $row, int $epoch, int $count ): array {
		$oldCount = $control['rows'];
		if ( $control['kind'] === 'generation' && $control['epoch'] === $epoch && $oldCount === $count ) {
			return $row;
		}
		if ( $control['kind'] === 'generation' ) {
			$this->db->update( ArgumentGraphDependencyIndex::GENERATION,
				[ 'wdg_epoch' => $epoch, 'wdg_rows' => $count ],
				[ 'wdg_id' => 1, 'wdg_epoch' => $control['epoch'], 'wdg_rows' => $oldCount ],
				__METHOD__ );
			if ( $this->db->affectedRows() !== 1 ) {
				throw new RuntimeException( 'Retained generation changed during adoption' );
			}
			$writes = 1;
		} else {
			$this->db->delete( ArgumentGraphDependencyIndex::BUILD,
				[ 'wdb_id' => 1, 'wdb_epoch' => $control['epoch'], 'wdb_phase' => $control['phase'],
					'wdb_after' => $control['after'], 'wdb_through' => $control['through'],
					'wdb_rows' => $oldCount, 'wdb_checked' => $control['checked'] ], __METHOD__ );
			if ( $this->db->affectedRows() !== 1 ) {
				throw new RuntimeException( 'Retained audit changed during adoption' );
			}
			$this->db->insert( ArgumentGraphDependencyIndex::GENERATION,
				[ 'wdg_id' => 1, 'wdg_epoch' => $epoch, 'wdg_rows' => $count ], __METHOD__ );
			$writes = 2;
		}
		$fresh = $this->row( true );
		if ( $fresh === null || $row['revision'] >= PHP_INT_MAX - $writes ||
			$fresh !== array_replace( $row, [ 'revision' => $row['revision'] + $writes ] ) ||
			$this->generation( $epoch, true ) !== $count ) {
			throw new RuntimeException( 'Retained adoption mutation revision mismatch' );
		}
		return $fresh;
	}

	private static function matches( ?array $row, ?string $binding, int $epoch, ?int $count ): bool {
		return $row !== null && $binding !== null && $count !== null && $epoch > 0 &&
			$row['revision'] === $row['verified_revision'] && $row['epoch'] === $epoch &&
			$row['rows'] === $count && hash_equals( $row['binding'], $binding );
	}

	/** Caller holds the revision row lock and has checked the exact witness. */
	private function stamp( array $row, string $binding, int $epoch, int $count ): array {
		$expected = [ 'verified_revision' => $row['revision'], 'epoch' => $epoch,
			'rows' => $count, 'binding' => $binding ];
		if ( array_intersect_key( $row, $expected ) !== $expected ) {
			$this->db->update( Capture::TABLE, [
				'wds_verified_revision' => $row['revision'], 'wds_epoch' => $epoch,
				'wds_rows' => $count, 'wds_binding' => $binding,
			], [ 'wds_id' => 1, 'wds_revision' => $row['revision'] ], __METHOD__ );
			if ( $this->db->affectedRows() !== 1 ) {
				throw new RuntimeException( 'Dependency seal revision changed while locked' );
			}
		}
		return array_replace( $row, $expected );
	}

	/** Explicit DDL only. Never adopts retained rows or rebuilds an index. */
	public function install( callable $ddl, callable $commit ): array {
		$inventory = $this->inventory();
		if ( $inventory['conflict'] ) {
			throw new RuntimeException( 'Conflicting dependency seal schema' );
		}
		$source = Capture::identitySource( $this->db );
		if ( $source === null || $this->physicalIds( array_values( Capture::WATCHED ), $source ) === null ) {
			$commit();
			return [ 'status' => 'unavailable', 'reason' => 'physical-identity-unavailable' ];
		}
		if ( $inventory['storage'] === 'absent' ) {
			$ddl( 'CREATE TABLE ' . Capture::TABLE . ' (
				wds_id INT UNSIGNED NOT NULL,
				wds_revision BIGINT UNSIGNED NOT NULL,
				wds_verified_revision BIGINT UNSIGNED NOT NULL,
				wds_epoch BIGINT UNSIGNED NOT NULL,
				wds_rows INT UNSIGNED NOT NULL,
				wds_binding VARBINARY(64) NOT NULL,
				PRIMARY KEY (wds_id)
			) ENGINE=InnoDB COMMENT=' . $this->db->addQuotes( $this->owner ) );
			$inventory = $this->inventory();
		}
		if ( $inventory['conflict'] || $inventory['storage'] !== 'owned' ) {
			throw new RuntimeException( 'Dependency seal storage installation mismatch' );
		}
		if ( $this->row( false ) === null ) {
			if ( $inventory['observed'] || $this->db->newSelectQueryBuilder()->select( '1' )
				->from( Capture::TABLE )->limit( 1 )->caller( __METHOD__ )->fetchRow() ) {
				throw new RuntimeException( 'Missing or invalid dependency seal revision row' );
			}
			$this->db->insert( Capture::TABLE, [
				'wds_id' => 1, 'wds_revision' => 1, 'wds_verified_revision' => 0,
				'wds_epoch' => 0, 'wds_rows' => 0, 'wds_binding' => '',
			], __METHOD__ );
		}
		if ( $inventory['missing'] ) {
			// Partial installation/resume must never preserve old trust.
			$this->db->query( 'UPDATE ' . Capture::TABLE . " SET wds_revision=wds_revision+1,
				wds_verified_revision=0,wds_epoch=0,wds_rows=0,wds_binding='' WHERE wds_id=1", __METHOD__ );
			if ( $this->db->affectedRows() !== 1 ) {
				throw new RuntimeException( 'Dependency seal initialization mismatch' );
			}
		}
		$commit();
		foreach ( $inventory['missing'] as $name => $definition ) {
			$ddl( GraphSqlCapture::statement( $name, $definition ) );
		}
		$inventory = $this->inventory();
		$commit();
		if ( !$inventory['ready'] ) {
			throw new RuntimeException( 'Dependency seal trigger installation incomplete' );
		}
		return [ 'status' => 'installed', 'reason' => null ];
	}

	/** Only exact owned triggers are removed, then the optional counter. */
	public function rollback( callable $ddl, callable $commit ): array {
		$inventory = $this->inventory();
		if ( $inventory['conflict'] ) {
			throw new RuntimeException( 'Conflicting dependency seal schema; no rollback permitted' );
		}
		$commit();
		foreach ( array_keys( $inventory['observed'] ) as $name ) {
			$ddl( "DROP TRIGGER $name" );
		}
		$inventory = $this->inventory();
		if ( $inventory['conflict'] || $inventory['observed'] ) {
			throw new RuntimeException( 'Dependency seal trigger rollback incomplete' );
		}
		if ( $inventory['storage'] === 'owned' ) {
			$ddl( 'DROP TABLE ' . Capture::TABLE );
		}
		$commit();
		return [ 'status' => 'removed', 'reason' => null ];
	}

	/** Adopt exact retained rows once, in a consistent snapshot. */
	public function auditAndSeal( bool $automatic = false, bool $recover = false ): array {
		if ( $recover && !$automatic ) {
			throw new InvalidArgumentException( 'Recovery is an idle reviewed maintenance operation' );
		}
		return $this->db->doAtomicSection( __METHOD__, function () use ( $automatic, $recover ): array {
			$binding = $this->binding();
			if ( $binding === null ) {
				return [ 'status' => 'unavailable', 'reason' => 'seal-metadata-unavailable' ];
			}
			$epoch = Journal::epoch( $this->db );
			$row = $this->row( false );
			$control = $this->retainedControl( $epoch, false );
			if ( $row === null || $control === null ) {
				return [ 'status' => 'unavailable', 'reason' => 'seal-generation-unavailable' ];
			}
			$count = $control['rows'];
			$current = $control['kind'] === 'generation' && $control['epoch'] === $epoch;
			if ( $automatic && $current && self::matches( $row, $binding, $epoch, $count ) ) {
				return [ 'status' => 'sealed', 'reason' => null, 'rows' => $count ];
			}
			if ( $automatic && self::parked( $row, $binding ) ) {
				return [ 'status' => 'unavailable', 'reason' => 'seal-audit-parked' ];
			}
			$audit = $recover ? ArgumentGraphDependencyIndex::auditForRecovery( $this->db ) :
				ArgumentGraphDependencyIndex::audit( $this->db );
			if ( $recover && Journal::lockCleanEpoch( $this->db, $epoch ) !== 'locked' ) {
				return [ 'status' => 'unavailable', 'reason' => 'seal-recovery-baseline-superseded' ];
			}
			if ( Journal::epoch( $this->db, true ) !== $epoch || $this->row( true ) !== $row ||
				$this->retainedControl( $epoch, true ) !== $control ) {
				return [ 'status' => 'unavailable', 'reason' => 'seal-audit-superseded' ];
			}
			$repaired = null;
			$mismatch = $audit['status'] !== 'matching' || $audit['actual'] !== $count;
			if ( $recover && $mismatch && in_array( $audit['status'], [ 'matching', 'different' ], true ) ) {
				// Native dirty ranges and epoch are locked. Also read the
				// CURRENT checkpoint (not the older RR snapshot). No
				// recovery when reader authority has been revoked/expired.
				$fence = $this->db->newSelectQueryBuilder()
					->select( [ 'wagc_checkpoint', 'wagc_contract', 'wagc_valid_until' ] )
					->from( Journal::TABLE )->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
					->forUpdate()->caller( __METHOD__ )->fetchRow();
				if ( !$fence || (int)$fence->wagc_checkpoint !== $epoch ||
					$fence->wagc_contract !== $this->contract || (int)$fence->wagc_valid_until <= time() ) {
					return [ 'status' => 'unavailable', 'reason' => 'seal-recovery-baseline-superseded' ];
				}
				$repaired = ArgumentGraphDependencyIndex::applyAuditedDelta( $this->db, $audit );
				if ( $repaired !== null ) {
					$writes = $repaired['inserted'] + $repaired['deleted'];
					$fresh = $this->row( true );
					if ( $fresh === null || $row['revision'] >= PHP_INT_MAX - $writes ||
						$fresh !== array_replace( $row, [ 'revision' => $row['revision'] + $writes ] ) ) {
						throw new RuntimeException( 'Dependency recovery mutation revision mismatch' );
					}
					$row = $fresh;
					$count = $audit['expected'];
				}
			}
			if ( $mismatch && $repaired === null ) {
				// Record a refusal for these exact bytes/revision, NEVER a
				// proof. Epoch zero also revokes a previously valid stamp.
				// Do not repeat the same failed audit every idle minute.
				$this->stamp( $row, $binding, 0, $count );
				return [ 'status' => 'unavailable', 'reason' => $recover &&
					in_array( $audit['status'], [ 'matching', 'different' ], true ) ?
						'seal-recovery-budget-or-shape' : 'seal-audit-mismatch' ] +
					array_intersect_key( $audit, array_flip( [ 'expected', 'actual', 'missing', 'extra' ] ) );
			}
			$row = $this->adoptRetainedControl( $control, $row, $epoch, $count );
			$this->stamp( $row, $binding, $epoch, $count );
			return [ 'status' => 'sealed', 'reason' => null, 'rows' => $count,
				'adopted_control' => $current && $control['rows'] === $count ? null : $control['kind'],
				'recovery' => $repaired ];
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	private static function parked( ?array $row, ?string $binding ): bool {
		return $row !== null && $binding !== null && $row['epoch'] === 0 &&
			$row['revision'] === $row['verified_revision'] && hash_equals( $row['binding'], $binding );
	}

	public function status(): array {
		$inventory = $this->inventory();
		$ready = $inventory['ready'];
		$state = [ 'planner_current' => false, 'audit_parked' => false, 'binding_available' => false,
			'retained_candidate' => false ];
		if ( $ready ) {
			$state = $this->db->doAtomicSection( __METHOD__, function (): array {
				$binding = $this->binding();
				$epoch = Journal::epoch( $this->db );
				$row = $this->row( false );
				$control = $this->retainedControl( $epoch, false );
				$count = $control !== null && $control['kind'] === 'generation' && $control['epoch'] === $epoch ?
					$control['rows'] : null;
				return [
					'planner_current' => self::matches( $row, $binding, $epoch, $count ),
					'audit_parked' => self::parked( $row, $binding ),
					'binding_available' => $binding !== null,
					'retained_candidate' => $row !== null && $control !== null,
				];
			}, IDatabase::ATOMIC_CANCELABLE );
		}
		return [ 'storage' => $inventory['storage'], 'ready' => $ready, 'conflict' => $inventory['conflict'],
			'matched_triggers' => count( $inventory['observed'] ) ] + $state;
	}

	/** Actual maintenance planner; null means use the ordinary scan. */
	public function plan( IDatabase $db, int $epoch, array $changes ): ?array {
		$this->resetPlan();
		if ( !$this->sameConnection( $db ) ) {
			return null;
		}
		$binding = $this->binding( $scopeMetadata );
		if ( $binding === null ) {
			return null;
		}
		$row = $this->row( false );
		if ( !self::matches( $row, $binding, $epoch, $this->generation( $epoch, false ) ) ) {
			return null;
		}
		$indexed = ArgumentGraphDependencyIndex::lookupUnverified( $db, $changes );
		if ( $indexed['status'] !== 'candidate' || !$indexed['sources'] ) {
			return null;
		}
		$this->planned = $row;
		$this->plannedScopeMetadata = $scopeMetadata;
		return [ 'mode' => 'targeted', 'reason' => 'verified-index', 'sources' => $indexed['sources'],
			'scanned' => [ 'states' => 0, 'edges' => 0, 'redirect_traces' => 0 ],
			'matched_rows' => $indexed['matched_rows'] ];
	}

	/** Called under the real graph epoch lock BEFORE any chunk write. */
	public function lockPlanned( IDatabase $db, int $epoch ): bool {
		$this->locked = false;
		if ( !$this->sameConnection( $db ) || $this->planned === null ||
			Journal::epoch( $db, true ) !== $epoch ) {
			return false;
		}
		$binding = $this->binding();
		if ( $binding === null ) {
			return false;
		}
		$row = $this->row( true );
		$this->locked = $row === $this->planned &&
			self::matches( $row, $binding, $epoch, $this->generation( $epoch, true ) );
		return $this->locked;
	}

	/** Carry trust only through actual independently verified indexed writes. */
	public function finish( IDatabase $db, int $before, int $after, bool $synchronized ): void {
		$planned = $this->planned;
		$this->planned = null;
		$locked = $this->locked;
		$this->locked = false;
		if ( !$locked || !$synchronized ) {
			$this->plannedScopeMetadata = null;
			return;
		}
		if ( !$this->sameConnection( $db ) || $planned === null ||
			$planned['epoch'] !== $before || $after <= $before || Journal::epoch( $db, true ) !== $after ) {
			throw new RuntimeException( 'Dependency seal writer boundary mismatch' );
		}
		$row = $this->row( true );
		$count = $this->generation( $after, true );
		if ( $row === null || $count === null || $row['revision'] <= $planned['revision'] ||
			$row['verified_revision'] !== $planned['verified_revision'] || $row['epoch'] !== $before ||
			$row['rows'] !== $planned['rows'] || $row['binding'] !== $planned['binding'] ) {
			throw new RuntimeException( 'Dependency seal writer revision mismatch' );
		}
		$this->planned = $this->stamp( $row, $planned['binding'], $after, $count );
	}
}
