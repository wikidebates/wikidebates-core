<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\Search\MetadataIndex;
use OutputPage;
use Skin;
use Wikimedia\Rdbms\IDBAccessObject;

final class BibliographyHooks {
	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		$type = $updater->getDB()->getType();
		$updater->addExtensionTable(
			ReferenceIndex::TABLE,
			dirname( __DIR__, 2 ) . "/sql/$type/bibliography.sql"
		);
		$updater->addExtensionTable(
			MetadataIndex::TABLE,
			dirname( __DIR__, 2 ) . "/sql/$type/page-metadata.sql"
		);
	}

	public static function onBeforePageDisplay( OutputPage $out, Skin $skin ): void {
		if ( !$out->getTitle()?->isSpecial( 'FormEdit' ) &&
			$out->getContext()->getRequest()->getVal( 'action' ) !== 'formedit' ) {
			return;
		}
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$config = ReferenceExtractor::config( $language );
		if ( $config !== null ) {
			$out->addJsConfigVars( 'wgWikidebatesBibliography', $config );
			$out->addModules( 'ext.wikidebates.bibliography' );
		}
	}

	private static function refreshAfterCommit( int $pageId ): void {
		if ( $pageId <= 0 ) {
			return;
		}
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		if ( ReferenceExtractor::config( $language ) === null ) {
			return;
		}
		try {
			DeferredUpdates::addCallableUpdate( static function () use ( $pageId, $language ): void {
				$source = new IndexSource();
				try {
					ReferenceIndex::refresh( $pageId, $language, $source );
				} catch ( \Throwable $e ) {
					self::logFailure( $e );
				}
				// Independent transaction and failure boundary. An unavailable
				// or failed shadow metadata index cannot disable bibliography.
				try {
					MetadataIndex::refresh( $pageId, $language, $source );
				} catch ( \Throwable $e ) {
					LoggerFactory::getInstance( 'WikidebatesMetadata' )->warning(
						'Unable to refresh page metadata ({type}).', [ 'type' => get_class( $e ) ]
					);
				}
			}, DeferredUpdates::POSTSEND, ReferenceIndex::database() );
		} catch ( \Throwable $e ) {
			self::logFailure( $e );
		}
	}

	private static function logFailure( \Throwable $e ): void {
		// Avoid logging potentially sensitive reference values.
		LoggerFactory::getInstance( 'WikidebatesBibliography' )->warning(
			'Unable to refresh bibliography index ({type}).',
			[ 'type' => get_class( $e ) ]
		);
	}

	public static function onPageSaveComplete( $page, $user, $summary, $flags, $revision, $editResult ): void {
		if ( $page->getTitle()->getNamespace() === NS_MAIN ) {
			self::refreshAfterCommit( (int)$revision->getPageId() );
		}
	}

	public static function onPageDeleteComplete( $page, $deleter, $reason, $pageId, $revision, $log, $count ): void {
		if ( $page->getNamespace() === NS_MAIN ) {
			self::refreshAfterCommit( (int)$pageId );
		}
	}

	public static function onPageUndeleteComplete( $page, $restorer, $reason, $revision, $log, $count, $created, $ids ): void {
		if ( $page->getNamespace() === NS_MAIN ) {
			self::refreshAfterCommit( (int)$revision->getPageId() );
		}
	}

	public static function onPageMoveCompleting( $old, $new, $user, $pageId, $redirectId, $reason, $revision ): void {
		if ( $old->getNamespace() === NS_MAIN || $new->getNamespace() === NS_MAIN ) {
			self::refreshAfterCommit( (int)$pageId );
		}
	}

	public static function onArticleRevisionVisibilitySet( $title, $ids, $changes ): void {
		if ( $title->getNamespace() === NS_MAIN ) {
			self::refreshAfterCommit( (int)$title->getArticleID( IDBAccessObject::READ_LATEST ) );
		}
	}
}
