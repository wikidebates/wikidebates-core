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
	'English candidate mapping and passage links not copied' );
$fixture = json_decode( file_get_contents( __DIR__ . '/../debatephp/tests/fixtures/pages.json' ), true, 512, JSON_THROW_ON_ERROR );
$real = [];
foreach ( $fixture as $page ) {
	array_push( $real, ...ReferenceExtractor::extract( $page['text'], 'fr' ) );
}
check( count( $real ) > 10, 'Extract the existing French bibliography corpus' );
check( in_array( 'Somme contre les Gentils', array_column( array_column( $real, 'fields' ), 'work' ), true ),
	'Extract verified work from retained production snapshot' );
echo "OK: literal cross-form bibliography metadata, normalization and edition identity\n";
