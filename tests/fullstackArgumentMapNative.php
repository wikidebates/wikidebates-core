<?php

/** Real native hover integration on the current production extension set. */
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_NATIVE_ONLY', true );
define( 'WD_TEST_LINK_PREVIEW', true );
putenv( 'WD_TEST_LANGUAGE=en' );
putenv( 'WD_TEST_EXTENSIONS=ParserFunctions' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';
require __DIR__ . '/fullstackArgumentMapCases.php';

$registry = \MediaWiki\Registration\ExtensionRegistry::getInstance();
foreach ( [ 'SemanticMediaWiki', 'SemanticResultFormats', 'Scribunto', 'SemanticScribunto', 'VariablesLua' ] as $name ) {
	check( !$registry->isLoaded( $name ), 'Native map lab excludes ' . $name );
}
$fsUser = \MediaWiki\User\User::newSystemUser( 'Wikidebates native map test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic test author' );
fsArgumentMapCases();
echo "OK: native ArgumentMap without SMW or SRF\n";
