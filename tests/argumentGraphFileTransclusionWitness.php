<?php

// Pure schema tests: the real ParserOutput and historical visibility
// checks run separately in the isolated MediaWiki/MariaDB fixture.
use MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness as Witness;

require_once __DIR__ . '/../src/Reading/FileTransclusionWitness.php';

function check(bool $ok, string $message): void {
	if (!$ok) { throw new RuntimeException($message); }
}
$a = ['pageid' => 10, 'revision' => 20, 'namespace' => 10, 'title' => 'Original_model'];
$b = ['pageid' => 11, 'revision' => 30, 'namespace' => 0, 'title' => 'Transcluded_page'];
check(Witness::valid([]), 'No native transclusion');
check(Witness::valid([$a, $b]), 'Original revisions with canonical order');
check(!Witness::valid(null), 'Unknown source list');
check(!Witness::valid([$b, $a]), 'Noncanonical order');
check(!Witness::valid([$a, $a]), 'Duplicate revision');
check(!Witness::valid([$a + ['extra' => true]]), 'Unknown source field');
foreach (['pageid', 'revision', 'namespace', 'title'] as $field) {
	$bad = $a;
	unset($bad[$field]);
	check(!Witness::valid([$bad]), 'Missing field: ' . $field);
}
foreach ([['pageid', 0], ['revision', 0], ['revision', '20'], ['namespace', -1],
	['title', ''], ['title', str_repeat('x', 256)]] as [$field, $value]) {
	check(!Witness::valid([array_replace($a, [$field => $value])]), 'Invalid field: ' . $field);
}
echo "FILE_TRANSCLUSION_WITNESS_SCHEMA=PASS\n";
