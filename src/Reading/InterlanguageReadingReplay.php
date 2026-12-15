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
		$public = AnonymousCacheSafety::forTitle($title);
		$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
		if ($public === null || $contract === null) { return null; }
		return ['format' => InterlanguageReadingEnvelope::FORMAT, 'pageid' => $public['pageId'],
			'revision' => $public['revisionId'], 'touched' => $public['touched'],
			'epoch' => $config->get('WikidebatesReadingCacheEpoch'), 'coreEpoch' => $config->get('CacheEpoch'),
			'sourceEpoch' => (string)$config->get('MinervaFileCacheEpoch'), 'graphContract' => $contract];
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
		array $identity, string $variant, callable $serialize, callable $handoff, string $source): bool {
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
				self::requestIdentity($requestContext, $title) !== $identity) { return false; }
			$started = true;
			$bytes = $serialize(self::result($entry, $source));
			if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 33554432 ||
				!self::enabled($config) || $config->get('SecretKey') !== $secret ||
				FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG)) !== $localEpoch ||
				InterlanguageHtmlReplay::pair($config) !== $context ||
				self::requestIdentity($requestContext, $title) !== $identity ||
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
	private static function derive(IContextSource $requestContext, Title $title, array $identity, string $variant): bool {
		$config = $requestContext->getConfig();
		$context = InterlanguageHtmlReplay::pair($config);
		$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
		$secret = $config->get('SecretKey');
		if ($context === null || $epoch === null || !is_string($secret)) { return false; }
		$wiki = $context['pair']['dependent_wiki'];
		$page = $title->getDBkey();
		$sources = GraphHtmlCache::interlanguageReadingSources($config, $title, $identity);
		if (!$sources) { return false; }
		$store = FragmentService::store();
		$fill = $store->startFill($page);
		if (!$fill) { return false; }
		try {
			$generation = $store->generation($page);
			foreach ($sources as $sourceVariant => $current) {
				$ready = static fn(): bool => self::enabled($config) &&
					$config->get('SecretKey') === $secret &&
					self::requestIdentity($requestContext, $title) === $identity &&
					(GraphHtmlCache::interlanguageReadingSources($config, $title, $identity)[$sourceVariant] ?? null) === $current;
				if (InterlanguageHtmlReplay::withDurableSource(FileHooks::store($config), $title, $current, $sourceVariant,
					$ready, static function (array $source, callable $scope) use ($config, $store, $wiki, $page,
						$identity, $variant, $generation, $sourceVariant, $current, $epoch, $secret, $title): void {
						$descriptor = InterlanguageReadingEnvelope::sourceDescriptor($source, $current, $wiki, $page,
							$sourceVariant, $secret, $epoch);
						if ($descriptor === null) { return; }
						$original = InterlanguageReadingEnvelope::originalIdentity($identity, $descriptor['identity']);
						if ($original === null) { return; }
						$body = FragmentService::extractInterlanguageBody($source['body'], $config->get('LanguageCode'));
						if ($body === '') { return; }
						$metadata = ['title' => $title->getPrefixedText(), 'pageid' => $identity['pageid'],
							'revid' => $identity['revision'], '_static_tooltips' => 1, '_interlanguage_html' => $descriptor];
						$store->publishInterlanguageCandidate($page, $variant, $original, $generation, $body, $metadata,
							static fn(array $entry): ?array => InterlanguageReadingEnvelope::createSeal($entry, $source,
								$current, $sourceVariant, $wiki, $page, $variant, $secret, $epoch), $scope);
					})) { return true; }
			}
			return false;
		} finally { fclose($fill); }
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
			$store = FragmentService::existingInterlanguageStore();
		} catch (\Throwable $error) { FragmentService::log($error); return false; }
		if ($store !== null && self::consume($store, $context, $title, $identity, $variant, $serialize, $handoff,
			'fragment-cache')) { return true; }
		try {
			if (!self::derive($context, $title, $identity, $variant)) { return false; }
			$store = FragmentService::existingInterlanguageStore();
		} catch (\Throwable $error) { FragmentService::log($error); return false; }
		return $store !== null && self::consume($store, $context, $title, $identity, $variant, $serialize, $handoff,
			'created');
	}
}
