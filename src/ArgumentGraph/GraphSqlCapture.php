<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Shared definitions of the tested SQL capture experiment and read-only
 * metadata comparison. No installer, runtime hook or authority certificate.
 * Names and table references are deliberately unprefixed lab names.
 */
final class GraphSqlCapture {
	/** The legacy central-generation variant is retained for comparison only. */
	public static function complement( bool $dirtyOnly = true, bool $touchAware = true ): array {
		$touchAware = $dirtyOnly && $touchAware;
		$definitions = [];
		// The control-row increment and dirty entry share the originating
		// InnoDB transaction. If the journal is unavailable, the mutation fails;
		// it must not silently commit while retaining a matching checkpoint.
		$invalidate = <<<'SQL'
			UPDATE wk_argument_graph_change
				SET wagc_generation=wagc_generation+1, wagc_checkpoint=NULL,
					wagc_valid_until=0, wagc_contract=NULL
				WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0;
			IF ROW_COUNT() <> 1 THEN
				SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing graph journal control row';
			END IF;
			SELECT wagc_generation INTO next_generation FROM wk_argument_graph_change
				WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0;
			SQL;
		// Trial only: the control generation becomes a repair epoch. Source
		// mutations write a new token to the affected identity, without locking
		// the shared control row. Dirty rows themselves veto the read gate.
		$columns = 'wagc_namespace, wagc_title, wagc_page, wagc_generation';
		$tokenValue = '';
		$onDuplicate = 'wagc_generation=VALUES(wagc_generation)';
		if ( $dirtyOnly ) {
			$invalidate = 'SET next_generation=0;';
			$columns .= ', wagc_token';
			$tokenValue = ", UNHEX(REPLACE(UUID(),'-',''))";
			$onDuplicate = 'wagc_token=VALUES(wagc_token)';
		}
		// ImportableOldRevisionImporter can publish a new page_latest after
		// RevisionRecordInserted, without RevisionFromEditComplete. Observe the
		// actual page changes rather than an earlier revision insertion.
		$record = static fn ( string $row ): string => "INSERT INTO wk_argument_graph_change
			($columns)
			VALUES ($row.page_namespace, $row.page_title, $row.page_id, next_generation$tokenValue)
			ON DUPLICATE KEY UPDATE $onDuplicate;";
		$old = $record( 'OLD' );
		$new = $record( 'NEW' );
		$definitions['wd_graph_lab_page_insert'] = [ 'table' => 'page', 'event' => 'INSERT', 'body' => "BEGIN
				DECLARE next_generation BIGINT UNSIGNED;
				$invalidate
				$new
			END" ];
		// A cache timestamp is not a new wikitext revision. Keep a distinct
		// observation for a main-space touch, without replacing an earlier
		// real mutation's token. Legacy and nonliteral readers still see a
		// pending entry. No graph table or global control lock in the trigger.
		$touchDeclaration = $touchAware ? "\n\t\t\t\tDECLARE touch_token BINARY(16);" : '';
		$touchCondition = $touchAware ? '' : "\n\t\t\t\t\tOR NOT (OLD.page_touched <=> NEW.page_touched)";
		$touchCapture = $touchAware ? "
				ELSEIF NOT (OLD.page_touched <=> NEW.page_touched) THEN
					IF NEW.page_namespace=0 THEN
						SET touch_token=UNHEX(REPLACE(UUID(),'-',''));
						INSERT INTO wk_argument_graph_change
							(wagc_namespace,wagc_title,wagc_page,wagc_generation,wagc_token,wagc_checkpoint,wagc_contract)
						VALUES (NEW.page_namespace,NEW.page_title,NEW.page_id,0,touch_token,NEW.page_latest,
							SHA2(CONCAT('wd-touch-v1:',HEX(touch_token),':',NEW.page_latest),256))
						ON DUPLICATE KEY UPDATE
							wagc_contract=IF(wagc_contract=SHA2(CONCAT('wd-touch-v1:',HEX(wagc_token),':',wagc_checkpoint),256),
								VALUES(wagc_contract),wagc_contract),
							wagc_token=IF(wagc_contract=VALUES(wagc_contract) OR wagc_contract IS NULL,VALUES(wagc_token),wagc_token),
							wagc_checkpoint=IF(wagc_contract=VALUES(wagc_contract),VALUES(wagc_checkpoint),wagc_checkpoint);
					ELSE
						$invalidate
						$new
					END IF;" : '';
		$definitions['wd_graph_lab_page_update'] = [ 'table' => 'page', 'event' => 'UPDATE', 'body' => "BEGIN
				DECLARE next_generation BIGINT UNSIGNED;$touchDeclaration
				IF NOT (OLD.page_latest <=> NEW.page_latest)
					OR NOT (OLD.page_namespace <=> NEW.page_namespace)
					OR NOT (OLD.page_title <=> NEW.page_title)
					OR NOT (OLD.page_id <=> NEW.page_id)$touchCondition
					OR NOT (OLD.page_is_redirect <=> NEW.page_is_redirect)
					OR NOT (OLD.page_content_model <=> NEW.page_content_model)
					OR NOT (OLD.page_lang <=> NEW.page_lang) THEN
					$invalidate
					$old
					IF NOT (OLD.page_namespace <=> NEW.page_namespace)
						OR NOT (OLD.page_title <=> NEW.page_title)
						OR NOT (OLD.page_id <=> NEW.page_id) THEN
						$new
					END IF;$touchCapture
				END IF;
			END" ];
		$definitions['wd_graph_lab_page_delete'] = [ 'table' => 'page', 'event' => 'DELETE', 'body' => "BEGIN
				DECLARE next_generation BIGINT UNSIGNED;
				$invalidate
				$old
			END" ];

		// Resolve a revision's page ID on the primary. A missing page or a
		// reassigned identity still requires the conservative global marker.
		// Even an ordinary revision metadata change is relevant to the
		// existing AnonymousCacheSafety contract (all nonzero bits).
		$global = "INSERT INTO wk_argument_graph_change
			($columns)
			VALUES (-2, '', 0, next_generation$tokenValue)
			ON DUPLICATE KEY UPDATE $onDuplicate;";
		$scope = static fn ( string $pageId ): string => "SELECT MAX(page_namespace), MAX(page_title)
			INTO affected_namespace, affected_title FROM page WHERE page_id=$pageId;
			IF affected_namespace IS NULL OR affected_title IS NULL THEN
				$global
			ELSE
				INSERT INTO wk_argument_graph_change
					($columns)
					VALUES (affected_namespace, affected_title, $pageId, next_generation$tokenValue)
					ON DUPLICATE KEY UPDATE $onDuplicate;
			END IF;";
		$updateScope = $scope( 'NEW.rev_page' );
		$deleteScope = $scope( 'OLD.rev_page' );
		$definitions['wd_graph_lab_revision_update'] = [ 'table' => 'revision', 'event' => 'UPDATE', 'body' => "BEGIN
				DECLARE next_generation BIGINT UNSIGNED;
				DECLARE affected_namespace INT DEFAULT NULL;
				DECLARE affected_title VARBINARY(255) DEFAULT NULL;
				IF NOT (OLD.rev_deleted <=> NEW.rev_deleted)
					OR NOT (OLD.rev_page <=> NEW.rev_page)
					OR NOT (OLD.rev_id <=> NEW.rev_id)
					OR NOT (OLD.rev_sha1 <=> NEW.rev_sha1) THEN
					$invalidate
					IF OLD.rev_page=NEW.rev_page AND OLD.rev_id=NEW.rev_id THEN
						$updateScope
					ELSE
						$global
					END IF;
				END IF;
			END" ];
		// Large asynchronous deletions may remove revisions in committed
		// batches before the page row itself disappears.
		$definitions['wd_graph_lab_revision_delete'] = [ 'table' => 'revision', 'event' => 'DELETE', 'body' => "BEGIN
				DECLARE next_generation BIGINT UNSIGNED;
				DECLARE affected_namespace INT DEFAULT NULL;
				DECLARE affected_title VARBINARY(255) DEFAULT NULL;
				$invalidate
				$deleteScope
			END" ];
		return $definitions;
	}

	public static function quarantine( bool $legacy = false ): array {
		$definitions = [];
		$dirty = "INSERT INTO wk_argument_graph_change
			(wagc_namespace,wagc_title,wagc_page,wagc_generation,wagc_token)
			VALUES (-2,'',0,0,UNHEX(REPLACE(UUID(),'-','')))
			ON DUPLICATE KEY UPDATE wagc_generation=0,wagc_token=VALUES(wagc_token);";
		$create = static function ( string $table, string $event, ?string $condition = null,
			string $before = '' ) use ( &$definitions, $dirty ): void {
			// All identifiers and SQL expressions come from the fixed lists below.
			$name = 'wd_graph_quarantine_' . $table . '_' . strtolower( $event );
			$body = $condition === null ? $dirty : "IF $condition THEN $dirty END IF;";
			$definitions[$name] = [ 'table' => $table, 'event' => $event, 'body' => "BEGIN $before$body END" ];
		};
		// Destructive changes to supposedly immutable rows are exceptional
		// even for historical revisions: a later publication can reuse a
		// historical revision whose bytes are already cached. Do not rely
		// on a snapshot-dependent page_latest predicate for these writes.
		$create( 'slots', 'DELETE' );
		$create( 'slots', 'UPDATE', 'NOT (OLD.slot_revision_id <=> NEW.slot_revision_id)
				OR NOT (OLD.slot_role_id <=> NEW.slot_role_id)
				OR NOT (OLD.slot_content_id <=> NEW.slot_content_id)
				OR NOT (OLD.slot_origin <=> NEW.slot_origin)' );

		// Appending the ordinary new revision/slot must NOT quarantine every
		// save. Observe the actual page pointer with a locking read, not an
		// earlier consistent snapshot. A concurrent publication must wait
		// or the originating mutation must fail; neither may commit an
		// unrecorded in-place change of current inputs. An orphan slot is
		// conservatively unknown. These locks are still a trial: test
		// normal saves, lock ordering, contention and snapshot isolation.
		$create( 'slots', 'INSERT', 'current_revision IS NULL OR current_revision=NEW.slot_revision_id',
			'DECLARE current_revision BIGINT UNSIGNED DEFAULT NULL;
			SET current_revision = (SELECT p.page_latest FROM revision AS r
				JOIN page AS p ON p.page_id=r.rev_page WHERE r.rev_id=NEW.slot_revision_id LOCK IN SHARE MODE);
			' );
		$create( 'revision', 'INSERT', 'current_revision=NEW.rev_id',
			'DECLARE current_revision BIGINT UNSIGNED DEFAULT NULL;
			SET current_revision = (SELECT page_latest FROM page WHERE page_id=NEW.rev_page LOCK IN SHARE MODE);
			' );

		// Keep the exact former definitions for verified in-place upgrades.
		// Revision annotations do not change wikitext or visibility.
		// Normal visibility changes are still captured by the local journal.
		$create( 'revision', 'UPDATE', $legacy ? 'NOT (OLD.rev_sha1 <=> NEW.rev_sha1)
				OR NOT (OLD.rev_timestamp <=> NEW.rev_timestamp)
				OR NOT (OLD.rev_actor <=> NEW.rev_actor)
				OR NOT (OLD.rev_comment_id <=> NEW.rev_comment_id)
				OR NOT (OLD.rev_parent_id <=> NEW.rev_parent_id)
				OR NOT (OLD.rev_len <=> NEW.rev_len)
				OR NOT (OLD.rev_minor_edit <=> NEW.rev_minor_edit)' :
			'NOT (OLD.rev_sha1 <=> NEW.rev_sha1) OR NOT (OLD.rev_len <=> NEW.rev_len)' );

		// No reverse content-ID index in core. Rare destructive/in-place
		// operations conservatively quarantine the whole graph. Appending
		// immutable blobs/content and name-table entries does not do so.
		// This deliberately also catches historical/unreferenced row removal.
		foreach ( [ 'content', 'text', 'slot_roles', 'content_models' ] as $table ) {
			$create( $table, 'UPDATE' );
			$create( $table, 'DELETE' );
		}
		// Editing and moving do not affect reading. Unknown restriction
		// types retain the veto, including either side of a type change.
		$old = "OLD.pr_type NOT IN ('edit','move','create','upload')";
		$new = "NEW.pr_type NOT IN ('edit','move','create','upload')";
		foreach ( [ 'INSERT' => $new, 'UPDATE' => "$old OR $new", 'DELETE' => $old ] as $event => $condition ) {
			$create( 'page_restrictions', $event, $legacy ? null : $condition );
		}
		return $definitions;
	}

	/** Selected experimental definitions; not the legacy generation design. */
	public static function expected(): array {
		return self::complement() + self::quarantine();
	}

	/** Only disposable test helpers execute these statements. */
	public static function statement( string $name, array $definition ): string {
		if ( !preg_match( '/\A[a-z0-9_]{1,64}\z/D', $name ) ||
			!preg_match( '/\A[a-z0-9_]{1,64}\z/D', $definition['table'] ) ||
			!in_array( $definition['event'], [ 'INSERT', 'UPDATE', 'DELETE' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid experimental trigger identifier' );
		}
		return "CREATE TRIGGER $name AFTER {$definition['event']} ON {$definition['table']}
			FOR EACH ROW {$definition['body']}";
	}

	/** Exact current binding or the single known forward capture upgrade. */
	public static function matchesBinding( array $capture, mixed $digest ): bool {
		return ( $capture['status'] ?? null ) === 'metadata-match' &&
			is_string( $digest ) && preg_match( '/^[0-9a-f]{64}$/D', $digest ) &&
			( $digest === ( $capture['metadata_sha256'] ?? null ) ||
				$digest === ( $capture['previous_touch_capture_sha256'] ?? null ) );
	}

	private static function body( string $sql ): string {
		// Exact comparison apart from leading/trailing whitespace and CRLF.
		// Do not collapse internal whitespace or rewrite quoted SQL literals.
		return trim( str_replace( "\r\n", "\n", $sql ) );
	}

	/** Only normalize runs of existing SQL whitespace, not token boundaries.
	 * The fixed native definitions use single-quoted literals without escapes.
	 * Anything with a possible comment, escaped or alternative quoting stays
	 * exact. In particular whitespace inside a string literal is significant.
	 */
	private static function relationBody( string $sql ): string {
		$sql = self::body( $sql );
		$parts = preg_split( "/('(?:[^'\\\\]|'')*')/s", $sql, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( $parts === false ) {
			return $sql;
		}
		foreach ( $parts as $index => &$part ) {
			if ( $index % 2 === 0 ) {
				if ( strpbrk( $part, "'\"`#\\" ) !== false || str_contains( $part, '--' ) ||
					str_contains( $part, '/*' ) || str_contains( $part, '*/' ) ) {
					return $sql;
				}
				$part = preg_replace( '/[ \t\r\n]+/', ' ', $part );
			}
		}
		unset( $part );
		return implode( '', $parts );
	}

	/**
	 * Compare the actual MariaDB metadata to the exact disposable definitions.
	 * Includes extra visible triggers on covered tables, storage engines
	 * and a digest of execution context. No raw definer, SQL or database
	 * identifier is returned. Metadata visibility, privileges, schema
	 * columns, DDL exclusion and all mutation paths are separate obligations.
	 */
	public static function inspect( IDatabase $db, ?string $legacyServerVersion = null ): array {
		$unavailable = [ 'status' => 'unsupported-database', 'capture_certified' => false ];
		if ( $db->getType() !== 'mysql' ) {
			return $unavailable;
		}
		$expected = self::expected();
		ksort( $expected, SORT_STRING );
		$tables = array_values( array_unique( [
			...array_column( $expected, 'table' ), GraphStore::PAGES, GraphStore::EDGES, GraphChangeJournal::TABLE,
		] ) );
		sort( $tables, SORT_STRING );
		foreach ( $tables as $table ) {
			if ( $db->tableName( $table, 'raw' ) !== $table ) {
				return [ 'status' => 'unsupported-table-mapping', 'capture_certified' => false ];
			}
		}
		$database = $db->getDBname();
		if ( !$database ) {
			return [ 'status' => 'database-unavailable', 'capture_certified' => false ];
		}
		$server = $db->query( 'SELECT VERSION() AS server_version, DATABASE() AS selected_database',
			__METHOD__ )->fetchRow();
		$server = (array)$server;
		if ( ( $server['selected_database'] ?? null ) !== $database ||
			!str_contains( strtolower( $server['server_version'] ?? '' ), 'mariadb' ) ) {
			return $unavailable;
		}
		$quotedDatabase = $db->addQuotes( $database );
		$quotedTables = implode( ',', array_map( static fn ( string $name ): string => $db->addQuotes( $name ), $tables ) );
		$quotedNames = implode( ',', array_map( static fn ( string $name ): string => $db->addQuotes( $name ),
			array_keys( $expected ) ) );
		$engines = [];
		foreach ( $db->query( "SELECT TABLE_NAME AS table_name, ENGINE AS storage_engine
			FROM information_schema.TABLES WHERE TABLE_SCHEMA=$quotedDatabase AND TABLE_NAME IN ($quotedTables)",
			__METHOD__ ) as $row ) {
			$engines[$row->table_name] = strtoupper( $row->storage_engine ?? '' );
		}
		ksort( $engines, SORT_STRING );
		$nontransactional = [];
		foreach ( $tables as $table ) {
			if ( ( $engines[$table] ?? null ) !== 'INNODB' ) {
				$nontransactional[] = $table;
			}
		}
		$observed = [];
		$optionalStorage = null;
		foreach ( $db->query( "SELECT TRIGGER_NAME AS trigger_name,
			EVENT_OBJECT_SCHEMA AS object_schema, EVENT_OBJECT_TABLE AS object_table,
			EVENT_MANIPULATION AS event_name, ACTION_TIMING AS action_timing,
			ACTION_ORIENTATION AS action_orientation, ACTION_STATEMENT AS action_statement,
			ACTION_ORDER AS action_order, SQL_MODE AS sql_mode, DEFINER AS definer,
			CHARACTER_SET_CLIENT AS client_charset, COLLATION_CONNECTION AS connection_collation,
			DATABASE_COLLATION AS database_collation
			FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=$quotedDatabase
				AND (EVENT_OBJECT_TABLE IN ($quotedTables) OR TRIGGER_NAME IN ($quotedNames))",
			__METHOD__ ) as $row ) {
			$entry = (array)$row;
			$entry['action_statement'] = self::body( $entry['action_statement'] ?? '' );
			$entry['action_order'] = (int)$entry['action_order'];
			// Keep the native editorial capture digest independent of the
			// exact optional dependency-seal triggers. Unknown or altered
			// definitions still fail the original native inspection.
			if ( GraphDependencyMutationGuard::matchesOptionalGraphTrigger( $entry, $database ) ) {
				$optionalStorage ??= GraphDependencyMutationGuard::storageState( $db );
				if ( $optionalStorage === 'owned' ) {
					continue;
				}
			}
			$observed[$row->trigger_name] = $entry;
		}
		ksort( $observed, SORT_STRING );
		$missing = $different = [];
		$matched = 0;
		// The previous exact dirty-only capture remains safe and usable.
		// Its existing review digest is unchanged; it does not yet emit
		// touch-only observations. Any other difference still fails closed.
		$previousPageUpdate = self::complement( true, false )['wd_graph_lab_page_update']['body'];
		$touchAware = false;
		$legacy = self::quarantine( true );
		$upgrades = [];
		foreach ( $expected as $name => $definition ) {
			$row = $observed[$name] ?? null;
			if ( $row === null ) {
				$missing[] = $name;
				continue;
			}
			$body = self::relationBody( $row['action_statement'] );
			$current = $body === self::relationBody( $definition['body'] );
			if ( !$current && isset( $legacy[$name] ) && $body === self::relationBody( $legacy[$name]['body'] ) ) {
				$upgrades[] = $name;
			}
			if ( $row['object_schema'] !== $database || $row['object_table'] !== $definition['table'] ||
				$row['event_name'] !== $definition['event'] || $row['action_timing'] !== 'AFTER' ||
				$row['action_orientation'] !== 'ROW' ||
				( !$current && !in_array( $name, $upgrades, true ) &&
					!( $name === 'wd_graph_lab_page_update' &&
						self::relationBody( $row['action_statement'] ) === self::relationBody( $previousPageUpdate ) ) ) ||
				$row['action_order'] < 1 || !$row['definer'] || !$row['client_charset'] ||
				!$row['connection_collation'] || !$row['database_collation'] || $row['sql_mode'] === null ) {
				$different[] = $name;
				continue;
			}
			$matched++;
			if ( $name === 'wd_graph_lab_page_update' ) {
				$touchAware = $current;
			}
		}
		$unexpected = count( array_diff_key( $observed, $expected ) );
		$match = !$missing && !$different && !$unexpected && !$nontransactional;
		// The one supported forward transition changes only the exact page
		// UPDATE body. Derive the predecessor digest from the ACTUAL current
		// metadata: definer, SQL mode, order, schema, server, other triggers
		// and engines must still match the original reviewed installation.
		$previousDigest = null;
		if ( $match && $touchAware ) {
			$previous = $observed;
			$previous['wd_graph_lab_page_update']['action_statement'] = self::body( $previousPageUpdate );
			$previousDigest = hash( 'sha256', json_encode( [ $server, $engines, $previous ], JSON_THROW_ON_ERROR ) );
		}
		// This is an observation, not an accepted migration or certificate. The
		// live capture must first pass the same strict inspection as before.
		$binding = [];
		if ( $match && $legacyServerVersion !== null ) {
			$legacyServer = $server;
			// fetchRow may contain numeric as well as named keys. Preserve the
			// exact row shape and substitute every copy of the version only.
			$legacyServer['server_version'] = $legacyServerVersion;
			if ( array_key_exists( 0, $legacyServer ) ) {
				if ( $server[0] !== $server['server_version'] ) {
					throw new \RuntimeException( 'Ambiguous historical server observation' );
				}
				$legacyServer[0] = $legacyServerVersion;
			}
			$binding['legacy_server_metadata_sha256'] = hash( 'sha256', json_encode( [
				$legacyServer, $engines, $observed,
			], JSON_THROW_ON_ERROR ) );
			$binding['legacy_server_previous_touch_capture_sha256'] = $touchAware ?
				hash( 'sha256', json_encode( [ $legacyServer, $engines, $previous ], JSON_THROW_ON_ERROR ) ) : null;
		}
		if ( $match ) {
			// Object schema was checked against the selected database above.
			// Execution context, order, exact validated bodies and engines are
			// still meaningful. Physical name and server version are not.
			$relations = $observed;
			// Only after exact validation, bind the two known variants to
			// the original relation contract. Keep raw metadata distinct.
			foreach ( $relations as $name => &$entry ) {
				unset( $entry['object_schema'] );
				$entry['action_statement'] = self::relationBody( $legacy[$name]['body'] ?? $entry['action_statement'] );
				$modes = explode( ',', $entry['sql_mode'] );
				sort( $modes, SORT_STRING );
				$entry['sql_mode'] = $modes;
			}
			unset( $entry );
			$binding['relation_metadata_sha256'] = hash( 'sha256', json_encode( [
				'wikidebates-relation-capture-v1', $engines, $relations,
			], JSON_THROW_ON_ERROR ) );
		}
		return [
			'status' => $match ? 'metadata-match' : 'metadata-different',
			'expected_triggers' => count( $expected ), 'matched_triggers' => $matched,
			'missing_triggers' => $missing, 'different_triggers' => $different,
			'unexpected_visible_triggers' => $unexpected, 'missing_or_non_innodb_tables' => $nontransactional,
			'metadata_sha256' => hash( 'sha256', json_encode( [
				$server, $engines, $observed,
			], JSON_THROW_ON_ERROR ) ),
			'previous_touch_capture_sha256' => $previousDigest,
			'quarantine_upgrades' => $upgrades, 'touch_aware' => $touchAware, 'capture_certified' => false,
		] + $binding;
	}
}
