<?php

/** Isolated regression: first view before MediaWiki's POSTSEND work. */
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_CREATION_CACHE', true );
$lang = $argv[1] ?? '';
if ( !in_array( $lang, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $lang );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check( SMW_VERSION === '7.4.1' && $store->setup( false ), 'Production SMW release and real SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW ready' );
$fsUser = \MediaWiki\User\User::newSystemUser( 'WD semantic creation fixture', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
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

foreach ( [ 'arg_pro', 'arg_con', 'justif', 'obj' ] as $index => $key ) {
	$parentName = $index < 2 ? $debate : $argument;
	$parent = Title::newFromText( $parentName );
	$childName = 'WD semantic creation child ' . $index;
	$child = Title::newFromText( $childName );
	$text = '{{' . $config['argumentTemplate'] . '|' . $config['initializationParam'] . '=' .
		$roles[$index] . '@' . $parent->getArticleID() . '|' . $summary . '=Created argument}}';
	// Prevent CLI opportunistic execution: the regression must distinguish
	// pre-response work from the normal asynchronous link/index updates.
	$guard = DeferredUpdates::preventOpportunisticUpdates();
	try {
		fsSave( $childName, $text );
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		DeferredUpdates::doUpdates( DeferredUpdates::PRESEND );
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$values = fsValues( $parentName, $prop( $key ) );
		check( in_array( [ 9, $child->getDBkey() . '#0##' ], $values, true ),
			'Parent indexed before response: ' . $roles[$index] );
		$page = $services->getWikiPageFactory()->newFromTitle( $child );
		$first = $page->getParserOutput( ParserOptions::newFromAnon() );
		check( $first instanceof \MediaWiki\Parser\ParserOutput, 'First ordinary cached view available' );
		$dom = new DOMDocument();
		@$dom->loadHTML( '<?xml encoding="UTF-8">' . $first->getText(), LIBXML_NONET );
		$xpath = new DOMXPath( $dom );
		$kind = $index % 2 === 0 ? 'is-pro' : 'is-against';
		$links = $xpath->query( '//div[contains(@class,"bandeau-en-tete") and contains(@class,"wk-icon-argument") and contains(@class,"' .
			$kind . '")]//a[@title="' . $parentName . '"]' );
		check( $links->length > 0, 'First ordinary view displays the correct parent: ' . $roles[$index] );
		check( $first->isCacheable(), 'Correct first view can be cached' );
	} finally {
		$guard = null;
	}
	fsFlush();
	$second = $services->getWikiPageFactory()->newFromTitle( $child )->getParserOutput( ParserOptions::newFromAnon() );
	check( $second && str_contains( $second->getText(), $parentName ), 'Deferred work preserves the relation' );
}

echo "OK: all four native creation relations visible before POSTSEND ($lang)\n";
