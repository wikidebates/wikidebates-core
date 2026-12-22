<?php
/**
 * Native PHP behaviour contract and isolated renderer benchmark.
 * The same driver can load a second native source checkout for paired timings.
 * No MediaWiki installation, network or live semantic database is used.
 */
use MediaWiki\Extension\DebatePHP\{ArgumentRenderer, DebateAssessmentContext, DebateRenderer, JsonData, NativeText, SemanticReadResult};

$options = getopt('', ['root:', 'repeats:', 'warmup:', 'context:', 'retirement-reference', 'adjacent-reference', 'assessment-retirement-reference']);
$root = realpath($options['root'] ?? dirname(__DIR__, 2));
if ($root === false) {
	throw new InvalidArgumentException('Unknown source checkout');
}
$repeats = filter_var($options['repeats'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);
$warmup = filter_var($options['warmup'] ?? '3', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
if ($repeats === false || $warmup === false) {
	throw new InvalidArgumentException('Invalid repetition or warmup count');
}
$contextMode = $options['context'] ?? 'native';
if (!in_array($contextMode, ['native', 'native-schema'], true)) {
	throw new InvalidArgumentException('Unknown benchmark context');
}
require_once __DIR__ . '/frozenParentTrace.php';
require_once __DIR__ . '/frozenNumberTrace.php';
require_once __DIR__ . '/frozenSectionTrace.php';
require_once __DIR__ . '/frozenTitleTrace.php';
require $root . '/debatephp/tests/argument_context.php';
set_error_handler(static function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) {
		return false;
	}
	throw new ErrorException($message, 0, $severity, $file, $line);
});

trait NativeCorpusFixtures {
	public function __construct(private array $fixture) {
		parent::__construct($fixture);
	}

	protected static function nativeRows(array $rows): array {
		$out = [];
		foreach ($rows as $key => $item) {
			$out[is_int($key) ? $key + 1 : $key] = is_array($item) ? self::nativeRows($item) : $item;
		}
		return $out;
	}

	protected function fixtureRows(array $query): array {
		// Check the actual query before the historical syntax projection.
		if ($GLOBALS['root'] === realpath(dirname(__DIR__, 2)) &&
			preg_match('/(?:\[\[|\?)\s*(?:Argument page name|Nom de page d\'argument|Debate name|Nom de débat)\s*(?:::|=|\||$)/mu',
				implode("\n", $query))) {
			throw new LogicException('Renderer queries a retired semantic page title');
		}
		// Keep the independent frozen trace comparable across the syntax cleanup.
		$this->effects['ask'][] = frozenParentTrace($query);
		if ($this->fixture['ask_error'] ?? false) {
			throw new RuntimeException('fixture query failed');
		}
		$fields = implode("\n", $query);
		$key = match (true) {
			str_contains($fields, '=pro'), str_contains($fields, '=con') => 'debate_rows',
			str_contains($fields, '=justif'), str_contains($fields, '=obj') => 'argument_rows',
			str_contains($fields, '=pdeb') => 'inherited_rows',
			str_contains($fields, '=chain') => 'breadcrumb_rows',
			str_contains($fields, '=map') => 'dedicated_rows',
			in_array('limit=1', $query, true) => 'init_rows',
			default => ''
		};
		$rows = $this->fixture[$key] ?? [];
		if (!$rows) {
			foreach ($this->fixture['query_rules'] ?? [] as [$needle, $answer]) {
				if (str_contains($fields, $needle)) {
					$rows = $answer;
					break;
				}
			}
		}
		return $rows;
	}
}

class NativeCorpusContext extends ArgumentTestContext {
	use NativeCorpusFixtures;

	public function readSemantic(array $query, string $origin): SemanticReadResult {
		return new SemanticReadResult(self::nativeRows($this->fixtureRows($query)));
	}
}

class NativeCorpusSchemaContext extends NativeCorpusContext {
	public function jsonLdData(array $data): string {
		// Production schema filtering, without parser-specific revision or
		// description enrichment, FormatJson or script-strip insertion.
		return $this->jsonLd(json_encode(JsonData::schemaValue($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}
}

/** Comparison-only reconstruction of the removed form, never loaded in MediaWiki.
 * Every other byte and side effect must match the actual disabled renderer.
 */
class FrozenHistoricalAssessmentRenderer extends DebateRenderer {
	public static string $former = '';
	protected function renderAssessmentSection(array $args, array $pv, string $lang): string {
		self::$former = '';
		if ($this->isProgress($lang, $args['progress'] ?? null, 'draft')) { return ''; }
		$target = $this->L($lang, 'text', 'self_eval_ns_label') . ':' . $pv['rawTitle'] . ' (ID)';
		$ns = $this->L($lang, 'text', 'self_eval_ns_label');
		$field = $this->L($lang, 'text', 'self_eval_debate_field');
		$button = $this->formerButton($this->L($lang, 'forms', 'self_eval_home_title'), $target,
			$this->L($lang, 'text', 'self_eval_start_label'), $this->L($lang, 'text', 'self_eval_start_tt'),
			[$ns . '[' . $field . ']' => $pv['rawTitle']]);
		return self::$former = '<h2 class="navigation-not-searchable noprint wk-icon-before wk-icon-selfeval">' .
			$this->L($lang, 'text', 'self_eval_title') . '</h2>' .
			'<div class="boite-info navigation-not-searchable noprint">' .
			$this->L($lang, 'text', 'self_eval_blurb') . $button . '</div>';
	}
	protected function formerButton($formName = null, $pageTitle = null, $label = null, $tooltip = null, ?array $query = null) {
		$formName = NativeText::field($formName);
		$pageTitle = NativeText::field($pageTitle);
		$label = NativeText::field($label);
		$tooltip = NativeText::field($tooltip);
		if ((($formName === '') || ($pageTitle === ''))) {
			return '';
		}
		$title = $this->wkAddDataPath($formName, $pageTitle);
		$url = $this->context->fullUrl($title, $query ?? []) ?? 'nil';
		$linkInner = ('<span class="wk-btn__icon" aria-hidden="true">➜</span>' . '<span class="wk-btn__label">' . $label . '</span>');
		$link = ('[' . $url . ' ' . $linkInner . ']');
		return ('<div class="wk-btn wk-auto-id mw-ui-button navigation-not-searchable"' . ($tooltip !== '' ? ' title="' . $this->escapeAttr($tooltip) . '"' : '') . '>' . $link . '</div>');
	}
}

function nativeCorpus(): array {
	$arguments = json_decode(file_get_contents(__DIR__ . '/fixtures/argument-cases.json'), true, 512, JSON_THROW_ON_ERROR);
	foreach ($arguments as &$case) {
		$case['module'] = 'Argument';
		$case['publication_date'] = '2025-01-01T12:34:56Z';
	}
	unset($case);
	$cases = $arguments;
	foreach (['fr', 'en', 'de', 'es', 'it', 'pt'] as $lang) {
		foreach ([1, 4, 24] as $size) {
			$items = [];
			$references = [];
			$parents = [];
			for ($i = 1; $i <= $size; $i++) {
				$items[] = 'Page ' . $i . '⟬Titre ' . $i . '⟬';
				$references[] = 'Auteur ' . $i . '⟬Article⟬Livre⟬2⟬5⟬Section⟬12-15⟬Éditeur⟬Paris⟬2020⟬https://example.org/' . $i . '⟬';
				$parents[] = ['fulltext' => 'Parent ' . $i, 'pro' => 'Child', 'con' => 'Child'];
			}
			$raw = '⟭' . implode('⟭', $items);
			$biblio = '⟭' . implode('⟭', $references);
			$common = ['lang' => $lang, 'keywords' => '0,Énergie,Science', 'sections' => 'Science,Politique', 'bibliography' => $biblio];
			$cases[] = [
				'module' => 'Debate', 'name' => "debate-$lang-$size", 'title' => 'Question de démonstration ?', 'lang' => $lang,
				'args' => $common + ['topic' => 'Sujet', 'expanded-topic' => 'le sujet', 'introduction' => 'Introduction [[Lien|libellé]]',
					'pro-arguments' => $raw, 'con-arguments' => $raw, 'related-debates' => 'Autre débat'],
			];
			$cases[] = [
				'module' => 'Argument', 'name' => "argument-$lang-$size", 'title' => 'Child', 'lang' => $lang,
				'publication_date' => '2025-01-01T12:34:56Z',
				'args' => $common + ['summary' => 'Résumé [[Lien|libellé]]', 'justifications' => $raw, 'objections' => $raw],
				'debate_rows' => $parents,
			];
		}
		$cases[] = ['module' => 'Debate', 'name' => "debate-$lang-empty", 'title' => 'Question ?', 'lang' => $lang, 'args' => ['lang' => $lang]];
	}
	return $cases;
}

/** Test-only restoration of the single historical topic in known standalone fixtures. */
function frozenTopicEffects( array $effects, array $case, string $language, bool $allowFormer = false ): array {
	$retired = [ 'Sujet de débat' => true, 'Debate topic' => true ];
	foreach ( $effects['set'] as &$properties ) {
		$present = array_intersect_key( $properties, $retired );
		if ( $present !== [] ) {
			$former = $language === 'fr' ? 'Sujet de débat' : 'Debate topic';
			// Only the separate adjacent base may still contain this exact
			// historical annotation. Never accept it in the current renderer.
			if ( !$allowFormer || $case['module'] !== 'Debate' ||
				( $case['args']['topic'] ?? null ) !== 'Sujet' || $present !== [ $former => 'Sujet' ] ) {
				throw new LogicException( 'Renderer emits unexpected retired semantic topic' );
			}
			continue;
		}
		if ( $case['module'] !== 'Debate' || !isset( $case['args']['topic'] ) ) {
			continue;
		}
		// The frozen debate fixtures with a topic all contain this literal
		// and a keyword list. Restore its exact position in the old trace.
		if ( $case['args']['topic'] !== 'Sujet' ) {
			throw new LogicException( 'Unknown frozen topic fixture' );
		}
		$anchor = $language === 'fr' ? 'Mot-clé' : 'Keyword';
		$former = $language === 'fr' ? 'Sujet de débat' : 'Debate topic';
		if ( !array_key_exists( $anchor, $properties ) ) {
			throw new LogicException( 'Missing frozen topic anchor' );
		}
		$restored = [];
		foreach ( $properties as $key => $value ) {
			$restored[$key] = $value;
			if ( $key === $anchor ) {
				$restored[$former] = 'Sujet';
			}
		}
		$properties = $restored;
	}
	unset( $properties );
	foreach ( $effects['ask'] as $query ) {
		if ( preg_match( '/(?:\[\[|\?)\s*(?:Sujet de débat|Debate topic)\s*(?:::|=|\||$)/mu', implode( "\n", $query ) ) ) {
			throw new LogicException( 'Renderer queries retired semantic topic' );
		}
	}
	return $effects;
}

function nativeRender(array $case, string $class, string $contextMode = 'native', ?array &$lookups = null): array {
	$context = match ($contextMode) {
		'native' => new NativeCorpusContext($case),
		'native-schema' => new NativeCorpusSchemaContext($case),
	};
	try {
		$text = (new $class($context))->render();
		$result = ['text' => $text];
	} catch (RuntimeException $e) {
		// Do not silently bless unexpected renderer failures.
		if (!(($case['ask_error'] ?? false) && $e->getMessage() === 'fixture query failed')
			&& !(isset($case['preprocess_fail']) && $e->getMessage() === 'expansion failed')) {
			throw $e;
		}
		$result = ['exception' => get_class($e), 'message' => $e->getMessage()];
	}
	$lookups = $context->initializationLookups ?? null;
	return $result + $context->effects;
}

/** Reconstruct only the single removed query parameter for frozen comparison.
 * The actual candidate output and all timed renders remain unchanged.
 */
function historicalInitializationTitle(array $result, array $case): ?array {
	if ($case['module'] !== 'Argument') {
		return null;
	}
	$names = ['init-today', 'init-fr', 'init-en'];
	foreach (['fr', 'en'] as $lang) {
		foreach (['pro', 'con', 'justification', 'objection'] as $role) {
			$names[] = 'initialization-' . $lang . '-' . $role;
		}
	}
	if (!in_array($case['name'], $names, true)) {
		return null;
	}
	// The native corpus fixes publication_date to 2025, including init-today.
	$role = explode('@', $case['args']['initialization'], 2)[0];
	$label = ($case['args']['lang'] ?? 'fr') === 'fr' ? 'titre-affiché' : 'displayed-title';
	$prefix = $role . '[99]';
	$page = $prefix . '[page]=' . $case['title'];
	$current = '| query string = ' . $page . '| link text = ';
	$former = '| query string = ' . $page . '&' . $prefix . '[' . $label . ']=' . $case['title'] . '| link text = ';
	$result['text'] = str_replace($current, $former, $result['text'], $textCount);
	$preprocessCount = 0;
	foreach ($result['preprocess'] as &$text) {
		$text = str_replace($current, $former, $text, $count);
		$preprocessCount += $count;
	}
	unset($text);
	if ($textCount !== 1 || $preprocessCount !== 1) {
		throw new LogicException('Expected exactly one page-only initialization query: ' . $case['name']);
	}
	return $result;
}

function cpuMicroseconds(): int {
	$usage = getrusage();
	return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
		+ $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

function measureNativeRender(array $case, string $class, string $contextMode = 'native'): array {
	gc_collect_cycles();
	memory_reset_peak_usage();
	$memory = memory_get_usage();
	$cpu = cpuMicroseconds();
	$start = hrtime(true);
	$result = nativeRender($case, $class, $contextMode);
	$elapsed = hrtime(true) - $start;
	$cpu = cpuMicroseconds() - $cpu;
	$peak = max(0, memory_get_peak_usage() - $memory);
	return [
		'wall_ns' => $elapsed, 'cpu_us' => $cpu, 'peak_php_bytes_delta' => $peak,
		'preprocess_calls' => count($result['preprocess']), 'semantic_read_calls' => count($result['ask']),
		'semantic_write_calls' => count($result['set']),
	];
}

// Other isolated benchmarks reuse the exact same fixtures and timing driver.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
	return;
}

// The real renderer, not its historical comparison subclass, must still
// expose the private launch on enabled non-draft debates only.
if ($root === realpath(dirname(__DIR__, 2))) {
	foreach (['fr', 'en'] as $lang) {
		foreach ([true, false] as $enabled) {
			foreach ([true, false] as $draft) {
				$case = ['title' => 'Private assessment fixture', 'lang' => $lang,
					'args' => ['lang' => $lang]];
				$context = new class($case, $enabled) extends NativeCorpusContext implements DebateAssessmentContext {
					public function __construct(array $case, private bool $enabled) { parent::__construct($case); }
					public function usesPrivateAssessment(): bool { return $this->enabled; }
				};
				$args = $case['args'];
				if ($draft) { $args['progress'] = $context->message('Debate.progress', $lang, 'draft'); }
				$renderer = new class($context) extends DebateRenderer {
					public function assessment(array $args, string $lang): string {
						return $this->renderAssessmentSection($args, $this->context->pageVars(), $lang);
					}
				};
				$section = $renderer->assessment($args, $lang);
				if ($enabled && !$draft) {
					$tooltip = NativeText::attribute($context->message('Debate.text', $lang, 'self_eval_start_tt'));
					if (!str_contains($section, 'class="wk-assessment-start-placeholder" title="' . $tooltip . '"') ||
						str_contains($section, 'wk-auto-id') || str_contains($section, 'Special:AddData')) {
						throw new LogicException('Enabled debate must have only the native private launcher');
					}
				} elseif ($section !== '') {
					throw new LogicException('Disabled or draft debate must not advertise an assessment');
				}
			}
		}
	}
}

// Exercise the retired annotations independently of the frozen historical corpus.
if ($root === realpath(dirname(__DIR__, 2))) {
	foreach (['fr', 'en'] as $lang) {
		$case = ['title' => 'Author retirement test', 'lang' => $lang, 'args' => [
			'lang' => $lang,
			'pro-webliography' => 'Pro page⟬Site⟬https://example.test/pro⟬Pro Person, Other Pro⟬2026⟬⟭',
			'con-webliography' => 'Con page⟬Site⟬https://example.test/con⟬Con Person⟬2026⟬⟭',
			'webliography' => 'Neutral page⟬Site⟬https://example.test/neutral⟬Neutral Person, Other Neutral⟬2026⟬⟭'
		]];
		$result = nativeRender($case, DebateRenderer::class);
		$properties = $result['set'][0] ?? [];
		$retired = array_fill_keys(['Auteur pour', 'Auteur contre', 'Pro author', 'Con author'], true);
		if (array_intersect_key($properties, $retired) !== []
			|| ($properties[$lang === 'fr' ? 'Auteur' : 'Author'] ?? null) !== ['Neutral Person', 'Other Neutral']
			|| !str_contains($result['text'], 'Pro Person, Other Pro')
			|| !str_contains($result['text'], 'Con Person')
			|| !str_contains($result['text'], 'Neutral Person, Other Neutral')) {
			throw new LogicException('Side author retirement changed visible references or retained semantic data: ' . $lang);
		}
	}
}

$output = [];
$cases = nativeCorpus();
$retiredMapNames = array_fill_keys([
	'Carte des arguments', 'Liste des arguments pour', 'Liste des arguments contre',
	'Liste des justifications', 'Liste des objections', 'Argument map',
	'Pro list', 'Con list', 'Justification list', 'Objection list'
], true);
$retirementReference = isset($options['retirement-reference']);
$adjacentReference = isset($options['adjacent-reference']);
$assessmentRetirementReference = isset($options['assessment-retirement-reference']);
if ( $assessmentRetirementReference && !$adjacentReference ) {
	throw new InvalidArgumentException( 'Assessment retirement projection requires the adjacent reference' );
}
if ( $adjacentReference && !$retirementReference ) {
	throw new InvalidArgumentException( 'Adjacent reference requires a separate historical checkout' );
}
if ($retirementReference && $root === realpath(dirname(__DIR__, 2))) {
	throw new InvalidArgumentException('Retirement projection is only permitted for a separate historical checkout');
}
foreach ($cases as $case) {
	$classes = $case['module'] === 'Argument'
		? ['optimized' => ArgumentRenderer::class]
		: ['optimized' => DebateRenderer::class];
	$row = [];
	foreach ($classes as $mode => $class) {
		try {
			$result = nativeRender($case, $class, $contextMode, $lookups);
			if (($root === realpath(dirname(__DIR__, 2)) || $assessmentRetirementReference)
				&& $class === DebateRenderer::class && isset($result['text'])) {
				// Validate the real output first. Preserve the frozen pre-retirement
				// fingerprints through an exact, isolated inverse projection.
				if (str_contains($result['text'], 'wk-auto-id') ||
					str_contains($result['text'], 'wk-assessment-start-placeholder')) {
					throw new LogicException('Disabled assessment unexpectedly rendered a launcher');
				}
				$former = nativeRender($case, FrozenHistoricalAssessmentRenderer::class, $contextMode, $formerLookups);
				$section = FrozenHistoricalAssessmentRenderer::$former;
				$comparison = $former;
				if ($section !== '') {
					if (substr_count($comparison['text'], $section) !== 1) {
						throw new LogicException('Ambiguous historical assessment section');
					}
					$comparison['text'] = str_replace($section, '', $comparison['text']);
				}
				if ($comparison !== $result || $formerLookups !== $lookups) {
					throw new LogicException('Assessment retirement changed unrelated renderer output');
				}
				$result = $former;
			}
			foreach ($result['set'] as &$properties) {
				$retired = array_intersect_key($properties, $retiredMapNames);
				if ($retirementReference) {
					$properties = array_diff_key($properties, $retiredMapNames);
				} elseif ($retired !== []) {
					throw new LogicException('Native renderer still emits retired map properties');
				}
			}
			unset($properties);
			$actualAsk = $result['ask'];
			if ($lookups !== null) {
				$language = (new NativeCorpusContext($case))->language($case['args']);
				// Current main and the adjacent candidate have both retired
				// title properties. Restore the same frozen comparison trace
				// on both sides; keep the older historical oracle unchanged.
				if ($adjacentReference || $root === realpath(dirname(__DIR__, 2))) {
					$result = frozenTitleEffects($result, $case, $language, isset($result['text']));
				}
				if ( $adjacentReference || $root === realpath( dirname( __DIR__, 2 ) ) ) {
					// The adjacent base already retired sections, so compare
					// both sides using the same frozen comparison convention.
					$result = frozenSectionEffects( $result, $case, $language );
					$result = frozenTopicEffects( $result, $case, $language, $adjacentReference );
				}
				$result = frozenNumberEffects($result, $lookups, $language);
			}
			// The authorized French section rename is the only title delta.
			// Compare the exact historical heading bytes, not a global string
			// substitution. Timed runs and the actual renderer stay untouched.
			if (isset($result['text']) && $case['module'] === 'Debate') {
				$prefix = '<h2 class="navigation-not-searchable noprint wk-icon-before wk-icon-selfeval">';
				$oldHeading = $prefix . 'Testez-vous</h2>';
				$newHeading = $prefix . 'Situez-vous</h2>';
				if ($root === realpath(dirname(__DIR__, 2)) && str_contains($result['text'], $oldHeading)) {
					throw new RuntimeException('Obsolete French assessment heading');
				}
				$result['text'] = str_replace($newHeading, $oldHeading, $result['text']);
			}
			$hashes = [];
			foreach ($result as $key => $value) {
				$hashes[$key] = hash('sha256', serialize($value));
			}
			$row[$mode] = ['sha256' => $hashes, 'ask_queries' => $actualAsk, 'frozen_ask_queries' => $result['ask']];
			if (!$retirementReference) {
				$historical = historicalInitializationTitle($result, $case);
				if ($historical !== null) {
					$comparison = [];
					foreach ($historical as $key => $value) {
						$comparison[$key] = hash('sha256', serialize($value));
					}
					$row[$mode]['historical_title_sha256'] = $comparison;
				}
			}
			unset($result, $historical, $comparison);
			if ($repeats) {
				for ($i = 0; $i < $warmup; $i++) {
					nativeRender($case, $class, $contextMode);
				}
				$samples = [];
				for ($i = 0; $i < $repeats; $i++) {
					$samples[] = measureNativeRender($case, $class, $contextMode);
				}
				$row[$mode]['samples'] = $samples;
			}
		} catch (Throwable $e) {
			throw new RuntimeException($case['module'] . '/' . $case['name'] . '/' . $mode, 0, $e);
		}
	}
	$key = $case['module'] . '/' . $case['name'];
	if (isset($output[$key])) {
		throw new LogicException('Duplicate fixture: ' . $key);
	}
	$output[$key] = $row;
}
if ($repeats) {
	$output = [
		'environment' => ['php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'opcache_cli' => ini_get('opcache.enable_cli'),
			'opcache_status' => function_exists('opcache_get_status') && opcache_get_status(false) !== false,
			'cases' => count($cases), 'warmup' => $warmup, 'repeats' => $repeats, 'context' => $contextMode,
			'json_boundary' => 'native', 'semantic_boundary' => 'native'],
		'cases' => $output,
	];
}
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
