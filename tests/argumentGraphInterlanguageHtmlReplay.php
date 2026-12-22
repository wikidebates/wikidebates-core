<?php

namespace MediaWiki\Title {
	class Title {
		public function getNamespace(): int { return 0; }
		public function canExist(): bool { return true; }
		public function isExternal(): bool { return false; }
		public function getFragment(): string { return ''; }
		public function getDBkey(): string { return 'Peer'; }
		public function getText(): string { return 'Peer'; }
	}
}
namespace MediaWiki\Extension\MinervaFileCache {
	class Store {
		public const INDIRECT_GENERATION_VERSION = 1;
		public const INTERLANGUAGE_DURABLE_VERSION = 1;
		public const SOURCE_VISIBILITY_GUARD_VERSION = 1;
		public ?array $entry = null;
		public bool $generation = true;
		public int $reads = 0;
		public bool $inHandoff = false;
		public function readInterlanguageCandidate($page, $variant, $identity): ?array {
			$this->reads++;
			return $this->entry;
		}
		public ?string $observedGeneration = null;
		public ?string $retained = null;
		public function readInterlanguageSnapshot($page, $variant, $identity, $durable): ?array {
			$this->reads++;
			return $this->entry === null ? null : ['entry' => $this->entry,
				'generation' => $this->observedGeneration ?? $this->entry['generation']];
		}
		public function withInterlanguageGeneration($page, $generation, $handoff, $retained = null): bool {
			if (!$this->generation || ($this->observedGeneration !== null && $generation !== $this->observedGeneration) ||
				$retained !== $this->retained) { return false; }
			$this->inHandoff = true;
			try { return $handoff() === true; }
			finally { $this->inHandoff = false; }
		}
	}
	class Hooks { public static function invalidateTitle(): void {} }
}
namespace MediaWiki\Extension\Wikidebates\ArgumentGraph {
	class GraphReadReview {
		public static bool $epoch = true;
		public static function configuredContract($lang): string { return str_repeat('c', 64); }
		public static function currentEpochMatches($contract, $epoch, $until): bool { return self::$epoch; }
	}
	class GraphRenderCache {
		public static bool $admit = true;
		public static function enabled(): bool { return true; }
		public static function admits(...$args): bool { return self::$admit; }
	}
}
namespace MediaWiki\Extension\Wikidebates\Reading {
	class GraphHtmlCache { public const CONFIG = 'html'; }
	class GraphHtmlProfile {
		public static function standardRequired($config, string $skin): bool {
			return $config->get('standard-' . $skin) === true;
		}
	}
	class GraphFileRetention {
		public const CONFIG = 'retention';
		public static bool $durableAdmit = true;
		public static int $checks = 0;
		public static function admitsAuthenticatedInterlanguage(...$args): bool {
			self::$checks++;
			return self::$durableAdmit;
		}
	}
	class FileTransclusionWitness {
		public static bool $public = true;
		public static function valid($sources): bool { return $sources === []; }
		public static function stillPublic($sources): bool { return self::$public && self::valid($sources); }
	}
}
namespace MediaWiki\WikiMap {
	class WikiMap { public static function getCurrentWikiId(): string { return 'enWiki'; } }
}
namespace MediaWiki {
	class MediaWikiServices {
		public static array $settings = [];
		public static function getInstance(): self { return new self(); }
		public function getMainConfig(): self { return $this; }
		public function get($key): mixed { return self::$settings[$key] ?? null; }
	}
}
namespace {
	use MediaWiki\Extension\MinervaFileCache\Store;
	use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
	use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
	use MediaWiki\Extension\Wikidebates\Reading\FileSecurityFence as Local;
	use MediaWiki\Extension\Wikidebates\Reading\InterlanguageReplayFence as Pair;
	use MediaWiki\Extension\Wikidebates\Reading\InterlanguageHtmlEnvelope as Envelope;
	use MediaWiki\Extension\Wikidebates\Reading\InterlanguageHtmlReplay as Replay;
	use MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy as Policy;
	use MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness;
	use MediaWiki\Extension\Wikidebates\Reading\GraphFileRetention;
	use MediaWiki\MediaWikiServices as Services;
	use MediaWiki\Title\Title;

	define('NS_MAIN', 0);
	class NativeGuard {
		public const WIKIDEBATES_INTERLANGUAGE_VISIBILITY_GUARD_VERSION = 1;
		public const WIKIDEBATES_SOURCE_HISTORY_GUARD_VERSION = 1;
	}
	foreach (['RevDelList', 'MediaWiki\\Page\\DeletePage', 'MediaWiki\\Page\\MovePage',
		'MediaWiki\\Page\\MergeHistory'] as $name) { class_alias(NativeGuard::class, $name); }
	class InterlanguagePrivatePairTransport {
		public static ?array $source = null;
		public static int $calls = 0;
		public static function observe($socket, $pair, $id, $title, $key): ?array {
			self::$calls++;
			return self::$source;
		}
	}
	class InterlanguageDirectPairObservation {
		public static bool $admit = true;
		public static function dependent($source, $title): ?array {
			return self::$admit ? ['wiki' => 'enWiki', 'pageid' => 12, 'revision' => 34,
				'namespace' => 0, 'title' => 'Peer', 'source' => $source] : null;
		}
	}
	foreach (['FileSecurityFence', 'InterlanguageReplayFence', 'FileReplayPolicy',
		'FileReplayIdentity', 'FilePublicationSeal', 'InterlanguageHtmlEnvelope',
		'InterlanguageHtmlReplay'] as $file) {
		require_once __DIR__ . '/../src/Reading/' . $file . '.php';
	}
	function checkReplay(bool $ok, string $message): void {
		if (!$ok) { throw new RuntimeException($message); }
	}
	$root = sys_get_temp_dir() . '/wd-ill-replay-' . bin2hex(random_bytes(8));
	mkdir($root, 0700);
	try {
		$epochs = ['frWiki' => str_repeat('a', 64), 'enWiki' => str_repeat('b', 64)];
		$localEpoch = str_repeat('d', 64);
		foreach ($epochs as $wiki => $epoch) {
			checkReplay(Local::rotate($root, Pair::marker($wiki), null, $epoch), 'Pair marker');
		}
		checkReplay(Local::rotate($root, 'enWiki', null, $localEpoch), 'Local marker');
		$secret = random_bytes(32);
		$key = random_bytes(32);
		file_put_contents($root . '/key', $key);
		chmod($root . '/key', 0600);
		$review = ['version' => 1, 'source_wiki' => 'frWiki', 'source_language' => 'fr',
			'dependent_wiki' => 'enWiki', 'dependent_language' => 'en',
			'socket' => $root . '/socket', 'key_path' => $root . '/key'];
		Services::$settings = [
			Replay::CONFIG => $review, Pair::CONFIG => ['version' => 1, 'directory' => $root, 'epochs' => $epochs],
			Policy::CONFIG => ['security_epoch' => $localEpoch, 'legacy_sources' => []],
			Policy::INDIRECT_CONFIG => $localEpoch, 'html' => true, 'retention' => true,
			'SecretKey' => $secret, 'LanguageCode' => 'en', 'MinervaFileCacheDirectory' => $root,
			'MinervaFileCacheEpoch' => 'file', 'CacheEpoch' => 'core',
		];
		$identity = ['format' => Envelope::FORMAT, 'pageid' => 12, 'revision' => 34, 'touched' => '20261215010000',
			'epoch' => 'file', 'coreEpoch' => 'core', 'contract' => str_repeat('c', 64), 'skin' => 'vector'];
		$source = ['version' => 1, 'wiki' => 'frWiki', 'language' => 'fr', 'pageid' => 8, 'revision' => 9,
			'title' => 'Source', 'peer_language' => 'en', 'peer_title' => 'Peer'];
		InterlanguagePrivatePairTransport::$source = $source;
		$pair = InterlanguageDirectPairObservation::dependent($source, new Title());
		$body = '<html>Original bytes</html>';
		$stamp = ['namespace' => 0, 'title' => 'Peer', 'revision' => 34, 'reason' => 'page-view',
			'version' => 2, 'contract' => $identity['contract'], 'epoch' => null, 'valid_until' => null,
			'nodes' => [], 'recent_sample' => null];
		$unsigned = ['generation' => str_repeat('e', 32), 'identity' => $identity, 'created' => time(),
			'expires' => time() + 120, 'variant' => 'exact', 'body' => $body, 'headers' => [],
			'reviewed_proof' => Envelope::proof($body, $stamp, Envelope::binding($pair, $epochs))];
		$sign = static fn(array $entry): array => $entry + [
			'retention' => Envelope::createSeal($entry, 'enWiki', 'Peer', 'exact', $secret, $localEpoch, [])
		];
		$store = new Store();
		$saved = $sign($unsigned);
		$store->entry = $saved;
		$seen = 0;
		$handoff = static function (array $entry) use (&$seen, $saved, $root, $epochs, $localEpoch): void {
			checkReplay($entry === $saved, 'Original bytes and metadata only');
			foreach ($epochs as $wiki => $epoch) {
				checkReplay(!Local::withdraw($root, Pair::marker($wiki), $epoch), 'Both pair leases held at handoff');
			}
			checkReplay(!Local::withdraw($root, 'enWiki', $localEpoch), 'Local lease held at handoff');
			$seen++;
		};
		$consume = static fn() => Replay::consume($store, new Title(), $identity, 'exact', $handoff);
		$reject = static function (string $why) use ($consume, &$seen): void {
			checkReplay(!$consume() && $seen === 1, $why);
		};
		Services::$settings[Replay::CONFIG] = false;
		checkReplay(!$consume() && $store->reads === 0, 'Disabled default never reads');
		Services::$settings[Replay::CONFIG] = $review;
		$config = Services::getInstance();
		checkReplay(Replay::profileAllowed($config, 'vector', null) &&
			!Replay::profileAllowed($config, 'vector', 'shared'), 'No shared pair review by default');
		Services::$settings['standard-vector'] = true;
		checkReplay(!Replay::profileAllowed($config, 'vector', 'shared'), 'Ordinary standard approval alone insufficient');
		Services::$settings[Replay::PROFILE_CONFIG] = $localEpoch;
		checkReplay(Replay::profileAllowed($config, 'vector', 'shared') &&
			!Replay::profileAllowed($config, 'minerva', 'shared'), 'Require actual standard profile on this skin');
		Services::$settings[Replay::PROFILE_CONFIG] = str_repeat('f', 64);
		checkReplay(!Replay::profileAllowed($config, 'vector', 'shared'), 'Wrong shared profile security epoch');
		Services::$settings[Replay::PROFILE_CONFIG] = false;
		checkReplay($consume() && $seen === 1 && InterlanguagePrivatePairTransport::$calls === 1 &&
			$store->entry === $saved, 'Exact original handed off with one transport exchange');
		$store->entry = null;
		$reject('Missing original');
		$store->entry = array_replace($saved, ['body' => 'tampered']);
		$calls = InterlanguagePrivatePairTransport::$calls;
		$reject('Tampered file');
		checkReplay(InterlanguagePrivatePairTransport::$calls === $calls, 'No source call before MAC verification');
		$store->entry = $saved;
		InterlanguagePrivatePairTransport::$source = array_replace($source, ['revision' => 10]);
		$reject('Source revision drift');
		InterlanguagePrivatePairTransport::$source = $source;
		InterlanguageDirectPairObservation::$admit = false;
		$reject('Dependent observation denied');
		InterlanguageDirectPairObservation::$admit = true;
		FileTransclusionWitness::$public = false;
		$reject('Historical source revoked');
		FileTransclusionWitness::$public = true;
		GraphRenderCache::$admit = false;
		$reject('Graph veto');
		GraphRenderCache::$admit = true;
		$store->generation = false;
		$reject('Generation changed after observation');
		$store->generation = true;
		checkReplay(!Replay::consume($store, new Title(), $identity, 'exact', $handoff,
			static fn(): bool => false) && $seen === 1,
			'Late local response veto never starts handoff');
		checkReplay(!Replay::consume($store, new Title(), $identity, 'exact', $handoff,
			null, static fn(): bool => false) && $seen === 1,
			'Late native profile veto never starts handoff');
		$graph = $unsigned;
		$graph['reviewed_proof']['stamp']['epoch'] = 7;
		$graph['reviewed_proof']['stamp']['valid_until'] = $unsigned['expires'];
		$graph['reviewed_proof']['stamp']['nodes'] = [['id' => 12, 'title' => 'Peer', 'revision' => 34]];
		$store->entry = $sign($graph);
		GraphReadReview::$epoch = false;
		$reject('Original graph epoch unavailable');
		GraphReadReview::$epoch = true;
		$store->entry = $saved;
		chmod($root . '/key', 0644);
		$reject('Public transport key refused');
		chmod($root . '/key', 0600);
		Services::$settings[Policy::INDIRECT_CONFIG] = false;
		$reject('Missing independent all-source review');
		Services::$settings[Policy::INDIRECT_CONFIG] = $localEpoch;

		$durableUnsigned = array_replace($unsigned, ['expires' => time() + 1800,
			'publication_source_expires' => time() + 90, 'retained_generation' => $unsigned['generation']]);
		$durable = $durableUnsigned + ['retention' => Envelope::createSeal(
			$durableUnsigned, 'enWiki', 'Peer', 'exact', $secret, $localEpoch, [], true)];
		$store->entry = $durable;
		$reject('No durable approval by default');
		Services::$settings[Replay::DURABLE_CONFIG] = $localEpoch;
		$reject('Ordinary independent deadline approval also mandatory');
		Services::$settings[Policy::DEADLINE_CONFIG] = $localEpoch;
		$store->observedGeneration = str_repeat('f', 32);
		$store->retained = $unsigned['generation'];
		$touched = array_replace($identity, ['touched' => '20261215020000']);
		$durableEmits = 0;
		$durableHandoff = static function (array $entry) use ($durable, &$durableEmits): void {
			checkReplay($entry === $durable, 'No relabel or re-sign on durable HIT');
			$durableEmits++;
		};
		$durableConsume = static fn(): bool => Replay::consume($store, new Title(), $touched, 'exact', $durableHandoff);
		GraphRenderCache::$admit = false;
		checkReplay($durableConsume() && $durableEmits === 1 && GraphFileRetention::$checks === 1,
			'Use approved historical predicate instead of fresh graph proof, both generations held');
		GraphFileRetention::$durableAdmit = false;
		checkReplay(!$durableConsume() && $durableEmits === 1, 'Historical source or graph veto retained');
		GraphFileRetention::$durableAdmit = true;
		InterlanguagePrivatePairTransport::$source = array_replace($source, ['revision' => 10]);
		checkReplay(!$durableConsume() && $durableEmits === 1, 'Durable never relaxes foreign revision');
		InterlanguagePrivatePairTransport::$source = $source;

		// New derivative scope uses the real admission and visibility locks,
		// but must not run extraction or a second native observation under
		// the short HTML Store lock. No successful scope without commit.
		$sourceReads = $store->reads;
		$transportCalls = InterlanguagePrivatePairTransport::$calls;
		$checks = GraphFileRetention::$checks;
		$profileChecks = 0;
		$profileReady = static function () use (&$profileChecks): bool { $profileChecks++; return true; };
		$derivations = 0;
		$commits = 0;
		$realCommit = static function () use ($store, $root, $epochs, $localEpoch, &$commits): bool {
			checkReplay($store->inHandoff, 'Short HTML generation lock spans commit');
			foreach ($epochs as $wiki => $epoch) {
				checkReplay(!Local::withdraw($root, Pair::marker($wiki), $epoch), 'Pair locks held during commit');
			}
			checkReplay(!Local::withdraw($root, 'enWiki', $localEpoch), 'Local lock held during commit');
			$commits++;
			return true;
		};
		$derive = static function (array $entry, callable $scope) use ($store, $durable, $root, $epochs,
			$localEpoch, $realCommit, &$derivations): void {
			checkReplay($entry === $durable && !$store->inHandoff, 'Extraction receives original outside Store lock');
			foreach ($epochs as $wiki => $epoch) {
				checkReplay(!Local::withdraw($root, Pair::marker($wiki), $epoch), 'Pair locks held during extraction');
			}
			checkReplay(!Local::withdraw($root, 'enWiki', $localEpoch), 'Local lock held during extraction');
			$derivations++;
			checkReplay($scope($realCommit) && !$scope($realCommit), 'Exactly one synchronous commit');
		};
		$withSource = static fn(callable $derive, ?callable $profile = null): bool =>
			Replay::withDurableSource($store, new Title(), $touched, 'exact', $profile ?? $profileReady, $derive);
		checkReplay($withSource($derive) && $derivations === 1 && $commits === 1 &&
			$store->reads === $sourceReads + 1 && InterlanguagePrivatePairTransport::$calls === $transportCalls + 2 &&
			GraphFileRetention::$checks === $checks + 2 && $profileChecks === 2,
			'One original read, two live pair/source/profile checks, one commit');
		checkReplay(!$withSource(static fn() => true) && $commits === 1, 'No scope success without commit');
		$escaped = null;
		checkReplay(!$withSource(static function (array $entry, callable $scope) use (&$escaped): void {
			$escaped = $scope;
		}) && !$escaped($realCommit) && $commits === 1, 'No deferred scope outside visibility leases');
		foreach (['foreign', 'history', 'profile', 'generation'] as $veto) {
			$profileOk = true;
			$profile = static function () use (&$profileOk): bool { return $profileOk; };
			checkReplay(!$withSource(static function (array $entry, callable $scope) use ($veto, $source,
				$store, $realCommit, &$profileOk): void {
				switch ($veto) {
					case 'foreign':
						InterlanguagePrivatePairTransport::$source = array_replace($source, ['revision' => 10]);
						break;
					case 'history':
						GraphFileRetention::$durableAdmit = false;
						break;
					case 'profile':
						$profileOk = false;
						break;
					case 'generation':
						$store->generation = false;
						break;
				}
				checkReplay(!$scope($realCommit), 'Final source veto ' . $veto);
			}, $profile) && $commits === 1, 'No publication across ' . $veto . ' drift');
			InterlanguagePrivatePairTransport::$source = $source;
			GraphFileRetention::$durableAdmit = true;
			$store->generation = true;
		}
		$store->entry = $saved;
		checkReplay(!Replay::withDurableSource($store, new Title(), $identity, 'exact', $profileReady, $derive) &&
			$derivations === 1, 'Strict original never enters derivation scope');
		$store->entry = $durable;
		echo "INTERLANGUAGE_DURABLE_SOURCE_SCOPE=PASS\n";
		$store->retained = str_repeat('0', 32);
		checkReplay(!$durableConsume() && $durableEmits === 1, 'Hard generation refusal at handoff');
		$store->retained = null;
		$store->observedGeneration = null;
		$store->entry = $saved;
		checkReplay(!$durableConsume(), 'Strict predecessor not promoted across touched');
		GraphRenderCache::$admit = true;
		Services::$settings[Replay::DURABLE_CONFIG] = false;
		echo "INTERLANGUAGE_DURABLE_HANDOFF=PASS\n";
		try {
			Replay::consume($store, new Title(), $identity, 'exact', static function (): never {
				throw new LogicException('disposable handoff exception');
			});
			throw new RuntimeException('Handoff exception was swallowed');
		} catch (LogicException $error) {
			checkReplay($error->getMessage() === 'disposable handoff exception', 'No fallback after handoff begins');
		}
		checkReplay(Local::withdraw($root, Pair::marker('frWiki'), $epochs['frWiki']),
			'Pair locks released on exception');
		$reject('Revoked source marker');
		checkReplay(Local::withdraw($root, 'enWiki', $localEpoch), 'Local lock released on exception');
		echo "INTERLANGUAGE_STRICT_FILE_HANDOFF=PASS\n";
	} finally {
		foreach (scandir($root) as $name) {
			if ($name !== '.' && $name !== '..') { unlink($root . '/' . $name); }
		}
		rmdir($root);
	}
}
