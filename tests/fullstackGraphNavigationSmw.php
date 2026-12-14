<?php

/**
 * Real native renderer, MariaDB and SMW on one disposable wiki.
 * Only synthetic titles, deliberately divergent legacy navigation and
 * a fixture-only seal. Never load a live wiki or publish real authority.
 */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected fr/en and disposable MariaDB' );
}
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_CREATION_CACHE', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
$childName = 'WD coexistence child';
$nativeRoot = 'WD coexistence native root';
$legacyRoot = 'WD coexistence legacy only';
$review = [
	'language' => $language, 'campaign_id' => str_repeat( 'a', 32 ),
	'pilot_titles' => [ 'WD_coexistence_child' ],
	'database_sha256' => str_repeat( 'b', 64 ), 'capture_sha256' => str_repeat( 'c', 64 ),
	'producer_runtime_sha256' => str_repeat( 'd', 64 ), 'deployment_sha256' => str_repeat( 'e', 64 ),
	'review_sha256' => str_repeat( 'f', 64 ),
	'schema_sha256' => [
		'wk_argument_graph_change' => str_repeat( '1', 64 ),
		'wk_argument_graph_edge' => str_repeat( '2', 64 ),
		'wk_argument_graph_page' => str_repeat( '3', 64 ),
	],
];
define( 'WD_TEST_GRAPH_SMW_REVIEW', $review );
// Independently construct the synthetic review hash before MediaWiki
// initialization; assert agreement with the real implementation below.
define( 'WD_TEST_GRAPH_SMW_CONTRACT', hash( 'sha256', serialize( [
	'wikidebates-graph-reviewed-navigation-v2', $language, $review['campaign_id'],
	$review['pilot_titles'], $review['database_sha256'], $review['capture_sha256'],
	$review['producer_runtime_sha256'], $review['deployment_sha256'], $review['review_sha256'],
	$review['schema_sha256']['wk_argument_graph_change'],
	$review['schema_sha256']['wk_argument_graph_edge'],
	$review['schema_sha256']['wk_argument_graph_page'],
] ) ) );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Search\MetadataIndex;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

same( '7.4.1', SMW_VERSION, 'Pinned real SMW release' );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
same( 'mysql', $db->getType(), 'Disposable MariaDB' );
$store = ServicesFactory::getInstance()->getStore();
check( $store instanceof \SMW\SQLStore\SQLStore && $store->setup( false ), 'Disposable SMW SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile() )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW setup complete' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/mysql/bibliography.sql' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/mysql/page-metadata.sql' );
check( MetadataIndex::available( $db ), 'Native metadata index installed on the same disposable wiki' );
$fsUser = User::newSystemUser( 'WD coexistence fixture', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$contract = GraphNavigationReview::contract( $review, $language );
same( WD_TEST_GRAPH_SMW_CONTRACT, $contract, 'Synthetic descriptor agrees with actual review hash' );
same( $contract, $services->getMainConfig()->get( GraphNavigationCache::PILOT_CONTRACT ),
	'Actual main configuration selects the synthetic contract' );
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
$wrap = static fn ( string $body ): string => '<noinclude>Fixture</noinclude><includeonly>' . $body . '</includeonly>';
$argumentTemplate = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$debateTemplate = Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] );
$proRole = array_key_first( $config['types'] );
$proParam = $config['types'][$proRole]['parameter'];
$proTemplate = $config['types'][$proRole]['template'];
$keywordsParam = $language === 'fr' ? 'mots-clés' : 'keywords';
fsSave( $argumentTemplate->getPrefixedText(),
	$wrap( '{{#argument:render|lang=' . $language . '|keywords={{{' . $keywordsParam . '|}}}' .
		'|dedicated-debate={{{fixture-dedicated-debate|}}}' .
		'|justifications={{{justifications|}}}|objections={{{objections|}}}}}' ) );
fsSave( $debateTemplate->getPrefixedText(),
	$wrap( '{{#debate:render|lang=' . $language . '|topic=Fixture|pro-arguments={{{' . $proParam . '|}}}}}' ) );
$childModel = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $map ) {
	fsSave( Title::makeTitle( NS_TEMPLATE, $map['template'] )->getPrefixedText(), $childModel );
}
// One real debate-parent relation; one deliberately non-native parent
// supplied only by SMW. A differing display is essential to the test.
fsSave( $nativeRoot, '{{' . $config['debateTemplate'] . '|' . $proParam .
	'={{' . $proTemplate . '|page=' . $childName . '}}}}' );
fsSave( $legacyRoot, '{{#set:' . $prop( 'arg_pro' ) . '=' . $childName . '|' .
	$prop( 'breadcrumb' ) . '=' . $legacyRoot . '}}' );
$source = '{{' . $config['argumentTemplate'] . '|' . $keywordsParam . '=Coexistence before}}';
fsFlush();
fsSave( $childName, $source );
fsFlush();
$child = Title::newFromText( $childName );
$revision = $services->getRevisionLookup()->getRevisionByTitle( $child );
check( $revision !== null && $revision->getId() > 0, 'Actual child revision' );
$context = RequestContext::getMain();
$context->setTitle( $child );
$context->setUser( $services->getUserFactory()->newAnonymous() );
$context->setRequest( new FauxRequest() );
$render = static function ( string $reason ) use ( $services, $child, $revision, $source ): ParserOutput {
	$options = ParserOptions::newFromAnon();
	$options->setRenderReason( $reason );
	return $services->getParserFactory()->create()->parse( $source, $child, $options, true, true, $revision->getId() );
};
$payload = static function ( ParserOutput $output ): array {
	$data = $output->getExtensionData( \SMW\ParserData::DATA_ID );
	check( $data instanceof \SMW\SemanticData, 'Real SMW parser output payload' );
	return fsSnapshot( $data );
};
$shows = static fn ( ParserOutput $output, string $title ): bool =>
	str_contains( $output->getText(), $title ) ||
	str_contains( $output->getText(), str_replace( ' ', '_', $title ) );
$legacy = $render( 'page-view' );
same( null, $legacy->getExtensionData( GraphNavigationCache::DATA_KEY ), 'No seal: ordinary SMW path' );
check( $shows( $legacy, $nativeRoot ) && $shows( $legacy, $legacyRoot ), 'Legacy HTML includes both parents' );
$legacyPayload = $payload( $legacy );
fsAssertNoRetiredMetadata( $legacyPayload, 'legacy parser payload' );
$parentKey = str_replace( ' ', '_', $prop( 'parent_debate' ) );
$breadcrumbKey = str_replace( ' ', '_', $prop( 'breadcrumb' ) );
check( count( $legacyPayload['properties'][$parentKey] ?? [] ) === 2, 'Nonvacuous divergent legacy parent payload' );
check( count( $legacyPayload['properties'][$breadcrumbKey] ?? [] ) === 2, 'Both legacy chains retained' );
fsFlush();
$storedBefore = fsStored( $childName );
fsAssertNoRetiredMetadata( $storedBefore, 'stored before pilot' );
$keywordRows = static fn (): array => $db->newSelectQueryBuilder()
	->select( 'm.wpm_value' )->from( MetadataIndex::TABLE, 'm' )
	->join( 'page', 'p', 'p.page_id=m.wpm_page AND p.page_latest=m.wpm_revision' )
	->where( [ 'm.wpm_page' => $child->getArticleID(), 'm.wpm_field' => MetadataIndex::FIELDS['keywords'],
		'm.wpm_version' => MetadataIndex::VERSION ] )->orderBy( 'm.wpm_value' )->caller( __METHOD__ )->fetchFieldValues();
same( [ 'Coexistence before' ], $keywordRows(), 'Current saved keyword belongs to the native index' );
same( $legacyPayload['properties'][$parentKey], $storedBefore['properties'][$parentKey] ?? [],
	'Actual saved child has both legacy parents' );
$commit();

// The whole synthetic main-namespace inventory is tiny. Stage current
// real projections, not invented edge rows. Keep this seal fixture-only.
$owner = new GraphInstallation( $db, $review['campaign_id'] );
$owner->acquire();
try {
	$owner->configure();
	$owner->install();
	$ids = GraphInventory::nextIds( $db, true, 0, GraphInventory::upperBound( $db, true ), 50 );
	same( 3, count( $ids ), 'Exactly the three synthetic main-namespace sources' );
	$commit();
	foreach ( $ids as $id ) {
		$prepared = GraphStore::preparePage( $id, false, true );
		check( GraphStore::actionable( $prepared ), 'Actual current private projection: ' . $prepared['status'] );
		$commit();
		check( in_array( GraphStore::applyPrepared( $prepared ), [ 'staged', 'unchanged-edges' ], true ),
			'Real projection staged' );
		$commit();
	}
	same( [], Journal::pending( $db ), 'Clean disposable journal' );
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, time() + 120, time() ), 'Fixture-only reviewed-domain seal' );
	$commit();
	$native = $render( 'page-view' );
	check( is_array( $native->getExtensionData( GraphNavigationCache::DATA_KEY ) ),
		'The actual template/parser/renderer selected the SQL reader' );
	same( 0, $native->getCacheExpiry(), 'Native page-view output never enters shared parser cache' );
	check( $shows( $native, $nativeRoot ) && !$shows( $native, $legacyRoot ),
		'SQL HTML uses only the actual native parent' );
	same( $legacyPayload, $payload( $native ), 'Complete real SMW property payload unchanged despite native divergence' );
	fsFlush();
	same( $storedBefore, fsStored( $childName ), 'Actual SMW store unchanged after native view and deferred jobs' );
	$commit();

	$links = $render( 'LinksUpdate' );
	same( null, $links->getExtensionData( GraphNavigationCache::DATA_KEY ), 'LinksUpdate render never selects SQL' );
	same( $legacyPayload, $payload( $links ), 'LinksUpdate keeps legacy semantic data' );
	fsFlush();
	same( $storedBefore, fsStored( $childName ), 'Legacy render and deferred updates preserve store' );

	// A real saved revision goes through ordinary LinksUpdate and SMW
	// deferred persistence. Edit both a retired keyword and an ordinary
	// remaining renderer-written Page relation. The keyword must update
	// only in the native metadata index, not reappear in SMW.
	$context->setUser( $fsUser );
	$edited = substr( str_replace( 'Coexistence before', 'Coexistence after', $source ), 0, -2 ) .
		'|fixture-dedicated-debate=' . $nativeRoot . '}}';
	fsSave( $childName, $edited );
	fsFlush();
	$storedAfter = fsStored( $childName );
	$detailedKey = str_replace( ' ', '_', $prop( 'detailed_debate' ) );
	same( $storedBefore['properties'][$parentKey], $storedAfter['properties'][$parentKey] ?? [],
		'Real saved revision preserves legacy parents' );
	same( $storedBefore['properties'][$breadcrumbKey], $storedAfter['properties'][$breadcrumbKey] ?? [],
		'Real saved revision preserves legacy breadcrumbs' );
	fsAssertNoRetiredMetadata( $storedAfter, 'stored after pilot and real save' );
	same( [], $storedBefore['properties'][$detailedKey] ?? [], 'No initial detailed debate' );
	same( [ [ 9, str_replace( ' ', '_', $nativeRoot ) . '#0##' ] ],
		$storedAfter['properties'][$detailedKey] ?? [], 'Real remaining SMW relation persists after the pilot view' );
	same( [ 'Coexistence after' ], $keywordRows(), 'Real saved keyword advances in the native metadata index' );
	$commit();
	check( !Journal::matchesFence( $db, $contract, time() ), 'Real captured save closes the fixture seal' );
	$commit();
} finally {
	// Test harness destroys the entire random disposable database.
	$owner->release();
}
echo "OK: $language real native navigation, divergent SMW payload isolation, deferred persistence and edit fallback\n";
