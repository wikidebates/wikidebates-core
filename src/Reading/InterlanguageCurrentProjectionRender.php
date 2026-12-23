<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\WikiMap\WikiMap;

/**
 * Experimental, request-local composition of a CURRENT positive direct pair.
 *
 * The supplied pair must come from an authenticated source observation.
 * This class does not authenticate that remote observation. The enclosing
 * coordinator must retain both leases across fresh authenticated source
 * observations before/after composition, and any eventual publication.
 *
 * Owns an additional local bilateral lease across native skin/SEO rendering.
 * Re-emits only a matching positive projection; never repairs a mismatched
 * original, modifies its ParserOutput, or stamps an old file as a new render.
 * No normal-path hooks, graph admission, file writes or HIT-path operations.
 */
final class InterlanguageCurrentProjectionRender {
	private InterlanguageFinalOutputWitness $witness;
	private bool $compositionAttempted = false;
	private bool $composed = false;
	private bool $finished = false;
	private ?array $graphIdentity = null;
	private ?array $graphStamp = null;
	private int $sourceExpires = 0;
	private bool $graphObserved = false;

	private function __construct(private readonly OutputPage $out,
		private readonly array $observation, private array $handles) {
		$this->witness = new InterlanguageFinalOutputWitness($out, $observation);
	}

	/** Refuse a stale dependent pair or unavailable local bilateral lease. */
	public static function begin(OutputPage $out, array $observation): ?self {
		$handles = null;
		try {
			$source = $observation['source'] ?? null;
			if (!is_array($source) || !is_string($source['wiki'] ?? null) ||
				($observation['wiki'] ?? null) !== WikiMap::getCurrentWikiId()) {
				return null;
			}
			$handles = InterlanguageReplayFence::acquireForPair($out->getConfig(),
				$source['wiki'], $observation['wiki']);
			if ($handles === null) { return null; }
			$scope = new self($out, $observation, $handles);
			$handles = null; // ownership transferred
			if (!$scope->currentPair()) {
				$scope->close();
				return null;
			}
			// Only the fully registered reviewed Core can supply a real graph
			// candidate. The earlier projection-only path stays independent.
			$scope->graphIdentity = $scope->currentGraphIdentity();
			return $scope;
		} catch (\Throwable $error) {
			return null;
		} finally {
			if ($handles !== null) { InterlanguageReplayFence::release($handles); }
		}
	}

	/** Every actual original ParserOutput; no caller-supplied source manifest. */
	public function observe(ParserOutput $output): void {
		if ($this->handles === []) { return; }
		if ($this->compositionAttempted) { $this->composed = false; }
		$this->witness->observe($output);
		if ($this->graphObserved || $this->graphIdentity === null) {
			$this->graphStamp = null;
			return;
		}
		$this->graphObserved = true;
		try {
			$stamp = $output->getExtensionData(GraphRenderCache::DATA_KEY);
			if (!$output->isCacheable() || !is_array($stamp) ||
				$output->getCacheRevisionId() !== $this->graphIdentity['revision']) {
				return;
			}
			$this->graphStamp = $stamp;
			$this->sourceExpires = (int)wfTimestamp(TS_UNIX, $output->getCacheTime()) + $output->getCacheExpiry();
		} catch (\Throwable $error) {
			$this->graphStamp = null;
		}
	}

	/** Exact current identity only, no historical/profile-transition fallback. */
	private function currentGraphIdentity(): ?array {
		try {
			if (!ExtensionRegistry::getInstance()->isLoaded('Wikidebates') ||
				!GraphRenderCache::enabled()) { return null; }
			$config = $this->out->getConfig();
			$title = $this->out->getTitle();
			$public = $title === null ? null : AnonymousCacheSafety::forTitle($title);
			$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
			if ($public === null || $contract === null ||
				$public['pageId'] !== $this->observation['pageid'] ||
				$public['revisionId'] !== $this->observation['revision']) {
				return null;
			}
			$identity = [
				'format' => InterlanguageHtmlEnvelope::FORMAT,
				'pageid' => $public['pageId'], 'revision' => $public['revisionId'],
				'touched' => $public['touched'], 'epoch' => (string)$config->get('MinervaFileCacheEpoch'),
				'coreEpoch' => $config->get('CacheEpoch'), 'contract' => $contract,
				'skin' => $this->out->getContext()->getSkin()->getSkinName(),
			];
			return InterlanguageHtmlEnvelope::validIdentity($identity) ? $identity : null;
		} catch (\Throwable $error) {
			return null;
		}
	}

	private function currentPair(): bool {
		try {
			$title = $this->out->getTitle();
			return $this->handles !== [] && $title !== null &&
				\InterlanguageDirectPairObservation::dependent($this->observation['source'], $title)
					=== $this->observation;
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Called once, after original output metadata has been merged and
	 * before any skin/SEO generation. Rebuild the two exact UI values from
	 * independently observed current source/target identities. Do not copy
	 * foreign properties from the old ParserOutput or write ParserCache.
	 * An unexpected old or effective projection is a refusal, not repair.
	 */
	public function compose(): bool {
		if ($this->compositionAttempted || $this->finished) {
			$this->composed = false;
			return false;
		}
		$this->compositionAttempted = true;
		try {
			if (!$this->witness->readyForProjection() || !$this->currentPair()) { return false; }
			$source = $this->observation['source'];
			// A full-Core ordinary candidate may surround this scope. Its
			// format does not authenticate the foreign pair, so even a
			// partially composed response must not be published there.
			if (class_exists(GraphHtmlCache::class)) {
				GraphHtmlCache::reserveInterlanguageProjection($this->out);
			}
			$this->out->getMetadata()->setLanguageLinks([$source['language'] . ':' . $source['title']]);
			$this->out->setProperty('interlanguage_pages', [$source['title'] => true]);
			$this->composed = $this->witness->readyForProjection();
			return $this->composed;
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Complete final buffer only. Recheck the local historical sources and
	 * exact current pair. The returned data is NOT publication authority,
	 * and carries no evidence of a post-render authenticated source check.
	 * Retain the lease until close(), including across any synchronous
	 * consumer action. The caller MUST close in finally.
	 */
	public function finish(string $html, string $canonical, string $peerUrl): ?array {
		if ($this->finished) { return null; }
		$this->finished = true;
		if (!$this->composed || !$this->currentPair()) { return null; }
		$result = $this->witness->finish($html, $canonical, $peerUrl);
		if ($result === null || !FileTransclusionWitness::stillPublic($result['local_sources']) ||
			!$this->currentPair()) {
			return null;
		}
		return $result + ['observation' => $this->observation];
	}

	/**
	 * Complete actual graph-bearing or graph-independent candidate.
	 * Uses only the stamp/deadline of the observed native ParserOutput.
	 * No caller-supplied stamp, replacement identity, or deadline extension.
	 * Unlike ordinary V3 replay, require the exact original live graph epoch.
	 * Not a write/admission API: HTTP/profile, fresh authenticated foreign
	 * observation, continuous external lease and atomic Store generation
	 * still belong to the enclosing coordinator.
	 */
	public function finishGraphCandidate(string $html, string $canonical, string $peerUrl): ?array {
		$result = $this->finish($html, $canonical, $peerUrl);
		$identity = $this->graphIdentity;
		$stamp = $this->graphStamp;
		$expires = $this->sourceExpires;
		if ($result === null || $identity === null || $stamp === null || $expires <= time()) {
			return null;
		}
		try {
			$epoch = $stamp['epoch'] ?? null;
			$until = $stamp['valid_until'] ?? null;
			if ($epoch !== null) {
				if (!is_int($epoch) || !is_int($until) ||
					!GraphReadReview::currentEpochMatches($identity['contract'], $epoch, $until)) {
					return null;
				}
				$expires = min($expires, $until);
			}
			if ($this->currentGraphIdentity() !== $identity || !GraphRenderCache::admits(
				$stamp, $this->out->getTitle(), $identity['pageid'], $identity['revision'],
				$identity['touched'], 'page-view'
			) || $this->currentGraphIdentity() !== $identity || $expires <= time() ||
				($epoch !== null && !GraphReadReview::currentEpochMatches($identity['contract'], $epoch, $until))) {
				return null;
			}
			return $result + ['identity' => $identity, 'stamp' => $stamp, 'source_expires' => $expires];
		} catch (\Throwable $error) {
			return null;
		}
	}

	public function close(): void {
		$this->finished = true;
		$this->composed = false;
		$handles = $this->handles;
		$this->handles = [];
		InterlanguageReplayFence::release($handles);
	}

	// Resource ownership is exclusive to this request-local instance.
	private function __clone() {
	}

	public function __serialize(): array {
		throw new \LogicException('A render scope cannot be serialized');
	}

	public function __unserialize(array $data): void {
		throw new \LogicException('A render scope cannot be unserialized');
	}

	public function __destruct() {
		$this->close();
	}
}
