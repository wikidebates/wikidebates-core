<?php

use MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow;
use MediaWiki\Extension\Wikidebates\Reading\ReviewedCacheCoverage;
use MediaWiki\WikiMap\WikiMap;

/** Only invoked through the guarded disposable HTTP CLI fixture. */
if (!defined('WD_TEST_HTTP_COVERAGE_ENTRYPOINT') ||
	WD_TEST_HTTP_COVERAGE_ENTRYPOINT !== true ||
	getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' || PHP_SAPI !== 'cli') {
	throw new RuntimeException('Not the guarded coverage fixture');
}

final class WDGraphHttpCoverage extends Maintenance {
	public function execute() {
		$config = $this->getServiceContainer()->getMainConfig();
		global $cfg, $state;
		if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
			WikiMap::getCurrentWikiId() !== $cfg['database'] ||
			$config->get('LanguageCode') !== $cfg['language']) {
			throw new RuntimeException('Invalid disposable coverage wiki');
		}
		$fence = GraphPreparationWindow::capture();
		if ($fence === null) {
			throw new RuntimeException('Coverage fixture requires a clean graph');
		}
		$this->getServiceContainer()->getReadOnlyMode()->setReason('Disposable coverage observation');
		$sample = ReviewedCacheCoverage::sampleHtml('http-lab-' . $config->get('LanguageCode'), 20,
			defined('WD_TEST_HTTP_COVERAGE_EXPLAIN') && WD_TEST_HTTP_COVERAGE_EXPLAIN);
		if ($fence !== GraphPreparationWindow::capture()) {
			throw new RuntimeException('Coverage fixture graph changed during observation');
		}
		$this->output(json_encode($sample, JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
}

$maintClass = WDGraphHttpCoverage::class;
