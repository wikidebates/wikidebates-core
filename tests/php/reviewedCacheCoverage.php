<?php

require_once __DIR__ . '/../../src/Reading/ReviewedCacheCoverage.php';
require_once __DIR__ . '/../../src/Reading/FileReplayPolicy.php';
require_once __DIR__ . '/../../src/Reading/InterlanguageReadingEnvelope.php';

use MediaWiki\Extension\Wikidebates\Reading\ReviewedCacheCoverage;

$all = ['vector' => 'admitted', 'minerva_android' => 'admitted',
	'minerva_iphone' => 'admitted', 'reading' => 'admitted'];
$cases = [
	[$all, true, 'all-admitted'],
	[array_replace($all, ['reading' => 'missing']), true, 'some-admitted'],
	[array_fill_keys(array_keys($all), 'invalid'), true, 'none-admitted'],
	[array_replace($all, ['minerva_iphone' => 'proof-refused']), true, 'some-admitted'],
	[array_replace($all, ['minerva_iphone' => 'busy']), true, 'uncertain'],
	[array_replace($all, ['reading' => 'unavailable']), true, 'uncertain'],
	[array_replace($all, ['reading' => 'unknown']), true, 'uncertain'],
	[array_diff_key($all, ['reading' => true]), true, 'uncertain'],
	[array_diff_key($all, ['reading' => true]), false, 'all-admitted'],
	[$all, false, 'uncertain'],
];
foreach ($cases as [$result, $argument, $expected]) {
	if (ReviewedCacheCoverage::jointState($result, $argument) !== $expected) {
		throw new RuntimeException('Unexpected paired coverage classification');
	}
}
$standard = ['vector' => 'admitted', 'minerva' => 'admitted', 'reading' => 'admitted'];
foreach ([
	[$standard, true, true, 'all-admitted'],
	[array_replace($standard, ['minerva' => 'missing']), true, true, 'some-admitted'],
	[array_diff_key($standard, ['reading' => true]), false, true, 'all-admitted'],
	[$standard, true, false, 'uncertain'],
	[$all, true, true, 'uncertain'],
] as [$result, $argument, $profile, $expected]) {
	if (ReviewedCacheCoverage::jointState($result, $argument, $profile) !== $expected) {
		throw new RuntimeException('Unexpected standard-profile paired coverage classification');
	}
}
echo "OK: " . count($cases) . " reviewed paired coverage classifications\n";

// A native admission alone is not proof of an independent file lifetime.
$entry = ['created' => 100, 'expires' => 1000];
$v3 = $entry + ['retention' => ['version' => 3]];
$separate = $v3 + ['publication_source_expires' => 200];
$retained = static function (int $created, int $source, int $file) use ($v3): array {
	return array_replace($v3, ['created' => $created, 'expires' => $file,
		'metadata' => ['_graph_html' => ['expires' => 1000, 'retained_html' =>
			['version' => 1, 'created' => 50, 'source_expires' => $source]]]]);
};
$pair = static function (int $created, int $source, int $file) use ($v3): array {
	return array_replace($v3, ['created' => $created, 'expires' => $file,
		'identity' => ['format' => \MediaWiki\Extension\Wikidebates\Reading\InterlanguageReadingEnvelope::FORMAT],
		'metadata' => ['_interlanguage_html' => ['version' => 1, 'created' => 50,
			'source_expires' => $source, 'file_expires' => 1000]]]);
};
$durabilityCases = [
	[$entry, true, 150, 'strict-only'],
	[$entry + ['retention' => ['version' => 1]], true, 150, 'legacy-seal'],
	[$entry + ['retention' => ['version' => 2]], true, 150, 'legacy-seal'],
	[$v3, true, 150, 'v3-no-separation'],
	[$separate, false, 150, 'unclassified'],
	[$separate, true, 150, 'independent-pending'],
	[$separate, true, 200, 'independent-elapsed'],
	[$separate, true, 1000, 'unclassified'],
	[$separate, true, 99, 'unclassified'],
	[array_replace($separate, ['publication_source_expires' => 100]), true, 150, 'unclassified'],
	[array_replace($separate, ['publication_source_expires' => 1000]), true, 150, 'unclassified'],
	[$retained(100, 200, 1000), true, 150, 'derived-pending'],
	[$retained(100, 200, 1000), true, 201, 'derived-elapsed'],
	[$retained(300, 200, 1000), true, 301, 'derived-after-source'],
	[$retained(100, 1000, 1000), true, 150, 'v3-no-separation'],
	[$retained(100, 200, 150), true, 120, 'v3-no-separation'],
	[$retained(100, 40, 1000), true, 150, 'unclassified'],
	[$retained(100, 200, 1000), false, 201, 'unclassified'],
	[$pair(100, 200, 1000), true, 150, 'derived-pending'],
	[$pair(100, 200, 1000), true, 201, 'derived-elapsed'],
	[$pair(300, 200, 1000), true, 301, 'derived-after-source'],
	[$pair(100, 1000, 1000), true, 150, 'v3-no-separation'],
	[$pair(100, 200, 150), true, 120, 'v3-no-separation'],
	[$pair(100, 200, 1100), true, 150, 'unclassified'],
	[$pair(100, 40, 1000), true, 150, 'unclassified'],
	[$pair(100, 200, 1000), false, 201, 'unclassified'],
	[$pair(100, 200, 1000) + ['publication_source_expires' => 200], true, 201, 'unclassified'],
	[array_replace($pair(100, 200, 1000), ['identity' => ['format' => 5]]), true, 201, 'unclassified'],
];
foreach ($durabilityCases as [$snapshot, $global, $now, $expected]) {
	if (ReviewedCacheCoverage::admittedDurability($snapshot, $global, $now) !== $expected) {
		throw new RuntimeException('Unexpected admitted durability classification: ' . $expected);
	}
}
$durable = array_fill_keys(array_keys($standard), 'independent-elapsed');
foreach ([
	[$standard, $durable, true, true],
	[$standard, array_replace($durable, ['reading' => 'derived-after-source']), true, true],
	[$standard, array_replace($durable, ['reading' => 'derived-pending']), true, false],
	[$standard, array_replace($durable, ['reading' => 'strict-only']), false, false],
	[array_replace($standard, ['reading' => 'proof-refused']), $durable, false, false],
	[$standard, array_diff_key($durable, ['reading' => true]), false, false],
] as [$states, $proofs, $allDurable, $allElapsed]) {
	if (ReviewedCacheCoverage::durableJoint($states, $proofs, true, true) !==
		['all-durable' => $allDurable, 'all-durable-source-elapsed' => $allElapsed]) {
		throw new RuntimeException('Joint durability must be derived from admitted paired variants');
	}
}
echo "OK: " . count($durabilityCases) . " admitted durability classifications and 6 joint cases\n";

// Simulate the precise two-snapshot interleaving without timing or sleeps:
// the initial read misses, a peer publishes before the locked reread.
(static function(): void {
	require_once __DIR__ . '/../../src/Reading/GraphHtmlCache.php';
	$decision = new ReflectionMethod(
		\MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::class, 'ordinaryCandidateOutcome');
	$entry = ['variant' => 'exact', 'retention' => ['version' => 3]];
	$trace = [];
	$admitted = true;
	$replay = static function(array $candidate) use (&$trace, &$admitted): bool {
		$trace[] = 'admit';
		return $admitted;
	};
	$preserve = static function(?array $candidate, string $lookup) use (&$trace): bool {
		$trace[] = 'preserve';
		return $candidate !== null && $candidate['variant'] === $lookup;
	};
	$expect = static function(?array $candidate, bool $isolation, string $outcome,
		array $expectedTrace) use ($decision, $replay, $preserve, &$trace): void {
		$trace = [];
		if ($decision->invoke(null, $candidate, 'exact', $isolation, $replay, $preserve) !== $outcome ||
			$trace !== $expectedTrace) {
			throw new RuntimeException('Unexpected HTML candidate admission/retention ordering');
		}
	};
	$expect(null, false, 'miss', ['preserve']);
	$expect($entry, false, 'hit', ['admit']);
	$expect($entry, true, 'hit', ['admit']);
	$admitted = false;
	$expect($entry, false, 'retained', ['admit', 'preserve']);
	$expect($entry, true, 'retained', ['admit', 'preserve']);
	$expect(array_replace($entry, ['variant' => 'other']), false, 'miss', ['preserve']);
	$expect(['variant' => 'exact'], true, 'miss', []);
	echo "OK: deterministic HTML snapshot admission before original retention\n";

	// The profile predecessor and current canonical variant are different
	// physical keys. A refused predecessor cannot block a fresh canonical
	// fill, nor authorize a second slot without a canonical original.
	$after = new ReflectionMethod(
		\MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::class, 'afterReplacementLookup');
	foreach ([
		['retained', false, 'miss', null, 'miss'],
		['retained', true, 'miss', null, 'replacement'],
		['retained', false, 'hit', $entry, 'hit'],
		['retained', true, 'hit', $entry, 'hit'],
		['retained', false, 'retained', $entry, 'retained'],
		['retained', true, 'retained', $entry, 'retained'],
		['retained', false, 'miss', $entry, 'retained'],
		['retained', true, 'miss', $entry, 'retained'],
		['miss', true, 'miss', null, 'miss'],
	] as [$primary, $canonical, $second, $candidate, $expected]) {
		if ($after->invoke(null, $primary, $canonical, $second, $candidate) !== $expected) {
			throw new RuntimeException('Unexpected canonical/replacement slot decision');
		}
	}
	echo "WD_REFUSED_PROFILE_CANONICAL_FILL=PASS\n";
})();

// The production guard must remain explicit and fail closed. Detect an
// overlooked pin before the coordinated Farm integration starts. Never
// generate or approve new hashes automatically.
(static function(): void {
	$pins = (new ReflectionClass(ReviewedCacheCoverage::class))->getConstant('REVIEWED_BLOBS');
	if (!is_array($pins) || $pins === []) {
		throw new RuntimeException('Missing reviewed coverage validator manifest');
	}
	$prefix = 'MediaWiki\\Extension\\Wikidebates\\';
	$root = dirname(__DIR__, 2);
	$external = array_fill_keys([
		'MediaWiki\\Extension\\MinervaFileCache\\Store',
		'MediaWiki\\Extension\\MinervaFileCache\\Hooks',
		'MediaWiki\\Extension\\MinervaFileCache\\Prewarm',
	], true);
	$coreCount = 0;
	foreach ($pins as $class => $approved) {
		if (isset($external[$class])) {
			unset($external[$class]);
			continue; // Exact Farm file and pair checks remain in verifyRelease().
		}
		if (!is_string($class) || !str_starts_with($class, $prefix)) {
			throw new RuntimeException('Unreviewed coverage validator namespace');
		}
		$relative = str_replace('\\', '/', substr($class, strlen($prefix)));
		if (!preg_match('/\\A[A-Za-z_][A-Za-z0-9_]*(?:\\/[A-Za-z_][A-Za-z0-9_]*)*\\z/D', $relative)) {
			throw new RuntimeException('Invalid reviewed coverage validator path');
		}
		$path = $root . '/src/' . $relative . '.php';
		$bytes = is_file($path) ? file_get_contents($path) : false;
		$actual = is_string($bytes) ? sha1('blob ' . strlen($bytes) . "\0" . $bytes) : null;
		$hashes = (array)$approved;
		if ($hashes === [] || array_filter($hashes, static fn($hash) =>
			!is_string($hash) || !preg_match('/\\A[a-f0-9]{40}\\z/D', $hash)) ||
			$actual === null || !in_array($actual, $hashes, true)) {
			throw new RuntimeException('Coverage validator pin needs explicit review: ' . $class);
		}
		$coreCount++;
	}
	if ($coreCount === 0 || $external !== []) {
		throw new RuntimeException('Incomplete coverage validator manifest');
	}
	echo "OK: $coreCount Core coverage validator pins\n";
})();
