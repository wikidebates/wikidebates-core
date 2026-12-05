<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

/** Pure conversion of the existing ordered native map projection. */
final class RelationRows {
	public const DEBATE = 1;
	public const ARGUMENT = 2;
	public const PRO = 1;
	public const CON = 2;
	public const JUSTIFICATION = 3;
	public const OBJECTION = 4;
	private const REDIRECT_LIMIT = 6;

	/**
	 * $normalize returns the local main-namespace DB key or null.
	 * $lookup returns the observed state, public ID/revision (or null),
	 * and normalized redirect destination (or null).
	 *
	 * This is candidate data, never proof that every parent is indexed.
	 * @return array{kind:int,edges:array}|null
	 */
	public static function build( array $data, string $language, callable $normalize, callable $lookup ): ?array {
		$kind = match ( $data['kind'] ?? null ) {
			'debate' => self::DEBATE,
			'argument' => self::ARGUMENT,
			default => null,
		};
		if ( $kind === null || !in_array( $language, [ 'fr', 'en' ], true ) ||
			( $data['language'] ?? null ) !== $language ) {
			return null;
		}
		$edges = [];
		$memo = [];
		$lookupOnce = static function ( string $key ) use ( &$memo, $lookup ): array {
			return $memo[$key] ??= $lookup( $key );
		};
		foreach ( [ 'left', 'right' ] as $side => $column ) {
			$items = $data[$column] ?? null;
			if ( !is_array( $items ) || !array_is_list( $items ) ) {
				return null;
			}
			foreach ( $items as $position => $item ) {
				if ( !is_array( $item ) || !is_string( $item['page'] ?? null ) ||
					!is_string( $item['title'] ?? null ) ) {
					return null;
				}
				// The page, not the displayed label, identifies the child.
				$raw = $item['page'];
				if ( !preg_match( '//u', $raw ) || str_contains( $raw, "\0" ) ) {
					return null;
				}
				$key = $normalize( $raw );
				$edges[] = [
					'wage_type' => ( $kind === self::DEBATE ? self::PRO : self::JUSTIFICATION ) + $side,
					'wage_position' => $position + 1,
					'wage_target_raw' => $raw,
					'wage_target_title' => $key,
				] + self::resolve( $key, $lookupOnce );
			}
		}
		return [ 'kind' => $kind, 'edges' => $edges ];
	}

	private static function resolve( ?string $key, callable $lookup ): array {
		$direct = $directRevision = $child = null;
		$trace = [];
		$seen = [];
		$redirected = false;
		$status = 'invalid';
		for ( $i = 0; $i < self::REDIRECT_LIMIT; $i++ ) {
			if ( $key === null ) {
				$status = $redirected ? 'invalid-redirect' : 'invalid';
				break;
			}
			if ( isset( $seen[$key] ) ) {
				$status = 'redirect-cycle';
				break;
			}
			$seen[$key] = true;
			$record = $lookup( $key );
			$state = $record['status'];
			$id = $record['id'] ?? null;
			$revision = $record['revision'] ?? null;
			if ( $i === 0 ) {
				$direct = $id;
				$directRevision = $revision;
			}
			$trace[] = [ 'title' => $key, 'id' => $id, 'revision' => $revision, 'status' => $state ];
			switch ( $state ) {
				case 'redirect':
					$redirected = true;
					$key = $record['redirect'] ?? null;
					$status = 'redirect-limit';
					continue 2;
				case 'argument':
					if ( !is_int( $id ) || $id < 1 || !is_int( $revision ) || $revision < 1 ) {
						throw new \UnexpectedValueException( 'Argument resolution without a public revision' );
					}
					$child = $id;
					$status = 'argument';
					break 2;
				case 'missing':
					$status = $redirected ? 'broken-redirect' : 'missing';
					break 2;
				case 'wrong-kind':
				case 'unverified':
					$status = $state;
					break 2;
				default:
					throw new \UnexpectedValueException( 'Unknown graph resolution state' );
			}
		}
		return [
			'wage_target_page' => $direct,
			'wage_target_revision' => $directRevision,
			'wage_child' => $child,
			'wage_resolution' => $status,
			// A direct observation is reconstructible from the indexed columns.
			'wage_trace' => $redirected ? json_encode( $trace, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) : null,
		];
	}
}
