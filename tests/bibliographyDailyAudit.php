<?php

use MediaWiki\Extension\Wikidebates\Bibliography\DailyAudit;

(static function (): void {
	$ref = static function ( array $fields, int $count = 1 ): array {
		return [
			'hash' => hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ),
			'fields' => $fields, 'page_count' => $count,
		];
	};
	$base = [ 'authors' => 'Simon Verdiere', 'article' => 'Article test',
		'work' => 'Publication', 'date' => '04 mar 2022', 'link' => 'https://example.test/a' ];
	$a = $ref( $base );
	$b = $ref( array_replace( $base, [ 'authors' => 'Simon Verdière' ] ) );
	$c = $ref( array_replace( $base, [ 'date' => '4 mars 2022' ] ) );
	$d = $ref( array_replace( $base, [ 'link' => 'https://example.test/b' ] ) );
	$e = $ref( array_diff_key( $base, [ 'work' => true ] ) );
	$other = $ref( array_replace( $base, [ 'date' => '5 mars 2022' ] ) );
	$single = $ref( [ 'work' => 'A unique title', 'date' => '2000' ] );

	$records = [ $a, $b, $c, $d, $e, $other, $single ];
	$first = DailyAudit::report( $records, 'fr-test', 'fr' );
	same( 7, $first['statistics']['new_references'], 'Initial run inventories every identity' );
	foreach ( [ 'typography_or_accents', 'equivalent_date', 'link_only', 'same_article_source' ] as $kind ) {
		check( ( $first['statistics']['by_kind'][$kind]['current'] ?? 0 ) > 0, 'Reports observed category ' . $kind );
	}
	foreach ( $first['new_or_changed_findings'] as $finding ) {
		if ( $finding['kind'] === 'equivalent_date' ) {
			check( !in_array( $other['hash'], $finding['hashes'], true ), 'Different date never reported as equivalent' );
		}
	}
	$same = DailyAudit::report( array_reverse( $records ), 'fr-test', 'fr', $first );
	same( 0, $same['statistics']['new_references'], 'Unchanged set has no new reference' );
	same( 0, $same['statistics']['new_or_changed_findings'], 'Unchanged findings not repeated' );
	same( [], $same['references'], 'No metadata repeated on unchanged day' );
	$counts = $records;
	$counts[0]['page_count']++;
	same( [], DailyAudit::report( $counts, 'fr-test', 'fr', $first )['references'],
		'Frequency alone does not reopen a finding' );

	$removed = DailyAudit::report( [ $a, $c, $d, $e, $other, $single ], 'fr-test', 'fr', $first );
	same( 1, $removed['statistics']['removed_references'], 'Removed identity tracked' );
	check( !str_contains( json_encode( $removed, JSON_UNESCAPED_UNICODE ), 'Simon Verdière' ),
		'Old metadata is not copied into a later report' );
	$reappeared = DailyAudit::report( $records, 'fr-test', 'fr', $removed );
	same( 1, $reappeared['statistics']['new_references'], 'Reintroduced variant is new again' );
	check( $reappeared['statistics']['new_or_changed_findings'] > 0, 'Reintroduced findings reported again' );
	rejects( static fn () => DailyAudit::report( $records, 'en-test', 'en', $first ),
		'Baseline cannot cross wiki boundary' );
	$partial = $ref( [ 'article' => 'Article complet', 'work' => 'Journal', 'date' => '2023-08-10',
		'link' => 'https://example.test/article' ] );
	$complete = $ref( $partial['fields'] + [ 'authors' => 'Ada Test' ] );
	$next = DailyAudit::report( array_merge( $records, [ $partial, $complete ] ), 'fr-test', 'fr', $first );
	same( 1, $next['statistics']['by_kind']['complementary_strong_unique']['new_or_changed'] ?? 0,
		'New incomplete reference with strong document evidence is tracked daily' );
	same( 0, DailyAudit::report( array_merge( $records, [ $partial, $complete ] ), 'fr-test', 'fr', $next )
		['statistics']['new_or_changed_findings'], 'Complementary alerts follow existing daily delta semantics' );
	// Single-identity alerts use the same delta semantics as groups.
	$separators = [
		'Daniel Howard-Snyder et Paul K. Moser',
		'Rachel Niland and Finiki Nearchou',
		'Le Figaro avec AFP',
		'Ada Test with Ben Test',
		'Ada Test & Ben Test',
		'Ada Test; Ben Test',
		'Organisation de coopération et de développement économiques',
	];
	$canonical = [ 'Daniel Howard-Snyder, Paul K. Moser', 'R&D Institute', 'Jan van der Meer' ];
	$fixtures = [];
	foreach ( array_merge( $separators, $canonical ) as $i => $authors ) {
		$fixtures[] = $ref( [ 'authors' => $authors, 'work' => 'Fixture ' . $i ] );
	}
	$expected = array_column( array_slice( $fixtures, 0, count( $separators ) ), 'hash' );
	sort( $expected, SORT_STRING );
	foreach ( [ 'fr', 'en' ] as $language ) {
		$report = DailyAudit::report( $fixtures, $language . '-separator-test', $language );
		$actual = [];
		$details = array_column( $report['references'], null, 'hash' );
		foreach ( $report['new_or_changed_findings'] as $finding ) {
			if ( $finding['kind'] !== 'possible_author_separator' ) {
				continue;
			}
			same( 1, count( $finding['hashes'] ), 'Separator finding has exactly one identity' );
			$actual[] = $finding['hashes'][0];
		}
		sort( $actual, SORT_STRING );
		same( $expected, $actual, 'Both languages report only possible separator candidates' );
		foreach ( $fixtures as $fixture ) {
			same( $fixture['fields'], $details[$fixture['hash']]['fields'], 'Review signals never rewrite author names' );
		}
		same( count( $expected ), $report['statistics']['by_kind']['possible_author_separator']['current'],
			'Count individual separator findings' );
		$delta = DailyAudit::report( array_reverse( $fixtures ), $language . '-separator-test', $language, $report );
		same( 0, $delta['statistics']['by_kind']['possible_author_separator']['new_or_changed'],
			'Unchanged separator findings are not reported again' );
		$without = array_slice( $fixtures, 1 );
		$removed = DailyAudit::report( $without, $language . '-separator-test', $language, $report );
		$returned = DailyAudit::report( $fixtures, $language . '-separator-test', $language, $removed );
		same( 1, $returned['statistics']['by_kind']['possible_author_separator']['new_or_changed'],
			'Reintroduced separator finding is reported again' );
		$legacy = $report;
		$legacy['current_finding_ids'] = array_values( array_diff(
			$legacy['current_finding_ids'],
			array_map( static fn ( string $hash ): string => hash( 'sha256', 'possible_author_separator:' . $hash ), $expected )
		) );
		$upgraded = DailyAudit::report( $fixtures, $language . '-separator-test', $language, $legacy );
		same( count( $expected ), $upgraded['statistics']['by_kind']['possible_author_separator']['new_or_changed'],
			'New category reports existing candidates when using a legacy baseline' );
	}
	$bad = $first;
	$bad['current_hashes'][] = $bad['current_hashes'][0];
	rejects( static fn () => DailyAudit::report( $records, 'fr-test', 'fr', $bad ),
		'Invalid baseline inventory rejected' );
	echo "OK: daily bibliography audit categories, baseline delta and reappearance\n";
})();
