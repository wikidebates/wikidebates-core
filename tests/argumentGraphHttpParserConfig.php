<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/** Guarded independent CLI; use the actual native ParserCache, not a mock. */
if (!defined('WD_TEST_HTTP_PARSER_CONFIG_ENTRYPOINT') ||
	WD_TEST_HTTP_PARSER_CONFIG_ENTRYPOINT !== true ||
	getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' ||
	getenv('WD_TEST_RENDER_CONFIG_FRESHNESS') !== '1' || PHP_SAPI !== 'cli') {
	throw new RuntimeException('Not the guarded parser config fixture');
}

final class WDGraphHttpParserConfig extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption('mode', 'Fixture probe', true, true);
	}

	public function execute() {
		global $cfg, $state;
		$services = $this->getServiceContainer();
		$config = $services->getMainConfig();
		if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
			WikiMap::getCurrentWikiId() !== $cfg['database'] ||
			$config->get('LanguageCode') !== $cfg['language'] ||
			($cfg['fixture_parser_config_test'] ?? false) !== true) {
			throw new RuntimeException('Wrong disposable parser fixture');
		}
		$title = Title::newFromText('WD retained neutral content');
		$page = $services->getPageStore()->getPageByName(NS_MAIN, $title->getDBkey(), IDBAccessObject::READ_LATEST);
		$revision = $services->getRevisionLookup()->getRevisionById($page->getLatest());
		$text = $revision->getContent(SlotRecord::MAIN)->serialize();
		if (!str_contains($text, 'WD config marker: {{SITENAME}}.')) {
			throw new RuntimeException('Exact disposable source required');
		}
		$context = RequestContext::getMain();
		$context->setTitle($title);
		$context->setUser($services->getUserFactory()->newAnonymous());
		$context->setRequest(new FauxRequest());
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason('page-view');
		$cache = $services->getParserCache();
		$commit = static fn() => $services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
		if ($this->getOption('mode') === 'warm') {
			$output = $services->getParserFactory()->create()->parse(
				$text, $title, $options, true, true, $page->getLatest());
			if (!$output->isCacheable() || !is_array($output->getExtensionData(GraphRenderCache::DATA_KEY))) {
				throw new RuntimeException('Actual cacheable reviewed ParserOutput required');
			}
			$cache->save($output, $page, $options);
			$commit();
		}
		$hit = $cache->get($page, $options);
		$snapshot = $hit instanceof ParserOutput ? [
			'text_sha256' => hash('sha256', $hit->getText()),
			'proof_sha256' => hash('sha256', serialize($hit->getExtensionData(GraphRenderCache::DATA_KEY))),
			'cache_time' => $hit->getCacheTime(), 'expiry' => $hit->getCacheExpiry(),
			'marker_present' => str_contains($hit->getText(), 'WD config marker: ' . $config->get('Sitename') . '.'),
		] : null;
		$commit();
		$this->output(json_encode([
			'revision' => $page->getLatest(), 'cache_epoch' => $config->get('CacheEpoch'),
			'snapshot' => $snapshot,
		], JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
}

$maintClass = WDGraphHttpParserConfig::class;
