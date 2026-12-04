<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use CirrusSearch\CirrusSearch;
use MediaWiki\Context\RequestContext;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Specials\SpecialSearch;
use SearchEngine;

/** Configure only the engine instance used by the current Special:Search. */
final class NativeSearchTypeHooks {
	private static ?\WeakReference $page = null;

	public static function enabled( SpecialSearch $special ): bool {
		$config = $special->getConfig();
		return $config->get( 'WikidebatesNativeSearchTypeIndexEnabled' ) &&
			$config->get( 'WikidebatesNativeSearchTypeFiltersEnabled' );
	}

	public static function onSpecialSearchSetupEngine( SpecialSearch $special, string $profile,
		SearchEngine $engine ): void {
		self::$page = null;
		if ( !self::enabled( $special ) || !$engine instanceof CirrusSearch ) {
			return;
		}
		self::$page = \WeakReference::create( $special );
		$special->getOutput()->addModuleStyles( 'ext.wikidebates.nativeSearch.types.styles' );
		$fields = $engine->getFeatureData( CirrusSearch::EXTRA_FIELDS_TO_EXTRACT );
		$fields = is_array( $fields ) ? $fields : [];
		if ( !in_array( IndexedSearchType::FIELD, $fields, true ) ) {
			$fields[] = IndexedSearchType::FIELD;
		}
		$engine->setFeatureData( CirrusSearch::EXTRA_FIELDS_TO_EXTRACT, $fields );

		// The separately configured alternate backend avoids changing
		// $wgSearchType, which CirrusSearch checks for exact navigation and
		// namespace-prefix resolution. No request globals or query text changes.
		if ( !$engine instanceof TypedCirrusSearch ) {
			return;
		}
		$type = $special->getRequest()->getVal( 'wdtype' );
		if ( NativeSearchTypeFilter::supports( $type ) ) {
			$engine->setFeatureData( TypedCirrusSearch::FEATURE, $type );
			$special->setExtraParam( 'wdtype', $type );
		}
	}

	public static function activeFilter( SpecialSearch $special ): ?string {
		if ( !self::enabled( $special ) || !$special->getSearchEngine() instanceof TypedCirrusSearch ) {
			return null;
		}
		$type = $special->getSearchEngine()->getFeatureData( TypedCirrusSearch::FEATURE );
		return is_string( $type ) && NativeSearchTypeFilter::supports( $type ) ? $type : null;
	}

	private static function alternateAvailable(): bool {
		return in_array( TypedCirrusSearch::BACKEND,
			MediaWikiServices::getInstance()->getSearchEngineConfig()->getSearchTypes(), true );
	}

	/** Native profile tabs change the namespace scope, not the content type. */
	public static function onSpecialSearchProfiles( array &$profiles ): void {
		$context = RequestContext::getMain();
		$config = $context->getConfig();
		if ( !$config->get( 'WikidebatesNativeSearchTypeIndexEnabled' ) ||
			!$config->get( 'WikidebatesNativeSearchTypeFiltersEnabled' ) || !self::alternateAvailable() ) {
			return;
		}
		$request = $context->getRequest();
		$type = $request->getVal( 'wdtype' );
		if ( $request->getVal( 'srbackend' ) !== TypedCirrusSearch::BACKEND ||
			!NativeSearchTypeFilter::supports( $type ) ) {
			return;
		}
		foreach ( $profiles as &$profile ) {
			$profile['parameters']['srbackend'] = TypedCirrusSearch::BACKEND;
			$profile['parameters']['wdtype'] = $type;
		}
	}

	/** Only search parameters; never copy offset, save-preference tokens or unrelated input. */
	public static function filterParameters( array $request, string $term, ?string $type ): array {
		$params = [ 'search' => $term, 'fulltext' => 1 ];
		$allowed = [ 'profile', 'prefix', 'sort', 'limit', 'runsuggestion', 'uselang', 'useskin',
			'wprov', 'advancedSearch-current' ];
		foreach ( $request as $key => $value ) {
			if ( is_string( $key ) && is_scalar( $value ) &&
				( in_array( $key, $allowed, true ) || preg_match( '/^ns\d+$/D', $key ) ) ) {
				$params[$key] = $value;
			}
		}
		if ( NativeSearchTypeFilter::supports( $type ) ) {
			$params['srbackend'] = TypedCirrusSearch::BACKEND;
			$params['wdtype'] = $type;
		}
		return $params;
	}

	/**
	 * Render before the native result list. AdvancedSearch may remove the
	 * native advanced fieldset; keep the navigation and form-associated
	 * hidden inputs outside it.
	 */
	public static function onSpecialSearchResults( string $term, &$titleMatches, &$textMatches ): void {
		$special = self::$page?->get();
		if ( !$special instanceof SpecialSearch || !self::enabled( $special ) ||
			$special->getRequest() !== RequestContext::getMain()->getRequest() ||
			!self::alternateAvailable() ) {
			return;
		}
		$active = self::activeFilter( $special );
		$items = '';
		$request = $special->getRequest()->getValues();
		foreach ( [
			'all' => 'wikidebates-native-search-type-all',
			'debate' => 'wikidebates-native-search-debates',
			'argument' => 'wikidebates-native-search-arguments',
			'other' => 'wikidebates-native-search-type-other',
		] as $type => $message ) {
			$params = self::filterParameters( $request, $term, $type );
			$attrs = [ 'href' => $special->getPageTitle()->getLocalURL( $params ) ];
			if ( ( $active ?? 'all' ) === $type ) {
				$attrs['aria-current'] = 'page';
			}
			$items .= Html::element( 'a', $attrs, $special->msg( $message )->text() );
		}
		if ( $active !== null ) {
			// HTML form association survives AdvancedSearch replacing
			// #mw-searchoptions, without copying security-sensitive fields.
			$form = $special->getProfile() === 'advanced' ? 'powersearch' : 'search';
			foreach ( [ 'wdtype' => $active, 'srbackend' => TypedCirrusSearch::BACKEND ] as $key => $value ) {
				$items .= Html::element( 'input', [
					'type' => 'hidden', 'name' => $key, 'value' => $value, 'form' => $form,
				] );
			}
		}
		$out = $special->getOutput();
		$out->addHTML( Html::rawElement( 'nav', [
			'id' => 'wk-native-search-types',
			'aria-label' => $special->msg( 'wikidebates-native-search-type-navigation' )->text(),
		], $items ) );
		$out->addModules( 'ext.wikidebates.nativeSearch.results' );
	}

}
