<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures;
use MediaWiki\Extension\Wikidebates\Reading\QueueStructuralCooldown as Cooldown;

$checks = 0;
$assert = static function ($expected, $actual, string $message) use (&$checks): void {
	same($expected, $actual, $message);
	$checks++;
};
$root = sys_get_temp_dir() . '/wd-queue-cooldown-' . bin2hex(random_bytes(12));
check(mkdir($root, 0700), 'Create only disposable private queue');
$cleanup = static function (string $path): void {
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,
		FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($it as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	rmdir($path);
};
try {
	$q = new CachePreparationQueue($root, 'test-cooldown');
	$errors = new ParallelBackfillFailures($q);
	$id = str_repeat('a', 64);
	$regime = str_repeat('b', 64);
	$key = static fn(array $record, string $reason = 'BYPASS-parser-revision',
		string $kind = 'file', string $model = 'wikitext', string $language = 'en',
		string $wiki = 'en', bool $mobile = true, ?string $identity = null,
		?string $settings = null): ?string => Cooldown::key(
			$record, $reason, $kind, $model, $language, $wiki, $mobile,
			$identity ?? $id, $settings ?? $regime
		);
	for ($i = 1; $i <= 80; $i++) {
		$q->enqueue($i, 1000 + $i);
	}
	$records = $q->pending(80, true);
	usort($records, static fn(array $a, array $b): int => $a['pageId'] <=> $b['pageId']);
	$r = $records[0];
	$initial = $key($r);
	$assert(true, is_string($initial) && strlen($initial) === 64, 'Exact structural case');
	$assert(null, $key($r, kind: 'main'), 'Never defer main');
	$assert(null, $key($r, reason: 'HTTP_503'), 'Transient failure remains ordinary');
	$assert(null, $key($r, model: 'css'), 'File parser revision requires wikitext');
	$assert(null, $key($r, reason: 'BYPASS-parser-proof-missing', kind: 'mediawiki'), 'Ordinary wikitext message not excluded');
	$assert(true, $key($r, reason: 'BYPASS-parser-proof-missing', kind: 'mediawiki', model: 'css') !== null, 'CSS structural case');
	$assert(true, $key($r, reason: 'BYPASS-parser-proof-missing', kind: 'mediawiki', model: 'javascript') !== null, 'JS structural case');
	$assert(null, $key($r, reason: 'BYPASS-mobile-profile'), 'Same language not excluded');
	$assert(null, $key($r, reason: 'BYPASS-mobile-profile', language: 'fr', mobile: false), 'Profile disabled');
	$assert(true, $key($r, reason: 'BYPASS-mobile-profile', language: 'fr') !== null, 'Confirmed different language');
	$assert(null, $key(array_replace($r, ['schema' => 1])), 'Legacy queue unsupported');

	$errors->record(1, 1001, 'BYPASS-parser-revision');
	$assert(null, $errors->cooldownCandidate(1), 'Old failure needs a fresh actual attempt');
	$errors->record(1, 1001, 'BYPASS-parser-revision', $initial);
	$failure = $errors->cooldownCandidate(1);
	check($failure !== null, 'New optional marker persisted');
	$last = $failure['last_at'];
	$normal = static fn(array $record, string $reason): ?string => $key($record, $reason);
	$assert(true, Cooldown::holds($r, $failure, $last, $normal), 'Same current generation');
	$assert(true, Cooldown::holds($r, $failure, $last + Cooldown::SECONDS - 1, $normal), 'Before deadline');
	$assert(false, Cooldown::holds($r, $failure, $last + Cooldown::SECONDS, $normal), 'At deadline retry normally');
	$assert(false, Cooldown::holds($r, $failure, $last - 1, $normal), 'Future timestamp not trusted');
	$assert(false, Cooldown::holds($r, $failure, $last, static fn() => null), 'Unavailable live evidence');
	$assert(false, Cooldown::holds($r, $failure, $last, static function () {
		throw new RuntimeException('fixture');
	}), 'Metadata exception not a delay');
	$assert(false, Cooldown::holds($r, $failure, $last,
		static fn(array $record, string $reason): ?string => $key($record, $reason, settings: str_repeat('c', 64))), 'Contract/config changed');
	$assert(false, Cooldown::holds($r, $failure, $last,
		static fn(array $record, string $reason): ?string => $key($record, $reason, identity: str_repeat('d', 64))), 'Public fingerprint changed');
	$assert(false, Cooldown::holds($r, $failure, $last,
		static fn(array $record, string $reason): ?string => $key($record, $reason, language: 'fr')), 'Language changed');
	$assert(false, Cooldown::holds(array_replace($r, ['revisionId' => 5000]), $failure, $last, $normal), 'New revision');
	$assert(false, Cooldown::holds(array_replace($r, ['generation' => str_repeat('e', 32)]), $failure, $last, $normal), 'Same revision new generation');
	$assert(false, Cooldown::holds($r, array_replace($failure, ['reason' => 'HTTP_503']), $last, $normal), 'Different reason');
	$assert(false, Cooldown::holds($r, array_replace($failure, ['cooldown_key' => 'bad']), $last, $normal), 'Malformed optional key');

	for ($i = 2; $i <= 22; $i++) {
		$errors->record($i, 1000 + $i, 'BYPASS-parser-revision', $key($records[$i - 1]));
	}
	$before = $errors->summary(30);
	$beforeRecords = $records;
	$select = static fn(array $record): bool => Cooldown::holds($record,
		$errors->cooldownCandidate($record['pageId']), time(), $normal);
	$out = Cooldown::select($records, 50, $select);
	$assert(22, $out['skipped'], '22 persistent errors do not occupy a work slot');
	$assert(50, count($out['records']), 'Full normal batch still available');
	$assert(range(23, 72), array_column($out['records'], 'pageId'), 'Healthy records selected');
	$assert(false, $out['skip_budget_reached'], 'Skip budget not exceeded');
	$assert(22, $before['open'], 'Errors remain open');
	$assert(false, str_contains(json_encode($before), 'cooldown_key'), 'No private keys in summary');
	$assert($before, $errors->summary(30), 'Selection cannot resolve or rewrite ledger');
	$after = $q->pending(80, true);
	usort($after, static fn(array $a, array $b): int => $a['pageId'] <=> $b['pageId']);
	$assert($beforeRecords, $after, 'Selection cannot acknowledge or rewrite queue');

	$calls = 0;
	$out = Cooldown::select($records, 50, static function () use (&$calls): bool {
		$calls++;
		return true;
	});
	$assert(30, $out['skipped'], 'Bounded deferrals');
	$assert(30, $calls, 'No unbounded extra metadata observations');
	$assert(50, count($out['records']), 'Budget exhaustion falls back to ordinary work');
	$assert(true, $out['skip_budget_reached'], 'Budget signal retained');
	$errors->record(1, 1001, 'BYPASS-parser-revision');
	$assert(null, $errors->cooldownCandidate(1), 'Unattested attempt removes previous marker');
	$errors->resolved(2);
	$assert(null, $errors->cooldownCandidate(2), 'Resolved failure cannot suppress work');
	$assert(80, count($q->pending(80, true)), 'No implicit acknowledgement');
} finally {
	$cleanup($root);
}
echo 'WD_STRUCTURAL_QUEUE_COOLDOWN=PASS checks=' . $checks . "\n";
