<?php

use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;

/** Shared offline fixture loading and report statistics, never a search policy. */
trait SearchBenchmarkSupport {
	private static function loadFixture( string $name ): array {
		return json_decode( file_get_contents( dirname( __DIR__ ) .
			'/tests/fixtures/' . $name . '.json' ), true, 32, JSON_THROW_ON_ERROR );
	}

	private static function frozenCases( string $lang, array $fixtures, bool $annotate ): array {
		$cases = $seen = [];
		foreach ( $fixtures as $name ) {
			$data = self::loadFixture( $name );
			if ( $data['version'] !== 1 || count( $data['wikis'][$lang] ?? [] ) !== 40 ) {
				throw new RuntimeException( 'Unexpected frozen fixture.' );
			}
			foreach ( $data['wikis'][$lang] as $case ) {
				if ( !is_string( $case['id'] ?? null ) || isset( $seen[$case['id']] ) ||
					!is_string( $case['query'] ?? null ) || !NativeSearchRanking::supports( $case['query'] ) ||
					( !$annotate && !is_string( $case['kind'] ?? null ) ) ) {
					throw new RuntimeException( 'Invalid frozen case.' );
				}
				$seen[$case['id']] = true;
				$cases[] = $annotate ? $case + [ 'fixture' => $name ] : $case;
			}
		}
		return $cases;
	}

	private static function distribution( array $values ): array {
		if ( !$values ) {
			return [];
		}
		sort( $values, SORT_NUMERIC );
		$n = count( $values );
		return [
			'n' => $n, 'mean_ms' => array_sum( $values ) / $n,
			'median_ms' => $values[(int)ceil( .5 * $n ) - 1],
			'p95_ms' => $values[(int)ceil( .95 * $n ) - 1],
			'max_ms' => $values[$n - 1],
		];
	}
}
