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
// Standalone ParserOutput-shaped test doubles. The real output and SQL
// visibility are covered by the separate MediaWiki HTTP lab.
final class WitnessTestOutput {
	public function __construct(private array $modules = [], private array $styles = [],
		private array $media = []) {}
	public function getModules(): array { return $this->modules; }
	public function getModuleStyles(): array { return $this->styles; }
	public function getLinkList(string $kind): array { return $kind === 'media' ? $this->media : []; }
	public function getExtensionData(string $key): mixed { return null; }
}
final class WitnessTestLinkTypes {
	public const MEDIA = 'media';
	public const TEMPLATE = 'template';
}
final class WitnessTestGraphCache {
	public const DATA_KEY = 'test-graph-stamp';
}
class_alias(WitnessTestOutput::class, 'MediaWiki\Parser\ParserOutput');
class_alias(WitnessTestLinkTypes::class, 'MediaWiki\Parser\ParserOutputLinkTypes');
class_alias(WitnessTestGraphCache::class, 'MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache');
check(Witness::capture(new WitnessTestOutput()) === [], 'Normal output can supply an empty source list');
check(Witness::capture(new WitnessTestOutput(['ext.categoryTree'])) === null, 'CategoryTree module refuses new durable witness');
check(Witness::capture(new WitnessTestOutput([], ['ext.categoryTree.styles'])) === null, 'CategoryTree styles refuse witness');
check(Witness::capture(new WitnessTestOutput(['ext.Interlanguage'])) === null, 'Foreign Interlanguage output refuses local-only witness');
check(Witness::capture(new WitnessTestOutput(['other.module'])) === [], 'Unrelated module does not trigger this targeted veto');
check(Witness::capture(new WitnessTestOutput([], [], ['media'])) === null, 'Media remains unsupported');
echo "FILE_TRANSCLUSION_WITNESS_SCHEMA=PASS\n";
