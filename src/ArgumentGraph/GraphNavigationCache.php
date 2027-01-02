<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Cache validation for a bounded, explicitly configured navigation pilot.
 * It never authorizes a graph reader or publishes a checkpoint.
 *
 * Reject old HTML at read time instead of purging via page_touched:
 * touching a page feeds the SQL change journal and can create a repair loop.
 */
final class GraphNavigationCache {
	public const DATA_KEY = 'wikidebates-graph-navigation-cache-v1';
	public const PILOT_TITLES = 'WikidebatesNativeGraphCachePilotTitles';
	public const PILOT_CONTRACT = 'WikidebatesNativeGraphCachePilotContract';

	/** Exact main-namespace DB keys only. Empty by default. */
	public static function pilotTitle( ?Title $title ): bool {
		// The disabled feature must not inspect titles, require graph
		// services or add database work to an ordinary cached view.
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$keys = $config->get( self::PILOT_TITLES );
		if ( !is_array( $keys ) || $keys === [] || !$title ||
			$title->getNamespace() !== NS_MAIN || $title->isExternal() ) {
			return false;
		}
		return in_array( $title->getDBkey(), $keys, true );
	}

	/**
	 * Conservative transition isolation across namespaces, including
	 * homepages and transclusions. Not permanent graph-aware caching.
	 */
	public static function protectsTitle( ?Title $title ): bool {
		return GraphReadReview::enabled() || self::pilotTitle( $title );
	}

	/**
	 * Bypass the early conditional response for selected pilot pages.
	 * Requires the farm's OutputPage fix which honors the documented
	 * hook veto; stock MW 1.43 ignores that return value.
	 */
	public static function onOutputPageCheckLastModified( &$modifiedTimes, $out ): ?bool {
		if ( !self::protectsTitle( $out->getTitle() ) ) {
			return null;
		}
		// ViewAction::show() reaches this hook before Article::view()
		// registers the reviewed HTML candidate. A transport-only veto
		// must not disable later local admission on that earlier call.
		if ( !GraphHtmlCache::preparePrivateTransport( $out ) ) {
			$out->disableClientCache();
			$out->lowerCdnMaxage( 0 );
		}
		return false;
	}

	private static function valid( mixed $stamp ): bool {
		if ( !is_array( $stamp ) || count( $stamp ) !== 6 ) {
			return false;
		}
		foreach ( [ 'page_id', 'revision', 'epoch', 'valid_until' ] as $key ) {
			if ( !is_int( $stamp[$key] ?? null ) || $stamp[$key] < 1 ) {
				return false;
			}
		}
		return $stamp['page_id'] <= 4294967295 && is_string( $stamp['title'] ?? null ) &&
			$stamp['title'] !== '' && is_string( $stamp['contract'] ?? null ) &&
			preg_match( '/^[0-9a-f]{64}$/D', $stamp['contract'] ) === 1;
	}

	/**
	 * For a future authorized provider, after its complete current read.
	 * Recording a stamp does NOT convert an experimental result into
	 * production authority. No production provider calls this method yet.
	 */
	public static function record( ParserOutput $output, array $stamp, bool $limitExpiry = true ): void {
		$previous = $output->getExtensionData( self::DATA_KEY );
		$now = time();
		if ( !self::valid( $stamp ) || $stamp['valid_until'] <= $now ||
			( $previous !== null && $previous !== $stamp ) ) {
			$output->setExtensionData( self::DATA_KEY, [ 'status' => 'ambiguous-or-expired' ] );
			$output->updateCacheExpiry( 0 );
			return;
		}
		$output->setExtensionData( self::DATA_KEY, $stamp );
		if ( $limitExpiry ) {
			$output->updateCacheExpiry( $stamp['valid_until'] - $now );
		}
	}

	/** One current indexed statement, on a separate primary autocommit handle. */
	public static function matchesOnPrimary( DBConnRef $db, mixed $stamp, int $pageId,
		string $dbKey, int $revision, mixed $contract ): bool {
		$now = time();
		if ( !self::valid( $stamp ) || $stamp['page_id'] !== $pageId ||
			$stamp['revision'] !== $revision || $stamp['title'] !== $dbKey ||
			$stamp['contract'] !== $contract || $stamp['valid_until'] <= $now ) {
			return false;
		}
		try {
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$matched = $db->newSelectQueryBuilder()->select( 'p.page_id' )->from( 'page', 'p' )
				->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
				->join( GraphStore::PAGES, 'g', 'g.wagp_page=p.page_id' )
				->where( [
					'p.page_id' => $pageId, 'p.page_namespace' => NS_MAIN, 'p.page_title' => $dbKey,
					'p.page_latest' => $revision, 'p.page_is_redirect' => 0,
					'r.rev_deleted' => 0, 'p.page_touched=g.wagp_touched',
					'g.wagp_revision=p.page_latest', 'g.wagp_title=p.page_title',
					'g.wagp_valid_until>' . $db->addQuotes( $now ),
					GraphChangeJournal::fencePredicate( $db, $contract, $now, $stamp['epoch'] ),
				] )->caller( __METHOD__ )->fetchField();
			return (int)$matched === $pageId && $stamp['valid_until'] > time() && !$db->trxLevel();
		} catch ( \Wikimedia\Rdbms\DBError $error ) {
			return false;
		}
	}

	/**
	 * MW 1.43 RejectParserCacheValue: no graph query on ordinary unmarked
	 * pages. Reject unmarked/legacy fallback entries for pilot titles.
	 * Marked values remain rejected if the pilot is disabled or narrowed.
	 */
	public static function onRejectParserCacheValue( $output, $page, $options ): ?bool {
		$renderStamp = $output->getExtensionData( GraphRenderCache::DATA_KEY );
		if ( GraphReadReview::enabled() || $renderStamp !== null ) {
			// Deliberately keep API, LinksUpdate, old revisions, projection
			// and maintenance renders separate from page-view ParserCache.
			if ( $options->getRenderReason() !== 'page-view' || !$output->isCacheable() ) {
				return false;
			}
			return GraphRenderCache::admits( $renderStamp, $page->getTitle(), (int)$page->getId(),
				(int)$output->getCacheRevisionId(), (string)$page->getTouched(), 'page-view' ) ? null : false;
		}
		$stamp = $output->getExtensionData( self::DATA_KEY );
		$title = $page->getTitle();
		$pilot = self::pilotTitle( $title );
		if ( $stamp === null ) {
			return $pilot ? false : null;
		}
		if ( !$pilot || !self::valid( $stamp ) ) {
			return false;
		}
		$services = MediaWikiServices::getInstance();
		$contract = $services->getMainConfig()->get( self::PILOT_CONTRACT );
		if ( $contract !== $stamp['contract'] || $stamp['valid_until'] <= time() ||
			(int)$page->getLatest() !== $stamp['revision'] ) {
			return false;
		}
		$db = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
		return self::matchesOnPrimary( $db, $stamp, (int)$page->getId(),
			$title->getDBkey(), (int)$output->getCacheRevisionId(), $contract ) ? null : false;
	}
}
