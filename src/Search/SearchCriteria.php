<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Extension\DebatePHP\MessageCatalog;

/** The historical FR query contracts are deliberately distinct. */
final class SearchCriteria {
	public function __construct(
		public readonly string $language,
		public readonly string $type,
		public readonly array $sections,
		public readonly array $keywords,
		public readonly array $authors,
		public readonly bool $sectionBar
	) {
	}

	public static function names( string $language ): array {
		$lang = MessageCatalog::language( $language );
		$wiki = MessageCatalog::json( 'resources/wiki-names.json' )['rendering'];
		return [
			'debates' => $wiki['Debate.categories.debates'][$lang],
			'arguments' => $wiki['Argument.categories.arguments'][$lang],
			'keyword' => $wiki['Common.props.keyword'][$lang],
			'author' => $wiki['Common.props.author'][$lang],
			'keyword-form' => $wiki['Common.forms.search_by_keywords_title'][$lang],
			'advanced-form' => $lang === 'fr' ? 'Recherche avancée' : 'Advanced search',
			'sections-field' => $lang === 'fr' ? 'rubriques' : 'sections',
			'keywords-field' => $lang === 'fr' ? 'mots-clés' : 'keywords',
			'authors-field' => $lang === 'fr' ? 'auteurs' : 'authors',
		];
	}

	public static function fromParams( array $params, string $language ): self {
		$lang = MessageCatalog::language( $language );
		$names = self::names( $lang );
		$rawType = trim( $params['type'] ?? $names['debates'] );
		$type = match ( mb_strtolower( $rawType, 'UTF-8' ) ) {
			'débats', 'debates' => 'debates',
			'arguments' => 'arguments',
			default => throw new \InvalidArgumentException( 'Invalid search page type' ),
		};
		return new self(
			$lang,
			$type,
			self::parseList( $params['sections'] ?? $params['rubriques'] ?? '' ),
			self::parseList( $params['keywords'] ?? $params['mots-clés'] ?? '' ),
			self::parseList( $params['authors'] ?? $params['auteurs'] ?? '' ),
			trim( $params['section-bar'] ?? $params['barre-rubriques'] ?? '' ) !== ''
		);
	}

	/** Commas are the historical field separator. Reject query syntax, not ordinary punctuation. */
	public static function parseList( string $value ): array {
		if ( strlen( $value ) > 16384 ) {
			throw new \InvalidArgumentException( 'Search list is too long' );
		}
		$values = [];
		foreach ( explode( ',', $value ) as $item ) {
			$item = trim( html_entity_decode( $item, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( $item === '' ) {
				continue;
			}
			self::assertLiteral( $item );
			$values[] = $item;
		}
		if ( count( $values ) > 32 ) {
			throw new \InvalidArgumentException( 'Too many search values' );
		}
		return $values;
	}

	public static function assertLiteral( string $value ): void {
		// In particular, prevent SMW wildcard/comparator expressions and escaped
		// closing delimiters. Invalid input must never broaden a query.
		if ( $value === '' || strlen( $value ) > 1024 ||
			!mb_check_encoding( $value, 'UTF-8' ) ||
			preg_match( '/[\[\]{}|<>\p{C}]/u', $value ) ||
			preg_match( '/&(?:#[xX]?[0-9a-fA-F]+;?|[a-zA-Z][a-zA-Z0-9]+;)/u', $value ) ||
			str_contains( $value, '::' ) ||
			preg_match( '/^(?:[!~≤≥=]|(?:like|nlike|in|not|phrase):)/iu', $value ) ||
			in_array( $value, [ '+', '*' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid literal search value' );
		}
	}

	public function typeLabel(): string {
		return self::names( $this->language )[$this->type];
	}

	/** Advanced: OR on sections; related/cloud: AND on sections. All selected keywords AND. */
	public function condition( string $mode ): string {
		if ( !in_array( $mode, [ 'advanced', 'related', 'cloud' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid search query mode' );
		}
		$names = self::names( $this->language );
		$base = '[[Category:' . $this->typeLabel() . ']]';
		$properties = '';
		foreach ( array_unique( $this->keywords ) as $keyword ) {
			self::assertLiteral( $keyword );
			$properties .= '[[' . $names['keyword'] . '::' . $keyword . ']]';
		}
		// Historical related suggestions did not constrain authors.
		if ( $mode !== 'related' ) {
			foreach ( array_unique( $this->authors ) as $author ) {
				self::assertLiteral( $author );
				$properties .= '[[' . $names['author'] . '::' . $author . ']]';
			}
		}
		$sections = [];
		foreach ( array_unique( $this->sections ) as $section ) {
			self::assertLiteral( $section );
			$sections[] = '[[Category:' . $section . ']]';
		}
		if ( $mode === 'advanced' && $sections ) {
			return implode( ' OR ', array_map(
				static fn ( string $section ): string => $base . $section . $properties,
				$sections
			) );
		}
		return $base . implode( '', $sections ) . $properties;
	}

	/** QueryFormLink compatibility: an ordered prefix, not an unordered taxonomy. */
	public static function queryParams( string $language, string $form, string $type,
		array $keywords = [], array $sections = [] ): array {
		$names = self::names( $language );
		// Page Forms obtains these keys via parse_str(), which normalizes
		// spaces in the outer form name to underscores.
		$form = str_replace( ' ', '_', $form );
		$params = [ $form . '[type]' => $names[$type] ];
		if ( $keywords ) {
			$params[$form . '[' . $names['keywords-field'] . ']'] = implode( ',', $keywords );
		}
		if ( $sections ) {
			$params[$form . '[' . $names['sections-field'] . ']'] = implode( ',', $sections );
		}
		$params['_run'] = '';
		return $params;
	}

	public static function related( array $values, array $selected ): array {
		$values = array_values( array_diff( array_unique( $values ), $selected, [ '' ] ) );
		// Arrays 2.2.1's historical #arraysort:asc defaults to LC_COLLATE string ordering.
		sort( $values, SORT_LOCALE_STRING );
		return $values;
	}

	/** Embedded SMW StringResult may return [value, noparse, isHTML]. */
	public static function parseCount( mixed $output ): int {
		$value = is_array( $output ) ? ( $output[0] ?? null ) : $output;
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^[0-9]+$/D', trim( $value ) ) ) {
			return (int)trim( $value );
		}
		throw new \RuntimeException( 'Non-numeric SMW search count' );
	}

	public static function cloudDimensions( int $count ): array {
		return $count < 15 ? [ 120, 300, 150, 200 ] :
			( $count < 50 ? [ 300, 600, 110, 200 ] : [ 300, 1000, 110, 200 ] );
	}

	/** SRF invokes one adapter per tag; transport context without Variables or a parser-global slot. */
	public function cloudContext(): string {
		return base64_encode( json_encode( [ $this->typeLabel(), implode( ',', $this->keywords ) ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) );
	}

	public static function fromCloudContext( string $encoded, string $language ): self {
		if ( strlen( $encoded ) > 24000 || ( $decoded = base64_decode( $encoded, true ) ) === false ) {
			throw new \InvalidArgumentException( 'Invalid cloud context' );
		}
		try {
			$data = json_decode( $decoded, true, 4, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			throw new \InvalidArgumentException( 'Invalid cloud context', 0, $e );
		}
		if ( !is_array( $data ) || array_keys( $data ) !== [ 0, 1 ] ||
			!is_string( $data[0] ) || !is_string( $data[1] ) ) {
			throw new \InvalidArgumentException( 'Invalid cloud context' );
		}
		return self::fromParams( [ 'type' => $data[0], 'keywords' => $data[1] ], $language );
	}
}
