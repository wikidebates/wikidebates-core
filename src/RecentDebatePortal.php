<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\DebatePHP\TextEscaper;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use SMW\DataItems\Property;
use SMW\SQLStore\SQLStore;
use SMW\Services\ServicesFactory;

/** Recent debate collections, direct homepage previews and on-demand public expansions. */
final class RecentDebatePortal {
	private const SAMPLE = [ 'modified' => 150, 'active' => 250, 'created' => 25 ];
	private const PREVIEW = [ 'modified' => 5, 'active' => 5, 'created' => 10 ];
	private const REVISION_BATCH = 500;
	private const EXTRA = [ 'modified' => 6, 'active' => 0, 'created' => 15 ];

	public static function register( Parser $parser ): void {
		$parser->setFunctionHook( 'recentdebates', [ self::class, 'render' ], Parser::SFH_OBJECT_ARGS );
	}

	public static function names( string $language ): array {
		$lang = MessageCatalog::language( $language );
		$names = MessageCatalog::json( 'resources/wiki-names.json' )['rendering'];
		$result = [];
		foreach ( [
			'debates' => 'Debate.categories.debates',
			'arguments' => 'Argument.categories.arguments',
			'parent' => 'Debate.props.parent_debate',
			'category' => 'RecentDebatePortal.categories.portals',
			'modified-page' => 'RecentDebatePortal.pages.modified',
			'active-page' => 'RecentDebatePortal.pages.active',
			'created-page' => 'RecentDebatePortal.pages.created',
		] as $key => $name ) {
			$result[$key] = $names[$name][$lang];
		}
		return $result;
	}

	/** Each source page contributes at most once to each distinct parent debate. */
	public static function rankParents( array $rows, bool $active, \Collator $collator ): array {
		$counts = [];
		foreach ( $rows as $parents ) {
			foreach ( array_unique( $parents ) as $parent ) {
				$counts[$parent] = ( $counts[$parent] ?? 0 ) + 1;
			}
		}
		if ( $active ) {
			// The old array sorted equal counts by descending debate title.
			uksort( $counts, static fn ( string $a, string $b ): int =>
				( $counts[$b] <=> $counts[$a] ) ?:
				$collator->compare( str_replace( '_', ' ', $b ), str_replace( '_', ' ', $a ) ) ?:
				strcmp( $b, $a ) );
		}
		return array_map( 'strval', array_keys( $counts ) );
	}

	/** Non-overlapping windows; never emit placeholder or empty list items. */
	public static function windows( string $mode, array $rows ): array {
		$size = self::PREVIEW[$mode];
		return [
			array_slice( $rows, 0, $size ),
			array_slice( $rows, $size, self::EXTRA[$mode] ),
		];
	}

	/** A small, ordered list of page IDs; no title or wikitext input is accepted. */
	public static function expansionIds( string $mode, string $value ): array {
		$maximum = self::EXTRA[$mode] ?? 0;
		if ( !$maximum || strlen( $value ) > 11 * $maximum ||
			!preg_match( '/^[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*$/D', $value ) ) {
			throw new \InvalidArgumentException( 'Invalid expansion page IDs' );
		}
		$ids = array_map( 'intval', explode( ',', $value ) );
		if ( count( $ids ) > $maximum || count( array_unique( $ids ) ) !== count( $ids ) ||
			max( $ids ) > 4294967295 ) {
			throw new \InvalidArgumentException( 'Invalid expansion page IDs' );
		}
		return $ids;
	}

	/** Preserve the visible preview's result order even after later edits or moves. */
	public static function orderSnapshot( array $rows, array $ids ): array {
		$byId = array_column( $rows, null, 'id' );
		$ordered = [];
		foreach ( $ids as $id ) {
			if ( isset( $byId[$id] ) ) {
				$ordered[] = $byId[$id];
			}
		}
		return $ordered;
	}

	public static function render( Parser $parser, PPFrame $frame, array $args ): array {
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage();
		try {
			$mode = strtolower( trim( isset( $args[0] ) ? $frame->expand( $args[0] ) : '' ) );
			$params = [];
			foreach ( array_slice( $args, 1 ) as $arg ) {
				$pair = explode( '=', $frame->expand( $arg ), 2 );
				if ( count( $pair ) === 2 ) {
					$params[trim( $pair[0] )] = trim( $pair[1] );
				}
			}
			$view = $params['view'] ?? 'full';
			// Keep the documented publish=no category opt-out; no mode writes SMW data.
			$category = $params['publish'] ?? 'yes';
			if ( !isset( self::SAMPLE[$mode] ) || !in_array( $view, [ 'full', 'preview', 'extra' ], true ) ||
				!in_array( $category, [ 'yes', 'no' ], true ) ||
				( isset( $params['limit'] ) && !preg_match( '/^[1-9][0-9]{0,2}$/D', $params['limit'] ) ) ||
				( isset( $params['ids'] ) && ( $view !== 'extra' || isset( $params['limit'] ) ) ) ) {
				throw new \InvalidArgumentException( 'Invalid recent debate portal parameters' );
			}
			$ids = isset( $params['ids'] ) ? self::expansionIds( $mode, $params['ids'] ) : null;
			if ( !$parser->incrementExpensiveFunctionCount() ||
				( $ids === null && $mode !== 'created' && !NativeSemanticApi::available() ) ) {
				throw new \RuntimeException( 'Recent debate portal unavailable' );
			}
			$names = self::names( $lang->getCode() );
			if ( $ids !== null ) {
				// The click receives only the public page IDs selected by the preview.
				// Do not recompute the expensive activity ranking or trust cached HTML.
				$rows = $mode === 'created' ? self::created( $services, $names, $ids ) :
					array_values( self::publicPages( $services, $ids, [ $names['debates'] ], true ) );
				$rows = self::orderSnapshot( $rows, $ids );
			} else {
				$rows = $mode === 'created' ? self::created( $services, $names ) :
					self::changed( $services, $names, $mode, $lang );
				$limit = isset( $params['limit'] ) ? min( 250, (int)$params['limit'] ) :
					( $mode === 'active' ? self::PREVIEW[$mode] : count( $rows ) );
				$rows = array_slice( $rows, 0, $limit );
			}
			if ( $view === 'full' ) {
				if ( $category === 'yes' ) {
					$parser->getOutput()->addCategory( self::categoryKey( $names['category'] ) );
				}
				$text = Html::rawElement( 'p', [], Html::element( 'i', [],
					self::message( 'wikidebates-recent-debates-automatic', $lang ) ) ) .
					self::listText( self::renderItems( $rows, $lang ), $lang );
			} else {
				$portal = Title::newFromText( $names[$mode . '-page'] );
				if ( !$portal || $portal->isExternal() || !$portal->canExist() ) {
					throw new \RuntimeException( 'Invalid portal title' );
				}
				[ $preview, $extra ] = $ids === null ? self::windows( $mode, $rows ) : [ [], $rows ];
				$footer = $mode === 'active' ? '' : self::footer( $mode, $portal, $lang );
				if ( $view === 'preview' ) {
					$text = self::listText( self::renderItems( $preview, $lang ), $lang ) .
						( $extra ? self::moreButton( $mode, $extra, $lang ) : $footer );
				} else {
					// The marker distinguishes successful empty results from a parser error.
					$text = Html::rawElement( 'div', [ 'class' => 'wk-recent-debates-extra' ],
						( $extra ? self::listText( self::renderItems( $extra, $lang ), $lang ) : '' ) . $footer );
				}
			}
			return self::output( $text );
		} catch ( \InvalidArgumentException $e ) {
			$parser->getOutput()->updateCacheExpiry( 0 );
			return self::output( Html::element( 'div', [ 'class' => 'error' ],
				self::message( 'wikidebates-debate-portal-invalid-filter', $lang ) ) );
		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			$parser->getOutput()->updateCacheExpiry( 0 );
			wfDebugLog( 'Wikidebates', 'Recent debate portal failed: ' . get_class( $e ) );
			return self::output( Html::element( 'div', [ 'class' => 'error' ],
				self::message( 'wikidebates-debate-portal-unavailable', $lang ) ) );
		}
	}

	private static function output( string $text ): array {
		// Let MediaWiki handle normal internal links and sanitize the wiki markup.
		return [ $text, 'noparse' => true, 'isHTML' => false ];
	}

	private static function categoryKey( string $name ): string {
		$title = Title::newFromText( $name, NS_CATEGORY );
		if ( !$title || $title->getNamespace() !== NS_CATEGORY || $title->isExternal() ) {
			throw new \RuntimeException( 'Invalid configured category' );
		}
		return $title->getDBkey();
	}

	/**
	 * Scan the indexed revision timeline, not SMW's last-modified property:
	 * a bot edit must not erase or promote the preceding human edit.
	 * Keyset paging and exact page IDs retain the 150/250 distinct-page sample
	 * even after a burst of automated edits or many edits to one page.
	 */
	private static function humanSources( MediaWikiServices $services, array $names, int $limit ): array {
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$bots = RecentEditPolicy::botActorIds( $db );
		$marked = RecentEditPolicy::markedBotRevisionSQL( $db, 'r' );
		$membership = $db->newSelectQueryBuilder()
			->select( '1' )->from( 'categorylinks', 'cl' )
			->where( 'cl.cl_from = p.page_id' )
			->andWhere( [ 'cl.cl_to' => [ self::categoryKey( $names['debates'] ),
				self::categoryKey( $names['arguments'] ) ] ] )
			->getSQL();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$seen = $sources = [];
		$cursor = null;
		do {
			$query = $db->newSelectQueryBuilder()
				->select( [ 'page_id' => 'p.page_id', 'page_namespace' => 'p.page_namespace',
					'page_title' => 'p.page_title', 'page_latest' => 'p.page_latest',
					'page_touched' => 'p.page_touched', 'page_is_redirect' => 'p.page_is_redirect',
					'rev_id' => 'r.rev_id', 'rev_timestamp' => 'r.rev_timestamp' ] )
				->from( 'revision', 'r' )
				->join( 'page', 'p', 'p.page_id = r.rev_page' )
				->join( 'revision', 'latest_rev', 'latest_rev.rev_id = p.page_latest AND latest_rev.rev_page = p.page_id' )
				->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0 ] )
				->andWhere( '(latest_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
				->andWhere( '(r.rev_deleted & ' . ( RevisionRecord::DELETED_TEXT | RevisionRecord::DELETED_USER ) . ') = 0' )
				->andWhere( 'EXISTS (' . $membership . ')' )
				->andWhere( 'NOT EXISTS (' . $marked . ')' )
				->orderBy( [ 'r.rev_timestamp', 'r.rev_id' ], 'DESC' )
				->limit( self::REVISION_BATCH )->caller( __METHOD__ );
			if ( $bots ) {
				$query->andWhere( $db->expr( 'r.rev_actor', '!=', $bots ) );
			}
			if ( $cursor !== null ) {
				$query->andWhere( $db->expr( 'r.rev_timestamp', '<', $cursor[0] )
					->or( $db->expr( 'r.rev_timestamp', '=', $cursor[0] )
						->and( 'r.rev_id', '<', $cursor[1] ) ) );
			}
			// Skip already examined pages in subsequent batches. Keep keyset
			// pagination even when many inaccessible pages have been seen.
			if ( $seen && count( $seen ) <= 1000 ) {
				$query->andWhere( $db->expr( 'r.rev_page', '!=', array_keys( $seen ) ) );
			}
			$count = 0;
			foreach ( $query->fetchResultSet() as $row ) {
				$count++;
				$cursor = [ (string)$row->rev_timestamp, (int)$row->rev_id ];
				$id = (int)$row->page_id;
				if ( isset( $seen[$id] ) ) {
					continue;
				}
				$seen[$id] = true;
				$title = Title::newFromRow( $row );
				if ( $title && $permissions->userCan( 'read', $anonymous, $title ) ) {
					$sources[$title->getDBkey()] = [];
					if ( count( $sources ) >= $limit ) {
						return $sources;
					}
				}
			}
		} while ( $count === self::REVISION_BATCH );
		return $sources;
	}

	/** One batched exact-identity read of the current Page-valued parent relations. */
	private static function parentsBySource( MediaWikiServices $services, array $sources, string $name ): array {
		if ( !$sources ) {
			return [];
		}
		$store = ServicesFactory::getInstance()->getStore();
		$property = Property::newFromUserLabel( $name );
		// The farm uses the SMW SQLStore; never silently read a different type
		// or a different storage layout as if it were the same property.
		if ( !$store instanceof SQLStore || !defined( 'SMW_VERSION' ) ||
			!in_array( SMW_VERSION, [ '7.3.1', '7.4.1' ], true ) ||
			!$property->isUserDefined() || $property->isInverse() ||
			$property->getLabel() !== $name || $property->findPropertyValueType() !== '_wpg' ||
			$store->findPropertyTableID( $property ) !== 'smw_di_wikipage' ) {
			throw new \RuntimeException( 'Unsupported parent-debate storage' );
		}
		$id = (int)$store->getObjectIds()->getSMWPropertyID( $property );
		if ( !$id ) {
			return $sources;
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$result = $db->newSelectQueryBuilder()
			->select( [ 'source_title' => 's.smw_title', 'parent_title' => 'o.smw_title' ] )
			->from( 'smw_object_ids', 's' )
			->join( 'smw_di_wikipage', 'rel', 'rel.s_id = s.smw_id' )
			->join( 'smw_object_ids', 'o', 'o.smw_id = rel.o_id' )
			->where( [ 's.smw_title' => array_map( 'strval', array_keys( $sources ) ),
				's.smw_namespace' => NS_MAIN, 's.smw_iw' => '', 's.smw_subobject' => '',
				'rel.p_id' => $id,
				'o.smw_namespace' => NS_MAIN, 'o.smw_iw' => '', 'o.smw_subobject' => '' ] )
			->orderBy( [ 's.smw_title', 'o.smw_sort', 'o.smw_id' ], 'ASC' )
			->caller( __METHOD__ )->fetchResultSet();
		foreach ( $result as $row ) {
			$sources[$row->source_title][] = (string)$row->parent_title;
		}
		return $sources;
	}

	private static function changed( MediaWikiServices $services, array $names, string $mode, \Language $lang ): array {
		$sources = self::humanSources( $services, $names, self::SAMPLE[$mode] );
		$parents = self::parentsBySource( $services, $sources, $names['parent'] );
		$ranked = self::rankParents( $parents, $mode === 'active',
			new \Collator( MessageCatalog::language( $lang->getCode() ) ) );
		$publicDebates = self::publicPages( $services, $ranked, [ $names['debates'] ] );
		$rows = [];
		foreach ( $ranked as $key ) {
			if ( isset( $publicDebates[$key] ) ) {
				$rows[] = $publicDebates[$key];
			}
		}
		return $rows;
	}

	private static function publicPages( MediaWikiServices $services, array $keys, array $categories, bool $byId = false ): array {
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$pages = [];
		foreach ( array_chunk( array_values( array_unique( array_map( $byId ? 'intval' : 'strval', $keys ) ) ), 200 ) as $batch ) {
			$result = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest',
					'page_touched', 'page_is_redirect', 'rev_deleted' ] )
				->from( 'page' )
				->join( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
				->join( 'categorylinks', null, 'cl_from = page_id' )
				->where( [ 'page_namespace' => NS_MAIN, ( $byId ? 'page_id' : 'page_title' ) => $batch, 'page_is_redirect' => 0,
					'cl_to' => array_map( [ self::class, 'categoryKey' ], $categories ) ] )
				->caller( __METHOD__ )->fetchResultSet();
			foreach ( $result as $row ) {
				if ( (int)$row->rev_deleted & RevisionRecord::DELETED_TEXT ) {
					continue;
				}
				$title = Title::newFromRow( $row );
				if ( $title && $permissions->userCan( 'read', $anonymous, $title ) ) {
					$pages[$byId ? (int)$row->page_id : $row->page_title] = [ 'title' => $title, 'id' => (int)$row->page_id ];
				}
			}
		}
		return $pages;
	}

	private static function created( MediaWikiServices $services, array $names, ?array $ids = null ): array {
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		// One indexed earliest-revision lookup per candidate category member inside
		// SQL; no per-page PHP query and no dependence on copied SMW dates/creators.
		$first = $db->newSelectQueryBuilder()
			->select( 'history_rev.rev_id' )->from( 'revision', 'history_rev' )
			->where( 'history_rev.rev_page = p.page_id' )
			->orderBy( [ 'history_rev.rev_timestamp', 'history_rev.rev_id' ], 'ASC' )
			->limit( 1 )->getSQL();
		$query = $db->newSelectQueryBuilder()
			->select( [ 'page_id' => 'p.page_id', 'page_namespace' => 'p.page_namespace',
				'page_title' => 'p.page_title', 'page_latest' => 'p.page_latest',
				'page_touched' => 'p.page_touched', 'page_is_redirect' => 'p.page_is_redirect',
				'created' => 'first_rev.rev_timestamp', 'creator_flags' => 'first_rev.rev_deleted',
				'creator_name' => 'creator.actor_name' ] )
			->from( 'categorylinks', 'cl' )
			->join( 'page', 'p', 'p.page_id = cl.cl_from' )
			->join( 'revision', 'latest_rev', 'latest_rev.rev_id = p.page_latest AND latest_rev.rev_page = p.page_id' )
			->join( 'revision', 'first_rev', 'first_rev.rev_id = (' . $first . ')' )
			->leftJoin( 'actor', 'creator', 'creator.actor_id = first_rev.rev_actor' )
			->where( [ 'cl.cl_to' => self::categoryKey( $names['debates'] ),
				'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0 ] )
			->andWhere( '(latest_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
			->orderBy( 'first_rev.rev_timestamp', 'DESC' )->orderBy( 'p.page_title', 'ASC' )
			->limit( self::SAMPLE['created'] )->caller( __METHOD__ );
		if ( $ids !== null ) {
			$query->andWhere( [ 'p.page_id' => $ids ] );
		}
		$result = $query->fetchResultSet();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$rows = [];
		foreach ( $result as $row ) {
			$title = Title::newFromRow( $row );
			if ( !$title || !$permissions->userCan( 'read', $anonymous, $title ) ) {
				continue;
			}
			$rows[] = [
				'title' => $title, 'id' => (int)$row->page_id, 'created' => (string)$row->created,
				'creator' => ( (int)$row->creator_flags & RevisionRecord::DELETED_USER ) ? '' : (string)$row->creator_name,
			];
		}
		return $rows;
	}

	private static function message( string $key, \Language $lang ): string {
		return wfMessage( $key )->inLanguage( $lang )->plain();
	}

	private static function wikiLink( Title $title, ?string $label = null ): string {
		$target = htmlspecialchars( $title->getPrefixedText(), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		return '[[' . $target . '|' . TextEscaper::nowiki( $label ?? $title->getText() ) . ']]';
	}

	private static function renderItems( array $rows, \Language $lang ): array {
		$items = [];
		foreach ( $rows as $row ) {
			$line = Html::rawElement( 'span', [ 'class' => 'hover-map' ], self::wikiLink( $row['title'] ) );
			if ( isset( $row['created'] ) ) {
				$creator = $row['creator'] !== '' ? Title::makeTitleSafe( NS_USER, $row['creator'] ) : null;
				$author = $creator && !$creator->hasFragment() ?
					self::wikiLink( $creator, $row['creator'] ) :
					TextEscaper::nowiki( self::message( 'wikidebates-recent-changes-hidden-author', $lang ) );
				$date = TextEscaper::nowiki( $lang->sprintfDate( 'j F Y', $row['created'] ) );
				$line .= ' (' . MessageCatalog::substitute(
					self::message( 'wikidebates-recent-debates-created-by', $lang ), [ $author, $date ]
				) . ')';
			}
			$items[] = Html::rawElement( 'li', [], $line );
		}
		return $items;
	}

	private static function listText( array $items, \Language $lang ): string {
		if ( !$items ) {
			return Html::element( 'p', [ 'class' => 'aucun-contenu' ],
				self::message( 'wikidebates-debate-portal-none', $lang ) );
		}
		return Html::rawElement( 'ul', [ 'class' => 'wk-recent-debates-list' ], implode( '', $items ) );
	}

	private static function moreButton( string $mode, array $extra, \Language $lang ): string {
		return Html::rawElement( 'div', [ 'class' => 'more-content' ],
			Html::element( 'div', [ 'class' => 'more-content-button', 'style' => 'margin-left: 1em;',
				'data-recent-debates' => $mode, 'data-recent-debates-ids' => implode( ',', array_column( $extra, 'id' ) ) ],
				self::message( 'wikidebates-recent-debates-more', $lang ) ) .
			Html::rawElement( 'div', [ 'class' => 'more-content-wrapper' ],
				Html::element( 'div', [ 'class' => 'more-content-drop hide' ] ) ) );
	}

	private static function footer( string $mode, Title $portal, \Language $lang ): string {
		$link = $mode === 'modified' ?
			self::wikiLink( SpecialPage::getTitleFor( 'Recentchanges' ), self::message( 'recentchanges', $lang ) ) :
			self::wikiLink( $portal );
		return Html::rawElement( 'div', [ 'class' => 'bandeau-section' ],
			Html::rawElement( 'span', [ 'class' => 'wk-icon-before wk-icon-search' ],
				MessageCatalog::substitute( self::message( 'wikidebates-recent-debates-see-all', $lang ), [ $link ] ) ) );
	}
}
