<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMoveReadiness;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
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
			self::invalidate( $title, NativeSemanticApi::available() || !GraphReadReview::enabled() );
			return;
		}
		$services->getParserCache()->deleteOptionsKey(
			$services->getWikiPageFactory()->newFromTitle( $title )
		);
	}

	private static function current( Title $title, int $id, ?int $revisionId = null ): ?RevisionRecord {
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()
			->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		return $revision && $revision->getPageId() === $id &&
			( $revisionId === null || $revision->getId() === $revisionId ) ? $revision : null;
	}

	/**
	 * While SMW is installed, it queues title-change and secondary updates. A page may be
	 * rendered with incomplete relations before these run. Finish the small
	 * relevant sequence after the native commit and before the response.
	 * Each callback has its own MediaWiki-managed transaction round.
	 *
	 * A null source revision denotes the newly created redirect; verify its
	 * actual destination. Otherwise refresh only the parent revision we saved.
	 *
	 * @param array<array{title:Title,id:int,revision:?int}> $sources
	 */
	public static function afterRename( Title $child, int $childId, array $sources ): void {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		if ( !NativeSemanticApi::available() ) {
			// In reviewed native mode, the move and source edits are already
			// captured. Cache admission checks the current title, revision,
			// permissions and graph epoch. Do not touch page_touched here:
			// a late callback can otherwise dirty an already repaired graph.
			// Keep the targeted parser/fragment invalidation, and preserve
			// the ordinary purge for unreviewed installations.
			DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId ): void {
				$revision = self::current( $child, $childId );
				if ( $revision ) {
					self::invalidate( $child, !GraphReadReview::enabled() );
					// The move is already committed and its queue hint published.
					// Complete the ordinary move response with fresh native
					// parents if the optional reviewed worker is active.
					GraphMoveReadiness::awaitAfterCommit( $child, $childId, $revision->getId() );
				}
			}, DeferredUpdates::PRESEND, $db );
			return;
		}
		foreach ( $sources as $source ) {
			DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId, $source ): void {
				if ( !self::current( $child, $childId ) ) {
					return;
				}
				$title = $source['title'];
				$revision = self::current( $title, $source['id'], $source['revision'] );
				if ( !$revision ) {
					return;
				}
				if ( $source['revision'] === null ) {
					$content = $revision->getContent( SlotRecord::MAIN );
					if ( !$content instanceof WikitextContent ||
						!$content->getRedirectTarget()?->equals( $child ) ) {
						return;
					}
				}
				ArgumentSemanticRefresh::update( $title );
			}, DeferredUpdates::PRESEND, $db );
		}
		DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId ): void {
			if ( !self::current( $child, $childId ) ) {
				return;
			}
			ArgumentSemanticRefresh::update( $child );
			// Only invalidate after the fresh semantic data has committed.
			DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId ): void {
				if ( self::current( $child, $childId ) ) {
					self::invalidate( $child );
				}
			}, DeferredUpdates::PRESEND, MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase() );
		}, DeferredUpdates::PRESEND, $db );
	}
}
