<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Exact optional dependency-index mutation capture. These definitions are
 * separate from the native editorial journal contract. Installation is
 * explicit, private and independently verified; no web hook creates DDL.
 */
final class GraphDependencyMutationGuard {
	public const TABLE = 'wd_lab_graph_dependency_seal';
	public const WATCHED = [
		'page' => GraphStore::PAGES,
		'edge' => GraphStore::EDGES,
		'index' => 'wd_lab_graph_dependency_index',
		'generation' => 'wd_lab_graph_dependency_generation',
		'build' => 'wd_lab_graph_dependency_build',
	];

	/**
	 * Fixed, independently reviewed optional provider. The admin schema
	 * must be outside all application CREATE/ALTER/DROP/TEMPORARY grants.
	 * The definer is a locked account with PROCESS, never a wiki login.
	 * False preserves the original direct path for already privileged
	 * installations; a malformed configured review never falls back.
	 */
	public const IDENTITY_REVIEW = 'WikidebatesNativeGraphDependencyIdentityReview';
	public const IDENTITY_SCHEMA = 'wikidebates_graph_guard';
	public const IDENTITY_DEFINER = 'wikidebates_graph_identity@localhost';

	/** Exact byte digest of the independently inspected view definition. */
	public static function identityReviewExpression(): string {
		$fields = [ 'DATABASE()', 'TABLE_SCHEMA', 'TABLE_NAME', 'VIEW_DEFINITION',
			'CHECK_OPTION', 'IS_UPDATABLE', 'DEFINER', 'SECURITY_TYPE',
			'CHARACTER_SET_CLIENT', 'COLLATION_CONNECTION', 'ALGORITHM' ];
		return 'SHA2(CONCAT(' . implode( ",':',", array_map(
			static fn ( string $field ): string => "HEX($field)", $fields
		) ) . '),256)';
	}

	/**
	 * Use this same live relation and metadata predicate in maintenance
	 * and in every consuming SQL statement. No sampled or cached IDs,
	 * no user-chosen SQL identifiers and no auto-adoption of a view.
	 */
	public static function identitySource( IDatabase $db ): ?array {
		if ( $db->getType() !== 'mysql' ) {
			return null;
		}
		$services = \MediaWiki\MediaWikiServices::getInstance();
		$review = $services->getMainConfig()->get( self::IDENTITY_REVIEW );
		if ( $review === false ) {
			return [ 'relation' => 'information_schema.INNODB_SYS_TABLES',
				'review' => 'direct', 'predicate' => '1=1' ];
		}
		$language = $services->getContentLanguage()->getCode();
		if ( !is_string( $review ) || !preg_match( '/^[0-9a-f]{64}$/D', $review ) ||
			!in_array( $language, [ 'fr', 'en' ], true ) || !$db->getDBname() ||
			$db->getDBname() === self::IDENTITY_SCHEMA ) {
			return null;
		}
		$schema = self::IDENTITY_SCHEMA;
		$view = 'identity_' . $language;
		$metadata = $db->addQuotes( $review );
		$definer = $db->addQuotes( self::IDENTITY_DEFINER );
		$conditions = "BINARY TABLE_SCHEMA=" . $db->addQuotes( $schema ) .
			" AND BINARY TABLE_NAME=" . $db->addQuotes( $view ) .
			" AND BINARY DEFINER=$definer AND SECURITY_TYPE='DEFINER'" .
			" AND IS_UPDATABLE='NO' AND CHECK_OPTION='NONE' AND ALGORITHM='TEMPTABLE'" .
			" AND BINARY " . self::identityReviewExpression() . "=$metadata";
		return [ 'relation' => $schema . '.' . $view, 'review' => $review,
			'predicate' => "(SELECT COUNT(*) FROM information_schema.VIEWS WHERE $conditions)=1" ];
	}

	public const OWNER_PREFIX = 'wikidebates-dependency-seal-v1:';
	private const COLUMNS = [
		'wds_id' => 'int unsigned',
		'wds_revision' => 'bigint unsigned',
		'wds_verified_revision' => 'bigint unsigned',
		'wds_epoch' => 'bigint unsigned',
		'wds_rows' => 'int unsigned',
		'wds_binding' => 'varbinary(64)',
	];

	public static function owner( string $token ): string {
		if ( !preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
			throw new \InvalidArgumentException( 'Invalid dependency seal owner token' );
		}
		return self::OWNER_PREFIX . $token;
	}

	public static function storageState( IDatabase $db, ?string $owner = null ): string {
		$name = $db->addQuotes( self::TABLE );
		$row = $db->query( "SELECT TABLE_TYPE AS kind, ENGINE AS engine, TABLE_COMMENT AS owner
			FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name",
			__METHOD__ )->fetchObject();
		if ( !$row ) {
			return 'absent';
		}
		if ( $row->kind !== 'BASE TABLE' || strtoupper( $row->engine ?? '' ) !== 'INNODB' ||
			!preg_match( '/^wikidebates-dependency-seal-v1:[0-9a-f]{32}$/D', $row->owner ?? '' ) ||
			( $owner !== null && $row->owner !== $owner ) ) {
			return 'conflict';
		}
		$columns = [];
		foreach ( $db->query( "SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type,
			IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value, EXTRA AS extra
			FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name
			ORDER BY ORDINAL_POSITION", __METHOD__ ) as $column ) {
			if ( $column->nullable !== 'NO' || $column->default_value !== null || $column->extra !== '' ) {
				return 'conflict';
			}
			$columns[$column->name] = preg_replace( '/\b(int|bigint)\([0-9]+\)/', '$1', strtolower( $column->type ) );
		}
		if ( $columns !== self::COLUMNS ) {
			return 'conflict';
		}
		$keys = iterator_to_array( $db->query( "SELECT INDEX_NAME AS name, COLUMN_NAME AS column_name,
			SEQ_IN_INDEX AS sequence_no, NON_UNIQUE AS non_unique, INDEX_TYPE AS index_type,
			SUB_PART AS prefix_length, COLLATION AS direction
			FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=$name",
			__METHOD__ ), false );
		if ( count( $keys ) !== 1 || $keys[0]->name !== 'PRIMARY' || $keys[0]->column_name !== 'wds_id' ||
			(int)$keys[0]->sequence_no !== 1 || (int)$keys[0]->non_unique !== 0 ||
			strtoupper( $keys[0]->index_type ) !== 'BTREE' || $keys[0]->prefix_length !== null ||
			$keys[0]->direction !== 'A' ) {
			return 'conflict';
		}
		foreach ( [
			"SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
				AND EVENT_OBJECT_TABLE=$name LIMIT 1",
			"SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
				AND TABLE_NAME=$name AND CONSTRAINT_TYPE<>'PRIMARY KEY' LIMIT 1",
			"SELECT 1 FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA=DATABASE()
				AND TABLE_NAME=$name AND PARTITION_NAME IS NOT NULL LIMIT 1",
		] as $sql ) {
			if ( $db->query( $sql, __METHOD__ )->fetchRow() ) {
				return 'conflict';
			}
		}
		return 'owned';
	}

	/** Complete raw metadata stays private. Include names on a wrong table. */
	public static function triggerRows( IDatabase $db, array $tables, array $names = [] ): array {
		$quote = static fn ( string $name ): string => $db->addQuotes( $name );
		$tables = implode( ',', array_map( $quote, $tables ) );
		$condition = "EVENT_OBJECT_TABLE IN ($tables)";
		if ( $names ) {
			$names = implode( ',', array_map( $quote, $names ) );
			$condition .= " OR TRIGGER_NAME IN ($names)";
		}
		$rows = [];
		foreach ( $db->query( "SELECT TRIGGER_NAME AS trigger_name,
			EVENT_OBJECT_SCHEMA AS object_schema, EVENT_OBJECT_TABLE AS object_table,
			EVENT_MANIPULATION AS event_name, ACTION_TIMING AS action_timing,
			ACTION_ORIENTATION AS action_orientation, ACTION_STATEMENT AS action_statement,
			ACTION_ORDER AS action_order, SQL_MODE AS sql_mode, DEFINER AS definer,
			CHARACTER_SET_CLIENT AS client_charset, COLLATION_CONNECTION AS connection_collation,
			DATABASE_COLLATION AS database_collation, CREATED AS created_at
			FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ($condition)",
			__METHOD__ ) as $row ) {
			$entry = (array)$row;
			$entry['action_statement'] = trim( str_replace( "\r\n", "\n", $entry['action_statement'] ?? '' ) );
			$entry['action_order'] = (int)$entry['action_order'];
			$rows[$row->trigger_name] = $entry;
		}
		ksort( $rows, SORT_STRING );
		return $rows;
	}

	public static function definitions(): array {
		$definitions = [];
		$advance = 'UPDATE ' . self::TABLE . ' SET wds_revision=wds_revision+1 WHERE wds_id=1;';
		foreach ( self::WATCHED as $key => $table ) {
			foreach ( [ 'INSERT', 'UPDATE', 'DELETE' ] as $event ) {
				$body = $advance;
				if ( $key === 'page' && $event === 'UPDATE' ) {
					// Only these columns participate in the dependency
					// projection. Identical expiry renewal does not invalidate.
					$body = 'IF NOT (OLD.wagp_page <=> NEW.wagp_page) OR ' .
						'NOT (OLD.wagp_title <=> NEW.wagp_title) OR ' .
						'NOT (OLD.wagp_dependencies <=> NEW.wagp_dependencies) THEN ' .
						$advance . ' END IF;';
				}
				$name = 'wd_dep_seal_' . $key . '_' . strtolower( $event );
				$definitions[$name] = [ 'table' => $table, 'event' => $event, 'body' => "BEGIN $body END" ];
			}
		}
		return $definitions;
	}

	/** Accept only the reviewed exact definition and a single trigger order. */
	public static function matches( array $row, array $definition, string $database ): bool {
		return ( $row['object_schema'] ?? null ) === $database &&
			( $row['object_table'] ?? null ) === $definition['table'] &&
			( $row['event_name'] ?? null ) === $definition['event'] &&
			( $row['action_timing'] ?? null ) === 'AFTER' &&
			( $row['action_orientation'] ?? null ) === 'ROW' &&
			trim( str_replace( "\r\n", "\n", $row['action_statement'] ?? '' ) ) === $definition['body'] &&
			(int)( $row['action_order'] ?? 0 ) === 1 && !empty( $row['definer'] ) &&
			!empty( $row['client_charset'] ) && !empty( $row['connection_collation'] ) &&
			!empty( $row['database_collation'] ) && isset( $row['sql_mode'] );
	}

	/**
	 * Native capture continues to reject all unexpected graph triggers
	 * except the precisely defined optional dependency counter. The separate
	 * proof checks its complete inventory and ownership before using it.
	 */
	public static function matchesOptionalGraphTrigger( array $row, string $database ): bool {
		$definition = self::definitions()[$row['trigger_name'] ?? ''] ?? null;
		return $definition !== null &&
			in_array( $definition['table'], [ GraphStore::PAGES, GraphStore::EDGES ], true ) &&
			self::matches( $row, $definition, $database );
	}
}
