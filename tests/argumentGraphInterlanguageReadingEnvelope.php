<?php

// Use the original HTML envelope fixtures, not a second source signature.
require_once __DIR__ . '/argumentGraphInterlanguageHtmlEnvelope.php';
require_once __DIR__ . '/../src/Reading/InterlanguageReadingEnvelope.php';

use MediaWiki\Extension\Wikidebates\Reading\InterlanguageReadingEnvelope as ReadingEnvelope;
use MediaWiki\Extension\Wikidebates\Reading\InterlanguageHtmlEnvelope as HtmlEnvelope;
use MediaWiki\Extension\Wikidebates\Reading\FilePublicationSeal as PublicationSeal;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayIdentity as ReplayIdentity;

$readingVariant = 'canonical-reading-interlanguage-v1';
$currentReading = ['format' => ReadingEnvelope::FORMAT, 'pageid' => $identity['pageid'],
	'revision' => $identity['revision'], 'touched' => $touch['touched'], 'epoch' => 'reading-epoch',
	'coreEpoch' => $identity['coreEpoch'], 'sourceEpoch' => $identity['epoch'], 'graphContract' => $identity['contract']];
$descriptor = ReadingEnvelope::sourceDescriptor($durable, $touch, $wiki, $page, $variant, $secret, $localEpoch);
checkEnvelope(is_array($descriptor) && $descriptor['identity'] === $identity &&
	$descriptor['source_mac'] === $durableSeal['mac'] && $descriptor['interlanguage'] === $binding &&
	$descriptor['stamp'] === $stamp && $descriptor['file_expires'] === $durable['expires'],
	'Original durable proof carried, without raw HTML or browser key');
$readingIdentity = ReadingEnvelope::originalIdentity($currentReading, $descriptor['identity']);
checkEnvelope($readingIdentity['touched'] === $identity['touched'], 'Derivation preserves original HTML touch');
$fragment = ['generation' => str_repeat('1', 32), 'retained_generation' => str_repeat('2', 32),
	'identity' => $readingIdentity, 'created' => time(), 'expires' => $durable['expires'],
	'variant' => $readingVariant, 'body' => '<p>Derived content</p>',
	'metadata' => ['title' => 'Public peer', 'pageid' => 12, 'revid' => 34,
		'_static_tooltips' => 1, '_interlanguage_html' => $descriptor]];
$signReading = static fn(array $candidate, ?array $original = null): ?array =>
	ReadingEnvelope::createSeal($candidate, $original ?? $durable, $touch, $variant,
		$wiki, $page, $readingVariant, $secret, $localEpoch);
$verifyReading = static fn(array $candidate, ?array $current = null): bool =>
	ReadingEnvelope::verifies($candidate, $current ?? $currentReading, $wiki, $page,
		$readingVariant, $secret, $localEpoch);
$readingSeal = $signReading($fragment);
checkEnvelope(is_array($readingSeal) && $readingSeal['transclusions'] === $sources, 'New distinct Reading seal');
$stored = $fragment + ['retention' => $readingSeal];
$frozen = serialize($stored);
checkEnvelope($verifyReading($stored) && ReadingEnvelope::matchesObservation($stored, $observation, $epochs),
	'Independent integrity of original fragment across indirect touch');
checkEnvelope(serialize($stored) === $frozen && $signReading($stored) === null, 'No re-sign or rewrite');
checkEnvelope(!PublicationSeal::verifies($stored, 'reading', $wiki, $page, $readingVariant, $secret) &&
	!ReplayIdentity::sameSubject($readingIdentity, $readingIdentity, 'reading') &&
	!HtmlEnvelope::verifies($stored, $identity, $wiki, $page, $readingVariant, $secret, $localEpoch, true),
	'Ordinary HTML and Reading readers cannot authenticate the fragment');
checkEnvelope($signReading($fragment, $saved) === null, 'No derivation from strict predecessor');
$bad = $fragment;
$bad['expires']++;
checkEnvelope($signReading($bad) === null, 'Cannot outlive original HTML file');
$bad = $fragment;
unset($bad['retained_generation']);
checkEnvelope($signReading($bad) === null, 'No implicit retained generation');
$bad = $fragment;
$bad['metadata']['_interlanguage_html']['source_mac'] = str_repeat('0', 64);
checkEnvelope($signReading($bad) === null, 'No mismatched source descriptor');
foreach (['pageid' => 13, 'revision' => 35, 'epoch' => 'different', 'coreEpoch' => 'different',
	'sourceEpoch' => 'different', 'graphContract' => str_repeat('f', 64), 'format' => 5] as $field => $value) {
	checkEnvelope(!$verifyReading($stored, array_replace($currentReading, [$field => $value])), 'No changed ' . $field);
}
foreach (['body' => 'altered', 'expires' => $stored['expires'] - 1, 'generation' => str_repeat('3', 32),
	'retained_generation' => str_repeat('4', 32), 'variant' => 'wrong'] as $field => $value) {
	checkEnvelope(!$verifyReading(array_replace($stored, [$field => $value])), 'Fragment MAC binds ' . $field);
}
foreach (['source_mac', 'variant_sha256', 'source_sha256'] as $field) {
	$bad = $stored;
	$bad['metadata']['_interlanguage_html'][$field] = str_repeat('0', 64);
	checkEnvelope(!$verifyReading($bad), 'Fragment MAC binds original ' . $field);
}
$bad = $stored;
$bad['retention']['transclusions'][0]['revision']++;
checkEnvelope(!$verifyReading($bad), 'Original historical sources authenticated');
$changed = $observation;
$changed['source']['revision']++;
checkEnvelope(!ReadingEnvelope::matchesObservation($stored, $changed, $epochs) &&
	!ReadingEnvelope::matchesObservation($stored, $observation, $rotated), 'No changed pair or security epoch');
echo "INTERLANGUAGE_READING_ENVELOPE=PASS\n";


// The real FragmentStore must keep the original ordinary and pair paths,
// generations and deadlines independent without introducing a live caller.
require_once __DIR__ . '/../src/Reading/FragmentStore.php';
$root = sys_get_temp_dir() . '/wd-reading-pair-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
	$store = new \MediaWiki\Extension\Wikidebates\Reading\FragmentStore($root, $wiki, 0, 16384);
	checkEnvelope($store->readInterlanguageSnapshot($page, $readingVariant, $currentReading) === null &&
		glob($root . '/*') === [], 'Cold pair read creates nothing');
	$g = $store->generation($page);
	$normal = array_replace($currentReading, ['format' => 5]);
	$meta = $fragment['metadata'];
	$scope = static fn(callable $commit): bool => $commit();
	$publish = static fn(string $generation, callable $scope, ?callable $seal = null): bool =>
		$store->publishInterlanguageCandidate($page, $readingVariant, $readingIdentity, $generation,
			$fragment['body'], $meta, $seal ?? $signReading, $scope);
	checkEnvelope($store->publish($page, $readingVariant, $normal, $g, '<p>Ordinary</p>', [], time() + 60),
		'Ordinary fragment can coexist under same raw variant');
	checkEnvelope(!$store->publish($page, $readingVariant, $readingIdentity, $g, $fragment['body'], $meta, time() + 60),
		'Ordinary publication refuses foreign envelope');
	checkEnvelope(!$publish($g, $scope, static fn() => null) &&
		!$publish($g, static fn() => true) &&
		$store->readInterlanguageSnapshot($page, $readingVariant, $currentReading) === null,
		'No unsigned publication or false commit-scope success');
	checkEnvelope($publish($g, $scope), 'Real pair fragment publication');
	$snapshot = $store->readInterlanguageSnapshot($page, $readingVariant, $currentReading);
	$original = $snapshot['entry'];
	checkEnvelope($snapshot['generation'] === $g && $original['retained_generation'] === $g &&
		$verifyReading($original) && $original['expires'] === $descriptor['file_expires'],
		'Original signed entry with explicit generation and capped expiry');
	$hash = hash('sha256', $page);
	$dir = $root . '/' . hash('sha256', $wiki) . '/' . substr($hash, 0, 2) . '/' . $hash;
	$path = $dir . '/' . hash('sha256', $readingVariant) . '.interlanguage.cache';
	$facts = static function () use ($path): array {
		clearstatcache(true, $path);
		return [hash_file('sha256', $path), fileinode($path), filemtime($path), filesize($path)];
	};
	$before = $facts();
	checkEnvelope($store->readExisting($page, $readingVariant, $normal)['body'] === '<p>Ordinary</p>' &&
		$store->readExisting($page, $readingVariant, $readingIdentity) === null &&
		$store->readSealedCandidate($page, $readingVariant, true) === null,
		'Ordinary readers do not expose pair bytes');
	checkEnvelope($store->readInterlanguageSnapshot($page, $readingVariant, $normal) === null &&
		$store->readInterlanguageSnapshot($page, 'wrong', $currentReading) === null &&
		$store->readInterlanguageSnapshot($page, $readingVariant,
			array_replace($currentReading, ['revision' => 35])) === null, 'Pair selection refuses wrong subject');
	$lock = fopen($dir . '/page.lock', 'r');
	checkEnvelope(flock($lock, LOCK_EX | LOCK_NB), 'Real competing lock');
	try {
		checkEnvelope($store->readInterlanguageSnapshot($page, $readingVariant, $currentReading) === null &&
			!$store->withInterlanguageGeneration($page, $g, $g, static fn() => true) &&
			!$publish($g, $scope), 'Busy Store refuses without blocking');
	} finally { fclose($lock); }
	$handed = false;
	checkEnvelope($store->withInterlanguageGeneration($page, $g, $g, static function () use (&$handed, $dir): bool {
		$handle = fopen($dir . '/page.lock', 'r');
		try {
			$handed = !flock($handle, LOCK_EX | LOCK_NB);
			return $handed;
		} finally { fclose($handle); }
	}) && $handed, 'Handoff retains page lock');
	try {
		$store->withInterlanguageGeneration($page, $g, $g, static function (): bool {
			throw new RuntimeException('Handoff started');
		});
		throw new LogicException('Expected handoff exception');
	} catch (RuntimeException $error) {
		checkEnvelope($error->getMessage() === 'Handoff started', 'No fallback after handoff exception');
	}
	$store->invalidateIndirect($page);
	$next = $store->readInterlanguageSnapshot($page, $readingVariant, $currentReading);
	checkEnvelope($next['entry'] === $original && $next['generation'] !== $g && $facts() === $before &&
		!$store->withInterlanguageGeneration($page, $g, $g, static fn() => true) &&
		!$publish($g, $scope), 'Indirect purge preserves original but fences observed writer/handoff');
	checkEnvelope(!$publish($next['generation'], static function (callable $commit) use ($store, $page): bool {
		$store->invalidateIndirect($page);
		return $commit();
	}) && $facts() === $before, 'Racing purge between preparation and commit refuses publication');
	$late = null;
	checkEnvelope(!$publish($store->generation($page), static function (callable $commit) use (&$late): bool {
		$late = $commit;
		return false;
	}) && !$late() && $facts() === $before, 'Deferred commit cannot escape its scope');
	checkEnvelope($store->prune(true) === 0 && $facts() === $before, 'Prune preserves original expiry and inode');
	$raw = file_get_contents($path);
	$store->invalidate($page);
	checkEnvelope(!is_file($path) && $store->readInterlanguageSnapshot($page, $readingVariant, $currentReading) === null,
		'Hard invalidation removes distinct suffix');
	file_put_contents($path, $raw);
	checkEnvelope($store->readInterlanguageSnapshot($page, $readingVariant, $currentReading) === null,
		'Copying old bytes back does not revive hard generation');
	$short = new \MediaWiki\Extension\Wikidebates\Reading\FragmentStore($root, $wiki, 2, 16384);
	$shortGen = $short->generation($page);
	checkEnvelope($short->publishInterlanguageCandidate($page, $readingVariant, $readingIdentity, $shortGen,
		$fragment['body'], $meta, $signReading, $scope), 'Short local TTL caps derivative');
	$shortEntry = $short->readInterlanguageSnapshot($page, $readingVariant, $currentReading)['entry'];
	checkEnvelope($shortEntry['expires'] === $shortEntry['created'] + 2 && $verifyReading($shortEntry),
		'Short original deadline authenticated');
	sleep(3);
	checkEnvelope($short->readInterlanguageSnapshot($page, $readingVariant, $currentReading) === null &&
		$short->prune() === 1 && !is_file($path), 'Expired distinct fragment pruned without rewrite');
	echo "INTERLANGUAGE_READING_STORE=PASS\n";
} finally {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) {
		if ($file->isDir()) { rmdir($file->getPathname()); } else { unlink($file->getPathname()); }
	}
	rmdir($root);
}
