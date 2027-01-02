<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Context\RequestContext;
use Wikimedia\Rdbms\ILoadBalancer;
use MediaWiki\Extension\MinervaFileCache\Hooks as FileHooks;
use MediaWiki\Extension\MinervaFileCache\MobileProfile;
use MediaWiki\Extension\MinervaFileCache\Prewarm;
use MediaWiki\Extension\MinervaFileCache\Store as HtmlStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReverseCacheWitness;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Candidate-pinned CLI diagnostic helper. Reuse the installed private validators
 * without calling read()/readIfPresent(), filling a file, or exposing its body.
 * No application call sites; not a new cache admission API.
 */
final class ReviewedCacheCoverage {
	private const REVIEWED_BLOBS = [
		GraphReadReview::class => '92f5f9ae30c7ec5082d5e1cb702eecaccac0ea3b',
		// #571: one permission pass, batched identities and a final live
		// subject check. Cross-generation reuse requires the complete
		// reverse witness. Historical retention still excludes v4.
		GraphRenderCache::class => '67a8e1622843fb2925c8a944bdd7975d4c41a59f',
		GraphReverseCacheWitness::class => '35d8862019293a7ad03cca9e20d61b6729607de3',
		// Compact directional shape remains exact and requires the independently
		// reviewed scope; it no longer depends on the v4 cache format. This
		// pin covers the diagnostic validator bytes, not release approval.
		GraphScopedNavigationProof::class => 'c412078da38738e412719f918ce02cb615d2d27c',
		// Only explicitly reviewed Store/Hooks pairs. The last two
		// Stores add isolated interlanguage candidate and handoff APIs.
		// Ordinary validators remain exact; pair admission has its own pins.
		HtmlStore::class => ['707e456c5e3308972814729be2c897345e1c3c9b',
			'f0d034b5669467e98216e49c16d5887cc0e2857a', '0dcc079b22dc63fd8a3cd9bb87afbe93416492ce', '99a7502d0c38acff5a531fd2244470920db61b88',
			'3c30abcec399bd37b0c0d02fe74b752af077a66e', 'c859dd16cedf82f458a3a1b8b18c84cd079c4f6a',
			'7e8cd8f7cda276379ac611c521e0858c9cb5dec4', '487eda3b7dc5b02c931d14405540fba3505d1e03',
			'51680ea17dcf95dc77891051173b8348347f7f43'],
		FileHooks::class => ['6c0ed5cdfec9cb7c7c1cbe2d434c0613579ad7ca', 'c90842bd3d8ce297b773a7841b69d7bb477702b4',
			'30c7bb72b1e8b9156369b5fb23bde283cf3089cd', 'f0ad773bbfbc0d25d94bf79dad91fc4a77f89d64'],
		Prewarm::class => '23e182ff51ebf583779041a849b731db9601dd0d',
		GraphHtmlCache::class => '90b703c23c65c41730dfe6b6ac8f16d85f58792b',
		GraphHtmlProfile::class => '988ab059746de06a18d48026fe175d1ef0efe105',
		// Native protection-only alias: original MAC and both historical/current
		// public revisions remain required; pin the additional log/slot verifier.
		GraphFileRetention::class => '414090797c067556128d7eefacacd5a65fb43df3',
		ProtectionRevision::class => '448ddc48b1614648436e72b0807d7fe40e4cd276',
		FragmentService::class => 'edaae5cd73791d4548e3f4006888c47d8ceae92d',
		RetainedHtmlReadingSource::class => '55cdfe9efcd3112b82868a0edd4ae1c4301aa5a1',
		FragmentStore::class => 'f032fee9f909f568ed41f0b71b13caa5575f14c6',
		FileTransclusionWitness::class => '5962ee1d21954b6fc97aa205045c10605bfdb087',
		FileSecurityFence::class => '8afc59cb15df57c2781a270c645e5218b4b93ed0',
		FileReplayPolicy::class => 'eb07b8e06e4640fc0bb8f32cfead83aa444e19a6',
		LiteralFileReplayReview::class => 'b64f965e86811abcd059f52fd04bc794609872ad',
		LiteralArgumentFilePublication::class => '9fad6fa6de655de6c344b5b53fb0462f444e2762',
		LiteralArgumentFileClass::class => 'be198c239a42e5f8290b2ea8f880321498791cce',
		FilePublicationSeal::class => '4f83c3a75ed7582d0d71f9ded2721836aef0c966',
		FileReplayIdentity::class => '5b521f0d3d4279ed1743054fae4b6fdb3f41a6e9',
		VectorCacheEligibility::class => 'a0607c4a255768163fcafd41eec233a38b6b82fe',
		AnonymousCacheSafety::class => 'aabbd675829cd63e32fa96fb117a4851c8b09b68',
		ArgumentCategory::class => '635fed3d0dff7fa5fe1ccc4b35b272e4c20d46c6',
		GraphPreparationWindow::class => 'b078c23bbf761aa7b30292a2b140f2635be0d99e',
		InterlanguageHtmlReplay::class => 'f3ce18e5c18e3886df200b21cf7362c6700ef874',
		InterlanguageHtmlEnvelope::class => '9ac8b924e24ba928044e81ee8ce12a0183db9434',
		InterlanguageReadingReplay::class => '1e72365044ecc53ad4a630f8139191f2462141e6',
		InterlanguageReadingEnvelope::class => 'af507e3a3789bc15cf170b4bd49da2417aa5e03c',
		InterlanguageReplayFence::class => 'a658ab9af928c161f4d9ca059adec49a3b30ea3c',
		InterlanguageHtmlPublication::class => '4501711d4149ed1d15e68cf3e37bf918262d8dda',
		ApiReadingFragment::class => '11041a13325f3d1a137f56e591d5d3773ae95fec',
	];

	private const PAIR_EXTERNAL_BLOBS = [
		\InterlanguageDirectPairObservation::class => 'efee2b228025d4858b10afde1d7ff4f3d29c79a7',
		\InterlanguagePrivatePairTransport::class => 'c2fc0f005f8ae69956726d7dbd425520d91cec14',
		\InterlanguageNativeMappingWitness::class => 'ff1f71ee95e44b769d3b94d289af30a63b42f194',
		\InterlanguageExtension::class => 'd7f8bb7d8e54992b534bc7cbb2a1933195141243',
		\InterlanguageAuthenticatedPairObservation::class => 'fb9e038b7be1134fca081e76dd1c384ae4469738',
		\MediaWiki\Api\ApiMain::class => 'b6e5433713c1e006d972b77a68cfbfc03d976426',
	];

	// The central register is not autoloaded in the dependent runtime.
	// Pin the corresponding installed package file without importing
	// the source-only class. This is NOT a remote runtime attestation.
	private const PAIR_SOURCE_PACKAGE_BLOBS = [
		'InterlanguageNativeWitnessStore.php' => '83754193909d57b275cf6e40048e868f3c4841de',
	];

	private static function invoke(string $class, string $method, ?object $object, ...$args): mixed {
		return (new \ReflectionMethod($class, $method))->invoke($object, ...$args);
	}

	/** Refuse an unreviewed change to any directly reused validator. */
	public static function verifyRelease(): void {
		$blobs = self::REVIEWED_BLOBS;
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ($config->get(InterlanguageHtmlReplay::CONFIG) !== false) {
			$external = self::PAIR_EXTERNAL_BLOBS;
			if ($config->get(InterlanguageReadingReplay::CONFIG) === false) {
				unset($external[\MediaWiki\Api\ApiMain::class]);
			}
			$blobs += $external;
		}
		if (GraphHtmlProfile::standardMobileEnabled(MediaWikiServices::getInstance()->getMainConfig())) {
			$blobs[MobileProfile::class] = '3d2fdcb37092d8c34feceb1d12e9019e3587c78e';
		}
		$observed = [];
		foreach ($blobs as $class => $hash) {
			if (!class_exists($class)) {
				throw new \RuntimeException('Unavailable installed coverage validator: ' . $class);
			}
			$file = (new \ReflectionClass($class))->getFileName();
			$bytes = is_string($file) ? file_get_contents($file) : false;
			$actual = is_string($bytes) ? sha1('blob ' . strlen($bytes) . "\0" . $bytes) : null;
			if (!in_array($actual, (array)$hash, true)) {
				throw new \RuntimeException('Unsupported installed coverage validator: ' . $class);
			}
			$observed[$class] = $actual;
		}
		if ($config->get(InterlanguageHtmlReplay::CONFIG) !== false) {
			$extensionFile = (new \ReflectionClass(\InterlanguageExtension::class))->getFileName();
			if (!is_string($extensionFile)) {
				throw new \RuntimeException('Unavailable installed Interlanguage package');
			}
			$directory = dirname($extensionFile);
			foreach (self::PAIR_SOURCE_PACKAGE_BLOBS as $relative => $hash) {
				$file = $directory . '/' . $relative;
				$bytes = is_file($file) && !is_link($file) ? file_get_contents($file) : false;
				$actual = is_string($bytes) ? sha1('blob ' . strlen($bytes) . "\0" . $bytes) : null;
				if ($actual !== $hash) {
					throw new \RuntimeException('Unsupported installed Interlanguage source package file: ' . $relative);
				}
			}
		}
		$pair = [$observed[HtmlStore::class], $observed[FileHooks::class]];
		if (!in_array($pair, [
			[$blobs[HtmlStore::class][0], $blobs[FileHooks::class][0]],
			[$blobs[HtmlStore::class][1], $blobs[FileHooks::class][1]],
			[$blobs[HtmlStore::class][1], $blobs[FileHooks::class][2]],
			[$blobs[HtmlStore::class][2], $blobs[FileHooks::class][2]],
			[$blobs[HtmlStore::class][3], $blobs[FileHooks::class][2]],
			[$blobs[HtmlStore::class][4], $blobs[FileHooks::class][2]],
			[$blobs[HtmlStore::class][5], $blobs[FileHooks::class][2]],
			[$blobs[HtmlStore::class][6], $blobs[FileHooks::class][2]],
			[$blobs[HtmlStore::class][7], $blobs[FileHooks::class][2]],
			// Farm #1137: exact paired generation-race and RevDel handlers;
			// no Store reader or seal validation was removed.
			[$blobs[HtmlStore::class][8], $blobs[FileHooks::class][3]],
		], true)) {
			throw new \RuntimeException('Unsupported installed coverage Store/Hooks pair');
		}
	}

	/** The caller releases this lock before any SQL proof validation. */
	private static function snapshot(object $store, string $page, string $variant, array $identity,
		bool $replacement = false): array {
		$class = get_class($store);
		$dir = self::invoke($class, 'pageDirectory', $store, $page, false);
		$path = $store instanceof HtmlStore
			? self::invoke($class, 'variantPath', null, $dir, $variant, $identity, ...($replacement ? [true] : []))
			: self::invoke($class, 'variantPath', null, $dir, $variant, $replacement);
		clearstatcache();
		if (!is_file($path)) { return ['missing', null]; }
		// Existing lock only; a missing, contested or corrupt lock never
		// authorizes an optimistic read or creates an empty replacement.
		$lock = @fopen($dir . '/page.lock', 'r');
		if (!$lock) { return ['unavailable', null]; }
		try {
			if (!flock($lock, LOCK_SH | LOCK_NB)) { return ['busy', null]; }
			$generation = @file_get_contents($dir . '/generation');
			if (!is_string($generation) || !preg_match('/\A[a-f0-9]{32}\z/D', $generation)) {
				return ['invalid', null];
			}
			// Decode once under the same existing lock. Exact and sealed
			// candidate checks are the real Store validators, not copies.
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$replay = GraphFileRetention::mayReplayCandidate($config, $page, $identity);
			$retained = FileReplayPolicy::indirectEnabled()
				? self::invoke($class, 'retainedGeneration', $store, $dir, $generation) : null;
			$entry = self::invoke($class, 'decode', $store, $path);
			if ($store instanceof HtmlStore) {
				if (self::invoke($class, 'validEntry', $store, $entry, $generation, $identity) &&
					($entry['variant'] ?? null) === $variant) {
					return ['candidate', $entry];
				}
				$entry = $replay ? self::invoke($class, 'validatedSealedCandidate', $store,
					$entry, $generation, $variant, $retained) : null;
			} else {
				$strict = self::invoke($class, 'validatedDecodedEntry', $store, $entry, $generation, $identity);
				if ($strict !== null) { return ['candidate', $strict]; }
				$entry = $replay ? self::invoke($class, 'validatedSealedCandidate', $store, $entry, $generation, $retained) : null;
			}
			return $entry !== null ? ['candidate', $entry] : ['invalid', null];
		} finally { fclose($lock); }
	}

	/**
	 * Classify an ALREADY admitted immutable entry, never grant admission.
	 * The caller must have used the real Store and native proof reader.
	 * An absent field is not evidence of independence. A retained-HTML
	 * fragment binds its historical ParserOutput deadline in its descriptor
	 * instead, and must not be mistaken for an ordinary V3 without separation.
	 */
	public static function admittedDurability(array $entry, bool $global, int $now): string {
		if (!is_int($entry['created'] ?? null) || !is_int($entry['expires'] ?? null) ||
			$entry['created'] < 1 || $entry['created'] > $now || $entry['expires'] <= $now) {
			return 'unclassified';
		}
		if (!array_key_exists('retention', $entry)) { return 'strict-only'; }
		$version = $entry['retention']['version'] ?? null;
		if (in_array($version, [1, 2], true)) { return 'legacy-seal'; }
		if ($version !== 3 || !$global) { return 'unclassified'; }
		if (array_key_exists('publication_source_expires', $entry)) {
			if (array_key_exists('_interlanguage_html', (array)($entry['metadata'] ?? []))) { return 'unclassified'; }
			$source = FileReplayPolicy::sourceDeadline($entry);
			if ($source === null) { return 'unclassified'; }
			return $source <= $now ? 'independent-elapsed' : 'independent-pending';
		}
		$proof = $entry['metadata']['_graph_html'] ?? null;
		$pair = $entry['metadata']['_interlanguage_html'] ?? null;
		if (array_key_exists('_interlanguage_html', (array)($entry['metadata'] ?? []))) {
			if (($entry['identity']['format'] ?? null) !== InterlanguageReadingEnvelope::FORMAT ||
				$proof !== null || !is_array($pair) ||
				array_key_exists('publication_source_expires', $entry)) { return 'unclassified'; }
			$proof = ['expires' => $pair['file_expires'] ?? null, 'retained_html' => $pair];
		}
		if (is_array($proof) && array_key_exists('retained_html', $proof)) {
			$original = $proof['retained_html'];
			if (!is_array($original) || ($original['version'] ?? null) !== 1 ||
				!is_int($original['created'] ?? null) || !is_int($original['source_expires'] ?? null) ||
				!is_int($proof['expires'] ?? null) ||
				$original['created'] < 1 || $original['created'] > $entry['created'] ||
				$original['source_expires'] <= $original['created'] ||
				$original['source_expires'] > $proof['expires'] || $entry['expires'] > $proof['expires']) {
				return 'unclassified';
			}
			$source = $original['source_expires'];
			if ($source >= $entry['expires']) { return 'v3-no-separation'; }
			if ($source <= $entry['created']) { return 'derived-after-source'; }
			return $source <= $now ? 'derived-elapsed' : 'derived-pending';
		}
		return 'v3-no-separation';
	}

	private static function durabilityForAdmitted(array $entry, Title $title, string $kind): string {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
		$global = $epoch !== null && ($entry['retention']['security_epoch'] ?? null) === $epoch &&
			$config->get(GraphFileRetention::CONFIG) === true && FileReplayPolicy::indirectEnabled() &&
			LiteralFileReplayReview::forAuthenticatedEntry($config, $entry, $kind, $title->getNamespace()) === null;
		return self::admittedDurability($entry, $global, time());
	}

	/**
	 * Native positive-pair admission before the ordinary candidate, just
	 * as Article does. Only a fixed classification escapes the handoff.
	 * An existing file that cannot be admitted is conservatively uncertain:
	 * the native reader does not distinguish contention from proof refusal.
	 */
	private static function observePairHtml(HtmlStore $store, $config, Title $title, array $identity,
		string $exact, ?string $profile): array {
		if ($config->get(InterlanguageHtmlReplay::CONFIG) === false) { return ['state' => 'disabled']; }
		$pairIdentity = array_replace($identity, ['format' => InterlanguageHtmlEnvelope::FORMAT]);
		$variant = InterlanguageHtmlReplay::variant($profile ?? $exact);
		$dir = self::invoke(HtmlStore::class, 'pageDirectory', $store, $title->getDBkey(), false);
		$path = self::invoke(HtmlStore::class, 'variantPath', null, $dir, $variant, $pairIdentity);
		clearstatcache(true, $path);
		if (!is_file($path)) { return ['state' => 'missing']; }
		$skin = $identity['skin'];
		$profileReady = static fn(): bool =>
			InterlanguageHtmlReplay::profileAllowed($config, $skin, $profile) &&
			(!GraphHtmlProfile::standardRequired($config, $skin) || $profile !== null) &&
			GraphHtmlProfile::forPrewarm($config, $title, $skin, $identity['contract'], $exact, $identity) === $profile;
		if (!$profileReady()) { return ['state' => 'unavailable']; }
		$observation = ['state' => 'unavailable'];
		$hit = InterlanguageHtmlReplay::consume($store, $title, $pairIdentity, $variant,
			static function (array $entry) use (&$observation): void {
				$observation = ['state' => 'admitted', 'durability' =>
					self::admittedDurability($entry, InterlanguageHtmlEnvelope::durable($entry), time())];
			}, null, $profileReady);
		return $hit ? $observation : ['state' => 'unavailable'];
	}

	/** Observes canonical prewarm variants, not request-level cache eligibility. */
	private static function observe(Title $title, array $page, bool $argument, array &$durability): array {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$lang = $config->get('LanguageCode');
		$server = $config->get('Server');
		$contract = GraphReadReview::configuredContract($lang);
		if ($contract === null || !GraphRenderCache::enabled() ||
			!$config->get('UseFileCache') || !$config->get('MinervaFileCacheEnabled') ||
			!$config->get('WikidebatesReadingFragments') ||
			!self::invoke(GraphHtmlCache::class, 'supported', null, RequestContext::getMain()->getOutput())) {
			throw new \RuntimeException('Reviewed cache services unavailable');
		}
		$id = $page['pageId']; $rev = $page['revisionId']; $touched = $page['touched'];
		$key = $title->getPrefixedDBkey();
		$skin = $config->get('DefaultSkin');
		if (!in_array($skin, ['vector', 'vector-2022'], true)) {
			throw new \RuntimeException('Unsupported default Vector skin');
		}
		$url = $title->getFullURL();
		$html = FileHooks::store($config);
		$result = [];
		$standard = GraphHtmlProfile::standardMobileEnabled($config);
		$targets = ['vector' => [$skin, VectorCacheEligibility::REVIEWED_DESKTOP_UA]] +
			($standard ? ['minerva' => ['minerva', Prewarm::userAgent('android')]] : [
				'minerva_android' => ['minerva', Prewarm::userAgent('android')],
				'minerva_iphone' => ['minerva', Prewarm::userAgent('iphone')],
			]);
		foreach ($targets as $name => [$actualSkin, $ua]) {
			$variant = GraphHtmlCache::prewarmVariant($url, $server, $lang, $actualSkin, $ua);
			if ($variant === null) { $result[$name] = 'unavailable'; continue; }
			$identity = self::invoke(GraphHtmlCache::class, 'identity', null, $config, $contract,
				$actualSkin, $id, $rev, $touched);
			$profile = GraphHtmlProfile::forPrewarm($config, $title, $actualSkin, $contract, $variant, $identity);
			if (GraphHtmlProfile::standardRequired($config, $actualSkin) && $profile === null) {
				$result[$name] = 'unavailable';
				continue;
			}
			$pairObservation = self::observePairHtml($html, $config, $title, $identity, $variant, $profile);
			if ($pairObservation['state'] === 'admitted') {
				$result[$name] = 'admitted';
				$durability[$name] = $pairObservation['durability'];
				continue;
			}
			$variant = $profile ?? $variant;
			[$state, $entry] = self::snapshot($html, $key, $variant, $identity);
			if (in_array($state, ['missing', 'invalid'], true)) {
				$approval = GraphHtmlProfile::transitionApproval($config, $title, $actualSkin, $contract, $profile, $identity);
				if ($approval !== null) {
					[$oldState, $oldEntry] = self::snapshot($html, $key, $approval['variant'], $identity);
					if ($oldState === 'candidate' && GraphHtmlProfile::transitionMatches($approval, $oldEntry)) {
						$state = $oldState;
						$entry = $oldEntry;
					}
				}
			}
			$pairIsolation = $config->get(InterlanguageHtmlReplay::CONFIG) !== false &&
				$config->get(InterlanguageHtmlPublication::CONFIG) === true;
			$result[$name] = $state === 'candidate' ?
				((!$pairIsolation || ($entry['retention']['version'] ?? null) === 3) &&
					self::invoke(GraphHtmlCache::class, 'admits', null, $entry, $title, $identity) ? 'admitted' : 'proof-refused')
				: $state;
			if ($result[$name] !== 'admitted' && GraphHtmlCache::replacementEnabled($config, $title)) {
				[$secondState, $second] = self::snapshot($html, $key, $variant, $identity, true);
				if ($secondState === 'candidate' &&
					self::invoke(GraphHtmlCache::class, 'admits', null, $second, $title, $identity)) {
					$entry = $second;
					$result[$name] = 'admitted';
				} elseif (in_array($secondState, ['busy', 'unavailable'], true)) {
					$result[$name] = $secondState;
				}
			}
			if ($result[$name] !== 'admitted' && $pairObservation['state'] === 'unavailable') {
				$result[$name] = 'unavailable';
			}
			if ($result[$name] === 'admitted') {
				$durability[$name] = self::durabilityForAdmitted($entry, $title, 'html');
			}
		}
		if ($argument) {
			// A genuine native Reading HIT precedes the ordinary reader.
			// Observe the same pair candidate, never prepare or render it.
			$context = new \MediaWiki\Context\RequestContext();
			$context->setUser($services->getUserFactory()->newAnonymous());
			$context->setLanguage($services->getContentLanguage());
			$context->setTitle($title);
			$context->setRequest(new \MediaWiki\Request\FauxRequest());
			$pairObservation = InterlanguageReadingReplay::observeExisting($context, $title);
			if ($pairObservation['state'] === 'admitted') {
				$result['reading'] = 'admitted';
				$durability['reading'] = $pairObservation['durability'];
				return $result;
			}
			// This is the exact canonical no-cookie fragment identity for the
			// pinned FragmentService, not a call to its generating read().
			$parts = parse_url($server);
			if (!isset($parts['scheme'], $parts['host'])) {
				$result['reading'] = 'unavailable';
				return $result;
			}
			$host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
			$variant = json_encode([$lang, $server, $parts['scheme'], strtolower($host), ''], JSON_THROW_ON_ERROR);
			$identity = ['pageid' => $id, 'revision' => $rev, 'touched' => $touched,
				'epoch' => $config->get('WikidebatesReadingCacheEpoch'), 'coreEpoch' => $config->get('CacheEpoch'),
				'format' => 5, 'sourceEpoch' => $config->get('MinervaFileCacheEpoch'), 'graphContract' => $contract];
			$store = self::invoke(FragmentService::class, 'openStore', null, false);
			[$state, $entry] = $store ? self::snapshot($store, $key, $variant, $identity) : ['missing', null];
			$result['reading'] = $state === 'candidate' ?
				(self::invoke(FragmentService::class, 'graphEntryAdmitted', null, $entry, true, $title, $identity, $variant) ?
					'admitted' : 'proof-refused') : $state;
			if ($store && $result['reading'] !== 'admitted' && GraphHtmlCache::replacementEnabled($config, $title)) {
				[$secondState, $second] = self::snapshot($store, $key, $variant, $identity, true);
				if ($secondState === 'candidate' && self::invoke(FragmentService::class, 'graphEntryAdmitted', null,
					$second, true, $title, $identity, $variant)) {
					$entry = $second;
					$result['reading'] = 'admitted';
				} elseif (in_array($secondState, ['busy', 'unavailable'], true)) {
					$result['reading'] = $secondState;
				}
			}
			if ($result['reading'] === 'admitted') {
				$durability['reading'] = self::durabilityForAdmitted($entry, $title, 'reading');
			} elseif ($pairObservation['state'] === 'unavailable') {
				$result['reading'] = 'unavailable';
			}
		}
		return $result;
	}

	/** Joint durability counts are subsets of actual all-admitted pages. */
	public static function durableJoint(array $result, array $durability, bool $argument, bool $standard): array {
		if (self::jointState($result, $argument, $standard) !== 'all-admitted' ||
			count($result) !== count($durability) || array_diff_key($result, $durability)) {
			return ['all-durable' => false, 'all-durable-source-elapsed' => false];
		}
		$elapsed = ['independent-elapsed', 'derived-elapsed', 'derived-after-source'];
		$durable = [...$elapsed, 'independent-pending', 'derived-pending'];
		return [
			'all-durable' => array_diff($durability, $durable) === [],
			'all-durable-source-elapsed' => array_diff($durability, $elapsed) === []
		];
	}

	/** Classify actual paired page admission, never infer it from marginals. */
	public static function jointState(array $result, bool $argument, bool $standard = false): string {
		$required = $standard ? ['vector', 'minerva'] : ['vector', 'minerva_android', 'minerva_iphone'];
		if ($argument) { $required[] = 'reading'; }
		if (count($result) !== count($required)) { return 'uncertain'; }
		$admitted = 0;
		foreach ($required as $variant) {
			$state = $result[$variant] ?? null;
			if (!in_array($state, ['admitted', 'missing', 'invalid', 'proof-refused'], true)) {
				return 'uncertain';
			}
			$admitted += (int)($state === 'admitted');
		}
		return $admitted === count($required) ? 'all-admitted' :
			($admitted === 0 ? 'none-admitted' : 'some-admitted');
	}

	/**
	 * Bounded stratified canonical cache observation. Never invoke a renderer,
	 * publish a file, or advance a checkpoint. Call under the Farm shared
	 * deployment lock, with the reviewed graph context checked before/after.
	 */
	public static function sampleHtml(string $seed, int $budget = 20): array {
		if (PHP_SAPI !== 'cli' || $budget < 1 || $budget > 60 ||
			!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $seed)) {
			throw new \InvalidArgumentException('Invalid bounded coverage sample');
		}
		self::verifyRelease();
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ((FileReplayPolicy::configured($config->get(FileReplayPolicy::CONFIG)) ||
			LiteralFileReplayReview::readBase($config) !== null) &&
			!method_exists(HtmlStore::class, 'validatedSealedCandidate')) {
			throw new \RuntimeException('Cross-release coverage requires the reviewed companion HTML Store');
		}
		$standard = GraphHtmlProfile::standardMobileEnabled($config);
		$size = 200;
		$started = microtime(true);
		$services = MediaWikiServices::getInstance();
		$db = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
		$category = ArgumentCategory::dbKey($services->getMainConfig());
		// Select only IDs and category membership. No parser, HTTP request,
		// revision text, random SQL sort, journal acknowledgement or cache fill.
		$rows = $db->newSelectQueryBuilder()->select(['page_id', 'cl_from'])->from('page')
			->leftJoin('categorylinks', null, 'cl_from=page_id AND cl_to=' . $db->addQuotes($category))
			->where(['page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
			->limit(100001)->caller(__METHOD__)->fetchResultSet();
		$sample = ['arguments' => [], 'other' => []];
		$population = ['arguments' => 0, 'other' => 0];
		foreach ($rows as $row) {
			$group = $row->cl_from === null ? 'other' : 'arguments';
			$population[$group]++;
			if (array_sum($population) > 100000) { throw new \RuntimeException('Population exceeds audit bound'); }
			$id = (int)$row->page_id;
			$rank = hash('sha256', $seed . ':' . $id) . ':' . $id;
			$sample[$group][$rank] = $id;
			if (count($sample[$group]) > $size) {
				ksort($sample[$group], SORT_STRING);
				array_pop($sample[$group]);
			}
		}
		$report = [];
		$work = [];
		foreach ($sample as $group => $items) {
			ksort($items, SORT_STRING);
			$report[$group] = ['population' => $population[$group], 'selected' => count($items),
				'checked' => 0, 'excluded_or_changed' => 0, 'variants' => [],
				'admitted_durability' => [],
				'durable_joint' => ['all-durable' => 0, 'all-durable-source-elapsed' => 0],
				'joint' => ['all-admitted' => 0, 'some-admitted' => 0, 'none-admitted' => 0, 'uncertain' => 0]];
			foreach ($items as $rank => $id) { $work[$rank] = [$group, $id]; }
		}
		ksort($work, SORT_STRING);
		$complete = true;
		foreach ($work as [$group, $id]) {
			if (microtime(true) - $started >= $budget) { $complete = false; break; }
			$row = $db->newSelectQueryBuilder()->select(['page_id', 'page_namespace', 'page_title',
				'page_latest', 'page_touched', 'page_is_redirect'])->from('page')
				->where(['page_id' => $id, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
				->caller(__METHOD__)->fetchRow();
			$title = $row ? Title::newFromRow($row) : null;
			$page = $title ? AnonymousCacheSafety::forTitle($title) : null;
			if (!$page || $page['pageId'] !== $id ||
				$page['revisionId'] !== (int)$row->page_latest || $page['touched'] !== (string)$row->page_touched ||
				ArgumentCategory::containsPage($db, $id, $category) !== ($group === 'arguments')) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$durability = [];
			$result = self::observe($title, $page, $group === 'arguments', $durability);
			if (AnonymousCacheSafety::forTitle($title) !== $page ||
				ArgumentCategory::containsPage($db, $id, $category) !== ($group === 'arguments')) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$report[$group]['checked']++;
			$report[$group]['joint'][self::jointState($result, $group === 'arguments', $standard)]++;
			foreach (self::durableJoint($result, $durability, $group === 'arguments', $standard) as $state => $yes) {
				$report[$group]['durable_joint'][$state] += (int)$yes;
			}
			foreach ($durability as $variant => $state) {
				$report[$group]['admitted_durability'][$variant][$state] =
					($report[$group]['admitted_durability'][$variant][$state] ?? 0) + 1;
			}
			foreach ($result as $variant => $state) {
				$report[$group]['variants'][$variant][$state] =
					($report[$group]['variants'][$variant][$state] ?? 0) + 1;
			}
		}
		return ['seed' => $seed, 'complete' => $complete, 'groups' => $report,
			'duration_seconds' => round(microtime(true) - $started, 3)] +
			($standard ? ['mobile_profile' => 'standard'] : []);
	}
}
