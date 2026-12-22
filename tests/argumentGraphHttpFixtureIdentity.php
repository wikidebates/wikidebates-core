<?php

/** Test-only guards for named databases on the isolated CI MariaDB container. */
function wdGraphHttpCiSocket(string $socket): bool {
	return getenv('GITHUB_ACTIONS') === 'true' && getenv('CI') === 'true' &&
		getenv('WD_TEST_DISPOSABLE_MARIADB') === '1' &&
		getenv('WD_TEST_REVIEWED_PARALLEL') === '1' &&
		getenv('WD_TEST_MARIADB_SOCKET') === $socket &&
		preg_match('~\A/tmp/wikidebates-lab-[a-zA-Z0-9]{8}/mariadb\.sock\z~D', $socket) === 1 &&
		!is_link($socket) && filetype($socket) === 'socket';
}

function wdGraphHttpDatabaseAllowed(array $cfg, string $state): bool {
	if (preg_match('/\Awd_isolated_[a-f0-9]{16}\z/D', $cfg['database'] ?? '')) {
		return ($cfg['dual_wiki'] ?? false) === false;
	}
	if (($cfg['dual_wiki'] ?? false) !== true ||
		!in_array($cfg['language'] ?? null, ['fr', 'en'], true) ||
		($cfg['database'] ?? null) !== $cfg['language'] . 'wikidebates' ||
		!is_string($cfg['socket'] ?? null) || !wdGraphHttpCiSocket($cfg['socket']) ||
		!preg_match('~\A/tmp/wikidebates-[a-f0-9]{16}/graph-http\z~D', $state) ||
		realpath($state) !== $state || (fileperms($state) & 0777) !== 0700 ||
		(fileperms(dirname($state)) & 0777) !== 0700) {
		return false;
	}
	$marker = dirname($state) . '/dual-wiki-fixture.json';
	$info = @lstat($marker);
	if (!$info || ($info['mode'] & 0170777) !== 0100600 || $info['nlink'] !== 1 ||
		$info['uid'] !== fileowner(dirname($state)) || $info['size'] > 1024) {
		return false;
	}
	$expected = ['socket' => $cfg['socket'], 'primary' => $cfg['database'],
		'peer' => ($cfg['language'] === 'fr' ? 'en' : 'fr') . 'wikidebates'];
	return json_decode(file_get_contents($marker), true) === $expected;
}
