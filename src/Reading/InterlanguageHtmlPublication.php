<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\MinervaFileCache\Store;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * One actual anonymous Article render, never a cached HTML derivation.
 * The surrounding GraphHtmlCache buffer establishes native eligibility,
 * exact identity, original write generation, response policy and completion.
 * Both visibility fences span the two independent source observations,
 * current composition and atomic Store publication. No CLI handoff or
 * intermediate manifest. This increment is strictly source-deadline-bound.
 */
final class InterlanguageHtmlPublication {
	public const CONFIG = 'WikidebatesInterlanguageHtmlPublication';
	private ?InterlanguageCurrentProjectionRender $render = null;
	private bool $closed = false;
	private bool $finished = false;

	private function __construct(private readonly OutputPage $out, private readonly array $identity,
		private readonly array $context, private readonly array $observation,
		private readonly string $localEpoch, private readonly string $secret,
		private readonly string $key, private readonly array $urls, private readonly bool $durable,
		private array $pairLease, private mixed $localLease) {
	}

	/** Independently enabled on the exact dependent runtime, never the source. */
	public static function enabled($config): bool {
		return $config->get(self::CONFIG) === true &&
			InterlanguageHtmlReplay::pair($config) !== null;
	}

	/** Only candidate discovery. It never authenticates the source or authorizes absence. */
	private static function discover(Title $title, array $pair): ?int {
		global $wgInterlanguageExtensionDB, $wgInterlanguageExtensionInterwiki;
		if ($wgInterlanguageExtensionDB !== $pair['source_wiki'] ||
			$wgInterlanguageExtensionInterwiki !== $pair['source_language'] . ':') {
			return null;
		}
		$services = MediaWikiServices::getInstance();
		$local = \InterlanguageNativeMappingWitness::observationDatabase();
		$central = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], $pair['source_wiki'], ILoadBalancer::CONN_TRX_AUTOCOMMIT);
		$fresh = static fn($db, string $wiki): bool =>
			$db->getType() === 'mysql' && $db->getDomainID() === $wiki &&
			$db->getReferenceRole() === ILoadBalancer::DB_PRIMARY &&
			!$db->trxLevel() && !$db->getFlag(IDatabase::DBO_TRX);
		if (!$fresh($local, $pair['dependent_wiki']) || !$fresh($central, $pair['source_wiki'])) {
			return null;
		}
		$mapping = (new \InterlanguageExtension())->inspectAutomaticMapping($local, $central, $title);
		$source = $mapping['central'] ?? null;
		if (($mapping['state'] ?? null) !== 'native' || !is_array($source) ||
			($source['namespace'] ?? null) !== NS_MAIN || !is_int($source['pageid'] ?? null) ||
			$source['pageid'] < 1 || !is_string($source['title'] ?? null) ||
			($mapping['links'] ?? null) !== [['lang' => $pair['source_language'], '*' => $source['title']]] ||
			($mapping['centralTitle'] ?? null) !== $source['title'] ||
			!$fresh($local, $pair['dependent_wiki']) || !$fresh($central, $pair['source_wiki'])) {
			return null;
		}
		return $source['pageid'];
	}

	/** Independently configured canonical routes, never extracted from final HTML. */
	private static function urls(array $observation): ?array {
		$routes = $GLOBALS['wgWikiSeoInterlanguageArticleUrls'] ?? null;
		$source = $observation['source'];
		$result = [];
		foreach ([[$source['peer_language'], $observation['title']],
			[$source['language'], $source['title']]] as [$language, $title]) {
			$route = $routes[$language]['article'] ?? null;
			if (!is_string($route) || substr_count($route, '$1') !== 1) { return null; }
			$url = str_replace('$1', wfUrlencode($title), $route);
			$parts = parse_url($url);
			if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) ||
				($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass']) ||
				isset($parts['fragment'])) {
				return null;
			}
			$result[] = $url;
		}
		return $result[0] !== $result[1] ? $result : null;
	}

	/** Start from the one real original ParserOutput, under the Article candidate. */
	public static function begin(OutputPage $out, ParserOutput $output, array $identity): ?self {
		$pairLease = null;
		$localLease = false;
		$scope = null;
		try {
			$config = $out->getConfig();
			$title = $out->getTitle();
			$context = InterlanguageHtmlReplay::pair($config);
			if (!self::enabled($config) || $context === null || $title === null ||
				!InterlanguageHtmlEnvelope::validIdentity($identity) ||
				!InterlanguageHtmlReplay::currentContract($config, $identity) ||
				!class_exists(\InterlanguagePrivatePairTransport::class) ||
				!class_exists(\InterlanguageDirectPairObservation::class) ||
				!class_exists(\InterlanguageNativeMappingWitness::class) ||
				\InterlanguageExtension::inspectOriginalAutomaticOutput($output, $title) !== 'native') {
				return null;
			}
			$pair = $context['pair'];
			$localEpoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			$secret = $config->get('SecretKey');
			if ($localEpoch === null || !is_string($secret) || strlen($secret) < 32) { return null; }
			$pairLease = InterlanguageReplayFence::acquireForPair($config, $pair['source_wiki'], $pair['dependent_wiki']);
			if ($pairLease === null) { return null; }
			$localLease = FileSecurityFence::acquireForConfig($config);
			if (!is_resource($localLease)) { return null; }
			$key = InterlanguageHtmlReplay::transportKey($context['review']['key_path']);
			if ($key === null || hash_equals($secret, $key)) { return null; }
			$id = self::discover($title, $pair);
			if ($id === null) { return null; }
			$source = \InterlanguagePrivatePairTransport::observe(
				$context['review']['socket'], $pair, $id, $title->getText(), $key);
			$observation = $source === null ? null : \InterlanguageDirectPairObservation::dependent($source, $title);
			if ($observation === null || $observation['pageid'] !== $identity['pageid'] ||
				$observation['revision'] !== $identity['revision']) { return null; }
			$urls = self::urls($observation);
			if ($urls === null) { return null; }
			$scope = new self($out, $identity, $context, $observation, $localEpoch, $secret, $key,
				$urls, InterlanguageHtmlReplay::durableEnabled($config), $pairLease, $localLease);
			$pairLease = null;
			$localLease = false;
			$scope->render = InterlanguageCurrentProjectionRender::begin($out, $observation);
			if ($scope->render === null) { $scope->close(); return null; }
			$scope->render->observe($output);
			return $scope;
		} catch (\Throwable $error) {
			if ($scope !== null) { $scope->close(); }
			return null;
		} finally {
			FileSecurityFence::release($localLease);
			if ($pairLease !== null) { InterlanguageReplayFence::release($pairLease); }
		}
	}

	public function compose(): bool {
		return !$this->closed && $this->render !== null && $this->render->compose();
	}

	private function current(array $candidate): bool {
		$config = $this->out->getConfig();
		$title = $this->out->getTitle();
		$identity = $this->identity;
		$stamp = $candidate['stamp'];
		$public = AnonymousCacheSafety::forTitle($title);
		return !$this->closed && self::enabled($config) &&
			InterlanguageHtmlReplay::pair($config) === $this->context &&
			InterlanguageHtmlReplay::currentContract($config, $identity) &&
			InterlanguageHtmlReplay::durableEnabled($config) === $this->durable &&
			FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG)) === $this->localEpoch &&
			$config->get('SecretKey') === $this->secret &&
			$public !== null && $public['pageId'] === $identity['pageid'] &&
			$public['revisionId'] === $identity['revision'] && $public['touched'] === $identity['touched'] &&
			self::urls($this->observation) === $this->urls &&
			$candidate['identity'] === $identity && $candidate['observation'] === $this->observation &&
			$candidate['source_expires'] > time() && $stamp['recent_sample'] === null &&
			GraphRenderCache::admits($stamp, $title, $identity['pageid'], $identity['revision'],
				$identity['touched'], 'page-view') &&
			($stamp['epoch'] === null || GraphReadReview::currentEpochMatches(
				$identity['contract'], $stamp['epoch'], $stamp['valid_until'])) &&
			FileTransclusionWitness::stillPublic($candidate['local_sources']) &&
			\InterlanguageDirectPairObservation::dependent($this->observation['source'], $title) === $this->observation;
	}

	/** A complete original response only, after the surrounding native vetoes. */
	public function publish(Store $store, string $page, string $variant, array $snapshot,
		string $html, array $headers): bool {
		if ($this->closed || $this->finished || $this->render === null) { return false; }
		$this->finished = true;
		try {
			$candidate = $this->render->finishGraphCandidate($html, ...$this->urls);
			if ($candidate === null || !$this->current($candidate)) { return false; }
			$title = $this->out->getTitle();
			$pair = $this->context['pair'];
			// A second independent challenge, not the first signed response.
			$source = \InterlanguagePrivatePairTransport::observe($this->context['review']['socket'],
				$pair, $this->observation['source']['pageid'], $title->getText(), $this->key);
			if ($source !== $this->observation['source'] || !$this->current($candidate)) { return false; }
			$identity = $this->identity;
			$binding = InterlanguageHtmlEnvelope::binding($this->observation, $this->context['epochs']);
			$proof = $binding === null ? null : InterlanguageHtmlEnvelope::proof($html, $candidate['stamp'], $binding);
			if ($proof === null || $candidate['body_sha256'] !== $proof['body_sha256']) { return false; }
			// Preserve a still-valid authenticated original with the same pair.
			// A genuinely new source revision may publish new original bytes.
			// Temporary failures never reach this write.
			// Preservation is not replay permission. Even during a temporary
			// durable-policy shutdown, do not overwrite a still-authentic
			// original of this exact subject and source pair with strict bytes.
			$inspectDurable = defined(Store::class . '::INTERLANGUAGE_DURABLE_VERSION') &&
				constant(Store::class . '::INTERLANGUAGE_DURABLE_VERSION') === 1 &&
				method_exists($store, 'readInterlanguageSnapshot');
			$original = $inspectDurable
				? ($store->readInterlanguageSnapshot($page, $variant, $identity, true)['entry'] ?? null)
				: $store->readInterlanguageCandidate($page, $variant, $identity);
			if ($original !== null && InterlanguageHtmlEnvelope::verifies($original, $identity,
				$pair['dependent_wiki'], $page, $variant, $this->secret, $this->localEpoch, $inspectDurable) &&
				InterlanguageHtmlEnvelope::matchesObservation($original, $this->observation, $this->context['epochs'])) {
				return false;
			}
			$seal = fn(array $entry): ?array => $this->current($candidate) ?
				InterlanguageHtmlEnvelope::createSeal($entry, $pair['dependent_wiki'], $page, $variant,
					$this->secret, $this->localEpoch, $candidate['local_sources'], $this->durable) : null;
			return $store->publishInterlanguageCandidate($page, $variant, $identity, $snapshot['generation'],
				$html, $headers, $candidate['source_expires'], $snapshot['fresh'], $proof, $seal, $this->durable);
		} catch (\Throwable $error) {
			return false;
		}
	}

	public function close(): void {
		if ($this->closed) { return; }
		$this->closed = true;
		try { $this->render?->close(); }
		finally {
			FileSecurityFence::release($this->localLease);
			InterlanguageReplayFence::release($this->pairLease);
			$this->localLease = false;
			$this->pairLease = [];
		}
	}

	private function __clone() {}
	public function __serialize(): array { throw new \LogicException('Request-local publication only'); }
	public function __unserialize(array $data): void { throw new \LogicException('Request-local publication only'); }
	public function __destruct() { $this->close(); }
}
