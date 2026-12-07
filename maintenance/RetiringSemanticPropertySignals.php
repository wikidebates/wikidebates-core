<?php

declare( strict_types=1 );

/** Conservative lexical inventory: a candidate is not proof of an executed SMW consumer. */
final class RetiringSemanticPropertySignals {
	private const LABELS = [
		'debate-name' => [ 'Nom de débat', 'Debate name' ],
		'argument-page-name' => [ "Nom de page d'argument", 'Argument page name' ],
		// The English form uses this distinct label. Its equivalence must be
		// established from the live property definitions, not assumed.
		'argument-title' => [ "Titre d'argument", 'Argument title' ],
		'section' => [ 'Rubrique', 'Section' ],
		'section-alias' => [ 'Domaine', 'Domain' ],
		'debate-title' => [ 'Titre de débat', 'Debate title' ],
		'debate-topic' => [ 'Sujet de débat', 'Debate topic' ],
	];

	private static function normalized( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return strtr( $text, [ '_' => ' ', '’' => "'", "\u{00A0}" => ' ' ] );
	}

	private static function pattern( string $label ): string {
		return str_replace( ' ', '\s+', preg_quote( $label, '~' ) );
	}

	/** Return only family and lexical signal kind; never return source values. */
	public static function scan( string $source, bool $technical, bool $additionalOnly = false ): array {
		$source = self::normalized( $source );
		$joined = preg_replace( '~<!--.*?-->~s', '', $source );
		if ( $joined === null ) {
			throw new RuntimeException( 'Cannot normalize source' );
		}
		$variants = array_unique( [ $source, $joined, self::normalized( rawurldecode( $joined ) ) ] );
		$out = [];
		foreach ( self::LABELS as $family => $labels ) {
			if ( $additionalOnly && !in_array( $family, [ 'section-alias', 'debate-title' ], true ) ) {
				continue;
			}
			foreach ( $labels as $label ) {
				$name = self::pattern( $label );
				$syntax = '~(?:\[\[\s*-?\s*' . $name . '\s*::|\?\s*-?\s*' . $name .
					'(?![\p{L}\p{N}])|(?:values\s+from\s+property|property|property\s+name|attribut|propriété|sort)' .
					'\s*=\s*' . $name . '(?![\p{L}\p{N}])|(?:property|attribut|propriété)\s*:\s*' .
					$name . '(?![\p{L}\p{N}])|(?:\||\#\s*(?:set|declare|subobject|annotate)\s*:)\s*' . $name . '\s*=|["\x27]\s*' .
					$name . '\s*["\x27])~iu';
				$mention = '~(?<![\p{L}\p{N}])' . $name . '(?![\p{L}\p{N}])~iu';
				foreach ( $variants as $text ) {
					if ( !mb_check_encoding( $text, 'UTF-8' ) ) {
						continue;
					}
					foreach ( [ 'syntax' => $syntax, 'mention' => $mention ] as $kind => $pattern ) {
						// Generic prose containing "section" is not useful on
						// ordinary articles; keep broad mentions in technical pages.
						if ( $kind === 'mention' && in_array( $family, [ 'section', 'section-alias' ], true ) && !$technical ) {
							continue;
						}
						$match = preg_match( $pattern, $text );
						if ( $match === false ) {
							throw new RuntimeException( 'Property scan failed' );
						}
						if ( $match === 1 && ( !isset( $out[$family] ) || $kind === 'syntax' ) ) {
							$out[$family] = $kind;
						}
					}
				}
			}
		}
		ksort( $out );
		return $out;
	}
}
