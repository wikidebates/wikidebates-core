<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\MinervaFileCache\Hooks as FileHooks;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Independent positive-pair Reading files. HIT does not open the HTML Store,
 * parse or enhance markup. Actual serialization is a trusted native API
 * callback; it prepares private bytes, which only the final CAS may hand off.
 */
final class InterlanguageReadingReplay {
	public const CONFIG = 'WikidebatesInterlanguageReadingReplay';

	public static function enabled($config): bool {
		$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
		return $epoch !== null && $config->get(self::CONFIG) === $epoch &&
			defined(\MediaWiki\Api\ApiMain::class . '::WIKIDEBATES_READING_HANDOFF_VERSION') &&
			constant(\MediaWiki\Api\ApiMain::class . '::WIKIDEBATES_READING_HANDOFF_VERSION') === 1 &&
			$config->get('WikidebatesReadingFragments') === true &&
			$config->get(FragmentService::SHARED_CONFIG) === true &&
			InterlanguageHtmlReplay::durableEnabled($config);
	}

	/** Only canonical public, cookie-free native JSON API reads in this increment. */
	private static function requestIdentity(IContextSource $context, Title $title): ?array {
		$config = $context->getConfig();
		$request = $context->getRequest();
		$server = parse_url($config->get('Server'));
		$host = ($server['host'] ?? '') . (isset($server['port']) ? ':' . $server['port'] : '');
		$services = MediaWikiServices::getInstance();
		if (!self::enabled($config) || $title->getNamespace() !== NS_MAIN || !$title->canExist() ||
			$title->isExternal() || $title->getFragment() !== '' || $title->isRedirect() ||
			$request->getMethod() !== 'GET' || $request->getVal('action') !== 'wikidebatesreading' ||
			$request->getVal('format') !== 'json' || $context->getUser()->isRegistered() ||
			$request->getSession()->isPersistent() || $request->getHeader('Cookie') ||
			$request->getHeader('Authorization') || $request->getHeader('Range') ||
			$request->getHeader('X-Subdomain') || !empty($_SERVER['REMOTE_USER']) || !empty($_SERVER['PHP_AUTH_USER']) ||
			$context->getLanguage()->getCode() !== $config->get('LanguageCode') ||
			$request->getProtocol() !== ($server['scheme'] ?? null) ||
			strcasecmp((string)$request->getHeader('Host'), $host) !== 0 ||
			array_diff(array_keys($request->getValues()), ['action', 'page', 'useskin', 'publicfill',
				'uselang', 'format', 'formatversion', 'maxlag', 'requestid', 'errorformat', 'errorlang', 'errorsuselocal', 'origin']) ||
			preg_match('/no-cache|no-store/i', (string)$request->getHeader('Cache-Control')) ||
			$services->getTalkPageNotificationManager()->userHasNewMessages($context->getUser()) ||
			!$context->getAuthority()->authorizeRead('read', $title)) { return null; }
		return self::publicIdentity($config, $title);
	}

	private static function publicIdentity($config, Title $title): ?array {
		$public = AnonymousCacheSafety::forTitle($title);
		$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
		if ($public === null || $contract === null) { return null; }
		return ['format' => InterlanguageReadingEnvelope::FORMAT, 'pageid' => $public['pageId'],
			'revision' => $public['revisionId'], 'touched' => $public['touched'],
			'epoch' => $config->get('WikidebatesReadingCacheEpoch'), 'coreEpoch' => $config->get('CacheEpoch'),
			'sourceEpoch' => (string)$config->get('MinervaFileCacheEpoch'), 'graphContract' => $contract];
	}

	/** Canonical CLI scheduling context only; no fabricated external API request. */
	private static function maintenanceIdentity(IContextSource $context, Title $title): ?array {
		$config = $context->getConfig();
		$request = $context->getRequest();
		if (PHP_SAPI !== 'cli' || !ReadingHooks::$warming ||
			!$config->get('WikidebatesReadingPrewarm') || !self::enabled($config) ||
			$title->getNamespace() !== NS_MAIN || !$title->canExist() || $title->isExternal() ||
			$title->getFragment() !== '' || $title->isRedirect() ||
			$context->getUser()->isRegistered() || $request->getSession()->isPersistent() ||
			$request->getHeader('Cookie') || $request->getHeader('Authorization') ||
			!empty($_SERVER['REMOTE_USER']) || !empty($_SERVER['PHP_AUTH_USER']) ||
			$context->getLanguage()->getCode() !== $config->get('LanguageCode') ||
			!$context->getAuthority()->authorizeRead('read', $title)) { return null; }
		return self::publicIdentity($config, $title);
	}

	private static function variant($config): string {
		return json_encode([InterlanguageReadingEnvelope::FORMAT, $config->get('LanguageCode'),
			$config->get('Server')], JSON_THROW_ON_ERROR);
	}

	private static function profileMatches($config, Title $title, array $identity, array $descriptor): ?array {
		foreach (GraphHtmlCache::interlanguageReadingSources($config, $title, $identity) as $variant => $current) {
			if (InterlanguageHtmlEnvelope::identityMatches($descriptor['identity'], $current, true) &&
				hash_equals($descriptor['variant_sha256'], hash('sha256', $variant))) { return $current; }
		}
		return null;
	}

	/** The native serializer receives only these five public fields. */
	private static function result(array $entry, string $source): array {
		return ['title' => $entry['metadata']['title'], 'pageid' => $entry['metadata']['pageid'],
			'revid' => $entry['metadata']['revid'], 'html' => $entry['body'], 'source' => $source === 'created'
				? ($entry['metadata']['_interlanguage_html']['identity']['skin'] === 'minerva' ? 'minerva-file' : 'vector-file')
				: 'fragment-cache'];
	}

	/**
	 * Private serialize callback runs OUTSIDE the short Store lock, under
	 * both pair and local leases. It must not emit into the response yet.
	 * A refusal after serialization starts throws, to the native API error
	 * handler. Nothing can fall back to another response after handoff.
	 */
	private static function consume(FragmentStore $store, IContextSource $requestContext, Title $title,
		array $identity, string $variant, callable $identityNow, ?callable $serialize, ?callable $handoff,
		string $source, ?array &$preparation = null): bool {
		$pairLease = null;
		$localLease = false;
		$started = false;
		try {
			$config = $requestContext->getConfig();
			$context = InterlanguageHtmlReplay::pair($config);
			$localEpoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			$secret = $config->get('SecretKey');
			if ($context === null || $localEpoch === null || !is_string($secret) ||
				!self::enabled($config)) { return false; }
			$pair = $context['pair'];
			$wiki = $pair['dependent_wiki'];
			$page = $title->getDBkey();
			$pairLease = InterlanguageReplayFence::acquireForPair($config, $pair['source_wiki'], $wiki);
			if ($pairLease === null) { return false; }
			$localLease = FileSecurityFence::acquireForConfig($config);
			if (!is_resource($localLease)) { return false; }
			$snapshot = $store->readInterlanguageSnapshot($page, $variant, $identity);
			$entry = $snapshot['entry'] ?? null;
			if ($entry === null || !InterlanguageReadingEnvelope::verifies($entry, $identity, $wiki, $page,
				$variant, $secret, $localEpoch)) { return false; }
			$descriptor = $entry['metadata']['_interlanguage_html'];
			$current = self::profileMatches($config, $title, $identity, $descriptor);
			if ($current === null) { return false; }
			$observed = InterlanguageHtmlReplay::observeSourceBinding($context, $descriptor['interlanguage'], $title, $secret);
			$pairNow = $observed === null ? null : \InterlanguageDirectPairObservation::dependent($observed, $title);
			if ($pairNow === null || !InterlanguageReadingEnvelope::matchesObservation($entry, $pairNow, $context['epochs']) ||
				!GraphFileRetention::admitsAuthenticatedInterlanguageReading($entry, $title, $identity, $current) ||
				InterlanguageHtmlReplay::pair($config) !== $context || !self::enabled($config) ||
				$identityNow() !== $identity) { return false; }
			if ($serialize === null && $handoff === null) {
				// Scheduling evidence only. No PHP printer, no API result, no
				// body copied out of this scope and no authority for a later HIT.
				return $store->withInterlanguageGeneration($page, $snapshot['generation'], $entry['retained_generation'],
					static function () use ($entry, $source, &$preparation): bool {
						if ($entry['expires'] <= time()) { return false; }
						if ($source === 'observe') {
							$preparation = ['state' => 'admitted',
								'durability' => ReviewedCacheCoverage::admittedDurability($entry, true, time())];
							return true;
						}
						$preparation = ['status' => $source === 'created' ? 'created' : 'already-valid',
							'source' => $source === 'created' ?
								($entry['metadata']['_interlanguage_html']['identity']['skin'] === 'minerva' ?
									'minerva-file' : 'vector-file') : 'fragment-cache'];
						return true;
					});
			}
			if ($serialize === null || $handoff === null) { return false; }
			$started = true;
			$bytes = $serialize(self::result($entry, $source));
			if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 33554432 ||
				!self::enabled($config) || $config->get('SecretKey') !== $secret ||
				FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG)) !== $localEpoch ||
				InterlanguageHtmlReplay::pair($config) !== $context ||
				$identityNow() !== $identity ||
				self::profileMatches($config, $title, $identity, $descriptor) !== $current ||
				!$store->withInterlanguageGeneration($page, $snapshot['generation'], $entry['retained_generation'],
					static function () use ($entry, $bytes, $handoff, $config, $source): bool {
						if ($entry['expires'] <= time() || headers_sent()) { return false; }
						if ($config->get('MinervaFileCacheDebugHeaders')) {
							header('X-Wikidebates-Reading-Cache: ' . ($source === 'created' ? 'MISS' : 'HIT') . '; source=interlanguage');
						}
						$handoff($bytes);
						return true;
					})) {
				throw new \RuntimeException('Reading response changed during native serialization');
			}
			return true;
		} catch (\Throwable $error) {
			if ($started) { throw $error; }
			FragmentService::log($error);
			return false;
		} finally {
			FileSecurityFence::release($localLease);
			if ($pairLease !== null) { InterlanguageReplayFence::release($pairLease); }
		}
	}

	/** Actual canonical extractor and immutable fragment publication. No response bytes here. */
	private static function derive(IContextSource $requestContext, Title $title, array $identity, string $variant,
		callable $identityNow): bool {
		$config = $requestContext->getConfig();
		$context = InterlanguageHtmlReplay::pair($config);
		$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
		$secret = $config->get('SecretKey');
		if ($context === null || $epoch === null || !is_string($secret)) { return false; }
		$wiki = $context['pair']['dependent_wiki'];
		$page = $title->getDBkey();
		$sources = GraphHtmlCache::interlanguageReadingSources($config, $title, $identity);
		if (!$sources) { return false; }
		foreach ($sources as $sourceVariant => $current) {
			$ready = static fn(): bool => self::enabled($config) &&
				$config->get('SecretKey') === $secret && $identityNow() === $identity &&
				(GraphHtmlCache::interlanguageReadingSources($config, $title, $identity)[$sourceVariant] ?? null) === $current;
			if (InterlanguageHtmlReplay::withDurableSource(FileHooks::store($config), $title, $current, $sourceVariant,
				$ready, static function (array $source, callable $scope) use ($config, $wiki, $page,
					$identity, $variant, $sourceVariant, $current, $epoch, $secret, $title): void {
					$descriptor = InterlanguageReadingEnvelope::sourceDescriptor($source, $current, $wiki, $page,
						$sourceVariant, $secret, $epoch);
					if ($descriptor === null) { return; }
					$original = InterlanguageReadingEnvelope::originalIdentity($identity, $descriptor['identity']);
					if ($original === null) { return; }
					// No empty per-page directories for unrelated/unsupported
					// subjects. The actual source is already admitted here.
					$store = FragmentService::store();
					$fill = $store->startFill($page);
					if (!$fill) { return; }
					try {
						$generation = $store->generation($page);
						$body = FragmentService::extractInterlanguageBody($source['body'], $config->get('LanguageCode'));
						if ($body === '') { return; }
						$metadata = ['title' => $title->getPrefixedText(), 'pageid' => $identity['pageid'],
							'revid' => $identity['revision'], '_static_tooltips' => 1, '_interlanguage_html' => $descriptor];
						$store->publishInterlanguageCandidate($page, $variant, $original, $generation, $body, $metadata,
							static fn(array $entry): ?array => InterlanguageReadingEnvelope::createSeal($entry, $source,
								$current, $sourceVariant, $wiki, $page, $variant, $secret, $epoch), $scope);
					} finally { fclose($fill); }
				})) { return true; }
		}
		return false;
	}

	/**
	 * Native API entry only. Normal fallback remains available before any
	 * serialization starts. MISS means a committed, re-admitted derivative.
	 */
	public static function serve(IContextSource $context, string $page, callable $serialize, callable $handoff): bool {
		try {
			if (!self::enabled($context->getConfig()) || InterlanguageHtmlReplay::pair($context->getConfig()) === null) { return false; }
			$title = Title::newFromText($page);
			$identity = $title === null ? null : self::requestIdentity($context, $title);
			if ($identity === null || !InterlanguageReadingEnvelope::validIdentity($identity)) { return false; }
			$variant = self::variant($context->getConfig());
			$identityNow = static fn(): ?array => self::requestIdentity($context, $title);
			$store = FragmentService::existingInterlanguageStore();
		} catch (\Throwable $error) { FragmentService::log($error); return false; }
		if ($store !== null && self::consume($store, $context, $title, $identity, $variant, $identityNow, $serialize, $handoff,
			'fragment-cache')) { return true; }
		try {
			if (!self::derive($context, $title, $identity, $variant, $identityNow)) { return false; }
			$store = FragmentService::existingInterlanguageStore();
		} catch (\Throwable $error) { FragmentService::log($error); return false; }
		return $store !== null && self::consume($store, $context, $title, $identity, $variant, $identityNow, $serialize, $handoff,
			'created');
	}


	/**
	 * Passive CLI observation of an existing candidate only. No warming,
	 * no source HTML lookup, no result bytes, no write. A refusal may be
	 * contention or temporary unavailability and must not imply corruption.
	 */
	public static function observeExisting(IContextSource $context, Title $title): array {
		try {
			$config = $context->getConfig();
			if (PHP_SAPI !== 'cli' || !self::enabled($config)) { return ['state' => 'disabled']; }
			if ($title->getNamespace() !== NS_MAIN || !$title->canExist() || $title->isExternal() ||
				$title->getFragment() !== '' || $title->isRedirect() ||
				$context->getUser()->isRegistered() || $context->getRequest()->getHeader('Cookie') ||
				$context->getRequest()->getHeader('Authorization') ||
				$context->getLanguage()->getCode() !== $config->get('LanguageCode')) {
				return ['state' => 'unavailable'];
			}
			$identityNow = static fn(): ?array => self::publicIdentity($config, $title);
			$identity = $identityNow();
			if ($identity === null || !InterlanguageReadingEnvelope::validIdentity($identity)) {
				return ['state' => 'unavailable'];
			}
			$store = FragmentService::existingInterlanguageStore();
			if ($store === null) { return ['state' => 'missing']; }
			$variant = self::variant($config);
			$dir = (new \ReflectionMethod(FragmentStore::class, 'pageDirectory'))->invoke($store, $title->getDBkey(), false);
			$path = $dir . '/' . hash('sha256', $variant) . '.interlanguage.cache';
			clearstatcache(true, $path);
			if (!is_file($path)) { return ['state' => 'missing']; }
			$observation = null;
			return self::consume($store, $context, $title, $identity, $variant, $identityNow,
				null, null, 'observe', $observation) ? $observation : ['state' => 'unavailable'];
		} catch (\Throwable $error) { return ['state' => 'unavailable']; }
	}

	/** Called by the actual CLI WarmFragmentsJob, never a renderer or API request. */
	public static function prepare(IContextSource $context, Title $title, bool $existingOnly = false): ?array {
		try {
			if (PHP_SAPI !== 'cli' || !ReadingHooks::$warming ||
				!self::enabled($context->getConfig()) || InterlanguageHtmlReplay::pair($context->getConfig()) === null) {
				return null;
			}
			$identityNow = static fn(): ?array => self::maintenanceIdentity($context, $title);
			$identity = $identityNow();
			if ($identity === null || !InterlanguageReadingEnvelope::validIdentity($identity)) { return null; }
			$variant = self::variant($context->getConfig());
			$preparation = null;
			$store = FragmentService::existingInterlanguageStore();
			if ($store !== null && self::consume($store, $context, $title, $identity, $variant,
				$identityNow, null, null, 'fragment-cache', $preparation)) { return $preparation; }
			if ($existingOnly || !self::derive($context, $title, $identity, $variant, $identityNow)) { return null; }
			$store = FragmentService::existingInterlanguageStore();
			return $store !== null && self::consume($store, $context, $title, $identity, $variant,
				$identityNow, null, null, 'created', $preparation) ? $preparation : null;
		} catch (\Throwable $error) { FragmentService::log($error); return null; }
	}
}
