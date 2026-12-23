<?php

/** Shared real native FR/EN fixtures for isolated CLI and HTTP creation regressions. */
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use SMW\Services\ServicesFactory;

$store = ServicesFactory::getInstance()->getStore();
check( SMW_VERSION === '7.4.1' && $store->setup( false ), 'Production SMW release and real SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW ready' );
$config = AutoParentLink::supportedConfig( $lang );
$i18n = I18n::bundled();
$prop = static fn ( string $key ): string => $i18n->message( 'Argument.props', $lang, $key );
foreach ( [ 'arg_pro', 'arg_con', 'justif', 'obj', 'parent_debate', 'parent_argument' ] as $key ) {
	fsSave( 'Property:' . $prop( $key ), '[[Has type::Page]]' );
}
fsSave( 'Property:' . $prop( 'breadcrumb' ), '[[Has type::Text]]' );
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

