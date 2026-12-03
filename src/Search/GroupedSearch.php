<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\SemanticSearchClient;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/** Separate bounded retrieval for each page type, without changing native search. */
final class GroupedSearch {
	private const CANDIDATE_LIMIT = 15;
	private const MIN_NATIVE = 3;

	private static function retrieve( MediaWikiServices $services, IContextSource $context, $anonymous,
		array $config, string $term, string $category, string $group, array &$checked ): array {
		$engine = $services->getSearchEngineFactory()->create();
		if ( !$engine instanceof \CirrusSearch\CirrusSearch ) {
			throw new \RuntimeException( 'Unsupported search engine' );
		}
		$engine->setNamespaces( [ NS_MAIN ] );
		$engine->setLimitOffset( self::CANDIDATE_LIMIT );
		$engine->setFeatureData( 'rewrite', false );
		$engine->setFeatureData( 'interwiki', false );
		$engine->setFeatureData( 'snippets', [] );
		$matches = ArgumentCandidates::resultSet( $engine->searchText( $term . ' incategory:"' . $category . '"' ) );
		if ( $matches === null ) {
			throw new \RuntimeException( 'Search unavailable' );
		}
		$items = [];
		foreach ( array_slice( $matches->extractTitles(), 0, self::CANDIDATE_LIMIT ) as $title ) {
			$record = $title instanceof Title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked ) : null;
			if ( !$record || PublicSearchPage::classify( $record, $config ) !== $group ) {
				continue;
			}
			$items[$record['id']] = [ 'page_id' => $record['id'], 'title' => $record['title']->getText(),
				'url' => $record['title']->getLocalURL() ];
		}
		return array_values( $items );
	}

	/** At most 30 candidates, with shared per-request verification and original source ranks. */
	private static function verifyDebates( MediaWikiServices $services, IContextSource $context, $anonymous,
		array $config, array $results, array &$checked ): array {
		$verified = [];
		$classified = [];
		foreach ( NativeSearchRanking::DEBATE_MODES as $mode ) {
			$verified[$mode] = [];
			foreach ( $results[$mode] as $offset => $candidate ) {
				$id = $candidate['page_id'];
				if ( !array_key_exists( $id, $classified ) ) {
					$title = Title::newFromText( $candidate['title'], NS_MAIN );
					$record = $title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked ) : null;
					$classified[$id] = $record && $record['id'] === $id &&
						$record['revision'] === $candidate['revision_id'] && $record['title']->getText() === $candidate['title'] &&
						PublicSearchPage::classify( $record, $config ) === 'debates'
						? [ 'page_id' => $id, 'title' => $record['title']->getText(), 'url' => $record['title']->getLocalURL() ]
						: null;
				}
				if ( $classified[$id] !== null ) {
					$verified[$mode][] = $classified[$id] + [ 'score' => $candidate['score'], 'rank' => $offset + 1 ];
				}
			}
		}
		return $verified;
	}

	public static function find( IContextSource $context, string $query, int $limit = 5,
		?SemanticSearchClient $semanticClient = null ): array {
		$groups = [ 'debates' => [], 'arguments' => [] ];
		$semanticStatus = $semanticClient === null ? 'disabled' : 'skipped';
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $lang );
		if ( !$config || $limit < 1 || $limit > 10 || !NativeSearchRanking::supports( $query ) ) {
			return [ 'status' => 'unsupported', 'semantic_status' => $semanticStatus ] + $groups;
		}
		$anonymous = $services->getUserFactory()->newAnonymous();
		$checked = [];
		$complete = true;
		$relaxedTerm = NativeSearchRanking::relaxedTerm( $query, $lang );
		foreach ( [ 'debates' => $lang === 'fr' ? 'Débats' : 'Debates', 'arguments' => 'Arguments' ] as $group => $category ) {
			$native = $relaxed = [];
			$groupComplete = true;
			try {
				$native = self::retrieve( $services, $context, $anonymous, $config, $query, $category, $group, $checked );
				if ( count( $native ) < min( $limit, self::MIN_NATIVE ) && $relaxedTerm !== null ) {
					$relaxed = self::retrieve( $services, $context, $anonymous, $config, $relaxedTerm, $category, $group, $checked );
				}
			} catch ( \Throwable $e ) {
				$groupComplete = $complete = false;
			}
			$groups[$group] = NativeSearchRanking::rank( $query, $lang, $native, $relaxed, $limit );
			if ( $group === 'debates' && $groupComplete && $semanticClient !== null &&
				NativeSearchRanking::shouldUseSemantic( $query, $lang, $native, $relaxed ) ) {
				try {
					$response = $semanticClient->searchDebates( $lang, $query, 10 );
					$semanticStatus = $response['status'];
					if ( $semanticStatus === 'ok' ) {
						$verified = self::verifyDebates( $services, $context, $anonymous, $config, $response['results'], $checked );
						$groups[$group] = NativeSearchRanking::rankDebates( $query, $lang, $native, $relaxed, $verified, $limit );
					}
				} catch ( \Throwable ) {
					// The optional enrichment never discards the lexical results.
					$semanticStatus = 'unavailable';
				}
			}
		}
		return [ 'status' => $complete ? 'ok' : 'partial', 'semantic_status' => $semanticStatus ] + $groups;
	}
}
