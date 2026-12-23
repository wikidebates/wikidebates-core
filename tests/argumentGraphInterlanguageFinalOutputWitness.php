<?php

require_once __DIR__ . '/../src/Reading/InterlanguageFinalOutputWitness.php';

use MediaWiki\Extension\Wikidebates\Reading\InterlanguageFinalOutputWitness as Witness;

if (!class_exists(\Dom\HTMLDocument::class)) { throw new RuntimeException('PHP 8.4 HTML5 DOM required'); }
$self = 'https://en.example.test/wiki/A?one=1&two=2';
$peer = 'https://fr.example.test/wiki/B';
$canonical = '<link rel="canonical" href="https://en.example.test/wiki/A?one=1&amp;two=2">';
$en = '<link rel="alternate" hreflang="en" href="https://en.example.test/wiki/A?one=1&amp;two=2">';
$fr = '<link rel="alternate" hreflang="fr" href="https://fr.example.test/wiki/B">';
$head = $canonical . $en . $fr;
$wrap = static fn(string $head, string $body = ''): string =>
	'<!doctype html><html lang="en"><head><title>Fixture</title>' . $head .
	'</head><body><p>Public fixture</p>' . $body . '</body></html>';
$matches = static fn(string $html): bool => Witness::matchesHead($html, 'en', $self, 'fr', $peer);
if (!$matches($wrap($head)) ||
	!$matches($wrap($fr . $canonical . $en . '<link rel="alternate" type="application/atom+xml" href="/feed">')) ||
	!$matches($wrap($head . '<script>const text = "<link rel=canonical>";</script>'))) {
	throw new RuntimeException('Valid canonical cluster refused');
}
$bad = [
	'missing-self' => $wrap($canonical . $fr),
	'missing-peer' => $wrap($canonical . $en),
	'missing-canonical' => $wrap($en . $fr),
	'wrong-peer' => $wrap(str_replace('/wiki/B', '/wiki/C', $head)),
	'wrong-self' => $wrap(str_replace('one=1', 'one=3', $head)),
	'duplicate-peer' => $wrap($head . $fr),
	'duplicate-canonical' => $wrap($head . $canonical),
	'third-edition' => $wrap($head . str_replace('hreflang="fr"', 'hreflang="de"', $fr)),
	'comment-only-peer' => $wrap($canonical . $en . '<!--' . $fr . '-->'),
	'body-peer' => $wrap($canonical . $en, $fr),
	'body-duplicate' => $wrap($head, $fr),
	'base' => $wrap('<base href="https://other.example.test/">' . $head),
	'noindex' => $wrap($head . '<meta name="robots" content="follow, NOINDEX">'),
	'none' => $wrap($head . '<meta name="googlebot" content="none">'),
	'refresh' => $wrap($head . '<meta http-equiv="refresh" content="0;url=/elsewhere">'),
	'comma-rel' => $wrap(str_replace('rel="alternate"', 'rel="alternate,"', $head)),
	'nonalternate' => $wrap($canonical . $en . str_replace('rel="alternate"', 'rel="stylesheet"', $fr)),
	'oversize' => $wrap($head, str_repeat('x', 8388608)),
	'invalid-utf8' => $wrap($head, "\xff"),
];
foreach ($bad as $name => $html) {
	if ($matches($html)) { throw new RuntimeException('Unexpected acceptance: ' . $name); }
}
if (Witness::matchesHead($wrap($head), 'en', $self, 'en', $peer) ||
	Witness::matchesHead($wrap($head), 'en', $self, 'fr', $self) ||
	Witness::matchesHead($wrap($head), 'en', $self, 'fr', 'javascript:alert(1)')) {
	throw new RuntimeException('Invalid expected cluster accepted');
}
echo "INTERLANGUAGE_FINAL_HEAD=PASS\n";
