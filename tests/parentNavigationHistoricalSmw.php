<?php

/** Historical SMW comparator: same synthetic parent/child, real SQL, fresh parser. */
$language = $argv[1] ?? '';
$historical = getenv( 'WD_HISTORICAL_CORE' );
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ||
	!$historical || !is_file( $historical . '/tests/fullstackSupport.php' ) ) {
	throw new RuntimeException( 'Expected pinned historical Core and isolated FR/EN MariaDB' );
}
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_CREATION_CACHE', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
require $historical . '/tests/mediawikiEnvironment.php';
require $historical . '/tests/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

same( '7.4.1', SMW_VERSION, 'Pinned real historical SMW' );
$services = MediaWikiServices::getInstance();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
same( 'mysql', $db->getType(), 'Disposable MariaDB' );
$store = ServicesFactory::getInstance()->getStore();
check( $store instanceof \SMW\SQLStore\SQLStore && $store->setup( false ), 'Actual disposable SMW SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile() )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW setup complete' );
$db->sourceFile( $historical . '/sql/mysql/bibliography.sql' );
$db->sourceFile( $historical . '/sql/mysql/page-metadata.sql' );
$fsUser = User::newSystemUser( 'WD historical comparator', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
$i18n = I18n::bundled();
$prop = static fn ( string $name ): string => $i18n->message( 'Argument.props', $language, $name );
foreach ( [
	'arg_pro' => 'Page', 'arg_con' => 'Page', 'justif' => 'Page', 'obj' => 'Page',
	'parent_debate' => 'Page', 'parent_argument' => 'Page', 'breadcrumb' => 'Text', 'keyword' => 'Text',
	'detailed_debate' => 'Page',
] as $key => $type ) {
	fsSave( Title::makeTitle( SMW_NS_PROPERTY, $prop( $key ) )->getPrefixedText(), '[[Has type::' . $type . ']]' );
}
$config = AutoParentLink::supportedConfig( $language );
$wrap = static fn ( string $body ): string => '<noinclude>Fixture documentation</noinclude><includeonly>' .
	$body . '</includeonly>';
fsSave( Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] )->getPrefixedText(),
	$wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' ) );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
fsSave( Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] )->getPrefixedText(),
	$wrap( '{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' ) );
$childModel = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	fsSave( Title::makeTitle( NS_TEMPLATE, $type['template'] )->getPrefixedText(), $childModel );
}
$public = null;
if ( getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' ) {
	require_once __DIR__ . '/argumentGraphMatchedCorpus.php';
	$public = wdMatchedPublicCorpus( $language );
	if ( $public !== null ) {
		// NameTableStore normally creates missing tag IDs on a separate
		// autocommit connection. Prime the three native redirect tags before
		// PageUpdater starts its edit transaction (MariaDB 1020 otherwise).
		// Keep the normal tag/count logic and exact content in both engines.
		foreach ( [ 'mw-new-redirect', 'mw-removed-redirect', 'mw-changed-redirect-target' ] as $tag ) {
			check( $services->getChangeTagDefStore()->acquireId( $tag ) > 0, 'Native redirect tag registered' );
		}
		fsFlush();
		foreach ( $public['models'] as $name => $text ) {
			fsSave( $name, $text );
			$current = $services->getRevisionLookup()->getRevisionByTitle( Title::newFromText( $name ) );
			same( $text, $current->getContent( \MediaWiki\Revision\SlotRecord::MAIN )->getText(),
				'Same exact public model saved in historical engine' );
			fsFlush();
		}
	}
}
$childName = 'WD reviewed independent child';
$parentName = 'WD reviewed independent parent';
$source = '{{Argument}}';
fsSave( $childName, $source );
fsSave( $parentName, '{{Argument|justifications={{Justification|page=' . $childName . '}}}}' );
fsFlush();
fsSave( $parentName, '{{Argument|justifications={{Justification|page=' . $childName . '}}|text=Semantic cache body edit}}' );
fsFlush();

// Match the existing real native lifecycle graph before its final
// removal scenario: debate -> source -> child -> descendant.
$leafName = 'WD reviewed lifecycle descendant';
$middleName = 'WD reviewed lifecycle child';
$sourceName = 'WD reviewed lifecycle source';
$rootName = 'WD reviewed lifecycle debate';
fsSave( $leafName, '{{Argument}}' );
fsSave( $middleName, '{{Argument|justifications={{Justification|page=' . $leafName . '}}}}' );
fsSave( $sourceName, '{{Argument|justifications={{Justification|page=' . $middleName . '}}}}' );
$role = $config['types'][$language === 'fr' ? 'Argument pour' : 'Pro argument'];
fsSave( $rootName, '{{' . $config['debateTemplate'] . '|' . $role['parameter'] . '={{' .
	$role['template'] . '|page=' . $sourceName . '}}}}' );
fsFlush();
// The archived SMW semantics materialize inherited debate membership on
// descendants. The normal direct-save job flush alone did not produce the
// root breadcrumb in the first matched experiment. Reuse its actual
// targeted write-path refresh in topological order (outside ANY timer),
// with real commit boundaries, rather than fabricate properties or time
// an incomplete response. The HTTP comparison still fails if the
// historical view does not show both the direct parent and debate.
foreach ( [ $rootName, $sourceName, $middleName, $leafName ] as $name ) {
	$refreshTitle = Title::newFromText( $name );
	\MediaWiki\Extension\Wikidebates\ArgumentSemanticRefresh::update( $refreshTitle );
	fsFlush();
	\MediaWiki\Extension\Wikidebates\ArgumentRelationRefresh::invalidate( $refreshTitle );
	fsFlush();
}

$title = Title::newFromText( $childName );
$revision = $services->getRevisionLookup()->getRevisionByTitle( $title );
check( $revision !== null && $revision->getId() > 0, 'Actual child revision' );
$context = RequestContext::getMain();
$context->setTitle( $title );
$context->setUser( $services->getUserFactory()->newAnonymous() );
$context->setRequest( new FauxRequest() );
$render = static function () use ( $services, $title, $revision, $source ) {
	$options = ParserOptions::newFromAnon();
	$options->setRenderReason( 'page-view' );
	return $services->getParserFactory()->create()->parse( $source, $title, $options, true, true, $revision->getId() );
};
$verify = static function ( $output ) use ( $parentName, $prop ): void {
	same( null, $output->getExtensionData( GraphNavigationCache::DATA_KEY ), 'No native review: historical SMW path' );
	$html = $output->getText();
	check( str_contains( $html, $parentName ) || str_contains( $html, str_replace( ' ', '_', $parentName ) ),
		'Measured output displays the same parent' );
	$data = $output->getExtensionData( \SMW\ParserData::DATA_ID );
	check( $data instanceof \SMW\SemanticData, 'Real SMW parser payload' );
	$key = str_replace( ' ', '_', $prop( 'parent_argument' ) );
	$parents = fsSnapshot( $data )['properties'][$key] ?? [];
	same( 1, count( $parents ), 'Exactly one SMW parent' );
	check( str_contains( $parents[0][1], str_replace( ' ', '_', $parentName ) ) ||
		str_contains( $parents[0][1], $parentName ), 'Same exact semantic parent' );
};
$verify( $render() );
$samples = [];
$cacheable = true;
for ( $i = 0; $i < 9; $i++ ) {
	$start = hrtime( true );
	$output = $render();
	$samples[] = ( hrtime( true ) - $start ) / 1e6;
	$verify( $output );
	$cacheable = $cacheable && $output->isCacheable();
}
sort( $samples, SORT_NUMERIC );
echo 'WD_GRAPH_SMW_MATCHED_PARSER_TIMINGS=' . json_encode( [
	'language' => $language, 'smw' => SMW_VERSION, 'mediawiki' => $GLOBALS['wgVersion'] ?? 'unknown',
	'parser_render' => [ 'median_ms' => $samples[4], 'max_ms' => $samples[8], 'n' => count( $samples ) ],
	'cacheable' => $cacheable,
], JSON_THROW_ON_ERROR ) . "\n";

if ( getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' ) {
	require_once __DIR__ . '/argumentGraphMatchedCorpus.php';
	$stress = wdMatchedCorpusStress( $language, $config );
	foreach ( $stress['pages'] as $name => $text ) {
		fsSave( $name, $text );
	}
	fsFlush();
	// Refresh each branch root-to-leaf, outside measurement, through the
	// same real historical write path as the transitive comparison above.
	foreach ( array_reverse( array_keys( $stress['pages'] ) ) as $name ) {
		$refreshTitle = Title::newFromText( $name );
		\MediaWiki\Extension\Wikidebates\ArgumentSemanticRefresh::update( $refreshTitle );
		fsFlush();
		\MediaWiki\Extension\Wikidebates\ArgumentRelationRefresh::invalidate( $refreshTitle );
		fsFlush();
	}
	if ( $public !== null ) {
		foreach ( $public['articles'] as $name => $text ) {
			fsSave( $name, $text );
			$current = $services->getRevisionLookup()->getRevisionByTitle( Title::newFromText( $name ) );
			same( $text, $current->getContent( \MediaWiki\Revision\SlotRecord::MAIN )->getText(),
				'Same exact public source saved in historical engine' );
			fsFlush();
		}
		foreach ( array_reverse( array_keys( $public['articles'] ) ) as $name ) {
			$refreshTitle = Title::newFromText( $name );
			\MediaWiki\Extension\Wikidebates\ArgumentSemanticRefresh::update( $refreshTitle );
			fsFlush();
			\MediaWiki\Extension\Wikidebates\ArgumentRelationRefresh::invalidate( $refreshTitle );
			fsFlush();
		}
	}
	require __DIR__ . '/argumentGraphHttpLab.php';
	$lab = new WDGraphHttpLab( $temporary, MW_INSTALL_PATH, $testSocket, $testDatabase,
		$language, [], $title->getDBkey(), null, $historical );
	try {
		$lab->benchmarkCompletePage( $childName, $parentName, 'historical-smw' );
		$lab->benchmarkCompletePage( $leafName, [ $middleName, $rootName ], 'historical-smw', 'transitive' );
		$lab->benchmarkCompletePage( $stress['leaf'], $stress['required'], 'historical-smw', 'stress',
			$stress['excluded'] );
		if ( $public !== null ) {
			$publicTitle = Title::newFromText( $public['leaf'] );
			$publicRevision = $services->getRevisionLookup()->getRevisionByTitle( $publicTitle );
			$options = ParserOptions::newFromAnon();
			$options->setRenderReason( 'page-view' );
			$output = $services->getParserFactory()->create()->parse( $public['articles'][$public['leaf']],
				$publicTitle, $options, true, true, $publicRevision->getId() );
			$data = $output->getExtensionData( \SMW\ParserData::DATA_ID );
			check( $data instanceof \SMW\SemanticData, 'Real historical public semantic data' );
			$roots = fsSnapshot( $data )['properties'][str_replace( ' ', '_', $prop( 'parent_debate' ) )] ?? [];
			same( 1, count( $roots ), 'Exact historical public debate membership' );
			check( str_contains( str_replace( '_', ' ', $roots[0][1] ), $public['root'] ),
				'Historical semantic parent is the same public debate' );
			echo 'WD_GRAPH_MATCHED_PUBLIC_SMW_TOPOLOGY=PASS ' . $language . "\n";
			$lab->benchmarkCompletePage( $public['leaf'], $public['root'], 'historical-smw', 'public' );
		}
	} finally { $lab->close(); }
}
