<?php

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
	public static function expected( IDatabase $db ): array {
		$rows = [];
		$add = static function ( int $source, int $namespace, string $title, int $page,
			string $reason ) use ( &$rows ): void {
			if ( !self::validId( $source ) || !self::validId( $page, true ) ||
				( $title === '' ? ( $page === 0 || $namespace !== NS_MAIN ) :
					!self::validName( $namespace, $title ) ) ) {
				throw new UnexpectedValueException( 'invalid-observation' );
			}
			$row = compact( 'source', 'namespace', 'title', 'page', 'reason' );
			$rows[self::key( $row )] = $row;
			if ( count( $rows ) > self::MAX_ROWS ) {
				throw new UnexpectedValueException( 'index-budget' );
			}
		};
		$states = $edges = 0;
		try {
			foreach ( $db->newSelectQueryBuilder()->select( [ 'wagp_page', 'wagp_title', 'wagp_dependencies' ] )
				->from( GraphStore::PAGES )->limit( self::MAX_STATES + 1 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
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
			foreach ( $db->newSelectQueryBuilder()->select( [
				'wage_parent', 'wage_target_title', 'wage_target_page', 'wage_target_revision',
				'wage_child', 'wage_resolution', 'wage_trace',
			] )->from( GraphStore::EDGES )->limit( self::MAX_EDGES + 1 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
				if ( ++$edges > self::MAX_EDGES ) {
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
