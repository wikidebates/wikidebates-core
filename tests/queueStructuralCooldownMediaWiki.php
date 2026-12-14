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
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures;
use MediaWiki\Extension\Wikidebates\Reading\QueueStructuralCooldown as Cooldown;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

$s = MediaWikiServices::getInstance();
$db = $s->getConnectionProvider()->getPrimaryDatabase();
same('sqlite', $db->getType(), 'Disposable SQLite only');
$c = $s->getMainConfig();
$q = new CachePreparationQueue($c->get('WikidebatesCachePreparationDirectory'), WikiMap::getCurrentWikiId());
$failures = new ParallelBackfillFailures($q);
$regime = Cooldown::regime();
check(is_string($regime) && preg_match('/\A[a-f0-9]{64}\z/D', $regime) === 1,
	'Real configured regime and profile digest');
// Real slot metadata, no parser invocation, page-save hooks or HTTP requests.
$db->insert('actor', ['actor_id' => 999, 'actor_name' => 'WD fixture actor', 'actor_user' => null], __METHOD__);
$db->insert('comment', ['comment_id' => 999, 'comment_hash' => 0, 'comment_text' => 'fixture'], __METHOD__);
$role = $db->selectField('slot_roles', 'role_id', ['role_name' => 'main'], __METHOD__);
if ($role === false) {
	$db->insert('slot_roles', ['role_id' => 999, 'role_name' => 'main'], __METHOD__);
	$role = 999;
}
$insert = static function (int $id, int $namespace, string $model, string $lang,
	int $deleted = 0, bool $redirect = false) use ($db, $q, $role): array {
	$modelId = $db->selectField('content_models', 'model_id', ['model_name' => $model], __METHOD__);
	if ($modelId === false) {
		$db->insert('content_models', ['model_id' => $id, 'model_name' => $model], __METHOD__);
		$modelId = $id;
	}
	$title = 'WD_cooldown_fixture_' . $id . match ($model) {
		'css' => '.css', 'javascript' => '.js', default => ''
	};
	$db->insert('page', [
		'page_id' => $id, 'page_namespace' => $namespace, 'page_title' => $title,
		'page_is_redirect' => (int)$redirect, 'page_random' => 0.5,
		'page_touched' => '20260101000000', 'page_latest' => $id, 'page_len' => 0,
		'page_content_model' => $model, 'page_lang' => $lang
	], __METHOD__);
	$db->insert('revision', [
		'rev_id' => $id, 'rev_page' => $id, 'rev_comment_id' => 999,
		'rev_actor' => 999, 'rev_timestamp' => '20260101000000',
		'rev_deleted' => $deleted, 'rev_len' => 0, 'rev_sha1' => str_repeat('0', 31)
	], __METHOD__);
	$db->insert('text', ['old_id' => $id, 'old_text' => '', 'old_flags' => 'utf-8'], __METHOD__);
	$db->insert('content', ['content_id' => $id, 'content_size' => 0,
		'content_sha1' => str_repeat('0', 31), 'content_model' => $modelId,
		'content_address' => 'tt:' . $id], __METHOD__);
	$db->insert('slots', ['slot_revision_id' => $id, 'slot_role_id' => $role,
		'slot_content_id' => $id, 'slot_origin' => $id], __METHOD__);
	$q->enqueue($id, $id);
	$record = $q->current($id);
	check(is_array($record), 'Fixture record');
	return $record;
};
$other = $language === 'fr' ? 'en' : 'fr';
$cases = [
	[101, NS_FILE, 'wikitext', $language, 'BYPASS-parser-revision', true, 0, false],
	[102, NS_MEDIAWIKI, 'css', $language, 'BYPASS-parser-proof-missing', true, 0, false],
	[103, NS_MEDIAWIKI, 'javascript', $language, 'BYPASS-parser-proof-missing', true, 0, false],
	[104, NS_HELP, 'wikitext', $other, 'BYPASS-mobile-profile', true, 0, false],
	[105, NS_MAIN, 'wikitext', $other, 'BYPASS-mobile-profile', false, 0, false],
	[106, NS_MEDIAWIKI, 'wikitext', $language, 'BYPASS-parser-proof-missing', false, 0, false],
	[107, NS_FILE, 'wikitext', $language, 'BYPASS-parser-revision', false, 1, false],
	[108, NS_FILE, 'wikitext', $language, 'BYPASS-parser-revision', false, 0, true],
	[109, NS_HELP, 'wikitext', $language, 'BYPASS-mobile-profile', false, 0, false],
	[110, NS_FILE, 'wikitext', $language, 'HTTP_503', false, 0, false],
];
$records = [];
foreach ($cases as [$id, $namespace, $model, $lang, $reason, $eligible, $deleted, $redirect]) {
	$record = $insert($id, $namespace, $model, $lang, $deleted, $redirect);
	if (!$deleted) {
		$rev = $s->getRevisionLookup()->getRevisionById($id, IDBAccessObject::READ_LATEST);
		same($model, $rev->getSlot(SlotRecord::MAIN)->getModel(), 'Real revision slot ' . $id);
	}
	$identity = AnonymousCacheSafety::fingerprint($id);
	$key = Cooldown::capture($record, $reason, $regime, $identity);
	same($eligible, is_string($key), 'Real metadata eligibility ' . $id);
	$failures->record($id, $id, $reason, $key);
	$records[$id] = $record;
}
$before = $q->pending(100);
$ledger = $failures->summary(30);
$capture = static fn(array $record, string $reason): ?string => Cooldown::capture($record, $reason, $regime);
$selection = Cooldown::select($before, 10, static fn(array $record): bool => Cooldown::holds(
	$record, $failures->cooldownCandidate($record['pageId']), time(), $capture
));
same(4, $selection['skipped'], 'Four actual off-main structural cases');
same(6, count($selection['records']), 'All ordinary cases still selected');
same($before, $q->pending(100), 'Queue unchanged');
same($ledger, $failures->summary(30), 'Ledger unchanged');
same(null, Cooldown::capture($records[101], 'BYPASS-parser-revision', $regime, str_repeat('e', 64)),
	'Initial public identity changed');
same(null, Cooldown::capture(array_replace($records[101], ['revisionId' => 99999]),
	'BYPASS-parser-revision', $regime), 'Obsolete revision');
$db->update('page', ['page_touched' => '20260202000000'], ['page_id' => 101], __METHOD__);
same(false, Cooldown::holds($records[101], $failures->cooldownCandidate(101), time(), $capture),
	'Indirect touch invalidates the marker');
echo "WD_STRUCTURAL_QUEUE_COOLDOWN_REAL=PASS\n";
