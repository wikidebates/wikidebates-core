<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/** Keyset enumeration for an explicitly bounded audit, not a coverage seal. */
final class GraphInventory {
	/**
	 * Explicit upgrade of a completed owned installation. Resume only an
	 * exactly bound verified scan; never adopt a cursor from another runtime.
	 * The caller persists this state atomically before refreshing any rows.
	 */
	public static function migrationState( array $previous, array $binding, int $through, bool $restart = false ): array {
		$identity = array_diff_key( $binding, [ 'runtime_sha256' => true ] );
		foreach ( $identity as $key => $value ) {
			if ( ( $previous[$key] ?? null ) !== $value ) {
				throw new \RuntimeException( 'Migration installation binding differs' );
			}
		}
		$runtime = $previous['runtime_sha256'] ?? null;
		if ( !is_string( $runtime ) || !preg_match( '/^[0-9a-f]{64}$/D', $runtime ) || $through < 0 ||
			!is_bool( $previous['scan_complete'] ?? null ) ) {
			throw new \RuntimeException( 'Invalid previous migration state' );
		}
		$isMigration = ( $previous['migration'] ?? null ) === 'verified-refresh-v1';
		if ( $isMigration && $runtime === $binding['runtime_sha256'] && !$restart ) {
			return $previous;
		}
		if ( !$previous['scan_complete'] && !( $isMigration && $restart ) ) {
			throw new \RuntimeException( 'Finish the previous bound scan or explicitly restart its verified migration' );
		}
		return $binding + [ 'migration' => 'verified-refresh-v1', 'previous_runtime_sha256' => $runtime,
			'through' => $through, 'after' => 0, 'scan_complete' => false ];
	}

	private static function sources( bool $installed ): array {
		$sources = [ [ 'page', 'page_id', [ 'page_namespace' => NS_MAIN ] ] ];
		if ( $installed ) {
			$sources[] = [ GraphStore::PAGES, 'wagp_page', [] ];
			$sources[] = [ GraphStore::EDGES, 'wage_parent', [] ];
		}
		return $sources;
	}

	/** Include orphaned state and edges, not just pages that still exist. */
	public static function upperBound( IDatabase $db, bool $installed ): int {
		$maximum = 0;
		foreach ( self::sources( $installed ) as [ $table, $id, $conditions ] ) {
			$value = $db->newSelectQueryBuilder()->select( $id )->from( $table )
				->where( $conditions )->orderBy( $id, 'DESC' )->limit( 1 )
				->caller( __METHOD__ )->fetchField();
			$maximum = max( $maximum, (int)$value );
		}
		return $maximum;
	}

	/** Return a sorted union of at most $limit IDs without loading the inventory. */
	public static function nextIds( IDatabase $db, bool $installed, int $after, int $through, int $limit ): array {
		if ( $after < 0 || $through < 0 || $limit < 1 || $limit > 500 ) {
			throw new \InvalidArgumentException( 'Invalid inventory bounds' );
		}
		if ( $after >= $through ) {
			return [];
		}
		$ids = [];
		foreach ( self::sources( $installed ) as [ $table, $id, $conditions ] ) {
			$query = $db->newSelectQueryBuilder()->select( $id )->from( $table )
				->where( $conditions )->andWhere( [
					$db->expr( $id, '>', $after ), $db->expr( $id, '<=', $through ),
				] )->orderBy( $id )->limit( $limit )->caller( __METHOD__ );
			if ( $table === GraphStore::EDGES ) {
				$query->groupBy( $id );
			}
			foreach ( $query->fetchFieldValues() as $value ) {
				$ids[(int)$value] = true;
			}
		}
		$keys = array_keys( $ids );
		sort( $keys, SORT_NUMERIC );
		return array_slice( $keys, 0, $limit );
	}
}
