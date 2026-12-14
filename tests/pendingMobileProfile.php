<?php

/** TEST ONLY: actual MediaWiki 1.43 services and new isolated SQLite database. */
$language = $argv[1] ?? '';
if (getenv('CI') !== 'true' || getenv('GITHUB_ACTIONS') !== 'true' ||
	getenv('WD_TEST_DISPOSABLE_PROFILE') !== '1' || getenv('WD_TEST_MARIADB_SOCKET') ||
	!in_array($language, ['fr', 'en'], true) ||
	!getenv('MW_INSTALL_PATH') || is_file(getenv('MW_INSTALL_PATH') . '/LocalSettings.php')) {
	throw new RuntimeException('Expected disposable CI-only SQLite profile fixture');
}
putenv('WD_TEST_LANGUAGE=' . $language);
putenv('WD_TEST_EXTENSIONS=');
define('WD_TEST_GRAPH_QUEUE', true);
define('WD_TEST_PENDING_MOBILE_PROFILE', true);
define('WD_TEST_GRAPH_READ_REVIEW', [
	'language' => $language,
	'campaign_id' => str_repeat('d', 32),
	'database_sha256' => str_repeat('b', 64),
	'capture_sha256' => str_repeat('c', 64),
	'producer_runtime_sha256' => str_repeat('d', 64),
	'maintenance_runtime_sha256' => str_repeat('e', 64),
	'review_sha256' => str_repeat('f', 64),
	'web_deployment_sha256' => str_repeat('a', 64),
	'reader_review_sha256' => str_repeat('9', 64),
	'schema_sha256' => [
		'wk_argument_graph_change' => str_repeat('1', 64),
		'wk_argument_graph_edge' => str_repeat('2', 64),
		'wk_argument_graph_page' => str_repeat('3', 64),
	],
]);
require __DIR__ . '/mediawikiEnvironment.php';
// Load only the class: MaintenanceRunner::shouldExecute() otherwise
// treats a chain of top-level requires as a new CLI entry point.
(static function (): void {
	require_once dirname(__DIR__) . '/maintenance/inspectPendingMobileProfile.php';
})();

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

$services = MediaWikiServices::getInstance();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
same('sqlite', $db->getType(), 'Isolated SQLite only');
$config = $services->getMainConfig();
$queue = new CachePreparationQueue($config->get('WikidebatesCachePreparationDirectory'), WikiMap::getCurrentWikiId());
$method = new ReflectionMethod(InspectPendingMobileProfile::class, 'observe');
$observe = static function () use ($method, $queue): array {
	$before = $queue->pending(2);
	$result = $method->invoke(new InspectPendingMobileProfile());
	same($before, $queue->pending(2), 'Diagnostic never acknowledges or changes a queue record');
	return $result;
};
same(['status' => 'empty'], $observe(), 'Empty queue');
// Only create metadata rows in the new disposable database. No renderer,
// page-save hooks, external network requests or real wiki content.
$insert = static function (int $id, string $pageLanguage, int $deleted = 0) use ($db): void {
	$db->insert('page', [
		'page_id' => $id,
		'page_namespace' => NS_MAIN,
		'page_title' => 'WD_profile_fixture_' . $id,
		'page_is_redirect' => 0,
		'page_random' => 0.5,
		'page_touched' => '20260101000000',
		'page_latest' => $id,
		'page_len' => 0,
		'page_content_model' => 'wikitext',
		'page_lang' => $pageLanguage,
	], __METHOD__);
	$db->insert('revision', [
		'rev_id' => $id,
		'rev_page' => $id,
		'rev_comment_id' => 0,
		'rev_actor' => 0,
		'rev_timestamp' => '20260101000000',
		'rev_deleted' => $deleted,
	], __METHOD__);
};
$remove = static function (int $id) use ($queue): void {
	$record = $queue->current($id);
	check($record !== null && $queue->acknowledge($id, $record['revisionId'], $record['generation']),
		'Remove only fixture record between isolated test cases');
};
$insert(101, $language);
$queue->enqueue(101, 101);
$normal = $observe();
same([
	'status' => 'observed',
	'main_namespace' => true,
	'redirect' => false,
	'page_language_matches' => true,
	'language_converter_has_variants' => false,
	'standard_mobile_enabled' => true,
	'contract_available' => true,
	'canonical_variant_available' => true,
	'cli_standard_profile_available' => true,
], $normal, 'Actual canonical CLI profile');
$insert(102, $language === 'fr' ? 'en' : 'fr');
$queue->enqueue(102, 102);
same(['status' => 'not-singleton'], $observe(), 'Multiple records never selected');
$remove(101);
$other = $observe();
$normal['page_language_matches'] = false;
$normal['cli_standard_profile_available'] = false;
same($normal, $other, 'Actual stored page language prevents CLI profile');
$remove(102);
$insert(103, $language, 1);
$queue->enqueue(103, 103);
same(['status' => 'unavailable-or-stale'], $observe(), 'Hidden revision never projected');
$remove(103);
$queue->enqueue(101, 999);
same(['status' => 'unavailable-or-stale'], $observe(), 'Queued revision must equal current primary revision');
$remove(101);
$queue->enqueue(999, 999);
same(['status' => 'unavailable-or-stale'], $observe(), 'Deleted/absent page never projected');
$remove(999);
same([], $queue->pending(2), 'No fixture requests left');
echo "WD_PENDING_MOBILE_PROFILE_REAL_BOOTSTRAP=PASS\n";
