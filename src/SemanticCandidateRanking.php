<?php

namespace MediaWiki\Extension\Wikidebates;

/** Merge two already validated rankings without comparing incompatible raw scores. */
final class SemanticCandidateRanking {
	public static function merge( array $lexical, array $semantic ): array {
		if ( !$semantic ) {
			return array_slice( $lexical, 0, 5 );
		}
		// Prefer three semantic and two lexical positions, filling empty positions
		// from the other source. Within each source preserve its original ranking.
		$queues = [ $semantic, $lexical ];
		$fresh = [];
		foreach ( $semantic as $item ) {
			$fresh[self::pageId( $item )] = $item;
		}
		$seen = [];
		$result = [];
		foreach ( [ 0, 1, 0, 1, 0 ] as $preferred ) {
			foreach ( [ $preferred, 1 - $preferred ] as $source ) {
				while ( $queues[$source] ) {
					$item = array_shift( $queues[$source] );
					$id = self::pageId( $item );
					if ( isset( $seen[$id] ) ) {
						continue;
					}
					$seen[$id] = true;
					// When both paths found the page, use the primary-validated
					// semantic item even if the lexical ranking supplied the slot.
					$result[] = $fresh[$id] ?? $item;
					continue 3;
				}
			}
			break;
		}
		return $result;
	}

	private static function pageId( array $item ): string {
		return explode( ':', $item['selection'], 2 )[0];
	}
}
