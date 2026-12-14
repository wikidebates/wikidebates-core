<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use CirrusSearch\CirrusSearch;
use CirrusSearch\Search\ArrayCirrusSearchResult;
use HtmlArmor;
use MediaWiki\Html\Html;
use MediaWiki\Specials\SpecialSearch;
use SearchResult;

/** Decorate the native HTML without re-rendering snippets or querying pages. */
final class NativeSearchTypePresentation {
	private static function enabled( SpecialSearch $special, SearchResult $result ): bool {
		return NativeSearchTypeHooks::enabled( $special ) &&
			$special->getSearchEngine() instanceof CirrusSearch &&
			$result->getTitle() && !$result->getTitle()->isExternal();
	}

	/** Never infer an ordinary page from an absent or unknown index field. */
	public static function messageForType( $type ): ?string {
		return match ( $type ) {
			IndexedSearchType::DEBATE => 'wikidebates-native-search-debate-item',
			IndexedSearchType::ARGUMENT => 'wikidebates-native-search-argument-item',
			IndexedSearchType::OTHER => 'wikidebates-native-search-type-page',
			default => null,
		};
	}

	private static function label( string $text ): string {
		return Html::element( 'span', [ 'class' => 'wk-native-search-type-label' ], $text );
	}

	/** Main namespace only, after FullSearchResultWidget's read-permission check. */
	public static function onShowSearchHit( SpecialSearch $special, SearchResult $result, array $terms,
		&$link, &$redirect, &$section, &$extract, &$score, &$size, &$date, &$related, &$html ): void {
		if ( !self::enabled( $special, $result ) || $result->getTitle()->getNamespace() !== NS_MAIN ) {
			return;
		}
		$data = $result->getExtensionData();
		$type = $data[ArrayCirrusSearchResult::EXTRA_FIELDS][IndexedSearchType::FIELD] ?? null;
		$message = self::messageForType( $type );
		if ( $message !== null ) {
			$link = self::label( $special->msg( $message )->text() ) . $link;
		}
	}

	/** Strip an exact, redundant namespace prefix without losing markup. */
	public static function removePrefix( string $snippet, string $prefix ): string {
		if ( $prefix === '' ) {
			return $snippet;
		}
		foreach ( array_unique( [ htmlspecialchars( $prefix, ENT_QUOTES ), $prefix ] ) as $candidate ) {
			if ( str_starts_with( $snippet, $candidate ) && strlen( $snippet ) > strlen( $candidate ) ) {
				return substr( $snippet, strlen( $candidate ) );
			}
		}
		return $snippet;
	}

	/**
	 * Non-main namespace labels are public metadata. The title hook also
	 * covers file/thumbnail results and title-only permission fallbacks,
	 * for which MediaWiki does not run ShowSearchHit.
	 */
	public static function onShowSearchHitTitle( &$title, &$snippet, SearchResult $result, array $terms,
		SpecialSearch $special, &$query, &$attributes ): void {
		if ( !self::enabled( $special, $result ) || $title->getNamespace() === NS_MAIN ||
			$title->isExternal() || $title->getFragment() !== '' ) {
			return;
		}
		$label = $special->getContentLanguage()->getFormattedNsText( $title->getNamespace() );
		if ( $label === '' ) {
			return;
		}
		if ( $snippet === null ) {
			$body = htmlspecialchars( $title->getText(), ENT_QUOTES );
		} else {
			$prefix = substr( $title->getPrefixedText(), 0, -strlen( $title->getText() ) );
			$body = self::removePrefix( HtmlArmor::getHtml( $snippet ) ?? '', $prefix );
		}
		$snippet = new HtmlArmor( self::label( $label ) . $body );
	}
}
