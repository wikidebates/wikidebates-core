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
final class WitnessTestPolicy {
	public static bool $approved = false;
	public static function indirectEnabled(): bool { return self::$approved; }
}
final class WitnessTestServices {
	public static bool $foreign = false;
	public static function getInstance(): self { return new self(); }
	public function getRepoGroup(): self { return $this; }
	public function hasForeignRepos(): bool { return self::$foreign; }
}
class_alias(WitnessTestPolicy::class, 'MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy');
class_alias(WitnessTestServices::class, 'MediaWiki\MediaWikiServices');
check(Witness::capture(new WitnessTestOutput()) === [], 'Normal output can supply an empty source list');
check(Witness::capture(new WitnessTestOutput(['ext.categoryTree'])) === null, 'CategoryTree module refuses new durable witness');
check(Witness::capture(new WitnessTestOutput([], ['ext.categoryTree.styles'])) === null, 'CategoryTree styles refuse witness');
check(Witness::capture(new WitnessTestOutput(['ext.Interlanguage'])) === null, 'Foreign Interlanguage output refuses local-only witness');
check(Witness::capture(new WitnessTestOutput(['other.module'])) === [], 'Unrelated module does not trigger this targeted veto');
check(Witness::capture(new WitnessTestOutput([], [], ['media'])) === null, 'Media needs global review');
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
echo "FILE_DIRECT_INTERLANGUAGE_LOCAL_SOURCES=PASS\n";
WitnessTestPolicy::$approved = true;
$interface = array_replace($missing, ['link' => new WitnessTestLink(NS_MEDIAWIKI, 'Message')]);
$image = [['link' => new WitnessTestLink(6, 'Example.png')]];
$editorial = new WitnessTestOutput([], [], $image, [$present, $interface]);
check(Witness::capture($editorial) === [$a], 'Local image and fallback preserve real dependencies');
$message = array_replace($interface, ['pageid' => 12, 'revid' => 31]);
check($capture([$message]) === [['pageid' => 12, 'revision' => 31, 'namespace' => 8, 'title' => 'Message']],
	'Real interface revision is still checked');
check($capture([array_replace($message, ['revid' => null])]) === null, 'Unknown revision refused');
check($pair(new WitnessTestOutput(['ext.Interlanguage'], [], $image, [$present])) === null &&
	$pair(new WitnessTestOutput(['ext.Interlanguage'], [], [], [$interface])) === null,
	'Global review cannot expand direct-pair scope');
WitnessTestServices::$foreign = true;
check(Witness::capture($editorial) === null, 'A foreign repository prevents assuming local media');
WitnessTestPolicy::$approved = false;
echo "FILE_EDITORIAL_ASSETS=PASS\n";
// The new ordinary policy remains closed without its explicit native review.
$additions = new ReflectionMethod(Witness::class, 'editorialLinkAdditions');
check($additions->invoke(null, ['en:Original'], ['en:Original', 'de:Übersetzung']),
	'Reviewed ordinary navigation may append a language link');
check($additions->invoke(null, [], ['fr:Titre']), 'Reviewed navigation may start from an empty native list');
foreach ([
	[['en:Original'], ['en:Replacement']],
	[['en:Original'], []],
	[['en:Original'], ['de:Third', 'en:Original']],
	[[], ['not-a-language-link']],
	[[], ["fr:Malformed\nTitle"]],
] as [$beforeLinks, $afterLinks]) {
	check(!$additions->invoke(null, $beforeLinks, $afterLinks), 'Malformed or replaced native links refuse');
}
check(Witness::capture($pairOutput) === null, 'Without review ordinary foreign module veto is unchanged');
echo "FILE_EDITORIAL_LANGUAGE_LINK_POLICY=PASS\n";

// A durable source observation may overlap an ordinary graph repair.
// Exercise the same predicate used between the two PRIMARY reads and
// the actual multi-batch SQL observation, without simulating a publication.
$epochCompatible = new ReflectionMethod(Witness::class, 'epochCompatible');
foreach ([
	[7, 7, false, true], [7, 8, false, false],
	[7, 7, true, true], [7, 8, true, true], [8, 7, true, false],
	[null, null, true, true], [7, null, true, false], [null, 7, true, false],
] as [$before, $after, $durable, $expected]) {
	check($epochCompatible->invoke(null, $before, $after, $durable) === $expected,
		'Only durable observation may cross forward editorial repair');
}
final class WitnessTestJournal {
	public const TABLE = 'fixture_journal';
	public static function fencePredicate(...$args): string { return 'strict-fence'; }
}
class_alias(WitnessTestJournal::class, 'MediaWiki\\Extension\\Wikidebates\\ArgumentGraph\\GraphChangeJournal');
final class WitnessTestQuery {
	public function __construct(private array $rows, private WitnessTestDb $db) {}
	public function __call(string $name, array $args): self {
		if ($name === 'andWhere') { $this->db->predicates[] = $args[0]; }
		return $this;
	}
	public function fetchResultSet(): array { return $this->rows; }
}
final class WitnessTestDb {
	public array $predicates = [];
	public function __construct(private array $batches) {}
	public function newSelectQueryBuilder(): WitnessTestQuery {
		return new WitnessTestQuery(array_shift($this->batches), $this);
	}
	public function tableName(string $name): string { return $name; }
}
class_alias(WitnessTestDb::class, 'Wikimedia\\Rdbms\\IDatabase');
$sources = [];
$first = $second = [];
for ($i = 1; $i <= 251; $i++) {
	$sources[$i] = ['pageid' => $i, 'revision' => $i, 'namespace' => 0, 'title' => 'Fixture_' . $i];
	$row = (object)['rev_id' => $i, 'page_id' => $i, 'page_namespace' => 0,
		'page_title' => 'Fixture_' . $i, 'page_latest' => $i, 'page_touched' => '20261220000000',
		'page_is_redirect' => 0, 'page_content_model' => 'wikitext',
		'wagc_generation' => $i <= 250 ? 7 : 8, 'wagc_valid_until' => time() + 60];
	if ($i <= 250) { $first[] = $row; } else { $second[] = $row; }
}
$observe = new ReflectionMethod(Witness::class, 'observe');
$run = static fn(WitnessTestDb $db, bool $durable) => $observe->invoke(
	null, $db, $sources, null, [], str_repeat('a', 64), 7, $durable);
$db = new WitnessTestDb([$first, $second]);
$result = $run($db, true);
check($result !== null && $result['epoch'] === 8 && count($result['rows']) === 251,
	'Durable historical source batches survive a forward repair');
check(count($db->predicates) === 2 &&
	count(array_filter($db->predicates, static fn($p) => str_contains($p, 'file_quarantine'))) === 2,
	'Every durable batch still checks the quarantine veto');
check($run(new WitnessTestDb([$first, $second]), false) === null,
	'Strict source observation still requires an identical epoch');
$old = clone $second[0];
$old->wagc_generation = 6;
check($run(new WitnessTestDb([$first, [$old]]), true) === null,
	'Older than the authenticated witness is refused');
check($run(new WitnessTestDb([$first, []]), true) === null,
	'Missing or quarantined source rows cannot be admitted');
echo "FILE_DURABLE_EDITORIAL_EPOCH=PASS\n";


// A parent converted into a redirect, moved to a different namespace,
// or changed content model still has an authenticated historical revision.
// Strict readers retain their original current-node-shape restriction.
if (!defined('NS_MAIN')) { define('NS_MAIN', 0); }
$node = ['id' => 1, 'title' => 'Fixture_1', 'revision' => 1];
$subject = $sources[2] + ['touched' => '20261220000000'];
$nodeRows = static fn(WitnessTestDb $db, bool $durable) => $observe->invoke(
	null, $db, array_slice($sources, 0, 2, true), $subject, [1 => $node],
	str_repeat('a', 64), 7, $durable);
foreach ([
	['page_is_redirect' => 1], ['page_namespace' => 10], ['page_content_model' => 'json'],
] as $change) {
	$changed = (object)array_replace((array)$first[0], $change);
	check($nodeRows(new WitnessTestDb([[$changed, $first[1]]]), true) !== null,
		'A durable file admits an unchanged public historical parent across indirect editorial shape change');
	check($nodeRows(new WitnessTestDb([[$changed, $first[1]]]), false) === null,
		'Strict graph reader still refuses changed current node shape');
}
$redirectedSubject = clone $first[1];
$redirectedSubject->page_is_redirect = 1;
check($nodeRows(new WitnessTestDb([[$first[0], $redirectedSubject]]), true) === null,
	'The same durable policy still refuses a redirect of the subject itself');
check($nodeRows(new WitnessTestDb([[$first[1]]]), true) === null,
	'An absent historical parent revision remains a refusal');
echo "FILE_DURABLE_HISTORICAL_NODE_SHAPE=PASS\n";

echo "FILE_TRANSCLUSION_WITNESS_SCHEMA=PASS\n";
