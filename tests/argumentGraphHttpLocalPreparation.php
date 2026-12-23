<?php

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCommands;
use MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow;
use MediaWiki\WikiMap\WikiMap;

if (!defined('WD_TEST_HTTP_LOCAL_PREPARATION_ENTRYPOINT') ||
	WD_TEST_HTTP_LOCAL_PREPARATION_ENTRYPOINT !== true ||
	getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' || PHP_SAPI !== 'cli') {
	throw new RuntimeException('Not the guarded local preparation fixture');
}

final class WDGraphHttpLocalPreparation extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption('page-id', 'Exact disposable page', true, true);
	}

	public function execute() {
		global $cfg, $state;
		$config = $this->getServiceContainer()->getMainConfig();
		if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
			WikiMap::getCurrentWikiId() !== $cfg['database'] ||
			$config->get('LanguageCode') !== $cfg['language']) {
			throw new RuntimeException('Invalid disposable local preparation wiki');
		}
		$id = (int)$this->getOption('page-id');
		$fence = GraphPreparationWindow::capture();
		if ($id < 1 || $fence === null) {
			throw new RuntimeException('Local preparation fixture requires a clean graph');
		}
		$commands = new CachePreparationCommands(MW_INSTALL_PATH, $cfg['database'], 250, 30, ['android', 'iphone']);
		$probe = new ReflectionMethod(CachePreparationCommands::class, 'reviewedLocalHit');
		$result = [];
		foreach (['vector', 'minerva', 'reading'] as $phase) {
			$result[$phase] = $probe->invoke($commands, $phase, $id);
		}
		if ($fence !== GraphPreparationWindow::capture()) {
			throw new RuntimeException('Graph changed during local observations');
		}
		$this->output(json_encode($result, JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
}

$maintClass = WDGraphHttpLocalPreparation::class;
