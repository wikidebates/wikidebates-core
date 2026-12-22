<?php

/** Retired SMW preview endpoint must fail closed on a real native installation. */
$lang = $argv[1] ?? '';
if ( !in_array( $lang, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_NATIVE_ONLY', true );
putenv( 'WD_TEST_LANGUAGE=' . $lang );
putenv( 'WD_TEST_EXTENSIONS=' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

check( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ), 'No SMW' );
$fsUser = \MediaWiki\User\User::newSystemUser( 'WD retired preview test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
fsSave( 'WD Preview public', 'Ordinary page, not a stored SMW preview' );
fsSave( 'WD Preview alias', '#REDIRECT [[WD Preview public]]' );
fsFlush();
foreach ( [ 'WD Preview public', 'WD Preview alias', 'WD Preview missing' ] as $page ) {
	$api = new ApiMain( new FauxRequest( [
		'action' => 'wikidebateslinkpreview', 'page' => $page, 'formatversion' => 2
	], false ) );
	$api->execute();
	same( '', $api->getResult()->getResultData( [], [ 'Strip' => 'all' ] )['wikidebateslinkpreview']['html'] ?? null,
		'Retired property reader fails closed: ' . $page );
}
echo "OK: retired preview endpoint fails closed without SMW ($lang)\n";
