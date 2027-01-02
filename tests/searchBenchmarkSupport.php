<?php

require __DIR__ . "/bootstrap.php";
require_once __DIR__ . '/../maintenance/SearchBenchmarkSupport.php';

class SearchBenchmarkSupportFixture {
	use SearchBenchmarkSupport;

	public static function cases(string $lang, array $fixtures, bool $annotate): array {
		return self::frozenCases($lang, $fixtures, $annotate);
	}

	public static function summary(array $values): array {
		return self::distribution($values);
	}
}

foreach (['fr', 'en'] as $lang) {
	$names = ['native-search-holdout-v1', 'native-debate-validation-v1'];
	$expected = [];
	foreach ($names as $name) {
		$data = json_decode(file_get_contents(__DIR__ . '/fixtures/' . $name . '.json'), true, 32, JSON_THROW_ON_ERROR);
		foreach ($data['wikis'][$lang] as $case) {
			$expected[] = $case + ['fixture' => $name];
		}
	}
	same($expected, SearchBenchmarkSupportFixture::cases($lang, $names, true), 'Combined fixture order and metadata');
	same($data['wikis'][$lang], SearchBenchmarkSupportFixture::cases($lang, [$names[1]], false), 'Single fixture unchanged');
	rejects(static fn() => SearchBenchmarkSupportFixture::cases($lang, [$names[0], $names[0]], true), 'Duplicate IDs rejected');
}
same([], SearchBenchmarkSupportFixture::summary([]), 'No observations');
same(['n' => 4, 'mean_ms' => 2.5, 'median_ms' => 2, 'p95_ms' => 4, 'max_ms' => 4],
	SearchBenchmarkSupportFixture::summary([3, 1, 4, 2]), 'Original nearest-rank statistics');
