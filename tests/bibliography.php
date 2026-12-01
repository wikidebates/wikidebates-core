<?php

use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;

$book = '{{Référence bibliographique pour|auteurs=Émile Durkheim|ouvrage=Le Suicide|édition=PUF|lieu=Paris|date=1960|page=12|localisation=Chapitre I}}';
$quote = '{{Citation|auteurs=Émile Durkheim|ouvrage=Le Suicide|édition=PUF|lieu=Paris|date=1960|page=40|citation=Extrait à ne jamais indexer|avertissements=texte}}';
$debate = ReferenceExtractor::extract( '{{Débat|bibliographie-pour=' . $book . '}}', 'fr' );
$argument = ReferenceExtractor::extract( '{{Argument|citations=' . $quote . '}}', 'fr' );
same( 1, count( $debate ), 'French bibliography snapshot field names' );
same( $debate, $argument, 'Quote and reference deduplicate independently of their locators' );
same( [
	'authors' => 'Émile Durkheim', 'work' => 'Le Suicide',
	'publisher' => 'PUF', 'place' => 'Paris', 'date' => '1960',
], $debate[0]['fields'], 'Only bibliographic metadata' );
same( [ 'emile', 'suic' ], ReferenceExtractor::terms( 'Émile Suic' ), 'Accent and case independent lookup' );
same( [], ReferenceExtractor::terms( 'é ' ), 'No short lookup' );
same( 2, count( ReferenceExtractor::extract( '{{Débat|bibliographie-pour=' .
	$book . $book . str_replace( '1960', '1990', $book ) . '}}', 'fr' ) ),
	'One occurrence per reference per page, editions never merged' );
same( [], ReferenceExtractor::extract( '{{Argument|résumé=' . $book . '}}', 'fr' ),
	'Do not extract examples from unrelated fields' );
same( [], ReferenceExtractor::extract( '{{Débat|bibliographie-pour=<!--' . $book . '-->}}', 'fr' ),
	'Do not extract commented references' );
same( [], ReferenceExtractor::extract( '{{Débat|bibliographie-pour=<nowiki>' . $book . '</nowiki>}}', 'fr' ),
	'Do not extract literal examples' );
same( [], ReferenceExtractor::extract( '{{Débat|bibliographie-pour={{Référence bibliographique|ouvrage={{Other|text}}}}}}', 'fr' ),
	'No arbitrary dynamic template expansion' );
same( [], ReferenceExtractor::extract( '{{Other|ouvrage=Le Suicide}}', 'fr' ), 'No arbitrary template fields' );
same( [], ReferenceExtractor::extract( '{{Argument|citations={{Citation|auteurs=Alice|citation=Only quote}}}}', 'fr' ),
	'Untitled sources are not suggestions' );
$en = ReferenceExtractor::extract( '{{Argument|quotes={{Quote|authors=Ada|work=Book|publisher=Press|date=2000|page=12|link=https://example.test/a#page=12|quote=secret}}}}', 'en' );
same( [ 'authors' => 'Ada', 'work' => 'Book', 'publisher' => 'Press', 'date' => '2000' ], $en[0]['fields'],
	'English canonical mapping and passage links not copied' );

// The normative Wikidebia structures define these five lists and four
// template names in each language. English uses issue, not number.
foreach ( [
	'fr' => [
		'Débat', 'bibliographie-pour', 'bibliographie-contre', 'bibliographie-ni-pour-ni-contre',
		'références-bibliographiques', 'citations',
		'Référence bibliographique pour', 'Référence bibliographique contre', 'Référence bibliographique', 'Citation',
		'auteurs=Ada|article=Article|ouvrage=Revue|volume=IV|numéro=2|édition=Press|lieu=Paris|date=2020',
		'page=12|localisation=Chapitre I|avertissements=Ne pas copier',
		'citation=Ne pas copier',
	],
	'en' => [
		'Debate', 'pro-bibliography', 'con-bibliography', 'bibliography',
		'bibliography', 'quotes',
		'Pro bibliographical reference', 'Con bibliographical reference', 'Bibliographical reference', 'Quote',
		'authors=Ada|article=Article|work=Revue|volume=IV|issue=2|publisher=Press|place=Paris|date=2020',
		'page=12|location=Chapter I|warnings=Do not copy',
		'quote=Do not copy',
	],
] as $language => $schema ) {
	[ $root, $pro, $con, $neutral, $biblio, $quotes,
		$proTemplate, $conTemplate, $biblioTemplate, $quoteTemplate,
		$metadata, $locators, $excerpt ] = $schema;
	$expected = [
		'authors' => 'Ada', 'article' => 'Article', 'work' => 'Revue',
		'volume' => 'IV', 'number' => '2', 'publisher' => 'Press',
		'place' => 'Paris', 'date' => '2020',
	];
	foreach ( [
		[ $root, $pro, $proTemplate ],
		[ $root, $con, $conTemplate ],
		[ $root, $neutral, $biblioTemplate ],
		[ 'Argument', $biblio, $biblioTemplate ],
		[ 'Argument', $quotes, $quoteTemplate ],
	] as [ $outer, $slot, $inner ] ) {
		$input = '{{' . $outer . '|' . $slot . '={{' . $inner . '|' .
			$metadata . '|' . $locators . ( $inner === $quoteTemplate ? '|' . $excerpt : '' ) . '}}}}';
		$found = ReferenceExtractor::extract( $input, $language );
		same( [ $expected ], array_column( $found, 'fields' ), "$language canonical $outer/$slot" );
	}
}
same( [], ReferenceExtractor::extract( '{{Argument|quotes={{Quote|Work=Not a recognized parameter}}}}', 'en' ),
	'Parameter names are case-sensitive' );

$fixture = json_decode( file_get_contents( __DIR__ . '/../debatephp/tests/fixtures/pages.json' ), true, 512, JSON_THROW_ON_ERROR );
$real = [];
foreach ( $fixture as $page ) {
	array_push( $real, ...ReferenceExtractor::extract( $page['text'], 'fr' ) );
}
check( count( $real ) > 10, 'Extract the existing French bibliography corpus' );
check( in_array( 'Somme contre les Gentils', array_column( array_column( $real, 'fields' ), 'work' ), true ),
	'Extract verified work from retained production snapshot' );
echo "OK: literal cross-form bibliography metadata, normalization and edition identity\n";
