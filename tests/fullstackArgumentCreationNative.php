<?php

/** Source transaction regression before POSTSEND, without a reviewed SQL reader. */
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_CREATION_CACHE', true );
$lang = $argv[1] ?? '';
if ( !in_array( $lang, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $lang );
putenv( 'WD_TEST_EXTENSIONS=' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Revision\SlotRecord;
use Wikimedia\Rdbms\IDBAccessObject;
use MediaWiki\Title\Title;

$services = MediaWikiServices::getInstance();
$fsUser = \MediaWiki\User\User::newSystemUser( 'WD native creation fixture', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
require __DIR__ . '/argumentCreationNativeFixtures.php';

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
		$parentPage = $services->getWikiPageFactory()->newFromTitle( $parent );
		$parentSource = $parentPage->getContent()->getText();
		same( 'already-linked', AutoParentLink::planLink( $parentSource, $childName, $roles[$index], $config )['status'],
			'Exact native parent relation committed before response: ' . $roles[$index] );
		$beforeDeferred = $services->getRevisionLookup()->getRevisionByTitle( $child, 0, IDBAccessObject::READ_LATEST );
		check( $beforeDeferred !== null && $beforeDeferred->getContent( SlotRecord::MAIN )->getText() === $text,
			'Exact child source and initialization committed before response' );
		$beforeParent = $services->getRevisionLookup()->getRevisionByTitle( $parent, 0, IDBAccessObject::READ_LATEST );
		check( $beforeParent !== null, 'Current parent revision exists before POSTSEND' );
	} finally {
		$guard = null;
	}
	fsFlush();
	$afterChild = $services->getRevisionLookup()->getRevisionByTitle( $child, 0, IDBAccessObject::READ_LATEST );
	$afterParent = $services->getRevisionLookup()->getRevisionByTitle( $parent, 0, IDBAccessObject::READ_LATEST );
	same( $beforeDeferred->getId(), $afterChild?->getId(), 'POSTSEND never rewrites the child' );
	same( $beforeParent->getId(), $afterParent?->getId(), 'POSTSEND never duplicates the committed parent edit' );
	same( 'already-linked', AutoParentLink::planLink( $afterParent->getContent( SlotRecord::MAIN )->getText(),
		$childName, $roles[$index], $config )['status'], 'Deferred work preserves the exact native role' );
}

echo "OK: all four native creation relations committed before POSTSEND ($lang)\n";
