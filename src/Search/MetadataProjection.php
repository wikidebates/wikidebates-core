<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Extension\DebatePHP\SerializedData;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceFormatting;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;

/**
 * Shadow source projection for exact page filters and literal autocomplete.
 * It does not expand templates, publish annotations, or replace the reference
 * index (whose records identify complete bibliographic editions).
 * A partial observation is never a certificate of coverage.
 */
final class MetadataProjection {
	public const FIELDS = [ 'keywords', 'authors', 'work', 'article', 'publisher', 'place', 'site' ];

	private const ADDITIONS = [
		'fr' => [
			'keyword' => 'mots-clés',
			'author' => 'auteurs',
			'debate' => 'débat',
			'slots' => [
				'débat' => [
					'sitographie-pour' => 'web', 'sitographie-contre' => 'web',
					'sitographie-ni-pour-ni-contre' => 'web',
					'vidéographie-pour' => 'video', 'vidéographie-contre' => 'video',
					'vidéographie-ni-pour-ni-contre' => 'video',
				],
				'argument' => [
					'références-sitographiques' => 'web', 'références-vidéographiques' => 'video',
				],
			],
			'templates' => [
				'référence sitographique' => 'web',
				'référence sitographique pour' => 'web',
				'référence sitographique contre' => 'web',
				'référence vidéographique' => 'video',
				'référence vidéographique pour' => 'video',
				'référence vidéographique contre' => 'video',
			],
		],
		'en' => [
			'keyword' => 'keywords',
			'author' => 'authors',
			'debate' => 'debate',
			'slots' => [
				'debate' => [
					'pro-webliography' => 'web', 'con-webliography' => 'web',
					'webliography' => 'web',
					'pro-videography' => 'video', 'con-videography' => 'video',
					'videography' => 'video',
				],
				'argument' => [ 'webliography' => 'web', 'videography' => 'video' ],
			],
			'templates' => [
				'web reference' => 'web', 'pro web reference' => 'web', 'con web reference' => 'web',
				'video reference' => 'video', 'pro video reference' => 'video', 'con video reference' => 'video',
			],
		],
	];

	private static function issue( array &$issues, string $code, string $slot = '', string $field = '' ): void {
		$issues[] = [ 'code' => $code, 'slot' => $slot, 'field' => $field ];
	}

	/**
	 * Values are literal text, never executable query fragments. Decode
	 * character references once before checking syntax. Reject a dynamic
	 * list as a unit: splitting a nested template could invent names.
	 */
	private static function add( array &$result, string $field, string $raw, string $slot ): void {
		if ( $raw === '' ) {
			return;
		}
		if ( !mb_check_encoding( $raw, 'UTF-8' ) ) {
			self::issue( $result['issues'], 'invalid-encoding', $slot, $field );
			return;
		}
		$value = trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( $value === '' ) {
			return;
		}
		$list = $field === 'authors' || $field === 'keywords';
		if ( strlen( $value ) > 16384 ||
			preg_match( '/[{}<>|\[\]\x00-\x08\x0e-\x1f\x7f]/u', $value ) ||
			str_contains( $value, "''" ) || str_contains( $value, '~~~' ) ||
			str_contains( $value, '⟬' ) || str_contains( $value, '⟭' ) ||
			( $field === 'authors' && ReferenceFormatting::hasAuthorAnnotations( $value ) ) ) {
			self::issue( $result['issues'], 'unsupported-value', $slot, $field );
			return;
		}
		$parts = $list ? SerializedData::csvValues( $value ) : [ $value ];
		foreach ( $parts as $part ) {
			if ( mb_strlen( $part ) > 1000 || preg_match( '/[\x00-\x1f\x7f]/u', $part ) ) {
				self::issue( $result['issues'], 'unsupported-value', $slot, $field );
				continue;
			}
			$result['values'][$field][] = $part;
		}
	}

	/** Read one literal source, with explicit diagnostics for unhandled syntax. */
	public static function extract( string $text, string $language ): array {
		$config = ReferenceExtractor::config( $language );
		if ( $config === null || !isset( self::ADDITIONS[$language] ) ) {
			throw new \InvalidArgumentException( 'Unsupported metadata language' );
		}
		$extra = self::ADDITIONS[$language];
		$result = [
			'status' => 'not-canonical', 'kind' => null,
			'values' => array_fill_keys( self::FIELDS, [] ), 'issues' => [],
		];
		$templates = TemplateSyntax::templates( $text );
		$roots = array_values( array_filter( $templates, static fn ( array $template ): bool =>
			isset( $config['roots'][ReferenceExtractor::name( $template['name'] )] )
		) );
		if ( !$roots ) {
			if ( !$templates && str_contains( $text, '{{' ) ) {
				$result['status'] = 'partial';
				self::issue( $result['issues'], 'unparsed-source' );
			}
			return $result;
		}
		if ( count( $roots ) !== 1 ) {
			$result['status'] = 'partial';
			self::issue( $result['issues'], 'multiple-canonical-roots' );
			return $result;
		}
		$root = $roots[0];
		$name = ReferenceExtractor::name( $root['name'] );
		$result['kind'] = $name === $extra['debate'] ? 'debates' : 'arguments';
		$outside = substr( $text, 0, $root['start'] ) . substr( $text, $root['end'] );
		if ( trim( preg_replace( '/<!--.*?-->/s', '', $outside ) ?? $outside ) !== '' ) {
			self::issue( $result['issues'], 'additional-root-content' );
		}
		$params = ReferenceExtractor::parameters( $root );
		$explicit = $params['lang'] ?? $params['language'] ?? '';
		if ( $explicit !== '' && !preg_match( '/^' . $language . '(?:[-_]|$)/i', $explicit ) ) {
			self::issue( $result['issues'], 'nonlocal-render-language' );
		}
		self::add( $result, 'keywords', $params[$extra['keyword']] ?? '', $extra['keyword'] );
		$slots = $config['roots'][$name] + $extra['slots'][$name];
		$types = $config['templates'] + $extra['templates'];
		foreach ( array_intersect_key( $params, $slots ) as $slot => $raw ) {
			$children = TemplateSyntax::literalTemplates( $raw );
			if ( $children === null ) {
				self::issue( $result['issues'], 'nonliteral-list', $slot );
				continue;
			}
			foreach ( $children as $child ) {
				$type = $slots[$slot];
				if ( ( $types[ReferenceExtractor::name( $child['name'] )] ?? null ) !== $type ) {
					self::issue( $result['issues'], 'unexpected-reference-template', $slot );
					continue;
				}
				$fields = ReferenceExtractor::parameters( $child );
				self::add( $result, 'authors', $fields[$extra['author']] ?? '', $slot );
				if ( $type === 'web' ) {
					self::add( $result, 'article', $fields['page'] ?? '', $slot );
					self::add( $result, 'site', $fields['site'] ?? '', $slot );
				} elseif ( $type !== 'video' ) {
					foreach ( [ 'article', 'work', 'publisher', 'place' ] as $field ) {
						foreach ( $config['fields'][$field] as $alias ) {
							self::add( $result, $field, $fields[$alias] ?? '', $slot );
						}
					}
				}
				// Video titles are not article names; no source is inferred
				// from URLs, excerpts, warnings, or the publication name.
			}
		}
		foreach ( $result['values'] as &$values ) {
			$values = array_values( array_unique( $values, SORT_STRING ) );
		}
		unset( $values );
		$result['status'] = $result['issues'] ? 'partial' : 'complete';
		return $result;
	}
}
