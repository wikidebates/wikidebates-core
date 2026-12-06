<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use Wikimedia\Rdbms\IDatabase;

/**
 * Diagnostic reads of staged graph rows. No production caller or permission
 * decision. In particular, even a successful empty inverse result is NOT
 * certified: absent sources, stale observations and capture gaps may exist.
 */
final class GraphTraversal {
	private const MAX_ROWS = 100000;

	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	private static function validate( int $id, string $direction, int $maxRows ): array {
		if ( $id < 1 || $id > 4294967295 || $maxRows < 1 || $maxRows > self::MAX_ROWS ) {
			throw new \InvalidArgumentException( 'Invalid traversal ID or row budget' );
		}
		return match ( $direction ) {
			'up' => [ 'wage_child', 'wage_parent' ],
			'down' => [ 'wage_parent', 'wage_child' ],
			default => throw new \InvalidArgumentException( 'Expected up or down' ),
		};
	}

	private static function node( object $row, string $prefix = '' ): ?array {
		$id = (int)$row->{$prefix . 'node_id'};
		$kind = (int)$row->{$prefix . 'node_kind'};
		$title = $row->{$prefix . 'node_title'};
		$language = $row->{$prefix . 'node_language'};
		if ( $id < 1 || !in_array( $kind, [ RelationRows::DEBATE, RelationRows::ARGUMENT ], true ) ||
			!is_string( $title ) || $title === '' || !in_array( $language, [ 'fr', 'en' ], true ) ||
			$row->{$prefix . 'node_status'} !== 'candidate' ||
			$row->{$prefix . 'node_format'} !== ArgumentMapProjection::DATA_KEY ) {
			return null;
		}
		return [ 'kind' => $kind, 'title' => $title, 'language' => $language ];
	}

	private static function nodeFields( string $alias, string $prefix = '' ): string {
		return "$alias.wagp_page AS {$prefix}node_id, $alias.wagp_kind AS {$prefix}node_kind,
			$alias.wagp_title AS {$prefix}node_title, $alias.wagp_language AS {$prefix}node_language,
			$alias.wagp_status AS {$prefix}node_status, $alias.wagp_format AS {$prefix}node_format";
	}

	/** Check the stored edge contract without mistaking it for live freshness. */
	private static function validEdge( int $role, array $parent, array $child, string $resolution ): bool {
		$roles = $parent['kind'] === RelationRows::DEBATE ?
			[ RelationRows::PRO, RelationRows::CON ] : [ RelationRows::JUSTIFICATION, RelationRows::OBJECTION ];
		return $resolution === 'argument' && in_array( $role, $roles, true ) &&
			$child['kind'] === RelationRows::ARGUMENT && $parent['language'] === $child['language'];
	}

	/**
	 * Optional fence for experiments on a checkpoint-bound read. The
	 * caller supplies the observation time and expected contract hash.
	 * This is not a request freshness or permission check.
	 *
	 * A fresh primary snapshot is a separate caller obligation: even a
	 * single statement within an old REPEATABLE-READ transaction can
	 * legitimately see an older committed graph and fence together.
	 */
	private static function readCondition( IDatabase $db, ?string $contract, ?int $now ): string {
		if ( ( $contract === null ) !== ( $now === null ) ) {
			throw new \InvalidArgumentException( 'Fence requires both a contract and an observation time' );
		}
		return $contract === null ? '1=1' : GraphChangeJournal::fencePredicate( $db, $contract, $now );
	}

	private static function emptyRoles(): array {
		return [
			RelationRows::PRO => [], RelationRows::CON => [],
			RelationRows::JUSTIFICATION => [], RelationRows::OBJECTION => [],
		];
	}

	private static function sortRoles( array $roles ): array {
		foreach ( $roles as &$ids ) {
			$ids = array_keys( $ids );
			sort( $ids, SORT_NUMERIC );
		}
		unset( $ids );
		return $roles;
	}

	/**
	 * One indexed statement for direct typed neighbors. Duplicate occurrences
	 * collapse only within a role; the same page can have multiple roles.
	 * An absent subject or observed endpoint is unavailable, not an empty list.
	 * SQL errors propagate; callers must not use a partial result.
	 */
	public static function direct( IDatabase $db, int $id, string $direction = 'up',
		int $maxRows = self::MAX_ROWS, ?string $contract = null, ?int $now = null ): array {
		[ $from, $to ] = self::validate( $id, $direction, $maxRows );
		$condition = self::readCondition( $db, $contract, $now );
		$pages = $db->tableName( GraphStore::PAGES );
		$edges = $db->tableName( GraphStore::EDGES );
		$subjectFields = self::nodeFields( 's' );
		$neighborFields = self::nodeFields( 'n', 'neighbor_' );
		$rows = $db->query( "SELECT $subjectFields, $neighborFields,
			e.$to AS neighbor, e.wage_type AS role, e.wage_resolution AS resolution
			FROM $pages AS s
			LEFT JOIN $edges AS e ON e.$from=s.wagp_page AND e.wage_child IS NOT NULL
			LEFT JOIN $pages AS n ON n.wagp_page=e.$to
			WHERE s.wagp_page=$id AND ($condition) LIMIT " . ( $maxRows + 1 ), __METHOD__ );
		$roles = self::emptyRoles();
		$nodes = [];
		$count = 0;
		foreach ( $rows as $row ) {
			if ( ++$count > $maxRows ) {
				return self::unavailable( 'row-budget' );
			}
			$subject = self::node( $row );
			if ( $subject === null ) {
				return self::unavailable( 'missing-or-invalid-state' );
			}
			$nodes[$id] = $subject;
			if ( $row->neighbor === null ) {
				continue;
			}
			$neighbor = self::node( $row, 'neighbor_' );
			if ( $neighbor === null ) {
				return self::unavailable( 'missing-or-invalid-state' );
			}
			$role = (int)$row->role;
			[ $parent, $child ] = $direction === 'up' ? [ $neighbor, $subject ] : [ $subject, $neighbor ];
			if ( !self::validEdge( $role, $parent, $child, $row->resolution ) ) {
				return self::unavailable( 'invalid-edge' );
			}
			$neighborId = (int)$row->neighbor;
			$nodes[$neighborId] = $neighbor;
			$roles[$role][$neighborId] = true;
		}
		if ( !$count ) {
			return self::unavailable( $contract === null ? 'missing-or-invalid-state' : 'fence-or-state-unavailable' );
		}
		ksort( $nodes, SORT_NUMERIC );
		return [
			'status' => 'candidate', 'authoritative' => false, 'direction' => $direction,
			'direct' => self::sortRoles( $roles ), 'nodes' => $nodes,
		] + ( $contract === null ? [] : [ 'fence_matched' => true ] );
	}

	/**
	 * Shared SQL for traversal and the isolated EXPLAIN/latency study.
	 * The old optimizer-chosen join is retained only for comparison.
	 */
	private static function walkSql( IDatabase $db, int $id, string $direction, int $maxRows,
		?string $contract, ?int $now, bool $legacyPlan ): string {
		[ $from, $to ] = self::validate( $id, $direction, $maxRows );
		$condition = self::readCondition( $db, $contract, $now );
		$pages = $db->tableName( GraphStore::PAGES );
		$edges = $db->tableName( GraphStore::EDGES );
		$fields = self::nodeFields( 's' );
		// Use a wide anchor on MariaDB; a small integer literal must not
		// determine the width of all recursively produced page IDs.
		$anchor = $db->getType() === 'mysql' ? "CAST($id AS UNSIGNED)" : "CAST($id AS INTEGER)";
		$recursiveFrom = "$edges AS e JOIN reachable AS r ON e.$from=r.id";
		$outerEdges = "$edges AS e";
		$resolved = 'e.wage_child IS NOT NULL';
		if ( !$legacyPlan && $db->getType() === 'mysql' ) {
			// Start at the current frontier, not a range scan of all
			// non-null children on every recursive step. The two index
			// names are part of our own graph schema, not core MW indexes.
			$index = $direction === 'up' ? 'wage_child_parent' : 'PRIMARY';
			$outerEdges .= ' FORCE INDEX (' . $db->addIdentifierQuotes( $index ) . ')';
			$recursiveFrom = "reachable AS r STRAIGHT_JOIN $outerEdges ON e.$from=r.id";
			if ( $direction === 'up' ) {
				// Equality to a non-null reachable ID already implies
				// wage_child IS NOT NULL. A redundant range predicate
				// must not compete with the intended equality lookup.
				$resolved = '1=1';
			}
		}
		return "WITH RECURSIVE reachable(id) AS (
			SELECT $anchor WHERE ($condition)
			UNION
			SELECT e.$to FROM $recursiveFrom
			WHERE $resolved
		)
		SELECT r.id AS reached_id, $fields, e.$to AS neighbor,
			e.wage_type AS role, e.wage_resolution AS resolution
		FROM reachable AS r
		LEFT JOIN $pages AS s ON s.wagp_page=r.id
		LEFT JOIN $outerEdges ON e.$from=r.id AND ($resolved)
		LIMIT " . ( $maxRows + 1 );
	}

	/** Diagnostic only; execute EXPLAIN on exactly the statement used by walk. */
	public static function explainWalk( IDatabase $db, int $id, string $direction = 'up',
		int $maxRows = self::MAX_ROWS, ?string $contract = null, ?int $now = null,
		bool $legacyPlan = false ): array {
		if ( $db->getType() !== 'mysql' ) {
			throw new \InvalidArgumentException( 'EXPLAIN comparison requires MariaDB/MySQL' );
		}
		$sql = self::walkSql( $db, $id, $direction, $maxRows, $contract, $now, $legacyPlan );
		$plan = [];
		foreach ( $db->query( "EXPLAIN $sql", __METHOD__ ) as $row ) {
			$plan[] = (array)$row;
		}
		return $plan;
	}

	/**
	 * One deduplicating recursive CTE, then PHP breadth-first search.
	 *
	 * The CTE stores IDs only, so cycles and multiple paths do not enumerate
	 * paths in SQL. The outer query returns every outgoing edge in the
	 * requested traversal direction, even if its other endpoint lacks state.
	 * PHP verifies closure (also rejecting a silently truncated CTE) and
	 * computes distances and selected paths without extra SQL queries.
	 *
	 * The final legacyPlan flag exists only for paired benchmark comparison;
	 * it changes neither the fence nor the graph/edge validation.
	 */
	public static function walk( IDatabase $db, int $id, string $direction = 'up',
		int $maxRows = self::MAX_ROWS, ?string $contract = null, ?int $now = null,
		bool $legacyPlan = false ): array {
		self::validate( $id, $direction, $maxRows );
		if ( !in_array( $db->getType(), [ 'mysql', 'sqlite' ], true ) ) {
			return self::unavailable( 'unsupported-database' );
		}
		$sql = self::walkSql( $db, $id, $direction, $maxRows, $contract, $now, $legacyPlan );
		$rows = $db->query( $sql, __METHOD__ );

		$nodes = $adjacency = $observed = [];
		$direct = self::emptyRoles();
		$count = 0;
		foreach ( $rows as $row ) {
			if ( ++$count > $maxRows ) {
				return self::unavailable( 'row-budget' );
			}
			$source = (int)$row->reached_id;
			$node = self::node( $row );
			if ( $node === null ) {
				return self::unavailable( 'missing-or-invalid-state' );
			}
			$nodes[$source] = $node;
			if ( $row->neighbor !== null ) {
				$neighbor = (int)$row->neighbor;
				$role = (int)$row->role;
				$adjacency[$source][$neighbor] = true;
				$observed[] = [ $source, $neighbor, $role, $row->resolution ];
				if ( $source === $id && isset( $direct[$role] ) ) {
					$direct[$role][$neighbor] = true;
				}
			}
		}
		if ( !isset( $nodes[$id] ) ) {
			return self::unavailable( $contract === null ? 'missing-or-invalid-state' : 'fence-or-state-unavailable' );
		}
		foreach ( $observed as [ $source, $neighbor, $role, $resolution ] ) {
			if ( !isset( $nodes[$neighbor] ) ) {
				return self::unavailable( 'incomplete-closure' );
			}
			[ $parent, $child ] = $direction === 'up' ?
				[ $nodes[$neighbor], $nodes[$source] ] : [ $nodes[$source], $nodes[$neighbor] ];
			if ( !self::validEdge( $role, $parent, $child, $resolution ) ) {
				return self::unavailable( 'invalid-edge' );
			}
		}
		unset( $observed );
		// Stable neighbor order gives deterministic shortest paths even if
		// the SQL engine produces rows in a different order.
		foreach ( $adjacency as &$neighbors ) {
			$neighbors = array_keys( $neighbors );
			sort( $neighbors, SORT_NUMERIC );
		}
		unset( $neighbors );
		$distance = [ $id => 0 ];
		$predecessor = [];
		$queue = [ $id ];
		$cycle = false;
		for ( $i = 0; $i < count( $queue ); $i++ ) {
			$current = $queue[$i];
			foreach ( $adjacency[$current] ?? [] as $neighbor ) {
				if ( $neighbor === $id ) {
					$cycle = true;
				}
				if ( !isset( $distance[$neighbor] ) ) {
					$distance[$neighbor] = $distance[$current] + 1;
					$predecessor[$neighbor] = $current;
					$queue[] = $neighbor;
				}
			}
		}
		if ( count( $distance ) !== count( $nodes ) ) {
			return self::unavailable( 'incomplete-closure' );
		}
		ksort( $nodes, SORT_NUMERIC );
		ksort( $distance, SORT_NUMERIC );
		$roots = $paths = [];
		if ( $direction === 'up' ) {
			foreach ( $distance as $nodeId => $depth ) {
				if ( $nodes[$nodeId]['kind'] === RelationRows::DEBATE ) {
					$roots[$nodeId] = $depth;
				}
			}
			// Renderer keeps parent chains shorter than four pages, then
			// appends the subject: at most three edges including the subject.
			$selected = array_filter( $roots, static fn ( int $depth ): bool => $depth <= 3 );
			if ( !$selected && $roots ) {
				$best = null;
				foreach ( $roots as $root => $depth ) {
					// MediaWiki canonical display text uses spaces, not DB-key
					// underscores. Use that text for the bytewise title tie.
					$label = str_replace( '_', ' ', $nodes[$root]['title'] );
					$bestLabel = $best === null ? '' : str_replace( '_', ' ', $nodes[$best]['title'] );
					if ( $best === null || $depth < $roots[$best] ||
						( $depth === $roots[$best] && strcmp( $label, $bestLabel ) < 0 ) ) {
						$best = $root;
					}
				}
				$selected[$best] = $roots[$best];
			}
			foreach ( $selected as $root => $depth ) {
				$path = [ $root ];
				$cursor = $root;
				while ( $cursor !== $id ) {
					$cursor = $predecessor[$cursor];
					$path[] = $cursor;
				}
				$paths[$root] = $path;
			}
		}
		return [
			'status' => 'candidate', 'authoritative' => false, 'direction' => $direction,
			'nodes' => $nodes, 'distances' => $distance, 'cycle_member' => $cycle,
			'direct' => self::sortRoles( $direct ), 'roots' => $roots,
			'selected_paths' => $paths,
		] + ( $contract === null ? [] : [ 'fence_matched' => true ] );
	}
}
