<?php

use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

/**
 * Test-only A/B study of one historical cache-preparation boundary.
 * Reuse the exact current visibility guard, not a second implementation.
 * Compare the original separate reads with the proposed combined reader.
 */
return static function (string $pageName): array {
	$root = getenv('WD_MINERVA_STUDY_ROOT');
	$services = MediaWikiServices::getInstance();
	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$config = $services->getMainConfig();
	$sqlite = $root && is_file($root . '/.wikidebates-minerva-lab') &&
		is_file($root . '/state/minerva_file_cache_test.sqlite') && $db->getType() === 'sqlite';
	$socket = getenv('WD_TEST_MARIADB_SOCKET');
	$maria = defined('WD_TEST_HISTORICAL_CACHE_BOUNDARY') && WD_TEST_HISTORICAL_CACHE_BOUNDARY === true &&
		getenv('WD_TEST_DISPOSABLE_MARIADB') === '1' && $socket &&
		str_starts_with(basename(dirname($socket)), 'wikidebates-lab-') &&
		filetype($socket) === 'socket' && $db->getType() === 'mysql' &&
		$config->get('DBserver') === 'localhost:' . $socket &&
		preg_match('/\Awd_isolated_[a-f0-9]{16}\z/D', $config->get('DBname')) === 1;
	if (!$sqlite && !$maria) {
		throw new RuntimeException('Disposable cache lab required');
	}
	$title = Title::newFromText($pageName);
	$identity = $title ? AnonymousCacheSafety::forTitle($title) : null;
	if (!$identity) {
		throw new RuntimeException('Expected a public fixture');
	}
	$id = $identity['pageId'];
	$rev = $identity['revisionId'];
	$token = $identity['fingerprint'];
	$touch = $identity['touched'];

	// The production historical coordinator currently uses these two
	// reads at each boundary. No reuse across a child or a permission hook.
	$separate = static function (int $page, int $revision, string $expected) use ($db): bool {
		$current = $db->selectRow('page', ['page_latest'], ['page_id' => $page], __METHOD__);
		return $current && (int)$current->page_latest === $revision &&
			AnonymousCacheSafety::fingerprint($page) === $expected;
	};
	// Exercise the exact proposed historical production guard.
	$combined = AnonymousCacheSafety::matchesFingerprint(...);
	$checks = 0;
	$compare = static function (int $page, int $revision, string $expected, bool $allowed)
		use ($separate, $combined, &$checks): void {
		if ($separate($page, $revision, $expected) !== $allowed ||
			$combined($page, $revision, $expected) !== $allowed) {
			throw new RuntimeException('Historical boundary admission differs');
		}
		$checks++;
	};
	$compare($id, $rev, $token, true);
	$compare($id, $rev + 1, $token, false);
	$compare($id, $rev, str_repeat('0', 64), false);
	$absent = $id + 100000000;
	if ($db->selectRow('page', ['page_id'], ['page_id' => $absent], __METHOD__)) {
		throw new RuntimeException('Unexpected fixture ID collision');
	}
	$compare($absent, $rev, $token, false);

	// Mutate only this explicitly disposable database and restore even
	// on assertion failure. Suppression leaves page_latest unchanged.
	try {
		foreach ([RevisionRecord::DELETED_TEXT, RevisionRecord::DELETED_USER,
			RevisionRecord::SUPPRESSED_ALL] as $hidden) {
			$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => $hidden])
				->where(['rev_id' => $rev, 'rev_page' => $id])->caller(__METHOD__)->execute();
			$compare($id, $rev, $token, false);
		}
	} finally {
		$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => 0])
			->where(['rev_id' => $rev, 'rev_page' => $id])->caller(__METHOD__)->execute();
	}
	$compare($id, $rev, $token, true);
	$deny = $services->getHookContainer()->scopedRegister('getUserPermissionsErrors',
		static function ($hookTitle, $user, $action, &$result): bool {
			if ($action === 'read' && !$user->isRegistered()) {
				$result = 'badaccess-group0';
				return false;
			}
			return true;
		});
	try {
		$compare($id, $rev, $token, false);
	} finally {
		$deny = null;
	}
	$compare($id, $rev, $token, true);
	$oldTime = DateTimeImmutable::createFromFormat('!YmdHis', $touch, new DateTimeZone('UTC'));
	if (!$oldTime) {
		throw new RuntimeException('Invalid fixture timestamp');
	}
	try {
		$db->newUpdateQueryBuilder()->update('page')
			->set(['page_touched' => gmdate('YmdHis', max(time() + 1, $oldTime->getTimestamp() + 1))])
			->where(['page_id' => $id])->caller(__METHOD__)->execute();
		$compare($id, $rev, $token, false);
	} finally {
		$db->newUpdateQueryBuilder()->update('page')->set(['page_touched' => $touch])
			->where(['page_id' => $id])->caller(__METHOD__)->execute();
	}
	$compare($id, $rev, $token, true);

	$rounds = 36;
	$perRound = 30;
	$variants = ['separate' => $separate, 'combined' => $combined];
	$times = ['separate' => [], 'combined' => []];
	foreach ($variants as $call) {
		for ($i = 0; $i < 20; $i++) {
			if (!$call($id, $rev, $token)) {
				throw new RuntimeException('Unstable public fixture during warmup');
			}
		}
	}
	for ($round = 0; $round < $rounds; $round++) {
		$order = $round % 2 === 0 ? $variants : array_reverse($variants, true);
		foreach ($order as $key => $call) {
			$start = hrtime(true);
			for ($i = 0; $i < $perRound; $i++) {
				if (!$call($id, $rev, $token)) {
					throw new RuntimeException('Unstable public fixture during timing');
				}
			}
			$times[$key][] = (hrtime(true) - $start) / (1000 * $perRound);
		}
	}
	$summary = static function (array $samples): array {
		sort($samples, SORT_NUMERIC);
		$n = count($samples);
		return [
			'median_us' => round(($samples[$n / 2 - 1] + $samples[$n / 2]) / 2, 2),
			'p95_us' => round($samples[(int)ceil(.95 * $n) - 1], 2)
		];
	};
	$old = $summary($times['separate']);
	$new = $summary($times['combined']);
	return [
		'type' => 'historical_cache_boundary_ab',
		'database' => $db->getType(),
		'assertions' => $checks, 'rounds' => $rounds, 'calls_per_round' => $perRound,
		'explicit_selects_per_successful_boundary' => ['separate' => 2, 'combined' => 1],
		'separate' => $old, 'combined' => $new,
		'median_change_percent' => $old['median_us'] > 0
			? round(100 * ($new['median_us'] / $old['median_us'] - 1), 1) : null,
		'scope' => 'disposable-steady-state-guard-only'
	];
};
