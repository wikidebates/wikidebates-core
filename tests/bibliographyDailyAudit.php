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
	$bad = $first;
	$bad['current_hashes'][] = $bad['current_hashes'][0];
	rejects( static fn () => DailyAudit::report( $records, 'fr-test', 'fr', $bad ),
		'Invalid baseline inventory rejected' );
	echo "OK: daily bibliography audit categories, baseline delta and reappearance\n";
})();
