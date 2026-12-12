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
		FragmentService::invalidate($title, $title->getNamespace() === NS_MAIN && FileReplayPolicy::indirectEnabled());
	}

	/** Native direct and security events must not depend on CDN URL enumeration. */
	private static function hardInvalidate($title): void {
		if (!$title || !$title->canExist() || $title->getNamespace() !== NS_MAIN ||
			!FileReplayPolicy::indirectEnabled()) { return; }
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

	public static function onPageUndeleteComplete($page, ...$unused): void {
		self::hardInvalidate(\MediaWiki\Title\Title::newFromPageIdentity($page));
	}

	public static function onAfterImportPage($title, $foreignTitle, $revCount, $sRevCount, $pageInfo): void {
		if ($sRevCount > 0) { self::hardInvalidate($title); }
	}

	public static function onArticleMergeComplete($sourceTitle, $destTitle): void {
		self::hardInvalidate($sourceTitle);
		self::hardInvalidate($destTitle);
	}

	/**
	 * RevDel fires after committing visibility changes. Preserve the normal
	 * TitleSquidURLs purge and also evict reading files directly so a disabled
	 * CDN invalidation cannot leave old fragment generations readable.
	 */
	public static function onArticleRevisionVisibilitySet($title, $ids, $changes): void {
		FragmentService::invalidate($title);
	}

	/** Opportunistic extraction while an ordinary file-cacheable view is rendered. */
	public static function onBeforePageDisplay($out, $skin): void {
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
