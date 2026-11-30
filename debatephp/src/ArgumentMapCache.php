<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\Content\TextContent;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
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
 * This reader is not wired to the public map consumers until cold costs,
 * dynamic dependencies and exceptional source forms have been certified.
 */
final class ArgumentMapCache {
	private const FORMAT = 1;
	private const MAX_TTL = 3600;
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

	private static function fingerprints(array $dependencies): ?array {
		$fingerprints = [];
		foreach ($dependencies as $dependency) {
			$current = AnonymousCacheSafety::forTitle(Title::makeTitle($dependency['namespace'], $dependency['title']));
			if (!$current || $current['pageId'] !== $dependency['page'] ||
				$current['revisionId'] !== $dependency['revision']) {
				return null;
			}
			$fingerprints[] = $current['fingerprint'];
		}
		return $fingerprints;
	}

	/** Remaining lifetime, not a fresh TTL on an older ParserOutput. */
	private static function lifetime(ParserOutput $output): int {
		$created = (int)wfTimestamp(TS_UNIX, $output->getCacheTime());
		return max(0, min(self::MAX_TTL, $output->getCacheExpiry() -
			max(0, MWTimestamp::time() - $created)));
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
		$fingerprints = self::fingerprints($dependencies);
		if ($fingerprints === null || AnonymousCacheSafety::forTitle($title) !== $identity) {
			return ['status' => 'dependency-or-identity-changed'];
		}
		$value = ['data' => $projection['data'], 'dependencies' => $dependencies,
			'fingerprints' => $fingerprints];
		$ttl = self::lifetime($output);
		if ($ttl > 0) {
			$this->cache->set($key, $value, $ttl);
		}
		return ['status' => 'candidate', 'data' => $value['data'], 'origin' => $origin, 'cacheable' => $ttl > 0];
	}

	/** A cold miss does not update SMW, page properties, links or ParserCache. */
	public function read(Title $title): array {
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
			if ($current !== null && $current === $cached['fingerprints']) {
				return ['status' => 'candidate', 'data' => $cached['data'], 'origin' => 'redis'];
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
			if (!$page || $page->getLatest() !== $identity['revisionId'] || $page->isRedirect()) {
				return ['status' => 'not-current-wikitext'];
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
			// WikitextContentHandler uses ParserFactory::getInstance(), which can
			// be the caller's active parser. Use a separate instance explicitly.
			$started = wfTimestampNow();
			$output = $services->getParserFactory()->create()->parse(
				$content->getText(), $title, $options, true, true, $revision->getId());
			$output->setCacheTime($started);
			$output->setCacheRevisionId($revision->getId());
			if (!$options->isSafeToCache($output->getUsedOptions())) {
				$output->updateCacheExpiry(0);
			}
			return $this->publish($title, $identity, $key, $output, 'parsed');
		} finally {
			unset(self::$building[$id]);
		}
	}
}
