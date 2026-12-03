<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Conservative first full-text ranking: native hits retained, relaxed hits gated. */
final class NativeSearchRanking {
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

	private static function evidence( array $query, array $words, string $title ): int {
		$t = DebateCompletion::tokens( $title );
		if ( $query === $t ) {
			return 3;
		}
		for ( $i = 0; $i <= count( $t ) - count( $query ); $i++ ) {
			if ( array_slice( $t, $i, count( $query ) ) === $query ) {
				return 2;
			}
		}
		return $words && !array_diff( $words, $t ) ? 1 : 0;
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
}
