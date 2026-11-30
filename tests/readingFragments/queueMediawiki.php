<?php

/** Live MediaWiki hook integration, guarded by a disposable laboratory marker. */
$root = getenv('WD_MINERVA_STUDY_ROOT');
if (!$root || !is_file($root . '/.wikidebates-minerva-lab') ||
	!is_dir($root . '/state/preparation-queue')) {
	throw new RuntimeException('An explicitly marked disposable queue lab is required');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/legacyJournalFixture.php';
define('MEDIAWIKI', true);
define('MW_ENTRY_POINT', 'cli');
define('MW_INSTALL_PATH', $root . '/mediawiki');
require MW_INSTALL_PATH . '/includes/BootstrapHelperFunctions.php';
require MW_INSTALL_PATH . '/includes/Setup.php';

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

$queue = new CachePreparationQueue($root . '/state/preparation-queue', WikiMap::getCurrentWikiId());
$services = MediaWikiServices::getInstance();
$template = Title::newFromText('Template:Study dependency');
$argument = Title::newFromText('Cache study argument');
if (!$template || !$argument) { throw new RuntimeException('Missing lab titles'); }

$expected = static function ($title) use ($services): array {
	$page = $services->getWikiPageFactory()->newFromTitle($title);
	return ['pageId' => $page->getId(), 'revisionId' => $page->getLatest()];
};
$assert = static function ($value, string $message): void {
	if (!$value) { throw new RuntimeException($message); }
};
$templateId = $expected($template);
$argumentId = $expected($argument);
if ($templateId['pageId'] < 1 || $argumentId['pageId'] < 1) {
	throw new RuntimeException('Disposable wiki fixture has no article identities');
}

$mode = $argv[1] ?? '';
if ($mode === 'initial') {
	$initial = $queue->pending(1000);
	$assert(count($initial) >= 2, 'Fixture creation must enqueue direct article edits');
	$assert($queue->current($templateId['pageId'])['revisionId'] === $templateId['revisionId'],
		'Template PageSaveComplete queued the latest revision');
	$assert($queue->current($argumentId['pageId'])['revisionId'] === $argumentId['revisionId'],
		'Argument PageSaveComplete queued the latest revision');
	foreach ($initial as $record) {
		$assert($queue->acknowledge($record['pageId'], $record['revisionId'], $record['generation'] ?? null),
			'Fixture queue reset acknowledges only its exact revision');
	}
	$assert($queue->pending() === [], 'Queue is empty before indirect dependency jobs');
} elseif ($mode === 'after-template') {
	$pending = $queue->pending(1000);
	$assert(count($pending) === 1, 'Only a directly edited template enters the preparation queue');
	$assert($pending[0]['pageId'] === $templateId['pageId'] &&
		$pending[0]['revisionId'] === $templateId['revisionId'],
		'Dependency refresh does not enqueue the unchanged argument page');
	$assert($queue->current($argumentId['pageId']) === null,
		'The indirectly touched argument remains absent from the direct-edit queue');
} else {
	throw new InvalidArgumentException('Expected initial or after-template');
}

if ($mode === 'after-template') {
	// Seed a historical record in this disposable wiki, then execute the real
	// maintenance command in an independent process using the same journal.
	writeLegacyJournalFixture($root . '/state/preparation-queue', WikiMap::getCurrentWikiId(),
		$argumentId['pageId'], $argumentId['revisionId']);
	$before = $queue->pending(1000);
	$conf = $root . '/empty-queue-inspector.php';
	file_put_contents($conf, '<?php');
	touch($conf, 946684800);
	$command = [
		PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/bootstrap.php',
		dirname(__DIR__, 2) . '/maintenance/inspectCachePreparationQueue.php',
		'--conf=' . $conf, '--summary', '--json'
	];
	$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$assert(is_resource($process), 'Start independent journal inspector');
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$assert(proc_close($process) === 0, 'Actual journal inspector succeeds: ' . $error);
	$report = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);
	$assert($report['wiki'] === WikiMap::getCurrentWikiId() && $report['mode'] === 'summary' &&
		$report['total'] === 2 && $report['schema_1'] === 0 && $report['schema_2'] === 1 &&
		$report['legacy_ready'] === 0 && $report['legacy_blocked'] === 1 && $report['disappeared'] === 0,
		'Actual CLI counts direct and historical records with no sampling');
	$assert($queue->pending(1000) === $before, 'Actual CLI leaves all journal entries unchanged');
}

echo json_encode(['status' => 'PASS', 'mode' => $mode,
	'wiki' => WikiMap::getCurrentWikiId(),
	'templateRevision' => $templateId['revisionId'],
	'argumentRevision' => $argumentId['revisionId']], JSON_THROW_ON_ERROR) . "\n";
