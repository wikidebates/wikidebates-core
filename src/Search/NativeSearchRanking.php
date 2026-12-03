<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Full-text ranking: native hits retained, additional sources gated. */
final class NativeSearchRanking {
	public const DEBATE_MODES = [ 'query-title', 'passage-title', 'passage-metadata' ];
	private const FLOORS = [ 'fr' => [ 0.85, 0.82, 0.82 ], 'en' => [ 0.83, 0.81, 0.81 ] ];
	private const STOP = [
		'fr' => 'a au aux avec ce ces cet cette d dans de des du elle elles en est et eux faut il ils j l la le les leur lui m ne nous on ou par pas peut pour qu que qui s se son sur t un une vont vous y',
		'en' => 'a an and are as at be been by can could do does for from had has have how i in is it its may not of on or our should than that the their them there they this to was we were what when where which who will with would you your',
	];

	public static function supports( string $query ): bool {
		return DebateCompletion::supports( $query ) &&
			!preg_match( '/\b(?:AND|OR|NOT)\b/u', $query ) &&
			!preg_match( '/(?:^|\s)-\S/u', $query );
	}

	private static function words( array $tokens, string $language ): array {
		$stop = explode( ' ', self::STOP[$language] ?? '' );
		return array_values( array_unique( array_filter( $tokens, static fn ( string $word ): bool =>
			mb_strlen( $word, 'UTF-8' ) >= 2 && !in_array( $word, $stop, true ) ) ) );
	}

	/** Build only literal quoted terms, and only for multiword queries. */
	public static function relaxedTerm( string $query, string $language ): ?string {
		if ( !self::supports( $query ) ) {
			return null;
		}
		$words = self::words( DebateCompletion::tokens( $query ), $language );
		if ( count( $words ) < 2 || count( $words ) > 8 ) {
			return null;
		}
		return '(' . implode( ' OR ', array_map( static fn ( string $word ): string => '"' . $word . '"', $words ) ) . ')';
	}

	private static function evidence( array $query, array $words, string $title, bool $fuzzy = false ): int {
		$t = DebateCompletion::tokens( $title );
		if ( $query === $t ) {
			return 3;
		}
		for ( $i = 0; $i <= count( $t ) - count( $query ); $i++ ) {
			if ( array_slice( $t, $i, count( $query ) ) === $query ) {
				return 2;
			}
		}
		if ( !$words ) {
			return 0;
		}
		foreach ( $words as $word ) {
			if ( in_array( $word, $t, true ) ) {
				continue;
			}
			if ( !$fuzzy || !self::hasNearWord( $word, $t ) ) {
				return 0;
			}
		}
		return 1;
	}

	/** Preserve every native hit in the candidate pool; never fill a quota with loose OR matches. */
	public static function rank( string $query, string $language, array $native, array $relaxed, int $limit ): array {
		if ( !self::supports( $query ) || $limit < 1 || $limit > 10 ) {
			return [];
		}
		$q = DebateCompletion::tokens( $query );
		$words = self::words( $q, $language );
		$ranked = [];
		$seen = [];
		foreach ( [ $native, $relaxed ] as $source => $items ) {
			foreach ( $items as $rank => $item ) {
				$id = $item['page_id'];
				if ( isset( $seen[$id] ) ) {
					continue;
				}
				$tier = self::evidence( $q, $words, $item['title'] );
				if ( $source === 1 && !$tier ) {
					continue;
				}
				$seen[$id] = true;
				$ranked[] = [ -$tier, $source, $rank, $id, $item ];
			}
		}
		usort( $ranked, static fn ( $a, $b ) => array_slice( $a, 0, 4 ) <=> array_slice( $b, 0, 4 ) );
		return array_column( array_slice( $ranked, 0, $limit ), 4 );
	}

	private static function hasNearWord( string $word, array $tokens ): bool {
		foreach ( $tokens as $token ) {
			if ( self::oneEdit( $word, $token ) ) {
				return true;
			}
		}
		return false;
	}

	/** One completed-word typo, including a transposition; never expand acronyms or numbers. */
	private static function oneEdit( string $a, string $b ): bool {
		if ( !preg_match( '/^\p{L}{5,48}$/uD', $a ) || !preg_match( '/^\p{L}{5,48}$/uD', $b ) ) {
			return false;
		}
		$x = preg_split( '//u', $a, -1, PREG_SPLIT_NO_EMPTY );
		$y = preg_split( '//u', $b, -1, PREG_SPLIT_NO_EMPTY );
		$nx = count( $x );
		$ny = count( $y );
		if ( abs( $nx - $ny ) > 1 ) {
			return false;
		}
		if ( $nx === $ny ) {
			$diff = [];
			for ( $i = 0; $i < $nx; $i++ ) {
				if ( $x[$i] !== $y[$i] ) {
					$diff[] = $i;
				}
			}
			return count( $diff ) === 1 || ( count( $diff ) === 2 && $diff[1] === $diff[0] + 1 &&
				$x[$diff[0]] === $y[$diff[1]] && $x[$diff[1]] === $y[$diff[0]] );
		}
		if ( $nx > $ny ) {
			[ $x, $y ] = [ $y, $x ];
		}
		for ( $i = 0; $i < count( $y ); $i++ ) {
			if ( $x === array_merge( array_slice( $y, 0, $i ), array_slice( $y, $i + 1 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Skip exact titles and short or nonalphabetic single terms. Never used for completion. */
	public static function shouldUseSemantic( string $query, string $language, array $native, array $relaxed ): bool {
		if ( !isset( self::FLOORS[$language] ) || !self::supports( $query ) ) {
			return false;
		}
		$q = DebateCompletion::tokens( $query );
		$words = self::words( $q, $language );
		if ( !$words || !preg_match( '/\p{L}/u', implode( '', $words ) ) ||
			( count( $words ) === 1 && !preg_match( '/^\p{L}{4,}$/uD', $words[0] ) ) ) {
			return false;
		}
		foreach ( [ ...$native, ...$relaxed ] as $item ) {
			if ( $q === DebateCompletion::tokens( $item['title'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Port of the experimental debate fusion. All input candidates must be current and public. */
	public static function rankDebates( string $query, string $language, array $native, array $relaxed,
		array $semantic, int $limit ): array {
		if ( !self::supports( $query ) || !isset( self::FLOORS[$language] ) || $limit < 1 || $limit > 10 ) {
			return [];
		}
		if ( !array_filter( $semantic ) ) {
			return self::rank( $query, $language, $native, $relaxed, $limit );
		}
		$floors = array_combine( self::DEBATE_MODES, self::FLOORS[$language] );
		$byId = $ranks = $scores = [];
		foreach ( [ 'native' => $native, 'relaxed' => $relaxed ] + $semantic as $source => $items ) {
			foreach ( $items as $offset => $item ) {
				$id = $item['page_id'];
				if ( isset( $ranks[$id][$source] ) ||
					( isset( $byId[$id] ) && $byId[$id]['title'] !== $item['title'] ) ) {
					continue;
				}
				$byId[$id] = [ 'page_id' => $id, 'title' => $item['title'], 'url' => $item['url'] ];
				// Preserve original semantic rank when stale candidates were filtered out.
				$ranks[$id][$source] = isset( $floors[$source] ) ? $item['rank'] : $offset + 1;
				if ( isset( $floors[$source] ) ) {
					$scores[$id][$source] = $item['score'];
				}
			}
		}
		$q = DebateCompletion::tokens( $query );
		$words = self::words( $q, $language );
		$result = [];
		foreach ( $byId as $id => $item ) {
			$r = $ranks[$id];
			$tier = self::evidence( $q, $words, $item['title'], true );
			$strong = [];
			$weight = 0.0;
			foreach ( [ 'native' => 1.0, 'relaxed' => 0.25 ] as $source => $w ) {
				if ( isset( $r[$source] ) ) {
					$weight += $w / ( 10 + $r[$source] );
				}
			}
			foreach ( $floors as $mode => $floor ) {
				if ( isset( $r[$mode] ) && $scores[$id][$mode] >= $floor ) {
					$weight += 0.75 / ( 10 + $r[$mode] );
					if ( $r[$mode] <= 5 ) {
						$strong[$mode] = $r[$mode];
					}
				}
			}
			$consensus = isset( $strong['passage-metadata'] ) &&
				( isset( $strong['query-title'] ) || isset( $strong['passage-title'] ) ) && min( $strong ) <= 2;
			if ( !isset( $r['native'] ) && !$tier && !$consensus ) {
				continue;
			}
			$unanimous = count( $strong ) === 3 && max( $strong ) === 1;
			$result[] = [ -$tier, -(int)$unanimous, -(int)$consensus, -$weight, $r['native'] ?? 99, $id, $item ];
		}
		usort( $result, static fn ( $a, $b ) => array_slice( $a, 0, 6 ) <=> array_slice( $b, 0, 6 ) );
		return array_column( array_slice( $result, 0, $limit ), 6 );
	}

	/** Only direct, strong lexical debate matches may provide a parent bonus. */
	public static function hasTitleEvidence( string $query, string $language, string $title ): bool {
		$q = DebateCompletion::tokens( $query );
		return $q && self::evidence( $q, self::words( $q, $language ), $title ) > 0;
	}

	/**
	 * General search, not duplicate detection. One title-vector representation
	 * is weaker evidence than the three debate representations. Preserve native
	 * content hits, corroborate lower semantic scores and cap uncorroborated hits.
	 * Parent evidence is a small ranking bonus, never an admission criterion.
	 */
	public static function rankArguments( string $query, string $language, array $native, array $relaxed,
		array $semantic, array $parentIds, int $limit ): array {
		if ( !self::supports( $query ) || !isset( self::FLOORS[$language] ) || $limit < 1 || $limit > 10 ) {
			return [];
		}
		if ( !$semantic ) {
			return self::rank( $query, $language, $native, $relaxed, $limit );
		}
		$q = DebateCompletion::tokens( $query );
		$words = self::words( $q, $language );
		$high = $language === 'fr' ? 0.89 : 0.88;
		$byId = $ranks = $scores = [];
		foreach ( [ 'native' => $native, 'relaxed' => $relaxed, 'semantic' => $semantic ] as $source => $items ) {
			foreach ( $items as $offset => $item ) {
				$id = $item['page_id'];
				if ( isset( $ranks[$id][$source] ) ||
					( isset( $byId[$id] ) && $byId[$id]['title'] !== $item['title'] ) ) {
					continue;
				}
				$byId[$id] = [ 'page_id' => $id, 'title' => $item['title'], 'url' => $item['url'] ];
				$ranks[$id][$source] = $source === 'semantic' ? $item['rank'] : $offset + 1;
				if ( $source === 'semantic' ) {
					$scores[$id] = $item['score'];
				}
			}
		}
		$ranked = [];
		foreach ( $byId as $id => $item ) {
			$r = $ranks[$id];
			$tier = self::evidence( $q, $words, $item['title'] );
			$score = $scores[$id] ?? -1.0;
			$semRank = $r['semantic'] ?? 99;
			$corroborated = $score >= 0.86 && $semRank <= 10 &&
				( $tier > 0 || isset( $r['native'] ) || isset( $r['relaxed'] ) );
			$semanticOnly = !$tier && !isset( $r['native'] ) && !isset( $r['relaxed'] );
			$strong = $score >= $high && $semRank <= 3 && count( $words ) >= 2;
			if ( !isset( $r['native'] ) && !( isset( $r['relaxed'] ) && $tier ) && !$corroborated && !$strong ) {
				continue;
			}
			$weight = 0.0;
			foreach ( [ 'native' => 1.0, 'relaxed' => 0.25 ] as $source => $w ) {
				if ( isset( $r[$source] ) ) {
					$weight += $w / ( 10 + $r[$source] );
				}
			}
			if ( $corroborated || $strong ) {
				$weight += 0.75 / ( 10 + $semRank );
			}
			if ( isset( $parentIds[$id] ) ) {
				$weight += 0.02;
			}
			$ranked[] = [ -$tier, -$weight, $r['native'] ?? 99, $id, $semanticOnly, $item ];
		}
		usort( $ranked, static fn ( $a, $b ) => array_slice( $a, 0, 4 ) <=> array_slice( $b, 0, 4 ) );
		$result = [];
		$unconfirmed = 0;
		foreach ( $ranked as $row ) {
			if ( $row[4] && $unconfirmed >= 2 ) {
				continue;
			}
			$unconfirmed += (int)$row[4];
			$result[] = $row[5];
			if ( count( $result ) >= $limit ) {
				break;
			}
		}
		return $result;
	}
}
