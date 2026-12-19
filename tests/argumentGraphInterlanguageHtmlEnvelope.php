<?php

use MediaWiki\Extension\Wikidebates\Reading\InterlanguageHtmlEnvelope as Envelope;
use MediaWiki\Extension\Wikidebates\Reading\FilePublicationSeal as Seal;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayIdentity as Identity;

require_once __DIR__ . '/../src/Reading/FilePublicationSeal.php';
require_once __DIR__ . '/../src/Reading/FileReplayIdentity.php';
require_once __DIR__ . '/../src/Reading/FileTransclusionWitness.php';
require_once __DIR__ . '/../src/Reading/InterlanguageHtmlEnvelope.php';

function checkEnvelope(bool $ok, string $label): void {
	if (!$ok) { throw new RuntimeException($label); }
}
$wiki = 'dependentWiki';
$page = 'Public_peer';
$variant = 'exact-vector-variant';
$secret = random_bytes(32);
$localEpoch = str_repeat('d', 64);
$epochs = ['centralWiki' => str_repeat('a', 64), $wiki => str_repeat('b', 64)];
$identity = [
	'format' => Envelope::FORMAT, 'pageid' => 12, 'revision' => 34, 'touched' => '20261215010000',
	'epoch' => 'file-epoch', 'coreEpoch' => 'core-epoch', 'contract' => str_repeat('c', 64), 'skin' => 'vector-2022',
];
$source = ['version' => 1, 'wiki' => 'centralWiki', 'language' => 'fr', 'pageid' => 8, 'revision' => 9,
	'title' => 'Source', 'peer_language' => 'en', 'peer_title' => 'Public peer'];
$observation = ['wiki' => $wiki, 'pageid' => 12, 'revision' => 34, 'namespace' => 0, 'title' => $page, 'source' => $source];
$binding = Envelope::binding($observation, $epochs);
checkEnvelope(is_array($binding), 'Exact direct pair bound');
$body = '<!doctype html><html><head><link rel="alternate" hreflang="fr" href="https://example.test/Source"></head><body>Original public content</body></html>';
$stamp = ['namespace' => 0, 'title' => $page, 'revision' => 34, 'reason' => 'page-view',
	'version' => 2, 'contract' => $identity['contract'], 'epoch' => null, 'valid_until' => null,
	'nodes' => [], 'recent_sample' => null];
$proof = Envelope::proof($body, $stamp, $binding);
checkEnvelope(is_array($proof), 'Preassembled original body and metadata bound');
$sources = [['pageid' => 22, 'revision' => 33, 'namespace' => 10, 'title' => 'Template']];
$entry = ['generation' => str_repeat('e', 32), 'identity' => $identity, 'created' => time(),
	'expires' => time() + 300, 'variant' => $variant, 'body' => $body, 'headers' => [], 'reviewed_proof' => $proof];
$sign = static fn (array $candidate) => Envelope::createSeal($candidate, $wiki, $page, $variant, $secret, $localEpoch, $sources);
$verify = static fn (array $candidate) => Envelope::verifies($candidate, $identity, $wiki, $page, $variant, $secret, $localEpoch);
$seal = $sign($entry);
checkEnvelope(is_array($seal) && $seal['version'] === 3 && $seal['transclusions'] === $sources,
	'Original local historical sources MAC-bound with distinct candidate');
$saved = $entry + ['retention' => $seal];
$frozen = serialize($saved);
checkEnvelope($verify($saved) && Envelope::matchesObservation($saved, $observation, $epochs),
	'Exact positive pair candidate and original bytes');
checkEnvelope(serialize($saved) === $frozen && $sign($saved) === null, 'Never rewrite or re-sign');
checkEnvelope(!Seal::verifies($saved, 'html', $wiki, $page, $variant, $secret) &&
	!Seal::verifies($saved, 'reading', $wiki, $page, $variant, $secret), 'Existing HTML and Reading keys refuse candidate');
checkEnvelope(!Identity::sameSubject($identity, $identity, 'html'), 'Existing HTML identity policy refuses new format');
$oldIdentity = array_replace($identity, ['format' => 'WikidebatesReviewedGraphHTML-1']);
$old = array_replace($entry, ['identity' => $oldIdentity,
	'reviewed_proof' => ['stamp' => $stamp, 'body_sha256' => hash('sha256', $body)]]);
$oldSeal = Seal::create($old, 'html', $wiki, $page, $variant, $secret, $localEpoch, $sources);
checkEnvelope(is_array($oldSeal) && Seal::verifies($old + ['retention' => $oldSeal], 'html', $wiki, $page, $variant, $secret),
	'Existing HTML-1 V3 policy unchanged');
checkEnvelope(!$verify($old + ['retention' => $oldSeal]) && $sign($old) === null, 'No legacy promotion');
foreach ([
	'body' => 'different body', 'expires' => $saved['expires'] + 1,
	'variant' => 'mobile', 'generation' => str_repeat('f', 32),
	'headers' => ['unexpected'], 'identity' => $oldIdentity,
	'publication_source_expires' => time() + 1, 'retained_generation' => str_repeat('e', 32),
	'retention' => ['version' => 2, 'security_epoch' => $localEpoch, 'mac' => $seal['mac']],
] as $field => $changed) {
	checkEnvelope(!$verify(array_replace($saved, [$field => $changed])), 'Reject modified ' . $field);
}
foreach (['pageid', 'revision', 'title', 'wiki', 'epoch'] as $field) {
	$changed = $saved;
	$changed['reviewed_proof']['interlanguage']['source'][$field] =
		is_int($binding['source'][$field]) ? $binding['source'][$field] + 1 : 'changed';
	checkEnvelope(!$verify($changed), 'Reject modified source ' . $field);
}
$changed = $saved;
$changed['retention']['transclusions'][0]['revision']++;
checkEnvelope(!$verify($changed), 'Cannot change historical local sources');
$changed = $saved;
$changed['reviewed_proof']['stamp']['title'] = 'Wrong';
checkEnvelope(!$verify($changed), 'Cannot relabel original graph witness');
$remap = $observation;
$remap['source']['revision']++;
checkEnvelope(!Envelope::matchesObservation($saved, $remap, $epochs), 'Source revision change refuses original complete HTML');
$rotated = $epochs;
$rotated['centralWiki'] = str_repeat('f', 64);
checkEnvelope(!Envelope::matchesObservation($saved, $observation, $rotated), 'No old pair reuse after rotation');
checkEnvelope(!Envelope::verifies($saved, $identity, $wiki, $page, $variant, $secret, str_repeat('f', 64)), 'Local epoch remains independent');
checkEnvelope(!Envelope::verifies($saved, $identity, $wiki, $page, $variant, random_bytes(32), $localEpoch), 'Wrong key');
checkEnvelope(Envelope::binding([], $epochs) === null &&
	Envelope::binding($observation + ['private' => []], $epochs) === null &&
	Envelope::binding(array_replace($observation, ['namespace' => 1]), $epochs) === null &&
	Envelope::binding(array_replace($observation, ['title' => 'Wrong']), $epochs) === null &&
	Envelope::binding($observation, [$wiki => $epochs[$wiki]]) === null,
	'No negative, ambiguous, private or incomplete observation');
$wrong = $entry;
$wrong['identity']['revision']++;
checkEnvelope($sign($wrong) === null, 'No subject mismatch at publication');
$wrong = $entry;
$wrong['expires'] = time() - 1;
checkEnvelope($sign($wrong) === null, 'No expired publication');
$wrong = $entry;
$wrong['publication_source_expires'] = time() + 5;
checkEnvelope($sign($wrong) === null, 'Independent deadline not yet approved');
echo "INTERLANGUAGE_HTML_ENVELOPE=PASS\n";

// Durable publication requires an explicit original marker and fresh
// source deadline. The domain and every original field remain MAC-bound.
$durable = array_replace($entry, ['expires' => time() + 1800,
	'publication_source_expires' => time() + 300, 'retained_generation' => $entry['generation']]);
$durableSeal = Envelope::createSeal($durable, $wiki, $page, $variant, $secret, $localEpoch, $sources, true);
checkEnvelope(is_array($durableSeal) && $sign($durable) === null, 'Explicit durable creation only');
$durable += ['retention' => $durableSeal];
$touch = array_replace($identity, ['touched' => '20261215020000']);
$verifyDurable = static fn(array $candidate, ?array $current = null): bool =>
	Envelope::verifies($candidate, $current ?? $touch, $wiki, $page, $variant, $secret, $localEpoch, true);
checkEnvelope($verifyDurable($durable) && !$verify($durable) && !$verifyDurable($saved),
	'Opt-in durable subject across touch; no strict promotion');
foreach (['retained_generation' => str_repeat('f', 32), 'publication_source_expires' => time() + 10,
	'expires' => $durable['expires'] + 1] as $field => $value) {
	checkEnvelope(!$verifyDurable(array_replace($durable, [$field => $value])), 'Original durable MAC binds ' . $field);
}
foreach (['revision' => 35, 'skin' => 'minerva', 'epoch' => 'other',
	'coreEpoch' => 'other', 'contract' => str_repeat('f', 64)] as $field => $value) {
	checkEnvelope(!$verifyDurable($durable, array_replace($touch, [$field => $value])),
		'No durable transition of ' . $field);
}
$expiredSource = array_replace($entry, ['created' => time() - 60, 'expires' => time() + 1800,
	'publication_source_expires' => time() - 30, 'retained_generation' => $entry['generation']]);
checkEnvelope(Envelope::createSeal($expiredSource, $wiki, $page, $variant, $secret, $localEpoch, $sources, true) === null,
	'No signing expired source');
checkEnvelope(Envelope::createSeal($durable, $wiki, $page, $variant, $secret, $localEpoch, $sources, true) === null,
	'No re-signing durable bytes');
echo "INTERLANGUAGE_DURABLE_ENVELOPE=PASS\n";
