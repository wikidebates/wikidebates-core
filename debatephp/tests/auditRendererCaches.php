<?php
/** Test-only ablation of one pure renderer cache at a time. Never load MediaWiki. */
require __DIR__ . '/nativeCorpus.php';

use MediaWiki\Extension\DebatePHP\{ArgumentRenderer, DebateRenderer, DecodedReferences, NativeText};

trait FreshReferencesAudit {
	protected function nativeReferenceValues(string $format, ?string $raw): array {
		// Still share repeated blocks within this list; not between consumers.
		return (new DecodedReferences)->values($format, $raw);
	}
}

class FreshReferencesArgumentAudit extends ArgumentRenderer { use FreshReferencesAudit; }
class FreshReferencesDebateAudit extends DebateRenderer { use FreshReferencesAudit; }

class DirectCardsAudit extends ArgumentRenderer {
	protected function cardRendered($kind = null, $targetTitle = null, $currentArgTitle = null, $typeValue = null) {
		return $this->renderHoverCard($targetTitle, $currentArgTitle, $typeValue);
	}
}

class BypassTitlesAudit extends ArgumentRenderer {
	protected function cacheGet($C = null, $k = null) {
		return $C === $this->SMW_TITLES_CACHE ? null : parent::cacheGet($C, $k);
	}

	protected function cachePut($C = null, $k = null, $v = null) {
		if ($C !== $this->SMW_TITLES_CACHE) { parent::cachePut($C, $k, $v); }
	}
}

/** Exact current normalization without its FIFO. This is a test-only ablation. */
class DirectTitleNormalizationAudit extends ArgumentRenderer {
	protected function normalizeTitleForCard($s = null) {
		$s = trim(NativeText::field($s), NativeText::ASCII_WHITESPACE);
		if ($s === '' || ($s[0] !== ':' && strpbrk($s, '[<&') === false)) { return $s; }
		$s = preg_replace('/^:[\x09-\x0d ]*/', '', $s);
		if (preg_match('/^\[\[([^\]|]+)\|[^\n]*?\]\]$/D', $s, $match)
			|| preg_match('/^\[\[([^\]]+)\]\]$/D', $s, $match)) { $s = $match[1]; }
		$s = preg_replace('/^:[\x09-\x0d ]*/', '', trim($s, " \t\r\n\v\f"));
		// str_replace applies pairs sequentially, preserving nested entity behavior.
		if (str_contains($s, '&')) {
			$s = str_replace(['&nbsp;', '&#160;', '&amp;', '&quot;', '&#39;', '&lt;', '&gt;'], [' ', ' ', '&', '"', "'", '<', '>'], $s);
		}
		$s = trim($s, " \t\r\n\v\f");
		return $s;
	}
}

/** Stress fixtures supplement the unchanged frozen corpus; they are not production samples. */
function cacheAuditStress(): array {
	$title = "L'encadrement des loyers : efficacité & limites ?";
	$keywords = [];
	$parents = [];
	$items = [];
	$refs = [];
	$otherRefs = [];
	for ($i = 1; $i <= 200; $i++) {
		$keywords[] = 'Mot-clé ' . $i;
		$parents[] = ['fulltext' => 'Débat parent ' . $i, 'pro' => [$title], 'con' => [$title]];
		$items[] = 'Argument ' . $i . '⟬Titre ' . $i . '⟬displayed_title_unclear';
		$refs[] = 'Auteur ' . $i . '⟬Article⟬Livre⟬2⟬5⟬Section⟬12-15⟬Éditeur⟬Paris⟬2020⟬https://example.org/' . $i . '⟬';
		$otherRefs[] = 'Autre auteur ' . $i . '⟬Article⟬Livre⟬2⟬5⟬Section⟬12-15⟬Éditeur⟬Paris⟬2020⟬https://example.net/' . $i . '⟬';
	}
	$args = ['lang' => 'fr', 'keywords' => implode(',', $keywords), 'sections' => 'Science,Politique',
		'bibliography' => '⟭' . implode('⟭', $refs)];
	$raw = '⟭' . implode('⟭', $items);
	return [
		['module' => 'Argument', 'name' => 'audit-parents-200', 'title' => $title,
			'publication_date' => '2025-01-01T12:34:56Z',
			'args' => $args + ['summary' => 'Résumé', 'justifications' => $raw, 'objections' => $raw],
			'debate_rows' => $parents],
		['module' => 'Debate', 'name' => 'audit-repeated-references-200', 'title' => 'Question ?',
			'args' => $args + ['topic' => 'Sujet', 'expanded-topic' => 'le sujet', 'pro-arguments' => $raw,
				'con-arguments' => $raw, 'pro-bibliography' => $args['bibliography'], 'con-bibliography' => $args['bibliography']]],
		['module' => 'Debate', 'name' => 'audit-distinct-references-200', 'title' => 'Question ?',
			'args' => $args + ['topic' => 'Sujet', 'expanded-topic' => 'le sujet', 'pro-arguments' => $raw,
				'con-arguments' => $raw, 'pro-bibliography' => '⟭' . implode('⟭', $otherRefs)]]
	];
}

/** Encoded titles exercise the complex path, not just its plain-title fast path. */
function cacheAuditEncodedTitles(): array {
	$cases = [];
	$title = "L'énergie & le climat";
	foreach ([24, 200] as $count) {
		$parents = [];
		$breadcrumbs = [];
		for ($i = 1; $i <= $count; $i++) {
			$parent = 'Débat ' . $i . ' &amp; énergie';
			$parents[] = ['fulltext' => ': [[' . $parent . '|libellé]]', 'pro' => $title, 'con' => $title];
			$breadcrumbs[] = ['chain' => $parent . '⟭Argument intermédiaire'];
		}
		$cases[] = ['module' => 'Argument', 'name' => 'audit-title-encoded-' . $count, 'title' => $title,
			'publication_date' => '2025-01-01T12:34:56Z',
			'args' => ['lang' => 'fr', 'summary' => 'Résumé'],
			'debate_rows' => $parents, 'breadcrumb_rows' => $breadcrumbs];
	}
	return $cases;
}

function cacheAuditMedian(array $values): float {
	sort($values, SORT_NUMERIC);
	$n = count($values);
	return ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
}

$classes = [
	'Argument' => ['current' => ArgumentRenderer::class,
		'references-fresh' => FreshReferencesArgumentAudit::class, 'cards-direct' => DirectCardsAudit::class,
		'titles-bypass' => BypassTitlesAudit::class, 'title-normalization-direct' => DirectTitleNormalizationAudit::class],
	'Debate' => ['current' => DebateRenderer::class,
		'references-fresh' => FreshReferencesDebateAudit::class]
];
$repeats = $repeats ?: 21;
$contextMode = 'native-schema';
$cases = [...nativeCorpus(), ...cacheAuditStress(), ...cacheAuditEncodedTitles()];
$report = ['php' => PHP_VERSION, 'opcache_cli' => ini_get('opcache.enable_cli'), 'repeats' => $repeats,
	'warmup' => $warmup, 'context' => $contextMode, 'cases' => []];
$groups = [];
foreach ($cases as $case) {
	$module = $case['module'];
	$key = $module . '/' . $case['name'];
	$variants = $classes[$module];
	$expected = nativeRender($case, $variants['current'], $contextMode);
	if (str_starts_with($case['name'], 'audit-title-encoded-') &&
		!str_contains($expected['text'] ?? '', '[[Débat 1 & énergie]]')) {
		throw new RuntimeException('Encoded-title stress case did not render its parent card');
	}
	foreach ($variants as $policy => $class) {
		if (nativeRender($case, $class, $contextMode) !== $expected) {
			throw new RuntimeException($key . '/' . $policy . ': output or ordered effects changed');
		}
		for ($i = 0; $i < $warmup; $i++) {
			nativeRender($case, $class, $contextMode);
		}
	}
	unset($expected);
	$samples = [];
	// Rotate policy order for every repetition instead of timing whole policies in separate blocks.
	$order = array_keys($variants);
	for ($i = 0; $i < $repeats; $i++) {
		foreach ($order as $policy) {
			$samples[$policy][] = measureNativeRender($case, $variants[$policy], $contextMode);
		}
		$order[] = array_shift($order);
	}
	$report['cases'][$key] = $samples;
	$group = $module . '/' . (str_starts_with($case['name'], 'audit-title-encoded-') ? $case['name']
		: (str_starts_with($case['name'], 'audit-') ? 'stress' : 'corpus'));
	foreach ($samples as $policy => $measurements) {
		foreach (['wall_ns', 'cpu_us', 'peak_php_bytes_delta'] as $metric) {
			$median = cacheAuditMedian(array_column($measurements, $metric));
			$groups[$group][$policy][$metric] = ($groups[$group][$policy][$metric] ?? 0) + $median;
		}
	}
}
$report['sums_of_medians'] = $groups;
fwrite(STDERR, 'PHP ' . PHP_VERSION . '; OPcache=' . ini_get('opcache.enable_cli') . '; ' . count($cases) .
	' cases; ' . $repeats . " paired rotating samples per policy; exact output and ordered effects.\n");
foreach ($groups as $group => $policies) {
	foreach ($policies as $policy => $metrics) {
		$base = $policies['current'];
		fprintf(STDERR, "%s %s: wall %.3f ms (%+.2f%%), CPU %.3f ms (%+.2f%%), peak sum %.3f KiB (%+.2f%%)\n",
			$group, $policy, $metrics['wall_ns'] / 1e6, ($metrics['wall_ns'] / max(1, $base['wall_ns']) - 1) * 100,
			$metrics['cpu_us'] / 1e3, ($metrics['cpu_us'] / max(1, $base['cpu_us']) - 1) * 100,
			$metrics['peak_php_bytes_delta'] / 1024, ($metrics['peak_php_bytes_delta'] / max(1, $base['peak_php_bytes_delta']) - 1) * 100);
	}
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
