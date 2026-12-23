<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Strict, accent-insensitive completion anywhere in a title or a direct alias. */
final class DebateCompletion {
	public static function tokens( string $text ): array {
		$text = mb_strtolower( $text, 'UTF-8' );
		$text = strtr( $text, [ 'œ' => 'oe', 'æ' => 'ae' ] );
		$normalized = \Normalizer::normalize( $text, \Normalizer::FORM_D );
		if ( $normalized === false ) {
			return [];
		}
		$text = preg_replace( '/\p{Mn}+/u', '', $normalized );
		preg_match_all( '/[\p{L}\p{N}]+/u', $text ?? '', $matches );
		return $matches[0];
	}

	public static function supports( string $query ): bool {
		return strlen( $query ) <= 255 && preg_match( '/^[\p{L}\p{M}\p{N}\p{Zs}\p{Pd}\'’.,!?]+$/uD', $query ) === 1 &&
			mb_strlen( implode( '', self::tokens( $query ) ), 'UTF-8' ) >= 2;
	}

	private static function matchTier( array $query, array $title ): int {
		if ( $query === $title ) {
			return 3;
		}
		$n = count( $query );
		$tier = 0;
		for ( $i = 0; $i <= count( $title ) - $n; $i++ ) {
			if ( array_slice( $title, $i, $n - 1 ) !== array_slice( $query, 0, -1 ) ) {
				continue;
			}
			$last = $query[$n - 1];
			$word = $title[$i + $n - 1];
			if ( $word === $last ) {
				return 2;
			}
			if ( mb_strlen( $last, 'UTF-8' ) >= 2 && str_starts_with( $word, $last ) ) {
				$tier = 1;
			}
		}
		return $tier;
	}

	/** Keep alias candidates separate until the caller verifies their current target. */
	public static function rank( string $query, array $catalog, int $limit = 40 ): array {
		if ( !self::supports( $query ) || $limit < 1 ) {
			return [];
		}
		$q = self::tokens( $query );
		$matches = [];
		foreach ( $catalog as $item ) {
			$alias = $item['alias'] ?? null;
			$t = self::tokens( $alias ?? $item['title'] );
			$tier = self::matchTier( $q, $t );
			if ( $tier ) {
				$matches[] = [ -$tier, (int)( $alias !== null ), count( $t ),
					mb_strlen( $alias ?? $item['title'], 'UTF-8' ), $item['page_id'], $item['alias_id'] ?? 0, $item ];
			}
		}
		usort( $matches, static fn ( $a, $b ) => array_slice( $a, 0, 6 ) <=> array_slice( $b, 0, 6 ) );
		return array_column( array_slice( $matches, 0, $limit ), 6 );
	}
}
