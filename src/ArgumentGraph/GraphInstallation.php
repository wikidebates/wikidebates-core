<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

/**
 * Explicit CLI-only MariaDB staging installation. No runtime registration.
 * DDL commits implicitly: the owner comment identifies our tables even if
 * the process is interrupted between CREATE and its next PHP instruction.
 * Never adopt unowned tables or silently replace any trigger.
 */
final class GraphInstallation {
	private const TABLES = [
		'change' => GraphChangeJournal::TABLE,
		'page' => GraphStore::PAGES,
		'edge' => GraphStore::EDGES,
	];
	private string $lock;
	private string $owner;

	public function __construct( private readonly IDatabase $db, string $token ) {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' ||
			!preg_match( '/\A[0-9a-f]{32}\z/D', $token ) || !$db->getDBname() ) {
			throw new \InvalidArgumentException( 'Expected CLI, MariaDB and a 32-hex campaign identifier' );
		}
		$this->owner = 'wikidebates-graph-experiment:' . $token;
		$this->lock = 'wd-graph-' . substr( hash( 'sha256', $db->getDBname() ), 0, 48 );
		foreach ( array_merge( array_values( self::TABLES ), array_column( GraphSqlCapture::expected(), 'table' ) ) as $table ) {
			if ( $db->tableName( $table, 'raw' ) !== $table ) {
				throw new \RuntimeException( 'Unsupported table mapping' );
			}
		}
	}

	private function commit(): void {
		MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	}

	/** Serialize cooperating installers, rebuilders and rollback processes. */
	public function acquire(): void {
		$this->commit();
		if ( !$this->db->lock( $this->lock, __METHOD__, 0 ) ) {
			throw new \RuntimeException( 'Another graph campaign holds the database lock' );
		}
		$this->commit();
		$this->assertLock();
		$this->commit();
	}

	public function assertLock(): void {
		$row = $this->db->query( 'SELECT IS_USED_LOCK(' . $this->db->addQuotes( $this->lock ) .
			')=CONNECTION_ID() AS owned', __METHOD__, IDatabase::QUERY_NO_RETRY )->fetchObject();
		if ( !$row || (int)$row->owned !== 1 ) {
			throw new \RuntimeException( 'Graph campaign connection lock lost' );
		}
	}

	public function release( bool $abort = false ): void {
		if ( $abort ) {
			MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->rollbackPrimaryChanges( __METHOD__ );
		} else {
			$this->commit();
		}
		if ( !$this->db->unlock( $this->lock, __METHOD__ ) ) {
			throw new \RuntimeException( 'Graph campaign lock release failed' );
		}
		$this->commit();
	}

	/** Fail early rather than hold a DDL metadata lock queue indefinitely. */
	public function configure(): void {
		$this->assertLock();
		$this->commit();
		$this->db->query( 'SET SESSION lock_wait_timeout=5', __METHOD__ );
		$this->db->query( 'SET SESSION innodb_lock_wait_timeout=5', __METHOD__ );
		$this->commit();
	}

	public function identity(): string {
		return $this->databaseIdentity();
	}

	private function databaseIdentity( ?string $legacyServerVersion = null, bool $continuity = false ): string {
		$row = $this->db->query( 'SELECT DATABASE() AS db_name, @@hostname AS host_name,
			@@server_id AS server_id, VERSION() AS server_version', __METHOD__ )->fetchObject();
		if ( !$row || $row->db_name !== $this->db->getDBname() ||
			!str_contains( strtolower( $row->server_version ), 'mariadb' ) ) {
			throw new \RuntimeException( 'Unexpected selected database or server' );
		}
		if ( $continuity ) {
			// A same-site MariaDB upgrade does not change the continuity anchor.
			// A move is a separate continuity proof, not a relation edit.
			return hash( 'sha256', serialize( [ 'relation-continuity-v1',
				(string)$row->db_name, (string)$row->host_name, (string)$row->server_id ] ) );
		}
		if ( $legacyServerVersion !== null ) {
			$row->server_version = $legacyServerVersion;
		}
		return hash( 'sha256', serialize( (array)$row ) );
	}

	private function tableRows(): array {
		$quoted = implode( ',', array_map( fn ( string $name ): string => $this->db->addQuotes( $name ),
			array_values( self::TABLES ) ) );
		$rows = [];
		foreach ( $this->db->query( "SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type,
			ENGINE AS engine, TABLE_COMMENT AS table_comment FROM information_schema.TABLES
			WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($quoted)", __METHOD__ ) as $row ) {
			$rows[$row->table_name] = (array)$row;
		}
		return $rows;
	}

	/** Metadata only; do not print database name, user, raw DDL or titles. */
	public function status( ?string $legacyServerVersion = null ): array {
		$tables = $this->tableRows();
		$foreign = [];
		foreach ( $tables as $name => $row ) {
			if ( $row['table_type'] !== 'BASE TABLE' || strtoupper( $row['engine'] ?? '' ) !== 'INNODB' ||
				$row['table_comment'] !== $this->owner ) {
				$foreign[] = $name;
			}
		}
		$capture = GraphSqlCapture::inspect( $this->db, $legacyServerVersion );
		return [
			'tables' => array_keys( $tables ), 'foreign_tables' => $foreign,
			'capture' => $capture, 'database_sha256' => $this->identity(),
			'coverage_certified' => false,
		];
	}

	private function safeSubset( array $status ): void {
		$capture = $status['capture'];
		if ( $status['foreign_tables'] || !isset( $capture['missing_triggers'] ) ||
			$capture['different_triggers'] || $capture['unexpected_visible_triggers'] ||
			array_diff( $capture['missing_or_non_innodb_tables'], array_values( self::TABLES ) ) ||
			( $capture['matched_triggers'] && !in_array( GraphChangeJournal::TABLE, $status['tables'], true ) ) ) {
			throw new \RuntimeException( 'Conflicting tables, triggers or storage engines; refusing DDL' );
		}
	}

	private function preflight(): void {
		$row = $this->db->query( 'SELECT @@session.tx_isolation AS isolation_level,
			@@global.log_bin AS binary_log', __METHOD__ )->fetchObject();
		if ( !$row || strtoupper( $row->isolation_level ) !== 'REPEATABLE-READ' || (int)$row->binary_log !== 0 ) {
			throw new \RuntimeException( 'Expected REPEATABLE-READ and disabled binary log for this experiment' );
		}
		if ( count( GraphSqlCapture::expected() ) !== 21 ) {
			throw new \RuntimeException( 'Unexpected trigger contract size' );
		}
	}

	private function ddl( string $sql ): void {
		$this->assertLock();
		$this->commit();
		if ( $this->db->trxLevel() ) {
			throw new \RuntimeException( 'DDL requires an independent transaction boundary' );
		}
		$this->db->query( $sql, __METHOD__, IDatabase::QUERY_CHANGE_SCHEMA | IDatabase::QUERY_NO_RETRY );
		$this->commit();
	}

	/** Check both wikis before the first production DDL, without taking a write lock. */
	public function readiness( bool $observeReview = false, ?string $legacyServerVersion = null ): array {
		if ( $legacyServerVersion !== null && ( !$observeReview ||
			!preg_match( '/\A[ -~]{1,255}\z/D', $legacyServerVersion ) ||
			!str_contains( strtolower( $legacyServerVersion ), 'mariadb' ) ) ) {
			throw new \InvalidArgumentException( 'Expected the exact historical MariaDB version for observation only' );
		}
		$this->preflight();
		$status = $this->status( $legacyServerVersion );
		$this->safeSubset( $status );
		if ( ( $status['tables'] || $status['capture']['matched_triggers'] ) &&
			( count( $status['tables'] ) !== count( self::TABLES ) ||
				$status['capture']['status'] !== 'metadata-match' ) ) {
			throw new \RuntimeException( 'Partial installation; rollback before running' );
		}
		$review = [];
		if ( $observeReview ) {
			$review['reviewed_installation'] = null;
			if ( count( $status['tables'] ) === count( self::TABLES ) &&
				$status['capture']['status'] === 'metadata-match' ) {
				$schemas = $this->schemaDigests();
				$control = $this->controlRow();
				$epoch = GraphChangeJournal::epoch( $this->db );
				$empty = $control && $control->wagc_checkpoint === null && $control->wagc_contract === null &&
					(int)$control->wagc_valid_until === 0;
				$published = $control && (int)$control->wagc_checkpoint === $epoch &&
					is_string( $control->wagc_contract ) && preg_match( '/^[0-9a-f]{64}$/D', $control->wagc_contract ) &&
					(int)$control->wagc_valid_until > 0;
				$review += $this->relationObservation( $epoch, $legacyServerVersion );
				$review['reviewed_installation'] = [
					'schema_sha256' => $schemas,
					'capture_sha256' => $status['capture']['metadata_sha256'],
					'checkpoint_state' => $empty ? 'unsealed' : ( $published ? 'published' : 'inconsistent' ),
				];
			}
		}
		$this->commit();
		return $status + [ 'ready' => true ] + $review;
	}

	/** Only called after ownership, capture and transactional storage checks. */
	private function relationObservation( int $epoch, ?string $legacyServerVersion = null ): array {
		$schema = $this->relationSchemaDigests();
		ksort( $schema, SORT_STRING );
		$observation = [
			'relation_schema_sha256' => $schema,
			'relation_owner_sha256' => hash( 'sha256', json_encode( [
				'wikidebates-relation-owner-v1', $this->owner,
				MediaWikiServices::getInstance()->getContentLanguage()->getCode(),
			], JSON_THROW_ON_ERROR ) ),
			'relation_continuity_sha256' => $this->databaseIdentity( null, true ),
			'relation_epoch' => $epoch,
		];
		if ( $legacyServerVersion !== null ) {
			$observation['legacy_server_database_sha256'] = $this->databaseIdentity( $legacyServerVersion );
		}
		return $observation;
	}

	private function schemaDigests(): array {
		$schemas = [];
		foreach ( self::TABLES as $name ) {
			$row = (array)$this->db->query( "SHOW CREATE TABLE $name", __METHOD__ )->fetchRow();
			$schemas[$name] = hash( 'sha256', serialize( $row ) );
		}
		return $schemas;
	}

	/** Structured observation for the one-time binding migration; no authority.
	 * Ownership and InnoDB are independently checked by readiness(). Preserve
	 * column semantics and actual index/constraint definitions, not DDL text,
	 * display widths of ordinary integers, row format or physical table paths.
	 */
	private function relationSchemaDigests(): array {
		$quoted = implode( ',', array_map( fn ( string $name ): string => $this->db->addQuotes( $name ),
			array_values( self::TABLES ) ) );
		$tables = array_fill_keys( array_values( self::TABLES ), [] );
		// Same fail-closed partition policy as the existing dependency
		// observation and seal storage checks.
		if ( $this->db->query( "SELECT 1 FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA=DATABASE()
			AND TABLE_NAME IN ($quoted) AND PARTITION_NAME IS NOT NULL LIMIT 1", __METHOD__ )->fetchRow() ) {
			throw new \RuntimeException( 'Unexpected graph table partitioning' );
		}
		$queries = [
			'columns' => "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name,
				ORDINAL_POSITION AS position, COLUMN_TYPE AS column_type, DATA_TYPE AS data_type,
				IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value, EXTRA AS extra,
				CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation,
				CHARACTER_MAXIMUM_LENGTH AS char_length, CHARACTER_OCTET_LENGTH AS byte_length,
				NUMERIC_PRECISION AS numeric_precision, NUMERIC_SCALE AS numeric_scale,
				DATETIME_PRECISION AS datetime_precision, IS_GENERATED AS generated,
				GENERATION_EXPRESSION AS expression FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($quoted) ORDER BY TABLE_NAME, ORDINAL_POSITION",
			'indexes' => "SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique,
				SEQ_IN_INDEX AS position, COLUMN_NAME AS column_name, COLLATION AS collation,
				SUB_PART AS sub_part, INDEX_TYPE AS index_type, IGNORED AS ignored
				FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($quoted)
				ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
			'constraints' => "SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS constraint_name,
				CONSTRAINT_TYPE AS constraint_type FROM information_schema.TABLE_CONSTRAINTS
				WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($quoted) ORDER BY TABLE_NAME, CONSTRAINT_NAME",
		];
		foreach ( $queries as $kind => $query ) {
			foreach ( $this->db->query( $query, __METHOD__ ) as $row ) {
				$entry = (array)$row;
				$name = $entry['table_name'];
				unset( $entry['table_name'] );
				if ( !isset( $tables[$name] ) || ( $kind === 'constraints' &&
					!in_array( $entry['constraint_type'], [ 'PRIMARY KEY', 'UNIQUE' ], true ) ) ) {
					throw new \RuntimeException( 'Unexpected graph schema constraint' );
				}
				if ( $kind === 'columns' ) {
					$entry['column_type'] = preg_replace(
						'/\A(tinyint|smallint|mediumint|int|bigint)\([0-9]+\)( unsigned)?\z/D',
						'$1$2', $entry['column_type'] );
					if ( $entry['default_value'] === 'NULL' && $entry['nullable'] === 'YES' ) {
						$entry['default_value'] = null;
					}
				}
				// Rdbms/driver versions need not agree on the PHP scalar type
				// returned for a numeric information_schema column.
				$entry = array_map( static fn ( $value ) => $value === null ? null : (string)$value, $entry );
				$tables[$name][$kind][] = $entry;
			}
		}
		foreach ( $tables as $name => &$schema ) {
			if ( empty( $schema['columns'] ) || empty( $schema['indexes'] ) || empty( $schema['constraints'] ) ) {
				throw new \RuntimeException( 'Incomplete graph schema observation' );
			}
			$schema = hash( 'sha256', json_encode( [
				'wikidebates-relation-schema-v1', $name, $schema,
			], JSON_THROW_ON_ERROR ) );
		}
		unset( $schema );
		return $tables;
	}

	private function controlRow(): object|false {
		return $this->db->query( "SELECT wagc_checkpoint, wagc_contract, wagc_valid_until
			FROM wk_argument_graph_change WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0",
			__METHOD__ )->fetchObject();
	}

	/**
	 * Start only from an entirely absent installation. A partial owned
	 * installation can be rolled back, but is never used for staging.
	 */
	public function install(): array {
		$this->assertLock();
		$this->preflight();
		$status = $this->status();
		$this->safeSubset( $status );
		if ( $status['tables'] || $status['capture']['matched_triggers'] ) {
			throw new \RuntimeException( 'Installation already exists or is partial; use resume or rollback' );
		}
		$this->commit();
		try {
			foreach ( self::TABLES as $suffix => $name ) {
				$file = dirname( __DIR__, 2 ) . "/sql/mysql/argument-graph-$suffix.sql";
				$sql = file_get_contents( $file );
				if ( !is_string( $sql ) || !str_starts_with( $sql, "CREATE TABLE /*_*/$name (" ) ||
					!str_ends_with( trim( $sql ), '/*$wgDBTableOptions*/;' ) ) {
					throw new \RuntimeException( 'Unexpected graph DDL source' );
				}
				$sql = str_replace( [ '/*_*/', '/*i*/', '/*$wgDBTableOptions*/' ],
					[ '', '', 'ENGINE=InnoDB COMMENT=' . $this->db->addQuotes( $this->owner ) ], trim( $sql ) );
				$this->ddl( rtrim( $sql, ';' ) );
			}
			GraphChangeJournal::initialize( $this->db );
			$this->commit();
			foreach ( GraphSqlCapture::expected() as $name => $definition ) {
				$this->ddl( GraphSqlCapture::statement( $name, $definition ) );
			}
			return $this->verifyInstalled();
		} catch ( \Throwable $error ) {
			// DDL cannot be rolled back transactionally. Attempt only the
			// guarded inverse operations, retaining the original exception.
			try {
				MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->rollbackPrimaryChanges( __METHOD__ );
				$this->rollback();
			} catch ( \Throwable $cleanup ) {
				throw new \RuntimeException( 'Install failed; guarded cleanup failed: ' . get_class( $cleanup ) .
					'; use explicit rollback before retrying', 0, $error );
			}
			throw $error;
		}
	}

	public function verifyInstalled( ?string $experimentalContract = null, ?string $previousContract = null,
		bool $observeRelation = false, ?string $legacyServerVersion = null ): array {
		if ( ( $experimentalContract !== null && !preg_match( '/^[0-9a-f]{64}$/D', $experimentalContract ) ) ||
			( $previousContract !== null && ( $experimentalContract === null || $previousContract === $experimentalContract ||
				!preg_match( '/^[0-9a-f]{64}$/D', $previousContract ) ) ) ) {
			throw new \InvalidArgumentException( 'Invalid expected checkpoint contract pair' );
		}
		if ( $legacyServerVersion !== null && ( !$observeRelation ||
			!preg_match( '/\A[ -~]{1,255}\z/D', $legacyServerVersion ) ||
			!str_contains( strtolower( $legacyServerVersion ), 'mariadb' ) ) ) {
			throw new \InvalidArgumentException( 'Expected the exact historical MariaDB version for observation only' );
		}
		$this->assertLock();
		$this->preflight();
		$status = $this->status( $legacyServerVersion );
		$this->safeSubset( $status );
		if ( count( $status['tables'] ) !== count( self::TABLES ) ||
			$status['capture']['status'] !== 'metadata-match' ) {
			throw new \RuntimeException( 'Incomplete graph installation; no staging allowed' );
		}
		$schemas = $this->schemaDigests();
		$epoch = GraphChangeJournal::epoch( $this->db );
		$control = $this->controlRow();
		$empty = $control && $control->wagc_checkpoint === null && $control->wagc_contract === null &&
			(int)$control->wagc_valid_until === 0;
		$owned = $control && $experimentalContract !== null && $control->wagc_contract !== null &&
			in_array( $control->wagc_contract, [ $experimentalContract, $previousContract ], true ) &&
			(int)$control->wagc_checkpoint === $epoch && (int)$control->wagc_valid_until > 0;
		if ( !$empty && !$owned ) {
			throw new \RuntimeException( 'Unexpected published checkpoint; experimental campaign refused' );
		}
		$relation = $observeRelation ? $this->relationObservation( $epoch, $legacyServerVersion ) : [];
		$this->commit();
		return $status + [ 'schema_sha256' => $schemas, 'epoch' => $epoch,
			'checkpoint_state' => $empty ? 'unsealed' : 'published' ] + $relation;
	}

	/** One explicitly reviewed, in-place upgrade. No graph rows are written. */
	public function upgradeTouchCapture( string $contract, string $reviewedDigest ): array {
		$before = $this->verifyInstalled( $contract );
		if ( !GraphSqlCapture::matchesBinding( $before['capture'], $reviewedDigest ) ) {
			throw new \RuntimeException( 'Touch capture upgrade requires the reviewed predecessor' );
		}
		if ( $before['capture']['touch_aware'] ) {
			return [ 'status' => 'already-current', 'capture' => $before['capture'] ];
		}
		$this->replaceCaptureTrigger( 'wd_graph_lab_page_update' );
		$after = $this->verifyInstalled( $contract );
		if ( !$after['capture']['touch_aware'] ||
			$after['capture']['previous_touch_capture_sha256'] !== $before['capture']['metadata_sha256'] ||
			$after['schema_sha256'] !== $before['schema_sha256'] ) {
			throw new \RuntimeException( 'Capture upgrade metadata differs; no further writes authorized' );
		}
		return [ 'status' => 'upgraded', 'capture' => $after['capture'] ];
	}

	/** Replace only recognized predecessors, resuming after any completed atomic DDL. */
	public function upgradeRelationCapture( string $contract, string $relationDigest ): array {
		$before = $this->verifyInstalled( $contract );
		$after = $before;
		$pending = $before['capture']['quarantine_upgrades'];
		if ( $before['capture']['relation_metadata_sha256'] !== $relationDigest ) {
			throw new \RuntimeException( 'Reviewed relation capture differs' );
		}
		foreach ( $pending as $name ) {
			$this->replaceCaptureTrigger( $name );
			$after = $this->verifyInstalled( $contract );
			if ( $after['capture']['relation_metadata_sha256'] !== $relationDigest ||
				$after['schema_sha256'] !== $before['schema_sha256'] ||
				in_array( $name, $after['capture']['quarantine_upgrades'], true ) ) {
				throw new \RuntimeException( 'Unexpected capture after upgrade' );
			}
		}
		return [ 'status' => $pending ? 'upgraded' : 'already-current', 'capture' => $after['capture'] ];
	}

	private function replaceCaptureTrigger( string $name ): void {
		// Inherit the exact reviewed SQL execution context, not the current
		// CLI defaults. The definer, database collation and order may not
		// change. MariaDB 10.6.2+ provides atomic trigger DDL.
		// Revision quarantine follows the ordinary revision capture.
		$order = $name === 'wd_graph_quarantine_revision_update' ? 2 : 1;
		$row = $this->db->query( "SELECT VERSION() AS version,
			DEFINER=CURRENT_USER() AS same_definer,
			DATABASE_COLLATION=(SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()) AS same_collation,
			ACTION_ORDER=$order AS same_order, SQL_MODE AS trigger_mode,
			CHARACTER_SET_CLIENT AS trigger_charset, COLLATION_CONNECTION AS trigger_collation,
			@@session.sql_mode AS session_mode, @@session.character_set_client AS session_charset,
			@@session.collation_connection AS session_collation
			FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
			AND TRIGGER_NAME=" . $this->db->addQuotes( $name ), __METHOD__ )->fetchObject();
		$atomic = $row && preg_match( '/^(?:5\.5\.5-)?([0-9]+\.[0-9]+\.[0-9]+).*MariaDB/i', $row->version, $version ) &&
			version_compare( $version[1], '10.6.2', '>=' );
		if ( !$row || !(int)$row->same_definer || !(int)$row->same_collation || !(int)$row->same_order || !$atomic ) {
			throw new \RuntimeException( 'Capture execution context differs: ' . json_encode( [
				'row' => (bool)$row, 'definer' => (bool)( $row->same_definer ?? false ),
				'database_collation' => (bool)( $row->same_collation ?? false ),
				'order' => (bool)( $row->same_order ?? false ), 'atomic_ddl' => (bool)$atomic,
			], JSON_THROW_ON_ERROR ) );
		}
		$setContext = function ( string $mode, string $charset, string $collation ): void {
			$this->db->query( 'SET SESSION sql_mode=' . $this->db->addQuotes( $mode ) .
				', SESSION character_set_client=' . $this->db->addQuotes( $charset ) .
				', SESSION collation_connection=' . $this->db->addQuotes( $collation ), __METHOD__ );
			$this->commit();
		};
		$sql = GraphSqlCapture::statement( $name, GraphSqlCapture::expected()[$name] );
		try {
			$setContext( $row->trigger_mode, $row->trigger_charset, $row->trigger_collation );
			$this->ddl( preg_replace( '/^CREATE TRIGGER /', 'CREATE OR REPLACE TRIGGER ', $sql ) );
		} finally {
			$setContext( $row->session_mode, $row->session_charset, $row->session_collation );
		}
	}

	/** Remove only exact matching triggers and our owned tables, in that order. */
	public function rollback(): array {
		$this->assertLock();
		if ( $this->db->tableExists( GraphScopedNavigationProof::TABLE, __METHOD__ ) ) {
			throw new \RuntimeException( 'Remove the optional scoped publication before native rollback' );
		}
		if ( $this->db->tableExists( GraphDependencyMutationGuard::TABLE, __METHOD__ ) ) {
			throw new \RuntimeException( 'Remove the optional dependency seal before native rollback' );
		}
		$status = $this->status();
		$this->safeSubset( $status );
		$missing = $status['capture']['missing_triggers'];
		foreach ( array_reverse( array_keys( GraphSqlCapture::expected() ) ) as $name ) {
			if ( !in_array( $name, $missing, true ) ) {
				$this->ddl( "DROP TRIGGER $name" );
			}
		}
		// If even one trigger remains, never remove the journal it needs.
		$status = $this->status();
		$this->safeSubset( $status );
		if ( $status['capture']['matched_triggers'] !== 0 ) {
			throw new \RuntimeException( 'Trigger removal incomplete; tables retained' );
		}
		foreach ( array_reverse( array_values( self::TABLES ) ) as $name ) {
			if ( in_array( $name, $status['tables'], true ) ) {
				$this->ddl( "DROP TABLE $name" );
			}
		}
		$status = $this->status();
		$this->safeSubset( $status );
		if ( $status['tables'] || $status['capture']['matched_triggers'] ) {
			throw new \RuntimeException( 'Rollback incomplete' );
		}
		$this->commit();
		return $status;
	}
}
