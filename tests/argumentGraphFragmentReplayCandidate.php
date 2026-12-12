<?php

use MediaWiki\Extension\Wikidebates\Reading\FilePublicationSeal as Seal;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayIdentity as Identity;
use MediaWiki\Extension\Wikidebates\Reading\FragmentStore as Store;

require_once __DIR__ . '/../src/Reading/FilePublicationSeal.php';
require_once __DIR__ . '/../src/Reading/FileReplayIdentity.php';
require_once __DIR__ . '/../src/Reading/FragmentStore.php';

function check(bool $ok, string $message): void {
	if (!$ok) { throw new RuntimeException($message); }
}

function facts(string $path): array {
	clearstatcache(true, $path);
	return [hash_file('sha256', $path), fileinode($path), filemtime($path), filesize($path)];
}

$root = sys_get_temp_dir() . '/wd-fragment-replay-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
	$wiki = 'frwikidebates';
	$secret = str_repeat('test-fixture-only-', 3);
	$page = 'Test';
	$variant = 'canonical';
	$store = new Store($root, $wiki, 0, 16384);
	check($store->readSealedCandidate($page, $variant) === null && glob($root . '/*') === [],
		'Cold candidate lookup creates no directory or locks');
	$old = ['pageid' => 12, 'revision' => 34, 'touched' => '20261212090000',
		'epoch' => 'old', 'coreEpoch' => 'old', 'format' => 5, 'sourceEpoch' => 'old',
		'graphContract' => str_repeat('a', 64)];
	$new = array_replace($old, ['touched' => '20261212120000', 'epoch' => 'new',
		'coreEpoch' => 'new', 'sourceEpoch' => 'new', 'graphContract' => str_repeat('b', 64)]);
	$stamp = ['version' => 3, 'contract' => $old['graphContract']];
	$body = '<p>Original fragment</p>';
	$generation = $store->generation($page);
	$deadline = time() + 300;
	$hash = hash('sha256', $page);
	$dir = $root . '/' . hash('sha256', $wiki) . '/' . substr($hash, 0, 2) . '/' . $hash;
	foreach (['direct' => ['_graph_cache' => $stamp],
		'derived' => ['_graph_html' => ['stamp' => $stamp, 'expires' => $deadline]]] as $key => $metadata) {
		$seal = static fn(array $entry): ?array => Seal::create($entry, 'reading', $wiki, $page, $key, $secret);
		check($store->publish($page, $key, $old, $generation, $body, $metadata, $deadline, $seal), 'Publish original');
		$original = $store->readExisting($page, $key, $old);
		check(is_array($original), 'Strict original lookup');
		$path = $dir . '/' . hash('sha256', $key) . '.cache';
		$before = facts($path);
		check($store->readExisting($page, $key, $new) === null, 'Strict lookup remains contract-bound');
		$candidate = $store->readSealedCandidate($page, $key);
		check($candidate === $original && $candidate['expires'] === $deadline, 'Original immutable candidate');
		check(Identity::sameSubject($candidate['identity'], $new, 'reading'), 'Same subject under new runtime');
		check(Seal::verifies($candidate, 'reading', $wiki, $page, $key, $secret), 'Authenticate original MAC');
		check(!Identity::sameSubject($candidate['identity'], array_replace($new, ['revision' => 35]), 'reading'),
			'A saved revision still misses');
		check(facts($path) === $before, 'Bytes, inode, mtime and size unchanged');
		$raw = file_get_contents($path);
		$bad = $original;
		$bad['body'] = 'Tampered';
		file_put_contents($path, gzencode(json_encode($bad, JSON_THROW_ON_ERROR)));
		$untrusted = $store->readSealedCandidate($page, $key);
		check(is_array($untrusted) && !Seal::verifies($untrusted, 'reading', $wiki, $page, $key, $secret),
			'Candidate lookup is not authentication');
		$bad = $original;
		$bad['expires'] = time() - 1;
		file_put_contents($path, gzencode(json_encode($bad, JSON_THROW_ON_ERROR)));
		check($store->readSealedCandidate($page, $key) === null, 'Expired snapshot refused');
		$bad = $original;
		$bad['generation'] = str_repeat('f', 32);
		file_put_contents($path, gzencode(json_encode($bad, JSON_THROW_ON_ERROR)));
		check($store->readSealedCandidate($page, $key) === null, 'Wrong generation refused');
		$bad = $original;
		unset($bad['retention']);
		file_put_contents($path, gzencode(json_encode($bad, JSON_THROW_ON_ERROR)));
		check($store->readSealedCandidate($page, $key) === null, 'Unsealed candidate refused');
		file_put_contents($path, 'corrupt');
		check($store->readSealedCandidate($page, $key) === null, 'Corrupt payload refused');
		file_put_contents($path, $raw);
		check($store->readSealedCandidate($page, $key) === $original, 'Original restored');
	}
	check($store->readSealedCandidate($page, $variant) === null, 'Unknown variant');
	check((new Store($root, 'enwikidebates', 0, 16384))->readSealedCandidate($page, 'direct') === null, 'Wiki isolation');
	$path = $dir . '/' . hash('sha256', 'direct') . '.cache';
	$raw = file_get_contents($path);
	$store->invalidate($page);
	check($store->readSealedCandidate($page, 'direct') === null, 'Invalidation removes original');
	file_put_contents($path, $raw);
	check($store->readSealedCandidate($page, 'direct') === null, 'Old generation cannot be restored by copying a file');
	echo "FRAGMENT_SEALED_CANDIDATE=PASS\n";
} finally {
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($iterator as $path) {
		$path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
	}
	rmdir($root);
}
