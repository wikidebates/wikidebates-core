<?php

namespace MediaWiki\Extension\Wikidebates;

/** Editorial entry-point policy, never a transformation of an existing page identity. */
final class EditorialTitle {
	public const NOTICE = 'wikidebates-title-period-removed';
	public const ORIGINAL = 'wktitleoriginal';

	public static function protectedEnd(): string {
		static $pattern = null;
		$pattern ??= json_decode( file_get_contents( dirname( __DIR__ ) . '/resources/editorial-title.json' ),
			true, 512, JSON_THROW_ON_ERROR )['protectedEnd'];
		return $pattern;
	}

	private static function trimInput( string $value ): string {
		return preg_replace( '/^[\p{Z}\s\x{FEFF}]+|[\p{Z}\s\x{FEFF}]+$/u', '', trim( $value ) ) ?? $value;
	}

	/** Same end-of-string rule is exported to the browser; leave ambiguous punctuation alone. */
	public static function normalize( string $value ): string {
		$value = self::trimInput( $value );
		// Underscores are native title spaces. Handle them at the end too,
		// without changing the rest of the user's wording.
		$end = preg_replace( '/[\p{Z}\s_\x{FEFF}]+$/u', '', $value ) ?? $value;
		if ( !str_ends_with( $end, '.' ) || preg_match( '~' . self::protectedEnd() . '~iuD', $end ) !== 0 ) {
			return $value;
		}
		$corrected = preg_replace( '/[\p{Z}\s_\x{FEFF}]+$/u', '', substr( $end, 0, -1 ) );
		// Spaced ellipses are ambiguous too; ensure applying the rule twice
		// cannot remove another period.
		return $corrected !== null && $corrected !== '' &&
			!str_ends_with( $corrected, '.' ) && !str_ends_with( $corrected, '…' ) ? $corrected : $value;
	}

	public static function hasRemovablePeriod( string $value ): bool {
		return self::wasCorrected( $value, self::normalize( $value ) );
	}

	/** Only a genuine one-period correction can carry the explanatory notice. */
	public static function wasCorrected( string $original, string $normalized ): bool {
		$original = self::trimInput( $original );
		return $original !== $normalized && self::normalize( $original ) === $normalized;
	}
}
