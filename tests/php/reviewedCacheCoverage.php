<?php

require_once __DIR__ . '/../../src/Reading/ReviewedCacheCoverage.php';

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
