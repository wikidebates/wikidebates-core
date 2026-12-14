<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\Wikidebates\Search\SearchCriteria;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;

/** Native predicate for the editorial recommendations in Movepagetext. */
final class PageTypeLookup {
	public static function register( Parser $parser ): void {
		$parser->setFunctionHook( 'wkpagetype', [ self::class, 'render' ] );
	}

	public static function render( Parser $parser, string $name = '', string $kind = '' ): string {
		// The requested page's current identity can change independently of
		// the page containing this predicate. Never cache the answer.
		$parser->getOutput()->updateCacheExpiry( 0 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		if ( !in_array( $kind, [ 'arguments', 'debates' ], true ) ||
			!in_array( $lang, [ 'fr', 'en' ], true ) ) {
			return '';
		}
		// PAGENAME returns wikitext-escaped entities (e.g. &#39; and
		// &#38;). Use MediaWiki's title parser to decode and validate them
		// once, instead of rejecting their # before normalization.
		$title = Title::newFromText( trim( $name ) );
		if ( !$title || $title->getNamespace() !== NS_MAIN ||
			$title->isExternal() || $title->getFragment() !== '' ) {
			return '';
		}
		try {
			$pages = PortalPages::read( $services, [ $title->getDBkey() ],
				SearchCriteria::names( $lang )[$kind] );
			return isset( $pages[$title->getDBkey()] ) ? '1' : '';
		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			wfDebugLog( 'Wikidebates', 'Native page type lookup failed: ' . get_class( $e ) );
			return '';
		}
	}
}
