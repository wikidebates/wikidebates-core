<?php

use MediaWiki\Extension\Wikidebates\Reading\FilePublicationSeal as Seal;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayIdentity as Identity;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy as Policy;

require_once __DIR__ . '/../src/Reading/FilePublicationSeal.php';
require_once __DIR__ . '/../src/Reading/FileReplayIdentity.php';
require_once __DIR__ . '/../src/Reading/FileReplayPolicy.php';
require_once __DIR__ . '/../src/Reading/FileTransclusionWitness.php';

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

$secret = str_repeat('test-fixture-only-', 3);
$wiki = 'frwikidebates';
$page = 'Argument_de_test';
$variant = 'exact-variant';
$oldContract = str_repeat('a', 64);
$newContract = str_repeat('b', 64);
$original = [
	'format' => 'WikidebatesReviewedGraphHTML-1',
	'pageid' => 12, 'revision' => 34, 'touched' => '20261212090000',
	'epoch' => 'old-file-epoch', 'coreEpoch' => '20261212000000',
	'contract' => $oldContract, 'skin' => 'vector-2022',
];
$current = array_replace($original, [
	'touched' => '20261212120000', 'epoch' => 'new-file-epoch',
	'coreEpoch' => '20261212100000', 'contract' => $newContract,
]);
$readingOriginal = [
	'pageid' => 12, 'revision' => 34, 'touched' => $original['touched'],
	'epoch' => 'old-reading-epoch', 'coreEpoch' => $original['coreEpoch'],
	'format' => 5, 'sourceEpoch' => $original['epoch'], 'graphContract' => $oldContract,
];
$readingCurrent = array_replace($readingOriginal, [
	'touched' => $current['touched'], 'epoch' => 'new-reading-epoch',
	'coreEpoch' => $current['coreEpoch'], 'sourceEpoch' => $current['epoch'],
	'graphContract' => $newContract,
]);

foreach (['html' => [$original, $current], 'reading' => [$readingOriginal, $readingCurrent]] as $kind => [$before, $after]) {
	check(Identity::sameSubject($before, $after, $kind), 'Only deployment/touch fields changed');
	check(Identity::sameSubject($before, $before, $kind), 'Exact subject');
	foreach ([['pageid', 13], ['revision', 35], ['format', 'unsupported'], ['revision', '34']] as [$field, $value]) {
		check(!Identity::sameSubject($before, array_replace($after, [$field => $value]), $kind),
			'Different or unsupported subject: ' . $field);
	}
	check(!Identity::sameSubject($before, array_replace($after, ['revision' => 0]), $kind), 'Invalid revision');
	check(!Identity::sameSubject($before, array_replace($after, ['touched' => 'bad']), $kind), 'Invalid touched');
	check(!Identity::sameSubject($before, $after + ['unknown' => true], $kind), 'Unknown identity schema');
	$missing = $after;
	unset($missing['revision']);
	check(!Identity::sameSubject($before, $missing, $kind), 'Incomplete identity');
	$badContract = $kind === 'html' ? 'contract' : 'graphContract';
	check(!Identity::sameSubject($before, array_replace($after, [$badContract => 'bad']), $kind), 'Malformed contract');

	$entry = [
		'generation' => str_repeat('c', 32), 'identity' => $before,
		'created' => 100, 'expires' => 200, 'body' => '<p>Original / contenu public</p>',
	];
	$stamp = ['version' => 3, 'contract' => $oldContract, 'nodes' => [['id' => 12, 'revision' => 34]]];
	if ($kind === 'html') {
		$entry['variant'] = $variant;
		$entry['headers'] = ['Content-Type' => ['text/html']];
		$entry['reviewed_proof'] = ['stamp' => $stamp, 'body_sha256' => hash('sha256', $entry['body'])];
	} else {
		$entry['metadata'] = ['_graph_cache' => $stamp];
	}
	// Independent legacy v1 formula, frozen before this refactor.
	$legacy = $entry;
	$legacy['body'] = hash('sha256', $legacy['body']);
	$domain = 'Wikidebates-parent-file-retention-v1';
	$legacyMac = hash_hmac('sha256',
		json_encode([$domain, $wiki, $kind, $page, $variant, $legacy],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
		hash_hmac('sha256', $domain, $secret, true));
	$entry['retention'] = ['version' => 1, 'mac' => $legacyMac];
	check(Seal::verifies($entry, $kind, $wiki, $page, $variant, $secret), 'Existing v1 MAC remains verifiable');
	$unsigned = $entry;
	unset($unsigned['retention']);
	check(Seal::create($unsigned, $kind, $wiki, $page, $variant, $secret) === $entry['retention'], 'Byte-compatible v1 publication');
	check(Seal::create($entry, $kind, $wiki, $page, $variant, $secret) === null, 'Never re-sign an existing sealed entry');
	check(!Seal::verifies($unsigned, $kind, $wiki, $page, $variant, $secret), 'Unsealed candidate rejected');

	// Comparing a newer subject identity must not change the original proof.
	$frozen = serialize($entry);
	check(Identity::sameSubject($entry['identity'], $after, $kind), 'Original candidate, new runtime');
	check(serialize($entry) === $frozen, 'Comparison never changes stored data');
	check(!Seal::verifies(array_replace($entry, ['identity' => $after]), $kind, $wiki, $page, $variant, $secret), 'No identity relabeling');
	foreach ([
		'body' => 'Changed', 'created' => 101, 'expires' => 201,
		'generation' => str_repeat('d', 32), 'retention' => ['version' => 2, 'mac' => $legacyMac],
	] as $field => $value) {
		check(!Seal::verifies(array_replace($entry, [$field => $value]), $kind, $wiki, $page, $variant, $secret), 'Tampering: ' . $field);
	}
	$mutated = $entry;
	if ($kind === 'html') {
		$mutated['reviewed_proof']['stamp']['nodes'] = [];
	} else {
		$mutated['metadata']['_graph_cache']['nodes'] = [];
	}
	check(!Seal::verifies($mutated, $kind, $wiki, $page, $variant, $secret), 'Removing original source witness');
	check(!Seal::verifies($entry, $kind, 'enwikidebates', $page, $variant, $secret), 'Wrong wiki');
	check(!Seal::verifies($entry, $kind, $wiki, 'Other_page', $variant, $secret), 'Wrong page');
	check(!Seal::verifies($entry, $kind, $wiki, $page, 'other-variant', $secret), 'Wrong variant');
	check(!Seal::verifies($entry, $kind, $wiki, $page, $variant, str_repeat('other-key', 5)), 'Revoked key');
	check(!Seal::verifies($entry, $kind, $wiki, $page, $variant, 'short'), 'Invalid key');
	$epoch = str_repeat('e', 64);
	$source = Policy::legacySource($before, $kind);
	check(is_string($source), 'Exact legacy migration digest');
	$review = ['security_epoch' => $epoch, 'legacy_sources' => [$source => $epoch]];
	check(Policy::acceptsSeal(false, $entry, $kind), 'V1 default behavior');
	check(Policy::acceptsSeal($review, $entry, $kind), 'Explicit V1 predecessor approval');
	check(!Policy::acceptsSeal(['security_epoch' => $epoch, 'legacy_sources' => []], $entry, $kind), 'Unapproved predecessor');
	check(!Policy::acceptsSeal(array_replace($review, ['security_epoch' => str_repeat('f', 64)]), $entry, $kind),
		'Previous V1 approval does not survive security epoch rotation');
	$v2 = $unsigned;
	$v2['retention'] = Seal::create($unsigned, $kind, $wiki, $page, $variant, $secret, $epoch);
	check(Seal::verifies($v2, $kind, $wiki, $page, $variant, $secret), 'Authenticate V2');
	check(Policy::acceptsSeal($review, $v2, $kind), 'Current independent security epoch');
	$sources = [['pageid' => 77, 'revision' => 88, 'namespace' => 10, 'title' => 'Original_model']];
	$v3 = $unsigned;
	$v3['retention'] = Seal::create($unsigned, $kind, $wiki, $page, $variant, $secret, $epoch, $sources);
	check($v3['retention']['version'] === 3 && Seal::verifies($v3, $kind, $wiki, $page, $variant, $secret),
		'V3 authenticates the original transclusion manifest');
	check(Policy::acceptsSeal($review, $v3, $kind), 'V3 shares the independent security epoch');
	$pilotBase = ['security_epoch' => $epoch, 'legacy_sources' => []];
	$scope = Policy::scopeDigest($page, $before);
	check(is_string($scope), 'Exact pilot subject digest');
	$pilot = $pilotBase + ['scope' => [$scope]];
	check(Policy::configured($pilot) && Policy::epoch($pilot) === null,
		'Bounded pilot cannot authorize wiki-wide indirect or profile V2 approval');
	check(Policy::forSubject($pilot, $page, $before) === $pilotBase, 'Scoped subject gets reviewed V3 policy');
	check(Policy::acceptsSubjectSeal($pilot, $v3, $kind, $page, $before), 'Pilot accepts its original V3');
	check(!Policy::acceptsSubjectSeal($pilot, $v2, $kind, $page, $before), 'Pilot refuses V2 even with matching epoch');
	check(!Policy::acceptsSubjectSeal($pilot, $entry, $kind, $page, $before), 'Pilot refuses V1 migration');
	$scopedAfter = array_replace($after, ['touched' => $before['touched']]);
	check(Policy::forSubject($pilot, $page, $scopedAfter) === $pilotBase &&
		Policy::permitsIdentityChange($pilotBase, $before, $scopedAfter, $kind),
		'Ordinary compatible runtime rotation keeps exact approved pilot identity');
	foreach ([[$page, array_replace($before, ['revision' => 35])],
		[$page, array_replace($before, ['pageid' => 13])], [$page, $after],
		['Other_page', $before]] as [$excludedPage, $excludedIdentity]) {
		check(Policy::forSubject($pilot, $excludedPage, $excludedIdentity) === false, 'Outside scope stays V1');
		check(Policy::acceptsSubjectSeal($pilot, $entry, $kind, $excludedPage, $excludedIdentity),
			'Existing nonpilot V1 policy unchanged');
		check(!Policy::acceptsSubjectSeal($pilot, $v3, $kind, $excludedPage, $excludedIdentity),
			'No V3 after scope withdrawal or subject change');
	}
	foreach ([[], 'main', [$scope, $scope], ['bad'], array_fill(0, 257, $scope)] as $invalidScope) {
		$badPilot = array_replace($pilot, ['scope' => $invalidScope]);
		check(!Policy::configured($badPilot) && Policy::forSubject($badPilot, $page, $before) === [],
			'Invalid scope cannot silently fall back to V1 or grant V3');
	}
	$badPilot = array_replace($pilot, ['legacy_sources' => [$source => $epoch]]);
	check(!Policy::configured($badPilot), 'Bounded pilot never migrates legacy sources');
	check(!Policy::configured($pilot + ['unknown' => true]), 'Unknown pilot fields refused');
	check(Policy::forSubject($pilot, $page, array_replace($before, ['pageid' => '12'])) === [],
		'Malformed subject cannot obtain an approval');
	check(!Policy::acceptsSubjectSeal(array_replace($pilot, ['security_epoch' => str_repeat('f', 64)]),
		$v3, $kind, $page, $before), 'Security epoch revocation works for pilot');
	check(!Policy::acceptsSeal(array_replace($review, ['security_epoch' => str_repeat('f', 64)]), $v3, $kind),
		'Security revocation refuses V3');
	$mutatedSources = $v3;
	$mutatedSources['retention']['transclusions'] = [];
	check(!Seal::verifies($mutatedSources, $kind, $wiki, $page, $variant, $secret), 'Cannot strip original transclusions');
	$mutatedSources = $v3;
	$mutatedSources['retention']['transclusions'][0]['revision']++;
	check(!Seal::verifies($mutatedSources, $kind, $wiki, $page, $variant, $secret), 'Cannot relabel historical revision');
	check(Seal::create($unsigned, $kind, $wiki, $page, $variant, $secret, null, $sources) === null,
		'No source-bearing seal without independent security epoch');
	check(!Policy::acceptsSeal(false, $v2, $kind), 'Disabled independent policy refuses V2');
	check(!Policy::acceptsSeal(array_replace($review, ['security_epoch' => str_repeat('f', 64)]), $v2, $kind),
		'Explicit security revocation refuses V2');
	$badEpoch = $v2;
	$badEpoch['retention']['security_epoch'] = str_repeat('f', 64);
	check(!Seal::verifies($badEpoch, $kind, $wiki, $page, $variant, $secret), 'Cannot change authenticated security epoch');
	$afterSoftware = array_replace($after, ['touched' => $before['touched']]);
	check(Policy::permitsIdentityChange($review, $before, $afterSoftware, $kind), 'Ordinary software changes are compatible');
	check(!Policy::permitsIdentityChange(false, $before, $afterSoftware, $kind), 'Opt-in required');
	check(!Policy::permitsIdentityChange($review, $before, $after, $kind), 'Dependency touches still fail closed');
	check(Policy::permitsIdentityChange($review, $before, $after, $kind, true), 'Reviewed source-bearing dependency change');
	check(!Policy::permitsIdentityChange($review, $before, array_replace($after, ['revision' => 35]), $kind, true),
		'Reviewed dependency retention never permits a new subject revision');
	check(!Policy::permitsIdentityChange($review, $before, array_replace($afterSoftware, ['revision' => 35]), $kind),
		'New own revision always refuses');
	check(Policy::legacySource($afterSoftware, $kind) !== $source, 'Migration is bound to original deployment epochs');
}
check(!Identity::sameSubject($original, array_replace($current, ['skin' => 'minerva']), 'html'), 'Wrong skin');
check(!Identity::sameSubject($original, $readingOriginal, 'html'), 'Different cache formats');
check(!Identity::sameSubject($original, $current, 'unknown'), 'Unknown kind');
echo "FILE_REPLAY_ENVELOPE=PASS\n";
