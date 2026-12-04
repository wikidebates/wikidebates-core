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
		array $config, string $term, string $category, string $group, array &$checked, ?SearchProfile $profile, SearchPageClassifier $classifier ): array {
		$started = $profile?->start();
		try {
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
			$titles = array_slice( $matches->extractTitles(), 0, self::CANDIDATE_LIMIT );
		} finally {
			$profile?->finish( 'cirrus.text', $started );
		}
		$profile?->count( 'lexical.received', count( $titles ) );
		$records = [];
		foreach ( $titles as $title ) {
			$record = $title instanceof Title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked, $profile ) : null;
			if ( $record ) {
				$records[] = $record;
			}
		}
		$classifier->prepare( $records );
		$items = [];
		foreach ( $records as $record ) {
			if ( $classifier->classify( $record ) !== $group ) {
				continue;
			}
			$items[$record['id']] = [ 'page_id' => $record['id'], 'title' => $record['title']->getText(),
				'url' => $record['title']->getLocalURL() ];
		}
		return array_values( $items );
	}

	/** A single bounded native completion call, no extra catalogue or daemon lookup. */
	private static function retrieveArgumentCompletion( MediaWikiServices $services, IContextSource $context,
		$anonymous, array $config, string $query, array &$checked, ?SearchProfile $profile, SearchPageClassifier $classifier ): array {
		$started = $profile?->start();
		try {
			$engine = $services->getSearchEngineFactory()->create();
			if ( !$engine instanceof \CirrusSearch\CirrusSearch ) {
				return [];
			}
			$engine->setNamespaces( [ NS_MAIN ] );
			$engine->setLimitOffset( self::CANDIDATE_LIMIT );
			$titles = array_slice( $engine->extractTitles( $engine->completionSearchWithVariants( $query ) ), 0, self::CANDIDATE_LIMIT );
		} finally {
			$profile?->finish( 'cirrus.completion', $started );
		}
		$profile?->count( 'lexical.received', count( $titles ) );
		$records = [];
		foreach ( $titles as $title ) {
			$record = $title instanceof Title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked, $profile ) : null;
			if ( $record ) {
				$records[] = $record;
			}
		}
		$classifier->prepare( $records );
		$items = [];
		foreach ( $records as $record ) {
			if ( $classifier->classify( $record ) !== 'arguments' ) {
				continue;
			}
			$items[$record['id']] = [ 'page_id' => $record['id'], 'title' => $record['title']->getText(),
				'url' => $record['title']->getLocalURL() ];
		}
		return array_values( $items );
	}

	/** At most 30 candidates, with shared per-request verification and original source ranks. */
	private static function verifyDebates( MediaWikiServices $services, IContextSource $context, $anonymous,
		array $config, array $results, array &$checked, ?SearchProfile $profile, SearchPageClassifier $classifier ): array {
		$records = [];
		foreach ( NativeSearchRanking::DEBATE_MODES as $mode ) {
			foreach ( $results[$mode] as $candidate ) {
				$id = $candidate['page_id'];
				if ( array_key_exists( $id, $records ) ) {
					continue;
				}
				$title = Title::newFromText( $candidate['title'], NS_MAIN );
				$record = $title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked, $profile ) : null;
				$records[$id] = $record && $record['id'] === $id &&
					$record['revision'] === $candidate['revision_id'] && $record['title']->getText() === $candidate['title']
					? $record : null;
			}
		}
		$classifier->prepare( array_filter( $records ) );
		$classified = [];
		foreach ( $records as $id => $record ) {
			$classified[$id] = $record && $classifier->classify( $record ) === 'debates'
				? [ 'page_id' => $id, 'title' => $record['title']->getText(), 'url' => $record['title']->getLocalURL() ]
				: null;
		}
		$verified = [];
		foreach ( NativeSearchRanking::DEBATE_MODES as $mode ) {
			$verified[$mode] = [];
			foreach ( $results[$mode] as $offset => $candidate ) {
				$id = $candidate['page_id'];
				if ( $classified[$id] !== null ) {
					$verified[$mode][] = $classified[$id] + [ 'score' => $candidate['score'], 'rank' => $offset + 1 ];
				}
			}
		}
		return $verified;
	}

	/** The existing argument snapshot contains titles, not revision-specific metadata. */
	private static function verifyArguments( MediaWikiServices $services, IContextSource $context, $anonymous,
		array $config, array $items, array &$checked, ?SearchProfile $profile, SearchPageClassifier $classifier ): array {
		$records = [];
		foreach ( $items as $offset => $candidate ) {
			$title = Title::newFromText( $candidate['title'], NS_MAIN );
			$record = $title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked, $profile ) : null;
			if ( $record && $record['id'] === $candidate['page_id'] &&
				$record['title']->getText() === $candidate['title'] ) {
				$records[$offset] = $record;
			}
		}
		$classifier->prepare( $records );
		$result = [];
		foreach ( $records as $offset => $record ) {
			if ( $classifier->classify( $record ) !== 'arguments' ) {
				continue;
			}
			$candidate = $items[$offset];
			$result[] = [ 'page_id' => $record['id'], 'title' => $record['title']->getText(),
				'url' => $record['title']->getLocalURL(), 'score' => $candidate['score'], 'rank' => $offset + 1 ];
		}
		return $result;
	}

	/**
	 * Bounded, current, literal direct pro/con relations only. No SMW query,
	 * recursion, redirect traversal or admission of new candidates.
	 */
	private static function parentEvidence( string $query, string $lang, array $debates, array $candidates,
		array $config, array $checked ): array {
		$byTitle = [];
		foreach ( $candidates as $item ) {
			$title = Title::newFromText( $item['title'], NS_MAIN );
			if ( $title ) {
				$byTitle[$title->getDBkey()] = $item['page_id'];
			}
		}
		$parents = [];
		foreach ( array_slice( $debates, 0, 3 ) as $debate ) {
			if ( !NativeSearchRanking::hasTitleEvidence( $query, $lang, $debate['title'] ) ) {
				continue;
			}
			$title = Title::newFromText( $debate['title'], NS_MAIN );
			$record = $title ? ( $checked[$title->getDBkey()] ?? null ) : null;
			if ( !$record || $record['id'] !== $debate['page_id'] ) {
				continue;
			}
			$text = $record['content']->getText();
			if ( strlen( $text ) > 262144 ) {
				continue;
			}
			foreach ( $config['types'] ?? [] as $type => $mapping ) {
				if ( $mapping['parentTemplate'] !== $config['debateTemplate'] ) {
					continue;
				}
				$targets = AutoParentLink::relationTargets( $text, $type, $config );
				if ( $targets === null || count( $targets ) > 1000 ) {
					continue;
				}
				foreach ( $targets as $target ) {
					$child = Title::newFromText( $target, NS_MAIN );
					if ( $child && $child->getNamespace() === NS_MAIN && !$child->isExternal() &&
						$child->getFragment() === '' && isset( $byTitle[$child->getDBkey()] ) ) {
						$parents[$byTitle[$child->getDBkey()]] = true;
					}
				}
			}
		}
		return $parents;
	}

	/**
	 * The optional audit observer is used only by the private CLI benchmark.
	 * It receives verified candidate evidence, never unchecked socket rows.
	 * Ordinary callers receive exactly the same public result as before.
	 */
	public static function find( IContextSource $context, string $query, int $limit = 5,
		?SemanticSearchClient $semanticClient = null, bool $semanticArguments = false, bool $semanticDebates = true,
		?callable $argumentAudit = null, bool $experimentalArguments = false, ?callable $debateAudit = null,
		?SearchProfile $profile = null, string $classificationMode = 'reference' ): array {
		if ( $experimentalArguments && $argumentAudit !== null ) {
			throw new \InvalidArgumentException( 'V1 audit and V2 ranking must be run separately.' );
		}
		$groups = [ 'debates' => [], 'arguments' => [] ];
		$semanticStatus = $semanticClient === null || !$semanticDebates ? 'disabled' : 'skipped';
		$argumentStatus = $semanticClient === null || !$semanticArguments ? 'disabled' : 'skipped';
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $lang );
		if ( !$config || $limit < 1 || $limit > 10 || !NativeSearchRanking::supports( $query ) ) {
			return [ 'status' => 'unsupported', 'semantic_status' => $semanticStatus,
				'argument_semantic_status' => $argumentStatus ] + $groups;
		}
		$classifier = new SearchPageClassifier( $classificationMode, $config, $profile );
		$anonymous = $services->getUserFactory()->newAnonymous();
		$checked = [];
		$complete = true;
		$lexical = [];
		$audit = null;
		$verifiedArguments = [];
		$verifiedDebates = [];
		$debateReceived = 0;
		$relaxedTerm = NativeSearchRanking::relaxedTerm( $query, $lang );
		foreach ( [ 'debates' => $lang === 'fr' ? 'Débats' : 'Debates', 'arguments' => 'Arguments' ] as $group => $category ) {
			$native = $relaxed = [];
			$groupComplete = true;
			try {
				$started = $profile?->start();
				try {
					$native = self::retrieve( $services, $context, $anonymous, $config, $query, $category, $group, $checked, $profile, $classifier );
				} finally {
					$profile?->finish( 'lexical.' . $group . '.native', $started );
				}
				if ( count( $native ) < min( $limit, self::MIN_NATIVE ) && $relaxedTerm !== null ) {
					$started = $profile?->start();
					try {
						$relaxed = self::retrieve( $services, $context, $anonymous, $config, $relaxedTerm, $category, $group, $checked, $profile, $classifier );
					} finally {
						$profile?->finish( 'lexical.' . $group . '.relaxed', $started );
					}
				}
			} catch ( \Throwable $e ) {
				$profile?->count( 'errors.lexical' );
				$groupComplete = $complete = false;
			}
			$profile?->count( 'lexical.' . $group . '.verified', count( $native ) + count( $relaxed ) );
			$started = $profile?->start();
			try {
				$groups[$group] = NativeSearchRanking::rank( $query, $lang, $native, $relaxed, $limit );
			} finally {
				$profile?->finish( 'rank.lexical', $started );
			}
			$lexical[$group] = [ 'native' => $native, 'relaxed' => $relaxed, 'complete' => $groupComplete ];
		}
		// Select the cheapest protocol: old daemon remains compatible for
		// argument-only search; never retry a combined request.
		$started = $profile?->start();
		try {
			$use = [];
			foreach ( [ 'debates' => $semanticDebates, 'arguments' => $semanticArguments ] as $group => $enabled ) {
				$use[$group] = $enabled && $semanticClient !== null && $lexical[$group]['complete'] &&
					NativeSearchRanking::shouldUseSemantic( $query, $lang, $lexical[$group]['native'], $lexical[$group]['relaxed'] );
			}
		} finally {
			$profile?->finish( 'semantic.eligibility', $started );
		}
		if ( $use['debates'] || $use['arguments'] ) {
			$debates = $arguments = [];
			$started = $profile?->start();
			try {
				if ( $use['debates'] && $use['arguments'] ) {
					$profile?->count( 'semantic.action.native-search' );
					$response = $semanticClient->searchNative( $lang, $query, 20 );
					$semanticStatus = $response['debate_status'];
					$argumentStatus = $response['status'];
					$debates = $response['results'];
					$arguments = $response['candidates'];
				} elseif ( $use['debates'] ) {
					$profile?->count( 'semantic.action.debate-search' );
					$response = $semanticClient->searchDebates( $lang, $query, 10 );
					$semanticStatus = $response['status'];
					$debates = $response['results'];
				} else {
					$profile?->count( 'semantic.action.search' );
					$response = $semanticClient->search( $lang, $query, 20 );
					$argumentStatus = $response['status'];
					$arguments = $response['candidates'];
				}
			} catch ( \Throwable ) {
				if ( $use['debates'] ) {
					$semanticStatus = 'unavailable';
				}
				if ( $use['arguments'] ) {
					$argumentStatus = 'unavailable';
				}
			} finally {
				$profile?->finish( 'semantic.socket', $started );
			}
			if ( $use['debates'] && $semanticStatus === 'ok' ) {
				try {
					$started = $profile?->start();
					try {
						$verified = self::verifyDebates( $services, $context, $anonymous, $config, $debates, $checked, $profile, $classifier );
					} finally {
						$profile?->finish( 'semantic.verify_debates', $started );
					}
					$profile?->count( 'semantic.debates.received', array_sum( array_map( 'count', $debates ) ) );
					$profile?->count( 'semantic.debates.verified', array_sum( array_map( 'count', $verified ) ) );
					$verifiedDebates = $verified;
					$debateReceived = array_sum( array_map( 'count', $debates ) );
					$started = $profile?->start();
					try {
						$groups['debates'] = NativeSearchRanking::rankDebates( $query, $lang,
							$lexical['debates']['native'], $lexical['debates']['relaxed'], $verified, $limit );
					} finally {
						$profile?->finish( 'rank.debates', $started );
					}
				} catch ( \Throwable ) {
					$semanticStatus = 'unavailable';
				}
			}
			if ( $use['arguments'] && $argumentStatus === 'ok' ) {
				try {
					$started = $profile?->start();
					try {
						$verified = self::verifyArguments( $services, $context, $anonymous, $config, $arguments, $checked, $profile, $classifier );
					} finally {
						$profile?->finish( 'semantic.verify_arguments', $started );
					}
					$profile?->count( 'semantic.arguments.received', count( $arguments ) );
					$profile?->count( 'semantic.arguments.verified', count( $verified ) );
					$verifiedArguments = $verified;
					if ( !$experimentalArguments ) {
						$native = $lexical['arguments']['native'];
						$relaxed = $lexical['arguments']['relaxed'];
						$parents = [];
						$parentStatus = 'ok';
						try {
							$parents = self::parentEvidence( $query, $lang, $groups['debates'],
								[ ...$native, ...$relaxed, ...$verified ], $config, $checked );
						} catch ( \Throwable ) {
							// Context is optional even if the literal graph is unavailable.
							$parentStatus = 'unavailable';
						}
						$groups['arguments'] = NativeSearchRanking::rankArguments( $query, $lang, $native, $relaxed,
							$verified, $parents, $limit );
						if ( $argumentAudit !== null ) {
							$audit = [ 'semantic' => $verified, 'semantic_received' => count( $arguments ),
								'parent_ids' => array_keys( $parents ), 'parent_status' => $parentStatus ];
						}
					}
				} catch ( \Throwable ) {
					$argumentStatus = 'unavailable';
				}
			}
		}
		if ( $experimentalArguments && $lexical['arguments']['complete'] ) {
			$completion = [];
			if ( NativeSearchRanking::supportsArgumentCompletion( $query ) ) {
				try {
					$started = $profile?->start();
					try {
						$completion = self::retrieveArgumentCompletion( $services, $context, $anonymous, $config, $query, $checked, $profile, $classifier );
					} finally {
						$profile?->finish( 'lexical.arguments.completion', $started );
					}
				} catch ( \Throwable ) {
					$profile?->count( 'errors.completion' );
					// Completion is optional, even when the lexical and semantic paths work.
				}
			}
			try {
				$started = $profile?->start();
				try {
					$groups['arguments'] = NativeSearchRanking::rankArgumentsV2( $query, $lang,
						$lexical['arguments']['native'], $lexical['arguments']['relaxed'],
						$verifiedArguments, $completion, $limit );
				} finally {
					$profile?->finish( 'rank.arguments_v2', $started );
				}
			} catch ( \Throwable ) {
				$profile?->count( 'errors.rank_arguments_v2' );
				// Retain the original lexical group if the experiment fails.
			}
		}
		if ( $argumentAudit !== null ) {
			$native = $lexical['arguments']['native'];
			$relaxed = $lexical['arguments']['relaxed'];
			$diagnostic = [
				'status' => $argumentStatus,
				'native' => $native,
				'relaxed' => $relaxed,
				'lexical_complete' => $lexical['arguments']['complete'],
				'lexical' => NativeSearchRanking::rank( $query, $lang, $native, $relaxed, $limit ),
			];
			if ( $audit !== null ) {
				$diagnostic += $audit + [
					'without_parent' => NativeSearchRanking::rankArguments( $query, $lang, $native, $relaxed,
						$audit['semantic'], [], $limit ),
				];
			}
			$argumentAudit( $diagnostic );
		}
		if ( $debateAudit !== null ) {
			$debateAudit( [
				'status' => $semanticStatus,
				'lexical_complete' => $lexical['debates']['complete'],
				'native' => $lexical['debates']['native'],
				'relaxed' => $lexical['debates']['relaxed'],
				'semantic' => $semanticStatus === 'ok' ? $verifiedDebates : [],
				'semantic_received' => $debateReceived,
			] );
		}
		$profile?->count( 'page.checked_unique', count( $checked ) );
		return [ 'status' => $complete ? 'ok' : 'partial', 'semantic_status' => $semanticStatus,
			'argument_semantic_status' => $argumentStatus ] + $groups;
	}
}
