<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/**
 * Independent presentation model for the native search candidate.
 * No SMW/SRF classes, globals, cache or public route.
 */
final class MetadataSearchPresentation {
	public const PAGE_SIZE = 250;
	public const MAX_TAGS = 1000;

	/**
	 * Native result windows preserve the 250-result inline page size.
	 * The caller supplies the configured MediaWiki collation, not a
	 * database-dependent binary title order. Offsets refer to this order.
	 */
	public static function resultWindow( array $pages, \Collation $collation, int $offset = 0 ): array {
		if ( $offset < 0 || $offset % self::PAGE_SIZE !== 0 ) {
			throw new \InvalidArgumentException( 'Invalid metadata result offset' );
		}
		$sorted = [];
		$seen = [];
		foreach ( $pages as $page ) {
			if ( !is_int( $page['id'] ?? null ) || $page['id'] < 1 ||
				!is_string( $page['title'] ?? null ) || $page['title'] === '' ||
				isset( $seen[$page['id']] ) ) {
				throw new \InvalidArgumentException( 'Invalid or duplicate metadata result' );
			}
			$seen[$page['id']] = true;
			$sorted[] = [ 'page' => $page, 'key' => $collation->getSortKey( $page['title'] ) ];
		}
		usort( $sorted, static fn ( array $a, array $b ): int =>
			strcmp( $a['key'], $b['key'] ) ?: strcmp( $a['page']['title'], $b['page']['title'] ) ?:
				$a['page']['id'] <=> $b['page']['id'] );
		$groups = [];
		foreach ( array_slice( $sorted, $offset, self::PAGE_SIZE ) as $entry ) {
			$heading = $collation->getFirstLetter( $entry['page']['title'] );
			$groups[$heading][] = $entry['page'];
		}
		return [
			'total' => count( $sorted ),
			'offset' => $offset,
			'previous' => $offset > 0 ? $offset - self::PAGE_SIZE : null,
			'next' => $offset + self::PAGE_SIZE < count( $sorted ) ? $offset + self::PAGE_SIZE : null,
			'groups' => array_map( static fn ( $heading, array $rows ): array =>
				[ 'heading' => (string)$heading, 'pages' => $rows ], array_keys( $groups ), array_values( $groups ) ),
		];
	}

	/**
	 * Same dimensions, 1,000-tag cap and logarithmic scaling as the old
	 * SRF 6.0.2 wordcloud. A frequency is the number of distinct public
	 * matching pages. Do not infer identity from a folded spelling.
	 *
	 * Equal-frequency ties at the cap are deliberately deterministic.
	 * Legacy SRF used insertion order for such ties; compare on real data
	 * before activation. The client layout and pagination route are separate.
	 */
	public static function cloud( array $counts ): array {
		$seen = [];
		foreach ( $counts as $row ) {
			$keyword = $row['keyword'] ?? null;
			$frequency = $row['pages'] ?? null;
			if ( !is_string( $keyword ) || $keyword === '' || !is_int( $frequency ) || $frequency < 1 ||
				isset( $seen[$keyword] ) ) {
				throw new \InvalidArgumentException( 'Invalid or duplicate metadata keyword count' );
			}
			$seen[$keyword] = true;
		}
		[ $height, $width, $minSize, $maxSize ] = SearchCriteria::cloudDimensions( count( $counts ) );
		usort( $counts, static fn ( array $a, array $b ): int =>
			$b['pages'] <=> $a['pages'] ?: strnatcasecmp( $a['keyword'], $b['keyword'] ) ?:
				strcmp( $a['keyword'], $b['keyword'] ) );
		$tags = array_slice( $counts, 0, self::MAX_TAGS );
		if ( $tags ) {
			$min = $tags[count( $tags ) - 1]['pages'];
			$max = $tags[0]['pages'];
			$span = $max === $min ? 1 : log( $max ) - log( $min );
			foreach ( $tags as &$tag ) {
				$tag['size'] = $minSize + ( $maxSize - $minSize ) * ( log( $tag['pages'] ) - log( $min ) ) / $span;
			}
			unset( $tag );
			usort( $tags, static fn ( array $a, array $b ): int =>
				strnatcasecmp( $a['keyword'], $b['keyword'] ) ?: strcmp( $a['keyword'], $b['keyword'] ) );
		}
		return [
			'height' => $height, 'width' => $width,
			'distinct' => count( $counts ), 'omitted' => count( $counts ) - count( $tags ),
			'tags' => $tags,
		];
	}
}
