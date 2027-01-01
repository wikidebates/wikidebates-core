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
	 * $lookupInitial optionally supplies records keyed by distinct direct titles.
	 * Redirect hops outside that batch use the same memoized $lookup.
	 * This is candidate data, never proof that every parent is indexed.
	 * @return array{kind:int,edges:array}|null
	 */
	public static function build( array $data, string $language, callable $normalize, callable $lookup,
		?callable $lookupInitial = null ): ?array {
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
		$initial = [];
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
				if ( $key !== null ) {
					$initial[$key] = $key;
				}
				$edges[] = [
					'wage_type' => ( $kind === self::DEBATE ? self::PRO : self::JUSTIFICATION ) + $side,
					'wage_position' => $position + 1,
					'wage_target_raw' => $raw,
					'wage_target_title' => $key,
				];
			}
		}
		if ( $lookupInitial !== null && $initial ) {
			$memo = $lookupInitial( array_values( $initial ) );
		}
		foreach ( $edges as &$edge ) {
			$edge += self::resolve( $edge['wage_target_title'], $lookupOnce );
		}
		unset( $edge );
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

	/**
	 * Reconstruct the consulted names from compact direct rows and redirect
	 * traces. A missing terminal name is evidence too. Inconsistent observations
	 * within one source must never be treated as a coherent snapshot.
	 *
	 * @return list<array>|null
	 */
	public static function targetObservations( array $edges ): ?array {
		$observations = [];
		foreach ( $edges as $row ) {
			$title = $row['wage_target_title'];
			if ( $title === null ) {
				if ( $row['wage_resolution'] !== 'invalid' || $row['wage_trace'] !== null ||
					$row['wage_target_page'] !== null || $row['wage_target_revision'] !== null ||
					$row['wage_child'] !== null ) {
					return null;
				}
				continue;
			}
			if ( $row['wage_trace'] !== null ) {
				$trace = json_decode( $row['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
				if ( !is_array( $trace ) || !array_is_list( $trace ) || !$trace ||
					count( $trace ) > self::REDIRECT_LIMIT ||
					( $trace[0]['title'] ?? null ) !== $title ||
					( $trace[0]['status'] ?? null ) !== 'redirect' ||
					( $trace[0]['id'] ?? null ) !== $row['wage_target_page'] ||
					( $trace[0]['revision'] ?? null ) !== $row['wage_target_revision'] ) {
					return null;
				}
			} else {
				$trace = [ [
					'title' => $title, 'id' => $row['wage_target_page'],
					'revision' => $row['wage_target_revision'], 'status' => $row['wage_resolution'],
				] ];
			}
			foreach ( $trace as $entry ) {
				$key = $entry['title'] ?? null;
				$state = $entry['status'] ?? null;
				$id = $entry['id'] ?? null;
				$revision = $entry['revision'] ?? null;
				if ( !is_string( $key ) || $key === '' ||
					!in_array( $state, [ 'argument', 'redirect', 'wrong-kind', 'missing', 'unverified' ], true ) ) {
					return null;
				}
				if ( $state === 'missing' || ( $state === 'unverified' && $id === null ) ) {
					if ( $id !== null || $revision !== null ) {
						return null;
					}
					$expected = $state === 'missing' ? 'missing' : 'not-public';
				} else {
					if ( !is_int( $id ) || $id < 1 || !is_int( $revision ) || $revision < 1 ) {
						return null;
					}
					$expected = 'public';
				}
				// Prefix the array key: numeric wiki titles are valid names.
				$index = 't:' . $key;
				$observation = [ 'title' => $key, 'status' => $expected, 'id' => $id, 'revision' => $revision ];
				if ( isset( $observations[$index] ) && $observations[$index] !== $observation ) {
					return null;
				}
				$observations[$index] = $observation;
			}
		}
		return array_values( $observations );
	}

	/**
	 * A terminal revision records when its type was observed, not a
	 * relationship. Compare the actual ordered typed relations and retain
	 * all redirect-hop identities. The caller must independently verify
	 * current target identities and kinds before accepting this comparison.
	 */
	public static function sameTopology( array $before, array $after ): bool {
		$relations = static function ( array $rows ): ?array {
			if ( self::targetObservations( $rows ) === null ) {
				return null;
			}
			foreach ( $rows as &$row ) {
				if ( !in_array( $row['wage_resolution'], [ 'argument', 'wrong-kind' ], true ) ) {
					continue;
				}
				if ( $row['wage_trace'] === null ) {
					unset( $row['wage_target_revision'] );
				} else {
					$trace = json_decode( $row['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
					unset( $trace[count( $trace ) - 1]['revision'] );
					$row['wage_trace'] = $trace;
				}
			}
			unset( $row );
			return $rows;
		};
		try {
			$left = $relations( $before );
			return $left !== null && $left === $relations( $after );
		} catch ( \JsonException $error ) {
			return false;
		}
	}

	/** Identity checks do not promote an unverified semantic kind to an argument. */
	public static function observationsMatch( array $expected, array $current ): bool {
		if ( count( $expected ) !== count( $current ) ) {
			return false;
		}
		foreach ( $expected as $i => $entry ) {
			$actual = $current[$i] ?? [];
			if ( ( $actual['status'] ?? null ) !== $entry['status'] ) {
				return false;
			}
			if ( $entry['status'] === 'public' &&
				( ( $actual['identity']['pageId'] ?? null ) !== $entry['id'] ||
					( $actual['identity']['revisionId'] ?? null ) !== $entry['revision'] ) ) {
				return false;
			}
		}
		return true;
	}
}
