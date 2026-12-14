<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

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
