<?php

declare( strict_types=1 );
require __DIR__ . '/../maintenance/RetiringSemanticPropertySignals.php';

$cases = [
	[ '{{#ask:[[Nom de débat::X]]|?Sujet_de_débat}}', false, [ 'debate-name' => 'syntax', 'debate-topic' => 'syntax' ] ],
	[ "{{{field|page|property=Nom de page d’argument|mandatory}}}", true, [ 'argument-page-name' => 'syntax' ] ],
	[ '{{{field|page|values from property=Argument title}}}', true, [ 'argument-title' => 'syntax' ] ],
	[ '[[Section::Politics]]', false, [ 'section' => 'syntax' ] ],
	[ '{{#set:|Section=Politics}}', false, [ 'section' => 'syntax' ] ],
	[ '{{#set:Section=Politics}}', false, [ 'section' => 'syntax' ] ],
	[ '{{#ask:[[Category:Arguments]]|sort=Rubrique}}', false, [ 'section' => 'syntax' ] ],
	[ '{{#declare: Rubrique=section}}', false, [ 'section' => 'syntax' ] ],
	[ 'Read the next section of this article.', false, [] ],
	[ 'Section', true, [ 'section' => 'mention' ] ],
	[ '?Nom de<!--x--> débat', false, [ 'debate-name' => 'syntax' ] ],
	[ '?Nom de page d&#039;argument', false, [ 'argument-page-name' => 'syntax' ] ],
	[ 'Property:Debate%20topic', true, [ 'debate-topic' => 'syntax' ] ],
	[ 'This debate name is not necessarily a property', false, [ 'debate-name' => 'mention' ] ],
	[ '[[Category:Arguments]]', true, [] ],
	[ 'values from category=Arguments', true, [] ],
	[ '?Parent debate', true, [] ],
	[ '["Argument_page_name"]', true, [ 'argument-page-name' => 'syntax' ] ],
	[ '?Debate topic|?Debate topic', false, [ 'debate-topic' => 'syntax' ] ],
	[ '{{#ask:[[Domaine::Science]]|?Debate_title}}', false, [ 'debate-title' => 'syntax', 'section-alias' => 'syntax' ] ],
	[ 'property=Domain', true, [ 'section-alias' => 'syntax' ] ],
	[ 'Le domaine public', false, [] ],
	[ 'Attribut:Domaine', true, [ 'section-alias' => 'syntax' ] ],
	[ 'Domaine', true, [ 'section-alias' => 'mention' ] ],
	[ 'Titre de débat', true, [ 'debate-title' => 'mention' ] ],
];
foreach ( $cases as [ $source, $technical, $expected ] ) {
	$actual = RetiringSemanticPropertySignals::scan( $source, $technical );
	if ( $actual !== $expected ) {
		throw new RuntimeException( json_encode( [ 'source' => $source, 'expected' => $expected, 'actual' => $actual ], JSON_THROW_ON_ERROR ) );
	}
}
$only = RetiringSemanticPropertySignals::scan( '?Rubrique|?Domaine|?Nom de débat|?Debate title', true, true );
if ( $only !== [ 'debate-title' => 'syntax', 'section-alias' => 'syntax' ] ) {
	throw new RuntimeException( 'Unexpected additional-only result' );
}
echo 'OK: ' . ( count( $cases ) + 1 ) . " lexical consumer fixtures\n";
