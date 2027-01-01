<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserCache;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Compact, anonymous argument-list cache. Its only source is the native
 * render projection; a ParserCache hit can seed it without another parse.
 * The native map consumers share this reader, without semantic storage or
 * a semantic fallback.
 */
final class ArgumentMapCache {
	private const FORMAT = 6;
	private const MAX_TTL = 86400;
	/** Request-local recursion guard, never shared across requests. */
	private static array $building = [];

	public function __construct(
		private WANObjectCache $cache,
		private ParserCache $parserCache
	) {}

	public static function newFromServices(): self {
		$services = MediaWikiServices::getInstance();
		return new self($services->getMainWANObjectCache(), $services->getParserCache());
	}

	/** A missing transclusion is a dependency too; use current PRIMARY identity. */
	private static function isMissing(Title $title): bool {
		return !MediaWikiServices::getInstance()->getPageStore()->getPageByName(
			$title->getNamespace(), $title->getDBkey(), IDBAccessObject::READ_LATEST
		);
	}

	/** Native template dependencies must still resolve to their public revisions. */
	private static function dependencies(ParserOutput $output): array {
		$dependencies = [];
		foreach ($output->getLinkList(ParserOutputLinkTypes::TEMPLATE) as $entry) {
			$dependencies[] = [
				'namespace' => $entry['link']->getNamespace(),
				'title' => $entry['link']->getDBkey(),
				'page' => (int)$entry['pageid'],
				'revision' => (int)$entry['revid']
			];
		}
		return $dependencies;
	}

	private static function fingerprints(array $dependencies, ?Title $subject = null,
		?array $expectedIdentity = null): ?array {
		$titles = [];
		foreach ($dependencies as $dependency) {
			$titles[] = Title::makeTitle($dependency['namespace'], $dependency['title']);
		}
		// On publication, revalidate the subject together with the dependencies.
		// The initial subject lookup (needed for the WAN key) is unchanged.
		if ($subject !== null) {
			$titles[] = $subject;
		}
		$current = AnonymousCacheSafety::forTitles($titles);
		if ($subject !== null && (array_pop($current)['identity'] ?? null) !== $expectedIdentity) {
			return null;
		}
		$fingerprints = [];
		foreach (array_values($dependencies) as $index => $dependency) {
			$entry = $current[$index];
			if ($dependency['page'] === 0 && $dependency['revision'] === 0) {
				if ($entry['status'] !== 'missing') {
					return null;
				}
				$fingerprints[] = 'missing';
				continue;
			}
			$identity = $entry['identity'] ?? null;
			if (!$identity || $identity['pageId'] !== $dependency['page'] ||
				$identity['revisionId'] !== $dependency['revision']) {
				return null;
			}
			$fingerprints[] = $identity['fingerprint'];
		}
		return $fingerprints;
	}

	/** Actual parser expiry, not a fresh TTL on an older ParserOutput. */
	private static function validUntil(ParserOutput $output): int {
		return (int)wfTimestamp(TS_UNIX, $output->getCacheTime()) + $output->getCacheExpiry();
	}

	private static function result(Title $title, array $identity, array $value, string $origin): array {
		return ['status' => 'candidate', 'data' => $value['data'], 'origin' => $origin,
			'dependencies' => [[
				'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(),
				'page' => $identity['pageId'], 'revision' => $identity['revisionId']
			], ...$value['dependencies']],
			'ttl' => max(0, $value['validUntil'] - MWTimestamp::time())];
	}

	/**
	 * A map embedded in another page is a transclusion dependency, not just
	 * a link. Preserve the target and its template revisions in ParserOutput.
	 * The compact cache's storage cap does not shorten page lifetime.
	 */
	public static function registerDependencies(Parser $parser, array $result): void {
		if ($result['status'] !== 'candidate') {
			throw new \InvalidArgumentException('Cannot register an uncertified map');
		}
		$output = $parser->getOutput();
		foreach ($result['dependencies'] as $dependency) {
			$title = Title::makeTitle($dependency['namespace'], $dependency['title']);
			if (!$title->equals($parser->getTitle())) {
				$output->addTemplate($title, $dependency['page'], $dependency['revision']);
			}
		}
		$output->updateCacheExpiry($result['ttl']);
	}

	private function publish(Title $title, array $identity, string $key, ParserOutput $output, string $origin): array {
		$projection = ArgumentMapProjection::fromOutput($output);
		if ($projection['status'] !== 'candidate') {
			return $projection;
		}
		if ($output->getCacheRevisionId() !== $identity['revisionId']) {
			return ['status' => 'different-revision'];
		}
		$dependencies = self::dependencies($output);
		$fingerprints = self::fingerprints($dependencies, $title, $identity);
		if ($fingerprints === null) {
			return ['status' => 'dependency-or-identity-changed'];
		}
		$value = ['data' => $projection['data'], 'dependencies' => $dependencies,
			'fingerprints' => $fingerprints, 'validUntil' => self::validUntil($output)];
		$result = self::result($title, $identity, $value, $origin);
		if ($result['ttl'] > 0) {
			$this->cache->set($key, $value, min(self::MAX_TTL, $result['ttl']));
		}
		return $result;
	}

	/**
	 * Shared boundary for all parser consumers. Track a missing page as a
	 * missing transclusion, so creating it invalidates a formerly empty map.
	 * An inaccessible or temporarily uncertified page must not be cached.
	 */
	public function readForParser(Parser $parser, Title $title, bool $linkOnRedirect = false): array {
		$result = $this->read($title);
		// A dedicated debate already renders a normal link. A confirmed
		// redirect contributes no map bytes and needs no parser expiry veto.
		if ($linkOnRedirect && ($result['redirect'] ?? false)) {
			return $result;
		}
		if ($result['status'] === 'candidate') {
			self::registerDependencies($parser, $result);
		} elseif ($result['status'] === 'not-public' && !$title->isExternal() &&
			$title->getNamespace() >= 0 && $title->canExist() && self::isMissing($title)) {
			$parser->getOutput()->addTemplate($title, 0, 0);
		} else {
			$parser->getOutput()->updateCacheExpiry(0);
		}
		return $result;
	}

	/** A cold miss does not update SMW, page properties, links or ParserCache. */
	public function read(Title $title): array {
		if ($title->isExternal() || $title->getNamespace() < 0 || !$title->canExist()) {
			return ['status' => 'invalid-title'];
		}
		$title = Title::makeTitle($title->getNamespace(), $title->getDBkey());
		$identity = AnonymousCacheSafety::forTitle($title);
		if (!$identity) {
			return ['status' => 'not-public'];
		}
		$services = MediaWikiServices::getInstance();
		$key = $this->cache->makeKey('wd-map-lists', self::FORMAT,
			$identity['pageId'], $identity['revisionId'], $identity['fingerprint'],
			$services->getMainConfig()->get('CacheEpoch'));
		$cached = $this->cache->get($key);
		if (is_array($cached)) {
			$current = self::fingerprints($cached['dependencies']);
			if ($current !== null && $current === $cached['fingerprints'] &&
				$cached['validUntil'] > MWTimestamp::time()) {
				return self::result($title, $identity, $cached, 'wan');
			}
			$this->cache->delete($key, WANObjectCache::HOLDOFF_TTL_NONE);
		}
		$id = $identity['pageId'];
		// Do not recursively build more than one article on a cold lookup.
		// The caller must not persist a partial map in its own parser output.
		if (self::$building !== []) {
			return ['status' => 'recursive-build'];
		}
		self::$building[$id] = true;
		try {
			$page = $services->getPageStore()->getPageById($id, IDBAccessObject::READ_LATEST);
			if (!$page || $page->getLatest() !== $identity['revisionId']) {
				return ['status' => 'not-current-wikitext'];
			}
			if ($page->isRedirect()) {
				return ['status' => 'not-current-wikitext', 'redirect' => true];
			}
			$options = ParserOptions::newFromAnon();
			$options->setRenderReason('wikidebates-argument-map');
			$output = $this->parserCache->get($page, $options);
			if ($output && !$output->expired($identity['touched']) &&
				$output->getCacheRevisionId() === $identity['revisionId']) {
				$result = $this->publish($title, $identity, $key, $output, 'parser-cache');
				if ($result['status'] === 'candidate') {
					return $result;
				}
			}
			$revision = $services->getRevisionLookup()->getRevisionById(
				$identity['revisionId'], IDBAccessObject::READ_LATEST, $title);
			$content = $revision?->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
			if (!$revision || $revision->getPageId() !== $id || !$content instanceof TextContent ||
				$content->getModel() !== CONTENT_MODEL_WIKITEXT || $content->isRedirect()) {
				return ['status' => 'not-current-wikitext'];
			}
			$output = ArgumentMapProjection::parse($content->getText(), $title, $revision->getId(), $options);
			return $this->publish($title, $identity, $key, $output, 'projection');
		} finally {
			unset(self::$building[$id]);
		}
	}
}
