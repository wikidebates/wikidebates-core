<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence as Literal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\AutoParentLink;

$normalize = static fn ( string $raw ): ?string => $raw === '' ? null : str_replace( ' ', '_', $raw );
foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	$debate = $config['debateTemplate'];
	$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
	$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
	$label = $config['childDisplayTitleParam'];
	$warnings = $config['childWarningsParam'];
	$wrap = static fn ( string $body ): string => '<noinclude>Documentation {{#template_params:|page}}</noinclude><includeonly>' .
		$body . '</includeonly>';
	$argumentModel = $wrap( "{{#argument:render\n\t| justifications = {{{justifications|}}}\n\t| objections = {{{objections|}}}\n}}" );
	$debateModel = $wrap( "{{#debate:render\n\t| pro-arguments = " . '{{{' . $pro . '|}}}' .
		"\n\t| con-arguments = " . '{{{' . $con . '|}}}' . "\n}}" );
	check( Literal::verifyDefinition( $language, 'Argument', $argumentModel ), 'Direct argument forwarding recognized' );
	check( Literal::verifyDefinition( $language, $debate, $debateModel ), 'Localized debate forwarding recognized' );
	$childModel = $wrap( '{{{page|}}}⟬{{{' . $label . '|}}}⟬{{{' . $warnings . '|}}}⟭' );
	foreach ( $config['types'] as $type ) {
		check( Literal::verifyDefinition( $language, $type['template'], $childModel ), 'Actual serializer shape recognized' );
		check( !Literal::verifyDefinition( $language, $type['template'], str_replace( '{{{page|}}}', '{{{other|}}}', $childModel ) ),
			'Changed page field rejected' );
	}
	check( !Literal::verifyDefinition( $language, 'Argument',
		str_replace( '{{{justifications|}}}', '{{#if:1|{{{justifications|}}}}}', $argumentModel ) ),
		'Dynamic list forwarding refused' );
	check( !Literal::verifyDefinition( $language, 'Argument',
		str_replace( '| objections', '| justifications = {{{objections|}}} | objections', $argumentModel ) ),
		'Duplicate output key refused' );
	check( !Literal::verifyDefinition( $language, 'Argument',
		str_replace( 'Documentation', '<onlyinclude>Override</onlyinclude>', $argumentModel ) ),
		'Potential include boundary override refused' );
	check( !Literal::verifyDefinition( $language, 'Argument', $argumentModel . '{{Argument}}' ),
		'Additional model output refused' );
	check( Literal::verifyDefinition( $language, 'Argument', str_replace( 'Documentation', 'New documentation', $argumentModel ) ),
		'Documentation-only edit does not need new code' );

	$source = '{{Argument|justifications={{Justification|page=Target A|' . $label . '=Displayed label}}' .
		'{{Justification|page=Target A}}{{Justification|' . $label . '=No page}}' .
		'|objections={{Objection|page=Target B}}}}';
	$projection = Literal::project( $source, $language );
	check( $projection !== null, 'Literal argument recognized' );
	same( [ 'Target A', 'Target A' ], array_column( $projection['left'], 'page' ), 'Duplicates retained, label-only ignored' );
	same( [ 'Displayed label', 'Target A' ], array_column( $projection['left'], 'title' ), 'Label distinct from target' );
	same( [ 'Target B' ], array_column( $projection['right'], 'page' ), 'Objection retained' );
	$rows = RelationRows::build( $projection, $language, $normalize, static fn () => [ 'status' => 'missing' ] );
	check( Literal::agrees( $projection, $rows['kind'], $rows['edges'], $normalize ), 'Independent occurrence comparison' );
	$rows['edges'][0]['wage_target_title'] = 'Wrong';
	check( !Literal::agrees( $projection, $rows['kind'], $rows['edges'], $normalize ), 'Wrong title detected' );
	same( [], Literal::project( '{{Argument}}', $language )['left'], 'Empty argument distinct from unsupported source' );
	same( null, Literal::project( '{{Argument|justifications=plain unsupported text}}', $language ), 'Nonempty unknown list not empty' );
	same( null, Literal::project( '{{Argument|justifications={{#if:1|{{Justification|page=Target A}}}}}}', $language ),
		'Dynamic relation field not inferred' );
	same( null, Literal::project( '{{Argument|justifications={{Justification|page=Target A}}|justifications=}}', $language ),
		'Duplicate parameter not inferred' );
	same( null, Literal::project( '{{Argument|justifications=<nowiki>{{Justification|page=Target A}}</nowiki>}}', $language ),
		'Protected list not inferred' );
	same( null, Literal::project( '{{Argument}}{{Argument}}', $language ), 'Multiple roots not inferred' );
	same( null, Literal::project( '{{Argument|lang=fr}}', $language ), 'Explicit language rejected conservatively' );
	$proName = $language === 'fr' ? 'Argument_pour' : 'Pro_argument';
	$debateSource = '{{' . $debate . '|' . $pro . '={{' . $proName . '|page=Target A}}}}';
	same( [ 'Target A' ], array_column( Literal::project( $debateSource, $language )['left'], 'page' ),
		'Actual localized debate parameter and underscore template name recognized' );
}
echo "OK: bilingual literal model shape, ordered relation witnesses, dynamic/ambiguous refusal and independent edge comparison\n";
