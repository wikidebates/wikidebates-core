<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard as Capture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

require_once __DIR__ . '/ArgumentGraphDependencyIndex.php';
require_once __DIR__ . '/ArgumentGraphDependencySeal.php';

/**
 * Versioned, separate MariaDB observation schema. Optional publication
 * storage is installed explicitly, never by ordinary maintenance.
 * Caller must hold the existing graph campaign lock and its reviewed
 * installation/runtime guard. Only the explicit reviewed CLI enables actions.
 */
final class ArgumentGraphDependencyObservationInstallation {
	public const FORMAT = 'dependency-observation-v1';
	private const TABLES = [
		'index' => ArgumentGraphDependencyIndex::TABLE,
		'generation' => ArgumentGraphDependencyIndex::GENERATION,
		'build' => ArgumentGraphDependencyIndex::BUILD,
	];
	private const COLUMNS = [
		'index' => [ 'wdi_source' => 'int unsigned', 'wdi_namespace' => 'int',
			'wdi_title' => 'varbinary(255)', 'wdi_page' => 'int unsigned', 'wdi_reason' => 'varbinary(32)' ],
		'generation' => [ 'wdg_id' => 'int unsigned', 'wdg_epoch' => 'bigint unsigned', 'wdg_rows' => 'int unsigned' ],
		'build' => [ 'wdb_id' => 'int unsigned', 'wdb_epoch' => 'bigint unsigned', 'wdb_phase' => 'varbinary(16)',
			'wdb_after' => 'int unsigned', 'wdb_through' => 'int unsigned', 'wdb_rows' => 'int unsigned',
			'wdb_checked' => 'int unsigned' ],
		'scope' => [ 'wsp_id' => 'int unsigned', 'wsp_nonce' => 'varbinary(32)',
			'wsp_digest' => 'varbinary(64)', 'wsp_until' => 'bigint unsigned', 'wsp_payload' => 'mediumblob' ],
	];
	private const KEYS = [
		'index' => [ 'PRIMARY' => [ 'wdi_source', 'wdi_namespace', 'wdi_title', 'wdi_page', 'wdi_reason' ],
			'wdi_id' => [ 'wdi_page', 'wdi_source' ], 'wdi_name' => [ 'wdi_namespace', 'wdi_title', 'wdi_source' ] ],
		'generation' => [ 'PRIMARY' => [ 'wdg_id' ] ],
		'build' => [ 'PRIMARY' => [ 'wdb_id' ] ],
		'scope' => [ 'PRIMARY' => [ 'wsp_id' ] ],
	];
	private readonly GraphInstallation $base;
	private readonly string $owner;
	private readonly string $sealOwner;
	private readonly string $scopeOwner;
	private readonly ArgumentGraphDependencySeal $seal;

	public function __construct( private readonly IDatabase $db, string $token,
		private readonly string $expectedDatabase, private readonly string $contract ) {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' ||
			!preg_match( '/^[0-9a-f]{32}$/D', $token ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $expectedDatabase ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			throw new InvalidArgumentException( 'Invalid dependency observation installation binding' );
		}
		$this->base = new GraphInstallation( $db, $token );
		$this->owner = 'wikidebates-' . self::FORMAT . ':' . $token;
		$this->sealOwner = Capture::owner( $token );
		$this->scopeOwner = 'wikidebates-dependency-scope-v1:' . $token;
		$this->seal = new ArgumentGraphDependencySeal( $db, $token, $contract );
		foreach ( [ ...array_values( self::TABLES ), Publication::TABLE ] as $table ) {
			if ( $db->tableName( $table, 'raw' ) !== $table ) {
				throw new RuntimeException( 'Unsupported dependency observation table mapping' );
			}
		}
	}

	public function plannerSeal(): ArgumentGraphDependencySeal {
		return $this->seal;
	}

	/** The producer consumes the same private reviewed installation. */
	public function reviewedContract(): string {
		return $this->contract;
	}

	/**
	 * A table name alone is not authority. Require the exact owned
	 * singleton schema, the native lock/contract, and no foreign rows.
	 * This method is for the private producer; never a web DDL path.
	 */
	public function scopedPublicationReady(): bool {
		$this->guard();
		$status = $this->publicationStorage();
		$this->commit();
		return $status === 'owned';
	}

	private function publicationStorage(): string {
		$name = $this->db->addQuotes( Publication::TABLE );
		$row = $this->db->query( "SELECT TABLE_TYPE AS kind, ENGINE AS engine, TABLE_COMMENT AS owner
			FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name",
			__METHOD__ )->fetchObject();
		if ( !$row ) {
			return 'absent';
		}
		if ( $row->kind !== 'BASE TABLE' || strtoupper( $row->engine ?? '' ) !== 'INNODB' ||
			$row->owner !== $this->scopeOwner || !$this->shapeMatches( 'scope', $name ) ) {
			return 'conflict';
		}
		$foreign = $this->db->newSelectQueryBuilder()->select( 'wsp_id' )->from( Publication::TABLE )
			->where( 'wsp_id<>1' )->limit( 1 )->caller( __METHOD__ )->fetchField();
		return $foreign === false ? 'owned' : 'conflict';
	}

	private function scopeLifecycle( string $action ): array {
		$status = $this->publicationStorage();
		$this->commit();
		if ( $status === 'conflict' ) {
			throw new RuntimeException( 'Conflicting scoped publication schema; no DDL permitted' );
		}
		if ( $action === 'scope-install' ) {
			if ( !$this->seal->status()['ready'] ) {
				$this->commit();
				return [ 'status' => 'unavailable', 'reason' => 'dependency-seal-not-installed' ];
			}
			$this->commit();
			if ( $status === 'absent' ) {
				$this->ddl( 'CREATE TABLE ' . Publication::TABLE . ' (
					wsp_id INT UNSIGNED NOT NULL,
					wsp_nonce VARBINARY(32) NOT NULL,
					wsp_digest VARBINARY(64) NOT NULL,
					wsp_until BIGINT UNSIGNED NOT NULL,
					wsp_payload MEDIUMBLOB NOT NULL,
					PRIMARY KEY (wsp_id)
				) ENGINE=InnoDB COMMENT=' . $this->db->addQuotes( $this->scopeOwner ) );
			}
			if ( $this->publicationStorage() !== 'owned' ) {
				throw new RuntimeException( 'Scoped publication installation mismatch' );
			}
			$this->commit();
			return [ 'status' => 'installed', 'reason' => null ];
		}
		if ( $action !== 'scope-rollback' ) {
			throw new InvalidArgumentException( 'Invalid scoped publication action' );
		}
		if ( $status === 'owned' ) {
			$this->ddl( 'DROP TABLE ' . Publication::TABLE );
		}
		if ( $this->publicationStorage() !== 'absent' ) {
			throw new RuntimeException( 'Scoped publication rollback incomplete' );
		}
		$this->commit();
		return [ 'status' => 'removed', 'reason' => null ];
	}

	private function commit(): void {
		MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	}

	private function guard(): void {
		$this->base->assertLock();
		if ( $this->base->identity() !== $this->expectedDatabase ) {
			throw new RuntimeException( 'Dependency observation database mismatch' );
		}
		$this->base->verifyInstalled( $this->contract );
		$this->commit();
	}

	/**
	 * Check exact owned storage, column and index shape before any DDL.
	 * A similar-looking or partially conflicting table is never adopted.
	 * The explicit owner comment survives interruption after CREATE.
	 * No raw metadata, database names or SQL are returned.
	 */
	private function inventory(): array {
		$present = [];
		$conflicts = [];
		foreach ( self::TABLES as $key => $table ) {
			$name = $this->db->addQuotes( $table );
			$row = $this->db->query( "SELECT TABLE_TYPE AS kind, ENGINE AS engine, TABLE_COMMENT AS owner
				FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name",
				__METHOD__ )->fetchObject();
			if ( !$row ) {
				continue;
			}
			$present[] = $key;
			if ( $row->kind !== 'BASE TABLE' || strtoupper( $row->engine ?? '' ) !== 'INNODB' ||
				$row->owner !== $this->owner || !$this->shapeMatches( $key, $name ) ) {
				$conflicts[] = $key;
			}
		}
		return [ 'format' => self::FORMAT, 'present' => $present, 'conflicts' => $conflicts,
			'ready' => count( $present ) === count( self::TABLES ) && !$conflicts,
			'authoritative' => false, 'readers_enabled' => false ];
	}

	private function shapeMatches( string $key, string $name ): bool {
		$columns = [];
		foreach ( $this->db->query( "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type,
			IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value, EXTRA AS extra
			FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name
			ORDER BY ORDINAL_POSITION", __METHOD__ ) as $row ) {
			if ( $row->nullable !== 'NO' || $row->default_value !== null || $row->extra !== '' ) {
				return false;
			}
			// MariaDB display widths are not a storage-type difference.
			$columns[$row->name] = preg_replace( '/\\b(int|bigint)\\([0-9]+\\)/', '$1', strtolower( $row->type ) );
		}
		if ( $columns !== self::COLUMNS[$key] ) {
			return false;
		}
		$keys = [];
		foreach ( $this->db->query( "SELECT INDEX_NAME AS name, COLUMN_NAME AS column_name,
			SEQ_IN_INDEX AS sequence_no, NON_UNIQUE AS non_unique, INDEX_TYPE AS index_type,
			SUB_PART AS prefix_length, COLLATION AS direction
			FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name
			ORDER BY INDEX_NAME, SEQ_IN_INDEX", __METHOD__ ) as $row ) {
			if ( (int)$row->non_unique !== ( $row->name === 'PRIMARY' ? 0 : 1 ) ||
				strtoupper( $row->index_type ) !== 'BTREE' || $row->prefix_length !== null ||
				$row->direction !== 'A' || (int)$row->sequence_no !== count( $keys[$row->name] ?? [] ) + 1 ) {
				return false;
			}
			$keys[$row->name][] = $row->column_name;
		}
		ksort( $keys, SORT_STRING );
		if ( $keys !== self::KEYS[$key] ) {
			return false;
		}
		$table = $key === 'scope' ? Publication::TABLE : self::TABLES[$key];
		$triggers = Capture::triggerRows( $this->db, [ $table ] );
		if ( $triggers ) {
			if ( Capture::storageState( $this->db, $this->sealOwner ) !== 'owned' ) {
				return false;
			}
			$definitions = Capture::definitions();
			foreach ( $triggers as $trigger => $row ) {
				if ( !isset( $definitions[$trigger] ) ||
					!Capture::matches( $row, $definitions[$trigger], $this->db->getDBname() ) ) {
					return false;
				}
			}
		}
		foreach ( [
			"SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
				AND TABLE_NAME=$name AND CONSTRAINT_TYPE<>'PRIMARY KEY' LIMIT 1",
			"SELECT 1 FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA=DATABASE()
				AND TABLE_NAME=$name AND PARTITION_NAME IS NOT NULL LIMIT 1",
		] as $sql ) {
			if ( $this->db->query( $sql, __METHOD__ )->fetchRow() ) {
				return false;
			}
		}
		return true;
	}

	private function safeInventory(): array {
		$status = $this->inventory();
		if ( $status['conflicts'] ) {
			throw new RuntimeException( 'Conflicting dependency observation schema; no DDL or build permitted' );
		}
		return $status;
	}

	private function ddl( string $sql ): void {
		$this->base->assertLock();
		$this->commit();
		if ( $this->db->trxLevel() ) {
			throw new RuntimeException( 'Dependency observation DDL requires a fresh boundary' );
		}
		$this->db->query( $sql, __METHOD__, IDatabase::QUERY_CHANGE_SCHEMA | IDatabase::QUERY_NO_RETRY );
		$this->commit();
	}

	/**
	 * One explicit read-only comparison on the reviewed MariaDB RR snapshot.
	 * Sample existing stored source identities at both ID extremes and a
	 * few distinct observed dependency roles, not randomly chosen titles.
	 * These are simulated change inputs, never journal writes. At most eight
	 * full reference scans; stop between cases if the time budget is spent.
	 * No locking reads, raw titles, source IDs, or publication authority.
	 */
	private function compare( int $epoch ): array {
		$unavailable = static fn ( string $reason ): array =>
			[ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
		if ( !$this->db->trxLevel() || Journal::epoch( $this->db ) !== $epoch ||
			!Journal::matchesFence( $this->db, $this->contract, time() ) ||
			!ArgumentGraphDependencyIndex::generationMatches( $this->db ) ) {
			return $unavailable( 'comparison-baseline-unavailable' );
		}
		$started = hrtime( true );
		$ids = [];
		foreach ( [ SelectQueryBuilder::SORT_ASC, SelectQueryBuilder::SORT_DESC ] as $direction ) {
			foreach ( $this->db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
				->orderBy( 'wagp_page', $direction )->limit( 2 )->caller( __METHOD__ )->fetchFieldValues() as $id ) {
				$ids[(int)$id] = true;
			}
		}
		if ( !$ids ) {
			return $unavailable( 'comparison-no-sources' );
		}
		$sample = ArgumentGraphDependencyIndex::expected( $this->db, array_keys( $ids ) );
		if ( $sample['status'] !== 'candidate' ) {
			return $unavailable( 'comparison-sample-unavailable' );
		}
		$identities = $roles = [];
		foreach ( $sample['rows'] as $row ) {
			$role = $row['reason'];
			if ( $row['page'] <= 0 || $row['title'] === '' ||
				( $role !== 'stored-source' && ( isset( $roles[$role] ) ||
					!in_array( $role, [ 'transclusion', 'target', 'redirect-chain' ], true ) ) ) ) {
				continue;
			}
			$identity = [ 'namespace' => $row['namespace'], 'title' => $row['title'], 'page' => $row['page'] ];
			$identities[json_encode( $identity, JSON_THROW_ON_ERROR )] = $identity;
			$roles[$role] = true;
		}
		$cases = array_map( static fn ( array $entry ): array => [ $entry ], array_values( $identities ) );
		if ( count( $identities ) > 1 ) {
			$cases[] = array_values( $identities );
		}
		if ( !$cases || count( $cases ) > 8 ) {
			return $unavailable( 'comparison-case-budget' );
		}
		$counts = [ 'cases' => 0, 'matching_cases' => 0, 'scan_us' => 0, 'index_us' => 0,
			'scanned_states' => 0, 'scanned_edges' => 0, 'matched_rows' => 0 ];
		foreach ( $cases as $i => $changes ) {
			if ( hrtime( true ) - $started > 5000000000 ) {
				return $unavailable( 'comparison-time-budget' ) + $counts;
			}
			// Alternate order to reduce systematic warm-cache bias.
			$scan = $indexed = null;
			foreach ( $i % 2 ? [ 'index', 'scan' ] : [ 'scan', 'index' ] as $method ) {
				$begin = hrtime( true );
				if ( $method === 'scan' ) {
					$scan = GraphRepairScope::plan( $this->db, $changes );
				} else {
					$indexed = ArgumentGraphDependencyIndex::lookupUnverified( $this->db, $changes );
				}
				$counts[$method . '_us'] += (int)round( ( hrtime( true ) - $begin ) / 1000 );
			}
			$counts['cases']++;
			if ( $scan['mode'] !== 'targeted' || $indexed['status'] !== 'candidate' ) {
				return $unavailable( 'comparison-scope-unavailable' ) + $counts;
			}
			$counts['scanned_states'] += $scan['scanned']['states'];
			$counts['scanned_edges'] += $scan['scanned']['edges'];
			$counts['matched_rows'] += $indexed['matched_rows'];
			if ( $scan['sources'] !== $indexed['sources'] ) {
				return [ 'status' => 'different', 'reason' => 'comparison-scope-mismatch',
					'authoritative' => false ] + $counts;
			}
			$counts['matching_cases']++;
		}
		return [ 'status' => 'matching', 'authoritative' => false ] + $counts;
	}

	/**
	 * Run one explicit bounded action under the existing campaign lock.
	 * install resumes only exact owned subsets, rollback drops only these
	 * three optional tables. Neither invokes graph installation/rollback.
	 * start/step/discard never change the journal, checkpoint or graph.
	 */
	public function runLocked( string $action, int $limit = 50, bool $periodicStep = false,
		bool $automaticSeal = false, bool $recoverSeal = false ): array {
		if ( !in_array( $action, [ 'status', 'install', 'start', 'step', 'discard', 'audit', 'compare', 'recheck', 'rollback',
			'seal-install', 'seal-audit', 'seal-recover', 'seal-rollback', 'scope-install', 'scope-rollback' ], true ) ||
			$limit < 1 || $limit > 100 || $this->db->trxLevel() || ( $periodicStep && $action !== 'step' ) ||
			( $automaticSeal && $action !== 'seal-audit' ) || ( $recoverSeal && !$automaticSeal ) ) {
			throw new InvalidArgumentException( 'Invalid dependency observation action or transaction' );
		}
		$this->guard();
		$started = hrtime( true );
		$status = $action === 'status' ? $this->inventory() : $this->safeInventory();
		$this->commit();
		if ( in_array( $action, [ 'install', 'rollback', 'seal-install', 'seal-rollback', 'scope-install', 'scope-rollback' ], true ) ) {
			$this->base->configure();
		}
		if ( $action === 'install' ) {
			// A partial creation is resumable ONLY while all surviving
			// tables are empty. A missing table beside populated rows or
			// a generation could otherwise manufacture a false match.
			if ( !$status['ready'] ) {
				foreach ( $status['present'] as $key ) {
					$table = self::TABLES[$key];
					if ( $this->db->newSelectQueryBuilder()->select( '1' )->from( $table )
						->limit( 1 )->caller( __METHOD__ )->fetchRow() ) {
						throw new RuntimeException( 'Populated partial observation schema; explicit rollback required' );
					}
				}
				$this->commit();
			}
			foreach ( self::TABLES as $key => $table ) {
				if ( in_array( $key, $status['present'], true ) ) {
					continue;
				}
				$sql = file_get_contents( dirname( __DIR__ ) .
					"/sql/mysql/argument-graph-dependency-observation-$key-v1.sql" );
				if ( !is_string( $sql ) || !str_starts_with( $sql, "CREATE TABLE /*_*/$table (" ) ||
					!str_ends_with( trim( $sql ), '/*$wgDBTableOptions*/;' ) ||
					substr_count( $sql, ';' ) !== 1 ) {
					throw new RuntimeException( 'Unexpected dependency observation DDL' );
				}
				$sql = str_replace( [ '/*_*/', '/*i*/', '/*$wgDBTableOptions*/' ],
					[ '', '', 'ENGINE=InnoDB COMMENT=' . $this->db->addQuotes( $this->owner ) ], trim( $sql ) );
				$this->ddl( rtrim( $sql, ';' ) );
				$status = $this->safeInventory();
				$this->commit();
			}
		} elseif ( $action === 'rollback' ) {
			if ( $this->publicationStorage() !== 'absent' ) {
				throw new RuntimeException( 'Remove scoped publication before observation rollback' );
			}
			if ( Capture::storageState( $this->db ) !== 'absent' ) {
				throw new RuntimeException( 'Remove dependency seal before observation rollback' );
			}
			foreach ( array_reverse( self::TABLES, true ) as $key => $table ) {
				if ( in_array( $key, $status['present'], true ) ) {
					$this->ddl( "DROP TABLE $table" );
					$status = $this->safeInventory();
					$this->commit();
				}
			}
		} elseif ( $action !== 'status' && !$status['ready'] ) {
			throw new RuntimeException( 'Complete owned dependency observation schema required' );
		}
		$detail = null;
		$comparisonEpoch = null;
		switch ( $action ) {
			case 'seal-install':
				$detail = $this->seal->install( $this->ddl( ... ), $this->commit( ... ) );
				break;
			case 'seal-audit':
				$detail = $this->seal->auditAndSeal( $automaticSeal, $recoverSeal );
				break;
			case 'seal-recover':
				// An explicit, reviewed recovery of a previously parked index.
				$detail = $this->seal->auditAndSeal( true, true, true );
				break;
			case 'scope-install':
			case 'scope-rollback':
				$detail = $this->scopeLifecycle( $action );
				break;
			case 'seal-rollback':
				if ( $this->publicationStorage() !== 'absent' ) {
					throw new RuntimeException( 'Remove scoped publication before dependency seal rollback' );
				}
				$this->commit();
				$detail = $this->seal->rollback( $this->ddl( ... ), $this->commit( ... ) );
				break;
			case 'start':
				$detail = ArgumentGraphDependencyIndex::startBackfillFixture( $this->db );
				break;
			case 'recheck':
				$detail = ArgumentGraphDependencyIndex::recheckRetainedRows( $this->db );
				break;
			case 'step':
				$detail = ArgumentGraphDependencyIndex::backfillFixtureStep( $this->db, $limit, $periodicStep );
				break;
			case 'discard':
				$detail = ArgumentGraphDependencyIndex::discardBackfillFixtureStep( $this->db );
				break;
			case 'audit':
				// Full reference observation, never used in an ordinary
				// maintenance round. Results refer to the read snapshot.
				$detail = $this->db->doAtomicSection( __METHOD__, function (): array {
					if ( !ArgumentGraphDependencyIndex::generationMatches( $this->db ) ) {
						return [ 'status' => 'unavailable', 'reason' => 'index-generation-unavailable' ];
					}
					$detail = ArgumentGraphDependencyIndex::audit( $this->db );
					if ( $detail['status'] !== 'matching' ) {
						return $detail;
					}
					$controls = iterator_to_array( $this->db->newSelectQueryBuilder()
						->select( [ 'wdg_id', 'wdg_rows' ] )->from( ArgumentGraphDependencyIndex::GENERATION )
						->limit( 2 )->caller( __METHOD__ )->fetchResultSet(), false );
					if ( count( $controls ) !== 1 || (int)$controls[0]->wdg_id !== 1 ||
						(int)$controls[0]->wdg_rows !== $detail['actual'] ) {
						$detail['status'] = 'unavailable';
						$detail['reason'] = 'index-generation-count-mismatch';
					}
					return $detail;
				}, IDatabase::ATOMIC_CANCELABLE );
				break;
			case 'compare':
				// The guard verified the MariaDB REPEATABLE-READ contract.
				// Take a fresh read snapshot; never hold dirty-range locks.
				$comparisonEpoch = Journal::epoch( $this->db );
				$this->commit();
				$detail = $this->db->doAtomicSection( __METHOD__, fn () =>
					$this->compare( $comparisonEpoch ), IDatabase::ATOMIC_CANCELABLE );
				break;
		}
		$this->commit();
		$this->guard();
		if ( $comparisonEpoch !== null && ( Journal::epoch( $this->db ) !== $comparisonEpoch ||
			!Journal::matchesFence( $this->db, $this->contract, time() ) ||
			!ArgumentGraphDependencyIndex::generationMatches( $this->db ) ) ) {
			$detail = [ 'status' => 'unavailable', 'reason' => 'comparison-superseded', 'authoritative' => false ];
		}
		$status['scope_storage'] = $this->publicationStorage();
		if ( $status['ready'] ) {
			$status['seal'] = $this->seal->status();
			$status['generation_matches_observed'] = ArgumentGraphDependencyIndex::generationMatches( $this->db );
			$status['retained_generation'] = $this->db->newSelectQueryBuilder()->select( 'wdg_id' )
				->from( ArgumentGraphDependencyIndex::GENERATION )->where( [ 'wdg_id' => 1 ] )
				->caller( __METHOD__ )->fetchField() !== false;
			$build = $this->db->newSelectQueryBuilder()->select( [
				'wdb_phase', 'wdb_epoch', 'wdb_rows', 'wdb_checked',
			] )->from( ArgumentGraphDependencyIndex::BUILD )->where( [ 'wdb_id' => 1 ] )
				->caller( __METHOD__ )->fetchRow();
			$status['build'] = $build ? [
				'phase' => $build->wdb_phase, 'epoch_matches_observed' => (int)$build->wdb_epoch === Journal::epoch( $this->db ),
				'rows' => (int)$build->wdb_rows, 'checked' => (int)$build->wdb_checked,
			] : null;
		}
		$this->commit();
		// Avoid returning cursor IDs or private normalized dependency rows.
		if ( $detail !== null ) {
			unset( $detail['after'], $detail['ids'], $detail['witness'] );
		}
		return $status + [ 'action' => $action, 'detail' => $detail,
			'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ) ];
	}
}
