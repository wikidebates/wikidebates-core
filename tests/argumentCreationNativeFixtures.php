<?php

/** Shared real native FR/EN fixtures for isolated CLI and HTTP creation regressions. */
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Registration\ExtensionRegistry;

check( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) &&
	!ExtensionRegistry::getInstance()->isLoaded( 'SemanticResultFormats' ), 'Native fixture without SMW or SRF' );
$config = AutoParentLink::supportedConfig( $lang );
$roles = array_keys( $config['types'] );
$maps = array_values( $config['types'] );
foreach ( $roles as $role ) {
	fsSave( 'Template:' . $role, '<includeonly>{{{page|}}}⟬{{{' .
		$config['childDisplayTitleParam'] . '|}}}⟬{{{' . $config['childWarningsParam'] . '|}}}⟭</includeonly>' );
}
$summary = $lang === 'fr' ? 'résumé' : 'summary';
$field = static fn ( string $name ): string => '{{{' . $name . '|}}}';
fsSave( 'Template:' . $config['argumentTemplate'], '<includeonly>{{#argument:render|lang=' . $lang .
	'|initialization=' . $field( $config['initializationParam'] ) . '|summary=' . $field( $summary ) .
	'|justifications=' . $field( $maps[2]['parameter'] ) . '|objections=' . $field( $maps[3]['parameter'] ) . '}}</includeonly>' );
fsSave( 'Template:' . $config['debateTemplate'], '<includeonly>{{#debate:render|lang=' . $lang .
	'|pro-arguments=' . $field( $maps[0]['parameter'] ) . '|con-arguments=' . $field( $maps[1]['parameter'] ) . '}}</includeonly>' );
fsFlush();

$debate = 'WD semantic creation debate';
$argument = 'WD semantic creation parent argument';
fsSave( $argument, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Existing parent}}' );
fsFlush();
$root = AutoParentLink::planLink( '{{' . $config['debateTemplate'] . '}}', $argument, $roles[0], $config );
same( 'insert', $root['status'], 'Create a real root debate and argument relationship' );
fsSave( $debate, $root['text'] );
fsFlush();
// The existing parent argument needs its current breadcrumb, as in production.
fsSave( $argument, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Existing parent linked to debate}}' );
fsFlush();

