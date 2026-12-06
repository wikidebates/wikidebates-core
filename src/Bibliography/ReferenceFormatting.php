<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

/** Formatting only: never infer a date, page number or bibliographic fact. */
final class ReferenceFormatting {
	public static function order( string $language, bool $quote ): array {
		if ( $language === 'fr' ) {
			$names = $quote ? [ 'citation', 'auteurs', 'article', 'ouvrage', 'volume', 'numéro', 'page', 'localisation' ] :
				[ 'auteurs', 'article', 'ouvrage', 'volume', 'numéro', 'localisation', 'page' ];
			return array_flip( array_merge( $names, [ 'édition', 'lieu', 'date', 'lien', 'avertissements' ] ) );
		}
		if ( $language === 'en' ) {
			$names = $quote ? [ 'quote', 'authors', 'article', 'work', 'volume', 'issue', 'page', 'location' ] :
				[ 'authors', 'article', 'work', 'volume', 'issue', 'location', 'page' ];
			return array_flip( array_merge( $names, [ 'publisher', 'place', 'date', 'link', 'warnings' ] ) );
		}
		throw new \InvalidArgumentException( 'Unsupported bibliography language.' );
	}

	private static function name( string $part ): ?string {
		return preg_match( '/^\s*([^=\r\n|{}<>]+?)\s*=/u', $part, $m ) ? trim( $m[1] ) : null;
	}

	/**
	 * Explicit role labels are not author names. This is a conservative
	 * refusal check, not a classifier of personal or corporate names.
	 * Never infer an author's identity by automatically splitting credits.
	 */
	public static function hasAuthorAnnotations( string $value ): bool {
		return preg_match(
			'~\b(?:préf\.|préface|postface|présentation|traduction)\s*(?:de\b|d[\'’]|par\b|:)|' .
			'\b(?:foreword|preface|afterword|introduction|translation)\s*(?:by\b|:)|' .
			'\b(?:préfac[ée]e?|traduit(?:e)?)\s+par\b|\b(?:translated|edited)\s+by\b|' .
			'\btraduction\h+(?=(?-i:\p{Lu}))|\b(?:illustrated\s+by|illustrations?\s+(?:de|par))\b|' .
			'\b(?:cité\s+par|quoted\s+by)\b|\(\h*selon\b|' .
			'\bsous\s+la\s+direction\s+de\b|\(\s*(?:dir\.?|eds?\.?|éds?\.?|editors?|direction|coord\.?)\s*\)|' .
			'(?:^|[,\s;])(?:et\s+al\.?|et\s+autres)\s*$|' .
			'(?:^|[,;]\h*)(?:Dr\.?|Docteur|Prof\.|Professeur)\h+(?=\p{Lu})~iu',
			$value
		) === 1;
	}

	public static function forbiddenDate( string $value, string $language ): bool {
		return $language === 'fr' && (bool)preg_match( '/^[0-9]{1,2}-[0-9]{1,2}-[0-9]{4}$/D', $value );
	}

	public static function date( string $value, string $language ): string {
		if ( $language !== 'fr' || !preg_match( '/^([0-9]{1,2})-([0-9]{1,2})-([0-9]{4})$/D', $value, $m ) ||
			(int)$m[3] < 1000 || !checkdate( (int)$m[2], (int)$m[1], (int)$m[3] ) ) {
			return $value;
		}
		return sprintf( '%02d/%02d/%04d', (int)$m[1], (int)$m[2], (int)$m[3] );
	}

	public static function page( string $value ): string {
		// Only a single positive decimal page or an ascending decimal range.
		if ( !preg_match( '/^(?:p{1,2}\.\h*)?([0-9]{1,9})(?:\h*[-–—]\h*([0-9]{1,9}))?$/uD', $value, $m ) ||
			(int)$m[1] < 1 || ( isset( $m[2] ) && (int)$m[2] < (int)$m[1] ) ) {
			return $value;
		}
		return $m[1] . ( isset( $m[2] ) ? '-' . $m[2] : '' );
	}

	/** Insert new fields at their canonical position without moving existing fields. */
	public static function insert( array $parts, array $changes, string $language, bool $quote ): array {
		$order = self::order( $language, $quote );
		$parts = array_values( $parts );
		$newline = str_ends_with( $parts[0], "\r\n" ) ? "\r\n" : ( str_ends_with( $parts[0], "\n" ) ? "\n" : '' );
		foreach ( $changes as $name => $value ) {
			if ( $value === '' ) {
				continue;
			}
			if ( !isset( $order[$name] ) ) {
				throw new \RuntimeException( 'Missing canonical bibliography parameter order.' );
			}
			$position = count( $parts );
			foreach ( array_slice( $parts, 1, null, true ) as $index => $part ) {
				$key = self::name( $part );
				if ( isset( $order[$key] ) && $order[$key] > $order[$name] ) {
					$position = $index;
					break;
				}
			}
			// If appending to a multiline model whose last field has no newline,
			// leave the old field bytes intact (do not change its value whitespace).
			array_splice( $parts, $position, 0, [ $name . '=' . $value . $newline ] );
		}
		return $parts;
	}

	/** Safe cleanup on complete named parameters returned by the native parser. */
	public static function tidy( array $parts, string $language, bool $quote, bool $reorder = true, bool $dates = true ): array {
		$order = self::order( $language, $quote );
		$seen = [];
		$sortable = true;
		$changed = [ 'date' => 0, 'page' => 0, 'order' => 0 ];
		$parts = array_values( $parts );
		$newline = str_ends_with( $parts[0], "\r\n" ) ? "\r\n" : ( str_ends_with( $parts[0], "\n" ) ? "\n" : '' );
		foreach ( array_slice( $parts, 1, null, true ) as $i => $part ) {
			$key = self::name( $part );
			if ( $key === null || isset( $seen[$key] ) ) {
				return [ 'parts' => $parts, 'changes' => [ 'date' => 0, 'page' => 0, 'order' => 0 ], 'order_refused' => true ];
			}
			$seen[$key] = true;
			// Do not move unknown parameters, comments or irregular line breaks.
			$sortable = $sortable && isset( $order[$key] ) && !str_contains( $part, '<!--' ) &&
				( $newline !== '' ? str_ends_with( $part, $newline ) : !str_contains( $part, "\n" ) );
		}
		foreach ( array_slice( $parts, 1, null, true ) as $i => $part ) {
			$key = self::name( $part );
			if ( $key !== 'page' && ( $key !== 'date' || !$dates ) ) {
				continue;
			}
			$eq = strpos( $part, '=' );
			$raw = substr( $part, $eq + 1 );
			if ( !preg_match( '/^(\s*)(.*?)(\s*)$/sD', $raw, $m ) ) {
				continue;
			}
			$value = $key === 'date' ? self::date( $m[2], $language ) : self::page( $m[2] );
			if ( $value !== $m[2] ) {
				$parts[$i] = substr( $part, 0, $eq + 1 ) . $m[1] . $value . $m[3];
				$changed[$key]++;
			}
		}
		if ( $sortable && $reorder ) {
			$sorted = array_slice( $parts, 1 );
			usort( $sorted, static fn ( string $a, string $b ): int => $order[self::name( $a )] <=> $order[self::name( $b )] );
			if ( $sorted !== array_slice( $parts, 1 ) ) {
				$parts = array_merge( [ $parts[0] ], $sorted );
				$changed['order'] = 1;
			}
		}
		return [ 'parts' => $parts, 'changes' => $changed, 'order_refused' => !$sortable ];
	}

	public static function summary( array $records, array $rules, string $language ): string {
		$addition = $replacement = false;
		foreach ( $records as $record ) {
			$rule = $rules[$record['hash']] ?? null;
			foreach ( $rule['changes'] ?? [] as $key => $value ) {
				$old = $record['fields'][$key] ?? null;
				if ( $old === null && $value !== '' ) {
					$addition = true;
				} elseif ( $old !== $value ) {
					if ( $key === 'date' && $old !== null &&
						( $day = ReferenceExtractor::dateKey( $old, $language ) ) !== null &&
						$day === ReferenceExtractor::dateKey( $value, $language ) ) {
						continue;
					}
					$replacement = true;
				}
			}
		}
		if ( $language === 'fr' ) {
			return $replacement ? 'Correction des références bibliographiques' :
				( $addition ? 'Complétion des références bibliographiques' : 'Harmonisation des références bibliographiques' );
		}
		return $replacement ? 'Correction of bibliographic references' :
			( $addition ? 'Completion of bibliographic references' : 'Standardization of bibliographic references' );
	}
}
