<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\Wikidebates\PortalPages;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

/** Native metadata presentation, independent of SMW and SRF. */
final class MetadataSearchRenderer {
	public static function read( IContextSource $context, SearchCriteria $criteria, string $mode ): array {
		$result = MetadataIndex::searchCandidate( $context, $criteria, $mode );
		if ( !$result['current_complete_markers'] ) {
			throw new \RuntimeException( 'Incomplete metadata search scope' );
		}
		return $result;
	}

	public static function message( string $key, string $language ): string {
		return MessageCatalog::plainMessage( 'wikidebates-search-' . $key, $language );
	}

	public static function offset( string $value ): int {
		if ( !preg_match( '/^(?:0|[1-9][0-9]{0,5})$/D', $value ) ||
			(int)$value > 200000 || (int)$value % MetadataSearchPresentation::PAGE_SIZE !== 0 ) {
			throw new \InvalidArgumentException( 'Invalid metadata result offset' );
		}
		return (int)$value;
	}

	/** Further results repeat the complete search criteria, not a stored snapshot. */
	public static function pageUrl( SearchCriteria $criteria, int $offset ): string {
		self::offset( (string)$offset );
		return SpecialPage::getTitleFor( 'MetadataResults' )->getLocalURL( [
			'type' => $criteria->type,
			'sections' => implode( ',', $criteria->sections ),
			'keywords' => implode( ',', $criteria->keywords ),
			'authors' => implode( ',', $criteria->authors ),
			'offset' => $offset,
		] );
	}

	private static function pageLink( array $page, ?Parser $parser ): string {
		$title = Title::makeTitle( NS_MAIN, str_replace( ' ', '_', $page['title'] ) );
		$link = $parser ? PortalPages::knownLink( $parser, $title, $page['id'] ) :
			Html::element( 'a', [ 'href' => $title->getLocalURL(),
				'title' => $title->getPrefixedText() ], $title->getText() );
		return Html::rawElement( 'span', [ 'class' => 'hover-map' ], $link );
	}

	public static function results( SearchCriteria $criteria, array $pages, int $offset = 0,
		?Parser $parser = null ): string {
		self::offset( (string)$offset );
		$window = MetadataSearchPresentation::resultWindow( $pages,
			MediaWikiServices::getInstance()->getCollationFactory()->getCategoryCollation(), $offset );
		$total = $window['total'];
		$lang = $criteria->language;
		$count = $total === 0 ? '' : ( $total === 1 ? '1 page' : Html::element( 'p', [], $total . ' pages' ) );
		$groups = '';
		foreach ( $window['groups'] as $group ) {
			$items = '';
			foreach ( $group['pages'] as $page ) {
				$items .= Html::rawElement( 'li', [], self::pageLink( $page, $parser ) );
			}
			$groups .= Html::rawElement( 'div', [ 'class' => 'mw-category-group' ],
				Html::element( 'h3', [], $group['heading'] ) . Html::rawElement( 'ul', [], $items ) );
		}
		$links = [];
		foreach ( [ 'previous' => 'previous', 'next' => 'more' ] as $key => $label ) {
			if ( $window[$key] !== null ) {
				// A stale offset can exceed the current total after edits.
				// Always allow recovery to the first nonempty window.
				$target = $key === 'previous' && !$window['groups'] ? 0 : $window[$key];
				$links[] = Html::element( 'a', [ 'href' => self::pageUrl( $criteria, $target ),
					'rel' => $key === 'next' ? 'next' : 'prev' ], self::message( $label, $lang ) );
			}
		}
		return $count . ( $groups === '' ? Html::element( 'i', [], self::message( 'none', $lang ) ) :
			Html::rawElement( 'div', [ 'class' => 'mw-category wk-metadata-results' ], $groups ) ) .
			( !$links ? '' : Html::rawElement( 'p', [ 'class' => 'wk-metadata-pagination' ],
				implode( ' | ', $links ) ) );
	}

	/** Always retain real HTML links, including when a word cannot be placed in SVG. */
	public static function cloud( SearchCriteria $criteria, array $counts, callable $link ): string {
		$cloud = MetadataSearchPresentation::cloud( $counts );
		if ( !$cloud['tags'] ) {
			return '';
		}
		$items = '';
		foreach ( $cloud['tags'] as $tag ) {
			$items .= Html::rawElement( 'li', [
				'style' => 'font-size:' . number_format( $tag['size'], 6, '.', '' ) . '%',
			], $link( $tag['keyword'] ) );
		}
		return Html::rawElement( 'div', [
			'class' => 'wk-metadata-cloud', 'data-width' => $cloud['width'], 'data-height' => $cloud['height'],
		], Html::rawElement( 'details', [ 'open' => true, 'class' => 'wk-metadata-cloud-fallback' ],
			Html::element( 'summary', [], self::message( 'all-cloud-tags', $criteria->language ) ) .
			Html::rawElement( 'ul', [ 'class' => 'wk-metadata-cloud-links' ], $items ) ) );
	}
}
