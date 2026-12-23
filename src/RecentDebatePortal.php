<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRecentDebates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness;
use Wikimedia\Rdbms\ILoadBalancer;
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
use Wikimedia\Rdbms\IDatabase;

/** Recent debate collections, direct homepage previews and on-demand public expansions. */
final class RecentDebatePortal {
	private const SAMPLE = [ 'modified' => 150, 'active' => 250, 'created' => 25 ];
	private const PREVIEW = [ 'modified' => 5, 'active' => 5, 'created' => 10 ];
	private const REVISION_BATCH = 500;
	private const EXTRA = [ 'modified' => 6, 'active' => 0, 'created' => 15 ];
	/** @var \WeakMap<\MediaWiki\Parser\ParserOutput, RecentDebateReadContext>|null */
	private static ?\WeakMap $contexts = null;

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

	/** New, independent context for one render or a diagnostic run. */
	public static function newReadContext( MediaWikiServices $services, array $names ): RecentDebateReadContext {
		return new RecentDebateReadContext( self::scanHumanSources( $services, $names ),
			static fn ( array $sources ): array => self::parentsBySource( $services, $sources, $names['parent'] ) );
	}

	private static function context( Parser $parser, MediaWikiServices $services, array $names ): RecentDebateReadContext {
		self::$contexts ??= new \WeakMap();
		return self::$contexts[$parser->getOutput()] ??= self::newReadContext( $services, $names );
	}

	/** Upper bound on public results needed for the chosen presentation. */
	public static function resultLimit( string $mode, string $view, ?int $limit ): int {
		$limit = $limit === null ? ( $mode === 'active' ? self::PREVIEW[$mode] : PHP_INT_MAX ) : min( 250, $limit );
		return $view === 'full' ? $limit : min( $limit, self::PREVIEW[$mode] + self::EXTRA[$mode] );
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
			$reviewed = $mode !== 'created' && GraphReadReview::enabled();
			if ( $reviewed && $parser->getOptions()->getRenderReason() === 'wikidebates-argument-map' ) {
				// A private projection must not depend on the graph it is
				// repairing. This opaque HTML is not a public empty ranking.
				return self::output( '<!-- Private graph projection: recent portal omitted -->' );
			}
			$proof = null;
			if ( $reviewed ) {
				if ( !GraphRenderCache::enabled() || $ids !== null ) {
					GraphRenderCache::block( $parser );
				}
				$frame->setVolatile();
			}
			if ( !$parser->incrementExpensiveFunctionCount() ||
				( $ids === null && $mode !== 'created' && !$reviewed && !NativeSemanticApi::available() ) ) {
				throw new \RuntimeException( 'Recent debate portal unavailable' );
			}
			$names = self::names( $lang->getCode() );
			if ( $ids !== null ) {
				// The click receives only the public page IDs selected by the preview.
				// Do not recompute the expensive activity ranking or trust cached HTML.
				$rows = self::readExpansion( $services, $names, $mode, $ids );
			} else {
				$limit = self::resultLimit( $mode, $view, isset( $params['limit'] ) ? (int)$params['limit'] : null );
				$rows = $mode === 'created' ? array_slice( self::created( $services, $names ), 0, $limit ) :
					( $reviewed ? self::changedReviewed( $services, $names, $mode, $lang, $limit, $proof ) :
						self::changed( $services, $names, $mode, $lang,
							self::context( $parser, $services, $names ), $limit ) );
			}
			// The creation list can expose an original author's name and
			// first-revision date even after subsequent ordinary page edits.
			// Bind BOTH the current page identity and that historical revision
			// from the actual query, including the deferred preview IDs.
			$sourceWitness = null;
			if ( $mode === 'created' ) {
				$sourceWitness = [];
				foreach ( $rows as $row ) {
					foreach ( $row['file_sources'] as $source ) {
						$sourceWitness[] = $source;
					}
				}
			}
			// The reviewed ranking carries the exact selected human revisions
			// and every graph-node identity used in the original computation.
			// Legacy and incomplete rankings must still fail closed.
			if ( $mode !== 'created' && $reviewed && $ids === null && $proof !== null ) {
				$sourceWitness = $proof['file_sources'] ?? null;
			}
			FileTransclusionWitness::recordDynamic( $parser->getOutput(), $sourceWitness );
			if ( $view === 'full' ) {
				if ( $category === 'yes' ) {
					$parser->getOutput()->addCategory( PortalPages::categoryKey( $names['category'] ) );
				}
				$text = Html::rawElement( 'p', [], Html::element( 'i', [],
					self::message( 'wikidebates-recent-debates-automatic', $lang ) ) ) .
					self::listText( self::renderItems( $parser, $rows, $lang ), $lang );
			} else {
				$portal = Title::newFromText( $names[$mode . '-page'] );
				if ( !$portal || $portal->isExternal() || !$portal->canExist() ) {
					throw new \RuntimeException( 'Invalid portal title' );
				}
				[ $preview, $extra ] = $ids === null ? self::windows( $mode, $rows ) : [ [], $rows ];
				$footer = $mode === 'active' ? '' : self::footer( $parser, $mode, $portal, $lang );
				if ( $view === 'preview' ) {
					$text = self::listText( self::renderItems( $parser, $preview, $lang ), $lang ) .
						( $extra ? self::moreButton( $mode, $extra, $lang ) : $footer );
				} else {
					// The marker distinguishes successful empty results from a parser error.
					$text = self::extraText( $parser, $extra, $lang, $footer );
				}
			}
			if ( $reviewed && GraphRenderCache::enabled() && $ids === null ) {
				if ( $proof === null ) {
					GraphRenderCache::block( $parser );
				} else {
					GraphRenderCache::record( $parser, $proof['contract'], $proof['repair_epoch'],
						$proof['valid_until'], $proof['cache_witness'], $proof['cache_sample'] );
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

	/** Shared exact-ID expansion path: no activity reranking or semantic reads. */
	private static function readExpansion( MediaWikiServices $services, array $names, string $mode, array $ids ): array {
		$rows = $mode === 'created' ? self::created( $services, $names, $ids ) :
			array_values( PortalPages::read( $services, $ids, $names['debates'], true ) );
		return self::orderSnapshot( $rows, $ids );
	}

	private static function extraText( ?Parser $parser, array $rows, \Language $lang, string $footer ): string {
		return Html::rawElement( 'div', [ 'class' => 'wk-recent-debates-extra' ],
			( $rows ? self::listText( self::renderItems( $parser, $rows, $lang ), $lang ) : '' ) . $footer );
	}

	/** API-only exact snapshot expansion. No Parser or ParserOutput is created. */
	public static function renderExpansion( string $mode, string $value ): string {
		$ids = self::expansionIds( $mode, $value );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage();
		$names = self::names( $lang->getCode() );
		$portal = Title::newFromText( $names[$mode . '-page'] );
		if ( !$portal || $portal->isExternal() || !$portal->canExist() ) {
			throw new \RuntimeException( 'Invalid portal title' );
		}
		$rows = self::readExpansion( $services, $names, $mode, $ids );
		$footer = self::footer( null, $mode, $portal, $lang );
		return Html::rawElement( 'div', [ 'class' => 'mw-parser-output' ],
			self::extraText( null, $rows, $lang, $footer ) );
	}

	private static function output( string $text ): array {
		// Every link, label and attribute is emitted as escaped native HTML.
		return [ $text, 'noparse' => true, 'isHTML' => true ];
	}

	/**
	 * Scan the indexed revision timeline, not SMW's last-modified property:
	 * a bot edit must not erase or promote the preceding human edit.
	 * Keyset paging and exact page IDs retain the 150/250 distinct-page sample
	 * even after a burst of automated edits or many edits to one page.
	 */
	public static function scanHumanSources( MediaWikiServices $services, array $names,
		int $batchSize = self::REVISION_BATCH ): \Generator {
		foreach ( self::scanHumanSourceRows( $services, $names, $batchSize ) as $row ) {
			yield $row['title'];
		}
	}

	/** Same human timeline, retaining exact identities for a fresh graph observation. */
	public static function scanHumanSourceRows( MediaWikiServices $services, array $names,
		int $batchSize = self::REVISION_BATCH, ?IDatabase $db = null ): \Generator {
		if ( $batchSize < 1 || $batchSize > self::REVISION_BATCH ) {
			throw new \InvalidArgumentException( 'Invalid revision batch size' );
		}
		$db ??= $services->getConnectionProvider()->getPrimaryDatabase();
		$bots = RecentEditPolicy::botActorIds( $db );
		$human = RecentEditPolicy::humanConditions( $db, 'r', $bots );
		$membership = $db->newSelectQueryBuilder()
			->select( '1' )->from( 'categorylinks', 'cl' )
			->where( 'cl.cl_from = p.page_id' )
			->andWhere( [ 'cl.cl_to' => [ PortalPages::categoryKey( $names['debates'] ),
				PortalPages::categoryKey( $names['arguments'] ) ] ] )
			->getSQL();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$seen = [];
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
				->andWhere( $human )
				->andWhere( 'EXISTS (' . $membership . ')' )
				->orderBy( [ 'r.rev_timestamp', 'r.rev_id' ], 'DESC' )
				->limit( $batchSize )->caller( __METHOD__ );
			if ( $cursor !== null ) {
				$query->andWhere( $db->expr( 'r.rev_timestamp', '<', $cursor[0] )
					->orExpr( $db->expr( 'r.rev_timestamp', '=', $cursor[0] )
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
					yield [ 'id' => $id, 'title' => $title->getDBkey(),
						'revision' => (int)$row->page_latest, 'touched' => (string)$row->page_touched,
						'human_revision' => (int)$row->rev_id ];
				}
			}
		} while ( $count === $batchSize );
	}

	/**
	 * Diagnostic native ranking pair, never selected by the live renderer.
	 * Both limits use one ordered sample and one graph epoch; do not merge
	 * two independently observed prefixes or substitute an empty list.
	 */
	public static function observeGraphRankings( MediaWikiServices $services, string $language,
		string $contract ): array {
		$result = GraphRecentDebates::observe( $services, self::names( $language ), $language,
			$contract, self::SAMPLE['active'] );
		if ( $result['status'] !== 'candidate' ) {
			return $result;
		}
		$collator = new \Collator( MessageCatalog::language( $language ) );
		return $result + [
			'modified' => self::rankParents( array_slice( $result['parents'], 0, self::SAMPLE['modified'], true ),
				false, $collator ),
			'active' => self::rankParents( $result['parents'], true, $collator ),
		];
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

	/** All requested ranked identities must still be public and current. */
	private static function changedReviewed( MediaWikiServices $services, array $names, string $mode,
		\Language $lang, int $limit, ?array &$proof ): array {
		$language = $lang->getCode();
		$contract = GraphReadReview::configuredContract( $language );
		if ( $contract === null ) {
			throw new \RuntimeException( 'Reviewed graph reader unavailable' );
		}
		$result = self::observeGraphRankings( $services, $language, $contract );
		if ( $result['status'] !== 'candidate' ) {
			throw new \RuntimeException( 'Reviewed graph ranking unavailable' );
		}
		$keys = array_slice( $result[$mode], 0, $limit );
		$db = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
		if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			throw new \RuntimeException( 'Fresh ranking materialization required' );
		}
		$public = PortalPages::read( $services, $keys, $names['debates'], false, $db, true );
		$observed = array_column( $result['cache_witness'], null, 'title' );
		$rows = [];
		foreach ( $keys as $key ) {
			$row = $public[$key] ?? null;
			$node = $observed[$key] ?? null;
			if ( $row === null || $node === null || $row['id'] !== $node['id'] ||
				$row['revision'] !== $node['revision'] || $row['title']->getDBkey() !== $node['title'] ) {
				throw new \RuntimeException( 'Incomplete or superseded reviewed graph ranking' );
			}
			$rows[] = $row;
		}
		if ( !GraphReadReview::currentEpochMatches( $contract, $result['repair_epoch'], $result['valid_until'] ) ) {
			throw new \RuntimeException( 'Superseded reviewed graph ranking' );
		}
		$proof = [ 'contract' => $contract, 'repair_epoch' => $result['repair_epoch'],
			'valid_until' => $result['valid_until'], 'cache_witness' => $result['cache_witness'],
			'cache_sample' => $result['cache_sample'], 'file_sources' => $result['file_sources'] ?? null ];
		return $rows;
	}

	private static function changed( MediaWikiServices $services, array $names, string $mode, \Language $lang,
		RecentDebateReadContext $context, int $limit ): array {
		$parents = $context->parents( self::SAMPLE[$mode] );
		$ranked = self::rankParents( $parents, $mode === 'active',
			new \Collator( MessageCatalog::language( $lang->getCode() ) ) );
		return PortalPages::takeRanked( $ranked, $limit,
			static fn ( array $keys ): array => PortalPages::read( $services, $keys, $names['debates'] ) );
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
				'first_revision' => 'first_rev.rev_id',
				'created' => 'first_rev.rev_timestamp', 'creator_flags' => 'first_rev.rev_deleted',
				'creator_name' => 'creator.actor_name' ] )
			->from( 'categorylinks', 'cl' )
			->join( 'page', 'p', 'p.page_id = cl.cl_from' )
			->join( 'revision', 'latest_rev', 'latest_rev.rev_id = p.page_latest AND latest_rev.rev_page = p.page_id' )
			->join( 'revision', 'first_rev', 'first_rev.rev_id = (' . $first . ')' )
			->leftJoin( 'actor', 'creator', 'creator.actor_id = first_rev.rev_actor' )
			->where( [ 'cl.cl_to' => PortalPages::categoryKey( $names['debates'] ),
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
				'file_sources' => array_map( static fn ( int $revision ): array => [
					'pageid' => (int)$row->page_id, 'revision' => $revision,
					'namespace' => NS_MAIN, 'title' => $title->getDBkey(),
				], array_values( array_unique( [ (int)$row->page_latest, (int)$row->first_revision ] ) ) ),
			];
		}
		return $rows;
	}

	private static function message( string $key, \Language $lang ): string {
		return wfMessage( $key )->inLanguage( $lang )->plain();
	}

	private static function renderItems( ?Parser $parser, array $rows, \Language $lang ): array {
		$items = [];
		$attribution = $hidden = null;
		$authors = [];
		foreach ( $rows as $row ) {
			$line = Html::rawElement( 'span', [ 'class' => 'hover-map' ],
				PortalPages::knownLink( $parser, $row['title'], $row['id'] ) );
			if ( isset( $row['created'] ) ) {
				$name = $row['creator'];
				if ( !isset( $authors[$name] ) ) {
					$creator = $name !== '' ? Title::makeTitleSafe( NS_USER, $name ) : null;
					$authors[$name] = $creator && !$creator->hasFragment() && !$creator->isExternal() ?
						PortalPages::link( $parser, $creator, $name ) :
						( $hidden ??= htmlspecialchars( self::message( 'wikidebates-recent-changes-hidden-author', $lang ) ) );
				}
				$attribution ??= htmlspecialchars( self::message( 'wikidebates-recent-debates-created-by', $lang ) );
				$date = htmlspecialchars( $lang->sprintfDate( 'j F Y', $row['created'] ) );
				$line .= ' (' . MessageCatalog::substitute( $attribution, [ $authors[$name], $date ] ) . ')';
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

	private static function footer( ?Parser $parser, string $mode, Title $portal, \Language $lang ): string {
		$link = $mode === 'modified' ?
			PortalPages::link( $parser, SpecialPage::getTitleFor( 'Recentchanges' ), self::message( 'recentchanges', $lang ) ) :
			PortalPages::link( $parser, $portal, $portal->getText() );
		return Html::rawElement( 'div', [ 'class' => 'bandeau-section' ],
			Html::rawElement( 'span', [ 'class' => 'wk-icon-before wk-icon-search' ],
				MessageCatalog::substitute( htmlspecialchars( self::message( 'wikidebates-recent-debates-see-all', $lang ) ), [ $link ] ) ) );
	}
}
