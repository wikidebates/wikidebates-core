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
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;

$services = MediaWikiServices::getInstance();
$fsUser = \MediaWiki\User\User::newSystemUser( 'WD semantic creation fixture', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
require __DIR__ . '/argumentCreationSemanticFixtures.php';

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
		$expectedDebate = [ 9, str_replace( ' ', '_', $debate ) . '#0##' ];
		check( in_array( $expectedDebate, fsValues( $childName, $prop( 'parent_debate' ) ), true ),
			'Child semantic debate membership is already persisted: ' . $roles[$index] );
		if ( $index >= 2 ) {
			check( in_array( [ 9, $parent->getDBkey() . '#0##' ],
				fsValues( $childName, $prop( 'parent_argument' ) ), true ),
				'Child semantic argument parent is already persisted: ' . $roles[$index] );
		}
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
	check( in_array( $expectedDebate, fsValues( $childName, $prop( 'parent_debate' ) ), true ),
		'Ordinary POSTSEND updates and jobs preserve the child semantic membership: ' . $roles[$index] );
	if ( $index >= 2 ) {
		check( in_array( [ 9, $parent->getDBkey() . '#0##' ],
			fsValues( $childName, $prop( 'parent_argument' ) ), true ),
			'Ordinary POSTSEND updates preserve the semantic argument parent: ' . $roles[$index] );
	}
	$second = $services->getWikiPageFactory()->newFromTitle( $child )->getParserOutput( ParserOptions::newFromAnon() );
	check( $second && str_contains( $second->getText(), $parentName ), 'Deferred work preserves the relation' );
}

echo "OK: all four native creation relations visible before POSTSEND ($lang)\n";
