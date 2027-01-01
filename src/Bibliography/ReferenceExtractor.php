<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Extension\Wikidebates\TemplateSyntax;

/**
 * Extract literal bibliographic metadata, not rendered HTML or citation text.
 * The current wikitext remains the only source of truth.
 */
final class ReferenceExtractor {
	public static function config( string $language ): ?array {
		static $config;
		$config ??= json_decode(
			file_get_contents( dirname( __DIR__, 2 ) . '/resources/bibliography-fields.json' ),
			true, 512, JSON_THROW_ON_ERROR
		);
		return $config[$language] ?? null;
	}

	/** Shared canonical template-name mapping; no expansion. */
	public static function name( string $name ): string {
		$name = mb_strtolower( trim( str_replace( '_', ' ', $name ) ) );
		$name = preg_replace( '/^(?:template|modèle)\s*:\s*/u', '', $name );
		return preg_replace( '/\s+/u', ' ', $name );
	}

	/** Shared literal named-parameter extraction (last occurrence wins). */
	public static function parameters( array $template ): array {
		$result = [];
		foreach ( array_slice( $template['parts'], 1 ) as $part ) {
			$equals = TemplateSyntax::equalsOffset( $part );
			if ( $equals === null ) {
				continue;
			}
			$key = trim( substr( $part, 0, $equals ) );
			// MediaWiki uses the last occurrence of a named parameter.
			$result[$key] = trim( substr( $part, $equals + 1 ) );
		}
		return $result;
	}

	public static function normalize( string $value ): string {
		$value = \Normalizer::normalize( $value, \Normalizer::FORM_KD );
		if ( $value === false ) {
			return '';
		}
		$value = strtr( mb_strtolower( $value ), [ 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss' ] );
		$value = preg_replace( '/\p{M}+/u', '', $value );
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $value ) );
	}

	/**
	 * Convert only the project-approved keyboard variants in literal metadata.
	 * Preserve accents, links, wiki markup and ambiguous apostrophe runs.
	 * Do not change the stored exact hash or the extractor's input.
	 */
	public static function hasKeyboardVariants( string $value, string $language ): bool {
		return strtr( $value, self::config( $language )['keyboard'] ?? [] ) !== $value;
	}

	/** The original spelling of double quotation marks is editorial data. */
	public static function quotationMarks( string $value ): string {
		return preg_replace( '/[^"«»“”]/u', '', $value );
	}

	public static function keyboardValue( string $value, string $language ): string {
		$map = self::config( $language )['keyboard'] ?? [];
		if ( !$map || !self::literal( $value ) || str_contains( $value, "''" ) ||
			preg_match( '~(?:[a-z][a-z0-9+.-]*://|www\.|mailto:|//)~i', $value ) ) {
			return $value;
		}
		$converted = strtr( $value, $map );
		if ( $converted === $value ) {
			return $value;
		}
		$converted = trim( $converted, ' ' );
		if ( $converted === '' || !self::literal( $converted ) || str_contains( $converted, "''" ) ) {
			return $value;
		}
		return $converted;
	}

	/**
	 * Recognize only unambiguous complete calendar dates. Do not equate
	 * different precision (a year/month versus a day), ranges, two-digit
	 * years or ambiguous English slash dates with a particular day.
	 * This key never replaces the literal identity stored in the index.
	 */
	public static function dateKey( string $value, string $language ): ?string {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			return null;
		}
		$value = \Normalizer::normalize( $value, \Normalizer::FORM_D );
		if ( $value === false ) {
			return null;
		}
		$value = trim( preg_replace( '/\s+/u', ' ', preg_replace( '/\p{M}+/u', '', mb_strtolower( $value ) ) ) );
		$months = [
			'janvier' => 1, 'janv' => 1, 'january' => 1, 'jan' => 1,
			'fevrier' => 2, 'fevr' => 2, 'fev' => 2, 'february' => 2, 'feb' => 2,
			'mars' => 3, 'march' => 3, 'mar' => 3,
			'avril' => 4, 'avr' => 4, 'april' => 4, 'apr' => 4,
			'mai' => 5, 'may' => 5,
			'juin' => 6, 'june' => 6, 'jun' => 6,
			'juillet' => 7, 'juil' => 7, 'july' => 7, 'jul' => 7,
			'aout' => 8, 'august' => 8, 'aug' => 8,
			'septembre' => 9, 'september' => 9, 'sept' => 9, 'sep' => 9,
			'octobre' => 10, 'october' => 10, 'oct' => 10,
			'novembre' => 11, 'november' => 11, 'nov' => 11,
			'decembre' => 12, 'december' => 12, 'dec' => 12,
		];
		// Full calendar dates only; keep ambiguous dates and precision changes refused.
		if ( $language === 'fr' ) {
			$value = preg_replace( '/^1er (?=[a-z]+\.? [0-9]{4}$)/D', '1 ', $value );
			if ( preg_match( '/^[0-9]{1,2}-[0-9]{1,2}-[0-9]{4}$/D', $value ) ) {
				$value = str_replace( '-', '/', $value );
			}
		}
		if ( preg_match( '~^[0-9]{4}/[0-9]{2}/[0-9]{2}$~D', $value ) ) {
			$value = str_replace( '/', '-', $value );
		}
		if ( preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m ) ) {
			[ , $year, $month, $day ] = array_map( 'intval', $m );
		} elseif ( preg_match( '/^([0-9]{1,2}) ([a-z]+)\.? ([0-9]{4})$/D', $value, $m ) ) {
			$day = (int)$m[1];
			$month = $months[$m[2]] ?? 0;
			$year = (int)$m[3];
		} elseif ( preg_match( '/^([a-z]+)\.? ([0-9]{1,2}),? ([0-9]{4})$/D', $value, $m ) ) {
			$day = (int)$m[2];
			$month = $months[$m[1]] ?? 0;
			$year = (int)$m[3];
		} elseif ( preg_match( '~^([0-9]{1,2})/([0-9]{1,2})/([0-9]{4})$~D', $value, $m ) ) {
			$first = (int)$m[1];
			$second = (int)$m[2];
			$year = (int)$m[3];
			if ( $language === 'fr' || $first > 12 || $first === $second ) {
				$day = $first;
				$month = $second;
			} elseif ( $second > 12 ) {
				$month = $first;
				$day = $second;
			} else {
				return null;
			}
		} else {
			return null;
		}
		return $year >= 1000 && checkdate( $month, $day, $year ) ?
			sprintf( '%04d-%02d-%02d', $year, $month, $day ) : null;
	}

	public static function terms( string $query ): array {
		if ( mb_strlen( $query ) > 200 ) {
			return [];
		}
		$normalized = self::normalize( $query );
		if ( mb_strlen( $normalized ) < 3 ) {
			return [];
		}
		return array_slice( array_values( array_unique( explode( ' ', $normalized ) ) ), 0, 8 );
	}

	/** Do not expand templates or copy ambiguous source-specific markup. */
	private static function literal( string $value ): bool {
		return mb_strlen( $value ) <= 1000 &&
			!preg_match( '/[{}<>|\[\]\x00-\x1f\x7f]/u', $value );
	}

	private static function reference( array $template, array $config ): ?array {
		$params = self::parameters( $template );
		$fields = [];
		foreach ( $config['fields'] as $canonical => $aliases ) {
			foreach ( $aliases as $alias ) {
				if ( !isset( $params[$alias] ) || $params[$alias] === '' ) {
					continue;
				}
				$value = $params[$alias];
				if ( !self::literal( $value ) ) {
					return null;
				}
				if ( $canonical === 'link' && (
					!preg_match( '~^https?://~i', $value ) ||
					!filter_var( $value, FILTER_VALIDATE_URL ) ||
					str_contains( $value, '#' )
				) ) {
					// A link to a particular passage is not reusable metadata.
					continue;
				}
				if ( isset( $fields[$canonical] ) && $fields[$canonical] !== $value ) {
					return null;
				}
				$fields[$canonical] = $value;
			}
		}
		if ( self::normalize( $fields['work'] ?? '' ) === '' &&
			self::normalize( $fields['article'] ?? '' ) === '' ) {
			return null;
		}
		$search = self::normalize( implode( ' ', array_intersect_key(
			$fields, array_flip( [ 'work', 'article', 'authors', 'publisher', 'date' ] )
		) ) );
		return [
			'hash' => hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ),
			'fields' => $fields,
			'search' => $search,
		];
	}

	/**
	 * Scan the canonical lists without expanding wikitext. Offsets refer to
	 * bytes in the original page; the same metadata identity is used by the
	 * autocomplete index and by the maintenance tools.
	 *
	 * The ordinary extractor keeps its last-parameter semantics. The audit
	 * additionally flags ambiguous layouts as ineligible for automatic edits.
	 */
	public static function scan( string $text, string $language ): array {
		$config = self::config( $language );
		$result = [
			'occurrences' => [],
			'skipped' => [ 'unparsed_page' => 0, 'nonliteral_list' => 0,
				'other_template' => 0, 'unsupported_metadata' => 0, 'unsafe_layout' => 0 ],
		];
		if ( $config === null ) {
			return $result;
		}
		$metadataNames = array_flip( array_merge( ...array_values( $config['fields'] ) ) );
		$roots = TemplateSyntax::templates( $text );
		if ( !$roots && str_contains( $text, '{{' ) ) {
			$result['skipped']['unparsed_page']++;
		}
		$canonical = array_filter( $roots, static fn ( array $root ): bool =>
			isset( $config['roots'][self::name( $root['name'] )] )
		);
		foreach ( $canonical as $root ) {
			$slots = $config['roots'][self::name( $root['name'] )];
			$last = [];
			$duplicates = [];
			$offset = $root['start'] + strlen( $root['parts'][0] ) + 1;
			foreach ( array_slice( $root['parts'], 1 ) as $part ) {
				$equals = TemplateSyntax::equalsOffset( $part );
				if ( $equals !== null ) {
					$key = trim( substr( $part, 0, $equals ) );
					if ( isset( $last[$key] ) ) {
						$duplicates[$key] = true;
					}
					$last[$key] = [
						'value' => substr( $part, $equals + 1 ),
						'offset' => $offset + $equals + 1,
					];
				}
				$offset += strlen( $part ) + 1;
			}
			foreach ( array_intersect_key( $last, $slots ) as $slot => $parameter ) {
				$templates = TemplateSyntax::literalTemplates( $parameter['value'] );
				if ( $templates === null ) {
					$result['skipped']['nonliteral_list']++;
					continue;
				}
				foreach ( $templates as $template ) {
					if ( ( $config['templates'][self::name( $template['name'] )] ?? null ) !== $slots[$slot] ) {
						$result['skipped']['other_template']++;
						continue;
					}
					$record = self::reference( $template, $config );
					if ( $record === null ) {
						$result['skipped']['unsupported_metadata']++;
						continue;
					}
					// Only the primary canonical root of a page may be rewritten.
					// In particular do not edit examples inside arbitrary HTML.
					$editable = count( $canonical ) === 1 &&
						trim( substr( $text, 0, $root['start'] ) ) === '' &&
						!isset( $duplicates[$slot] );
					$seen = [];
					$emptyMetadata = [];
					foreach ( array_slice( $template['parts'], 1 ) as $part ) {
						$equals = TemplateSyntax::equalsOffset( $part );
						if ( $equals === null ) {
							$editable = false;
							continue;
						}
						$key = trim( substr( $part, 0, $equals ) );
						if ( isset( $seen[$key] ) ) {
							$editable = false;
						}
						$seen[$key] = true;
						if ( isset( $metadataNames[$key] ) && trim( substr( $part, $equals + 1 ) ) === '' ) {
							$emptyMetadata[$key] = true;
						}
					}
					if ( !$editable ) {
						$result['skipped']['unsafe_layout']++;
					}
					$result['occurrences'][] = $record + [
						'start' => $parameter['offset'] + $template['start'],
						'end' => $parameter['offset'] + $template['end'],
						'slot' => $slot,
						'template' => $template,
						'editable' => $editable,
						'empty_metadata' => array_keys( $emptyMetadata ),
					];
				}
			}
		}
		return $result;
	}

	/** @return array Distinct references found in literal Debate/Argument list parameters. */
	public static function extract( string|ReferenceSource $text, string $language ): array {
		$config = self::config( $language );
		if ( $config === null ) {
			return [];
		}
		$source = is_string( $text ) ? new ReferenceSource( $text ) : $text;
		$results = [];
		foreach ( $source->templates() as $root ) {
			$slots = $config['roots'][self::name( $root['name'] )] ?? [];
			foreach ( array_intersect_key( $source->rootParameters( $root ), $slots ) as $slot => $value ) {
				// Fail closed for dynamic or malformed list sources.
				foreach ( $source->literalTemplates( $value ) ?? [] as $template ) {
					if ( ( $config['templates'][self::name( $template['name'] )] ?? null ) !== $slots[$slot] ) {
						continue;
					}
					$record = self::reference( $template, $config );
					if ( $record !== null ) {
						$results[$record['hash']] = $record;
					}
				}
			}
		}
		return array_values( $results );
	}
}
