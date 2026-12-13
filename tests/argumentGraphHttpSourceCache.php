<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/** Native cache generation experiment, never a production reactivation tool. */
if (!defined('WD_TEST_HTTP_SOURCE_CACHE_ENTRYPOINT') ||
	WD_TEST_HTTP_SOURCE_CACHE_ENTRYPOINT !== true ||
	getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' ||
	getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') !== '1' ||
	getenv('GITHUB_ACTIONS') !== 'true' || getenv('CI') !== 'true' || PHP_SAPI !== 'cli') {
	throw new RuntimeException('Not the guarded native source cache fixture');
}

final class WDGraphHttpSourceCache extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption('mode', 'Fixed disposable cache probe', true, true);
		$this->addOption('actor-id', 'Disposable editor ID', true, true);
	}

	public function execute() {
		global $cfg, $state;
		$services = $this->getServiceContainer();
		$config = $services->getMainConfig();
		$mode = $this->getOption('mode');
		$generation = $mode === 'cold' ? 'after' : 'before';
		$redis = getenv('WD_TEST_NATIVE_SOURCE_REDIS');
		$redisMode = is_string($redis) && $redis !== '';
		if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
			WikiMap::getCurrentWikiId() !== $cfg['database'] ||
			$config->get('LanguageCode') !== $cfg['language'] ||
			!in_array($mode, ['warm', 'inspect', 'cold'], true) ||
			($cfg['fixture_native_cache_generation'] ?? null) !== $generation ||
			!str_ends_with($config->get('CachePrefix'), '-native-source-' . ($redisMode ? 'fixed' : $generation)) ||
			$config->get('MainCacheType') !== ($redisMode ? 'wd-fixture-main' : CACHE_DB) ||
			!$config->get('EnableSidebarCache')) {
			throw new RuntimeException('Invalid native cache generation');
		}
		$actor = $services->getUserFactory()->newFromId((int)$this->getOption('actor-id'));
		if (!$actor->getId()) { throw new RuntimeException('Invalid disposable source-cache actor'); }
		$source = Title::makeTitle(NS_MEDIAWIKI, 'Wd-durable-source-fixture');
		$title = Title::makeTitle(NS_PROJECT, 'WD_native_source_cache_fixture');
		$sidebar = Title::makeTitle(NS_MEDIAWIKI, 'Sidebar');
		$wikitext = '{{int:wd-durable-source-fixture}}';
		$sidebarText = "* navigation\n** Main Page|wd-durable-source-fixture";
		$needle = 'WD successor public interface source';
		$factory = $services->getDBLoadBalancerFactory();
		$flush = static function () use ($factory): void {
			$factory->commitPrimaryChanges(__METHOD__);
			DeferredUpdates::doUpdates();
			$factory->commitPrimaryChanges(__METHOD__);
		};
		$pageFactory = $services->getWikiPageFactory();
		if ($mode === 'warm') {
			foreach ([[$title, $wikitext], [$sidebar, $sidebarText]] as [$name, $text]) {
				$page = $pageFactory->newFromTitle($name);
				if ($page->exists()) { throw new RuntimeException('Unexpected existing source-cache fixture'); }
				$updater = $page->newPageUpdater($actor);
				$updater->setContent(SlotRecord::MAIN, ContentHandler::makeContent($text, $name));
				$updater->saveRevision(CommentStoreComment::newUnsavedComment('Disposable source cache fixture'),
					EDIT_SUPPRESS_RC);
				if (!$updater->wasSuccessful()) { throw new RuntimeException('Native fixture creation failed'); }
				$flush();
			}
			Title::clearCaches();
		}
		$sourcePage = $pageFactory->newFromTitle($source);
		if ($mode === 'cold' ? $sourcePage->exists() :
			$sourcePage->getContent()?->serialize() !== $needle) {
			throw new RuntimeException('Unexpected live native message state');
		}
		$page = $services->getPageStore()->getPageByName(NS_PROJECT, $title->getDBkey(), IDBAccessObject::READ_LATEST);
		if (!$page || $services->getRevisionLookup()->getRevisionById($page->getLatest())
			?->getContent(SlotRecord::MAIN)?->serialize() !== $wikitext ||
			$pageFactory->newFromTitle($sidebar)->getContent()?->serialize() !== $sidebarText) {
			throw new RuntimeException('Unexpected exact dependent sources');
		}
		$context = RequestContext::getMain();
		$context->setTitle($title);
		$context->setUser($services->getUserFactory()->newAnonymous());
		$context->setLanguage($services->getContentLanguage());
		$context->setRequest(new FauxRequest());
		$language = $services->getContentLanguage()->getCode();
		$wan = $services->getMainWANObjectCache();
		$msgCache = $services->getMessageCache();
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason('page-view');
		$parserCache = $services->getParserCache();
		$parse = static fn() => $services->getParserFactory()->create()->parse(
			$wikitext, $title, $options, true, true, $page->getLatest());
		if ($mode === 'warm') {
			$output = $parse();
			if (!$output->isCacheable() || !str_contains($output->getText(), $needle)) {
				throw new RuntimeException('Expected actual public native parser output');
			}
			$parserCache->save($output, $page, $options);
			$flush();
		}
		// Native dirty lookup also tests the stale-output path. Do not warm
		// the new namespace before observing it.
		$hit = $parserCache->getDirty($page, $options);
		if ($mode === 'cold' ? $hit !== false :
			(!$hit instanceof ParserOutput || !str_contains($hit->getText(), $needle))) {
			throw new RuntimeException('Unexpected native ParserCache generation result');
		}
		$keys = ['message' => $msgCache->getCheckKey($language)];
		$stableKeys = [];
		if ($redisMode) {
			$factory = $services->getObjectCacheFactory();
			foreach (['main' => 'MainCacheType', 'session' => 'SessionCacheType',
				'message' => 'MessageCacheType', 'parser' => 'ParserCacheType'] as $name => $selector) {
				$store = $factory->getInstance($config->get($selector));
				if (!$store instanceof \\Wikimedia\\ObjectCache\\RedisBagOStuff) {
					throw new RuntimeException('Expected real native Redis store');
				}
				$key = $store->makeKey('wd-disposable-source-cache-probe', $name);
				if (in_array($name, ['main', 'session'], true)) {
					if ($mode === 'warm' && !$store->set($key, 'preserve-' . $name, 600)) {
						throw new RuntimeException('Cannot write disposable stable-store sentinel');
					}
					if ($store->get($key) !== 'preserve-' . $name) {
						throw new RuntimeException('Main/session generation unexpectedly changed');
					}
					$stableKeys[$name] = $key;
				} else {
					$keys[$name . '-redis'] = $key;
				}
			}
			$stash = $services->getMainObjectStash();
			$key = $stash->makeKey('wd-disposable-source-cache-probe', 'stash');
			if ($mode === 'warm' && !$stash->set($key, 'preserve-stash', 600)) {
				throw new RuntimeException('Cannot write disposable stash sentinel');
			}
			if ($stash->get($key) !== 'preserve-stash') {
				throw new RuntimeException('Main stash generation unexpectedly changed');
			}
			$stableKeys['stash'] = $key;
			$stableKeys['prefix'] = $config->get('CachePrefix');
		}
		$sidebarHit = [];
		$message = $msgCache->getMsgFromNamespace($source->getDBkey(), $language);
		if ($mode === 'cold' ? $message !== false : $message !== $needle) {
			throw new RuntimeException('Unexpected native MessageCache value');
		}
		foreach (['vector', 'minerva'] as $name) {
			$skin = $services->getSkinFactory()->makeSkin($name);
			$skin->setContext($context);
			$key = $wan->makeKey('sidebar', $language, $skin->getSkinName() ?? '');
			$keys[$name] = $key;
			$cached = $wan->get($key);
			$sidebarHit[$name] = is_array($cached) &&
				str_contains(json_encode($cached, JSON_THROW_ON_ERROR), $needle);
			if ($mode === 'cold' ? $cached !== false : ($mode === 'inspect' && !$sidebarHit[$name])) {
				throw new RuntimeException('Unexpected native sidebar cache generation: ' . $name);
			}
			$bar = $skin->buildSidebar();
			if (str_contains(json_encode($bar, JSON_THROW_ON_ERROR), $needle) !== ($mode !== 'cold')) {
				throw new RuntimeException('Unexpected rendered native sidebar source: ' . $name);
			}
		}
		if ($mode === 'cold' && str_contains($parse()->getText(), $needle)) {
			throw new RuntimeException('Fresh native render resurrected removed source');
		}
		$flush();
		$this->output(json_encode([
			'revision' => $page->getLatest(), 'cache_epoch' => $config->get('CacheEpoch'),
			'keys' => $keys, 'stable_keys' => $stableKeys, 'parser_hit' => $hit instanceof ParserOutput,
			'message_present' => $message === $needle, 'sidebar_hit' => $sidebarHit,
		], JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
}

$maintClass = WDGraphHttpSourceCache::class;
