<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Staging-only reverse dependency discovery for a bounded dirty batch.
 * Uses stored observations, including missing titles, not pagelinks alone.
 *
 * A targeted scope is a list of candidates to refresh, not a coverage proof.
 * Unobserved parser inputs and absent sources still require separate validation.
 * Never called by a renderer or a live mutation hook.
 */
final class GraphRepairScope {
	private const MAX_STATES = 100000;
	private const MAX_EDGES = 250000;

	private static function full( string $reason ): array {
		return [ 'mode' => 'full', 'reason' => $reason, 'sources' => [], 'scanned' => [] ];
	}

	private static function nameKey( int $namespace, string $title ): string {
		return $namespace . ':' . $title;
	}

	private static function validName( $namespace, $title ): bool {
		return is_int( $namespace ) && $namespace >= 0 && is_string( $title ) &&
			$title !== '' && strlen( $title ) <= 255 && !str_contains( $title, "\0" ) &&
			preg_match( '//u', $title ) === 1;
	}

	/**
	 * Plan one bounded batch on the primary. Do not acknowledge its entries
	 * from this plan: observations and graph rows can change after the scan.
	 *
	 * @return array{mode:string,reason:string,sources:array,scanned:array}
	 */
	public static function plan( IDatabase $db, array $changes ): array {
		if ( count( $changes ) > 500 ) {
			throw new \InvalidArgumentException( 'At most 500 journal identities per plan' );
		}
		if ( !$changes ) {
			return [ 'mode' => 'targeted', 'reason' => 'empty-batch', 'sources' => [], 'scanned' => [] ];
		}
		$changedIds = $names = $nameConditions = $sources = [];
		$mark = static function ( int $id, string $reason ) use ( &$sources ): void {
			if ( $id < 1 ) {
				throw new \UnexpectedValueException( 'Invalid staged source ID' );
			}
			$sources[$id][$reason] = true;
		};
		$addIdentity = static function ( int $namespace, string $title, int $id ) use ( &$changedIds, &$names ): void {
			$changedIds[$id] = true;
			$names[self::nameKey( $namespace, $title )] = true;
		};
		foreach ( $changes as $entry ) {
			$namespace = $entry['namespace'] ?? null;
			$title = $entry['title'] ?? null;
			$id = $entry['page'] ?? null;
			if ( $namespace === -2 && $title === '' && $id === 0 ) {
				return self::full( 'global-change' );
			}
			if ( !self::validName( $namespace, $title ) || !is_int( $id ) || $id < 1 ) {
				return self::full( 'invalid-change' );
			}
			$addIdentity( $namespace, $title, $id );
			$nameConditions[$namespace][$title] = true;
			// Retain the old ID even if the page moved, was deleted, or its
			// name was reused. Non-main IDs can still have obsolete state.
			$mark( $id, 'changed-identity' );
		}

		// Consult current names AND IDs. Never resolve a renamed page solely
		// via a potentially stale Title object or a cached link target.
		$conditions = [
			$db->makeList( [ 'page_id' => array_keys( $changedIds ) ], IDatabase::LIST_AND ),
			$db->makeWhereFrom2d( $nameConditions, 'page_namespace', 'page_title' ),
		];
		$rows = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )->where( $db->makeList( $conditions, IDatabase::LIST_OR ) )
			->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			$id = (int)$row->page_id;
			$addIdentity( (int)$row->page_namespace, $row->page_title, $id );
			$mark( $id, 'current-identity' );
		}

		$matches = static function ( int $namespace, string $title, ?int $id ) use ( &$changedIds, &$names ): bool {
			return isset( $names[self::nameKey( $namespace, $title )] ) ||
				( $id !== null && isset( $changedIds[$id] ) );
		};
		$scanned = [ 'states' => 0, 'edges' => 0, 'redirect_traces' => 0 ];

		// One bounded background scan per dirty batch. No added dependency
		// table and no reliance on templatelinks, which may be stale or omit
		// previously missing names. A malformed record forces full audit.
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'wagp_page', 'wagp_title', 'wagp_dependencies' ] )->from( GraphStore::PAGES )
			->limit( self::MAX_STATES + 1 )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			if ( ++$scanned['states'] > self::MAX_STATES ) {
				return self::full( 'state-budget' );
			}
			$source = (int)$row->wagp_page;
			if ( !self::validName( NS_MAIN, $row->wagp_title ) ) {
				return self::full( 'invalid-source-title' );
			}
			if ( $matches( NS_MAIN, $row->wagp_title, $source ) ) {
				$mark( $source, 'stored-source' );
			}
			try {
				$dependencies = json_decode( $row->wagp_dependencies, true, 512, JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				return self::full( 'invalid-dependencies' );
			}
			if ( !is_array( $dependencies ) || !array_is_list( $dependencies ) ) {
				return self::full( 'invalid-dependencies' );
			}
			foreach ( $dependencies as $dep ) {
				if ( !is_array( $dep ) || !self::validName( $dep['namespace'] ?? null, $dep['title'] ?? null ) ||
					!is_int( $dep['page'] ?? null ) || $dep['page'] < 0 ||
					!is_int( $dep['revision'] ?? null ) || $dep['revision'] < 0 ||
					!is_string( $dep['fingerprint'] ?? null ) ||
					( $dep['page'] === 0 ? ( $dep['revision'] !== 0 || $dep['fingerprint'] !== 'missing' ) :
						( $dep['revision'] < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $dep['fingerprint'] ) ) ) ) {
					return self::full( 'invalid-dependencies' );
				}
				if ( $matches( $dep['namespace'], $dep['title'], $dep['page'] ?: null ) ) {
					$mark( $source, 'transclusion' );
				}
			}
		}
		unset( $rows );

		// Direct IDs, title targets (including red links), resolved child IDs
		// and every consulted intermediate alias must be considered. Read
		// only the compact observation columns; raw target text is unneeded.
		$rows = $db->newSelectQueryBuilder()->select( [
			'wage_parent', 'wage_target_title', 'wage_target_page', 'wage_target_revision',
			'wage_child', 'wage_resolution', 'wage_trace',
		] )->from( GraphStore::EDGES )
			->limit( self::MAX_EDGES + 1 )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			if ( ++$scanned['edges'] > self::MAX_EDGES ) {
				return self::full( 'edge-budget' );
			}
			$source = (int)$row->wage_parent;
			$edge = (array)$row;
			foreach ( [ 'wage_target_page', 'wage_target_revision', 'wage_child' ] as $field ) {
				$edge[$field] = $edge[$field] === null ? null : (int)$edge[$field];
			}
			if ( isset( $changedIds[$source] ) ) {
				$mark( $source, 'stored-edge-source' );
			}
			if ( $edge['wage_trace'] !== null ) {
				$scanned['redirect_traces']++;
			}
			try {
				$observations = RelationRows::targetObservations( [ $edge ] );
			} catch ( \JsonException ) {
				return self::full( 'invalid-target-observation' );
			}
			if ( $observations === null ) {
				return self::full( 'invalid-target-observation' );
			}
			foreach ( $observations as $observation ) {
				if ( !self::validName( NS_MAIN, $observation['title'] ) ) {
					return self::full( 'invalid-target-observation' );
				}
				if ( $matches( NS_MAIN, $observation['title'], $observation['id'] ) ) {
					$mark( $source, $edge['wage_trace'] === null ? 'target' : 'redirect-chain' );
				}
			}
			if ( $edge['wage_child'] !== null && isset( $changedIds[$edge['wage_child']] ) ) {
				$mark( $source, 'resolved-child' );
			}
		}
		ksort( $sources, SORT_NUMERIC );
		foreach ( $sources as &$reasons ) {
			$reasons = array_keys( $reasons );
			sort( $reasons, SORT_STRING );
		}
		unset( $reasons );
		return [
			'mode' => 'targeted', 'reason' => 'stored-observations',
			'sources' => $sources, 'scanned' => $scanned,
		];
	}
}
