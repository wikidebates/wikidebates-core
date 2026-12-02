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

	private static function name( string $name ): string {
		$name = mb_strtolower( trim( str_replace( '_', ' ', $name ) ) );
		$name = preg_replace( '/^(?:template|modèle)\s*:\s*/u', '', $name );
		return preg_replace( '/\s+/u', ' ', $name );
	}

	private static function parameters( array $template ): array {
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
					];
				}
			}
		}
		return $result;
	}

	/** @return array Distinct references found in literal Debate/Argument list parameters. */
	public static function extract( string $text, string $language ): array {
		$config = self::config( $language );
		if ( $config === null ) {
			return [];
		}
		$results = [];
		foreach ( TemplateSyntax::templates( $text ) as $root ) {
			$slots = $config['roots'][self::name( $root['name'] )] ?? [];
			foreach ( array_intersect_key( self::parameters( $root ), $slots ) as $slot => $value ) {
				// Fail closed for dynamic or malformed list sources.
				foreach ( TemplateSyntax::literalTemplates( $value ) ?? [] as $template ) {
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
