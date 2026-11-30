<?php
/** Test-only ablation of one pure renderer cache at a time. Never load MediaWiki. */
require __DIR__ . '/nativeCorpus.php';

use MediaWiki\Extension\DebatePHP\{ArgumentRenderer, DebateRenderer, DecodedReferences, SerializedData};

trait DirectCsvAudit {
	protected function csvValues(?string $text, ?string $separator = null): array {
		return SerializedData::csvValues($text, $separator);
	}
}

trait FreshReferencesAudit {
	protected function nativeReferenceValues(string $format, ?string $raw): array {
		// Still share repeated blocks within this list; not between consumers.
		return (new DecodedReferences)->values($format, $raw);
	}
}

class DirectCsvArgumentAudit extends ArgumentRenderer { use DirectCsvAudit; }
class DirectCsvDebateAudit extends DebateRenderer { use DirectCsvAudit; }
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

function cacheAuditMedian(array $values): float {
	sort($values, SORT_NUMERIC);
	$n = count($values);
	return ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
}

$classes = [
	'Argument' => ['current' => ArgumentRenderer::class, 'csv-direct' => DirectCsvArgumentAudit::class,
		'references-fresh' => FreshReferencesArgumentAudit::class, 'cards-direct' => DirectCardsAudit::class,
		'titles-bypass' => BypassTitlesAudit::class],
	'Debate' => ['current' => DebateRenderer::class, 'csv-direct' => DirectCsvDebateAudit::class,
		'references-fresh' => FreshReferencesDebateAudit::class]
];
$repeats = $repeats ?: 21;
$contextMode = 'native-schema';
$cases = [...nativeCorpus(), ...cacheAuditStress()];
$report = ['php' => PHP_VERSION, 'opcache_cli' => ini_get('opcache.enable_cli'), 'repeats' => $repeats,
	'warmup' => $warmup, 'context' => $contextMode, 'cases' => []];
$groups = [];
foreach ($cases as $case) {
	$module = $case['module'];
	$key = $module . '/' . $case['name'];
	$variants = $classes[$module];
	$expected = nativeRender($case, $variants['current'], $contextMode);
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
	$group = $module . '/' . (str_starts_with($case['name'], 'audit-') ? 'stress' : 'corpus');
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
