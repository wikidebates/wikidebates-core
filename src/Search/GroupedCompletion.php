<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/** Opt-in supplementary autocomplete. The normal search engine is never replaced. */
final class GroupedCompletion {
	private const DEBATE_CAP = 5000;
	private const ALIAS_CAP = 10000;
	private const CACHE_TTL = 300;

	private static function catalog( MediaWikiServices $services, string $language ): array {
		$cache = $services->getMainWANObjectCache();
		return $cache->getWithSetCallback(
			$cache->makeKey( 'wikidebates-native-debate-catalog', '1', $language ), self::CACHE_TTL,
			static function () use ( $services, $language ): array {
				$db = $services->getConnectionProvider()->getReplicaDatabase();
				$category = $language === 'fr' ? 'Débats' : 'Debates';
				$rows = $db->newSelectQueryBuilder()
					->select( [ 'page_id', 'page_title' ] )->from( 'categorylinks' )
					->join( 'page', null, 'page_id = cl_from' )
					->where( [ 'cl_to' => $category, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0 ] )
					->orderBy( 'page_id' )->limit( self::DEBATE_CAP + 1 )->caller( __METHOD__ )->fetchResultSet();
				$byKey = [];
				foreach ( $rows as $row ) {
					$byKey[$row->page_title] = [ 'page_id' => (int)$row->page_id,
						'title' => Title::makeTitle( NS_MAIN, $row->page_title )->getText() ];
				}
				if ( count( $byKey ) > self::DEBATE_CAP ) {
					throw new \RuntimeException( 'Debate catalogue exceeds bound' );
				}
				$catalog = array_values( $byKey );
				if ( !$byKey ) {
					return $catalog;
				}
				$aliases = $db->newSelectQueryBuilder()
					->select( [ 'page_id', 'page_title', 'rd_title', 'rd_interwiki', 'rd_fragment' ] )
					->from( 'redirect' )->join( 'page', null, 'page_id = rd_from' )
					->where( [ 'rd_namespace' => NS_MAIN, 'rd_title' => array_keys( $byKey ),
						'page_namespace' => NS_MAIN, 'page_is_redirect' => 1 ] )
					->orderBy( 'page_id' )->limit( self::ALIAS_CAP + 1 )->caller( __METHOD__ )->fetchResultSet();
				$count = 0;
				foreach ( $aliases as $row ) {
					if ( ++$count > self::ALIAS_CAP ) {
						throw new \RuntimeException( 'Debate alias catalogue exceeds bound' );
					}
					if ( (string)$row->rd_interwiki !== '' || (string)$row->rd_fragment !== '' ) {
						continue;
					}
					$catalog[] = $byKey[$row->rd_title] + [ 'alias_id' => (int)$row->page_id,
						'alias' => Title::makeTitle( NS_MAIN, $row->page_title )->getText() ];
				}
				return $catalog;
			}
		);
	}

	private static function add( array &$groups, string $group, array $record, int $limit ): void {
		if ( count( $groups[$group] ) < $limit ) {
			$groups[$group][$record['id']] = [ 'page_id' => $record['id'],
				'title' => $record['title']->getText(), 'url' => $record['title']->getLocalURL() ];
		}
	}

	/**
	 * Shared strict catalogue retrieval. Category membership only supplies a
	 * candidate; the canonical page and any alias must still be public/current.
	 * Reuse the caller's per-request reads and classification cache when supplied.
	 */
	public static function appendDebates( MediaWikiServices $services, IContextSource $context, $anonymous,
		array $config, string $language, string $query, int $limit, array &$checked, array &$groups,
		?SearchProfile $profile = null, ?SearchPageClassifier $classifier = null ): void {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $limit < 1 || $limit > 10 ||
			!DebateCompletion::supports( $query ) ) {
			return;
		}
		foreach ( DebateCompletion::rank( $query, self::catalog( $services, $language ) ) as $candidate ) {
			if ( count( $groups['debates'] ) >= $limit ) {
				break;
			}
			$title = Title::newFromText( $candidate['title'], NS_MAIN );
			$record = $title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked, $profile ) : null;
			if ( !$record || $record['id'] !== $candidate['page_id'] ||
				isset( $groups['debates'][$record['id']] ) ) {
				continue;
			}
			$type = $classifier !== null ? $classifier->classify( $record ) : PublicSearchPage::classify( $record, $config );
			if ( $type !== 'debates' ) {
				continue;
			}
			if ( isset( $candidate['alias'] ) ) {
				$alias = Title::newFromText( $candidate['alias'], NS_MAIN );
				$source = $alias ? PublicSearchPage::read( $services, $context, $anonymous, $alias, $checked, $profile ) : null;
				$target = $source ? $source['content']->getRedirectTarget() : null;
				if ( !$source || $source['id'] !== $candidate['alias_id'] || !$target ||
					$target->isExternal() || $target->getFragment() !== '' || !$target->equals( $title ) ) {
					continue;
				}
			}
			self::add( $groups, 'debates', $record, $limit );
		}
	}

	/**
	 * Keep the original order and candidate budget. When at least three
	 * selected arguments have literal title or verified alias evidence, do
	 * not pad the list with fuzzy matches. Otherwise retain typo tolerance.
	 */
	private static function preferLiteralArguments( string $query, array $arguments, array $aliases ): array {
		if ( count( $arguments ) < 3 ||
			preg_match( '/^[\p{L}\p{M}\p{Zs}\p{Pd}\'’]+$/uD', $query ) !== 1 ) {
			return $arguments;
		}
		$tokens = DebateCompletion::tokens( $query );
		$n = count( $tokens );
		if ( $n < 1 || $n > 3 || mb_strlen( $tokens[$n - 1], 'UTF-8' ) < ( $n === 1 ? 4 : 2 ) ) {
			return $arguments;
		}
		$matches = DebateCompletion::rank( $query, array_merge( array_values( $arguments ), $aliases ) );
		$literal = array_intersect_key( $arguments, array_column( $matches, null, 'page_id' ) );
		return count( $literal ) >= 3 ? $literal : $arguments;
	}

	/** The explicit API and CLI use this service; it never hooks native traffic. */
	public static function find( IContextSource $context, string $query, int $limit = 5 ): array {
		$groups = [ 'debates' => [], 'arguments' => [] ];
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $language );
		if ( !$config || $limit < 1 || $limit > 10 || !DebateCompletion::supports( $query ) ) {
			return [ 'status' => 'unsupported' ] + $groups;
		}
		$anonymous = $services->getUserFactory()->newAnonymous();
		$checked = [];
		$complete = true;
		$argumentAliases = [];
		try {
			self::appendDebates( $services, $context, $anonymous, $config, $language, $query, $limit, $checked, $groups );
		} catch ( \Throwable $e ) {
			$complete = false;
		}
		try {
			$engine = $services->getSearchEngineFactory()->create();
			$engine->setNamespaces( [ NS_MAIN ] );
			$nativeLimit = min( 30, 2 * $limit + 5 );
			$engine->setLimitOffset( $nativeLimit );
			$titles = $engine->extractTitles( $engine->completionSearchWithVariants( $query ) );
			foreach ( array_slice( $titles, 0, $nativeLimit ) as $title ) {
				if ( count( $groups['debates'] ) >= $limit && count( $groups['arguments'] ) >= $limit ) {
					break;
				}
				$record = $title instanceof Title ? PublicSearchPage::read( $services, $context, $anonymous, $title, $checked ) : null;
				$target = $record ? $record['content']->getRedirectTarget() : null;
				if ( $target ) {
					$record = PublicSearchPage::read( $services, $context, $anonymous, $target, $checked );
				}
				$group = $record ? PublicSearchPage::classify( $record, $config ) : null;
				if ( $group !== null ) {
					self::add( $groups, $group, $record, $limit );
					// The source and its current target have both passed the
					// same public-revision checks as the original selection.
					if ( $group === 'arguments' && $target && isset( $groups['arguments'][$record['id']] ) ) {
						$argumentAliases[] = [ 'page_id' => $record['id'], 'title' => $title->getText() ];
					}
				}
			}
			if ( $complete ) {
				$groups['arguments'] = self::preferLiteralArguments( $query, $groups['arguments'], $argumentAliases );
			}
		} catch ( \Throwable $e ) {
			$complete = false;
		}
		return [ 'status' => $complete ? 'ok' : 'partial',
			'debates' => array_values( $groups['debates'] ), 'arguments' => array_values( $groups['arguments'] ) ];
	}
}
