<?php

use MediaWiki\Extension\Wikidebates\Reading\FilePublicationSeal as Seal;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayIdentity as Identity;
use MediaWiki\Extension\Wikidebates\Reading\FragmentStore as Store;

require_once __DIR__ . '/../src/Reading/FilePublicationSeal.php';
require_once __DIR__ . '/../src/Reading/FileTransclusionWitness.php';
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
	// Real immutable V3 envelope, with its stable retention generation.
	$sourceKey = 'source-v3';
	$sourceEpoch = str_repeat('e', 64);
	$sourceList = [['pageid' => 77, 'revision' => 88, 'namespace' => 10, 'title' => 'Model']];
	$sealV3 = static fn(array $entry): ?array => Seal::create($entry, 'reading', $wiki, $page, $sourceKey,
		$secret, $sourceEpoch, $sourceList);
	$oldWriter = $store->generation($page);
	$metadata = ['_graph_cache' => $stamp];
	check($store->publish($page, $sourceKey, $old, $oldWriter, $body, $metadata, $deadline, $sealV3), 'Publish actual V3');
	$original = $store->readSealedCandidate($page, $sourceKey);
	$sourcePath = $dir . '/' . hash('sha256', $sourceKey) . '.cache';
	$sourceFacts = facts($sourcePath);
	$sealV2 = static fn(array $entry): ?array => Seal::create($entry, 'reading', $wiki, $page, 'v2-control',
		$secret, $sourceEpoch);
	check($store->publish($page, 'v2-control', $old, $oldWriter, $body, $metadata, $deadline, $sealV2), 'V2 control');
	$store->invalidateIndirect($page);
	check($store->readExisting($page, $sourceKey, $old) === null, 'Strict lookup remains write-generation bound');
	check($store->readSealedCandidate($page, $sourceKey) === null, 'Default candidate remains strict');
	check($store->readSealedCandidate($page, $sourceKey, true) === $original, 'Original V3 survives indirect purge');
	check($store->readSealedCandidate($page, 'v2-control', true) === null, 'V2 cannot cross indirect generation');
	check(facts($sourcePath) === $sourceFacts, 'Original bytes, inode, mtime unchanged');
	check(!$store->publish($page, $sourceKey, $old, $oldWriter, $body, $metadata, $deadline, $sealV3), 'Old writer fenced');
	$freshWriter = $store->generation($page);
	check($freshWriter !== $oldWriter, 'Independent write generation advanced');
	$otherSeal = static fn(array $entry): ?array => Seal::create($entry, 'reading', $wiki, $page, 'other',
		$secret, $sourceEpoch, $sourceList);
	check($store->publish($page, 'other', $old, $freshWriter, $body, $metadata, $deadline, $otherSeal), 'New writer joins retention generation');
	$other = $store->readSealedCandidate($page, 'other', true);
	check($other['retained_generation'] === $original['generation'] &&
		Seal::verifies($other, 'reading', $wiki, $page, 'other', $secret), 'New retained generation is MAC-bound');
	$store->invalidateIndirect($page);
	check($store->readSealedCandidate($page, $sourceKey, true) === $original &&
		$store->readSealedCandidate($page, 'other', true) === $other, 'Repeated purge preserves both originals');
	check(facts($sourcePath) === $sourceFacts, 'Repeated purge changes no payload');
	$genPath = $dir . '/generation';
	$saved = file_get_contents($genPath);
	file_put_contents($genPath, str_repeat('f', 32));
	check($store->readSealedCandidate($page, $sourceKey, true) === null &&
		$store->readSealedCandidate($page, 'other', true) === null, 'Old binary hard rotation invalidates retained map');
	file_put_contents($genPath, $saved);
	$sourceBytes = file_get_contents($sourcePath);
	$store->invalidate($page);
	file_put_contents($sourcePath, $sourceBytes);
	check($store->readSealedCandidate($page, $sourceKey, true) === null, 'Hard invalidation rejects original even if copied back');
	echo "FRAGMENT_INDIRECT_GENERATION=PASS\n";

	// Independent deadlines are authenticated as part of the original
	// envelope. Do not extend an existing V1/V2/V3 publication.
	$separateStore = new Store($root, 'deadline-wiki', 0, 16384);
	$sourceDeadline = time() + 120;
	$g = $separateStore->generation($page);
	foreach (['direct-long' => ['_graph_cache' => $stamp],
		'derived-long' => ['_graph_html' => ['stamp' => $stamp, 'expires' => $sourceDeadline]]] as $key => $meta) {
		$seal = static fn(array $entry): ?array => Seal::create($entry, 'reading', 'deadline-wiki', $page, $key,
			$secret, $sourceEpoch, $sourceList);
		check($separateStore->publish($page, $key, $old, $g, $body, $meta, $sourceDeadline, $seal, true),
			'Independent V3 fragment publication');
		$entry = $separateStore->readSealedCandidate($page, $key);
		check($entry['expires'] === PHP_INT_MAX && $entry['publication_source_expires'] === $sourceDeadline,
			'Both original deadlines retained');
		check(Seal::verifies($entry, 'reading', 'deadline-wiki', $page, $key, $secret), 'Actual MAC binds both deadlines');
		$bad = $entry;
		$bad['publication_source_expires']++;
		check(!Seal::verifies($bad, 'reading', 'deadline-wiki', $page, $key, $secret), 'Source deadline tampering refused');
		$bad = $entry;
		$bad['expires']--;
		check(!Seal::verifies($bad, 'reading', 'deadline-wiki', $page, $key, $secret), 'File deadline tampering refused');
	}
	$strictSeal = static fn(array $entry): ?array => Seal::create($entry, 'reading', 'deadline-wiki', $page, 'strict',
		$secret, $sourceEpoch, $sourceList);
	check($separateStore->publish($page, 'strict', $old, $g, $body, $metadata, $sourceDeadline, $strictSeal),
		'Default V3 remains source-bound');
	$strict = $separateStore->readExisting($page, 'strict', $old);
	check($strict['expires'] === $sourceDeadline && !isset($strict['publication_source_expires']), 'No implicit extension');
	check($separateStore->publish($page, 'unsealed', $old, $g, $body, $metadata, $sourceDeadline,
		static fn(array $entry) => null, true), 'Refused seal falls back to strict expiry');
	$strict = $separateStore->readExisting($page, 'unsealed', $old);
	check($strict['expires'] === $sourceDeadline && !isset($strict['publication_source_expires']) &&
		!isset($strict['retention']), 'Unsealed fragment cannot gain independent deadline');
	$v2 = static fn(array $entry): ?array => Seal::create($entry, 'reading', 'deadline-wiki', $page, 'v2', $secret, $sourceEpoch);
	check(!$separateStore->publish($page, 'v2', $old, $g, $body, $metadata, $sourceDeadline, $v2, true), 'V2 extension refused');
	check(!$separateStore->publish($page, 'expired', $old, $g, $body, $metadata, time() - 1, $strictSeal, true),
		'Expired source cannot publish');
	check($separateStore->prune(true) === 0, 'Live independently sealed and strict fragments survive cleanup');
	echo "FRAGMENT_INDEPENDENT_DEADLINE=PASS\n";
	echo "FRAGMENT_SEALED_CANDIDATE=PASS\n";
} finally {
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($iterator as $path) {
		$path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
	}
	rmdir($root);
}
