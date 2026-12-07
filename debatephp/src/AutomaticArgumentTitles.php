<?php

namespace MediaWiki\Extension\DebatePHP;

/** Resolve only automatic labels, keeping the original link targets and order. */
final class AutomaticArgumentTitles {
	private const MAX_KEYS = 1000;
	private const BATCH_SIZE = 200;
	private const MAX_NODES = 6;

	/**
	 * $key: raw page -> validated DB key or null.
	 * $lookup: (list<string> keys, bool redirectsOnly) -> rows keyed by DB key.
	 * A row is direct (label,id,revision), redirect (target,id,revision),
	 * or uncertain. Absent rows mean not-a-redirect in the first lookup,
	 * and missing in later lookups. A null target is a known unsupported
	 * redirect; no resolution is attempted for it.
	 * $depend: (key, page ID, revision ID) -> register native dependency.
	 * $preventCache: () -> forbid caching of uncertain or resolved alias labels.
	 */
	public static function resolve( array $columns, callable $key, callable $lookup,
		callable $depend, callable $preventCache ): array {
		$keys = [];
		$positions = [];
		foreach ( [ 'left', 'right' ] as $side ) {
			foreach ( $columns[$side] as $i => $item ) {
				if ( ( $item['automaticTitle'] ?? false ) !== true ) {
					continue;
				}
				$name = $key( $item['page'] );
				if ( $name === null ) {
					continue;
				}
				$keys[$name] = true;
				$positions[] = [ $side, $i, $name ];
			}
		}
		if ( !$keys ) {
			return $columns;
		}
		if ( count( $keys ) > self::MAX_KEYS ) {
			$preventCache();
			return $columns;
		}
		// The common case costs a single bounded indexed query, with no
		// permission checks or transclusion dependencies for direct targets.
		$rows = self::fetch( array_keys( $keys ), true, $lookup );
		$chains = [];
		foreach ( $keys as $name => $_ ) {
			if ( isset( $rows[$name] ) ) {
				$chains[$name] = [ 'next' => (string)$name, 'seen' => [] ];
			}
		}
		$resolved = [];
		$deps = [];
		$unsafe = false;
		for ( $depth = 0; $depth < self::MAX_NODES && $chains; $depth++ ) {
			$need = [];
			foreach ( $chains as $chain ) {
				if ( !array_key_exists( $chain['next'], $rows ) ) {
					$need[$chain['next']] = true;
				}
			}
			if ( $need ) {
				$loaded = self::fetch( array_keys( $need ), false, $lookup );
				foreach ( $need as $name => $_ ) {
					$rows[$name] = $loaded[$name] ?? [ 'status' => 'missing' ];
				}
			}
			foreach ( $chains as $origin => &$chain ) {
				$name = $chain['next'];
				if ( isset( $chain['seen'][$name] ) ) {
					unset( $chains[$origin] );
					continue;
				}
				$chain['seen'][$name] = true;
				$row = $rows[$name];
				$status = $row['status'] ?? 'uncertain';
				if ( $status === 'missing' ) {
					$deps[$name] = [ 0, 0 ];
				} elseif ( in_array( $status, [ 'direct', 'redirect' ], true ) &&
					( $row['id'] ?? 0 ) > 0 && ( $row['revision'] ?? 0 ) > 0 ) {
					$deps[$name] = [ (int)$row['id'], (int)$row['revision'] ];
					if ( $status === 'redirect' && is_string( $row['target'] ?? null ) && $row['target'] !== '' ) {
						$chain['next'] = $row['target'];
						continue;
					}
					if ( $status === 'direct' && $depth > 0 && is_string( $row['label'] ?? null ) && $row['label'] !== '' ) {
						$resolved[$origin] = $row['label'];
					}
				} else {
					$unsafe = true;
				}
				unset( $chains[$origin] );
			}
			unset( $chain );
		}
		foreach ( $deps as $name => [ $id, $revision ] ) {
			$depend( (string)$name, $id, $revision );
		}
		// Until visibility-driven backlink purges are verified for every HTML
		// cache layer, never publish a resolved redirect label in shared HTML.
		// Cold compact-map projections are independent and remain cacheable.
		if ( $unsafe || $resolved ) {
			$preventCache();
		}
		foreach ( $positions as [ $side, $i, $name ] ) {
			if ( isset( $resolved[$name] ) ) {
				$columns[$side][$i]['title'] = $resolved[$name];
			}
		}
		return $columns;
	}

	private static function fetch( array $keys, bool $redirectsOnly, callable $lookup ): array {
		$result = [];
		foreach ( array_chunk( $keys, self::BATCH_SIZE ) as $chunk ) {
			$result += $lookup( array_map( 'strval', $chunk ), $redirectsOnly );
		}
		return $result;
	}
}
