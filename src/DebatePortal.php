<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\DebatePHP\MediaWikiContext;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use SMW\DataItems\Blob;
use SMW\DataItems\WikiPage;
use SMW\Services\ServicesFactory;

/** One content-language portal for the FR and EN semantic collections. */
final class DebatePortal {
	private const BATCH_SIZE = 200;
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
			'property' => $names['Debate.props.debate_topic'][$language],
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
				// Temporary compatibility during retirement: an incomplete
				// projection must never become a shorter public list.
				$parser->getOutput()->updateCacheExpiry( 0 );
				wfDebugLog( 'Wikidebates', 'Debate portal uses legacy reader for an incomplete native projection' );
				$public = self::publicRows( self::read( $filters ), $services );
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

	/**
	 * Native SMW query, not a nested #ask expansion. Read the actual subject
	 * identity instead of trusting a duplicate semantic page-name property.
	 * The topic filter is literal data, never interpolated into query syntax.
	 */
	private static function read( array $filters, bool $allTopics = false ): array {
		if ( !NativeSemanticApi::available() ) {
			throw new \RuntimeException( 'SMW unavailable' );
		}
		$condition = implode( '', array_map( [ self::class, 'categoryCondition' ], $filters['categories'] ) );
		$store = ServicesFactory::getInstance()->getStore();
		$rows = [];
		$offset = 0;
		$collator = new \Collator( MessageCatalog::language(
			MediaWikiServices::getInstance()->getContentLanguage()->getCode()
		) );
		do {
			$result = NativeSemanticApi::query( $store, [
				$condition, '?' . $filters['property'] . '=portal-topic',
				'mainlabel=-', 'link=none', 'order=asc',
				'limit=' . self::BATCH_SIZE, 'offset=' . $offset,
			] );
			if ( $result->getErrors() || $result->getQuery()->getOffset() !== $offset ||
				$result->getQuery()->getLimit() <= 0 ) {
				throw new \RuntimeException( 'Invalid SMW result' );
			}
			$count = $result->getCount();
			while ( ( $fields = $result->getNext() ) !== false ) {
				if ( count( $fields ) !== 1 ) {
					throw new \RuntimeException( 'Unexpected SMW portal printouts' );
				}
				$field = $fields[0];
				$subject = $field->getResultSubject();
				if ( $subject->getNamespace() !== NS_MAIN || $subject->getInterwiki() !== '' ||
					$subject->getSubobjectName() !== '' ) {
					continue;
				}
				$key = $subject->getDBkey();
				$topics = [];
				while ( ( $item = $field->getNextDataItem() ) !== false ) {
					if ( $item instanceof Blob ) {
						$topics[] = $item->getString();
					} elseif ( $item instanceof WikiPage && $item->getTitle() ) {
						$topics[] = $item->getTitle()->getPrefixedText();
					} else {
						throw new \RuntimeException( 'Unsupported debate topic datatype' );
					}
				}
				if ( $allTopics ) {
					$rows[$key] = array_merge( $rows[$key] ?? [], $topics );
					continue;
				}
				$topic = self::selectTopic( $topics, $filters['topic'], $collator );
				if ( $topic !== null ) {
					$rows[$key] = $topic;
				}
			}
			$offset += $count;
			$more = $result->hasFurtherResults();
			// A site-level SMW cap may reduce the final batch; do not present
			// a potentially truncated count as complete.
			if ( $count === $result->getQuery()->getLimit() && $count < self::BATCH_SIZE ) {
				throw new \RuntimeException( 'Portal query reached the configured SMW limit' );
			}
			if ( $more && ( !$count || $offset >= self::MAX_SCAN ) ) {
				throw new \RuntimeException( 'Incomplete portal query' );
			}
		} while ( $more );
		return $rows;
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
	 * empty result. The ordinary complete path performs no SMW query.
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

	/**
	 * Read-only deployment audit. Compare complete topic sets, not just the
	 * first displayed value, so every literal topic filter remains equivalent.
	 * The legacy reader is retained only for parity audits and transitional fallback.
	 * Return only public page names and classifications, never topic text.
	 */
	public static function auditNative( array $params = [], int $exampleLimit = 20 ): array {
		if ( $exampleLimit < 0 || $exampleLimit > 100 ) {
			throw new \InvalidArgumentException( 'Invalid example limit' );
		}
		$services = MediaWikiServices::getInstance();
		$filters = self::filters( $params, $services->getContentLanguage()->getCode() );
		$start = hrtime( true );
		$legacy = self::read( $filters, true );
		$public = PortalPages::read( $services, array_keys( $legacy ) );
		$legacy = array_intersect_key( $legacy, $public );
		$legacyMs = ( hrtime( true ) - $start ) / 1e6;
		$start = hrtime( true );
		$native = self::nativeTopics( $filters, $services );
		$nativeMs = ( hrtime( true ) - $start ) / 1e6;
		$members = $native['topics'] + $native['unknown'];
		$counts = [
			'legacy_only' => 0, 'native_only' => 0, 'unindexed' => 0,
			'ambiguous' => 0, 'unsupported' => 0, 'invalid' => 0,
			'topic_mismatch' => 0, 'multiple_legacy_topics' => 0,
		];
		$examples = [];
		$issue = static function ( string $type, string $key ) use ( &$counts, &$examples, $exampleLimit ): void {
			$counts[$type]++;
			if ( count( $examples[$type] ?? [] ) < $exampleLimit ) {
				$examples[$type][] = $key;
			}
		};
		foreach ( array_keys( array_diff_key( $legacy, $members ) ) as $key ) {
			$issue( 'legacy_only', (string)$key );
		}
		foreach ( array_keys( array_diff_key( $members, $legacy ) ) as $key ) {
			$issue( 'native_only', (string)$key );
		}
		foreach ( $native['unknown'] as $key => $reason ) {
			$issue( $reason, (string)$key );
		}
		foreach ( $legacy as $key => $values ) {
			$values = self::normalizeTopics( $values );
			if ( count( $values ) > 1 ) {
				$issue( 'multiple_legacy_topics', (string)$key );
			}
			if ( isset( $native['topics'][$key] ) && $values !== $native['topics'][$key] ) {
				$issue( 'topic_mismatch', (string)$key );
			}
		}
		return [
			'categories' => $filters['categories'],
			'legacy_public' => count( $legacy ),
			'native_public' => count( $members ),
			'complete_projections' => count( $native['topics'] ),
			'issues' => $counts,
			'examples' => $examples,
			'parity' => array_sum( $counts ) === 0,
			'legacy_ms' => round( $legacyMs, 3 ),
			'native_ms' => round( $nativeMs, 3 ),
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

	/** One primary visibility lookup per batch; do not expose hidden or stale page identities. */
	private static function publicRows( array $rows, MediaWikiServices $services ): array {
		$public = PortalPages::read( $services, array_keys( $rows ) );
		foreach ( $public as $key => &$row ) {
			$row['topic'] = $rows[$key];
		}
		unset( $row );
		return array_values( $public );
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
