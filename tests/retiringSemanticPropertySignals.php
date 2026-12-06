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
];
foreach ( $cases as [ $source, $technical, $expected ] ) {
	$actual = RetiringSemanticPropertySignals::scan( $source, $technical );
	if ( $actual !== $expected ) {
		throw new RuntimeException( json_encode( [ 'source' => $source, 'expected' => $expected, 'actual' => $actual ], JSON_THROW_ON_ERROR ) );
	}
}
echo 'OK: ' . count( $cases ) . " lexical consumer fixtures\n";
