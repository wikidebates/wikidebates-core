<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\MinervaFileCache\Store;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

/**
 * Strict file-only admission and synchronous handoff of the isolated
 * positive direct-pair representation. No hooks or active HTTP caller
 * in this increment. A trusted Article cache boundary must establish
 * native eligibility, exact current request identity/profile and
 * response transport before invoking this method. Its handoff must
 * only emit the already reviewed headers/body, never query SQL, render,
 * call another Store operation or retain the entry for later emission.
 *
 * The local and bilateral visibility locks span all observations and
 * the handoff. The short page generation lock is acquired LAST; no
 * network or SQL occurs under it. A failure before handoff is a miss;
 * an exception after handoff begins propagates, never allows fallback.
 */
final class InterlanguageHtmlReplay {
	public const CONFIG = 'WikidebatesInterlanguageHtmlReplay';
	public const DURABLE_CONFIG = 'WikidebatesInterlanguageDurableFileReplay';
	public const PROFILE_CONFIG = 'WikidebatesInterlanguageSharedProfileReview';

	/**
	 * Separate approval for the complete foreign-bearing standard renderer.
	 * The ordinary native selector supplies the already reviewed profile;
	 * this does not select, broaden, or migrate any profile by itself.
	 * Exact requests retain the existing isolated key.
	 */
	public static function profileAllowed($config, string $skin, ?string $profile): bool {
		if ($profile === null) { return true; }
		$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
		return $epoch !== null && $config->get(self::PROFILE_CONFIG) === $epoch &&
			FileReplayPolicy::indirectEnabled() && GraphHtmlProfile::standardRequired($config, $skin);
	}

	/** Separate review of this foreign-bearing renderer, not inferred from ordinary V3. */
	public static function durableEnabled($config): bool {
		$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
		return $epoch !== null && $config->get(self::DURABLE_CONFIG) === $epoch &&
			FileReplayPolicy::independentDeadlineEnabled() &&
			defined(Store::class . '::INTERLANGUAGE_DURABLE_VERSION') &&
			constant(Store::class . '::INTERLANGUAGE_DURABLE_VERSION') === 1;
	}

	public static function transportKey(string $path): ?string {
		if ($path === '' || $path[0] !== '/' || realpath($path) !== $path) {
			return null;
		}
		$parent = dirname($path);
		clearstatcache(true, $parent);
		clearstatcache(true, $path);
		$directory = @lstat($parent);
		$before = @lstat($path);
		if ($parent === '/' || realpath($parent) !== $parent || !is_array($directory) ||
			($directory['mode'] & 0170000) !== 0040000 || ($directory['mode'] & 0077) !== 0 ||
			!is_array($before) || ($before['mode'] & 0170000) !== 0100000 ||
			($before['mode'] & 0077) !== 0 || $before['nlink'] !== 1 || $before['size'] !== 32) {
			return null;
		}
		$handle = @fopen($path, 'rb');
		if (!$handle) { return null; }
		try {
			$opened = fstat($handle);
			$key = stream_get_contents($handle, 33);
			clearstatcache(true, $path);
			$after = @lstat($path);
			if (!is_array($opened) || !is_array($after)) { return null; }
			foreach (['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime'] as $field) {
				if ($before[$field] !== $opened[$field] || $before[$field] !== $after[$field]) {
					return null;
				}
			}
			return is_string($key) && strlen($key) === 32 ? $key : null;
		} finally { fclose($handle); }
	}

	/** Exact local runtime plus independently configured pair only. */
	public static function pair($config): ?array {
		$review = $config->get(self::CONFIG);
		$fence = $config->get(InterlanguageReplayFence::CONFIG);
		if (!is_array($review) || count($review) !== 7 || ($review['version'] ?? null) !== 1 ||
			!is_array($fence) || !is_array($fence['epochs'] ?? null)) {
			return null;
		}
		foreach (['source_wiki', 'source_language', 'dependent_wiki', 'dependent_language', 'socket', 'key_path'] as $field) {
			if (!is_string($review[$field] ?? null) || $review[$field] === '') { return null; }
		}
		$source = $review['source_wiki'];
		$dependent = $review['dependent_wiki'];
		if ($source === $dependent || WikiMap::getCurrentWikiId() !== $dependent ||
			$config->get('LanguageCode') !== $review['dependent_language'] ||
			$review['source_language'] === $review['dependent_language'] ||
			!isset($fence['epochs'][$source], $fence['epochs'][$dependent])) {
			return null;
		}
		return [
			'review' => $review, 'epochs' => $fence['epochs'],
			'pair' => [
				'source_wiki' => $source, 'source_language' => $review['source_language'],
				'source_epoch' => $fence['epochs'][$source],
				'dependent_wiki' => $dependent, 'dependent_language' => $review['dependent_language'],
				'dependent_epoch' => $fence['epochs'][$dependent],
			],
		];
	}

	public static function currentContract($config, array $identity): bool {
		return GraphRenderCache::enabled() &&
			$config->get(GraphHtmlCache::CONFIG) === true &&
			$config->get(GraphFileRetention::CONFIG) === true &&
			FileReplayPolicy::indirectEnabled() &&
			$identity['epoch'] === (string)$config->get('MinervaFileCacheEpoch') &&
			$identity['coreEpoch'] === $config->get('CacheEpoch') &&
			$identity['contract'] === GraphReadReview::configuredContract($config->get('LanguageCode'));
	}

	/** Exact native request key, with only the storage format domain replaced. */
	public static function variant(string $exact): string {
		$parts = json_decode($exact, true, 16, JSON_THROW_ON_ERROR);
		$parts[0] = InterlanguageHtmlEnvelope::FORMAT;
		return json_encode($parts, JSON_THROW_ON_ERROR);
	}

	private static function exactGraph(array $entry, array $identity): bool {
		$stamp = $entry['reviewed_proof']['stamp'];
		$epoch = $stamp['epoch'];
		$until = $stamp['valid_until'];
		// This first strict reader supports neither dynamic recent samples
		// nor cross-epoch reverse proofs nor independent file deadlines.
		return $entry['expires'] > time() && $stamp['recent_sample'] === null &&
			($epoch === null
				? $until === null && $stamp['nodes'] === []
				: is_int($epoch) && $epoch > 0 && is_int($until) &&
					$entry['expires'] <= $until && $until > time() &&
					GraphReadReview::currentEpochMatches($identity['contract'], $epoch, $until));
	}

	/** Only an authenticated binding may be passed here; caller holds both visibility leases. */
	public static function observeSourceBinding(array $context, array $binding, Title $title, string $secret): ?array {
		$pair = $context['pair'];
		// Only the authenticated original binding can select the source
		// page ID. The destination socket, wiki, language, key and
		// security epochs always come from local trusted configuration.
		$source = $binding['source'];
		if ($source['wiki'] !== $pair['source_wiki'] || $source['language'] !== $pair['source_language'] ||
			$source['peer_language'] !== $pair['dependent_language'] ||
			$source['peer_title'] !== $title->getText() || $source['epoch'] !== $pair['source_epoch'] ||
			$binding['dependent']['epoch'] !== $pair['dependent_epoch']) {
			return null;
		}
		$key = self::transportKey($context['review']['key_path']);
		if ($key === null || hash_equals($secret, $key)) { return null; }
		$observed = \InterlanguagePrivatePairTransport::observe(
			$context['review']['socket'], $pair, $source['pageid'], $title->getText(), $key
		);
		unset($key);
		if ($observed === null) {
			return null;
		}
		return $observed;
	}

	/** Reuse the native live observations; the caller owns both visibility leases. */
	private static function observesAdmittedSource($config, array $context, array $entry, Title $title,
		array $identity, string $localEpoch, string $secret, bool $durable): bool {
		$observed = self::observeSourceBinding($context, $entry['reviewed_proof']['interlanguage'], $title, $secret);
		if ($observed !== null && !$durable && (!FileTransclusionWitness::stillPublic($entry['retention']['transclusions']) ||
			!GraphRenderCache::admits($entry['reviewed_proof']['stamp'], $title,
				$identity['pageid'], $identity['revision'], $identity['touched'], 'page-view'))) { return false; }
		$currentPair = $observed === null ? null : \InterlanguageDirectPairObservation::dependent($observed, $title);
		if ($currentPair === null ||
			!InterlanguageHtmlEnvelope::matchesObservation($entry, $currentPair, $context['epochs']) ||
			self::pair($config) !== $context || !self::currentContract($config, $identity) ||
			FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG)) !== $localEpoch ||
			($durable ? (!self::durableEnabled($config) ||
				!GraphFileRetention::admitsAuthenticatedInterlanguage($entry, $title, $identity)) :
				!self::exactGraph($entry, $identity))) {
			return false;
		}
		return true;
	}

	/**
	 * The identity/variant come from the already reviewed native request
	 * boundary, not the disk candidate. The same trusted configured Store
	 * must be used for native invalidations and publication. A real shared
	 * local security marker is mandatory, not the legacy true sentinel.
	 */
	public static function consume(Store $store, Title $title, array $identity, string $variant,
		callable $handoff, ?callable $ready = null, ?callable $profileReady = null): bool {
		return self::runAdmission($store, $title, $identity, $variant, $handoff, $ready, $profileReady, null);
	}

	/**
	 * New Reading derivative ONLY. The trusted caller already selected the
	 * canonical public HTML profile. The callback may extract and prepare
	 * private bytes under the visibility leases, NOT emit a response.
	 * It must use the provided one-shot commit scope to publish them.
	 * A second live admission follows extraction, before the short HTML
	 * generation lock. The inner commit may only perform the prepared
	 * nonblocking Reading Store CAS (HTML -> Reading lock order).
	 */
	public static function withDurableSource(Store $store, Title $title, array $identity, string $variant,
		callable $profileReady, callable $derive): bool {
		return self::runAdmission($store, $title, $identity, $variant, null, null, $profileReady, $derive);
	}

	private static function runAdmission(Store $store, Title $title, array $identity, string $variant,
		?callable $handoff, ?callable $ready, ?callable $profileReady, ?callable $derive): bool {
		$pairLease = null;
		$localLease = false;
		$started = false;
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$context = self::pair($config);
			if ($context === null || !InterlanguageHtmlEnvelope::validIdentity($identity) ||
				$variant === '' || $title->getNamespace() !== NS_MAIN || !$title->canExist() ||
				$title->isExternal() || $title->getFragment() !== '' ||
				!self::currentContract($config, $identity) ||
				!method_exists($store, 'readInterlanguageCandidate') ||
				!method_exists($store, 'withInterlanguageGeneration') ||
				!class_exists(\InterlanguagePrivatePairTransport::class) ||
				!class_exists(\InterlanguageDirectPairObservation::class)) {
				return false;
			}
			$pair = $context['pair'];
			$wiki = $pair['dependent_wiki'];
			$page = $title->getDBkey();
			$localEpoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			$secret = $config->get('SecretKey');
			if ($localEpoch === null || !is_string($secret) || strlen($secret) < 32) { return false; }
			$pairLease = InterlanguageReplayFence::acquireForPair($config, $pair['source_wiki'], $wiki);
			if ($pairLease === null) { return false; }
			$localLease = FileSecurityFence::acquireForConfig($config);
			if (!is_resource($localLease)) { return false; }

			$allowDurable = self::durableEnabled($config) && method_exists($store, 'readInterlanguageSnapshot');
			if ($derive !== null && !$allowDurable) { return false; }
			$snapshot = $allowDurable ? $store->readInterlanguageSnapshot($page, $variant, $identity, true) : null;
			$entry = $allowDurable ? ($snapshot['entry'] ?? null) :
				$store->readInterlanguageCandidate($page, $variant, $identity);
			if ($entry === null || !InterlanguageHtmlEnvelope::verifies(
				$entry, $identity, $wiki, $page, $variant, $secret, $localEpoch, $allowDurable
			)) {
				return false;
			}
			$durable = InterlanguageHtmlEnvelope::durable($entry);
			$generation = $allowDurable ? ($snapshot['generation'] ?? null) : $entry['generation'];
			if (!is_string($generation) || (!$durable && ($derive !== null || !self::exactGraph($entry, $identity)))) {
				return false;
			}
			if (!self::observesAdmittedSource($config, $context, $entry, $title, $identity, $localEpoch, $secret, $durable)) {
				return false;
			}
			if ($profileReady !== null && $profileReady() !== true) { return false; }
			if ($derive !== null) {
				$active = true;
				$used = false;
				$committed = false;
				$commitScope = static function (callable $commit) use ($store, $config, $context, $entry, $title,
					$identity, $localEpoch, $secret, $profileReady, $page, $generation,
					&$active, &$used, &$committed, &$started): bool {
					if (!$active || $used) { return false; }
					$used = true;
					if ($entry['expires'] <= time() || $config->get('SecretKey') !== $secret ||
						!self::observesAdmittedSource($config, $context, $entry, $title,
							$identity, $localEpoch, $secret, true) ||
						$profileReady() !== true) { return false; }
					$committed = $store->withInterlanguageGeneration($page, $generation,
						static function () use ($entry, $commit, &$started): bool {
							if ($entry['expires'] <= time()) { return false; }
							$started = true;
							return $commit() === true;
						}, $entry['retained_generation']);
					return $committed;
				};
				try {
					$derive($entry, $commitScope);
					return $committed;
				} finally { $active = false; }
			}
			// No second decompression, parser, DOM, graph traversal or
			// transport call during this final generation lock.
			$emit = static function () use ($entry, $handoff, $ready, &$started): bool {
					if ($entry['expires'] <= time() || ($ready !== null && $ready() !== true) ||
						$entry['expires'] <= time()) { return false; }
					$started = true;
					$handoff($entry);
					return true;
				};
			return $durable ? $store->withInterlanguageGeneration($page, $generation, $emit,
				$entry['retained_generation']) : $store->withInterlanguageGeneration($page, $generation, $emit);
		} catch (\Throwable $error) {
			if ($started) { throw $error; }
			return false;
		} finally {
			FileSecurityFence::release($localLease);
			if ($pairLease !== null) { InterlanguageReplayFence::release($pairLease); }
		}
	}
}
