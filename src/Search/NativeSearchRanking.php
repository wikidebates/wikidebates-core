<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Full-text ranking: native hits retained, additional sources gated. */
final class NativeSearchRanking {
	public const DEBATE_MODES = [ 'query-title', 'passage-title', 'passage-metadata' ];
	/** Calibration policies, never selected by a web caller. */
	public const DEBATE_VARIANTS = [ 'reference', 'floors-01', 'floors-02', 'cap-1', 'cap-2', 'strict-consensus' ];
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
		array $semantic, int $limit, string $variant = 'reference' ): array {
		if ( !in_array( $variant, self::DEBATE_VARIANTS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown debate ranking variant.' );
		}
		if ( !self::supports( $query ) || !isset( self::FLOORS[$language] ) || $limit < 1 || $limit > 10 ) {
			return [];
		}
		if ( !array_filter( $semantic ) ) {
			return self::rank( $query, $language, $native, $relaxed, $limit );
		}
		$floors = array_combine( self::DEBATE_MODES, self::FLOORS[$language] );
		$increment = match ( $variant ) {
			'floors-01' => 0.01,
			'floors-02' => 0.02,
			default => 0.0,
		};
		foreach ( $floors as &$floor ) {
			$floor = round( $floor + $increment, 2 );
		}
		unset( $floor );
		$strongLimit = $variant === 'strict-consensus' ? 3 : 5;
		$bestLimit = $variant === 'strict-consensus' ? 1 : 2;
		$cap = match ( $variant ) {
			'cap-1' => 1,
			'cap-2' => 2,
			default => null,
		};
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
					if ( $r[$mode] <= $strongLimit ) {
						$strong[$mode] = $r[$mode];
					}
				}
			}
			$consensus = isset( $strong['passage-metadata'] ) &&
				( isset( $strong['query-title'] ) || isset( $strong['passage-title'] ) ) && min( $strong ) <= $bestLimit;
			// These candidates need semantic consensus for admission, even if a loose OR hit exists.
			$consensusOnly = !isset( $r['native'] ) && !$tier;
			if ( $consensusOnly && !$consensus ) {
				continue;
			}
			$unanimous = count( $strong ) === 3 && max( $strong ) === 1;
			$result[] = [ -$tier, -(int)$unanimous, -(int)$consensus, -$weight, $r['native'] ?? 99, $id, $item, $consensusOnly ];
		}
		usort( $result, static fn ( $a, $b ) => array_slice( $a, 0, 6 ) <=> array_slice( $b, 0, 6 ) );
		if ( $cap === null ) {
			return array_column( array_slice( $result, 0, $limit ), 6 );
		}
		$selected = [];
		$unconfirmed = 0;
		foreach ( $result as $row ) {
			if ( $row[7] && $unconfirmed >= $cap ) {
				continue;
			}
			$unconfirmed += (int)$row[7];
			$selected[] = $row[6];
			if ( count( $selected ) === $limit ) {
				break;
			}
		}
		return $selected;
	}

	/**
	 * Narrow the complementary selection only, not the native result list.
	 * An anchored short query may omit uncorroborated native-only padding.
	 * Membership of any verified semantic list is sufficient to retain a
	 * secondary debate, even below the admission floors.
	 */
	public static function focusDebates( string $query, string $language, array $selected,
		array $native, array $semantic ): array {
		if ( count( $selected ) < 2 || !isset( self::FLOORS[$language] ) ||
			!self::supportsArgumentCompletion( $query ) ) {
			return $selected;
		}
		foreach ( self::DEBATE_MODES as $mode ) {
			if ( empty( $semantic[$mode] ) ) {
				return $selected;
			}
		}
		$nativeIds = array_fill_keys( array_column( $native, 'page_id' ), true );
		$first = $selected[0]['page_id'];
		if ( !isset( $nativeIds[$first] ) ) {
			return $selected;
		}
		$anchored = false;
		foreach ( $semantic['passage-metadata'] as $item ) {
			if ( $item['page_id'] === $first && $item['rank'] === 1 &&
				$item['score'] >= self::FLOORS[$language][2] ) {
				$anchored = true;
				break;
			}
		}
		if ( !$anchored ) {
			return $selected;
		}
		$semanticIds = [];
		foreach ( self::DEBATE_MODES as $mode ) {
			foreach ( $semantic[$mode] as $item ) {
				$semanticIds[$item['page_id']] = true;
			}
		}
		return array_values( array_filter( $selected, static function ( array $item ) use (
			$query, $language, $first, $nativeIds, $semanticIds
		): bool {
			$id = $item['page_id'];
			return $id === $first || !isset( $nativeIds[$id] ) || isset( $semanticIds[$id] ) ||
				self::hasTitleEvidence( $query, $language, $item['title'] ) ||
				(bool)DebateCompletion::rank( $query, [ $item ], 1 );
		} ) );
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

	/** Restrict the additional native completion call to short literal queries. */
	public static function supportsArgumentCompletion( string $query ): bool {
		if ( !self::supports( $query ) || str_ends_with( trim( $query ), '?' ) ) {
			return false;
		}
		$q = DebateCompletion::tokens( $query );
		if ( count( $q ) > 3 ) {
			return false;
		}
		foreach ( $q as $word ) {
			if ( !preg_match( '/^\p{L}{2,48}$/uD', $word ) ) {
				return false;
			}
		}
		return count( $q ) > 1 || mb_strlen( $q[0], 'UTF-8' ) >= 4;
	}

	/** One typo over all significant words, or a contiguous final-word prefix. */
	private static function argumentCompletionEvidence( array $q, array $words, string $title ): int {
		$tier = self::evidence( $q, $words, $title );
		if ( $tier ) {
			return $tier;
		}
		$t = DebateCompletion::tokens( $title );
		$missing = array_values( array_diff( $words, $t ) );
		if ( count( $missing ) === 1 && self::hasNearWord( $missing[0], $t ) ) {
			return 1;
		}
		$n = count( $q );
		$last = $q[$n - 1];
		if ( $n > 3 || !preg_match( '/^\p{L}+$/uD', $last ) ||
			mb_strlen( $last, 'UTF-8' ) < ( $n === 1 ? 4 : 2 ) ) {
			return 0;
		}
		foreach ( $q as $word ) {
			if ( mb_strlen( $word, 'UTF-8' ) < 2 ) {
				return 0;
			}
		}
		for ( $i = 0; $i <= count( $t ) - $n; $i++ ) {
			if ( array_slice( $t, $i, $n - 1 ) === array_slice( $q, 0, -1 ) &&
				str_starts_with( $t[$i + $n - 1], $last ) ) {
				return 1;
			}
		}
		return 0;
	}

	/**
	 * Experimental variant C from the phase-9 replay. All inputs must have
	 * been verified against current public pages. Unlike V1, strong semantic
	 * evidence precedes unsupported native content hits; those hits are not
	 * removed. Completion candidates need their own strict title evidence.
	 * The duplicate detector and the debate ranking are not affected.
	 */
	public static function rankArgumentsV2( string $query, string $language, array $native, array $relaxed,
		array $semantic, array $completion, int $limit ): array {
		if ( !self::supports( $query ) || !isset( self::FLOORS[$language] ) || $limit < 1 || $limit > 10 ) {
			return [];
		}
		if ( !$semantic && !$completion ) {
			return self::rank( $query, $language, $native, $relaxed, $limit );
		}
		$q = DebateCompletion::tokens( $query );
		$words = self::words( $q, $language );
		$allowCompletion = !str_ends_with( trim( $query ), '?' );
		$byId = $ranks = $scores = [];
		foreach ( [ 'native' => $native, 'relaxed' => $relaxed, 'semantic' => $semantic,
			'completion' => $completion ] as $source => $items ) {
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
			$strict = $allowCompletion ? self::argumentCompletionEvidence( $q, $words, $item['title'] ) : $tier;
			$score = $scores[$id] ?? -1.0;
			$semRank = $r['semantic'] ?? 99;
			$corroborated = $score >= ( $language === 'fr' ? 0.86 : 0.84 ) && $semRank <= 15 &&
				( $tier || isset( $r['native'] ) || isset( $r['relaxed'] ) );
			$strong = $score >= ( $language === 'fr' ? 0.89 : 0.88 ) && $semRank <= 5 && count( $words ) >= 2;
			if ( !isset( $r['native'] ) && !( isset( $r['relaxed'] ) && $tier ) &&
				!$corroborated && !$strong && !( $strict && ( isset( $r['completion'] ) || isset( $r['semantic'] ) ) ) ) {
				continue;
			}
			$weight = $strict ? 0.015 : 0.0;
			foreach ( [ 'native' => 0.55, 'relaxed' => 0.25 ] as $source => $w ) {
				if ( isset( $r[$source] ) ) {
					$weight += $w / ( 10 + $r[$source] );
				}
			}
			if ( $corroborated || $strong ) {
				$weight += 1.1 / ( 10 + $semRank );
			}
			if ( $strict && isset( $r['completion'] ) ) {
				$weight += 0.65 / ( 10 + $r['completion'] );
			}
			$priority = $tier === 3 ? 4 : ( $tier === 2 ? 3 : ( $strict || $corroborated || $strong ? 2 : 0 ) );
			$semanticOnly = !$strict && !isset( $r['native'] ) && !isset( $r['relaxed'] );
			$ranked[] = [ -$priority, -$weight, $r['native'] ?? 99, $id, $semanticOnly, $item ];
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
