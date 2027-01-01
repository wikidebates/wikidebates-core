<?php

use MediaWiki\Title\Title;

/** Representative production field names and embedded templates, on the disposable lab only. */
if ( getenv( 'WD_NET_SUMMARY_BROWSER' ) !== '1' || PHP_SAPI !== 'cli' ) {
	throw new RuntimeException( 'Only the disposable net-summary fixture may be initialized' );
}
$fr = $lang === 'fr';
$debateForm = $fr ? 'Débat' : 'Debate';
$topic = $fr ? 'sujet' : 'topic';
$keywords = $fr ? 'mots-clés' : 'keywords';
$pro = $roles[0];
$con = $roles[1];
$label = $config['childDisplayTitleParam'];
$reference = $fr ? 'Référence bibliographique' : 'Bibliographical reference';
$referenceField = $fr ? 'références-bibliographiques' : 'bibliography';
$work = $fr ? 'ouvrage' : 'work';
$authors = $fr ? 'auteurs' : 'authors';

foreach ( [ 'Canonical A', 'B', 'C', 'Move', 'Replacement', 'Intermediate' ] as $suffix ) {
	$save( Title::newFromText( 'WD summary ' . $suffix ), '{{' . $template . '|' . $summary . '=Fixture}}' );
}
$save( Title::newFromText( 'WD summary A' ), '#REDIRECT [[WD summary Canonical A]]' );
$save( Title::newFromText( 'WD summary alias' ), '#REDIRECT [[WD summary B]]' );
foreach ( [ 'Alpha', 'Beta', 'Gamma' ] as $keyword ) {
	$save( Title::newFromText( 'WD keyword ' . $keyword ), '[[Category:WD summary keywords]]' );
}

$definition = '{{{for template|' . $debate . "}}}\n" .
	"{{{field|$topic|input type=text}}}\n" .
	"{{{field|$keywords|input type=tokens|values from category=WD summary keywords}}}\n" .
	"{{{field|{$pro['parameter']}|holds template}}}\n" .
	"{{{field|{$con['parameter']}|holds template}}}\n{{{end template}}}\n";
foreach ( [ $pro, $con ] as $role ) {
	$definition .= '{{{for template|' . $role['template'] . '|multiple|embed in field=' .
		$debate . '[' . $role['parameter'] . "]}}}\n" .
		"{{{field|page|input type=tokens|values from category=Arguments|max values=1|mandatory|class=parametre-important}}}\n" .
		"{{{field|$label|input type=textarea|rows=1}}}\n{{{end template}}}\n";
}
$definition .= "{{{standard input|summary}}}\n{{{standard input|save}}}\n{{{standard input|preview}}}";
$save( Title::makeTitleSafe( PF_NS_FORM, $debateForm ), $definition );
$save( Title::makeTitleSafe( PF_NS_FORM, 'WD summary form alias' ), '#REDIRECT [[' .
	Title::makeTitleSafe( PF_NS_FORM, $debateForm )->getPrefixedText() . ']]' );

$summaryDefinition = '{{{for template|' . $template . "}}}\n{{{field|$summary|input type=textarea}}}\n{{{end template}}}\n" .
	"{{{standard input|summary}}}\n{{{standard input|save}}}";
$save( Title::makeTitleSafe( PF_NS_FORM, $fr ? 'Résumé' : 'Summary' ), $summaryDefinition );

$refDefinition = '{{{for template|' . $template . "}}}\n{{{field|$summary|hidden}}}\n" .
	"{{{field|$referenceField|holds template}}}\n{{{end template}}}\n" .
	'{{{for template|' . $reference . '|multiple|embed in field=' . $template . '[' . $referenceField . "]}}}\n" .
	"{{{field|$authors|input type=tokens|values=Author One,Author Two}}}\n" .
	"{{{field|$work|input type=tokens|max values=1|delimiter=;|values=Summary book}}}\n" .
	"{{{field|article|input type=text}}}\n{{{field|date|input type=text}}}\n{{{end template}}}\n" .
	"{{{standard input|summary}}}\n{{{standard input|save}}}";
$save( Title::makeTitleSafe( NS_TEMPLATE, $reference ), '<includeonly>{{{' . $work . '|}}}</includeonly>' );
$save( Title::makeTitleSafe( PF_NS_FORM, $fr ? 'Références' : 'References' ), $refDefinition );

$child = static function ( array $role, string $page, ?string $display = null ) use ( $label ): string {
	return '{{' . $role['template'] . '|page=' . $page . ( $display === null ? '' : '|' . $label . '=' . $display ) . '}}';
};
foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
	$save( Title::newFromText( 'WD net summary debate ' . $skin ),
		'{{' . $debate . "|$topic=Original topic|$keywords=WD keyword Alpha, WD keyword Beta\n" .
		'|' . $pro['parameter'] . "=\n" .
		implode( "\n", [
			$child( $pro, 'WD summary A' ),
			$child( $pro, 'WD summary B', 'WD summary B' ),
			$child( $pro, 'WD summary alias', 'WD summary alias' ),
			$child( $pro, 'WD summary Move' )
		] ) . "\n|" . $con['parameter'] . '=' . $child( $con, 'WD summary C' ) . "\n}}" );
	$save( Title::newFromText( 'WD net summary argument ' . $skin ),
		'{{' . $template . "|$summary=Original argument summary}}" );
	$save( Title::newFromText( 'WD net summary reference ' . $skin ),
		'{{' . $template . "|$summary=Keep this argument|$referenceField={{" . $reference .
		"|$authors=Author One|$work=Summary book|date=2001}}}}" );
}
