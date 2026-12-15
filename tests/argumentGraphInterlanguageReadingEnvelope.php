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
