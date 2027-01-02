<?php

namespace MediaWiki\Extension\Wikidebates;

/** Merge and partition validated rankings without comparing incompatible raw scores. */
final class SemanticCandidateRanking {
	private const VISIBLE_LIMIT = 5;
	private const SEMANTIC_LIMIT = 10;
	private const GAP = 0.02;

	public static function merge( array $lexical, array $semantic, int $limit = self::VISIBLE_LIMIT ): array {
		if ( !$semantic ) {
			return array_slice( $lexical, 0, $limit );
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
		for ( $position = 0; $position < $limit; $position++ ) {
			$preferred = $position === 1 || $position === 3 ? 1 : 0;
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

	/**
	 * Preserve the old interleaving, then retain every extra validated candidate
	 * in a secondary list. A score gap changes presentation, not retrieval.
	 * Lexical hits are eligible for the first five even without an E5 score.
	 * No raw score crosses the public result boundary.
	 *
	 * @return array{similar: array, additionalSimilar?: array}
	 */
	public static function partition( array $lexical, array $semantic, array $preferred = [] ): array {
		$lexical = array_slice( $lexical, 0, self::VISIBLE_LIMIT );
		$semantic = array_slice( $semantic, 0, self::SEMANTIC_LIMIT );
		$preferred = array_slice( $preferred, 0, self::VISIBLE_LIMIT );
		$lexical = array_merge( $preferred, $lexical );
		$eligible = [];
		foreach ( $lexical as $item ) {
			$eligible[self::pageId( $item )] = true;
		}
		$ranked = $semantic;
		usort( $ranked, static fn ( array $a, array $b ): int => $b['score'] <=> $a['score'] );
		$previous = null;
		foreach ( $ranked as $item ) {
			if ( $previous !== null && $previous - $item['score'] >= self::GAP ) {
				break;
			}
			$eligible[self::pageId( $item )] = true;
			$previous = $item['score'];
		}
		// Put the strongest literal match first, then retain the original
		// three semantic / two lexical interleaving whenever both supply hits.
		// The other literal candidates enter the lexical queue, not all five
		// visible slots at once. No semantic candidate is lost.
		$primary = array_slice( $preferred, 0, 1 );
		$seen = [];
		foreach ( $primary as $item ) {
			$seen[self::pageId( $item )] = true;
		}
		$secondary = [];
		foreach ( self::merge( $lexical, $semantic, 2 * self::VISIBLE_LIMIT + self::SEMANTIC_LIMIT ) as $item ) {
			$id = self::pageId( $item );
			if ( isset( $seen[$id] ) ) {
				continue;
			}
			$seen[$id] = true;
			unset( $item['score'] );
			if ( isset( $eligible[$id] ) && count( $primary ) < self::VISIBLE_LIMIT ) {
				$primary[] = $item;
			} else {
				$secondary[] = $item;
			}
		}
		$result = [ 'similar' => $primary ];
		if ( $secondary ) {
			$result['additionalSimilar'] = $secondary;
		}
		return $result;
	}

	private static function pageId( array $item ): string {
		return explode( ':', $item['selection'], 2 )[0];
	}
}
