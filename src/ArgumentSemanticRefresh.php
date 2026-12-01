<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use SMW\MediaWiki\Jobs\UpdateJob;
use SMW\Services\ServicesFactory;
use Wikimedia\Rdbms\IDBAccessObject;

/** Targeted SMW refreshes on the write path, never on ordinary page views. */
final class ArgumentSemanticRefresh {

	public static function update( Title $title ): void {
		$factory = ServicesFactory::getInstance();
		$factory->getStore()->clear();
		$job = $factory->newJobFactory()->newUpdateJob( $title, [
			UpdateJob::FORCED_UPDATE => true,
			'origin' => __METHOD__,
		] );
		if ( !$job->run() ) {
			throw new \RuntimeException( 'Semantic refresh failed: ' . $title->getPrefixedText() );
		}
	}

	public static function invalidate( Title $title ): void {
		$services = MediaWikiServices::getInstance();
		$page = $services->getWikiPageFactory()->newFromTitle( $title );
		// Invalidate even when the previous render and purge share a second.
		$services->getParserCache()->deleteOptionsKey( $page );
		$page->doPurge();
		Reading\FragmentService::invalidate( $title );
	}

	private static function current( Title $title, int $id, ?int $revisionId = null ): ?RevisionRecord {
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()
			->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		return $revision && $revision->getPageId() === $id &&
			( $revisionId === null || $revision->getId() === $revisionId ) ? $revision : null;
	}

	/**
	 * SMW 7.4.1 queues title-change and secondary updates. A page may be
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
		if ( !NativeSemanticApi::available() ) {
			return;
		}
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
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
				self::update( $title );
			}, DeferredUpdates::PRESEND, $db );
		}
		DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId ): void {
			if ( !self::current( $child, $childId ) ) {
				return;
			}
			self::update( $child );
			// Only invalidate after the fresh semantic data has committed.
			DeferredUpdates::addCallableUpdate( static function () use ( $child, $childId ): void {
				if ( self::current( $child, $childId ) ) {
					self::invalidate( $child );
				}
			}, DeferredUpdates::PRESEND, MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase() );
		}, DeferredUpdates::PRESEND, $db );
	}
}
