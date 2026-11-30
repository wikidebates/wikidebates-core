<?php

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Settings\SettingsBuilder;

$wikiRoot = getenv('MW_INSTALL_PATH');
// MaintenanceRunner includes this file in method scope, not global scope.
foreach ($_SERVER['argv'] ?? [] as $arg) {
	if (str_starts_with($arg, '--wiki-root=')) {
		$wikiRoot = substr($arg, strlen('--wiki-root='));
	}
}
if (!$wikiRoot || !is_file($wikiRoot . '/maintenance/Maintenance.php')) {
	fwrite(STDERR, "Set MW_INSTALL_PATH or --wiki-root to the MediaWiki installation.\n");
	exit(2);
}
require_once $wikiRoot . '/maintenance/Maintenance.php';
require_once __DIR__ . '/StoredRenderProfile.php';

/** One explicit, stored, publicly readable title per fresh CLI process. */
class ProfileNativeRender extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Measure one actual page render without explicitly saving its ParserOutput.');
		$this->requireExtension('Wikidebates');
		$this->addOption('wiki-root', 'MediaWiki installation path (or MW_INSTALL_PATH)', false, true);
		$this->addOption('title', 'Existing main-namespace page title', true, true);
		$this->addOption('instrument', 'Enable process-local SQL, parser and native renderer profiling');
	}

	public function finalSetup(SettingsBuilder $settingsBuilder) {
		parent::finalSetup($settingsBuilder);
		$settingsBuilder->overrideConfigValues(StoredRenderProfile::settings($this->hasOption('instrument')));
	}

	public function execute() {
		$report = StoredRenderProfile::observe(
			MediaWikiServices::getInstance(),
			$this->getOption('title'),
			$this->hasOption('instrument')
		);
		$this->output(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
		// Do not allow the normal maintenance shutdown to flush unexpected deferred work.
		if ($report['deferred_updates_pending'] !== 0) {
			$this->fatalError('Unexpected deferred updates in the profiling process; stopping before normal maintenance shutdown.');
		}
	}
}

$maintClass = ProfileNativeRender::class;
require_once RUN_MAINTENANCE_IF_MAIN;
