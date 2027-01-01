<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\MediaWikiServices;
use OutputPage;
use Parser;
use Skin;

class Hooks {

	public static function onBeforePageDisplay( OutputPage $out, Skin $skin ): void {
		ArgumentGraph\GraphMoveViewGate::finishView( $out );
		$out->addJsConfigVars('wgWikidebatesReadingFragments',
			(bool)MediaWikiServices::getInstance()->getMainConfig()->get('WikidebatesReadingFragments'));
		$out->addJsConfigVars('wgWikidebatesReadingSharedFragments',
			(bool)$out->getConfig()->get(Reading\FragmentService::SHARED_CONFIG));
		$out->addJsConfigVars( 'wgWikidebatesWikiNames', MessageCatalog::siteNames(
			MediaWikiServices::getInstance()->getContentLanguage()->getCode()
		) );
		EditSummaryRules::configure( $out );
		Seo\Metadata::beforePageDisplay( $out );
		if ( $out->getTitle()?->isSpecial( 'Movepage' ) ) {
			$out->addModules( 'ext.wikidebates.moveTitle' );
		}

		$skinName = $skin->getSkinName();
		if ( in_array( $skinName, [ 'minerva', 'minervaneue', 'minervaNeue', 'vector', 'vector-2022' ], true ) ) {
			// Enrich the complete article/form HTML once, before the skin and
			// the shared reading-file capture. Cached parser HTML is accepted.
			$html = $out->getHTML();
			// Capture request-local controls in the same output-only pass.
			$headerControls = NativeHeaderControls::supports( $out, $skin ) ? [] : null;
			$enhanced = StaticTooltipMarkup::enhance( $html,
				MediaWikiServices::getInstance()->getContentLanguage()->getCode(), $headerControls,
				$headerControls !== null && $skinName === 'minerva' );
			if ( $headerControls !== null ) {
				$out->setProperty( NativeHeaderControls::PROPERTY, $headerControls );
			}
			if ( $enhanced !== $html ) {
				$out->clearHTML();
				$out->addHTML( $enhanced );
			}
			// CSS only; also needed when a fragment with a popover is opened.
			$out->addModuleStyles( StaticTooltipMarkup::STYLES );
			// A dynamically opened argument can contain native PageForms
			// help even when its host article has no help marker. Reuse
			// PageForms' own CSS, without a new client tooltip module.
			if ( $out->getTitle()?->inNamespace( NS_MAIN ) &&
				$out->getConfig()->get( 'WikidebatesReadingFragments' ) &&
				class_exists( \PFNativeInfo::class ) ) {
				$out->addModuleStyles( \PFNativeInfo::STYLES );
			}
		}

		if ( in_array( $skinName, [ 'minerva', 'vector-2022' ], true ) &&
			$out->getConfig()->get( 'WikidebatesNativeSearchEnabled' ) ) {
			$out->addJsConfigVars( 'wgWikidebatesNativeSearchEnabled', true );
			$out->addModules( 'ext.wikidebates.nativeSearch.client' );
		}

		if ( in_array( $skinName, [ 'minerva', 'minervaneue', 'minervaNeue' ], true ) ) {
			$out->addModuleStyles( [ 'ext.wikidebates.minerva.styles' ] );
			$out->addModules( [ 'ext.wikidebates.boot.minerva' ] );
			return;
		}

		if ( $skinName === 'vector-2022' || $skinName === 'vector' ) {
			$out->addModules( [ 'ext.wikidebates.boot.vector' ] );
			return;
		}
	}

	public static function onParserFirstCallInit( Parser $parser ): void {
		RecentDebateChanges::register( $parser );
		DebatePortal::register( $parser );
		PageTypeLookup::register( $parser );
		RecentDebatePortal::register( $parser );
		Search\SearchPortal::register( $parser );
		\MediaWiki\Extension\DebatePHP\Hooks::onParserFirstCallInit( $parser );
	}

	public static function onPageSaveComplete(
		$wikiPage,
		$user,
		$summary,
		$flags,
		$revisionRecord,
		$editResult
	): void {
		$linked = AutoParentLink::onPageSaveComplete(
			$wikiPage,
			$user,
			$summary,
			$flags,
			$revisionRecord,
			$editResult
		);
		if ( $linked === false ) {
			ArgumentCreation::recordLinkFailure( $wikiPage->getTitle(), (int)$revisionRecord->getId() );
		}
		// A normal edit can turn a direct child into a redirect. Native
		// link invalidation on creation/deletion covers moves and red links,
		// but ordinary edits only invalidate transclusions and redirects.
		if ( $wikiPage->getTitle()->getNamespace() === NS_MAIN &&
			$wikiPage->isRedirect() && !$editResult->isNew() ) {
			try {
				$wikiPage->getTitle()->touchLinks();
			} catch ( \Throwable $e ) {
				wfDebugLog( 'Wikidebates', 'Redirect backlink invalidation failed: ' . $e->getMessage() );
			}
		}
		// An explicit null save refreshes the same revision, not its dependants.
		if ($editResult->isNullEdit()) {
			self::queuePageAfterCommit((int)$wikiPage->getId(), null, false, $wikiPage->getTitle());
		} else {
			self::queuePageAfterCommit((int)$wikiPage->getId(), (int)$revisionRecord->getId());
		}
		ArgumentGraph\GraphEditorialMutation::afterSave( $wikiPage, $user, $revisionRecord );
	}

	public static function onPageUndeleteComplete(
		\MediaWiki\Page\ProperPageIdentity $page, $restorer, $reason, $restoredRev, $logEntry,
		$restoredRevisionCount, $created, $restoredPageIds
	): void {
		if ($restoredRevisionCount > 0 &&
			(\MediaWiki\Title\Title::newFromPageIdentity($page)->isContentPage() ||
				Reading\ReadingHooks::restoredCurrentSubject($page, $restoredRev, $created))) {
			// Content history can change the native SEO publication date.
			// MediaWiki 1.43 passes the pre-restore identity (which can
			// still have ID 0). The inserted revision has the actual page ID.
			self::queuePageAfterCommit((int)$restoredRev->getPageId(), null);
		}
	}

	/** A committed move may keep the same revision; refresh the queue generation. */
	public static function queueMovedPageAfterCommit(int $pageId): void {
		// PageMoveCompleting now signals every native move, including a
		// move without an argument preparation record.
		self::queuePageAfterCommit($pageId, null, false);
	}

	/** Only the explicit, successful native purge entrypoints emit this hook. */
	public static function onExplicitPagePurge($page): void {
		if ($page->getId() > 0) {
			self::queuePageAfterCommit((int)$page->getId(), null, false, $page->getTitle());
		}
	}

	private static function queuePageAfterCommit(int $pageId, ?int $revisionId, bool $notifyGraph = true,
		?\MediaWiki\Title\Title $refreshTitle = null): void {
		$services = MediaWikiServices::getInstance();
		$directory = $services->getMainConfig()->get('WikidebatesCachePreparationDirectory');
		$queueEnabled = is_string($directory) && $directory !== '';
		if (!$queueEnabled && $refreshTitle === null) { return; }
		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		try {
			$signalGraph = $queueEnabled && $notifyGraph && ArgumentGraph\GraphReadReview::enabled();
			$services->getConnectionProvider()->getPrimaryDatabase()->onTransactionCommitOrIdle(
				static function ($trigger, $primary) use ($directory, $wiki, $pageId, $revisionId,
					$signalGraph, $queueEnabled, $refreshTitle): void {
					try {
						// Run after the native touch/secondary data commit. Rotate
						// the subject's file generation even if preparation is off.
						if ($refreshTitle !== null) {
							Reading\ReadingHooks::hardInvalidate($refreshTitle);
						}
						if (!$queueEnabled) { return; }
						$queue = new Reading\CachePreparationQueue($directory, $wiki);
						// The transaction is committed. Signal before the preparation
						// record lock, independently of any later cache worker activity.
						if ($signalGraph) {
							ArgumentGraph\GraphEditorialMutation::signal( $queue );
						}
						if ($revisionId !== null) {
							if (!Reading\CachePreparationCoordinator::isExcludedPage($primary, $pageId, $revisionId)) {
								$queue->enqueue($pageId, $revisionId);
							}
						} else {
							// Reuse the generation refresh for moves, restores, explicit
							// purges and null saves, even at the same revision.
							$queue->recordRestoredPage($pageId, static function (int $id) use ($primary): ?int {
								$row = $primary->selectRow('page', ['page_latest', 'page_namespace', 'page_content_model'],
									['page_id' => $id], __METHOD__);
								return $row && !Reading\CachePreparationCoordinator::isExcludedPageRecord($row)
									? (int)$row->page_latest : null;
							});
						}
					} catch (\Throwable $e) {
						self::logQueueFailure($e);
					}
				}, __METHOD__
			);
		} catch (\Throwable $e) {
			self::logQueueFailure($e);
		}
	}

	private static function logQueueFailure(\Throwable $e): void {
		\MediaWiki\Logger\LoggerFactory::getInstance('WikidebatesCachePreparation')->warning(
			'Failed to record edited or restored page for future preparation ({type}).',
			['type' => get_class($e)]);
	}

	public static function onAuthChangeFormFields(
		$requests,
		$fieldInfo,
		&$formDescriptor,
		$action
	): void {
		if ( $action !== AuthManager::ACTION_CREATE ) {
			return;
		}

		if ( isset( $formDescriptor['email'] ) ) {
			$formDescriptor['email']['required'] = true;
		}
	}
}
