<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\DebatePHP\MediaWikiContext;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

/** One content-language portal backed by native MediaWiki categories and page properties. */
final class DebatePortal {
	private const MAX_SCAN = 10000;
	private const PROGRESS = [
		'constructed' => 'Debate.categories.constructed',
		'under-construction' => 'Debate.banners.progress_under_construction_category',
		'draft' => 'Debate.banners.progress_draft_category',
		'without-progress' => 'Debate.categories.progress_missing',
	];

	public static function register( Parser $parser ): void {
		$parser->setFunctionHook( 'debateportal', [ self::class, 'render' ], Parser::SFH_OBJECT_ARGS );
	}

	/** Technical names follow the content language, never the visitor's language. */
	public static function filters( array $params, string $language ): array {
		$language = MessageCatalog::language( $language );
		$names = MessageCatalog::json( 'resources/wiki-names.json' )['rendering'];
		$progress = [];
		foreach ( self::PROGRESS as $key => $name ) {
			$progress[$key] = $names[$name];
		}
		$sections = MessageCatalog::json( 'resources/debate-portal-sections.json' );
		$categories = [ $names['Debate.categories.debates'][$language] ];
		foreach ( [
			[ $params['progress'] ?? $params['avancement'] ?? '', $progress ],
			[ $params['section'] ?? $params['rubrique'] ?? '', $sections ],
		] as [ $value, $choices ] ) {
			$category = self::resolveCategory( trim( $value ), $choices, $language );
			if ( $category !== '' ) {
				$categories[] = $category;
			}
		}
		return [
			'categories' => array_values( array_unique( $categories ) ),
			'topic' => trim( $params['topic'] ?? $params['sujet'] ?? '' ),
		];
	}

	private static function resolveCategory( string $value, array $choices, string $language ): string {
		if ( in_array( mb_strtolower( $value ), [ '', 'all', 'tout', 'toutes' ], true ) ) {
			return '';
		}
		foreach ( $choices as $key => $labels ) {
			if ( in_array( mb_strtolower( $value ), array_map( 'mb_strtolower', [ $key, ...array_values( $labels ) ] ), true ) ) {
				return $labels[$language];
			}
		}
		// Additional local category names remain usable without a code release.
		return $value;
	}

	private static function categoryCondition( string $name ): string {
		$title = Title::newFromText( $name, NS_CATEGORY );
		if ( !$title || $title->getNamespace() !== NS_CATEGORY || $title->isExternal() ||
			$title->hasFragment() || !preg_match( "/^[\\p{L}\\p{M}\\p{N}][\\p{L}\\p{M}\\p{N} _'’.,()&\\-–]*$/u", $title->getText() ) ) {
			throw new \InvalidArgumentException( 'Invalid portal category' );
		}
		return '[[Category:' . $title->getText() . ']]';
	}

	public static function render( Parser $parser, PPFrame $frame, array $args ): array {
		// Native topic projections do not yet bind their original source
		// revision. Do not silently classify this dynamic list as neutral
		// for durable file publication; ordinary rendering is unchanged.
		\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::recordDynamic( $parser->getOutput(), null );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage();
		try {
			$params = [];
			foreach ( $args as $arg ) {
				$expanded = $frame->expand( $arg );
				$pair = explode( '=', $expanded, 2 );
				if ( count( $pair ) === 2 ) {
					$params[trim( $pair[0] )] = trim( $pair[1] );
				}
			}
			$filters = self::filters( $params, $lang->getCode() );
			$public = self::nativePublicRows( $filters, $services );
			if ( $public === null ) {
				// Never present an incomplete projection as a valid shorter list.
				throw new \RuntimeException( 'Incomplete native debate portal' );
			}
			$html = self::renderRows( $parser, $public, $lang );
		} catch ( \InvalidArgumentException $e ) {
			$parser->getOutput()->updateCacheExpiry( 0 );
			$html = Html::element( 'div', [ 'class' => 'error' ],
				wfMessage( 'wikidebates-debate-portal-invalid-filter' )->inLanguage( $lang )->text() );
		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			$parser->getOutput()->updateCacheExpiry( 0 );
			wfDebugLog( 'Wikidebates', 'Debate portal failed: ' . get_class( $e ) );
			$html = Html::element( 'div', [ 'class' => 'error' ],
				wfMessage( 'wikidebates-debate-portal-unavailable' )->inLanguage( $lang )->text() );
		}
		return [ $html, 'noparse' => true, 'isHTML' => true ];
	}

	/** Read complete public membership and native topic projections in one bounded SQL query. */
	private static function nativeTopics( array $filters, MediaWikiServices $services ): array {
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$query = $db->newSelectQueryBuilder()
			->select( [ 'p.page_id', 'p.page_namespace', 'p.page_title', 'p.page_latest',
				'p.page_touched', 'p.page_is_redirect', 'topic.pp_value' ] )
			->from( 'page', 'p' )
			->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->leftJoin( 'page_props', 'topic', 'topic.pp_page = p.page_id AND topic.pp_propname = ' .
				$db->addQuotes( MediaWikiContext::DEBATE_TOPIC_PROPERTY ) )
			->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0 ] )
			->andWhere( '(r.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
			->limit( self::MAX_SCAN + 1 )->caller( __METHOD__ );
		foreach ( $filters['categories'] as $index => $category ) {
			self::categoryCondition( $category );
			$alias = 'cl' . $index;
			$query->join( 'categorylinks', $alias, $alias . '.cl_from = p.page_id' )
				->andWhere( [ $alias . '.cl_to' => PortalPages::categoryKey( $category ) ] );
		}
		$result = $query->fetchResultSet();
		if ( $result->numRows() > self::MAX_SCAN ) {
			throw new \RuntimeException( 'Incomplete native portal query' );
		}
		$topics = $unknown = $pages = [];
		foreach ( $result as $row ) {
			$title = Title::newFromRow( $row );
			if ( !$title || !$permissions->userCan( 'read', $anonymous, $title ) ) {
				continue;
			}
			$key = $title->getDBkey();
			$value = $row->pp_value;
			$data = is_string( $value ) ? json_decode( $value, true, 16 ) : null;
			if ( is_array( $data ) && array_keys( $data ) === [ 'topic' ] &&
				is_string( $data['topic'] ) ) {
				$topics[$key] = self::normalizeTopics( [ $data['topic'] ] );
				$pages[$key] = [ 'title' => $title, 'id' => (int)$row->page_id ];
			} else {
				$unknown[$key] = $value === null ? 'unindexed' :
					( $data === [ 'ambiguous' => true ] ? 'ambiguous' :
						( $data === [ 'unsupported' => true ] ? 'unsupported' : 'invalid' ) );
			}
		}
		return [ 'topics' => $topics, 'unknown' => $unknown, 'pages' => $pages ];
	}

	/**
	 * Use the same literal topic selection and actual page identities as the
	 * previous reader. null means a detected incomplete projection, not an
	 * empty result. An incomplete collection is reported as unavailable.
	 */
	private static function nativePublicRows( array $filters, MediaWikiServices $services ): ?array {
		$native = self::nativeTopics( $filters, $services );
		if ( $native['unknown'] ) {
			return null;
		}
		$collator = new \Collator( MessageCatalog::language( $services->getContentLanguage()->getCode() ) );
		$rows = [];
		foreach ( $native['topics'] as $key => $topics ) {
			$topic = self::selectTopic( $topics, $filters['topic'], $collator );
			if ( $topic !== null ) {
				$rows[] = $native['pages'][$key] + [ 'topic' => $topic ];
			}
		}
		return $rows;
	}

	/**
	 * Distinct literal topics from public debates. No SMW dependency or
	 * shared cache. An incomplete projection is an explicit error, not
	 * a silently truncated catalogue.
	 *
	 * Optional filters are only for internal callers and parity fixtures.
	 * Page Forms always uses the unfiltered content-language collection.
	 */
	public static function nativeTopicValues( array $params = [] ): array {
		$services = MediaWikiServices::getInstance();
		$filters = self::filters( $params, $services->getContentLanguage()->getCode() );
		$native = self::nativeTopics( $filters, $services );
		if ( $native['unknown'] ) {
			throw new \RuntimeException( 'Incomplete native debate topic catalogue' );
		}
		$values = [];
		foreach ( $native['topics'] as $topics ) {
			foreach ( $topics as $topic ) {
				$values[] = $topic;
			}
		}
		return self::normalizeTopics( $values );
	}

	/** Literal prefix, ignoring accents and case while preserving returned topic spelling. */
	public static function nativeTopicSuggestions( string $prefix, array $params = [] ): array {
		$prefix = trim( $prefix );
		if ( $prefix === '' || !mb_check_encoding( $prefix, 'UTF-8' ) || mb_strlen( $prefix ) > 255 ) {
			return [];
		}
		// The legacy French Keyword index transliterated its search key.
		// Use a local ICU transform, not SMW and not the display value.
		$transliterator = \Transliterator::create( 'Any-Latin; Latin-ASCII' );
		$searchKey = static function ( string $value ) use ( $transliterator ): string {
			$value = mb_strtolower( \Normalizer::normalize( $value, \Normalizer::FORM_C ) ?: $value, 'UTF-8' );
			$ascii = $transliterator ? $transliterator->transliterate( $value ) : false;
			return mb_convert_kana( $ascii === false ? $value : $ascii, 'a', 'UTF-8' );
		};
		$prefix = $searchKey( $prefix );
		if ( $prefix === '' ) {
			return [];
		}
		return array_values( array_filter( self::nativeTopicValues( $params ),
			static fn ( string $value ): bool => str_starts_with( $searchKey( $value ), $prefix ) ) );
	}

	private static function normalizeTopics( array $topics ): array {
		$values = array_values( array_unique( array_filter( array_map( 'trim', $topics ),
			static fn ( string $value ): bool => $value !== '' ) ) );
		sort( $values, SORT_STRING );
		return $values;
	}

	/** Read-only native coverage audit. This does not claim semantic parity or revision freshness. */
	public static function auditCoverage( array $params = [], int $exampleLimit = 20 ): array {
		if ( $exampleLimit < 0 || $exampleLimit > 100 ) {
			throw new \InvalidArgumentException( 'Invalid example limit' );
		}
		$services = MediaWikiServices::getInstance();
		$filters = self::filters( $params, $services->getContentLanguage()->getCode() );
		$start = hrtime( true );
		$native = self::nativeTopics( $filters, $services );
		$counts = [ 'unindexed' => 0, 'ambiguous' => 0, 'unsupported' => 0, 'invalid' => 0 ];
		$examples = [];
		foreach ( $native['unknown'] as $key => $reason ) {
			$counts[$reason]++;
			if ( count( $examples[$reason] ?? [] ) < $exampleLimit ) {
				$examples[$reason][] = $key;
			}
		}
		return [
			'categories' => $filters['categories'],
			'native_public' => count( $native['topics'] ) + count( $native['unknown'] ),
			'complete_projections' => count( $native['topics'] ),
			'issues' => $counts,
			'examples' => $examples,
			'complete' => !$native['unknown'],
			'native_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ),
		];
	}

	/** No silent loss of uncategorized topics; exact literal selection when requested. */
	public static function selectTopic( array $topics, string $filter, \Collator $collator ): ?string {
		$topics = array_values( array_unique( array_filter( array_map( 'trim', $topics ),
			static fn ( string $value ): bool => $value !== '' ) ) );
		if ( $filter !== '' ) {
			return in_array( $filter, $topics, true ) ? $filter : null;
		}
		if ( !$topics ) {
			return '';
		}
		usort( $topics, static fn ( string $a, string $b ): int =>
			$collator->compare( $a, $b ) ?: strcmp( $a, $b ) );
		return $topics[0];
	}

	/** Heading for a topic: accent/case-insensitive Latin initials, with Unicode letters retained. */
	public static function initial( string $topic ): string {
		if ( $topic === '' ) {
			return '';
		}
		if ( !preg_match( '/^\X/u', $topic, $match ) ) {
			return '#';
		}
		$first = $match[0];
		if ( preg_match( '/^\p{N}/u', $first ) ) {
			return '0–9';
		}
		// Decompose accents and expand the ligatures commonly used on FR/EN.
		$letter = \Normalizer::normalize( $first, \Normalizer::FORM_D );
		$letter = mb_strtoupper( preg_replace( '/\p{M}/u', '', $letter ), 'UTF-8' );
		$letter = strtr( $letter, [ 'Œ' => 'O', 'Æ' => 'A', 'Ø' => 'O', 'Ł' => 'L' ] );
		return preg_match( '/^\p{L}/u', $letter ) ? mb_substr( $letter, 0, 1, 'UTF-8' ) : '#';
	}

	/** Order headings independently of individual topics, so each appears once. */
	public static function groupRows( array $rows, \Collator $collator ): array {
		$groups = [];
		foreach ( $rows as $row ) {
			$groups[self::initial( $row['topic'] )][] = $row;
		}
		$rank = static fn ( string $heading ): int => match ( $heading ) {
			'0–9' => 0,
			'#' => 2,
			'' => 3,
			default => 1,
		};
		uksort( $groups, static fn ( string $a, string $b ): int =>
			( $rank( $a ) <=> $rank( $b ) ) ?: $collator->compare( $a, $b ) ?: strcmp( $a, $b ) );
		return $groups;
	}

	private static function renderRows( Parser $parser, array $rows, \Language $lang ): string {
		if ( !$rows ) {
			return Html::element( 'p', [ 'class' => 'aucun-contenu' ],
				wfMessage( 'wikidebates-debate-portal-none' )->inLanguage( $lang )->text() );
		}
		$collator = new \Collator( MessageCatalog::language( $lang->getCode() ) );
		usort( $rows, static function ( array $a, array $b ) use ( $collator ): int {
			// A missing topic sorts last, then by the actual page title.
			return ( ( $a['topic'] === '' ) <=> ( $b['topic'] === '' ) ) ?:
				$collator->compare( $a['topic'], $b['topic'] ) ?:
				$collator->compare( $a['title']->getText(), $b['title']->getText() ) ?:
				strcmp( $a['title']->getDBkey(), $b['title']->getDBkey() );
		} );
		$count = Html::element( 'p', [ 'class' => 'wk-debate-portal-count' ],
			wfMessage( 'wikidebates-debate-portal-count', count( $rows ) )->inLanguage( $lang )->text() );
		$topicLabel = wfMessage( 'wikidebates-debate-portal-topic-label' )->inLanguage( $lang )->plain();
		$separator = htmlspecialchars(
			wfMessage( 'wikidebates-debate-portal-topic-separator' )->inLanguage( $lang )->plain(),
			ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'
		) . ' ';
		$sections = [];
		foreach ( self::groupRows( $rows, $collator ) as $initial => $group ) {
			$items = [];
			foreach ( $group as $row ) {
				$title = $row['title'];
				$link = PortalPages::knownLink( $parser, $title, $row['id'] );
				// Preserve the existing result template and the argument-map hover hook.
				$topic = $row['topic'] === '' ? '' :
					Html::element( 'span', [ 'class' => 'wk-debate-portal-topic', 'title' => $topicLabel ], $row['topic'] ) . $separator;
				$items[] = Html::rawElement( 'li', [], $topic .
					Html::rawElement( 'span', [ 'class' => 'hover-map' ], $link ) );
			}
			$heading = $initial === '' ?
				wfMessage( 'wikidebates-debate-portal-without-topic' )->inLanguage( $lang )->text() : $initial;
			$sections[] = Html::rawElement( 'div', [ 'class' => 'wk-debate-portal-group' ],
				Html::element( 'h3', [], $heading ) . Html::rawElement( 'ul', [], implode( '', $items ) ) );
		}
		return Html::rawElement( 'div', [ 'class' => 'wk-debate-portal' ], $count . implode( '', $sections ) );
	}
}
