<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

class FragmentService {
	public static function store(): FragmentStore {
		return self::openStore(true);
	}

	/** Invalidation must not initialize a cache that has never been used. */
	private static function openStore(bool $create): ?FragmentStore {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$directory = $config->get('WikidebatesReadingCacheDirectory');
		$temporary = !$directory;
		if ($temporary) {
			$directory = sys_get_temp_dir() . '/wikidebates-reading-' . hash('sha256', MW_INSTALL_PATH . WikiMap::getCurrentWikiId());
		}
		clearstatcache(true, $directory);
		if (!$create && !is_dir($directory)) { return null; }
		if ($temporary) {
			if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
				throw new \RuntimeException('Cannot initialize reading cache');
			}
			if (is_link($directory) || (fileperms($directory) & 0077) !== 0) {
				throw new \RuntimeException('Temporary reading cache must be private');
			}
		}
		return new FragmentStore($directory, WikiMap::getCurrentWikiId(),
			(int)$config->get('WikidebatesReadingCacheTTL'), 4194304);
	}

	/** $prepared contains a raw page-output capture, not an API response. */
	public static function read(IContextSource $context, string $pageName, string $skin, ?array $prepared = null,
		?array &$preparation = null, bool $allowParserFallback = true): array {
		$capturing = $prepared !== null;
		$services = MediaWikiServices::getInstance();
		$title = Title::newFromText($pageName);
		if (!$title || !$title->canExist()) { throw new \InvalidArgumentException('Invalid page title'); }
		// Resolve every link in a redirect chain, checking authority before reading it.
		$seen = [];
		// Ten redirect hops require eleven authorized page lookups.
		for ($i = 0; $i <= 10; $i++) {
			if (!$context->getAuthority()->authorizeRead('read', $title)) {
				throw new \PermissionsError('read');
			}
			$page = $services->getWikiPageFactory()->newFromTitle($title);
			$revision = $page->getRevisionRecord();
			if (!$revision || !$revision->userCan(RevisionRecord::DELETED_TEXT, $context->getAuthority())) {
				// Let ApiParse produce the same missing/suppressed revision error as before.
				return $capturing ? [] : self::render($context, $pageName, $skin);
			}
			if (!$title->isRedirect()) { break; }
			if ($i === 10) { return $capturing ? [] : self::render($context, $pageName, $skin); }
			if (isset($seen[$title->getPrefixedDBkey()])) { return $capturing ? [] : self::render($context, $pageName, $skin); }
			$seen[$title->getPrefixedDBkey()] = true;
			$target = $page->getRedirectTarget();
			if (!$target || $target->getInterwiki() !== '') { return $capturing ? [] : self::render($context, $pageName, $skin); }
			$title = $target;
		}
		$config = $context->getConfig();
		$request = $context->getRequest();
		// Same-origin mw.Api AJAX requests may include X-Requested-With; that header
		// does not indicate personalization. Keep the cookie/session/rights guards.
		$eligible = !GraphNavigationCache::protectsTitle( $title ) && $config->get('WikidebatesReadingFragments') && $request->getMethod() === 'GET' && !$context->getUser()->isRegistered() &&
			!$request->getSession()->isPersistent() && !$request->getHeader('Cookie') &&
			!$request->getHeader('Authorization') && !$request->getHeader('Range') && empty($_SERVER['REMOTE_USER']) &&
			empty($_SERVER['PHP_AUTH_USER']) &&
			!$services->getTalkPageNotificationManager()->userHasNewMessages($context->getUser());
		$eligible = $eligible && !array_diff(array_keys($request->getValues()), ['action', 'page', 'useskin',
			'uselang', 'format', 'formatversion', 'maxlag', 'requestid', 'errorformat', 'errorlang', 'errorsuselocal', 'origin']) &&
			!preg_match('/no-cache|no-store/i', (string)$request->getHeader('Cache-Control'));
		// A stored fragment or full-HTML fallback is a shared anonymous
		// response. A RevDel can hide it without advancing page_latest/touched,
		// so PRIMARY visibility must be checked even for an otherwise valid HIT.
		if ($eligible && !AnonymousCacheSafety::matchesView(
			$title, (int)$page->getLatest(), (string)$page->getTouched()
		)) {
			$eligible = false;
		}
		$identity = ['pageid' => $page->getId(), 'revision' => $page->getLatest(), 'touched' => $page->getTouched(),
			'epoch' => $config->get('WikidebatesReadingCacheEpoch'), 'coreEpoch' => $config->get('CacheEpoch'), 'format' => 5,
			'sourceEpoch' => class_exists(\MediaWiki\Extension\MinervaFileCache\Hooks::class) ? $config->get('MinervaFileCacheEpoch') : null];
		$server = parse_url($config->get('Server'));
		$host = $request->getHeader('Host') ?: (($server['host'] ?? '') . (isset($server['port']) ? ':' . $server['port'] : ''));
		$variant = json_encode([$context->getLanguage()->getCode(),
			$config->get('Server'), $request->getProtocol(), strtolower($host), $request->getHeader('X-Subdomain') ?: '']);
		$store = null; $snapshot = null; $fill = false;
		if ($eligible) {
			try {
				$store = self::store();
				$snapshot = $store->read($title->getPrefixedDBkey(), $variant, $identity);
				if ($prepared && ($prepared['_generation'] !== $snapshot['generation'] ||
					$prepared['pageid'] !== (int)$identity['pageid'] ||
					$prepared['revid'] !== (int)$identity['revision'] || $prepared['_touched'] !== $identity['touched'])) { return []; }
				if ($snapshot['entry']) {
					if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
					return $snapshot['entry']['metadata'] + ['html' => $snapshot['entry']['body'], 'source' => 'fragment-cache'];
				}
				$fill = $store->startFill($title->getPrefixedDBkey());
				// Another request may have finished between the first read and this lock.
				if ($fill) {
					$snapshot = $store->read($title->getPrefixedDBkey(), $variant, $identity);
					if ($prepared && $prepared['_generation'] !== $snapshot['generation']) { fclose($fill); return []; }
					if ($snapshot['entry']) {
						if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
						fclose($fill);
						return $snapshot['entry']['metadata'] + ['html' => $snapshot['entry']['body'], 'source' => 'fragment-cache'];
					}
				} elseif (ReadingHooks::$warming) {
					if ($preparation !== null) { $preparation = ['status' => 'busy', 'source' => null]; }
					return ['source' => 'busy'];
				}
			} catch (\Throwable $e) {
				if (is_resource($fill)) { fclose($fill); }
				$fill = false;
				self::log($e);
			}
		}
		try {
			if ($capturing) {
				// Only a successful fill may need to extract the HTML already on hand.
				// A capture must never trigger another render, nor wait for another fill.
				if (!$fill || ($prepared['_expires'] ?? 0) <= time()) { return []; }
				$result = $prepared;
				$result['html'] = FragmentExtractor::canonical($prepared['rawHtml']);
				unset($result['rawHtml'], $result['_generation'], $result['_touched']);
				if ($result['html'] === '') { return []; }
			} else {
				$result = $eligible ? FileSources::read($context, $title, $page) : null;
			}
			// The cron must not parse an extra page solely to build a fragment.
			// Real API reads keep the direct parser fallback (default true).
			if (!$result && !$allowParserFallback) {
				if ($preparation !== null) {
					$preparation = ['status' => 'deferred-no-html', 'source' => null];
				}
				return ['source' => 'deferred-no-html'];
			}
			$result ??= self::render($context, $title->getPrefixedText(), $eligible ? 'vector' : $skin);
			$published = false;
			if ($fill && ($result['_expires'] ?? 0) > time() && ($result['html'] ?? '') !== '') {
				try {
					$published = $store->publish($title->getPrefixedDBkey(), $variant, $identity, $snapshot['generation'],
						$result['html'], array_diff_key($result, array_flip(['html', 'source', '_expires'])), $result['_expires']);
				} catch (\Throwable $e) { self::log($e); }
			}
			if ($preparation !== null) {
				$preparation = [
					'status' => $published ? 'created' : (($result['_expires'] ?? 0) <= time() || ($result['html'] ?? '') === '' ? 'not-cacheable' : 'not-stored'),
					'source' => $result['source'] ?? null
				];
			}
			return $result;
		} finally { if (is_resource($fill)) { fclose($fill); } }
	}

	/** Cold fallback: preserve ApiParse transforms without consulting SMW's ParserCache validator. */
	private static function render(IContextSource $context, string $page, string $skin, bool $forceFresh = true): array {
		$derived = new DerivativeContext($context);
		$derived->setRequest(new DerivativeRequest($context->getRequest(), ['action' => 'parse', 'page' => $page,
			'prop' => 'text|revid', 'usearticle' => 1, 'redirects' => 1, 'useskin' => $skin,
			'uselang' => $context->getLanguage()->getCode(), 'formatversion' => 2]));
		$expires = 0;
		$outputPage = null;
		$expectedRevision = Title::newFromText($page)->getLatestRevID();
		$scope = MediaWikiServices::getInstance()->getHookContainer()->scopedRegister('ParserOutputPostCacheTransform',
			static function ($output, &$text, &$options) use (&$expires, $expectedRevision) {
				if ($output->getCacheRevisionId() !== $expectedRevision) { return; }
				$expires = (int)wfTimestamp(TS_UNIX, $output->getCacheTime()) + $output->getCacheExpiry();
				if (!$output->isCacheable()) { $expires = 0; }
			});
		$outputScope = MediaWikiServices::getInstance()->getHookContainer()->scopedRegister('ApiParseMakeOutputPage',
			static function ($module, $output) use (&$outputPage) { $outputPage = $output; });
		// ApiParse's suppressCache avoids SMW's own RejectParserCacheValue
		// handler. This is a cold fallback only; fragment and HTML-file hits
		// are already handled above without parsing or semantic validation.
		$parseScope = $forceFresh ? MediaWikiServices::getInstance()->getHookContainer()->scopedRegister(
			'ApiMakeParserOptions',
			static function ($options, $title, $params, $api, &$reset, &$suppressCache) use ($page): void {
				if ($title->getPrefixedDBkey() === Title::newFromText($page)->getPrefixedDBkey()) {
					$suppressCache = true;
				}
			}
		) : null;
		// MobileFrontend consults the main request's action while formatting HTML.
		// Expose the same parse request for this synchronous call, then restore it.
		$mainContext = RequestContext::getMain();
		$originalRequest = $mainContext->getRequest();
		$mainContext->setRequest($derived->getRequest());
		try {
			$api = new ApiMain($derived, false, true);
			$api->execute();
			$data = $api->getResult()->getResultData(['parse'], ['Strip' => 'all']);
		} finally { $mainContext->setRequest($originalRequest); $scope = null; $outputScope = null; $parseScope = null; }
		$html = $data['text'] ?? '';
		if (is_array($html)) { $html = $html['*'] ?? ''; }
		$fragment = $context->getUser()->isRegistered() ? FragmentExtractor::extract($html) : FragmentExtractor::canonical($html);
		if ($outputPage) {
			$outputPage->considerCacheSettingsFinal();
			if (!$outputPage->couldBePublicCached()) { $expires = 0; }
		}
		if (preg_match('/<[^>]+\bnonce\s*=/i', $fragment)) { $expires = 0; }
		return ['html' => $fragment, 'title' => $data['title'] ?? $page, 'pageid' => (int)($data['pageid'] ?? 0),
			'revid' => (int)($data['revid'] ?? 0), 'source' => 'parser', '_expires' => $expires];
	}

	/** Called only after the complete anonymous response passed public-cache checks. */
	public static function capture($context, string $html, int $expires, int $revision, string $touched, string $generation): void {
		if ($expires <= time() || $context->getUser()->isRegistered()) { return; }
		$title = $context->getTitle();
		if (!$title || !$title->canExist() || $title->isRedirect() || $html === '' ||
			GraphNavigationCache::protectsTitle( $title )) { return; }
		$derived = new DerivativeContext($context);
		$derived->setRequest(new DerivativeRequest($context->getRequest(), [
			'action' => 'wikidebatesreading', 'page' => $title->getPrefixedText()]));
		self::read($derived, $title->getPrefixedText(), 'vector', [
			'rawHtml' => $html, 'title' => $title->getPrefixedText(), 'pageid' => (int)$title->getArticleID(),
			'revid' => $revision, 'source' => 'page-output', '_expires' => $expires,
			'_touched' => $touched, '_generation' => $generation]);
	}

	public static function invalidate($title): void {
		// Keep invalidating existing files even while reads are disabled. Otherwise
		// an explicit purge could be forgotten when the cache is enabled again.
		try { self::openStore(false)?->invalidate($title->getPrefixedDBkey()); }
		catch (\Throwable $e) { self::log($e); }
	}

	public static function log(\Throwable $e): void {
		\MediaWiki\Logger\LoggerFactory::getInstance('WikidebatesReading')->warning(
			'Reading cache unavailable ({type}); normal rendering remains available.', ['type' => get_class($e)]);
	}
}
