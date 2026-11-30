<?php

/** Use real stored content and the real profiler on an isolated MW/SMW database. */
define('WD_FULLSTACK_TEST', true);
define('WD_TEST_STORED_RENDER_PROFILE', true);
putenv('WD_TEST_LANGUAGE=en');
putenv('WD_TEST_EXTENSIONS=ParserFunctions,Cite,SemanticMediaWiki,Variables,PageForms,ShortDescription,WikiSEO');
require __DIR__ . '/../debatephp/tests/integration/StoredRenderProfile.php';
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Logger\LoggerFactory;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check($store instanceof \SMW\SQLStore\SQLStore && $store->setup(false), 'Isolated real SMW store');
$schema = $GLOBALS;
(new \SMW\SetupFile)->loadSchema($schema);
\SMW\Globals::replace($schema);
check(\SMW\Site::isReady(), 'SMW ready');
$fsUser = \MediaWiki\User\User::newSystemUser('Stored render profile test', ['steal' => false]);
check($fsUser !== null, 'Isolated synthetic writer');
$cases = require __DIR__ . '/renderCases.php';
foreach (['Debate', 'Argument'] as $module) {
	$title = 'WD stored profile ' . $module;
	fsSave($title, $cases['complete ' . strtolower($module) . ' en']);
	fsFlush();
	$revision = $services->getRevisionLookup()->getRevisionByTitle(Title::newFromText($title))->getId();
	$provider = LoggerFactory::getProvider();
	$before = fsStored($title);
	$row = StoredRenderProfile::observe($services, $title, true);
	same($revision, $row['revision'], 'Profile exact stored revision');
	check($row['instrumented'] && $row['wall_ms'] >= 0 && $row['cpu_ms'] >= 0, 'Measured real render');
	check($row['sql']['calls'] > 0 && $row['sql']['by_verb']['SELECT']['calls'] > 0, 'Native SQL profiler captured actual reads');
	check($row['sql']['wall_ms'] >= 0, 'SQL duration measured');
	check($row['parser_html_bytes'] > 0 && $row['incremental_php_peak_bytes'] >= 0, 'Output and memory measured');
	check(isset($row['limits']['limitreport-cputime']), 'Process-local parser limit report');
	check(count($row['native']) > 0, 'Real hook emits native telemetry');
	same($module, $row['native'][0]['module'], 'Correct native renderer telemetry');
	check(isset($row['native'][0]['semantic'], $row['native'][0]['preprocessing']), 'Semantic and expansion telemetry retained');
	$semantic = $row['native'][0]['semantic'];
	foreach (['write-prepare', 'write-parse'] as $phase) {
		same(1, $semantic['writes'][$phase]['calls'], 'One measured native annotation phase: ' . $phase);
		same(0, $semantic['writes'][$phase]['failures'], 'Native annotation phase succeeded: ' . $phase);
	}
	if ($module === 'Argument') {
		foreach (['store-init', 'query-build', 'query-store', 'result', 'read'] as $phase) {
			same(1, $semantic['breadcrumb'][$phase]['calls'], 'One measured breadcrumb phase: ' . $phase);
			same(0, $semantic['breadcrumb'][$phase]['failures'], 'Breadcrumb phase succeeded: ' . $phase);
		}
	}
	same($provider, LoggerFactory::getProvider(), 'Logger restored');
	same(0, $row['deferred_updates_pending'], 'No unexpected deferred updates from the render');
	same($before, fsStored($title), 'No semantic state change');
	same($revision, $services->getRevisionLookup()->getRevisionByTitle(Title::newFromText($title))->getId(), 'No new revision');
}
echo "OK: stored Debate and Argument render profiling on actual MediaWiki and SMW\n";
