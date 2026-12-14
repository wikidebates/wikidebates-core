<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Extension\Wikidebates\SemanticSearchClient;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Specials\SpecialSearch;

/** First-page supplementary panel; never intercept navigation or replace native results. */
final class NativeSearchResults {
	public static function eligible( string $method, ?string $profile, array $namespaces,
		string $prefix, array $params, string $term, array $defaultNamespaces = [] ): bool {
		// MediaWiki 1.43 can infer advanced from user namespaces in a different
		// order than the sorted default profile. Only admit the same namespace
		// set without an explicitly selected profile or any search filters.
		if ( $profile === 'advanced' && !array_key_exists( 'profile', $params ) ) {
			sort( $namespaces, SORT_NUMERIC );
			sort( $defaultNamespaces, SORT_NUMERIC );
			if ( $namespaces === $defaultNamespaces ) {
				$profile = 'default';
			}
		}
		if ( $method !== 'GET' || $profile !== 'default' || !in_array( NS_MAIN, $namespaces, true ) ||
			$prefix !== '' || !NativeSearchRanking::supports( $term ) ) {
			return false;
		}
		$allowed = [ 'title', 'search', 'fulltext', 'go', 'profile', 'offset', 'limit', 'useskin', 'uselang', 'wprov' ];
		foreach ( $params as $key => $value ) {
			if ( !in_array( $key, $allowed, true ) || !is_scalar( $value ) ) {
				return false;
			}
		}
		return !isset( $params['offset'] ) || in_array( (string)$params['offset'], [ '', '0' ], true );
	}

	/** Request policy shared by the real search hook and disposable HTTP tests. */
	public static function eligibleRequest( SpecialSearch $special, string $term ): bool {
		$request = $special->getRequest();
		$params = $request->getValues();
		$type = NativeSearchTypeHooks::activeFilter( $special );
		if ( $type === IndexedSearchType::OTHER ) {
			return false;
		}
		if ( $type !== null && ( $params['srbackend'] ?? null ) === TypedCirrusSearch::BACKEND &&
			( $params['wdtype'] ?? null ) === $type ) {
			unset( $params['srbackend'], $params['wdtype'] );
		}
		$profile = $special->getProfile();
		$defaults = $profile === 'advanced' && !array_key_exists( 'profile', $params )
			? MediaWikiServices::getInstance()->getSearchEngineConfig()->defaultNamespaces()
			: [];
		return self::eligible( $request->getMethod(), $profile, $special->getNamespaces(),
			$special->getPrefix(), $params, $term, $defaults );
	}

	public static function onSpecialSearchResultsAppend( SpecialSearch $special, OutputPage $out, string $term ): void {
		if ( !$special->getConfig()->get( 'WikidebatesNativeSearchResultsEnabled' ) ) {
			return;
		}
		if ( !self::eligibleRequest( $special, $term ) ||
			!$special->getSearchEngine() instanceof \CirrusSearch\CirrusSearch ) {
			return;
		}
		try {
			$config = $special->getConfig();
			$client = null;
			$debatesEnabled = (bool)$config->get( 'WikidebatesNativeSearchSemanticDebatesEnabled' );
			$argumentsEnabled = (bool)$config->get( 'WikidebatesNativeSearchSemanticArgumentsEnabled' );
			if ( $debatesEnabled || $argumentsEnabled ) {
				$socket = $config->get( 'WikidebatesSemanticSearchSocket' );
				$timeout = $config->get( 'WikidebatesSemanticSearchTimeoutMs' );
				if ( is_string( $socket ) && $socket !== '' && is_int( $timeout ) ) {
					$client = new SemanticSearchClient( $socket, $timeout );
				}
			}
			$rankingV2 = (bool)$config->get( 'WikidebatesNativeSearchArgumentRankingV2Enabled' );
			$result = GroupedSearch::find( $special->getContext(), $term, 5, $client,
				$argumentsEnabled, $debatesEnabled, null, $rankingV2,
				debateRelaxation: $rankingV2 ? 'deferred' : 'reference', debatePrefix: $rankingV2,
				debateFocus: $rankingV2 );
			$groups = match ( NativeSearchTypeHooks::activeFilter( $special ) ) {
				IndexedSearchType::DEBATE => [ 'debates' ],
				IndexedSearchType::ARGUMENT => [ 'arguments' ],
				default => [ 'debates', 'arguments' ],
			};
			if ( $result['status'] !== 'ok' ||
				!array_filter( array_intersect_key( $result, array_flip( $groups ) ) ) ) {
				return;
			}
			$html = Html::element( 'h2', [ 'id' => 'wk-native-search-heading' ],
				$special->msg( 'wikidebates-native-search-selection' )->text() );
			foreach ( $groups as $group ) {
				if ( !$result[$group] ) {
					continue;
				}
				$html .= Html::element( 'h3', [], $special->msg( 'wikidebates-native-search-' . $group )->text() );
				$list = '';
				foreach ( $result[$group] as $item ) {
					$list .= Html::rawElement( 'li', [], Html::element( 'a', [ 'href' => $item['url'] ], $item['title'] ) );
				}
				$html .= Html::rawElement( 'ul', [], $list );
			}
			$html .= Html::element( 'p', [], $special->msg( 'wikidebates-native-search-selection-note' )->text() );
			$out->addHTML( Html::rawElement( 'section', [ 'id' => 'wk-native-search-selection',
				'aria-labelledby' => 'wk-native-search-heading' ], $html ) );
			$out->addModules( 'ext.wikidebates.nativeSearch.results' );
		} catch ( \Throwable $e ) {
			// The optional panel must never turn a successful native search into an error.
		}
	}
}
