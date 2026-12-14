<?php

/** Full native renderer and cache suite, without the retired semantic extensions. */
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_NATIVE_ONLY', true );
putenv( 'WD_TEST_LANGUAGE=en' );
putenv( 'WD_TEST_EXTENSIONS=ParserFunctions,Cite,Variables,PageForms,ShortDescription,WikiSEO' );
if ( getenv( 'WD_OPTIMIZATION_BASELINE' ) ) {
	throw new RuntimeException( 'Archived SMW baseline comparisons are not part of the native test suite' );
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

$registry = \MediaWiki\Registration\ExtensionRegistry::getInstance();
foreach ( [ 'SemanticMediaWiki', 'SemanticResultFormats', 'SemanticScribunto', 'Scribunto', 'VariablesLua' ] as $name ) {
	check( !$registry->isLoaded( $name ), 'Native rendering excludes ' . $name );
}
$services = \MediaWiki\MediaWikiServices::getInstance();
$fsUser = \MediaWiki\User\User::newSystemUser( 'Wikidebates native renderer test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
$report = [];
require __DIR__ . '/fullstackRender.php';
same( 144, $report['render_cases'], 'Complete native render corpus' );
check( $report['persisted_render_variants'] > 0 && $report['queues_empty'], 'Native source persisted and jobs drained' );
if ( getenv( 'WD_FULLSTACK_OUTPUT' ) ) {
	file_put_contents( getenv( 'WD_FULLSTACK_OUTPUT' ), json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
}
echo "OK: complete native render corpus, source persistence, projections and cache without SMW or SRF\n";
