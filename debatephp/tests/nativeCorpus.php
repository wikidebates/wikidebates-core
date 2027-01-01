<?php
/**
 * Native PHP behaviour contract and isolated renderer benchmark.
 * The same driver can load a second native source checkout for paired timings.
 * No MediaWiki installation, network or live semantic database is used.
 */
use MediaWiki\Extension\DebatePHP\{ArgumentRenderer, DebateAssessmentContext, DebateRenderer, JsonData, NativeText};

$options = getopt('', ['root:', 'repeats:', 'warmup:', 'context:']);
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
require $root . '/debatephp/tests/argument_context.php';
set_error_handler(static function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) {
		return false;
	}
	throw new ErrorException($message, 0, $severity, $file, $line);
});

class NativeCorpusContext extends ArgumentTestContext {
	// Compare the pre-retirement native renderer with SMW disabled.
	public function smwAvailable(): bool { return false; }
}

class NativeCorpusSchemaContext extends NativeCorpusContext {
	public function jsonLdData(array $data): string {
		// Production schema filtering, without parser-specific revision or
		// description enrichment, FormatJson or script-strip insertion.
		return $this->jsonLd(json_encode(JsonData::schemaValue($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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

function nativeRender(array $case, string $class, string $contextMode = 'native', ?array &$lookups = null, bool $normalize = true): array {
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
	if ($context->effects['ask'] !== [] || $context->effects['set'] !== []) {
		throw new LogicException('Unexpected semantic reads or writes');
	}
	if (!$normalize) { return $result + $context->effects; }
	// The separate pre-retirement base still writes the ten obsolete quotation variables.
	if ($GLOBALS['root'] !== realpath(dirname(__DIR__, 2))) {
		foreach (array_keys($context->effects['variables']) as $name) {
			if (!preg_match('/^WD_QUOTE(?:S_(?:MAX|AUTHORS|ARTICLES|WORKS|PUBLISHERS|PLACES)|_[1-4])$/D', $name)) {
				throw new LogicException('Unexpected legacy variable: ' . $name);
			}
		}
		$context->effects['variables'] = [];
	}
	if ($context->effects['variables'] !== []) {
		throw new LogicException('Unexpected variable writes');
	}
	return $result + $context->effects;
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
	$result = nativeRender($case, $class, $contextMode, normalize: false);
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
		if ($result['set'] !== []
			|| !str_contains($result['text'], 'Pro Person, Other Pro')
			|| !str_contains($result['text'], 'Con Person')
			|| !str_contains($result['text'], 'Neutral Person, Other Neutral')) {
			throw new LogicException('Side author retirement changed visible references or retained semantic data: ' . $lang);
		}
	}
}

$output = [];
$cases = nativeCorpus();
foreach ($cases as $case) {
	$classes = $case['module'] === 'Argument'
		? ['optimized' => ArgumentRenderer::class]
		: ['optimized' => DebateRenderer::class];
	$row = [];
	foreach ($classes as $mode => $class) {
		try {
			$result = nativeRender($case, $class, $contextMode, $lookups);
			$hashes = [];
			foreach ($result as $key => $value) {
				$hashes[$key] = hash('sha256', serialize($value));
			}
			$row[$mode] = ['sha256' => $hashes, 'ask_queries' => $result['ask']];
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
