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
