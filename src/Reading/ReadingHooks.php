<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;

class ReadingHooks {
	public static bool $warming = false;
	private static ?\WeakMap $pending = null;
	/** Temporary OutputPage-scoped candidates, discarded with the OutputPage itself. */
	private static ?\WeakMap $parserOutputs = null;

	/** Reuse the ParserOutput already supplied to this OutputPage; never fetch it a second time. */
	public static function onOutputPageParserOutput($out, $parserOutput): void {
		GraphHtmlCache::observeOutput($out, $parserOutput);
		if ( GraphNavigationCache::protectsTitle( $out->getTitle() ) ) {
			// Only the internal fragment capture keeps the original
			// OutputPage eligibility signal. ApiMain still sends private
			// zero-age responses; never clear another extension's veto.
			if ( GraphHtmlCache::candidate($out) ) {
				$out->forcePrivateCacheResponse();
			} elseif ( !GraphRenderCache::enabled() || !FragmentService::collectingGraphProof() ) {
				$out->disableClientCache();
			}
			$out->lowerCdnMaxage( 0 );
		}
		self::$parserOutputs ??= new \WeakMap();
		$candidates = self::$parserOutputs[$out] ?? [];
		$candidates[] = $parserOutput;
		self::$parserOutputs[$out] = $candidates;
	}

	/**
	 * Article::view authorizes read before native HTMLFileCache HIT, but does
	 * not consult rev_deleted. RevDel may change that bit before its deferred
	 * purge reaches a shared file. Deny the existing file at read time.
	 */
	public static function onIsFileCacheable($article): ?bool {
		try {
			// Vector and Minerva both honor IsFileCacheable before replay.
			if ( GraphNavigationCache::protectsTitle( $article->getTitle() ) && !GraphHtmlCache::checking($article) ) {
				return false;
			}
			return AnonymousCacheSafety::matchesView($article->getTitle(),
				(int)$article->getPage()->getLatest(),
				(string)$article->getPage()->getTouched()) ? null : false;
		} catch (\Throwable $e) {
			FragmentService::log($e);
			return false;
		}
	}

	public static function onTitleSquidURLs($title, &$urls): void {
		if (!$title->canExist()) { return; }
		FragmentService::invalidate($title, FileReplayPolicy::indirectForTitle($title));
	}

	/** Native direct and security events must not depend on CDN URL enumeration. */
	public static function hardInvalidate($title): void {
		if (!FileReplayPolicy::indirectForTitle($title)) { return; }
		FragmentService::invalidate($title);
		\MediaWiki\Extension\MinervaFileCache\Hooks::invalidateTitle($title);
	}

	public static function onPageSaveComplete($page, $user, $summary, $flags, $revision, $editResult): void {
		if (!$editResult->isNullEdit()) {
			self::hardInvalidate($page->getTitle());
		}
	}

	public static function onPageDeleteComplete($page, ...$unused): void {
		self::hardInvalidate(\MediaWiki\Title\Title::newFromPageIdentity($page));
	}

	public static function onPageMoveComplete($old, $new, ...$unused): void {
		self::hardInvalidate(\MediaWiki\Title\Title::newFromLinkTarget($old));
		self::hardInvalidate(\MediaWiki\Title\Title::newFromLinkTarget($new));
	}

	/**
	 * The native hook supplies the newest restored revision, which may be
	 * older than the current revision. Resolve the actual current subject
	 * on PRIMARY, not through a possibly stale pre-restore PageIdentity.
	 * An uncertain result keeps the previous conservative refresh.
	 */
	public static function restoredCurrentSubject($page, $restoredRev, bool $created): bool {
		if ($created) { return true; }
		try {
			$restoredId = (int)$restoredRev->getId();
			$pageId = (int)$restoredRev->getPageId();
			$identity = AnonymousCacheSafety::forTitle(\MediaWiki\Title\Title::newFromPageIdentity($page));
			return $restoredId < 1 || $pageId < 1 || $identity === null ||
				$identity['pageId'] !== $pageId || $identity['revisionId'] === $restoredId;
		} catch (\Throwable $error) {
			return true;
		}
	}

	/** Fence unfinished renders; retain only independently authenticated V3 files. */
	private static function historyInvalidate($title): void {
		if (FileReplayPolicy::indirectForTitle($title)) {
			FragmentService::invalidate($title, true);
			\MediaWiki\Extension\MinervaFileCache\Hooks::invalidateTitle($title, true);
		}
	}

	public static function onPageUndeleteComplete($page, $restorer, $reason, $restoredRev, $logEntry,
		$restoredRevisionCount, $created, $restoredPageIds): void {
		$title = \MediaWiki\Title\Title::newFromPageIdentity($page);
		if ($restoredRevisionCount > 0 && !self::restoredCurrentSubject($page, $restoredRev, $created)) {
			self::historyInvalidate($title);
		} else {
			self::hardInvalidate($title);
		}
	}

	/**
	 * Only the paired native importer records the original local identity.
	 * An older Farm or missing/ambiguous observation is a hard refresh.
	 */
	public static function importSubjectUnchanged($title, $before): bool {
		try {
			if (!is_array($before) || !array_is_list($before) || count($before) !== 2 ||
				!is_int($before[0]) || !is_int($before[1]) || min($before) < 1) {
				return false;
			}
			$after = AnonymousCacheSafety::forTitle($title);
			return $after !== null && $before === [$after['pageId'], $after['revisionId']];
		} catch (\Throwable $error) {
			return false;
		}
	}

	public static function onAfterImportPage($title, $foreignTitle, $revCount, $sRevCount, $pageInfo): void {
		if ($sRevCount > 0) {
			if (self::importSubjectUnchanged($title, $pageInfo['_wikidebatesPreviousSubject'] ?? null)) {
				self::historyInvalidate($title);
			} else {
				self::hardInvalidate($title);
			}
		}
	}

	public static function onArticleMergeComplete($sourceTitle, $destTitle): void {
		// Native MergeHistory changes ownership, not the destination's
		// current revision. A complete merge changes/deletes the source.
		// The sealed reader checks exact current subject AND original
		// revision ownership/public visibility for each incorporated source.
		// A moved witnessed revision is rejected, even after an indirect fence.
		try {
			$bothPublic = AnonymousCacheSafety::forTitle($sourceTitle) !== null &&
				AnonymousCacheSafety::forTitle($destTitle) !== null;
		} catch (\Throwable $error) {
			$bothPublic = false;
		}
		if ($bothPublic) {
			self::historyInvalidate($sourceTitle);
			self::historyInvalidate($destTitle);
		} else {
			self::hardInvalidate($sourceTitle);
			self::hardInvalidate($destTitle);
		}
	}

	/** A committed RevDel change that adds no hidden or suppressed bit. */
	public static function onlyVisibilityRestored($changes): bool {
		if (!is_array($changes) || !$changes) { return false; }
		foreach ($changes as $change) {
			if (!is_array($change) || !is_int($change['oldBits'] ?? null) ||
				!is_int($change['newBits'] ?? null) || $change['oldBits'] < 0 ||
				$change['newBits'] < 0 || ($change['newBits'] & ~$change['oldBits']) !== 0) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Historical text is covered by the signed incorporated-revision proof
	 * under the global V3 approval. A masked original source will fail its
	 * PRIMARY visibility check. Author, edit-summary and suppression changes
	 * may instead affect historical metadata, so keep their hard revocation.
	 */
	public static function visibilityMayRetain($title, $changes): bool {
		if (self::onlyVisibilityRestored($changes)) { return true; }
		try {
			$current = AnonymousCacheSafety::forTitle($title);
			if ($current === null || !is_array($changes) || !$changes) { return false; }
			foreach ($changes as $id => $change) {
				if (!is_int($id) || $id < 1 || !is_array($change) ||
					!is_int($change['oldBits'] ?? null) || !is_int($change['newBits'] ?? null) ||
					$change['oldBits'] < 0 || $change['newBits'] < 0) { return false; }
				$added = $change['newBits'] & ~$change['oldBits'];
				if ($added !== 0 && ($id === $current['revisionId'] ||
					$added !== \MediaWiki\Revision\RevisionRecord::DELETED_TEXT)) {
					return false;
				}
			}
			return true;
		} catch (\Throwable $error) {
			return false;
		}
	}

	/** Legacy/unsealed entries cannot cross even an indirect write fence. */
	public static function onArticleRevisionVisibilitySet($title, $ids, $changes): void {
		FragmentService::invalidate($title,
			FileReplayPolicy::indirectForTitle($title) && self::visibilityMayRetain($title, $changes));
	}

	/** Opportunistic extraction while an ordinary file-cacheable view is rendered. */
	public static function onBeforePageDisplay($out, $skin): void {
		GraphHtmlCache::composeInterlanguage($out);
		$candidates = self::$parserOutputs[$out] ?? [];
		if (!$candidates) { return; }
		$context = $out->getContext();
		$request = $context->getRequest();
		if (!$context->getConfig()->get('WikidebatesReadingFragments') ||
			!$context->getConfig()->get('UseFileCache') || $request->getMethod() !== 'GET' ||
			$context->getUser()->isRegistered() || $request->getHeader('Cookie') ||
			array_diff(array_keys($request->getValues()), ['title', 'curid', 'action']) ||
			$request->getVal('action', 'view') !== 'view') { return; }
		try {
			$services = MediaWikiServices::getInstance();
			$title = $out->getTitle();
			// Only argument pages in the main namespace can yield a reading
			// fragment; do not inspect full HTML on categories, project pages or
			// ordinary debates when their ParserOutput already tells us so.
			if (!$title || !$title->canExist() || $title->getNamespace() !== NS_MAIN ||
				GraphNavigationCache::protectsTitle( $title )) { return; }
			$categoryKey = ArgumentCategory::dbKey($context->getConfig());
			$page = null;
			$po = null;
			foreach ($candidates as $candidate) {
				// Check already-parsed categories before loading any page metadata.
				if (!$candidate->isCacheable() ||
					!in_array($categoryKey, $candidate->getCategoryNames(), true)) { continue; }
				if ($page === null) {
					$page = $services->getWikiPageFactory()->newFromTitle($title);
					$touched = $page->getTouched();
					$revision = (int)$page->getLatest();
				}
				if ($candidate->getCacheRevisionId() === $revision && !$candidate->expired($touched)) {
					$po = $candidate;
					break;
				}
			}
			if (!$po) { return; }
			$expires = (int)wfTimestamp(TS_UNIX, $po->getCacheTime()) + $po->getCacheExpiry();
			$html = $out->getHTML();
			$generation = FragmentService::store()->generation($title->getPrefixedDBkey());
			self::$pending ??= new \WeakMap();
			self::$pending[$out] = [$html, $expires, $revision, $touched, $generation];
		} catch (\Throwable $e) { FragmentService::log($e); }
	}

	public static function onAfterFinalPageOutput($out): void {
		GraphHtmlCache::completeOutput($out);
		$data = self::$pending[$out] ?? null;
		if (self::$pending !== null && isset(self::$pending[$out])) {
			unset(self::$pending[$out]);
		}
		if (self::$parserOutputs !== null && isset(self::$parserOutputs[$out])) {
			unset(self::$parserOutputs[$out]);
		}
		if (!$data || http_response_code() !== 200 || $out->getRedirect() !== '' || !$out->couldBePublicCached()) { return; }
		try { FragmentService::capture($out->getContext(), ...$data); }
		catch (\Throwable $e) { FragmentService::log($e); }
	}
}
