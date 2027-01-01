<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Revision-checked write-path refresh independent of SMW availability.
 * In graph-only mode, committed edits and moves are captured by the SQL
 * journal; never publish or repair the graph from a deferred purge.
 * Global graph-dependent cache admission remains a separate prerequisite.
 */
final class ArgumentRelationRefresh {

	public static function invalidate( Title $title, bool $touchPage = true ): void {
		$services = MediaWikiServices::getInstance();
		$page = $services->getWikiPageFactory()->newFromTitle( $title );
		// Invalidate even when the previous render and purge share a second.
		$services->getParserCache()->deleteOptionsKey( $page );
		if ( $touchPage ) {
			$page->doPurge();
		}
		Reading\FragmentService::invalidate( $title );
	}

	/** Only for a verified native parent-link refresh, not an ordinary purge. */
	public static function invalidateParentNavigation( Title $title ): void {
		$services = MediaWikiServices::getInstance();
		if ( !GraphRenderCache::enabled() ||
			$services->getMainConfig()->get( Reading\GraphFileRetention::CONFIG ) !== true ||
			$services->getMainConfig()->get( Reading\GraphHtmlCache::CONFIG ) !== true ) {
			// The committed parent edit already dirtied the native graph.
			// A delayed doPurge on the unchanged child can close a newly
			// certified fence. Keep strict cache invalidation when file
			// retention is off, but do not manufacture another mutation.
			self::invalidate( $title, !GraphReadReview::enabled() );
			return;
		}
		$services->getParserCache()->deleteOptionsKey(
			$services->getWikiPageFactory()->newFromTitle( $title )
		);
	}

	private static function current( Title $title, int $id ): ?RevisionRecord {
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()
			->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		return $revision && $revision->getPageId() === $id ? $revision : null;
	}

	/** Invalidate the current moved child after commit, without creating graph mutations. */
	public static function afterRename( Title $child, int $childId ): void {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId ): void {
			if ( self::current( $child, $childId ) ) {
				self::invalidate( $child, !GraphReadReview::enabled() );
			}
		}, DeferredUpdates::PRESEND, $db );
	}
}
