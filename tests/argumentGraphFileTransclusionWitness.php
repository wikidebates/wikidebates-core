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
		private array $media = [], private array $templates = [], private array $languageLinks = []) {}
	public function getLanguageLinks(): array { return $this->languageLinks; }
	public function getModules(): array { return $this->modules; }
	public function getModuleStyles(): array { return $this->styles; }
	public function getLinkList(string $kind): array { return $kind === 'media' ? $this->media : $this->templates; }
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
$nativeLinks = ['en:Original authored link'];
check(Witness::languageLinks(new WitnessTestOutput([], [], [], [], $nativeLinks)) === $nativeLinks,
	'Original native language metadata');
check(Witness::matchesOutputBoundary(new WitnessTestOutput(), []), 'Ordinary output remains eligible');
check(Witness::matchesOutputBoundary(new WitnessTestOutput([], [], [], [], $nativeLinks), $nativeLinks),
	'Unchanged authored interlanguage metadata is not a new foreign producer');
check(!Witness::matchesOutputBoundary(new WitnessTestOutput([], [], [], [], ['en:Injected link']), $nativeLinks),
	'Foreign replacement after native parse refused');
check(!Witness::matchesOutputBoundary(new WitnessTestOutput([], [], [], [], $nativeLinks), []),
	'Foreign addition after native parse refused');
check(!Witness::matchesOutputBoundary(new WitnessTestOutput(['ext.Interlanguage']), []),
	'Late foreign producer module refused even with no link');
check(!Witness::matchesOutputBoundary(new WitnessTestOutput([], ['ext.categoryTree.styles']), []),
	'Late CategoryTree producer refused');
check(!Witness::matchesOutputBoundary(new WitnessTestOutput(), null), 'Unknown original links refused');
check(Witness::languageLinks(new WitnessTestOutput([], [], [], [], [new stdClass()])) === null,
	'Unknown native language metadata refused');
// Native missing-template sentinel versus an unknown revision of an
// existing page. Preserve exact historical sources when both occur.
if (!defined('NS_MEDIAWIKI')) { define('NS_MEDIAWIKI', 8); }
final class WitnessTestLink {
	public function __construct(private int $namespace, private string $title,
		private bool $external = false) {}
	public function isExternal(): bool { return $this->external; }
	public function getNamespace(): int { return $this->namespace; }
	public function getDBkey(): string { return $this->title; }
}
$missing = ['link' => new WitnessTestLink(10, 'Missing_model'), 'pageid' => 0, 'revid' => null];
$present = ['link' => new WitnessTestLink(10, 'Original_model'), 'pageid' => 10, 'revid' => 20];
$capture = static fn(array $templates): ?array => Witness::capture(new WitnessTestOutput([], [], [], $templates));
check($capture([$missing]) === [], 'MW 1.43 missing local template records explicit null revision');
check($capture([$present, $missing]) === [$a], 'Missing template does not discard real historical sources');
check($capture([array_replace($missing, ['revid' => 0])]) === [], 'Legacy missing template sentinel');
foreach ([
	array_replace($missing, ['pageid' => 10]),
	array_replace($missing, ['pageid' => 10, 'revid' => 0]),
	array_replace($missing, ['pageid' => 0, 'revid' => 20]),
	array_replace($missing, ['pageid' => '0']),
	array_replace($missing, ['link' => new WitnessTestLink(10, 'Missing_model', true)]),
	array_replace($missing, ['link' => new WitnessTestLink(NS_MEDIAWIKI, 'Message')]),
	array_replace($missing, ['link' => new WitnessTestLink(NS_MEDIAWIKI, 'Message'), 'revid' => 0]),
	array_diff_key($missing, ['revid' => true]),
] as $unsupported) {
	check($capture([$present, $unsupported]) === null, 'Incomplete or ambiguous source cannot be omitted');
}
// The new entry point still refuses if the optional observer is absent,
// and must never weaken the ordinary path, even with a positive observer.
// The actual observer and real historical sources are tested in Farm #935.
final class WitnessTestTitle {}
class_alias(WitnessTestTitle::class, 'MediaWiki\Title\Title');
$title = new WitnessTestTitle();
$pairOutput = new WitnessTestOutput(['ext.Interlanguage'], [], [], [$present, $missing]);
check(Witness::captureDirectInterlanguageSources($pairOutput, $title, []) === null,
	'Missing direct pair observer is a refusal');
final class WitnessTestPairObserver {
	public static bool $allowed = true;
	public static function matchesOriginalProjection($output, $title, array $observation): bool {
		return self::$allowed && $observation === ['fixture' => true];
	}
}
class_alias(WitnessTestPairObserver::class, 'InterlanguageDirectPairObservation');
$pair = static fn(WitnessTestOutput $output, array $observation = ['fixture' => true]): ?array =>
	Witness::captureDirectInterlanguageSources($output, $title, $observation);
check($pair($pairOutput) === [$a], 'Separate projection capture reuses exact local source extraction');
check(Witness::capture($pairOutput) === null && !Witness::matchesOutputBoundary($pairOutput, []),
	'No change to the original local-only veto');
check($pair($pairOutput, []) === null, 'Projection rejection refuses local capture');
WitnessTestPairObserver::$allowed = false;
check($pair($pairOutput) === null, 'Observer refusal is mandatory');
WitnessTestPairObserver::$allowed = true;
foreach ([
	new WitnessTestOutput([], [], [], [$present]),
	new WitnessTestOutput(['ext.Interlanguage', 'ext.categoryTree'], [], [], [$present]),
	new WitnessTestOutput(['ext.Interlanguage'], ['ext.categoryTree.styles'], [], [$present]),
	new WitnessTestOutput(['ext.Interlanguage'], [], ['media'], [$present]),
	new WitnessTestOutput(['ext.Interlanguage'], [], [], [$present], ['de:Third']),
	new WitnessTestOutput(['ext.Interlanguage'], [], [], [array_replace($present, ['revid' => null])]),
] as $unsupported) {
	check($pair($unsupported) === null, 'No other source veto is relaxed');
}
// Isolated automatic UI-only Reading body. No full HTML or old capture
// gains authority; the actual Interlanguage producer needs native tests.
check(Witness::captureAutomaticReadingSources($pairOutput, $title) === null,
	'Absent automatic classifier refuses');
final class WitnessTestAutomaticObserver {
	public static ?string $state = 'native';
	public static function inspectOriginalAutomaticOutput($output, $title): ?string { return self::$state; }
}
class_alias(WitnessTestAutomaticObserver::class, 'InterlanguageExtension');
foreach (['native', 'supplemental', 'same-title'] as $state) {
	WitnessTestAutomaticObserver::$state = $state;
	check(Witness::captureAutomaticReadingSources($pairOutput, $title) === [$a],
		'Automatic-only body can capture exact local sources: ' . $state);
}
foreach ([null, 'magic', 'mixed', 'no-match', 'ambiguous-native'] as $state) {
	WitnessTestAutomaticObserver::$state = $state;
	check(Witness::captureAutomaticReadingSources($pairOutput, $title) === null,
		'Unclassified or non-positive UI refuses');
}
WitnessTestAutomaticObserver::$state = 'native';
foreach ([
	new WitnessTestOutput([], [], [], [$present]),
	new WitnessTestOutput(['ext.Interlanguage', 'ext.categoryTree'], [], [], [$present]),
	new WitnessTestOutput(['ext.Interlanguage'], ['ext.categoryTree.styles'], [], [$present]),
	new WitnessTestOutput(['ext.Interlanguage'], [], ['media'], [$present]),
	new WitnessTestOutput(['ext.Interlanguage'], [], [], [$present], ['de:Third']),
	new WitnessTestOutput(['ext.Interlanguage'], [], [], [array_replace($present, ['revid' => null])]),
] as $unsupported) {
	check(Witness::captureAutomaticReadingSources($unsupported, $title) === null,
		'Other source vetoes remain active');
}
check(Witness::capture($pairOutput) === null && !Witness::matchesOutputBoundary($pairOutput, []),
	'Automatic-only Reading capture does not authorize full HTML');
echo "FILE_AUTOMATIC_READING_LOCAL_SOURCES=PASS\n";
echo "FILE_DIRECT_INTERLANGUAGE_LOCAL_SOURCES=PASS\n";
echo "FILE_TRANSCLUSION_WITNESS_SCHEMA=PASS\n";
