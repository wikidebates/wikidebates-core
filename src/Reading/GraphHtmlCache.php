<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\MinervaFileCache\Hooks as FileHooks;
use MediaWiki\Extension\MinervaFileCache\ResponsePolicy;
use MediaWiki\Extension\MinervaFileCache\Store;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;

/**
 * Reviewed local HTML path, shared by Vector and Minerva. The old native
 * file paths remain vetoed. A single atomic private snapshot contains the
 * exact final HTML bytes, response headers, identity and parser witness.
 * No sidecar/readfile race, no touching pages, no stale-on-outage fallback.
 */
final class GraphHtmlCache {
	public const CONFIG = 'WikidebatesNativeGraphHtmlCacheReuse';
	public const FORMAT = 'WikidebatesReviewedGraphHTML-1';
	public const REPLACEMENT_CONFIG = 'WikidebatesNativeGraphReviewedReplacement';
	private static ?object $checking = null;
	private static ?\WeakMap $candidates = null;

	/** The exception to IsFileCacheable is strictly scoped to one check. */
	public static function checking(object $article): bool {
		return self::$checking === $article;
	}

	/**
	 * The farm's native low-level HTMLFileCache predicate is otherwise
	 * closed in reviewed mode, including before Article authorization.
	 * Permit it only for the exact Article's scoped eligibility callback.
	 */
	public static function checkingContext(object $context): bool {
		return self::$checking !== null && self::$checking->getContext() === $context;
	}

	public static function candidate(object $out): bool {
		return self::$candidates !== null && isset(self::$candidates[$out]);
	}

	/**
	 * A distinct positive pair projection must never become an ordinary
	 * strict-only HTML file as a side effect of the surrounding buffer.
	 * Retain the native candidate and public-cache veto for the isolated
	 * producer's own final proof; only forbid ordinary publication.
	 * Call BEFORE changing output metadata, including on partial failure.
	 */
	public static function reserveInterlanguageProjection(object $out): void {
		if (self::candidate($out)) {
			self::$candidates[$out]->interlanguageProjection = true;
		}
	}

	private static function supported(object $out): bool {
		return GraphRenderCache::enabled() &&
			MediaWikiServices::getInstance()->getMainConfig()->get(self::CONFIG) === true &&
			method_exists($out, 'forcePrivateCacheResponse') &&
			defined(Store::class . '::REVIEWED_PROOF_VERSION') &&
			constant(Store::class . '::REVIEWED_PROOF_VERSION') === 1 &&
			method_exists(ResponsePolicy::class, 'headersForReviewedStorage') &&
			class_exists(FileHooks::class);
	}

	/**
	 * ViewAction checks HTTP validators before Article::view starts a candidate.
	 * Close that transport path without consuming the ordinary local-cache veto.
	 * Never call enableClientCache(), even for an otherwise eligible request.
	 */
	public static function preparePrivateTransport(object $out): bool {
		if (!self::supported($out)) { return false; }
		$out->forcePrivateCacheResponse();
		return true;
	}

	/** Track the actual ParserOutput added to the selected OutputPage. */
	public static function observeOutput(object $out, object $output): void {
		if (!self::candidate($out)) { return; }
		$state = self::$candidates[$out];
		// Once opted in, a positive or otherwise foreign automatic UI
		// cannot fall back to ordinary strict publication on any failure.
		$firstForeign = false;
		if ($state->pairIsolation ?? false) {
			$foreign = in_array('ext.Interlanguage', $output->getModules(), true);
			if ($foreign) { $state->interlanguageProjection = true; }
			if ($state->pairObserved ?? false) {
				$state->pairPublication?->close();
				$state->pairPublication = null;
			} else {
				$firstForeign = $foreign && $state->pairWriter;
			}
			$state->pairObserved = true;
		}
		$proof = $output->getExtensionData(GraphRenderCache::DATA_KEY);
		$zeroLifetime = !$output->isCacheable();
		$parserRevision = $output->getCacheRevisionId();
		// MW 1.43 does not save a zero-lifetime ParserOutput into ParserCache,
		// so its cache revision may be null. Article::view establishes the
		// fetched revision on OutputPage before adding that fresh output.
		// This fallback is diagnostic only; never use it for publication.
		$matchesRevision = $parserRevision === $state->identity['revision'] ||
			($zeroLifetime && $parserRevision === null && method_exists($out, 'getRevisionId') &&
				$out->getRevisionId() === $state->identity['revision']);
		$reason = match (true) {
			// GraphRenderCache::block() explicitly zeroes the parser lifetime.
			// A failed graph proof must not masquerade as an ordinary no-cache policy.
			$proof === ['status' => 'blocked'] => 'parser-proof-blocked',
			!$matchesRevision => 'parser-revision',
			$zeroLifetime => 'parser-expiry',
			!is_array($proof) => 'parser-proof-missing',
			$state->seen && $state->stamp !== $proof => 'parser-proof-mixed',
			default => null,
		};
		if ($reason !== null) {
			// A subsequent zero-lifetime output must not conceal a previous
			// revision/proof refusal. Conversely a later refusal overrides expiry.
			if ($state->blocked !== 'parser-proof-blocked' &&
				($reason !== 'parser-expiry' || $state->blocked === null)) {
				$state->blocked = $reason;
			}
			return;
		}
		if ($firstForeign) {
			$state->pairPublication = InterlanguageHtmlPublication::begin($out, $output, $state->pairIdentity);
		}
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$base = FileReplayPolicy::forSubject($config->get(FileReplayPolicy::CONFIG), $state->page, $state->identity);
		$classCandidate = !$state->seen && $state->classExact && $base === false &&
			LiteralFileReplayReview::readBase($config) !== null;
		if (FileReplayPolicy::epoch($base) !== null || $classCandidate) {
			$sources = FileTransclusionWitness::capture($output);
			$links = FileTransclusionWitness::languageLinks($output);
			if (!FileTransclusionWitness::matchesOutputBoundary($out, $links) ||
				($state->seen && $state->languageLinks !== $links)) {
				$sources = null;
			}
			$state->languageLinks = !$state->seen ? $links : $state->languageLinks;
			$state->transclusions = !$state->seen || $state->transclusions === $sources ? $sources : null;
			if ($classCandidate) {
				$state->classPublication = LiteralArgumentFilePublication::capture($config, $out, $output,
					$state->page, $state->identity, $sources);
			}
		}
		// First class covers one actual ParserOutput only. Do not mix witnesses.
		if ($state->seen) { $state->classPublication = null; }
		$state->seen = true;
		$state->stamp = $proof;
		$expires = (int)wfTimestamp(TS_UNIX, $output->getCacheTime()) + $output->getCacheExpiry();
		$state->expires = min($state->expires, $expires);
	}

	/** Compose only the one actual selected native output, before skin/SEO. */
	public static function composeInterlanguage(object $out): void {
		if (!self::candidate($out)) { return; }
		$state = self::$candidates[$out];
		if (($state->pairPublication ?? null) !== null && !$state->pairPublication->compose()) {
			$state->pairPublication->close();
			$state->pairPublication = null;
		}
	}

	public static function completeOutput(object $out): void {
		if (self::candidate($out)) { self::$candidates[$out]->complete = true; }
	}

	/** Integrity binding within the same decoded atomic snapshot. */
	public static function proofForBody(string $body, array $stamp): array {
		return ['stamp' => $stamp, 'body_sha256' => hash('sha256', $body)];
	}

	public static function stampForEntry(array $entry): ?array {
		$proof = $entry['reviewed_proof'] ?? null;
		if (!is_array($proof) || count($proof) !== 2 || !is_array($proof['stamp'] ?? null) ||
			!is_string($proof['body_sha256'] ?? null) || !is_string($entry['body'] ?? null) ||
			!hash_equals($proof['body_sha256'], hash('sha256', $entry['body']))) {
			return null;
		}
		return $proof['stamp'];
	}

	private static function admits(?array $entry, $title, array $identity, bool $retain = true,
		?callable $consume = null): bool {
		if (!$entry || !is_int($entry['expires'] ?? null) || $entry['expires'] <= time()) {
			return false;
		}
		return is_string($entry['variant'] ?? null) &&
			GraphFileRetention::fileAdmitted($entry, self::stampForEntry($entry), $title, $identity,
				'page-view', 'html', $entry['variant'], $retain, $consume);
	}

	/** Only actual replay callers, never a strict derivation/publication source. */
	private static function existingReplayCandidate(Store $store, string $page, string $variant, array $identity, ?array $entry,
		bool $retain = true, bool $replacement = false): ?array {
		$method = $replacement ? 'readReplacementSealedCandidate' : 'readSealedCandidate';
		if ($entry !== null || !$retain || !method_exists($store, $method)) { return $entry; }
		$config = MediaWikiServices::getInstance()->getMainConfig();
		return GraphFileRetention::mayReplayCandidate($config, $page, $identity)
			? $store->$method($page, $variant, FileReplayPolicy::indirectEnabled()) : null;
	}

	/** The second slot is opt-in and deliberately excludes the distinct pair writer. */
	public static function replacementEnabled($config, \MediaWiki\Title\Title $title): bool {
		return $config->get(self::REPLACEMENT_CONFIG) === true &&
			$config->get(GraphFileRetention::CONFIG) === true && FileReplayPolicy::indirectEnabled() &&
			defined(Store::class . '::REVIEWED_REPLACEMENT_VERSION') &&
			Store::REVIEWED_REPLACEMENT_VERSION === 1 &&
			method_exists(Store::class, 'readReplacementIfPresent') &&
			method_exists(Store::class, 'readReplacementSealedCandidate') &&
			method_exists(Store::class, 'publishReplacementCandidate') &&
			($title->getNamespace() !== NS_MAIN ||
				$config->get(InterlanguageHtmlReplay::CONFIG) === false ||
				$config->get(InterlanguageHtmlPublication::CONFIG) !== true);
	}

	private static function replacementEntry(Store $store, string $page, string $variant,
		array $identity, bool $retain = true): ?array {
		return self::existingReplayCandidate($store, $page, $variant, $identity,
			$store->readReplacementIfPresent($page, $variant, $identity)['entry'], $retain, true);
	}

	/**
	 * Only if the new standard key has no candidate. The original exact
	 * file keeps its key, MAC, generation, bytes and deadline. This helper
	 * never returns a source for strict new Reading publication.
	 */
	private static function transitionEntry(Store $store, $title, string $skin, string $contract,
		?string $profile, array $identity): ?array {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$approval = GraphHtmlProfile::transitionApproval($config, $title, $skin, $contract, $profile, $identity);
		if ($approval === null || !method_exists($store, 'readSealedCandidate')) { return null; }
		$entry = $store->readSealedCandidate($title->getPrefixedDBkey(), $approval['variant'],
			FileReplayPolicy::indirectEnabled());
		return GraphHtmlProfile::transitionMatches($approval, $entry) ? $entry : null;
	}

	/** The identity is shared with the web renderer; do not normalize its types/order. */
	private static function identity($config, string $contract, string $skin,
		int $id, int $revision, string $touched): array {
		return ['format' => self::FORMAT, 'pageid' => $id,
			'revision' => $revision, 'touched' => $touched,
			'epoch' => (string)$config->get('MinervaFileCacheEpoch'), 'coreEpoch' => $config->get('CacheEpoch'),
			'contract' => $contract, 'skin' => $skin];
	}

	/** Read the same raw request dimensions at admission and publication. */
	private static function requestVariant($context, string $skin): string {
		$request = $context->getRequest();
		$config = $context->getConfig();
		return json_encode([self::FORMAT, $skin, $request->getRequestURL(),
			$request->getProtocol(), $config->get('Server'), $config->get('LanguageCode'),
			$request->getHeader('Host'), $request->getHeader('User-Agent'),
			$request->getHeader('Accept-Language'), $request->getHeader('X-Subdomain')], JSON_THROW_ON_ERROR);
	}

	/**
	 * A shared key is a stronger promise than an exact key. Recheck the
	 * effective renderer and request envelope at publication, after hooks
	 * have run. Never re-key a response whose initial profile changed.
	 */
	private static function sameProfile($context, $out, $title, string $skin,
		string $contract, string $exact, string $profile, array $identity): bool {
		$request = $context->getRequest();
		$config = $context->getConfig();
		return $context->getOutput() === $out &&
			$context->getTitle()->equals($title) &&
			$context->getSkin()->getSkinName() === $skin &&
			!$context->getUser()->isRegistered() && !$request->getSession()->isPersistent() &&
			empty($_SERVER['REMOTE_USER']) && empty($_SERVER['PHP_AUTH_USER']) &&
			!$request->getHeader('Authorization') && !$request->getHeader('Cookie') &&
			$request->getMethod() === 'GET' &&
			GraphReadReview::configuredContract($config->get('LanguageCode')) === $contract &&
			self::requestVariant($context, $skin) === $exact &&
			GraphHtmlProfile::forRequest($context, $title, $skin, $contract, $exact, $identity) === $profile;
	}

	/** Exact variant for the canonical, cookie-free HTTP prewarm request. */
	public static function prewarmVariant(string $url, string $server, string $language,
		string $skin, string $userAgent): ?string {
		if (!in_array($skin, ['vector', 'vector-2022', 'minerva'], true) ||
			!VectorCacheEligibility::reviewedSameOrigin($server, $url)) {
			return null;
		}
		$parts = parse_url($url);
		$uri = $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
		$host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
		return json_encode([self::FORMAT, $skin, $uri, $parts['scheme'], $server, $language,
			$host, $userAgent, $language, false], JSON_THROW_ON_ERROR);
	}

	/** Canonical public HTML candidates, not an admission or a file read. */
	public static function interlanguageReadingSources($config, \MediaWiki\Title\Title $title, array $reading): array {
		if (!self::supported(\MediaWiki\Context\RequestContext::getMain()->getOutput()) ||
			!$config->get('UseFileCache') || !$config->get('MinervaFileCacheDirectory') ||
			$title->getNamespace() !== NS_MAIN || $reading['sourceEpoch'] !== (string)$config->get('MinervaFileCacheEpoch') ||
			$reading['coreEpoch'] !== $config->get('CacheEpoch')) { return []; }
		$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
		if ($contract === null || $reading['graphContract'] !== $contract) { return []; }
		$variants = [[(string)$config->get('DefaultSkin'), VectorCacheEligibility::REVIEWED_DESKTOP_UA]];
		if ($config->get('MinervaFileCacheEnabled') && class_exists(\MediaWiki\Extension\MinervaFileCache\Prewarm::class)) {
			foreach (GraphHtmlProfile::mobileDevices($config, ['android', 'iphone']) as $device) {
				$variants[] = ['minerva', \MediaWiki\Extension\MinervaFileCache\Prewarm::userAgent($device)];
			}
		}
		$url = $title->getFullURL();
		$sources = [];
		foreach ($variants as [$skin, $ua]) {
			$identity = self::identity($config, $contract, $skin, $reading['pageid'], $reading['revision'], $reading['touched']);
			$exact = self::prewarmVariant($url, (string)$config->get('Server'), $config->get('LanguageCode'), $skin, $ua);
			if ($exact === null) { continue; }
			$profile = GraphHtmlProfile::forPrewarm($config, $title, $skin, $contract, $exact, $identity);
			if ((GraphHtmlProfile::standardRequired($config, $skin) && $profile === null) ||
				!InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile)) { continue; }
			$variant = InterlanguageHtmlReplay::variant($profile ?? $exact);
			$sources[$variant] = array_replace($identity, ['format' => InterlanguageHtmlEnvelope::FORMAT]);
		}
		return $sources;
	}

	/**
	 * Background scheduling only. A matching private file can avoid a
	 * redundant GET; this never emits HTML, admits a visitor, manufactures
	 * a parser witness, or relaxes any of tryView's HTTP eligibility checks.
	 * A missing variant, stale graph, changed permissions, or unsupported
	 * storage format is a miss. The caller may use the normal HTTP path.
	 */
	public static function prewarmLocalHit(\MediaWiki\Title\Title $title, int $id,
		int $revision, string $touched, string $skin, string $url, string $userAgent): bool {
		if (self::prewarmInterlanguageHit($title, $id, $revision, $touched, $skin, $url, $userAgent)) {
			return true;
		}
		$entry = self::prewarmEntry($title, $id, $revision, $touched, $skin, $url, $userAgent);
		if ($entry === null) { return false; }
		$config = MediaWikiServices::getInstance()->getMainConfig();
		// Mirror the native writer's ordinary eligibility. A strict-only
		// predecessor must not tell maintenance to skip a required fill.
		return $title->getNamespace() !== NS_MAIN ||
			$config->get(InterlanguageHtmlReplay::CONFIG) === false ||
			$config->get(InterlanguageHtmlPublication::CONFIG) !== true ||
			($entry['retention']['version'] ?? null) === 3;
	}

	/**
	 * Canonical background admission of the distinct pair format. Return
	 * only a boolean; never pass foreign-bearing HTML through the ordinary
	 * prewarmEntry or Reading source contracts. No synthetic HTTP request,
	 * file initialization, extraction, rendering, publication or output.
	 */
	private static function prewarmInterlanguageHit(\MediaWiki\Title\Title $title, int $id,
		int $revision, string $touched, string $skin, string $url, string $userAgent): bool {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			if ($config->get(InterlanguageHtmlReplay::CONFIG) === false ||
				$title->getNamespace() !== NS_MAIN || !$config->get('UseFileCache') ||
				!self::supported(\MediaWiki\Context\RequestContext::getMain()->getOutput()) ||
				!$config->get('MinervaFileCacheDirectory') ||
				($skin === 'minerva' ? !$config->get('MinervaFileCacheEnabled') :
					$skin !== $config->get('DefaultSkin')) ||
				$title->getFullURL() !== $url) {
				return false;
			}
			$language = $config->get('LanguageCode');
			$contract = GraphReadReview::configuredContract($language);
			$exact = self::prewarmVariant($url, (string)$config->get('Server'), $language, $skin, $userAgent);
			if ($contract === null || $exact === null ||
				!AnonymousCacheSafety::matchesView($title, $revision, $touched)) { return false; }
			$identity = self::identity($config, $contract, $skin, $id, $revision, $touched);
			$profile = GraphHtmlProfile::forPrewarm($config, $title, $skin, $contract, $exact, $identity);
			if ((GraphHtmlProfile::standardRequired($config, $skin) && $profile === null) ||
				!InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile)) { return false; }
			$pairIdentity = array_replace($identity, ['format' => InterlanguageHtmlEnvelope::FORMAT]);
			$variant = InterlanguageHtmlReplay::variant($profile ?? $exact);
			$profileReady = static fn(): bool =>
				InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile) &&
				(!GraphHtmlProfile::standardRequired($config, $skin) || $profile !== null) &&
				GraphHtmlProfile::forPrewarm($config, $title, $skin, $contract, $exact, $identity) === $profile;
			// The actual shared reader authenticates both sources and
			// generations. A successful no-op under its final lock is
			// sufficient scheduling evidence, not authority to serve later.
			return InterlanguageHtmlReplay::consume(FileHooks::store($config), $title,
				$pairIdentity, $variant, static function (array $entry): void {}, null, $profileReady);
		} catch (\Throwable $error) { return false; }
	}

	private static function prewarmEntry(\MediaWiki\Title\Title $title, int $id,
		int $revision, string $touched, string $skin, string $url, string $userAgent,
		bool $allowExactSource = false, bool $canonicalOnly = false): ?array {
		try {
			$services = MediaWikiServices::getInstance();
			$config = $services->getMainConfig();
			if (!self::supported(\MediaWiki\Context\RequestContext::getMain()->getOutput()) ||
				!$config->get('MinervaFileCacheDirectory') ||
				($skin === 'minerva' && !$config->get('MinervaFileCacheEnabled')) ||
				($skin !== 'minerva' && $skin !== $config->get('DefaultSkin'))) {
				return null;
			}
			$language = $config->get('LanguageCode');
			$contract = GraphReadReview::configuredContract($language);
			$variant = self::prewarmVariant($url, (string)$config->get('Server'), $language, $skin, $userAgent);
			if ($contract === null || $variant === null || $title->getFullURL() !== $url) {
				return null;
			}
			$identity = self::identity($config, $contract, $skin, $id, $revision, $touched);
			$profile = GraphHtmlProfile::forPrewarm($config, $title, $skin, $contract, $variant, $identity);
			if (GraphHtmlProfile::standardRequired($config, $skin) && $profile === null) {
				return null;
			}
			// Only separately approved original V3 transition sources can
			// acknowledge the new profile. Strict Reading remains independent.
			$variants = $profile === null ? [$variant] :
				($allowExactSource && !$canonicalOnly ? [$profile, $variant] : [$profile]);
			$store = FileHooks::store($config);
			foreach ($variants as $lookup) {
				$entry = self::existingReplayCandidate($store, $title->getPrefixedDBkey(), $lookup, $identity,
					$store->readIfPresent($title->getPrefixedDBkey(), $lookup, $identity)['entry'], !$allowExactSource);
				if (!$allowExactSource && $profile !== null && $entry === null) {
					$entry = self::transitionEntry($store, $title, $skin, $contract, $profile, $identity);
					if ($entry !== null && self::admits($entry, $title, $identity)) {
						return $entry;
					}
				}
				// A retained file may satisfy its own prewarm, but a new
				// Reading fragment still needs a strictly current source.
				if (($entry['variant'] ?? null) === $lookup &&
					self::admits($entry, $title, $identity, !$allowExactSource)) {
					return $entry;
				}
				if (self::replacementEnabled($config, $title)) {
					$entry = self::replacementEntry($store, $title->getPrefixedDBkey(), $lookup,
						$identity, !$allowExactSource);
					if (($entry['variant'] ?? null) === $lookup &&
						self::admits($entry, $title, $identity, !$allowExactSource)) {
						return $entry;
					}
				}
			}
			return null;
		} catch (\Throwable $error) {
			return null;
		}
	}

	/**
	 * Public fragment source, strict or independently reviewed durable.
	 * Preserve the original page-view witness, never invent a fresh stamp.
	 * Interactive callers must explicitly opt in; no personalized variant.
	 */
	public static function readingSource(\MediaWiki\Context\IContextSource $context,
		\MediaWiki\Title\Title $title, int $id, int $revision, string $touched, bool $interactive = false,
		bool $allowRetained = true): ?array {
		try {
			$config = $context->getConfig();
			$request = $context->getRequest();
			$server = parse_url($config->get('Server'));
			$host = ($server['host'] ?? '') . (isset($server['port']) ? ':' . $server['port'] : '');
			if ((!ReadingHooks::$warming && (!$interactive ||
				$config->get(FragmentService::SHARED_CONFIG) !== true ||
				$request->getMethod() !== 'GET' || $request->getVal('action') !== 'wikidebatesreading')) ||
				!$config->get('UseFileCache') || $title->getNamespace() !== NS_MAIN ||
				$context->getLanguage()->getCode() !== $config->get('LanguageCode') ||
				$request->getProtocol() !== ($server['scheme'] ?? null) ||
				($request->getHeader('Host') && strcasecmp($request->getHeader('Host'), $host) !== 0) ||
				$request->getHeader('X-Subdomain')) {
				return null;
			}
			$variants = [
				[(string)$config->get('DefaultSkin'), VectorCacheEligibility::REVIEWED_DESKTOP_UA]
			];
			if (class_exists(\MediaWiki\Extension\MinervaFileCache\Prewarm::class)) {
				foreach (GraphHtmlProfile::mobileDevices($config, ['android', 'iphone']) as $device) {
					$variants[] = ['minerva', \MediaWiki\Extension\MinervaFileCache\Prewarm::userAgent($device)];
				}
			}
			$url = $title->getFullURL();
			foreach ($variants as [$skin, $ua]) {
				$entry = null;
				$retained = null;
				// Use the very same canonical/approved-predecessor selection
				// as ordinary durable HTML replay. This grants no new profile
				// approval and does not change the original source deadline.
				// A replacement fragment requires fresh strict evidence, even if a
				// durable HTML replay is also admissible in the same variant.
				if ($allowRetained && $config->get(FragmentService::SHARED_CONFIG) === true &&
					RetainedHtmlReadingSource::enabled()) {
					$candidate = self::prewarmEntry($title, $id, $revision, $touched, $skin, $url, $ua);
					$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
					if ($candidate !== null && $contract !== null) {
						$retained = RetainedHtmlReadingSource::capture($title, $candidate,
							self::identity($config, $contract, $skin, $id, $revision, $touched));
						if ($retained !== null) { $entry = $candidate; }
					}
				}
				$entry ??= self::prewarmEntry($title, $id, $revision, $touched, $skin, $url, $ua, true, $interactive);
				if ($entry === null) { continue; }
				$html = FragmentExtractor::fromReviewedPage($entry['body']);
				// The interactive path must not run a pending source renderer
				// in the requesting user's context. Already rendered public
				// markup is sufficient; otherwise try the next source.
				if ($html === '' || (($interactive || $retained !== null) &&
					str_contains($html, 'data-pf-info-pending'))) { continue; }
				if ($retained !== null) {
					return ['html' => $html, 'title' => $title->getPrefixedText(), 'pageid' => $id,
						'revid' => $revision, 'source' => $skin === 'minerva' ? 'minerva-file' : 'vector-file',
						'_expires' => $entry['expires'], '_graph_html' => $retained->proof(),
						'_file_transclusions' => $retained->sources(), '_retained_html' => $retained];
				}
				$sourceDeadline = FileReplayPolicy::sourceDeadline($entry);
				if ($sourceDeadline === null || $sourceDeadline <= time()) { continue; }
				$proof = [
					'stamp' => self::stampForEntry($entry),
					'source_sha256' => $entry['reviewed_proof']['body_sha256'],
					'expires' => $sourceDeadline
				];
				$exact = self::prewarmVariant($url, (string)$config->get('Server'),
					$config->get('LanguageCode'), $skin, $ua);
				if ($exact === null) { continue; }
				if ($entry['variant'] !== $exact) {
					// Only the approved shared key or the canonical exact key
					// can come from prewarmEntry. Retain the former's approval
					// in the fragment proof; never export the raw key or UA.
					$proof['profile'] = ['skin' => $skin, 'variant_sha256' => hash('sha256', $entry['variant'])];
				}
				return ['html' => $html, 'title' => $title->getPrefixedText(), 'pageid' => $id,
					'revid' => $revision, 'source' => $skin === 'minerva' ? 'minerva-file' : 'vector-file',
					'_expires' => $sourceDeadline, '_graph_html' => $proof,
					'_file_transclusions' => ($entry['retention']['version'] ?? null) === 3 ?
						$entry['retention']['transclusions'] : null,
					'_file_class_publication' => LiteralArgumentFilePublication::fromStrictHtml(
						$config, $title, $entry, $proof, $exact)];
			}
		} catch (\Throwable $error) {
			FragmentService::log($error);
		}
		return null;
	}

	/**
	 * Native chronology is transport state, not reusable HTML, but only
	 * discard its exact proven header from the in-memory storage input.
	 * The actual HTTP response is unchanged. All unknown or additional
	 * cookies still reach ResponsePolicy and are rejected.
	 */
	private static function storageHeaderLines(string $html, array $lines, $context): array {
		if (!method_exists(\MediaWiki\MediaWikiEntryPoint::class, 'nativeChronologyResponseHeader')) {
			return $lines;
		}
		$out = $context->getOutput();
		$native = \MediaWiki\MediaWikiEntryPoint::nativeChronologyResponseHeader($out);
		if ($native === null) { return $lines; }
		$cookies = array_values(array_filter($lines,
			static fn(string $line): bool => preg_match('/\ASet-Cookie\s*:/iD', $line) === 1));
		if ($cookies !== [$native] ||
			!preg_match('/\AcpPosIndex=[1-9][0-9]{0,18}(?:@|%40)[1-9][0-9]{0,18}(?:#|%23)([a-f0-9]{32});/D',
				trim(substr($native, strpos($native, ':') + 1)), $match) ||
			$context->getRequest()->getHeader('Cookie') || $context->getUser()->isRegistered() ||
			$context->getRequest()->getSession()->isPersistent() ||
			in_array('cpPosIndex', $out->getCacheVaryCookies(), true)) {
			return $lines;
		}
		$services = MediaWikiServices::getInstance();
		$factory = $services->getDBLoadBalancerFactory();
		$lb = $services->getDBLoadBalancer();
		// Reject unknown factory implementations and configured external
		// clusters, including ones not yet used by this request.
		if (get_class($factory) !== \Wikimedia\Rdbms\LBFactorySimple::class ||
			$factory->getAllExternalLBs() !== [] ||
			$lb->getServerCount() !== 1 || $lb->hasStreamingReplicaServers() ||
			$factory->hasStreamingReplicaServers()) {
			return $lines;
		}
		// Never retain the per-client marker in the reusable representation.
		if (stripos($html, $match[1]) !== false) { return $lines; }
		$filtered = array_values(array_filter($lines, static fn(string $line): bool => $line !== $native));
		foreach ($filtered as $line) {
			if (stripos($line, $match[1]) !== false) { return $lines; }
		}
		return $filtered;
	}

	private static function diagnostic($context, string $state): void {
		if (!headers_sent() && $context->getConfig()->get('MinervaFileCacheDebugHeaders')) {
			header('X-Wikidebates-Graph-HTML-Cache: ' . $state);
		}
	}

	private static function bypass($context, string $reason): bool {
		// Diagnostics contain fixed policy identifiers, not titles, graph data,
		// header values, exception messages or other visitor information.
		self::diagnostic($context, 'BYPASS; reason=' . $reason);
		return false;
	}

	/** Both snapshots must use the same exact admission before retention. */
	private static function ordinaryCandidateOutcome(?array $entry, string $lookup, bool $pairIsolation,
		callable $replay, callable $preserve): string {
		// Strict-only files cannot shadow an opted-in positive pair writer.
		if ($pairIsolation && ($entry['retention']['version'] ?? null) !== 3) { return 'miss'; }
		if (($entry['variant'] ?? null) === $lookup && $replay($entry)) { return 'hit'; }
		return $preserve($entry, $lookup) ? 'retained' : 'miss';
	}

	/**
	 * Never repurpose a protected original. Only a canonical protected
	 * original can lead to the bounded second slot; a profile predecessor
	 * is not a storage key for new publication. An already admitted second
	 * candidate can be replayed independently of the original.
	 */
	private static function replacementOutcome(Store $store, string $page, string $variant, array $identity,
		string $primary, bool $canonicalOriginal, bool $enabled, callable $replay, callable $preserve): string {
		if ($primary === 'hit' || !$enabled) { return $primary; }
		$entry = self::replacementEntry($store, $page, $variant, $identity);
		$second = self::ordinaryCandidateOutcome($entry, $variant, false, $replay, $preserve);
		return self::afterReplacementLookup($primary, $canonicalOriginal, $second, $entry);
	}

	private static function afterReplacementLookup(string $primary, bool $canonicalOriginal,
		string $second, ?array $entry): string {
		if ($second === 'hit') { return 'hit'; }
		// Match Store's conservative protection of a live sealed second
		// slot even when current policy cannot authenticate/admit it.
		if ($primary === 'retained' && $second === 'miss' &&
			!array_key_exists('retention', $entry ?? [])) {
			// A refused profile predecessor has a different physical key.
			// Keep it untouched, but allow a fresh ordinary canonical fill.
			// tryView rereads the canonical key under its fill lock before
			// choosing either writer; it never writes to the predecessor.
			return $canonicalOriginal ? 'replacement' : 'miss';
		}
		return $primary;
	}

	/**
	 * Called only by the two reviewed farm Article file-cache boundaries.
	 * The ordinary read authorization and current-revision check have
	 * already run. The caller's eligibility callback still runs all its
	 * original extension vetoes, with the single scoped exception above.
	 */
	public static function tryView($article, callable $ordinaryEligibility): bool {
		$context = $article->getContext();
		$out = $context->getOutput();
		$fill = false;
		$emissionStarted = false;
		try {
			if (!self::supported($out) || headers_sent()) { return false; }
			// A diagnostic MISS must mean a published file, not just an
			// attempted render. Prewarm must never count a veto as a fill.
			self::diagnostic($context, 'BYPASS; reason=not-stored');
			$config = $context->getConfig();
			$request = $context->getRequest();
			$user = $context->getUser();
			$title = $article->getTitle();
			$skin = $context->getSkin()->getSkinName();
			if (!$config->get('UseFileCache') || !$config->get('MinervaFileCacheDirectory') ||
				!in_array($skin, ['vector', 'vector-2022', 'minerva'], true) ||
				($skin === 'minerva' && !$config->get('MinervaFileCacheEnabled'))) {
				return self::bypass($context, 'configuration');
			}
			if ($request->getMethod() !== 'GET') {
				return self::bypass($context, 'method');
			}
			if ($user->isRegistered() || $request->getSession()->isPersistent() ||
				!empty($_SERVER['REMOTE_USER']) || !empty($_SERVER['PHP_AUTH_USER']) ||
				$request->getHeader('Authorization')) {
				return self::bypass($context, 'session');
			}
			if ($request->getHeader('Cookie') || $request->getHeader('Range') ||
				$request->getHeader('X-Requested-With') ||
				preg_match('/no-cache|no-store/i', (string)$request->getHeader('Cache-Control'))) {
				return self::bypass($context, 'request-headers');
			}
			if (array_diff(array_keys($request->getValues()), ['title', 'curid', 'action']) ||
				$request->getVal('action', 'view') !== 'view') {
				return self::bypass($context, 'query');
			}
			if ($context->getLanguage()->getCode() !== $config->get('LanguageCode')) {
				return self::bypass($context, 'language');
			}
			if (!$title->canExist() || $title->isExternal() || !$title->exists() || $title->isRedirect() ||
				$article->getRedirectedFrom() || !$context->getTitle()->equals($title) ||
				MediaWikiServices::getInstance()->getTalkPageNotificationManager()->userHasNewMessages($user)) {
				return self::bypass($context, 'page');
			}
			// Keep every other extension's cache veto; never globally remove
			// the legacy-file guard. No ordinary file IO in this callback.
			$previous = self::$checking;
			self::$checking = $article;
			try {
				if (!$ordinaryEligibility()) { return self::bypass($context, 'extension-veto'); }
			} finally { self::$checking = $previous; }

			$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
			if ($contract === null) { return self::bypass($context, 'contract'); }
			$page = $article->getPage();
			$identity = self::identity($config, $contract, $skin, (int)$page->getId(),
				(int)$page->getLatest(), (string)$page->getTouched());
			// Keep the full exact variant unless a separate, bounded profile
			// review explicitly approves these request dimensions.
			// Gzip is negotiated after replay of the plaintext bytes.
			$exact = self::requestVariant($context, $skin);
			$profile = GraphHtmlProfile::forRequest($context, $title, $skin, $contract, $exact, $identity);
			if (GraphHtmlProfile::standardRequired($config, $skin) && $profile === null) {
				return self::bypass($context, $skin === 'minerva' ? 'mobile-profile' : 'vector-profile');
			}
			$variant = $profile ?? $exact;
			$key = $title->getPrefixedDBkey();
			$store = FileHooks::store($config);
			$pairBoundary = $title->getNamespace() === NS_MAIN &&
				$config->get(InterlanguageHtmlReplay::CONFIG) !== false;
			$pairReader = $pairBoundary && InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile);
			$pairIsolation = $pairBoundary && $config->get(InterlanguageHtmlPublication::CONFIG) === true;
			$pairWriter = $pairReader && $pairIsolation && InterlanguageHtmlPublication::enabled($config) &&
				method_exists($store, 'publishInterlanguageCandidate');
			$pairIdentity = $pairReader ? array_replace($identity, ['format' => InterlanguageHtmlEnvelope::FORMAT]) : null;
			$pairVariant = $pairReader ? InterlanguageHtmlReplay::variant($variant) : null;
			// Reuse only the actual selected native profile. Never alias an
			// exact predecessor, downgrade a required standard profile,
			// or publish foreign bytes in an ordinary format on refusal.
			if ($pairReader && $out->couldBePublicCached()) {
				// The writer and reader use the identical distinct variant.
				// Final readiness check is local only. Never invoke a SQL
				// predicate or a Store operation under the generation lock.
				$ready = static fn(): bool => !headers_sent() && $out->couldBePublicCached() &&
					$out->getRedirect() === '' && $context->getOutput() === $out &&
					$context->getTitle()->equals($title) && $context->getSkin()->getSkinName() === $skin &&
					self::requestVariant($context, $skin) === $exact &&
					InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile);
				// Full profile revalidation may consult native services; do
				// it before acquiring the short final Store generation lock.
				$profileReady = $profile === null ? null : static fn(): bool =>
					InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile) &&
					self::sameProfile($context, $out, $title, $skin, $contract, $exact, $profile, $identity);
				$hit = InterlanguageHtmlReplay::consume($store, $title, $pairIdentity, $pairVariant,
					static function (array $entry) use ($out, $context, &$emissionStarted): void {
						$emissionStarted = true;
						$out->forcePrivateCacheResponse();
						foreach ($entry['headers'] as $name => $values) {
							foreach ($values as $i => $value) { header($name . ': ' . $value, $i === 0); }
						}
						header_remove('ETag');
						header_remove('Last-Modified');
						header('Cache-Control: private, no-store, max-age=0');
						header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
						// Distinct storage/provenance diagnostic. A response
						// alone does not establish durable joint coverage.
						self::diagnostic($context, 'HIT; source=interlanguage');
						$out->disable();
						echo $entry['body'];
					}, $ready, $profileReady);
				if ($hit) { return true; }
			}
			$snapshot = $store->readIfPresent($key, $variant, $identity);
			$entry = self::existingReplayCandidate($store, $key, $variant, $identity, $snapshot['entry']);
			$lookup = $variant;
			if ($entry === null && $profile !== null) {
				$entry = self::transitionEntry($store, $title, $skin, $contract, $profile, $identity);
				$lookup = $entry['variant'] ?? $variant;
			}
			// The same live admission and handoff must run on either snapshot.
			$replay = static function (array $entry) use ($title, $identity, $out, $context, &$emissionStarted): bool {
				return self::admits($entry, $title, $identity, true, static function () use (
					$entry, $out, $context, &$emissionStarted
				): void {
					// Keep the same live security lease until the ordinary
					// response is handed off; never retry after emission starts.
					$emissionStarted = true;
					$out->forcePrivateCacheResponse();
					foreach ($entry['headers'] as $name => $values) {
						foreach ($values as $i => $value) { header($name . ': ' . $value, $i === 0); }
					}
					header_remove('ETag');
					header_remove('Last-Modified');
					header('Cache-Control: private, no-store, max-age=0');
					header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
					self::diagnostic($context, 'HIT');
					$out->disable();
					echo $entry['body'];
				});
			};
			$preserve = static fn(?array $entry, string $lookup): bool =>
				GraphFileRetention::preservesOriginal($entry, $title, $identity, 'html', $lookup);
			$replacementEnabled = self::replacementEnabled($config, $title);
			$outcome = self::ordinaryCandidateOutcome($entry, $lookup, $pairIsolation, $replay, $preserve);
			$outcome = self::replacementOutcome($store, $key, $variant, $identity, $outcome,
				$lookup === $variant, $replacementEnabled, $replay, $preserve);
			if ($outcome === 'hit') { return true; }
			if ($outcome === 'retained') { return self::bypass($context, 'retained-file'); }
			if (!$snapshot['fresh']) {
				$fill = $store->startFill($key);
				if (!$fill) { return self::bypass($context, 'busy'); }
				// Another filler may have published while we acquired its lock.
				// Re-evaluate the exact new snapshot; don't serve stale bytes.
				$snapshot = $store->read($key, $variant, $identity) + ['fresh' => false];
				$entry = self::existingReplayCandidate($store, $key, $variant, $identity, $snapshot['entry']);
				$outcome = self::ordinaryCandidateOutcome($entry, $variant, $pairIsolation, $replay, $preserve);
				$outcome = self::replacementOutcome($store, $key, $variant, $identity, $outcome,
					true, $replacementEnabled, $replay, $preserve);
				if ($outcome === 'hit') { return true; }
				if ($outcome === 'retained') { return self::bypass($context, 'retained-file'); }
			}
			$replacement = $outcome === 'replacement';
			$state = (object)['page' => $key, 'identity' => $identity, 'seen' => false, 'stamp' => null,
				'expires' => PHP_INT_MAX, 'complete' => false, 'blocked' => null, 'partial' => false,
				'transclusions' => null, 'languageLinks' => null,
				'classExact' => $profile === null, 'classPublication' => null,
				'pairIsolation' => $pairIsolation, 'pairWriter' => $pairWriter,
				'pairIdentity' => $pairIdentity, 'pairPublication' => null];
			self::$candidates ??= new \WeakMap();
			self::$candidates[$out] = $state;
			$out->forcePrivateCacheResponse();
			$capturedFill = $fill;
			$started = ob_start(static function ($html, $phase) use (
				$out, $context, $title, $identity, $state, $skin, $store, $key, $variant, $snapshot, $capturedFill,
				$profile, $exact, $contract, $pairVariant, $replacement
			) {
				try {
					if (!($phase & PHP_OUTPUT_HANDLER_FINAL)) {
						$state->partial = true;
						return $html;
					}
					$reason = match (true) {
						(bool)($phase & PHP_OUTPUT_HANDLER_CLEAN) => 'buffer-cleaned',
						$state->partial => 'buffer-partial',
						$state->blocked === 'parser-expiry' && !$state->complete => 'output-incomplete',
						$state->blocked !== null => $state->blocked,
						!$state->complete => 'output-incomplete',
						!$state->seen => 'parser-output-missing',
						// A cacheable output whose deadline elapsed is a retry, not an explicit no-cache policy.
						$state->expires <= time() => 'parser-deadline-elapsed',
						headers_sent() => 'headers-sent',
						http_response_code() !== 200 => 'http-status',
						$out->getRedirect() !== '' => 'redirect',
						!$out->couldBePublicCached() => 'not-public',
						($state->interlanguageProjection ?? false) &&
							$state->pairPublication === null => 'interlanguage-projection',
						default => null,
					};
					if ($reason !== null) {
						self::bypass($context, $reason);
						return $html;
					}
					if ($profile !== null &&
						!self::sameProfile($context, $out, $title, $skin, $contract, $exact, $profile, $identity)) {
						self::bypass($context, 'profile-changed');
						return $html;
					}
					$headers = ResponsePolicy::headersForReviewedStorage($html,
						self::storageHeaderLines($html, headers_list(), $context), $skin, $reason);
					if ($headers === null) {
						// Only bounded policy identifiers can leave the renderer.
						$reason = in_array($reason, ['html', 'nonce', 'cache-control', 'vary',
							'csp-nonce', 'transport', 'content-type', 'header-set-cookie',
							'header-x-response-substitute', 'header-x-database-lagged'], true)
							? $reason : 'response-header';
						self::bypass($context, $reason);
						return $html;
					}
					if ($state->interlanguageProjection ?? false) {
						$publication = $state->pairPublication;
						// No fallback to ordinary publication even on a late
						// transport, seal, identity or generation refusal.
						if ($publication !== null &&
							InterlanguageHtmlReplay::profileAllowed($context->getConfig(), $skin, $profile) &&
							$context->getOutput() === $out && $context->getTitle()->equals($title) &&
							$context->getSkin()->getSkinName() === $skin &&
							self::requestVariant($context, $skin) === $exact &&
							$publication->publish($store, $key, $pairVariant, $snapshot, $html, $headers)) {
							self::diagnostic($context, 'MISS; source=interlanguage');
						} else {
							self::bypass($context, 'interlanguage-publication');
						}
						return $html;
					}
					if (!GraphRenderCache::admits($state->stamp, $title,
						$identity['pageid'], $identity['revision'], $identity['touched'], 'page-view')) {
						self::bypass($context, 'graph-proof');
						return $html;
					}
					$args = [$key, $variant, $identity, $snapshot['generation'], $html, $headers,
						$state->expires, $snapshot['fresh'], self::proofForBody($html, $state->stamp)];
					// Older Farm stores remain compatible and publish strict-only
					// entries. Seal only here, after the strict render proof.
					if (defined(Store::class . '::RETENTION_SEAL_VERSION') &&
						constant(Store::class . '::RETENTION_SEAL_VERSION') === 1) {
						$classPublication = $state->classPublication;
						if ($state->transclusions !== null &&
							!FileTransclusionWitness::matchesOutputBoundary($out, $state->languageLinks)) {
							$state->transclusions = null;
							$classPublication = null;
						}
						if ($classPublication !== null && !$classPublication->matchesFinalOutput($out)) {
							$classPublication = null;
						}
						$args[] = static fn(array $entry): ?array =>
							GraphFileRetention::publicationSeal($entry, 'html', $key, $variant,
								$state->transclusions, $classPublication);
						if (defined(Store::class . '::INDEPENDENT_DEADLINE_VERSION') &&
							constant(Store::class . '::INDEPENDENT_DEADLINE_VERSION') === 1) {
							$args[] = FileReplayPolicy::independentDeadlineEnabled();
						}
					}
					$fence = FileSecurityFence::acquireForConfig($context->getConfig());
					if ($fence === false) {
						self::bypass($context, 'security-fence');
						return $html;
					}
					try {
						// No second-slot publication on revocation of the explicit
						// review or without the same strict proof and security fence.
						if ($replacement && !self::replacementEnabled($context->getConfig(), $title)) {
							self::bypass($context, 'retained-file');
							return $html;
						}
						if ($replacement) {
							// The separate writer cannot initialize a generation.
							array_splice($args, 7, 1);
						}
						$stored = $replacement ? $store->publishReplacementCandidate(...$args) : $store->publish(...$args);
						if ($stored) {
							self::diagnostic($context, 'MISS');
						} else {
							self::bypass($context, 'not-stored');
						}
					} finally { FileSecurityFence::release($fence); }
				} catch (\Throwable $error) {
					self::diagnostic($context, 'BYPASS; reason=storage-error');
					FragmentService::log($error);
				} finally {
					if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
						$state->pairPublication?->close();
						unset(self::$candidates[$out]);
						if (is_resource($capturedFill)) { fclose($capturedFill); }
					}
				}
				return $html;
			});
			if (!$started) {
				unset(self::$candidates[$out]);
				return self::bypass($context, 'buffer-unavailable');
			}
			$fill = false; // ownership transferred to the final buffer
		} catch (\Throwable $error) {
			// Once any output mutation starts, do not report a miss and
			// render another response after the attempted handoff.
			if ($emissionStarted) { throw $error; }
			if (self::candidate($out)) { unset(self::$candidates[$out]); }
			FragmentService::log($error);
			self::bypass($context, 'storage-error');
		} finally {
			if (is_resource($fill)) { fclose($fill); }
		}
		return false;
	}
}
