<?php

use MediaWiki\Extension\Wikidebates\Bibliography\DailyAudit;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceCompatibility;

(static function (): void {
	$ref = static function ( array $fields, int $count = 1 ): array {
		return [
			'hash' => hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ),
			'fields' => $fields, 'page_count' => $count,
		];
	};
	$base = static fn ( string $work ): array => [
		'authors' => 'Ada Test', 'work' => $work, 'publisher' => 'Press', 'date' => '2000',
	];
	$strong = $ref( $base( 'Strong book' ) );
	$strongTarget = $ref( $base( 'Strong book' ) + [ 'place' => 'Paris' ] );
	$strongURL = $ref( $strongTarget['fields'] + [ 'link' => 'https://example.test/strong' ], 7 );
	$weak = $ref( [ 'work' => 'Weak book', 'authors' => 'Ada Test' ] );
	$weakTarget = $ref( $weak['fields'] + [ 'publisher' => 'Press', 'date' => '2000' ] );
	$bridge = $ref( [ 'work' => 'Bridge book', 'authors' => 'Ada Test', 'publisher' => 'Press' ] );
	$edition1 = $ref( $bridge['fields'] + [ 'date' => '2000' ] );
	$edition2 = $ref( $bridge['fields'] + [ 'date' => '2005' ] );
	$partial = $ref( $base( 'Competing book' ) );
	$partialTarget = $ref( $partial['fields'] + [ 'place' => 'Paris' ] );
	$otherPartial = $ref( array_diff_key( $partial['fields'], [ 'publisher' => true ] ) + [ 'place' => 'Rome' ] );
	$incomparable = $ref( $base( 'Complementary book' ) );
	$one = $ref( $incomparable['fields'] + [ 'place' => 'Paris' ] );
	$two = $ref( $incomparable['fields'] + [ 'volume' => '2' ] );
	$dated = $ref( array_replace( $base( 'Dated book' ), [ 'date' => '4 mars 2000' ] ) );
	$datedEquivalent = $ref( array_replace( $dated['fields'], [ 'date' => '2000-03-04' ] ) );
	$datedComplete = $ref( $dated['fields'] + [ 'place' => 'Paris' ] );
	$precision = $ref( $base( 'Precision book' ) );
	$precisionTarget = $ref( $precision['fields'] + [ 'place' => 'Paris' ] );
	$precisionPeer = $ref( array_replace( $precision['fields'], [ 'date' => '2000-03-04' ] ) + [ 'place' => 'Rome' ] );
	$article = $ref( [ 'authors' => 'Ada Test', 'article' => 'Strong book', 'work' => 'Journal', 'date' => '2000' ] );
	$orthography = $ref( $base( 'L’œuvre' ) );
	$orthography2 = $ref( $base( "L'oeuvre" ) );
	$quotes = $ref( $base( '«Quoted»' ) );
	$quotes2 = $ref( $base( '"Quoted"' ) );
	$records = [ $strong, $strongTarget, $strongURL, $weak, $weakTarget, $bridge, $edition1, $edition2,
		$partial, $partialTarget, $otherPartial, $incomparable, $one, $two, $dated, $datedEquivalent,
		$datedComplete, $precision, $precisionTarget, $precisionPeer, $article, $orthography, $orthography2,
		$quotes, $quotes2 ];
	$daily = DailyAudit::report( $records, 'fr-test', 'fr' );
	$audit = ReferenceCompatibility::fromDaily( $daily );
	$stats = $audit['statistics'];
	same( count( $records ), $stats['distinct_exact_references'], 'All exact identities retained' );
	same( count( $records ) - 1, $stats['exact_groups_without_links'], 'Exact URL-only duplicate counted separately' );
	same( 2, $stats['equivalent_metadata_reduction'], 'Only approved keyboard and unambiguous date equivalences' );
	same( 2, $stats['strong_unique_sources'], 'Unique enriched references with enough anchors' );
	same( 1, $stats['weak_unique_sources'], 'A title and an author alone do not identify an edition' );
	same( 4, $stats['ambiguous_sources'], 'Competing editions, partial peers, incomparable enrichments and date precision' );
	$groupFor = [];
	foreach ( $audit['groups'] as $group ) {
		foreach ( $group['hashes'] as $hash ) {
			$groupFor[$hash] = $group;
		}
	}
	$findings = array_column( $audit['findings'], null, 'source' );
	$strongFinding = $findings[$groupFor[$strong['hash']]['id']];
	same( 'strong_unique', $strongFinding['status'], 'Strong subset' );
	same( [ 'place' => 'Paris' ], $strongFinding['added_fields'], 'Only missing fields are complementary' );
	same( [ $groupFor[$strongTarget['hash']]['id'] ], $strongFinding['maximal_targets'], 'Unique maximal superset' );
	same( $strongURL['hash'], $groupFor[$strongTarget['hash']]['representative_hash'], 'Most-used observed representative' );
	same( $groupFor[$strongTarget['hash']]['id'], $groupFor[$strongURL['hash']]['id'], 'Links do not create an edition' );
	$bridgeFinding = $findings[$groupFor[$bridge['hash']]['id']];
	same( 2, count( $bridgeFinding['maximal_targets'] ), 'Incomplete record cannot bridge editions' );
	$competingFinding = $findings[$groupFor[$partial['hash']]['id']];
	same( 1, count( $competingFinding['maximal_targets'] ), 'One strict superset alone is insufficient' );
	same( [ $groupFor[$otherPartial['hash']]['id'] ], $competingFinding['competing_groups'], 'Peer with a different missing field prevents collapse' );
	check( !isset( $groupFor[$article['hash']] ), 'Article not confused with a book of the same title' );
	check( !isset( $groupFor[$quotes['hash']], $groupFor[$quotes2['hash']] ), 'Different double quotation marks not canonicalized' );
	same( $audit, ReferenceCompatibility::fromDaily( DailyAudit::report( array_reverse( $records ), 'fr-test', 'fr' ) ),
		'Report independent of source order' );
	rejects( static fn () => ReferenceCompatibility::fromDaily( DailyAudit::report( $records, 'fr-test', 'fr', $daily ) ),
		'Delta reports cannot establish uniqueness' );
	$incomplete = $daily;
	array_pop( $incomplete['references'] );
	rejects( static fn () => ReferenceCompatibility::fromDaily( $incomplete ), 'Incomplete inventory rejected' );

	// Corpus-derived case: the URL, article title, journal and date match
	// exactly, and the complete variant supplies the missing author.
	$articleBase = [ 'article' => 'An article about migration', 'work' => 'Journal', 'date' => '2023-08-10' ];
	$url = 'https://example.test/article/migration';
	$missing = $ref( $articleBase + [ 'link' => $url ] );
	$full = $ref( $articleBase + [ 'authors' => 'Ada Test', 'link' => $url ] );
	$home = $ref( [ 'article' => 'Other article', 'work' => 'Journal', 'link' => 'https://example.test/' ] );
	$homeFull = $ref( $home['fields'] + [ 'authors' => 'Ada Test' ] );
	$titleOnly = $ref( [ 'article' => 'Generic title', 'link' => $url ] );
	$titleOnlyFull = $ref( $titleOnly['fields'] + [ 'authors' => 'Ada Test' ] );
	$enhanced = ReferenceCompatibility::fromDaily( DailyAudit::report(
		[ $missing, $full, $home, $homeFull, $titleOnly, $titleOnlyFull ], 'en-test', 'en'
	) );
	same( 1, $enhanced['statistics']['strong_unique_sources'], 'A document URL with corroborating metadata can fill a missing author' );
	same( 2, $enhanced['statistics']['weak_unique_sources'], 'Neither a homepage nor the title alone proves sufficient identity' );

	// The modifier apostrophe is a Unicode letter, unlike an ASCII
	// apostrophe. Do not equate titles across unretrievable search blocks.
	$modifier = [ 'work' => 'Lʼoeuvre' ];
	$keyboard = [ 'work' => "L'oeuvre" ];
	check( ReferenceCompatibility::comparisonFields( $modifier, 'fr' ) !==
		ReferenceCompatibility::comparisonFields( $keyboard, 'fr' ), 'Primary title block invariant' );

	$large = [];
	for ( $i = 1; $i <= 257; $i++ ) {
		$large[] = $ref( [ 'work' => 'Popular title', 'volume' => (string)$i ] );
	}
	$bounded = ReferenceCompatibility::fromDaily( DailyAudit::report( $large, 'en-test', 'en' ) );
	same( 1, $bounded['statistics']['skipped_oversized_blocks'], 'Pathological title block reported rather than silently truncated' );
	same( 257, $bounded['statistics']['skipped_groups'], 'All unassessed groups counted' );
	same( [], $bounded['findings'], 'No recommendations from a partial title block' );
	echo "OK: full-index bibliography compatibility, safe anchors, ambiguity, equivalent metadata and bounded blocks\n";
})();
