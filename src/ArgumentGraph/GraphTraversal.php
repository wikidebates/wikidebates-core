<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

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
			$row->{$prefix . 'node_format'} !== GraphStore::RELATION_FORMAT ) {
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
	private static function readCondition( IDatabase $db, ?string $contract, ?int $now, ?int $epoch = null ): string {
		if ( ( $contract === null ) !== ( $now === null ) || ( $epoch !== null && $contract === null ) ) {
			throw new \InvalidArgumentException( 'Fence requires both a contract and an observation time' );
		}
		return $contract === null ? '1=1' : GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch );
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
		return self::directObserved( $db, $id, $direction, $maxRows, $contract, $now, null );
	}

	/** Same indexed read and validation, optionally bound to one repair epoch. */
	private static function directObserved( IDatabase $db, int $id, string $direction, int $maxRows,
		?string $contract, ?int $now, ?int $epoch ): array {
		[ $from, $to ] = self::validate( $id, $direction, $maxRows );
		$condition = self::readCondition( $db, $contract, $now, $epoch );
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
		] + ( $contract === null ? [] : [ 'fence_matched' => true ] ) +
			( $epoch === null ? [] : [ 'rows_read' => $count ] );
	}

	/**
	 * Bounded adaptive reachability on the RESOLVED staged graph only.
	 *
	 * A candidate false result means that one complete search frontier
	 * was exhausted in this observed graph. It is not a cycle verdict:
	 * source/name/redirect coverage and the final native write fence
	 * are separate prerequisites. Missing endpoints, invalid states,
	 * budget exhaustion and a closed fence never return reachable=false.
	 *
	 * Every statement checks the same contract, time and repair epoch.
	 * An old caller snapshot can still be internally consistent. No
	 * transaction is started, committed or locked by this method.
	 * maxExpanded and maxRows are independent per-direction budgets.
	 */
	public static function reachability( IDatabase $db, int $from, int $to, string $contract, int $now,
		int $maxExpanded = 250, int $maxRows = 1500, ?int $expectedEpoch = null ): array {
		self::validate( $from, 'down', $maxRows );
		self::validate( $to, 'up', $maxRows );
		if ( $maxExpanded < 1 || $maxExpanded > self::MAX_ROWS ) {
			throw new \InvalidArgumentException( 'Invalid expansion budget' );
		}
		if ( !in_array( $db->getType(), [ 'mysql', 'sqlite' ], true ) ) {
			return self::unavailable( 'unsupported-database' );
		}
		$condition = self::readCondition( $db, $contract, $now, $expectedEpoch );
		$pages = $db->tableName( GraphStore::PAGES );
		$change = $db->tableName( GraphChangeJournal::TABLE );
		$fields = self::nodeFields( 's' );
		$endpoints = [];
		$epoch = null;
		$queries = 1;
		foreach ( $db->query( "SELECT $fields, c.wagc_generation AS graph_epoch
			FROM $pages AS s CROSS JOIN $change AS c
			WHERE s.wagp_page IN ($from,$to)
				AND c.wagc_namespace=-1 AND c.wagc_title='' AND c.wagc_page=0
				AND ($condition)", __METHOD__ ) as $row ) {
			$node = self::node( $row );
			if ( $node === null ) {
				return self::unavailable( 'missing-or-invalid-state' );
			}
			$endpoints[(int)$row->node_id] = $node;
			$epoch = (int)$row->graph_epoch;
		}
		if ( !isset( $endpoints[$from], $endpoints[$to] ) || $epoch === null || $epoch < 1 ) {
			return self::unavailable( 'fence-or-state-unavailable' );
		}
		if ( $endpoints[$from]['language'] !== $endpoints[$to]['language'] ) {
			return self::unavailable( 'incompatible-endpoints' );
		}

		$queue = [ 'down' => [ $from ], 'up' => [ $to ] ];
		$seen = [ 'down' => [ $from => true ], 'up' => [ $to => true ] ];
		$expanded = $readRows = [ 'down' => 0, 'up' => 0 ];
		$blocked = [ 'down' => false, 'up' => false ];
		$result = static function ( bool $reachable ) use ( $epoch, &$expanded, &$readRows, &$queries ): array {
			return [
				'status' => 'candidate', 'authoritative' => false, 'reachable' => $reachable,
				'fence_matched' => true, 'repair_epoch' => $epoch, 'expanded' => $expanded,
				'rows_read' => $readRows, 'queries' => $queries,
			];
		};
		if ( $from === $to ) {
			return $result( true );
		}
		while ( true ) {
			$frontiers = [];
			foreach ( [ 'up', 'down' ] as $direction ) {
				if ( $blocked[$direction] ) {
					continue;
				}
				$size = count( $queue[$direction] ) - $expanded[$direction];
				if ( $size === 0 ) {
					// Only a fully expanded, unblocked direction can
					// establish disjointness. A truncated queue cannot.
					return $result( false );
				}
				if ( $expanded[$direction] >= $maxExpanded || $readRows[$direction] >= $maxRows ) {
					$blocked[$direction] = true;
					continue;
				}
				$frontiers[$direction] = $size;
			}
			if ( !$frontiers ) {
				return self::unavailable( 'search-budget' );
			}
			// Prefer the smaller frontier. Tie-break by work already done,
			// then upward (the common large-child cycle-check workload).
			$direction = 'up';
			if ( !isset( $frontiers['up'] ) ||
				( isset( $frontiers['down'] ) && (
					$frontiers['down'] < $frontiers['up'] ||
					( $frontiers['down'] === $frontiers['up'] && $expanded['down'] < $expanded['up'] )
				) ) ) {
				$direction = 'down';
			}
			$other = $direction === 'up' ? 'down' : 'up';
			$id = $queue[$direction][$expanded[$direction]];
			$remaining = $maxRows - $readRows[$direction];
			$queries++;
			$neighbors = self::directObserved( $db, $id, $direction, $remaining, $contract, $now, $epoch );
			if ( $neighbors['status'] !== 'candidate' ) {
				if ( $neighbors['reason'] === 'row-budget' ) {
					// One extra row establishes truncation. No partial
					// adjacency from this query enters the search.
					$readRows[$direction] += $remaining + 1;
					$blocked[$direction] = true;
					continue;
				}
				return $neighbors;
			}
			$expanded[$direction]++;
			$readRows[$direction] += $neighbors['rows_read'];
			foreach ( $neighbors['direct'] as $ids ) {
				foreach ( $ids as $neighbor ) {
					if ( isset( $seen[$other][$neighbor] ) ) {
						return $result( true );
					}
					if ( !isset( $seen[$direction][$neighbor] ) ) {
						$seen[$direction][$neighbor] = true;
						$queue[$direction][] = $neighbor;
					}
				}
			}
		}
	}

	/**
	 * Shared SQL for traversal and the isolated EXPLAIN/latency study.
	 * The old optimizer-chosen join is retained only for comparison.
	 */
	private static function walkSql( IDatabase $db, int|array $id, string $direction, int $maxRows,
		?string $contract, ?int $now, bool $legacyPlan, ?int $expectedEpoch = null,
		?array $publishedScope = null ): string {
		[ $from, $to ] = self::validate( is_array( $id ) ? $id[0] : $id, $direction, $maxRows );
		$condition = $publishedScope === null ? self::readCondition( $db, $contract, $now, $expectedEpoch ) :
			GraphScopedNavigationProof::predicate( $db, $id, $contract, $publishedScope, $now,
				!GraphScopedNavigationProof::isRequestScope( $publishedScope ) );
		$pages = $db->tableName( GraphStore::PAGES );
		$edges = $db->tableName( GraphStore::EDGES );
		$fields = self::nodeFields( 's' );
		if ( $publishedScope !== null ) {
			$fields .= ', s.wagp_valid_until AS scope_until';
		}
		// Use a wide anchor on MariaDB; a small integer literal must not
		// determine the width of all recursively produced page IDs.
		if ( is_array( $id ) ) {
			// The batch caller validates every ID before constructing SQL.
			$ids = implode( ',', $id );
			$seed = "SELECT wagp_page FROM $pages WHERE wagp_page IN ($ids) AND ($condition)";
		} else {
			$anchor = $db->getType() === 'mysql' ? "CAST($id AS UNSIGNED)" : "CAST($id AS INTEGER)";
			$seed = "SELECT $anchor WHERE ($condition)";
		}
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
			$seed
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
		bool $legacyPlan = false, ?int $expectedEpoch = null ): array {
		return self::walkObserved( $db, $id, $direction, $maxRows, $contract, $now, $legacyPlan, $expectedEpoch, null );
	}

	/**
	 * Disposable CLI reference read only. Load the published proof on the
	 * official primary, release that snapshot, then bind its exact bytes
	 * and entire journal in the SAME recursive graph SELECT. The caller
	 * cannot supply a witness or a SQL condition. No HTTP/cache caller.
	 */
	public static function walkPublishedReference( int $id, string $contract, int $maxRows = self::MAX_ROWS ): array {
		$db = GraphStore::database();
		self::validate( $id, 'up', $maxRows );
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() || !in_array( $db->getType(), [ 'mysql', 'sqlite' ], true ) ) {
			return self::unavailable( 'fresh-reference-required' );
		}
		$commit = static fn () => \MediaWiki\MediaWikiServices::getInstance()
			->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$scope = GraphScopedNavigationProof::load( $db, $contract, time() );
		$commit();
		if ( $scope === null ) {
			return self::unavailable( 'publication-unavailable' );
		}
		$result = self::walkObserved( $db, $id, 'up', $maxRows, $contract, time(), false, null, $scope );
		$commit();
		return $scope['valid_until'] <= time() ? self::unavailable( 'expired-publication' ) : $result;
	}

	/**
	 * Actual scoped navigation query on the reader's separate autocommit
	 * primary. The supplied bytes came from a private publication or the current
	 * read-only preparation; the recursive SELECT must match the current
	 * complete journal and dependency seal. No caller-supplied SQL.
	 * The result still requires current identity and permission checks.
	 */
	public static function walkReviewedScope( DBConnRef $db, int $id, string $contract,
		array $scope, int $maxRows = self::MAX_ROWS ): array {
		if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ||
			!GraphScopedNavigationProof::enabledForContract( $contract ) ||
			!isset( $scope['index_seal'] ) ||
			( !isset( $scope['publication'] ) && !GraphScopedNavigationProof::isRequestScope( $scope ) ) ) {
			return self::unavailable( 'reviewed-scope-unavailable' );
		}
		return self::walkObserved( $db, $id, 'up', $maxRows, $contract, time(), false, null, $scope );
	}

	private static function walkObserved( IDatabase $db, int $id, string $direction, int $maxRows,
		?string $contract, ?int $now, bool $legacyPlan, ?int $expectedEpoch, ?array $publishedScope ): array {
		self::validate( $id, $direction, $maxRows );
		if ( !in_array( $db->getType(), [ 'mysql', 'sqlite' ], true ) ) {
			return self::unavailable( 'unsupported-database' );
		}
		$sql = self::walkSql( $db, $id, $direction, $maxRows, $contract, $now, $legacyPlan, $expectedEpoch,
			$publishedScope );
		$rows = $db->query( $sql, __METHOD__ );

		$nodes = $adjacency = $observed = [];
		$direct = self::emptyRoles();
		$count = 0;
		$impact = $publishedScope === null ? [] : array_fill_keys( GraphScopedNavigationProof::incomingImpact( $publishedScope ), true );
		$deadline = $publishedScope['valid_until'] ?? PHP_INT_MAX;
		$currentTitles = array_column( $publishedScope['directional']['current'] ?? [], 'title', 'id' );
		foreach ( $rows as $row ) {
			if ( ++$count > $maxRows ) {
				return self::unavailable( 'row-budget' );
			}
			$source = (int)$row->reached_id;
			if ( $publishedScope !== null ) {
				if ( isset( $impact[$source] ) || (int)$row->scope_until <= $now ) {
					return self::unavailable( 'impacted-or-expired-ancestor' );
				}
				$deadline = min( $deadline, (int)$row->scope_until );
			}
			$node = self::node( $row );
			if ( $node === null ) {
				return self::unavailable( 'missing-or-invalid-state' );
			}
			// Use the independently proved current title before ranking roots and paths.
			if ( isset( $currentTitles[$source] ) ) {
				$node['title'] = $currentTitles[$source];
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
			$selected = self::selectRoots( $roots, $nodes );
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
		if ( $publishedScope !== null && $deadline <= time() ) {
			return self::unavailable( 'expired-publication' );
		}
		return [
			'status' => 'candidate', 'authoritative' => false, 'direction' => $direction,
			'nodes' => $nodes, 'distances' => $distance, 'cycle_member' => $cycle,
			'direct' => self::sortRoles( $direct ), 'roots' => $roots,
			'selected_paths' => $paths,
		] + ( $contract === null ? [] : [ 'fence_matched' => true ] ) +
			( $publishedScope === null ? [] : [ 'scoped_reference_matched' => true ] );
	}

	/** Shared root policy for article navigation and recent-debate ranking. */
	private static function selectRoots( array $roots, array $nodes ): array {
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
		return $selected;
	}

	/**
	 * One deduplicating inverse closure for up to 250 recent sources.
	 * Shared ancestors are fetched once, not once per source. Reuse the
	 * exact single-walk edge and root contracts. Per-source breadth-first
	 * search has a separate work budget, including cycles and diamonds.
	 * No partial list (even for an apparently isolated source) is returned.
	 * Only staged candidates are observed; verify current identity,
	 * permissions and a fresh primary fence separately.
	 */
	public static function walkUpBatch( IDatabase $db, array $ids, int $maxRows = self::MAX_ROWS,
		?string $contract = null, ?int $now = null, ?int $expectedEpoch = null,
		int $maxWork = 1000000, ?int $pathRoot = null ): array {
		if ( !array_is_list( $ids ) || !$ids || count( $ids ) > 250 ||
			$maxWork < 1 || $maxWork > 1000000 ) {
			throw new \InvalidArgumentException( 'Invalid recent graph batch' );
		}
		foreach ( $ids as $id ) {
			if ( !is_int( $id ) ) {
				throw new \InvalidArgumentException( 'Expected integer graph source IDs' );
			}
			self::validate( $id, 'up', $maxRows );
		}
		if ( count( array_unique( $ids ) ) !== count( $ids ) ) {
			throw new \InvalidArgumentException( 'Duplicate graph source IDs' );
		}
		if ( !in_array( $db->getType(), [ 'mysql', 'sqlite' ], true ) ) {
			return self::unavailable( 'unsupported-database' );
		}
		$sql = self::walkSql( $db, $ids, 'up', $maxRows, $contract, $now, false, $expectedEpoch );
		$nodes = $adjacency = $observed = [];
		$count = 0;
		foreach ( $db->query( $sql, __METHOD__ ) as $row ) {
			if ( ++$count > $maxRows ) {
				return self::unavailable( 'row-budget' );
			}
			$id = (int)$row->reached_id;
			$node = self::node( $row );
			if ( $node === null ) {
				return self::unavailable( 'missing-or-invalid-state' );
			}
			$nodes[$id] = $node;
			if ( $row->neighbor !== null ) {
				$neighbor = (int)$row->neighbor;
				$adjacency[$id][$neighbor] = true;
				$observed[] = [ $id, $neighbor, (int)$row->role, $row->resolution ];
			}
		}
		foreach ( $ids as $id ) {
			if ( !isset( $nodes[$id] ) ) {
				return self::unavailable( 'fence-or-state-unavailable' );
			}
		}
		foreach ( $observed as [ $child, $parent, $role, $resolution ] ) {
			if ( !isset( $nodes[$parent] ) ) {
				return self::unavailable( 'incomplete-closure' );
			}
			if ( !self::validEdge( $role, $nodes[$parent], $nodes[$child], $resolution ) ) {
				return self::unavailable( 'invalid-edge' );
			}
		}
		unset( $observed );
		$selected = $covered = $firstHops = [];
		if ( $pathRoot !== null ) {
			self::validate( $pathRoot, 'up', $maxRows );
			foreach ( $adjacency as &$neighbors ) {
				ksort( $neighbors, SORT_NUMERIC );
			}
			unset( $neighbors );
		}
		$work = 0;
		foreach ( $ids as $id ) {
			$distance = [ $id => 0 ];
			$queue = [ $id ];
			$roots = [];
			$predecessor = [];
			for ( $i = 0; $i < count( $queue ); $i++ ) {
				if ( ++$work > $maxWork ) {
					return self::unavailable( 'work-budget' );
				}
				$current = $queue[$i];
				$covered[$current] = true;
				if ( $nodes[$current]['kind'] === RelationRows::DEBATE ) {
					$roots[$current] = $distance[$current];
				}
				foreach ( $adjacency[$current] ?? [] as $parent => $unused ) {
					if ( ++$work > $maxWork ) {
						return self::unavailable( 'work-budget' );
					}
					if ( !isset( $distance[$parent] ) ) {
						$distance[$parent] = $distance[$current] + 1;
						if ( $pathRoot !== null ) {
							$predecessor[$parent] = $current;
						}
						$queue[] = $parent;
					}
				}
			}
			ksort( $roots, SORT_NUMERIC );
			$selected[$id] = self::selectRoots( $roots, $nodes );
			if ( $pathRoot !== null && isset( $selected[$id][$pathRoot] ) ) {
				$firstHops[$id] = $selected[$id][$pathRoot] > 1 ? $predecessor[$pathRoot] : null;
			}
		}
		if ( count( $covered ) !== count( $nodes ) ) {
			return self::unavailable( 'incomplete-closure' );
		}
		return [
			'status' => 'candidate', 'authoritative' => false,
			'nodes' => $nodes, 'selected_roots' => $selected,
			'rows_read' => $count, 'work' => $work,
		] + ( $pathRoot === null ? [] : [ 'selected_first_hops' => $firstHops ] ) +
			( $contract === null ? [] : [ 'fence_matched' => true ] );
	}
}
