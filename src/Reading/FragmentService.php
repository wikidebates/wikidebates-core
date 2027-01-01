<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\StaticTooltipMarkup;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

class FragmentService {
	public const SHARED_CONFIG = 'WikidebatesReadingSharedFragments';
	/** Only the synchronous internal saved-page ApiParse may supply a proof. */
	private static bool $collectGraphProof = false;

	public static function collectingGraphProof(): bool {
		return self::$collectGraphProof;
	}

	/** Candidate lookup does not render, initialize storage or authorize a hit. */
	private static function existingReplayCandidate(?FragmentStore $store, string $page, string $variant,
		array $identity, ?array $entry, bool $reviewed, bool $replacement = false): ?array {
		if ($entry !== null || !$reviewed || $store === null) { return $entry; }
		$config = MediaWikiServices::getInstance()->getMainConfig();
		return GraphFileRetention::mayReplayCandidate($config, $page, $identity)
			? $store->readSealedCandidate($page, $variant, FileReplayPolicy::indirectEnabled(), $replacement) : null;
	}

	private static function replacementCandidate(?FragmentStore $store, string $page, string $variant,
		array $identity, bool $enabled): ?array {
		if (!$enabled || $store === null) { return null; }
		return self::existingReplayCandidate($store, $page, $variant, $identity,
			$store->readExisting($page, $variant, $identity, true), true, true);
	}

	private static function graphEntryAdmitted(?array $entry, bool $reviewed, Title $title, array $identity,
		string $variant): bool {
		if (!$entry) { return false; }
		$stamp = $entry['metadata']['_graph_cache'] ?? null;
		$derived = $entry['metadata']['_graph_html'] ?? null;
		if ($derived !== null) {
			return $reviewed && $stamp === null &&
				self::htmlProofAdmits($derived, $entry['body'], $title, $identity, $entry, $variant);
		}
		return $reviewed ? GraphFileRetention::fileAdmitted($entry, $stamp, $title, $identity,
			GraphRenderCache::API_REASON, 'reading', $variant) :
			$stamp === null && !array_key_exists('retention', $entry);
	}

	/** A fragment derived from page-view HTML or ParserOutput never claims API parse provenance. */
	private static function htmlProofAdmits(mixed $proof, string $body, Title $title, array $identity,
		?array $entry = null, ?string $variant = null, ?RetainedHtmlReadingSource $retained = null): bool {
		$sourceDeadline = is_array($proof) ? ($proof['expires'] ?? null) : null;
		$separate = $entry !== null && ($entry['retention']['version'] ?? null) === 3 &&
			array_key_exists('publication_source_expires', $entry) &&
			$entry['publication_source_expires'] === $sourceDeadline;
		if (!is_array($proof)) { return false; }
		if (array_key_exists('retained_html', $proof)) {
			return count($proof) === 5 && !array_key_exists('profile', $proof) &&
				!array_key_exists('parser_output', $proof) &&
				is_int($sourceDeadline) && $sourceDeadline > time() &&
				is_string($proof['source_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $proof['source_sha256']) &&
				is_string($proof['fragment_sha256'] ?? null) && hash_equals($proof['fragment_sha256'], hash('sha256', $body)) &&
				($entry === null ? ($retained !== null && $retained->matches($proof, $identity)) :
					($variant !== null && is_array($entry['identity'] ?? null) &&
						// Structural derivation proof still binds original bytes.
						// The separate live admission below verifies today's subject.
						RetainedHtmlReadingSource::admitsProof($proof, $entry, $entry['identity']) &&
						GraphFileRetention::fileAdmitted($entry, $proof['stamp'] ?? null, $title, $identity,
							'page-view', 'reading', $variant)));
		}
		$parserSource = array_key_exists('parser_output', $proof);
		if ($parserSource) {
			$parser = $proof['parser_output'];
			if (count($proof) !== 5 || array_key_exists('profile', $proof) ||
				!is_array($parser) || count($parser) !== 2 || ($parser['version'] ?? null) !== 1 ||
				!FileTransclusionWitness::valid($parser['sources'] ?? null)) {
				return false;
			}
			// An admitted V3 already verifies the same original sources.
			// Strict-only files still retain their own source list and verify it.
			if (($entry['retention']['version'] ?? null) === 3) {
				if ($entry['retention']['transclusions'] !== $parser['sources']) { return false; }
			} elseif (!FileTransclusionWitness::stillPublic($parser['sources'])) { return false; }
		} elseif (MediaWikiServices::getInstance()->getMainConfig()->get(GraphHtmlCache::CONFIG) !== true ||
			count($proof) !== (array_key_exists('profile', $proof) ? 5 : 4) ||
			(array_key_exists('profile', $proof) && !GraphHtmlProfile::admitsReadingSource($title, $identity, $proof['profile']))) {
			return false;
		}
		return
			is_int($sourceDeadline) && ($separate || $sourceDeadline > time()) &&
			is_string($proof['source_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $proof['source_sha256']) &&
			is_string($proof['fragment_sha256'] ?? null) && hash_equals($proof['fragment_sha256'], hash('sha256', $body)) &&
			($entry === null ? GraphRenderCache::admits($proof['stamp'] ?? null, $title, (int)$identity['pageid'],
				(int)$identity['revision'], (string)$identity['touched'], 'page-view') :
				($variant !== null && GraphFileRetention::fileAdmitted($entry, $proof['stamp'] ?? null,
					$title, $identity, 'page-view', 'reading', $variant))) &&
			($separate || $sourceDeadline > time());
	}

	/** PageForms owns #pfinfo and its renderer; keep old installs optional. */
	private static function enhancePageFormsHelp(string $html): string {
		if (str_contains($html, 'data-pf-info-pending') && class_exists(\PFNativeInfo::class)) {
			return \PFNativeInfo::enhance($html);
		}
		return $html;
	}

	private static function cachedResult(array $entry): array {
		$metadata = $entry['metadata'];
		$html = self::enhancePageFormsHelp($entry['body']);
		if (($metadata['_static_tooltips'] ?? null) !== 1) {
			// Old cache files remain valid and need no purge.
			$html = StaticTooltipMarkup::enhance($html);
		}
		unset($metadata['_graph_cache'], $metadata['_graph_html'], $metadata['_static_tooltips']);
		return $metadata + ['html' => $html, 'source' => 'fragment-cache'];
	}

	/** Only new derivatives may run the normal Reading extraction and enhancement. */
	public static function extractInterlanguageBody(string $body, string $language): string {
		$html = FragmentExtractor::fromReviewedPage($body);
		if ($html === '' || str_contains($html, 'data-pf-info-pending')) { return ''; }
		return StaticTooltipMarkup::enhance(self::enhancePageFormsHelp($html), $language);
	}

	/** Non-mutating first lookup of the dedicated representation. */
	public static function existingInterlanguageStore(): ?FragmentStore {
		return self::openStore(false);
	}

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
		?array &$preparation = null, bool $allowParserFallback = true, bool $requestPublicFill = false,
		bool $repairReplacement = false, bool $existingOnly = false): array {
		$capturing = $prepared !== null;
		$services = MediaWikiServices::getInstance();
		$title = Title::newFromText($pageName);
		if (!$title || !$title->canExist()) { throw new \InvalidArgumentException('Invalid page title'); }
		// Background work must never escape into an extra parser render, even
		// on an early missing/suppressed revision or redirect race.
		$defer = static function () use (&$preparation): array {
			$status = GraphReadReview::enabled() ? 'deferred-reviewed-html' : 'deferred-no-html';
			if ($preparation !== null) { $preparation = ['status' => $status, 'source' => null]; }
			return ['source' => $status];
		};
		if ($existingOnly && (PHP_SAPI !== 'cli' || !ReadingHooks::$warming ||
			$allowParserFallback || $capturing || $repairReplacement || $requestPublicFill)) {
			throw new \InvalidArgumentException('Existing-only fragments are a CLI preparation probe');
		}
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
				return $capturing ? [] : ($allowParserFallback ? self::render($context, $pageName, $skin) : $defer());
			}
			if (!$title->isRedirect()) { break; }
			if ($existingOnly) { return $defer(); }
			if ($i === 10) { return $capturing ? [] : ($allowParserFallback ? self::render($context, $pageName, $skin) : $defer()); }
			if (isset($seen[$title->getPrefixedDBkey()])) { return $capturing ? [] : ($allowParserFallback ? self::render($context, $pageName, $skin) : $defer()); }
			$seen[$title->getPrefixedDBkey()] = true;
			$target = $page->getRedirectTarget();
			if (!$target || $target->getInterwiki() !== '') { return $capturing ? [] : ($allowParserFallback ? self::render($context, $pageName, $skin) : $defer()); }
			$title = $target;
		}
		$config = $context->getConfig();
		$request = $context->getRequest();
		// Same-origin mw.Api AJAX requests may include X-Requested-With; that header
		// does not indicate personalization. Keep the cookie/session/rights guards.
		$reviewed = GraphRenderCache::enabled();
		$cookieHeader = $request->getHeader('Cookie');
		$cookieFree = $cookieHeader === false || $cookieHeader === null || $cookieHeader === '';
		$graphContract = $reviewed ? GraphReadReview::configuredContract($services->getContentLanguage()->getCode()) : null;
		$eligible = (!GraphNavigationCache::protectsTitle($title) || ($reviewed && $graphContract !== null && !$capturing)) &&
			$config->get('WikidebatesReadingFragments') && $request->getMethod() === 'GET' && !$context->getUser()->isRegistered() &&
			!$request->getSession()->isPersistent() &&
			!$request->getHeader('Authorization') && !$request->getHeader('Range') && empty($_SERVER['REMOTE_USER']) &&
			empty($_SERVER['PHP_AUTH_USER']) &&
			!$services->getTalkPageNotificationManager()->userHasNewMessages($context->getUser());
		$eligible = $eligible && !array_diff(array_keys($request->getValues()), ['action', 'page', 'useskin',
			'uselang', 'format', 'formatversion', 'maxlag', 'requestid', 'errorformat', 'errorlang', 'errorsuselocal', 'origin']) &&
			!preg_match('/no-cache|no-store/i', (string)$request->getHeader('Cache-Control'));
		// An explicitly reviewed external cookie may replay an already
		// certified fragment. Only the separate shared-fragment opt-in below
		// can also permit derivation from independently certified public HTML.
		$cookieReplay = false;
		if ($eligible && !$cookieFree) {
			try {
				$approved = $config->get(ReadingCookiePolicy::CONFIG);
				$singlePrimaryChronology = false;
				if (is_string($cookieHeader) && str_contains($cookieHeader, 'cpPosIndex=')) {
					$lb = $services->getDBLoadBalancer();
					$singlePrimaryChronology = $lb->getServerCount() === 1 && !$lb->hasStreamingReplicaServers() &&
						!$services->getDBLoadBalancerFactory()->hasStreamingReplicaServers();
				}
				$cookieReplay = $reviewed && $graphContract !== null && !$capturing &&
					$allowParserFallback && !ReadingHooks::$warming && is_array($approved) && $approved !== [] &&
					ReadingCookiePolicy::allows($cookieHeader, $approved, $context->getOutput()->getCacheVaryCookies(),
						$singlePrimaryChronology) &&
					!$request->getSession()->isPersistent() && !$context->getUser()->isRegistered();
			} catch (\Throwable $e) { self::log($e); }
			$eligible = $cookieReplay;
		}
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
		if ($reviewed) {
			// Old fragments are never replayed under the new review and
			// reviewed fragments cannot be replayed after disabling it.
			$identity['graphContract'] = $graphContract;
		}
		$server = parse_url($config->get('Server'));
		$host = $request->getHeader('Host') ?: (($server['host'] ?? '') . (isset($server['port']) ? ':' . $server['port'] : ''));
		$variant = json_encode([$context->getLanguage()->getCode(),
			$config->get('Server'), $request->getProtocol(), strtolower($host), $request->getHeader('X-Subdomain') ?: '']);
		// Interactive file-first requests use only the site's canonical public
		// representation. Registered sessions and reviewed external cookies
		// may trigger extraction from certified public bytes, never storage
		// of their own rendering. The outer API response remains private.
		$interactiveFiles = !$capturing && $allowParserFallback && !ReadingHooks::$warming &&
			$reviewed && $graphContract !== null &&
			$config->get('WikidebatesReadingFragments') && $config->get(self::SHARED_CONFIG) === true &&
			$title->getNamespace() === NS_MAIN && $request->getMethod() === 'GET' &&
			$request->getVal('action') === 'wikidebatesreading' &&
			!$request->getHeader('Authorization') && !$request->getHeader('Range') &&
			empty($_SERVER['REMOTE_USER']) && empty($_SERVER['PHP_AUTH_USER']) &&
			!$request->getHeader('X-Subdomain') &&
			$context->getLanguage()->getCode() === $config->get('LanguageCode') &&
			$request->getProtocol() === ($server['scheme'] ?? null) &&
			strcasecmp($host, ($server['host'] ?? '') . (isset($server['port']) ? ':' . $server['port'] : '')) === 0 &&
			!array_diff(array_keys($request->getValues()), ['action', 'page', 'useskin', 'publicfill',
				'uselang', 'format', 'formatversion', 'maxlag', 'requestid', 'errorformat', 'errorlang', 'errorsuselocal', 'origin']) &&
			!preg_match('/no-cache|no-store/i', (string)$request->getHeader('Cache-Control'));
		$registeredReplay = $interactiveFiles && $context->getUser()->isRegistered() &&
			$request->getSession()->isPersistent() && !$cookieFree;
		$replacementEnabled = $reviewed && GraphHtmlCache::replacementEnabled($config, $title);
		$key = $title->getPrefixedDBkey();
		$fileOnly = false;
		if ($existingOnly) {
			// Native admission without initializing storage or reserving a fill.
			if (!$eligible || $cookieReplay || !$reviewed) { return $defer(); }
			try {
				$store = self::openStore(false);
				$entry = self::existingReplayCandidate($store, $key, $variant, $identity,
					$store?->readExisting($key, $variant, $identity), true);
				if (!self::graphEntryAdmitted($entry, true, $title, $identity, $variant)) {
					$entry = self::replacementCandidate($store, $key, $variant, $identity, $replacementEnabled);
				}
				if (self::graphEntryAdmitted($entry, true, $title, $identity, $variant)) {
					if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
					return ['source' => 'fragment-cache'];
				}
			} catch (\Throwable $e) { self::log($e); }
			return $defer();
		}
		if (($eligible && $cookieReplay) || $registeredReplay) {
			try {
				// The redirect-chain authority checks above are not a public
				// visibility proof. Repeat the same PRIMARY guard used by
				// anonymous fragment replay before accessing any shared file.
				$public = !$registeredReplay || AnonymousCacheSafety::matchesView(
					$title, (int)$identity['revision'], (string)$identity['touched']);
				$existingStore = $public ? self::openStore(false) : null;
				$entry = self::existingReplayCandidate($existingStore, $title->getPrefixedDBkey(), $variant, $identity,
					$existingStore?->readExisting($title->getPrefixedDBkey(), $variant, $identity), true);
				if (self::graphEntryAdmitted($entry, true, $title, $identity, $variant)) {
					return self::cachedResult($entry);
				}
				$second = self::replacementCandidate($existingStore, $key, $variant, $identity, $replacementEnabled);
				if (self::graphEntryAdmitted($second, true, $title, $identity, $variant)) {
					return self::cachedResult($second);
				}
				$fileOnly = $public && $interactiveFiles;
			} catch (\Throwable $e) { self::log($e); }
			// Without the opt-in the old cookie path remains replay-only.
			// With it, this request may fill solely from a strict public file.
			$eligible = $fileOnly;
		}
		$store = null; $snapshot = null; $fill = false; $replacement = false;
		if ($eligible) {
			try {
				$store = self::store();
				$snapshot = $store->read($title->getPrefixedDBkey(), $variant, $identity);
				if ($prepared && ($prepared['_generation'] !== $snapshot['generation'] ||
					$prepared['pageid'] !== (int)$identity['pageid'] ||
					$prepared['revid'] !== (int)$identity['revision'] || $prepared['_touched'] !== $identity['touched'])) { return []; }
				$entry = self::existingReplayCandidate($store, $title->getPrefixedDBkey(), $variant, $identity, $snapshot['entry'], $reviewed);
			if (self::graphEntryAdmitted($entry, $reviewed, $title, $identity, $variant)) {
					if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
					return self::cachedResult($entry);
				}
				$second = self::replacementCandidate($store, $key, $variant, $identity, $replacementEnabled);
				if (self::graphEntryAdmitted($second, $reviewed, $title, $identity, $variant)) {
					if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
					return self::cachedResult($second);
				}
				$preserve = $reviewed && GraphFileRetention::preservesOriginal($entry, $title, $identity, 'reading', $variant);
				$replacement = $preserve && $replacementEnabled && !array_key_exists('retention', $second ?? []);
				$fill = (!$preserve || $replacement) ? $store->startFill($key) : false;
				// Another request may have finished between the first read and this lock.
				if ($fill) {
					$snapshot = $store->read($title->getPrefixedDBkey(), $variant, $identity);
					if ($prepared && $prepared['_generation'] !== $snapshot['generation']) { fclose($fill); return []; }
					$entry = self::existingReplayCandidate($store, $title->getPrefixedDBkey(), $variant, $identity, $snapshot['entry'], $reviewed);
				if (self::graphEntryAdmitted($entry, $reviewed, $title, $identity, $variant)) {
						if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
						fclose($fill);
						return self::cachedResult($entry);
					}
					$second = self::replacementCandidate($store, $key, $variant, $identity, $replacementEnabled);
					if (self::graphEntryAdmitted($second, $reviewed, $title, $identity, $variant)) {
						if ($preparation !== null) { $preparation = ['status' => 'already-valid', 'source' => 'fragment-cache']; }
						fclose($fill);
						return self::cachedResult($second);
					}
					$preserve = $reviewed && GraphFileRetention::preservesOriginal($entry, $title, $identity, 'reading', $variant);
					$replacement = $preserve && $replacementEnabled && !array_key_exists('retention', $second ?? []);
					if ($preserve && !$replacement) {
						fclose($fill);
						$fill = false;
					}
				} elseif ((!$preserve || $replacement) && ReadingHooks::$warming) {
					if ($preparation !== null) { $preparation = ['status' => 'busy', 'source' => null]; }
					return ['source' => 'busy'];
				}
				if ($preserve && !$fill && !$allowParserFallback) { return $defer(); }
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
				$result = $eligible && !$reviewed ? FileSources::read($context, $title, $page) : null;
				if ($eligible && $reviewed && (!$allowParserFallback || $interactiveFiles) && $fill) {
					$result = GraphHtmlCache::readingSource($context, $title, (int)$identity['pageid'],
						(int)$identity['revision'], (string)$identity['touched'], $interactiveFiles,
						allowRetained: !$replacement);
				}
				// Fourth level, strictly a cache-only lookup. A miss does not
				// trigger a parse or change native ParserCache admission rules.
				if (!$result && $eligible && $interactiveFiles && $fill) {
					$result = ParserCacheReadingSource::read($title, $page, $identity);
				}
			}
			// Ordinary cron must never trigger an additional parse. Only an
			// explicit targeted CLI repair may use the existing fresh API parse
			// under the replacement's existing fill lock, never retained bytes.
			$repairParse = !$result && !$allowParserFallback && $repairReplacement &&
				PHP_SAPI === 'cli' && ReadingHooks::$warming && $reviewed && $eligible &&
				$replacement && $fill && !$capturing;
			if (!$result && !$allowParserFallback && !$repairParse) { return $defer(); }
			if (!$result && $fileOnly) {
				// An opted-in browser can issue a real credential-free public GET.
				// This is only after the actual registered authority and all four
				// cache levels were checked. No server-to-server loopback, no
				// impersonation, and no private render that is immediately discarded.
				// The finally block releases the fill lock before the second GET.
				if ($fill && $registeredReplay && $requestPublicFill &&
					AnonymousCacheSafety::matchesView($title, (int)$identity['revision'], (string)$identity['touched'])) {
					return ['source' => 'public-render-required', 'title' => $title->getPrefixedText(),
						'pageid' => (int)$identity['pageid'], 'revid' => (int)$identity['revision']];
				}
				// Do not let the shared fill lock or collection flag survive into
				// a personalized fallback. A separate public producer is needed.
				if (is_resource($fill)) { fclose($fill); }
				$fill = false;
				$eligible = false;
			}
			$interactiveDerived = $interactiveFiles && isset($result['_graph_html']);
			$parserDerived = $interactiveDerived && isset($result['_graph_html']['parser_output']);
			$result ??= self::render($context, $title->getPrefixedText(), $eligible ? 'vector' : $skin,
				true, $eligible && $reviewed, FileReplayPolicy::epoch(FileReplayPolicy::forSubject(
					$config->get(FileReplayPolicy::CONFIG), $title->getPrefixedDBkey(), $identity)) !== null);
			// Only the actual ParserOutput or strictly admitted original HTML
			// may supply the historical witness. Never expose it via the API.
			$transclusions = $result['_file_transclusions'] ?? null;
			$classPublication = $result['_file_class_publication'] ?? null;
			$retained = $result['_retained_html'] ?? null;
			unset($result['_file_transclusions'], $result['_file_class_publication'], $result['_retained_html']);
			if (isset($result['html']) && is_string($result['html'])) {
				$result['html'] = StaticTooltipMarkup::enhance(self::enhancePageFormsHelp($result['html']),
					($interactiveDerived || $retained !== null) ? $config->get('LanguageCode') : null);
			}
			if (isset($result['_graph_html'])) {
				$result['_graph_html']['fragment_sha256'] = hash('sha256', $result['html']);
				if (!$reviewed || ($result['pageid'] ?? null) !== (int)$identity['pageid'] ||
					($result['revid'] ?? null) !== (int)$identity['revision'] ||
					!self::htmlProofAdmits($result['_graph_html'], $result['html'], $title, $identity, null, null, $retained)) {
					return $interactiveDerived ? self::uncachedRender($context, $title->getPrefixedText(), $skin) : $defer();
				}
			} elseif ($reviewed && (($result['pageid'] ?? null) !== (int)$identity['pageid'] ||
				($result['revid'] ?? null) !== (int)$identity['revision'] ||
				!GraphRenderCache::admits($result['_graph_cache'] ?? null, $title, (int)$identity['pageid'],
					(int)$identity['revision'], (string)$identity['touched'], GraphRenderCache::API_REASON))) {
				$result['_expires'] = 0;
			}
			$published = false;
			if ($fill && ($result['_expires'] ?? 0) > time() && ($result['html'] ?? '') !== '') {
				$fence = $reviewed ? FileSecurityFence::acquireForConfig($config) : true;
				try {
					if ($fence !== false && (!$replacement || ($retained === null &&
						GraphHtmlCache::replacementEnabled($config, $title))) && ((!$interactiveDerived && $retained === null) ||
						(AnonymousCacheSafety::matchesView($title, (int)$identity['revision'], (string)$identity['touched']) &&
							($transclusions === null || FileTransclusionWitness::stillPublic($transclusions))))) {
						$publicationIdentity = $retained === null ? $identity : $retained->identity($identity);
						$published = $store->publish($title->getPrefixedDBkey(), $variant, $publicationIdentity, $snapshot['generation'],
							$result['html'], array_diff_key($result, array_flip(['html', 'source', '_expires'])) +
							['_static_tooltips' => 1], $result['_expires'],
							$reviewed ? static function (array $entry) use ($title, $variant, $transclusions,
								$classPublication, $interactiveDerived, $parserDerived, $retained, $identity): ?array {
								if ($retained !== null) {
									$seal = $retained->seal($entry, $title, $identity, $variant);
									if ($seal === null) { throw new \RuntimeException('Retained HTML derivation lost its original authority'); }
									return $seal;
								}
								$seal = GraphFileRetention::publicationSeal($entry, 'reading', $title->getPrefixedDBkey(),
									$variant, $transclusions, $classPublication);
								if ($interactiveDerived && !$parserDerived && $transclusions !== null && $seal === null) {
									throw new \RuntimeException('Cannot preserve original public source witness');
								}
								return $seal;
							} : null,
							// A currently admitted native ParserOutput is fresh publication
							// evidence, not the lifetime of the resulting Reading file.
							// Use the existing independent V3 deadline policy; HTML-derived
							// fragments still inherit their original file deadline.
							$reviewed && $retained === null && (!$interactiveDerived || $parserDerived) &&
								FileReplayPolicy::independentDeadlineEnabled(), $replacement);
					}
				} catch (\Throwable $e) { self::log($e); }
				finally { FileSecurityFence::release($fence); }
			}
			// A failed interactive publication may indicate an intervening hard
			// invalidation or a revoked source. Do not send its uncommitted bytes.
			if ($repairParse && !$published) { return $defer(); }
			if (($interactiveDerived || $retained !== null) && !$published) {
				return $allowParserFallback ? self::uncachedRender($context, $title->getPrefixedText(), $skin) : $defer();
			}
			if ($preparation !== null) {
				$preparation = [
					'status' => $published ? 'created' : (($result['_expires'] ?? 0) <= time() || ($result['html'] ?? '') === '' ? 'not-cacheable' : 'not-stored'),
					'source' => $result['source'] ?? null
				];
			}
			unset($result['_graph_cache'], $result['_graph_html']);
			return $result;
		} finally { if (is_resource($fill)) { fclose($fill); } }
	}

	/** Safe fallback after a failed interactive public-file derivation. */
	private static function uncachedRender(IContextSource $context, string $page, string $skin): array {
		$result = self::render($context, $page, $skin);
		$result['html'] = StaticTooltipMarkup::enhance(self::enhancePageFormsHelp($result['html']));
		return $result;
	}

	/** Cold fallback: preserve ApiParse transforms without consulting SMW's ParserCache validator. */
	private static function render(IContextSource $context, string $page, string $skin, bool $forceFresh = true,
		bool $collectGraphProof = false, bool $collectSources = false): array {
		$derived = new DerivativeContext($context);
		$derived->setRequest(new DerivativeRequest($context->getRequest(), ['action' => 'parse', 'page' => $page,
			'prop' => 'text|revid', 'usearticle' => 1, 'redirects' => 1, 'useskin' => $skin,
			'uselang' => $context->getLanguage()->getCode(), 'formatversion' => 2]));
		$expires = 0;
		$outputPage = null;
		$graphProof = null;
		$graphTransclusions = null;
		$graphSeen = false;
		$graphAmbiguous = false;
		$expectedRevision = Title::newFromText($page)->getLatestRevID();
		$scope = MediaWikiServices::getInstance()->getHookContainer()->scopedRegister('ParserOutputPostCacheTransform',
			static function ($output, &$text, &$options) use (&$expires, $expectedRevision,
				$collectGraphProof, $collectSources, &$graphProof, &$graphTransclusions, &$graphSeen, &$graphAmbiguous) {
				if ($output->getCacheRevisionId() !== $expectedRevision) { return; }
				$expires = (int)wfTimestamp(TS_UNIX, $output->getCacheTime()) + $output->getCacheExpiry();
				if (!$output->isCacheable()) { $expires = 0; }
				if ($collectGraphProof) {
					$stamp = $output->getExtensionData(GraphRenderCache::DATA_KEY);
					$graphAmbiguous = $graphAmbiguous || ($graphSeen && $stamp !== $graphProof);
					if ($collectSources) {
						$sources = FileTransclusionWitness::capture($output);
						$graphTransclusions = !$graphSeen || $graphTransclusions === $sources ? $sources : null;
					}
					$graphProof = $stamp;
					$graphSeen = true;
				}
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
		$oldCollect = self::$collectGraphProof;
		self::$collectGraphProof = $collectGraphProof;
		try {
			$api = new ApiMain($derived, false, true);
			$api->execute();
			$data = $api->getResult()->getResultData(['parse'], ['Strip' => 'all']);
		} finally {
			self::$collectGraphProof = $oldCollect;
			$mainContext->setRequest($originalRequest);
			$scope = null; $outputScope = null; $parseScope = null;
		}
		$html = $data['text'] ?? '';
		if (is_array($html)) { $html = $html['*'] ?? ''; }
		$fragment = $context->getUser()->isRegistered() ? FragmentExtractor::extract($html) : FragmentExtractor::canonical($html);
		if ($outputPage) {
			$outputPage->considerCacheSettingsFinal();
			if (!$outputPage->couldBePublicCached()) { $expires = 0; }
		}
		if (preg_match('/<[^>]+\bnonce\s*=/i', $fragment)) { $expires = 0; }
		$result = ['html' => $fragment, 'title' => $data['title'] ?? $page, 'pageid' => (int)($data['pageid'] ?? 0),
			'revid' => (int)($data['revid'] ?? 0), 'source' => 'parser', '_expires' => $expires];
		if ($collectGraphProof && $graphSeen && !$graphAmbiguous) {
			$result['_graph_cache'] = $graphProof;
			$result['_file_transclusions'] = $graphTransclusions;
		}
		return $result;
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

	public static function invalidate($title, bool $indirect = false): void {
		// Keep invalidating existing files even while reads are disabled.
		try {
			$store = self::openStore(false);
			if ($indirect) {
				$store?->invalidateIndirect($title->getPrefixedDBkey());
			} else {
				$store?->invalidate($title->getPrefixedDBkey());
			}
		} catch (\Throwable $e) { self::log($e); }
	}

	public static function log(\Throwable $e): void {
		\MediaWiki\Logger\LoggerFactory::getInstance('WikidebatesReading')->warning(
			'Reading cache unavailable ({type}); normal rendering remains available.', ['type' => get_class($e)]);
	}
}
