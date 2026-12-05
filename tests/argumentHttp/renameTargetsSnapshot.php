<?php

/** Read the real SMW SQL store without running jobs or purging anything. */
require __DIR__ . '/bootstrap.php';
if ( PHP_SAPI !== 'cli' || getenv( 'WD_ARGUMENT_HTTP_SEMANTIC' ) !== '1' || count( $argv ) !== 4 ) {
	throw new RuntimeException( 'Expected an isolated semantic HTTP lab and three titles' );
}
define( 'MEDIAWIKI', true );
define( 'MW_ENTRY_POINT', 'cli' );
define( 'MW_INSTALL_PATH', $wdArgumentInstall );
require MW_INSTALL_PATH . '/includes/BootstrapHelperFunctions.php';
require MW_INSTALL_PATH . '/includes/Setup.php';
require dirname( __DIR__ ) . '/fullstackSupport.php';

[ , $child, $debate, $parent ] = $argv;
$lang = getenv( 'WD_ARGUMENT_HTTP_LANGUAGE' );
$i18n = \MediaWiki\Extension\DebatePHP\I18n::bundled();
$prop = static fn ( string $key ): string => $i18n->message( 'Argument.props', $lang, $key );
$values = [];
foreach ( [ 'arg_pro' => $debate, 'arg_con' => $debate, 'justif' => $parent, 'obj' => $parent,
	'parent_debate' => $child, 'parent_argument' => $child ] as $key => $title ) {
	$values[$key] = fsValues( $title, $prop( $key ) );
}
echo json_encode( $values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
