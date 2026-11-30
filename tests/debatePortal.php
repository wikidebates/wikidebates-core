<?php

use MediaWiki\Extension\Wikidebates\DebatePortal;

$sections = json_decode( file_get_contents( __DIR__ . '/../resources/debate-portal-sections.json' ), true, 512, JSON_THROW_ON_ERROR );
same( [
	'Culture', 'Ecology', 'Economy', 'Education', 'Ethics', 'Geopolitics',
	'Health', 'History', 'Law', 'Philosophy', 'Planning', 'Politics',
	'Psychology', 'Religion and spirituality', 'Science', 'Society',
	'Sport and leisure', 'Technology',
], array_column( $sections, 'en' ), 'Exact English category titles supplied by the site owner' );
foreach ( $sections as $key => $names ) {
	foreach ( [ 'fr', 'en' ] as $lang ) {
		$base = $lang === 'fr' ? 'Débats' : 'Debates';
		foreach ( [ $key, $names['en'], $names['fr'] ] as $value ) {
			$actual = DebatePortal::filters( [ 'section' => $value ], $lang );
			same( [ $base, $names[$lang] ], $actual['categories'], 'Localized section ' . $key );
		}
	}
}
same( [
	'categories' => [ 'Débats' ], 'property' => 'Sujet de débat', 'topic' => '',
], DebatePortal::filters( [ 'avancement' => 'Tout', 'rubrique' => 'Toutes' ], 'fr' ), 'Historical defaults' );
same( [
	'categories' => [ 'Debates', 'Debate drafts', 'Politics' ], 'property' => 'Debate topic', 'topic' => 'A|B=C',
], DebatePortal::filters( [ 'avancement' => 'Ébauches de débats', 'rubrique' => 'Politique', 'sujet' => 'A|B=C' ], 'en' ), 'Translated legacy filters' );
same( [ 'Debates', 'Debates under construction' ], DebatePortal::filters( [ 'progress' => 'under-construction' ], 'en' )['categories'], 'Native progress name' );
same( [ 'Debates', 'Economy' ], DebatePortal::filters( [ 'section' => 'Économie' ], 'en' )['categories'], 'Exact English economy category' );
same( [ 'Débats', 'Économie' ], DebatePortal::filters( [ 'section' => 'economy' ], 'fr' )['categories'], 'Canonical economy filter in French' );
same( [ 'Debates', 'Custom category' ], DebatePortal::filters( [ 'section' => 'Custom category' ], 'en' )['categories'], 'Additional local categories' );
$collator = new Collator( 'fr' );
same( '', DebatePortal::selectTopic( [], '', $collator ), 'Keep debates without topic' );
same( null, DebatePortal::selectTopic( [], 'Éthique', $collator ), 'A topic filter excludes missing topics' );
same( 'Éthique', DebatePortal::selectTopic( [ 'Science', 'Éthique' ], '', $collator ), 'Localized sorting of multiple topics' );
same( 'A|B=C', DebatePortal::selectTopic( [ 'A|B=C', 'A' ], 'A|B=C', $collator ), 'Literal topic selection' );
same( '0', DebatePortal::selectTopic( [ '0', '' ], '0', $collator ), 'Zero is not an empty filter' );
foreach ( [ 'fr' => [ 'Sujet', "\u{00A0}:" ], 'en' => [ 'Topic', ':' ] ] as $lang => [ $label, $separator ] ) {
	$messages = json_decode( file_get_contents( __DIR__ . '/../i18n/' . $lang . '.json' ), true, 512, JSON_THROW_ON_ERROR );
	same( $label, $messages['wikidebates-debate-portal-topic-label'], 'Localized topic label' );
	same( $separator, $messages['wikidebates-debate-portal-topic-separator'], 'Localized colon punctuation' );
}
foreach ( [
	[ 'Écologie', 'E' ], [ "e\u{0301}thique", 'E' ], [ 'éducation', 'E' ],
	[ 'Œuvre', 'O' ], [ 'Æther', 'A' ], [ 'Ça', 'C' ], [ '2026', '0–9' ],
	[ '« Citation »', '#' ], [ 'Ω', 'Ω' ], [ '', '' ],
] as [ $topic, $initial ] ) {
	same( $initial, DebatePortal::initial( $topic ), 'Alphabetic heading for ' . $topic );
}
$grouped = DebatePortal::groupRows( array_map( static fn ( string $topic ): array => [ 'topic' => $topic ],
	[ 'Éthique', 'Science', 'Ecole', '', '2026', '« Citation »', 'éducation' ] ), $collator );
same( [ '0–9', 'E', 'S', '#', '' ], array_keys( $grouped ), 'One heading per initial, numbers first and missing topics last' );
same( [ 'Éthique', 'Ecole', 'éducation' ], array_column( $grouped['E'], 'topic' ), 'Grouping preserves existing order within the initial' );
echo "OK: debate portal FR/EN section mapping, filters, literal topic selection, punctuation and alphabetic groups\n";
