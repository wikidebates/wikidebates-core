<?php

/** Real owned MariaDB installation, actual scoped producer, parser and API. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected isolated FR/EN MariaDB fixture' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
define( 'WD_TEST_CREATION_CACHE', true );
define( 'WD_TEST_GRAPH_RENDER_CACHE', true );
define( 'WD_TEST_GRAPH_SEMANTIC_CACHE', true );
define( 'WD_TEST_GRAPH_RESTRICTED_IDENTITY', true );
define( 'WD_TEST_MIGRATION_RC_DIAGNOSTICS', true );
$httpEnabled = getenv( 'WD_TEST_SCOPED_HTTP' ) === '1';
if ( $httpEnabled ) {
	define( 'WD_TEST_GRAPH_PANEL_SKIN', true );
}
$token = str_repeat( 'd', 32 );
$review = [
	'language' => $language, 'campaign_id' => $token,
	'database_sha256' => str_repeat( 'b', 64 ), 'capture_sha256' => str_repeat( 'c', 64 ),
	'producer_runtime_sha256' => str_repeat( 'd', 64 ), 'maintenance_runtime_sha256' => str_repeat( 'e', 64 ),
	'review_sha256' => str_repeat( 'f', 64 ), 'web_deployment_sha256' => str_repeat( 'a', 64 ),
	'reader_review_sha256' => str_repeat( '9', 64 ),
	'schema_sha256' => [
		'wk_argument_graph_change' => str_repeat( '1', 64 ),
		'wk_argument_graph_edge' => str_repeat( '2', 64 ),
		'wk_argument_graph_page' => str_repeat( '3', 64 ),
	],
];
define( 'WD_TEST_GRAPH_READ_REVIEW', $review );
$base = hash( 'sha256', serialize( [
	'wikidebates-graph-reviewed-maintenance-v1', $language, $token,
	$review['database_sha256'], $review['capture_sha256'], $review['producer_runtime_sha256'],
	$review['maintenance_runtime_sha256'], $review['review_sha256'], ...array_values( $review['schema_sha256'] ),
] ) );
define( 'WD_TEST_GRAPH_SCOPED_CONTRACT', hash( 'sha256', serialize( [
	'wikidebates-graph-reviewed-read-v1', $base, $review['web_deployment_sha256'], $review['reader_review_sha256'],
] ) ) );
require __DIR__ . '/mediawikiEnvironment.php';
if ( $httpEnabled ) {
	require __DIR__ . '/argumentGraphHttpLab.php';
}
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyObservationInstallation.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphNavigationImpact.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphCheckpointAssessment.php';
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphCheckpointCycle.php';

use MediaWiki\Api\ApiMain;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

check( $testSocket && preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $testDatabase ),
	'Only disposable isolated database allowed' );
checkIsolatedSocket( $testSocket );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$direct = $db->query( 'SELECT TABLE_ID FROM information_schema.INNODB_SYS_TABLES LIMIT 1',
	__METHOD__, IDatabase::QUERY_SILENCE_ERRORS );
same( false, $direct, 'Actual MediaWiki account has no direct PROCESS access' );
same( 1227, (int)$db->lastErrno(), 'Actual production refusal reproduced' );
$contract = GraphReadReview::configuredContract( $language );
same( WD_TEST_GRAPH_SCOPED_CONTRACT, $contract, 'Exact synthetic reviewed reader domain' );
check( Publication::enabledForContract( $contract ), 'Explicit scoped test review configured' );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
// The disposable installer has never seen these built-in change tags.
// MediaWiki 1.43 allocates first-use tag IDs on a separate autocommit
// connection; MariaDB snapshot isolation can then reject the count update
// in the native RecentChanges transaction (1020). Initialize the native
// definitions before the fixture edits, as on an already-used wiki.
// Keep automatic tagging and the exact native RecentChanges assertion on.
$commit();
foreach ( [ 'mw-new-redirect', 'mw-manual-revert' ] as $nativeTag ) {
	check( $services->getChangeTagDefStore()->acquireId( $nativeTag ) > 0, 'Native fixture tag definition exists' );
}
$commit();
$user = User::newSystemUser( 'WD reviewed scope fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$services->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
$context = RequestContext::getMain();
$context->setUser( $user );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph reviewed scope fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	$flush();
	return $revision;
};
$cold = static function ( int $id ) use ( $services, $commit ): void {
	$page = $services->getPageStore()->getPageById( $id, IDBAccessObject::READ_LATEST );
	$services->getParserCache()->deleteOptionsKey( $page );
	$commit();
};
$config = AutoParentLink::supportedConfig( $language );
$public = null;
if ( getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' ) {
	require_once __DIR__ . '/argumentGraphMatchedCorpus.php';
	$public = wdMatchedPublicCorpus( $language );
}
$wrap = static fn ( string $body ): string => '<noinclude>Fixture documentation</noinclude><includeonly>' .
	$body . '</includeonly>';
$save( Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] ),
	$wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}|summary={{{summary|}}}}}' ) );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
$save( Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] ),
	$wrap( '{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' ) );
$childModel = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $type['template'] ) ), $childModel );
}
$publicRevisions = [];
if ( $public !== null ) {
	// Exact public models supersede the minimal models only in the matched
	// comparison. Ordinary regression jobs keep their existing fixtures.
	foreach ( $public['models'] as $name => $source ) {
		$modelTitle = Title::newFromText( $name );
		$modelRevision = $save( $modelTitle, $source );
		same( $source, $modelRevision->getContent( SlotRecord::MAIN )->getText(), 'Exact public model saved' );
		if ( $modelTitle->inNamespace( NS_MAIN ) ) { $publicRevisions[] = $modelRevision; }
	}
}
$childTitle = Title::newFromText( 'WD reviewed affected child' );
$parentTitle = Title::newFromText( 'WD reviewed affected parent' );
$rootTitle = Title::newFromText( 'WD reviewed ancestor' );
$independentTitle = Title::newFromText( 'WD reviewed independent child' );
$independentParentTitle = Title::newFromText( 'WD reviewed independent parent' );
$child = $save( $childTitle, '{{Argument}}' );
// Observe the output that MediaWiki already built for LinksUpdate. Unlike
// MultiContentSave, RevisionDataUpdates is passed the assigned revision ID.
// This is an experiment only: the web must not gain publication authority.
$observeCommittedProjection = static function ( Title $title, string $text ) use ( $services, $save ): array {
	$hooks = $services->getHookContainer();
	$parses = 0;
	$observations = [];
	$parseHook = $hooks->scopedRegister( 'ParserAfterParse', static function () use ( &$parses ): void {
		$parses++;
	} );
	$revisionHook = $hooks->scopedRegister( 'RevisionDataUpdates', static function (
		$actualTitle, $rendered, &$updates
	) use ( $title, &$observations, &$parses ): void {
		if ( !$actualTitle->equals( $title ) ) {
			return;
		}
		$revision = $rendered->getRevision();
		$links = array_values( array_filter( $updates, static fn ( $update ): bool =>
			$update instanceof \MediaWiki\Deferred\LinksUpdate\LinksUpdate ) );
		same( 1, count( $links ), 'Native revision data update has its existing LinksUpdate' );
		$output = $links[0]->getParserOutput();
		$before = $parses;
		// Metadata access is sufficient; do not request HTML or force a parse.
		check( $output === $rendered->getRevisionParserOutput( [ 'generate-html' => false ] ),
			'Existing native LinksUpdate and rendered revision share the exact ParserOutput' );
		same( $before, $parses, 'Reusing existing native output triggers no additional parse' );
		$observations[] = [
			'page' => $revision->getPageId(), 'revision' => $revision->getId(),
			'cache_revision' => $output->getCacheRevisionId(),
			'projection' => \MediaWiki\Extension\DebatePHP\ArgumentMapProjection::inspectOutput( $output ),
		];
	} );
	try {
		$saved = $save( $title, $text );
	} finally {
		$revisionHook = $parseHook = null;
	}
	$matching = array_values( array_filter( $observations, static fn ( array $entry ): bool =>
		$entry['page'] === $saved->getPageId() && $entry['revision'] === $saved->getId() ) );
	check( $matching !== [], 'Native data update has the exact assigned page and revision identity' );
	$projection = $matching[0]['projection'];
	foreach ( $matching as $entry ) {
		same( $projection, $entry['projection'], 'Exact saved revision has consistent observed projection' );
	}
	// The separate private reconstruction is only a comparator here. It
	// remains mandatory for publication; ordinary output has no fetch trace.
	$content = $saved->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
	check( $content instanceof WikitextContent, 'Exact committed source available for private comparison' );
	$options = ParserOptions::newFromAnon();
	$private = \MediaWiki\Extension\DebatePHP\ArgumentMapProjection::parse(
		$content->getText(), $title, $saved->getId(), $options );
	return [
		'revision' => $saved, 'native' => $projection,
		'private' => \MediaWiki\Extension\DebatePHP\ArgumentMapProjection::inspectOutput( $private ),
		'cache_revision_matches' => $matching[0]['cache_revision'] === $saved->getId(),
	];
};
$parentSource = '{{Argument|justifications={{Justification|page=WD reviewed affected child}}}}';
$createdProjection = $observeCommittedProjection( $parentTitle, $parentSource );
same( 'candidate', $createdProjection['native']['status'], 'Ordinary native create projection available' );
same( $createdProjection['private'], $createdProjection['native'], 'Native create agrees with independent parse' );
$bodyProjection = $observeCommittedProjection( $parentTitle,
	str_replace( '{{Argument|', '{{Argument|text=Body only committed projection|', $parentSource ) );
same( $createdProjection['native'], $bodyProjection['native'], 'A body-only edit preserves native relations' );
same( $bodyProjection['private'], $bodyProjection['native'], 'Native body edit agrees with private parse' );
// A relation may depend on the assigned revision ID. Compare actual
// committed output rather than assuming that a pre-save render is reusable.
$dynamicProjection = $observeCommittedProjection( $parentTitle,
	'{{Argument|justifications={{Justification|page=WD reviewed revision {{REVISIONID}}}}}}' );
same( 'candidate', $dynamicProjection['private']['status'], 'Private dynamic comparison evaluated' );
// Repeated identical wrappers can be collapsed by ordinary template
// expansion caching. Never upgrade the ordinary output to a proof of
// absence of multiple native calls without the independent witness.
$repeatedProjection = $observeCommittedProjection( $parentTitle, '{{Argument}}{{Argument}}' );
same( 'multiple-native-calls', $repeatedProjection['private']['status'],
	'Independent compare detects repeated native invocations' );
$restoredProjection = $observeCommittedProjection( $parentTitle, $parentSource );
same( $createdProjection['native'], $restoredProjection['native'], 'Original native relation restored' );
same( $restoredProjection['private'], $restoredProjection['native'], 'Restored native output agrees' );
$parent = $restoredProjection['revision'];
echo 'WD_GRAPH_COMMITTED_PROJECTION=' . json_encode( [
	'language' => $language, 'create' => $createdProjection['native']['status'],
	'body_only_same' => true, 'restored_same' => true, 'extra_parse_on_access' => 0,
	'dynamic_native' => $dynamicProjection['native']['status'],
	'dynamic_private' => $dynamicProjection['private']['status'],
	'dynamic_agrees' => $dynamicProjection['native'] === $dynamicProjection['private'],
	'repeated_native' => $repeatedProjection['native']['status'],
	'repeated_private' => $repeatedProjection['private']['status'],
	'cache_revision_matches' => $bodyProjection['cache_revision_matches'],
], JSON_THROW_ON_ERROR ) . "\n";
$root = $save( $rootTitle, '{{Argument|justifications={{Justification|page=WD reviewed affected parent}}}}' );
$independent = $save( $independentTitle, '{{Argument}}' );
$independentParent = $save( $independentParentTitle,
	'{{Argument|justifications={{Justification|page=WD reviewed independent child}}}}' );
$redirectChildTitle = Title::newFromText( 'WD reviewed redirect child' );
$redirectSourceTitle = Title::newFromText( 'WD reviewed redirect source' );
$missingChildTitle = Title::newFromText( 'WD reviewed missing child' );
$missingSourceTitle = Title::newFromText( 'WD reviewed missing source' );
$redirectChild = $save( $redirectChildTitle, '{{Argument}}' );
$redirectSource = $save( $redirectSourceTitle,
	'{{Argument|justifications={{Justification|page=WD reviewed redirect child}}}}' );
$missingChild = $save( $missingChildTitle, '{{Argument}}' );
$missingSource = $save( $missingSourceTitle,
	'{{Argument|justifications={{Justification|page=WD reviewed missing child}}}}' );
$historyOldChild = $save( Title::newFromText( 'WD reviewed history old child' ), '{{Argument}}' );
$historyNewChild = $save( Title::newFromText( 'WD reviewed history new child' ), '{{Argument}}' );
$historySourceTitle = Title::newFromText( 'WD reviewed history source' );
$historyDestinationTitle = Title::newFromText( 'WD reviewed history destination' );
$import = static function ( Title $title, string $timestamp, string $text )
	use ( $services, $user, $commit ): RevisionRecord {
	$revision = new WikiRevision();
	$revision->setTitle( $title );
	$revision->setTimestamp( $timestamp );
	$revision->setUsername( $user->getName() );
	$revision->setComment( 'Graph history recovery fixture' );
	$revision->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	check( $services->getWikiRevisionOldRevisionImporterNoUpdates()->import( $revision ), 'Actual fixture import' );
	$commit();
	$current = $services->getRevisionLookup()->getRevisionByTitle(
		Title::makeTitle( $title->getNamespace(), $title->getDBkey() ), 0, IDBAccessObject::READ_LATEST
	);
	check( $current instanceof RevisionRecord, 'Imported current revision exists' );
	return $current;
};
$historyFirst = $import( $historySourceTitle, '20010101000000', '{{Argument|text=Earlier historical text}}' );
$historyLatest = $import( $historySourceTitle, '20010103000000',
	'{{Argument|justifications={{Justification|page=WD reviewed history old child}}}}' );
$historyDestination = $import( $historyDestinationTitle, '20010102000000', '{{Argument|text=Destination retained}}' );
same( $historyFirst->getPageId(), $historyLatest->getPageId(), 'Historical and current source share page' );
check( $historyFirst->getId() !== $historyLatest->getId(), 'Historical source is not current' );

// Separate connected native lifecycle: debate -> deleted/restored
// argument -> surviving child -> surviving descendant.
$lifecycleSourceTitle = Title::newFromText( 'WD reviewed lifecycle source' );
$lifecycleChildTitle = Title::newFromText( 'WD reviewed lifecycle child' );
$lifecycleLeafTitle = Title::newFromText( 'WD reviewed lifecycle descendant' );
$lifecycleRootTitle = Title::newFromText( 'WD reviewed lifecycle debate' );
$lifecycleLeaf = $save( $lifecycleLeafTitle, '{{Argument}}' );
$lifecycleChild = $save( $lifecycleChildTitle,
	'{{Argument|justifications={{Justification|page=' . $lifecycleLeafTitle->getPrefixedText() . '}}}}' );
$lifecycleText = '{{Argument|justifications={{Justification|page=' . $lifecycleChildTitle->getPrefixedText() . '}}}}';
$lifecycleSource = $save( $lifecycleSourceTitle, $lifecycleText );
$lifecyclePro = $config['types'][$language === 'fr' ? 'Argument pour' : 'Pro argument'];
$lifecycleRoot = $save( $lifecycleRootTitle,
	'{{' . $config['debateTemplate'] . '|' . $lifecyclePro['parameter'] . '={{' .
	$lifecyclePro['template'] . '|page=' . $lifecycleSourceTitle->getPrefixedText() . '}}}}' );

// The matched comparison alone adds an anonymized compound stress profile
// based on historical topology quantiles, not copied page text or titles.
$stressRevisions = [];
$stress = null;
if ( getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' ) {
	require_once __DIR__ . '/argumentGraphMatchedCorpus.php';
	$stress = wdMatchedCorpusStress( $language, $config );
	foreach ( $stress['pages'] as $name => $text ) {
		$stressRevisions[] = $save( Title::newFromText( $name ), $text );
	}
}

if ( $public !== null ) {
	foreach ( $public['articles'] as $name => $source ) {
		$revision = $save( Title::newFromText( $name ), $source );
		same( $source, $revision->getContent( SlotRecord::MAIN )->getText(), 'Exact public source saved' );
		$publicRevisions[] = $revision;
	}
}
$moveChildTitle = Title::newFromText( 'WD reviewed move child' );
$moveSourceTitle = Title::newFromText( 'WD reviewed move source' );
$moveParentTitle = Title::newFromText( 'WD reviewed move parent' );
$moveDestination = Title::newFromText( 'WD reviewed moved argument' );
$moveChild = $save( $moveChildTitle, '{{Argument}}' );
$moveSource = $save( $moveSourceTitle, '{{Argument|justifications={{Justification|page=WD reviewed move child}}}}' );
$moveParent = $save( $moveParentTitle, '{{Argument|justifications={{Justification|page=WD reviewed move source}}}}' );
same( 'compatible-models', GraphLiteralEvidence::inspectModels( $language )['status'], 'Reviewed literal models' );
$commit();
$owner = new GraphInstallation( $db, $token );
$owner->acquire();
$httpLab = null;
$failed = true;
try {
	$owner->configure();
	$installed = $owner->install();
	foreach ( [ $child, $parent, $root, $independent, $independentParent,
		$redirectChild, $redirectSource, $missingChild, $missingSource,
		$moveChild, $moveSource, $moveParent,
		$historyOldChild, $historyNewChild, $historyLatest, $historyDestination,
		$lifecycleLeaf, $lifecycleChild, $lifecycleSource, $lifecycleRoot, ...$stressRevisions, ...$publicRevisions ] as $revision ) {
		$cold( $revision->getPageId() );
		same( 'staged', GraphStore::inspectPage( $revision->getPageId(), true, true )['write'],
			'Seed actual owned graph' );
		$commit();
	}
	same( 'observations-match', GraphStoredAudit::run( $language, 100000, 10, null, true, true )['status'],
		'Independent audit of actual owned graph' );
	$commit();
	$checkpoint = static function () use ( $db, $contract, $commit ): void {
		$epoch = Journal::epoch( $db );
		$commit();
		check( Journal::checkpoint( $db, $epoch, $contract, time() + 300, time() ), 'Fixture reviewed baseline' );
		$commit();
	};
	$checkpoint();
	$observation = new ArgumentGraphDependencyObservationInstallation( $db, $token,
		$installed['database_sha256'], $contract );
	$observation->runLocked( 'install' );
	same( 'unavailable', $observation->runLocked( 'scope-install' )['detail']['status'],
		'No publication storage without installed mutation seal' );
	$observation->runLocked( 'start' );
	for ( $i = 0; $i < 10; $i++ ) {
		$state = $observation->runLocked( 'step', 100 );
		if ( $state['generation_matches_observed'] ) {
			break;
		}
	}
	check( $state['generation_matches_observed'], 'Initial isolated index verified' );
	same( 'installed', $observation->runLocked( 'seal-install' )['detail']['status'], 'Real mutation seal installed' );
	same( 'sealed', $observation->runLocked( 'seal-audit' )['detail']['status'], 'Exact retained rows sealed' );
	$storage = $observation->runLocked( 'scope-install' );
	same( 'installed', $storage['detail']['status'], 'Explicit owned scope storage installed' );
	same( 'owned', $storage['scope_storage'], 'Owned publication inventory' );
	check( !$storage['readers_enabled'], 'Schema alone does not grant reader authority' );
	try {
		$observation->runLocked( 'seal-rollback' );
		throw new LogicException( 'Expected rollback ordering refusal' );
	} catch ( RuntimeException $error ) {
		check( str_contains( $error->getMessage(), 'Remove scoped publication' ), 'Publication removed before seal' );
	}
	$commit();

	// The actual reviewed maintenance report explains a disabled local
	// publication without granting any new authority or changing the graph.
	$beforeDiagnostic = Journal::epoch( $db );
	$commit();
	$diagnosticProgress = null;
	$diagnostic = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
		static fn () => $owner->verifyInstalled( $contract ),
		static function ( string $event, array $data ) use ( &$diagnosticProgress ): void {
			if ( $event === 'maintenance-dependency-observation' ) {
				$diagnosticProgress = $data;
			}
		}, null, $observation );
	same( 'idle', $diagnostic['status'], 'Disabled diagnostic leaves clean maintenance idle' );
	$diagnosticReport = $diagnostic['dependency_observation'];
	same( 'reviewed-renewal-unavailable', $diagnosticReport['scope_initial_activation_reason'],
		'Owned sealed storage alone cannot enable scoped publication' );
	same( false, $diagnosticReport['scope_enabled_at_end_of_pass'], 'Disabled pass reports no scoped publication' );
	same( null, $diagnosticReport['scope_first_published_ms'], 'No successful publication time for disabled pass' );
	same( 0, $diagnosticReport['scope_publication_ms'], 'No publication attempt for disabled pass' );
	same( $diagnosticReport, $diagnosticProgress, 'Reported diagnostics match the real progress event' );
	same( $beforeDiagnostic, Journal::epoch( $db ), 'Diagnostic does not advance graph epoch' );
	same( [], Journal::pending( $db ), 'Diagnostic creates no dirty tokens' );
	$commit();

	$read = static function ( bool $registered = false ) use (
		$context, $services, $user, $independent, $independentTitle, $language, $contract
	): array {
		$context->setUser( $registered ? $user : $services->getUserFactory()->newAnonymous() );
		try {
			return GraphParentNavigation::observeCurrent( $independent->getPageId(), $independentTitle->getDBkey(),
				$independent->getId(), $language, $contract, viewer: $context->getAuthority() );
		} finally {
			$context->setUser( $user );
		}
	};
	$render = static function ( Title $title, int $revision, bool $registered = false ) use (
		$context, $services, $user
	): ParserOutput {
		$context->setTitle( $title );
		$context->setUser( $registered ? $user : $services->getUserFactory()->newAnonymous() );
		$context->setRequest( new FauxRequest() );
		try {
			$options = $registered ? ParserOptions::newFromContext( $context ) : ParserOptions::newFromAnon();
			$options->setRenderReason( 'page-view' );
			return $services->getParserFactory()->create()->parse( '{{Argument}}', $title, $options, true, true, $revision );
		} finally {
			$context->setUser( $user );
		}
	};
	$api = static function ( bool $registered ) use ( $context, $services, $user, $independentTitle ): string {
		$originalRequest = $context->getRequest();
		$originalTitle = $context->getTitle();
		$originalUser = $context->getUser();
		$derived = new DerivativeContext( $context );
		$derived->setUser( $registered ? $user : $services->getUserFactory()->newAnonymous() );
		$derived->setRequest( new FauxRequest( [
			'action' => 'parse', 'prop' => 'text|revid', 'formatversion' => 2,
			'page' => $independentTitle->getPrefixedText(),
		] ) );
		$context->setRequest( $derived->getRequest() );
		$context->setUser( $derived->getUser() );
		try {
			$main = new ApiMain( $derived, false, true );
			$main->execute();
			$data = $main->getResult()->getResultData( [ 'parse' ], [ 'Strip' => 'all' ] );
			check( is_string( $data['text'] ?? null ), 'Real ApiParse output' );
			return $data['text'];
		} finally {
			$context->setRequest( $originalRequest );
			$context->setTitle( $originalTitle );
			$context->setUser( $originalUser );
		}
	};
	$showsParent = static fn ( string $html ): bool =>
		( str_contains( $html, $independentParentTitle->getPrefixedText() ) ||
			str_contains( $html, $independentParentTitle->getDBkey() ) ) &&
		!str_contains( $html, 'wk-graph-navigation-unavailable' );
	same( 'candidate', $read()['status'], 'Independent clean baseline navigation' );

	// Explicit private recovery on the actual owned native graph and
	// mutation-sealed reverse index. A retained index cannot substitute
	// for a fresh source audit, and a fresh audit cannot hide later DML.
	$recover = static fn ( int $limit = 100000, ?callable $progress = null ): array =>
		$observation->plannerSeal()->publishRecoveredQuarantine( $language, $limit, 300,
			static fn () => $owner->verifyInstalled( $contract ), $progress );
	$runRecovery = static fn ( ArgumentGraphDependencyObservationInstallation $owned, int $limit = 100000 ): array =>
		ArgumentGraphMaintenancePass::recoverQuarantine( $db, $language, $contract, $limit, 300, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {}, $owned );
	$commit();
	$cleanEpoch = Journal::epoch( $db );
	$commit();
	$noQuarantine = $runRecovery( $observation );
	same( 'blocked', $noQuarantine['status'], 'Explicit recovery never runs ordinary maintenance' );
	same( 'quarantine-absent', $noQuarantine['reason'], 'Requires actual global marker' );
	same( $cleanEpoch, Journal::epoch( $db ), 'Clean checkpoint not renewed or revoked by refused invocation' );
	check( Journal::matchesFence( $db, $contract, time() ), 'Clean reader untouched' );
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$quarantineEntries = Journal::pending( $db );
	$quarantineEpoch = Journal::epoch( $db );
	$commit();
	same( 'unavailable', $read()['status'], 'Global quarantine closes even the independent reader' );
	$commit();
	same( 'incomplete-scan', $recover( 1 )['reason'], 'Partial source inventory cannot publish' );
	$boundedPass = $runRecovery( $observation, 1 );
	same( 'blocked', $boundedPass['status'], 'Bounded one-shot refuses incomplete inventory' );
	same( 'incomplete-scan', $boundedPass['reason'], 'No compact fallback or automatic retry' );
	same( $quarantineEntries, Journal::pending( $db ), 'Refused publication leaves exact tokens' );
	$commit();
	$changed = false;
	$race = $recover( 100000, static function ( array $report ) use ( $db, $commit, $parent, &$changed ): void {
		if ( !$changed ) {
			// Expiry-only updates deliberately do NOT increment the
			// dependency counter. The separate current state witness
			// must catch even a harmless extension during the audit.
			$db->update( GraphStore::PAGES, [ 'wagp_valid_until = wagp_valid_until + 1' ],
				[ 'wagp_page' => $parent->getPageId() ], __METHOD__ );
			$commit();
			$changed = true;
		}
	} );
	check( $changed, 'Actual late staged-row mutation executed' );
	same( 'quarantine-state-superseded', $race['reason'], 'Unwatched staged expiry change invalidates exact observation' );
	same( $quarantineEntries, Journal::pending( $db ), 'Superseded audit retains original marker' );
	same( $quarantineEpoch, Journal::epoch( $db ), 'Raw staged mutation did not advance graph epoch' );
	$commit();
	// Damage only one actual dependency row, leaving all graph states
	// correct. The owned recovery must repair the exact bounded delta.
	$lost = (array)$db->newSelectQueryBuilder()->select( '*' )
		->from( ArgumentGraphDependencyIndex::TABLE )->where( [ 'wdi_source' => $parent->getPageId() ] )
		->orderBy( [ 'wdi_namespace', 'wdi_title', 'wdi_page', 'wdi_reason' ] )
		->limit( 1 )->caller( __METHOD__ )->fetchRow();
	check( $lost !== [], 'Actual index row selected' );
	$commit();
	$changed = false;
	$race = $recover( 100000, static function ( array $report ) use ( $db, $commit, $lost, &$changed ): void {
		if ( !$changed ) {
			// A watched mutation must veto the audit even if the exact
			// original index bytes are restored before the final scan.
			$db->doAtomicSection( __METHOD__, static function () use ( $db, $lost ): void {
				$db->delete( ArgumentGraphDependencyIndex::TABLE, $lost, __METHOD__ );
				same( 1, $db->affectedRows(), 'Delete watched dependency row' );
				$db->insert( ArgumentGraphDependencyIndex::TABLE, $lost, __METHOD__ );
			}, IDatabase::ATOMIC_CANCELABLE );
			$commit();
			$changed = true;
		}
	} );
	check( $changed, 'Actual watched mutation executed' );
	same( 'quarantine-seal-superseded', $race['reason'], 'Index counter vetoes restored bytes' );
	same( $quarantineEntries, Journal::pending( $db ), 'Watched mutation retains exact quarantine' );
	same( $quarantineEpoch, Journal::epoch( $db ), 'Watched index change alone leaves epoch intact' );
	$commit();
	$db->delete( ArgumentGraphDependencyIndex::TABLE, $lost, __METHOD__ );
	same( 1, $db->affectedRows(), 'One dependency row removed' );
	$commit();

	// Disposable SQL fault, not a hook in the recovery implementation:
	// the initial owned checkpoint is allowed, as are all intermediate
	// unsealed states, but MariaDB itself refuses the FINAL checkpoint.
	// This deliberately changes the fixture schema; a real reviewed
	// installation would refuse a changed schema at its runtime guard.
	// Observe exact bytes on a separate committed connection, including
	// the index mutation counter, not just the recovery result.
	$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$rollbackSnapshot = static function () use ( $observer ): string {
		$hash = hash_init( 'sha256' );
		foreach ( [
			Journal::TABLE => 'wagc_namespace,wagc_title,wagc_page',
			GraphStore::PAGES => 'wagp_page',
			GraphStore::EDGES => 'wage_parent,wage_type,wage_position',
			ArgumentGraphDependencyIndex::TABLE => 'wdi_source,wdi_namespace,wdi_title,wdi_page,wdi_reason',
			ArgumentGraphDependencyIndex::GENERATION => 'wdg_id',
			ArgumentGraphDependencyIndex::BUILD => 'wdb_id',
			\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard::TABLE => 'wds_id',
		] as $table => $order ) {
			$rows = $observer->query( "SELECT * FROM $table ORDER BY $order" );
			check( $rows instanceof mysqli_result, 'Independent rollback witness' );
			hash_update( $hash, $table . "\0" );
			while ( $row = $rows->fetch_assoc() ) {
				hash_update( $hash, serialize( $row ) );
			}
			$rows->free();
		}
		return hash_final( $hash );
	};
	$journalTable = Journal::TABLE;
	$fault = 'wd_fixture_refuse_new_checkpoint';
	check( $observer->query( "ALTER TABLE $journalTable ADD CONSTRAINT $fault
		CHECK (wagc_checkpoint IS NULL OR wagc_checkpoint=$quarantineEpoch)" ) === true,
		'Install disposable final SQL refusal' );
	try {
		$beforeFailure = $rollbackSnapshot();
		$sqlRefused = false;
		try {
			$recover();
		} catch ( DBQueryError $error ) {
			// A constraint violation must occur specifically at the
			// checkpoint write, never at an earlier audit/index step.
			$sqlRefused = (int)$error->errno === 4025 &&
				( $error->fname === Journal::class . '::storeCheckpoint' ||
					preg_match( '/^\{closure:' . preg_quote( Journal::class, '/' ) .
						'::storeCheckpoint\(\):[1-9][0-9]*\}$/D', $error->fname ) === 1 ) &&
				str_contains( $error->getMessage(), $fault );
			if ( !$sqlRefused ) {
				throw $error;
			}
		} finally {
			// The same failure cleanup used by the private maintenance
			// runner, not a compensating write to any observed table.
			$services->getDBLoadBalancerFactory()->rollbackPrimaryChanges( __METHOD__ );
		}
		check( $sqlRefused, 'MariaDB refused the final checkpoint after staged writes and acknowledgement' );
		same( $beforeFailure, $rollbackSnapshot(), 'Real final SQL error rolls back all graph/index/journal/seal bytes' );
		same( $quarantineEntries, Journal::pending( $db ), 'Exact marker survives final SQL failure' );
		same( $quarantineEpoch, Journal::epoch( $db ), 'Epoch also rolled back' );
		check( !Journal::matchesFence( $db, $contract, time() ), 'Failed publication never opens reader fence' );
		$commit();
		echo "WD_GRAPH_QUARANTINE_FINAL_SQL_ROLLBACK=PASS $language mysql\n";
	} finally {
		$services->getDBLoadBalancerFactory()->rollbackPrimaryChanges( __METHOD__ );
		check( $observer->query( "ALTER TABLE $journalTable DROP CONSTRAINT $fault" ) === true,
			'Remove disposable SQL fault' );
		$observer->close();
	}

	$recovered = $recover();
	same( 'quarantine-recovered', $recovered['status'], 'Atomic owned publication: ' .
		json_encode( $recovered, JSON_THROW_ON_ERROR ) );
	same( 1, $recovered['acknowledged'], 'Only exact observed marker acknowledged' );
	same( [ 'sources' => 1, 'inserted' => 1, 'deleted' => 0 ], $recovered['index_recovery'],
		'One missing dependency repaired without rebuilding index' );
	same( [], Journal::pending( $db ), 'Recovery commits empty journal and checkpoint together' );
	same( $quarantineEpoch + 1, Journal::epoch( $db ), 'Only exact acknowledgement advances epoch' );
	same( true, Journal::matchesFence( $db, $contract, time() ), 'Reviewed fence restored by actual transaction' );
	$commit();
	check( $observation->runLocked( 'status' )['seal']['planner_current'], 'Index seal binds new epoch' );
	same( 'candidate', $read()['status'], 'Independent reader restored after atomic recovery' );
	$commit();
	echo "WD_GRAPH_QUARANTINE_ATOMIC_PUBLICATION=PASS $language mysql\n";

	// A refused post-acknowledgement runtime guard must restore global
	// quarantine, not leave a clean journal that an ordinary compact
	// checkpoint could later accept. Deliberate guard fault only; no
	// modification of the actual runtime or installation.
	$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$oldMarker = Journal::pending( $db );
	$commit();
	$postAck = false;
	try {
		ArgumentGraphMaintenancePass::recoverQuarantine( $db, $language, $contract, 100000, 300, $commit,
			static function ( bool $acknowledged = false ) use ( $owner, $db, $contract, $commit, &$postAck ): void {
				$owner->verifyInstalled( $contract );
				if ( $acknowledged ) {
					check( Journal::matchesFence( $db, $contract, time() ),
						'Actual final transaction has committed before post-ack guard' );
					same( [], Journal::pending( $db ), 'Actual tokens were acknowledged' );
					$commit();
					$postAck = true;
					throw new RuntimeException( 'fixture-post-ack-guard-refusal' );
				}
			}, static function ( string $event, array $data ): void {}, $observation );
		throw new LogicException( 'Expected deliberate post-ack refusal' );
	} catch ( RuntimeException $error ) {
		same( 'fixture-post-ack-guard-refusal', $error->getMessage(), 'Only deliberate post-ack failure caught' );
	}
	check( $postAck, 'Guard invoked with acknowledgement flag' );
	$newMarker = Journal::pending( $db );
	same( -2, $newMarker[0]['namespace'] ?? null, 'Failure reinstates global quarantine' );
	check( $newMarker !== $oldMarker, 'New quarantine is not an old cleared token' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'No readable checkpoint after guard refusal' );
	$commit();
	same( 'unavailable', $read()['status'], 'Actual independent reader fails closed again' );
	$commit();
	// Force one nondependency state discrepancy. The same reviewed
	// pass must both repair it and publish, rather than only handle
	// an already-repaired inventory after a restart.
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => time() - 1 ],
		[ 'wagp_page' => $parent->getPageId() ], __METHOD__ );
	$commit();
	$resumed = $runRecovery( $observation );
	same( 'processed', $resumed['status'], 'Fresh reviewed pass repairs and publishes: ' .
		json_encode( $resumed, JSON_THROW_ON_ERROR ) );
	check( $resumed['processed_sources'] > 0, 'Actual selective writer used in same pass' );
	same( 'quarantine-candidates-repaired', $resumed['quarantine_repair']['status'], 'Not a no-op repair' );
	same( count( $newMarker ), $resumed['acknowledged'], 'Only newly observed exact tokens cleared' );
	same( [], Journal::pending( $db ), 'Successful retry leaves clean journal' );
	check( Journal::matchesFence( $db, $contract, time() ), 'Retry restores reviewed checkpoint' );
	$commit();
	same( 'candidate', $read()['status'], 'Independent reader restored after guard refusal and selective retry' );
	$commit();
	echo "WD_GRAPH_QUARANTINE_POST_ACK_GUARD=PASS $language mysql\n";

	$registered = [];
	if ( $httpEnabled ) {
		$readerName = 'WD scoped HTTP reader';
		$reader = $services->getUserFactory()->newFromName( $readerName );
		check( $reader !== null && !$reader->isRegistered(), 'Fresh disposable scoped reader' );
		$reader->addToDatabase();
		$password = 'Scoped-' . bin2hex( random_bytes( 20 ) ) . '!';
		$auth = new \MediaWiki\Auth\PasswordAuthenticationRequest();
		$auth->username = $readerName;
		$auth->password = $auth->retype = $password;
		$auth->action = \MediaWiki\Auth\AuthManager::ACTION_CHANGE;
		$services->getAuthManager()->changeAuthenticationData( $auth );
		$commit();
		$httpLab = new WDGraphHttpLab( $temporary, MW_INSTALL_PATH, $testSocket, $testDatabase,
			$language, $review, $independentParentTitle->getDBkey(), $contract );
		$registered = $httpLab->scopedLogin( $readerName, $password );
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'global', $registered );
		$httpLab->scopedViews( $childTitle->getPrefixedText(), $parentTitle->getPrefixedText(), 'global', $registered );
	}
	$updated = $save( $childTitle, '{{Argument|text=Updated literal source}}' );
	$cold( $child->getPageId() );
	$cold( $parent->getPageId() );
	$epoch = Journal::epoch( $db );
	$tokens = Journal::pending( $db, 101 );
	$commit();
	check( $tokens !== [], 'Native capture recorded real saved mutation' );
	same( 'unavailable', $read()['status'], 'No local publication yet' );
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'scoped', $registered );
	}
	$prepare = static function () use ( $observation ): ArgumentGraphNavigationImpact {
		$result = ArgumentGraphNavigationImpact::prepareReviewed( $observation );
		same( 'prepared', $result['status'], 'Actual sealed producer prepares exact complete scope' );
		$reference = $result['reference'];
		same( 'published', $reference->publishReviewed()['status'], 'Actual producer atomically publishes' );
		return $reference;
	};
	$reference = $prepare();
	$loaded = Publication::load( $db, $contract, time() );
	$commit();
	check( isset( $loaded['index_seal'], $loaded['directional'] ), 'Sealed directional proof for a body-only change' );
	same( [], Publication::incomingImpact( $loaded ), 'Body-only revision has no incoming navigation impact' );
	check( Journal::pending( $db ) !== [], 'Navigation proof does not acknowledge the still pending repair' );
	$commit();
	if ( $httpLab !== null ) {
		// Refresh the actual private publication between slow independent
		// requests; the production deadline is never extended by HTTP.
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'scoped', $registered, $prepare );
		$httpLab->scopedViews( $childTitle->getPrefixedText(), $parentTitle->getPrefixedText(),
			'scoped', $registered, $prepare );
		$httpLab->setFlag( 'deny-parent', true );
		try {
			$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
				'closed', $registered, $prepare );
		} finally {
			$httpLab->setFlag( 'deny-parent', false );
		}
		$reference = $prepare();
	}
	foreach ( [ false, true ] as $isRegistered ) {
		$reading = $read( $isRegistered );
		same( 'candidate', $reading['status'], 'Independent actual primary read while global fence is closed' );
		check( $reading['scoped'], 'Actual reader used scoped proof' );
		$output = $render( $independentTitle, $independent->getId(), $isRegistered );
		check( $showsParent( $output->getText() ), 'Real parser displays independent parent' );
		same( 0, $output->getCacheExpiry(), 'Scoped HTML not cacheable' );
		same( [ 'status' => 'blocked' ], $output->getExtensionData( GraphRenderCache::DATA_KEY ),
			'Scoped HTML cannot become a neutral/global cache proof' );
		check( $showsParent( $api( $isRegistered ) ), 'Real current ApiParse displays independent parent' );
	}
	$reference = $prepare();
	$bodyOnly = $render( $childTitle, $updated->getId() );
	check( str_contains( $bodyOnly->getText(), $parentTitle->getPrefixedText() ) ||
		str_contains( $bodyOnly->getText(), $parentTitle->getDBkey() ), 'Edited argument still displays its parent before repair' );
	check( !str_contains( $bodyOnly->getText(), 'wk-graph-navigation-unavailable' ), 'No unavailable marker for unchanged incoming relations' );
	same( 0, $bodyOnly->getCacheExpiry(), 'Directional HTML is never shared-cacheable' );
	// Refresh the actual publication rather than attributing an expired
	// fixture to a permission veto on a slow CI runner.
	$reference = $prepare();
	$denied = $independentParentTitle->getDBkey();
	$deny = $services->getHookContainer()->scopedRegister( 'getUserPermissionsErrors',
		static function ( $title, $viewer, $action, &$result ) use ( $denied ): bool {
			if ( $action === 'read' && $viewer->isRegistered() && $title->getDBkey() === $denied ) {
				$result = 'badaccess-group0';
				return false;
			}
			return true;
		} );
	try {
		same( 'permission-unavailable', $read( true )['reason'], 'Actual registered reader permission required' );
		same( 'candidate', $read()['status'], 'Public independent reader remains available' );
	} finally {
		$deny = null;
	}
	$commit();

	$reference = $prepare();
	same( 'candidate', $read()['status'], 'Current proof before equal-count mutation' );
	// Equal-count corruption leaves the old graph epoch/marker untouched.
	$index = ArgumentGraphDependencyIndex::TABLE;
	$stored = (array)$db->newSelectQueryBuilder()->select( '*' )->from( $index )
		->where( [ 'wdi_source' => $child->getPageId(), 'wdi_reason' => 'stored-source' ] )
		->limit( 1 )->caller( __METHOD__ )->fetchRow();
	check( $stored !== [], 'Exact stored source dependency exists' );
	$commit();
	$db->update( $index, [ 'wdi_reason' => 'altered-reason' ], $stored, __METHOD__ );
	$commit();
	same( $epoch, Journal::epoch( $db ), 'Corruption does not change graph epoch' );
	$commit();
	same( 'unavailable', $read()['status'], 'Actual reader refuses same-epoch mutation' );
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'scoped', $registered );
	}
	$db->update( $index, $stored, array_replace( $stored, [ 'wdi_reason' => 'altered-reason' ] ), __METHOD__ );
	$commit();
	same( 'sealed', $observation->runLocked( 'seal-audit' )['detail']['status'], 'Exact restored index resealed' );
	$reference = $prepare();


	// Keep every live identity unchanged, but change the reviewed view
	// definition. Both actual consumers must refuse the old witness.
	$identityAdmin = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$replaceView = str_replace( 'CREATE ALGORITHM=', 'CREATE OR REPLACE ALGORITHM=', $identityDefinition );
	$identityAdmin->query( $replaceView . " AND NAME<>'wd_fixture_never'" );
	same( 'unavailable', $read()['status'], 'Reader refuses changed identity view even when IDs match' );
	$changedSource = $observation->runLocked( 'status' )['seal'];
	same( false, $changedSource['binding_available'], 'Planner refuses changed reviewed identity view' );
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'scoped', $registered );
	}
	$identityAdmin->query( $replaceView );
	same( true, $observation->runLocked( 'status' )['seal']['binding_available'], 'Exact reviewed definition restored' );
	$reference = $prepare();
	// The same account is used by the independent HTTP lab. Revoking
	// SELECT must deny rather than use cached dictionary metadata.
	$identityAdmin->query( "REVOKE SELECT ON $identityView FROM '$identityUser'@'localhost'" );
	same( 'unavailable', $read()['status'], 'Actual reader refuses revoked view access' );
	same( false, $observation->runLocked( 'status' )['seal']['binding_available'], 'Planner refuses revoked view access' );
	$refusedAudit = $observation->runLocked( 'seal-audit' );
	same( 'unavailable', $refusedAudit['detail']['status'], 'Explicit audit refuses revoked view without aborting campaign' );
	same( 'seal-metadata-unavailable', $refusedAudit['detail']['reason'], 'Precise refusal after canceling optional SQL read' );
	same( false, $refusedAudit['seal']['planner_current'], 'Revoked view grants no planner authority' );
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'scoped', $registered );
	}
	$identityAdmin->query( "GRANT SELECT ON $identityView TO '$identityUser'@'localhost'" );
	$identityAdmin->close();
	$reference = $prepare();
	echo "WD_RESTRICTED_IDENTITY_READER=PASS $language mysql\n";

	// DDL bypasses row triggers. Physical identity must refuse even
	// before any restoration DML changes the mutation counter.
	$rows = array_map( static fn ( object $row ): array => (array)$row,
		iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )->from( $index )
			->caller( __METHOD__ )->fetchResultSet(), false ) );
	$commit();
	$other = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	same( 'candidate', $read()['status'], 'Current proof before physical replacement' );
	$other->query( "TRUNCATE TABLE $index" );
	same( 'unavailable', $read()['status'], 'Physical replacement refuses real scoped reader' );
	$db->insert( $index, $rows, __METHOD__ );
	$commit();
	same( 'sealed', $observation->runLocked( 'seal-audit' )['detail']['status'], 'Restored table independently resealed' );
	$reference = $prepare();
	same( 'candidate', $read()['status'], 'Current proof before an extra dirty token' );
	// A repeated edit to the same identity changes the token, even
	// though the number of journal entries and graph epoch stay equal.
	$repeat = $tokens[0];
	unset( $repeat['token'] );
	$db->doAtomicSection( __METHOD__, static fn () =>
		Journal::record( $db, [ $repeat ] ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( $epoch, Journal::epoch( $db ), 'Retokening leaves graph epoch intact' );
	$commit();
	same( 'unavailable', $read()['status'], 'Actual reader refuses changed exact dirty token' );
	$reference = $prepare();
	$planner = $observation->plannerSeal();
	$writer = static function ( IDatabase $connection, int $before, int $after, array $ids ) use ( $planner ): void {
		$status = ArgumentGraphDependencyIndex::synchronizeForObservation( $connection, $before, $after, $ids );
		same( 'synchronized', $status, 'Real verified dependency writer' );
		$planner->finish( $connection, $before, $after, true );
	};
	$intermediate = 0;
	$result = $reference->runPublishedReviewed( 1, $writer, static function ( array $report ) use (
		$db, $contract, $commit, $read, &$intermediate
	): void {
		if ( $report['processed_sources'] < $report['planned_sources'] ) {
			$intermediate++;
			$continued = Publication::load( $db, $contract, time() );
			$commit();
			check( isset( $continued['continuation'], $continued['index_seal'] ),
				'Publication and seal advance in same transaction' );
			same( 'candidate', $read()['status'], 'Independent reader stays available after actual chunk' );
		}
	} );
	same( 'reconciled-candidates', $result['status'], 'Prepared batch consumed by real verified writer' );
	same( false, $result['equivalent_checkpoint'], 'Multi-chunk transition never carries global checkpoint forward' );
	same( 'indexed', $result['planner_mode'], 'No ordinary full-scan plan for scoped producer' );
	check( $intermediate > 0, 'At least one real intermediate publication' );
	same( null, Publication::load( $db, $contract, time() ), 'Final chunk removes publication' );
	same( [], Journal::pending( $db ), 'All exact original tokens acknowledged only by writer' );
	$commit();
	$checkpoint();

	// Real MediaWiki delete/undelete, including incoming and outgoing
	// relations and a transitive descendant. Unlike the fixture's initial
	// baseline, subsequent publication MUST use the same checkpoint cycle
	// as reviewed maintenance, never a fixture checkpoint or journal reset.
	$lifecycleRead = static function ( Title $title, RevisionRecord $revision ) use (
		$language, $contract, $context
	): array {
		return GraphParentNavigation::observeCurrent( $revision->getPageId(), $title->getDBkey(),
			$revision->getId(), $language, $contract, viewer: $context->getAuthority() );
	};
	$lifecycleCurrent = static function ( bool $present, ?RevisionRecord $source ) use (
		$lifecycleRead, $lifecycleChildTitle, $lifecycleChild, $lifecycleLeafTitle, $lifecycleLeaf,
		$lifecycleSourceTitle, $lifecycleRootTitle, $lifecycleRoot, $db, $commit,
		$httpLab, $registered, $independentTitle, $independentParentTitle
	): void {
		$childReading = $lifecycleRead( $lifecycleChildTitle, $lifecycleChild );
		$leafReading = $lifecycleRead( $lifecycleLeafTitle, $lifecycleLeaf );
		foreach ( [ $childReading, $leafReading ] as $reading ) {
			same( 'candidate', $reading['status'], 'Recovered current navigation, not a closed or stale view' );
			check( !($reading['scoped'] ?? false), 'Completed lifecycle uses ordinary current global authority' );
			same( $present ? [ $lifecycleRootTitle->getPrefixedText() ] : [],
				$reading['navigation']->breadcrumbDebates, 'Exact current transitive debate navigation' );
			$witness = array_column( $reading['cache_witness'], 'id' );
			if ( $present ) {
				check( $source !== null && in_array( $source->getPageId(), $witness, true ),
					'Current witness binds restored physical identity' );
			}
		}
		same( $present ? [ $lifecycleSourceTitle->getPrefixedText() ] : [],
			$childReading['navigation']->justificationParents, 'Exact direct parent after native lifecycle' );
		same( [ $lifecycleChildTitle->getPrefixedText() ], $leafReading['navigation']->justificationParents,
			'Descendant keeps its unchanged direct parent' );
		foreach ( [ $lifecycleChild, $lifecycleLeaf, $lifecycleRoot ] as $revision ) {
			$latest = $db->newSelectQueryBuilder()->select( 'page_latest' )->from( 'page' )
				->where( [ 'page_id' => $revision->getPageId() ] )->caller( __METHOD__ )->fetchField();
			same( $revision->getId(), (int)$latest, 'Unaffected source revision was not edited to recover navigation' );
		}
		$commit();
		if ( $httpLab !== null ) {
			$httpLab->scopedViews( $lifecycleChildTitle->getPrefixedText(), $lifecycleSourceTitle->getPrefixedText(),
				$present ? 'global' : 'removed', $registered );
			$httpLab->scopedViews( $lifecycleLeafTitle->getPrefixedText(), $lifecycleRootTitle->getPrefixedText(),
				$present ? 'global' : 'removed', $registered );
			$httpLab->scopedViews( $lifecycleLeafTitle->getPrefixedText(), $lifecycleChildTitle->getPrefixedText(),
				'global', $registered );
			$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
				'global', $registered );
		}
	};
	$lifecycleGuard = static fn () => $owner->verifyInstalled( $contract );
	$lifecycleRepair = static function ( string $operation, int $pageId ) use (
		$db, $language, $contract, $commit, $lifecycleGuard, $observation, $prepare, $read, $lifecycleRead,
		$lifecycleChildTitle, $lifecycleChild, $lifecycleLeafTitle, $lifecycleLeaf, $lifecycleSourceTitle,
		$lifecycleRootTitle, $httpLab, $registered, $independentTitle, $independentParentTitle
	): array {
		$pending = Journal::pending( $db, 101 );
		check( $pending !== [] && count( $pending ) <= 100 && min( array_column( $pending, 'namespace' ) ) >= 0,
			'Actual ordinary ' . $operation . ' captured locally without global quarantine' );
		check( in_array( $pageId, array_column( $pending, 'page' ), true ), 'Native changed identity recorded' );
		check( !Journal::matchesFence( $db, $contract, time() ), 'Native lifecycle closes old global fence' );
		$commit();
		same( 'unavailable', $lifecycleRead( $lifecycleChildTitle, $lifecycleChild )['status'],
			'No stale parent navigation before local repair' );
		$prepare();
		check( $read()['scoped'] ?? false, 'Independent component is actually available with a local proof' );
		same( 'unavailable', $lifecycleRead( $lifecycleChildTitle, $lifecycleChild )['status'],
			'Affected child cannot use the independent proof' );
		same( 'unavailable', $lifecycleRead( $lifecycleLeafTitle, $lifecycleLeaf )['status'],
			'Affected transitive descendant cannot use the independent proof' );
		if ( $httpLab !== null ) {
			$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
				'scoped', $registered, $prepare );
			$httpLab->scopedViews( $lifecycleChildTitle->getPrefixedText(), $lifecycleSourceTitle->getPrefixedText(),
				$operation === 'delete' ? 'closed' : 'snapshot-removed', $registered, $prepare );
			$httpLab->scopedViews( $lifecycleLeafTitle->getPrefixedText(), $lifecycleRootTitle->getPrefixedText(),
				$operation === 'delete' ? 'closed' : 'snapshot-removed', $registered, $prepare );
		}
		$began = hrtime( true );
		$pass = ArgumentGraphMaintenancePass::run( $db, 3, 0, 0, $commit, $lifecycleGuard,
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $pass['status'], 'Existing maintenance recovers native ' . $operation . ': ' .
			json_encode( array_intersect_key( $pass, array_flip( [ 'status', 'reason', 'journal_pending_observed' ] ) ),
				JSON_THROW_ON_ERROR ) );
		same( [], Journal::pending( $db ), 'Exact tokens drained by the reviewed writer, not the fixture' );
		$commit();
		$seal = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 300, $pass, $commit, $lifecycleGuard );
		check( $seal['checkpoint_written'] === true && $seal['status'] === 'checkpoint-written',
			'Actual compact checkpoint assessment after ' . $operation . ': ' .
			json_encode( array_intersect_key( $seal, array_flip( [
				'status', 'reason', 'structural_gaps', 'terminal_coverage', 'unresolved_sample_count',
			] ) ), JSON_THROW_ON_ERROR ) );
		check( Journal::matchesFence( $db, $contract, time() ), 'Current graph fence restored by real checkpoint cycle' );
		$commit();
		return [
			'pending' => count( $pending ),
			'indexed' => $pass['dependency_observation']['planner_indexed'],
			'scope_published' => $pass['dependency_observation']['scope_published'],
			'repair_checkpoint_ms' => round( ( hrtime( true ) - $began ) / 1e6, 3 ),
		];
	};
	$lifecycleCurrent( true, $lifecycleSource );
	$deleted = $services->getDeletePageFactory()->newDeletePage(
		$services->getWikiPageFactory()->newFromTitle( $lifecycleSourceTitle ), $user
	)->forceImmediate( true )->deleteUnsafe( 'Disposable native connected argument deletion' );
	check( $deleted->isOK(), 'Real connected argument deleted' );
	$flush();
	Title::clearCaches();
	$missing = $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
		->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $lifecycleSourceTitle->getDBkey() ] )
		->caller( __METHOD__ )->fetchField();
	same( false, $missing, 'Current source is physically absent after actual deletion' );
	$commit();
	$deletionReport = $lifecycleRepair( 'delete', $lifecycleSource->getPageId() );
	$lifecycleCurrent( false, null );
	$restored = $services->getUndeletePageFactory()->newUndeletePage(
		$services->getWikiPageFactory()->newFromTitle( $lifecycleSourceTitle ), $user
	)->undeleteUnsafe( 'Disposable native connected argument restoration' );
	check( $restored->isOK(), 'Real connected argument restored' );
	$flush();
	Title::clearCaches();
	$restoredRevision = $services->getRevisionLookup()->getRevisionByTitle(
		$lifecycleSourceTitle, 0, IDBAccessObject::READ_LATEST );
	check( $restoredRevision instanceof RevisionRecord, 'Actual restored current revision exists' );
	same( $lifecycleSource->getId(), $restoredRevision->getId(), 'Native restore retains exact archived revision' );
	same( $lifecycleText, $restoredRevision->getContent( SlotRecord::MAIN )->getText(), 'Exact restored literal relations' );
	$commit();
	$restorationReport = $lifecycleRepair( 'restore', $restoredRevision->getPageId() );
	$lifecycleCurrent( true, $restoredRevision );
	echo 'WD_GRAPH_NATIVE_LIFECYCLE_RECOVERY ' . json_encode( [
		'language' => $language, 'http' => $httpLab !== null,
		'page_id_reused' => $restoredRevision->getPageId() === $lifecycleSource->getPageId(),
		'delete' => $deletionReport, 'restore' => $restorationReport,
	], JSON_THROW_ON_ERROR ) . "\n";
	echo "WD_GRAPH_NATIVE_LIFECYCLE_RECOVERY=PASS $language mysql\n";

	// A previously positive source becomes a real public wikitext
	// redirect. Its old descendants remain affected; unrelated pages
	// may use only the independently proved, noncacheable publication.
	$save( $redirectSourceTitle, '#REDIRECT [[' . $redirectChildTitle->getPrefixedText() . ']]' );
	$cold( $redirectSource->getPageId() );
	$cold( $redirectChild->getPageId() );
	$exclusion = GraphStore::preparePage( $redirectSource->getPageId(), true, true, true );
	same( 'redirect-source', $exclusion['status'], 'Actual saved redirect source' );
	$commit();
	$denied = $redirectSourceTitle->getDBkey();
	$deny = $services->getHookContainer()->scopedRegister( 'getUserPermissionsErrors',
		static function ( $title, $viewer, $action, &$result ) use ( $denied ): bool {
			if ( $action === 'read' && !$viewer->isRegistered() && $title->getDBkey() === $denied ) {
				$result = 'badaccess-group0';
				return false;
			}
			return true;
		} );
	try {
		$refused = ArgumentGraphNavigationImpact::prepareReviewed( $observation );
		same( 'unavailable', $refused['status'], 'A nonpublic redirect cannot establish local proof' );
	} finally {
		$deny = null;
	}
	$commit();
	$reference = $prepare();
	$loaded = Publication::load( $db, $contract, time() );
	$commit();
	check( in_array( $redirectSource->getPageId(), $loaded['impact'], true ) &&
		in_array( $redirectChild->getPageId(), $loaded['impact'], true ),
		'Redirect exclusion includes old source and old child' );
	check( $read()['scoped'], 'Independent reader uses proved redirect exclusion' );
	check( str_contains( $render( $redirectChildTitle, $redirectChild->getId() )->getText(),
		'wk-graph-navigation-unavailable' ), 'Old child is not released before redirect repair' );
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'scoped', $registered, $prepare );
		$httpLab->scopedViews( $redirectChildTitle->getPrefixedText(), $redirectSourceTitle->getPrefixedText(),
			'closed', $registered, $prepare );
	}
	$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
		static fn () => $owner->verifyInstalled( $contract ),
		static function ( string $event, array $data ): void {},
		[ 'language' => $language, 'contract' => $contract ], $observation );
	same( 'processed', $pass['status'], 'Actual maintenance repairs public redirect exclusion' );
	same( 1, $pass['dependency_observation']['scope_published'], 'Redirect exclusion really publishes' );
	same( [], Journal::pending( $db ), 'Redirect repair acknowledges exact original journal' );
	$commit();
	$checkpoint();
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $redirectChildTitle->getPrefixedText(), $redirectSourceTitle->getPrefixedText(),
			'removed', $registered );
	}

	// Exercise physical absence specifically, not the broader MediaWiki
	// deletion workflow (which may correctly emit global quarantine).
	// This isolated database page-row deletion fires the actual capture.
	// Never infer absence from a missing revision or a hidden page.
	$fake = [ 'id' => $missingSource->getPageId(), 'status' => 'missing-source',
		'origin' => 'none', 'candidate' => null ];
	$falseAbsence = $db->doAtomicSection( __METHOD__, static fn () =>
		ArgumentGraphScopedEvidence::inspect( $db, [ $fake ], $language ), IDatabase::ATOMIC_CANCELABLE );
	same( 'scope-evidence-excluded-source-changed', $falseAbsence['reason'],
		'Existing page cannot be asserted physically missing' );
	$commit();
	$db->delete( 'page', [ 'page_id' => $missingSource->getPageId() ], __METHOD__ );
	same( 1, $db->affectedRows(), 'Disposable page row physically absent' );
	$commit();
	$reference = $prepare();
	$loaded = Publication::load( $db, $contract, time() );
	$commit();
	check( in_array( $missingSource->getPageId(), $loaded['impact'], true ) &&
		in_array( $missingChild->getPageId(), $loaded['impact'], true ),
		'Missing source exclusion includes old source and old child' );
	check( $read()['scoped'], 'Independent reader uses proved physical absence' );
	check( str_contains( $render( $missingChildTitle, $missingChild->getId() )->getText(),
		'wk-graph-navigation-unavailable' ), 'Old child is not released before absence repair' );
	$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
		static fn () => $owner->verifyInstalled( $contract ),
		static function ( string $event, array $data ): void {},
		[ 'language' => $language, 'contract' => $contract ], $observation );
	same( 'processed', $pass['status'], 'Actual maintenance clears physically absent source' );
	same( 1, $pass['dependency_observation']['scope_published'], 'Physical absence really publishes' );
	same( [], Journal::pending( $db ), 'Absence repair acknowledges exact original journal' );
	$commit();
	$checkpoint();
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $missingChildTitle->getPrefixedText(), $missingSourceTitle->getPrefixedText(),
			'removed', $registered );
	}
	echo "WD_GRAPH_SCOPED_EXCLUSIONS=PASS $language mysql\n";

	// The production maintenance entry point itself, not just its
	// explicit preparation API, must consume the prepared local batch.
	$previousUntil = (int)$db->newSelectQueryBuilder()->select( 'wagc_valid_until' )->from( Journal::TABLE )
		->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
		->caller( __METHOD__ )->fetchField();
	$commit();
	$save( $childTitle, '{{Argument|text=Second actual source change}}' );
	$cold( $child->getPageId() );
	$cold( $parent->getPageId() );
	$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
		static fn () => $owner->verifyInstalled( $contract ),
		static function ( string $event, array $data ): void {},
		[ 'language' => $language, 'contract' => $contract ], $observation );
	same( 'processed', $pass['status'], 'Actual maintenance completes real edit' );
	$report = $pass['dependency_observation'];
	same( 'enabled', $report['scope_initial_activation_reason'], 'Actual pass reports enabled scoped publication' );
	same( true, $report['scope_enabled_at_end_of_pass'], 'Intact scope remains enabled through actual repair' );
	echo "WD_GRAPH_SCOPE_ACTIVATION_DIAGNOSTIC=PASS $language mysql\n";
	same( 1, $report['scope_prepared'], 'Actual pass prepares local scope' );
	same( 1, $report['scope_published'], 'Actual pass publishes local scope' );
	same( 1, $report['planner_indexed'], 'Actual pass consumes sealed plan' );
	same( 0, $report['planner_matching'], 'Ordinary full-scan comparison bypassed' );
	same( 0, $report['scope_guard_refusals'], 'No guard refusal for intact proof' );
	same( [], Journal::pending( $db ), 'Actual pass drains journal' );
	same( 1, $report['equivalent_checkpoints'], 'Content-only edit retains the exact reviewed baseline' );
	$commit();
	check( Journal::matchesFence( $db, $contract, time() ), 'Global navigation available BEFORE whole-graph assessment' );
	$carriedUntil = (int)$db->newSelectQueryBuilder()->select( 'wagc_valid_until' )->from( Journal::TABLE )
		->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
		->caller( __METHOD__ )->fetchField();
	check( $carriedUntil <= $previousUntil && $carriedUntil > time(), 'No extension of previous approved deadline' );
	$commit();
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $childTitle->getPrefixedText(), $parentTitle->getPrefixedText(), 'global', $registered );
	}
	$checkpoint();
	if ( $httpLab !== null ) {
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'global', $registered );
		// With the non-v4 reader, a neutral API save is now immediately
		// certified. No private producer or worker is needed for either view.
		$neutralEpoch = Journal::epoch( $db );
		$commit();
		$httpLab->immediateEditorialSave( $childTitle->getPrefixedText(),
			'{{Argument|text=Measured actual body-only edit}}', $parentTitle->getPrefixedText(),
			$httpLab->scopedLogin( $readerName, $password ) );
		$commit();
		same( $neutralEpoch, Journal::epoch( $db ), 'Neutral API edit keeps original graph generation' );
		same( [ $child->getPageId() ], array_column( Journal::pending( $db ), 'page' ),
			'Neutral API save leaves only its own observation to the worker' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Neutral API edit keeps live fence' );
		$commit();
		$bodyPass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $bodyPass['status'], 'Worker consumes the observation after immediate GET' );
		same( [], Journal::pending( $db ), 'Worker acknowledges exact observation' );
		same( $neutralEpoch, Journal::epoch( $db ), 'Worker leaves relationship generation unchanged' );
		same( 0, $bodyPass['dependency_observation']['scope_published'], 'No scope needed for editorial content' );
		$commit();
		// Measure the actual pass from a fresh relation-changing API edit,
		// without prior private preparation/publication or an HTTP probe.
		$measureWorker = static function ( bool $equivalent, array $pages ) use (
			$commit, $cold, $db, $contract, $language, $lifecycleGuard, $observation
		): array {
			$commit();
			foreach ( $pages as $page ) {
				$cold( $page->getPageId() );
			}
			$pending = Journal::pending( $db );
			$previousScope = Publication::load( $db, $contract, time() );
			check( $pending !== [] && !Journal::matchesFence( $db, $contract, time() ) &&
				( $previousScope === null || $previousScope['entries'] !== $pending ),
				'Worker must start from actual pending edit without a published scope' );
			$commit();
			$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit, $lifecycleGuard,
				static function ( string $event, array $data ): void {},
				[ 'language' => $language, 'contract' => $contract ], $observation );
			same( 'processed', $pass['status'], 'Actual worker consumes native API save' );
			$report = $pass['dependency_observation'];
			same( 1, $report['scope_published'], 'Worker itself publishes exactly one scope' );
			same( (int)$equivalent, $report['equivalent_checkpoints'], 'Only equivalent graph carries baseline' );
			if ( !$equivalent ) {
				check( !Journal::matchesFence( $db, $contract, time() ), 'Changed graph needs new reviewed checkpoint' );
			}
			check( is_float( $report['scope_first_published_ms'] ) &&
				$report['scope_first_published_ms'] >= $report['scope_preparation_ms'] &&
				$report['scope_first_published_ms'] <= $pass['elapsed_ms'] &&
				$report['scope_publication_ms'] >= 0, 'Monotonic actual pass measurement' );
			same( [], Journal::pending( $db ), 'Actual worker drains native API edit' );
			$commit();
			$checkpointStart = hrtime( true );
			$seal = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 300,
				$pass, $commit, $lifecycleGuard );
			$checkpointMs = round( ( hrtime( true ) - $checkpointStart ) / 1e6, 3 );
			same( 'checkpoint-written', $seal['status'], 'Actual reviewed checkpoint cycle after API edit' );
			check( Journal::matchesFence( $db, $contract, time() ), 'Actual reviewed checkpoint restored' );
			$commit();
			return [
				'scope_preparation_ms' => $report['scope_preparation_ms'],
				'scope_publication_ms' => $report['scope_publication_ms'],
				'pass_start_to_first_publication_ms' => $report['scope_first_published_ms'],
				'pass_elapsed_ms' => $pass['elapsed_ms'], 'checkpoint_cycle_ms' => $checkpointMs,
			];
		};
		// Actual edge removal must change the first complete view; do not
		// accept a formerly cached parent or an unavailable placeholder.
		$httpLab->directionalEditorialSave( $parentTitle->getPrefixedText(), '{{Argument}}',
			$rootTitle->getPrefixedText(), $httpLab->scopedLogin( $readerName, $password ),
			static function () use ( $commit, $cold, $parent, $child, $root, $prepare, $db, $contract ): void {
				$commit();
				$cold( $parent->getPageId() );
				$cold( $child->getPageId() );
				$cold( $root->getPageId() );
				$prepare();
				check( Journal::pending( $db ) !== [] && !Journal::matchesFence( $db, $contract, time() ),
					'Actual first editorial view takes place before graph repair, not after global fence' );
				$commit();
			}, null, null, 'edge-removal' );
		$reference = $prepare();
		$directional = Publication::load( $db, $contract, time() );
		$commit();
		check( isset( $directional['directional'] ) &&
			in_array( $child->getPageId(), Publication::incomingImpact( $directional ), true ) &&
			!in_array( $parent->getPageId(), Publication::incomingImpact( $directional ), true ),
			'Removing an outgoing edge affects the child, not the edited parent' );
		$httpLab->scopedViews( $parentTitle->getPrefixedText(), $rootTitle->getPrefixedText(),
			'scoped', $registered, $prepare );
		$httpLab->scopedViews( $childTitle->getPrefixedText(), $parentTitle->getPrefixedText(),
			'scoped', $registered, $prepare );
		$began = hrtime( true );
		$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $pass['status'], 'Actual repair after parent removes child' );
		same( 0, $pass['dependency_observation']['equivalent_checkpoints'], 'Changed topology uses full checkpoint assessment' );
		check( !Journal::matchesFence( $db, $contract, time() ), 'Changed edge never carries old baseline forward' );
		$commit();
		$checkpoint();
		$httpLab->scopedViews( $childTitle->getPrefixedText(), $parentTitle->getPrefixedText(),
			'removed', $registered );
		echo 'WD_GRAPH_SCOPED_HTTP_REPAIR ' . json_encode( [
			'language' => $language, 'repair_and_views_ms' => round( ( hrtime( true ) - $began ) / 1e6, 2 ),
			'first_complete_views' => true,
		], JSON_THROW_ON_ERROR ) . "\n";
		// Measure the same ordinary pass on genuine API edge addition and
		// removal. End in the original removed state for subsequent fixtures.
		foreach ( [
			[ 'edge-addition', $parentSource, true ],
			[ 'edge-removal', '{{Argument}}', false ],
		] as [ $case, $source, $present ] ) {
			$httpLab->directionalEditorialSave( $parentTitle->getPrefixedText(), $source,
				$rootTitle->getPrefixedText(), $httpLab->scopedLogin( $readerName, $password ),
				static fn (): array => $measureWorker( false, [ $parent, $child, $root ] ),
				null, null, 'worker-' . $case, [
					'title' => $childTitle->getPrefixedText(), 'parent' => $parentTitle->getPrefixedText(),
					'present' => $present,
				] );
		}
		// Two independent editor sessions commit three saves before one
		// private pass. The second parent save supersedes its earlier token;
		// the child also changes, while the final topology is unchanged.
		$editorA = $httpLab->scopedLogin( $readerName, $password );
		$editorB = $httpLab->scopedLogin( $readerName, $password );
		$first = $httpLab->commitEditorialSave( $parentTitle->getPrefixedText(), $parentSource, $editorA );
		$commit();
		$firstTokens = array_column( Journal::pending( $db ), 'token', 'page' );
		check( isset( $firstTokens[$parent->getPageId()] ), 'First API edit captured' );
		$commit();
		$second = $httpLab->commitEditorialSave( $parentTitle->getPrefixedText(), '{{Argument}}', $editorB );
		same( (int)$first['newrevid'], (int)$second['oldrevid'], 'Second session supersedes actual saved revision' );
		$httpLab->commitEditorialSave( $childTitle->getPrefixedText(),
			'{{Argument|text=Measured grouped native edits}}', $editorA );
		$lastSave = hrtime( true );
		$commit();
		$tokens = array_column( Journal::pending( $db ), 'token', 'page' );
		check( isset( $tokens[$parent->getPageId()], $tokens[$child->getPageId()] ) &&
			$tokens[$parent->getPageId()] !== $firstTokens[$parent->getPageId()],
			'Latest parent token replaces earlier token and distinct child edit remains pending' );
		$commit();
		$batched = $measureWorker( true, [ $parent, $child, $root ] );
		$batchReady = hrtime( true );
		$httpLab->scopedViews( $childTitle->getPrefixedText(), $parentTitle->getPrefixedText(),
			'removed', $editorA );
		$httpLab->scopedViews( $parentTitle->getPrefixedText(), $rootTitle->getPrefixedText(),
			'global', $editorB );
		echo 'WD_GRAPH_GROUPED_EDITORIAL=PASS ' . json_encode( [
			'language' => $language, 'api_saves' => 3, 'sessions' => 2,
			'pending_identities' => count( $tokens ), 'superseded_parent_token' => true,
			'last_save_to_checkpoint_ms' => round( ( $batchReady - $lastSave ) / 1e6, 3 ),
			'final_topology_unchanged' => true, 'scheduler_included' => false,
		] + $batched, JSON_THROW_ON_ERROR ) . "\n";
		// Genuine MovePage: preserve logical identities and use the new
		// title for the moved argument and its child's parent banner.
		$services->getUserGroupManager()->addUserToGroup( $reader, 'sysop' );
		$commit();
		$httpLab->directionalEditorialMove( $moveSourceTitle->getPrefixedText(), $moveDestination->getPrefixedText(),
			$moveParentTitle->getPrefixedText(), $httpLab->scopedLogin( $readerName, $password ),
			static function () use (
				$commit, $cold, $moveChild, $moveSource, $moveParent, $moveDestination, $prepare, $db, $contract
			): void {
				$commit();
				foreach ( [ $moveSource, $moveParent, $moveChild ] as $revision ) {
					$cold( $revision->getPageId() );
				}
				$prepare();
				$scope = Publication::load( $db, $contract, time() );
				check( isset( $scope['directional'] ) && count( $scope['directional']['aliases'] ) === 1,
					'Actual move has a verified fresh old-title alias' );
				same( [], Publication::incomingImpact( $scope ), 'Move preserves all logical incoming relations' );
				$titles = array_column( $scope['directional']['current'], 'title', 'id' );
				same( $moveDestination->getDBkey(), $titles[$moveSource->getPageId()], 'Moved ID has current title' );
				check( Journal::pending( $db ) !== [] && !Journal::matchesFence( $db, $contract, time() ),
					'Actual first renamed view precedes graph repair' );
				$commit();
			} );
		$httpLab->scopedViews( $moveChildTitle->getPrefixedText(), $moveDestination->getPrefixedText(),
			'scoped', $registered, $prepare );
		$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $pass['status'], 'Actual rename metadata repair' );
		same( [], Journal::pending( $db ), 'Rename repair drains exact journal' );
		$commit();
		$checkpoint();
		$httpLab->scopedViews( $moveChildTitle->getPrefixedText(), $moveDestination->getPrefixedText(),
			'global', $registered );
		echo "WD_GRAPH_SCOPED_HTTP=PASS $language mysql\n";
		// Keep the same HTTP/cache session for the later history recovery.
	}

	// The native Core staging workflow also exercises a true move when
	// the Farm-only HTTP harness is disabled. No synthetic page-row update.
	if ( !$httpEnabled ) {
		$moveStatus = $services->getMovePageFactory()->newMovePage( $moveSourceTitle, $moveDestination )
			->move( $user, 'Fixture directional move', true );
		check( $moveStatus->isOK(), 'Native fixture move with redirect' );
		$flush();
		foreach ( [ $moveSource, $moveParent, $moveChild ] as $revision ) {
			$cold( $revision->getPageId() );
		}
		$reference = $prepare();
		$scope = Publication::load( $db, $contract, time() );
		check( isset( $scope['directional'] ) && count( $scope['directional']['aliases'] ) === 1,
			'Actual move has a verified fresh old-title alias' );
		same( [], Publication::incomingImpact( $scope ), 'Actual rename preserves typed topology' );
		check( Journal::pending( $db ) !== [] && !Journal::matchesFence( $db, $contract, time() ),
			'Native move is still pending' );
		$commit();
		$current = $services->getRevisionLookup()->getRevisionByTitle( $moveDestination, 0, IDBAccessObject::READ_LATEST );
		check( $current && $current->getPageId() === $moveSource->getPageId(), 'Native move preserves the exact page ID' );
		$commit();
		foreach ( [ [ $moveDestination, $current, $moveParentTitle ], [ $moveChildTitle, $moveChild, $moveDestination ] ] as $case ) {
			$reference = $prepare();
			$output = $render( $case[0], $case[1]->getId() );
			check( str_contains( $output->getText(), $case[2]->getPrefixedText() ) ||
				str_contains( $output->getText(), $case[2]->getDBkey() ), 'Actual current parent title before rename repair' );
			check( !str_contains( $output->getText(), 'wk-graph-navigation-unavailable' ),
				'Actual native move does not block unrelated incoming navigation' );
			same( 0, $output->getCacheExpiry(), 'Native move proof is not cacheable' );
		}
		$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $pass['status'], 'Actual native rename repair' );
		same( [], Journal::pending( $db ), 'Actual rename repair drains journal' );
		same( 1, $pass['dependency_observation']['equivalent_checkpoints'], 'Pure move retains reviewed baseline' );
		$commit();
		check( Journal::matchesFence( $db, $contract, time() ), 'Global read ready before full assessment after pure move' );
		$commit();
		$checkpoint();
		echo "WD_GRAPH_DIRECTIONAL_MOVE=PASS $language mysql\n";
	}

	// A real ordinary repair must still work with SELECT revoked.
	// Keep the fixture's global authority lifecycle explicit; do not
	// restore the optional view until the fallback and checkpoint pass.
	$identityAdmin = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$identityAdmin->query( "REVOKE SELECT ON $identityView FROM '$identityUser'@'localhost'" );
	try {
		$save( $childTitle, '{{Argument|text=Verified fallback without metadata access}}' );
		$cold( $child->getPageId() );
		$cold( $parent->getPageId() );
		$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $pass['status'], 'Real maintenance survives optional SELECT refusal' );
		same( 0, $pass['dependency_observation']['scope_published'], 'No local proof without metadata access' );
		same( 0, $pass['dependency_observation']['planner_indexed'], 'No index trust after grant revocation' );
		same( 1, $pass['dependency_observation']['planner_fallback'], 'Ordinary verified scan in the same pass' );
		same( [], Journal::pending( $db ), 'Fallback acknowledges only genuinely repaired dirty entries' );
		$commit();
		$checkpoint();
		same( 'candidate', $read()['status'], 'Global reader restored after verified fallback' );
		$commit();
		echo "WD_RESTRICTED_IDENTITY_FALLBACK=PASS $language mysql\n";
	} finally {
		$identityAdmin->query( "GRANT SELECT ON $identityView TO '$identityUser'@'localhost'" );
		$identityAdmin->close();
	}
	// Reproduce a persistently active wiki: one ordinary verified write
	// without the optional index writer leaves a retained generation stale.
	// Subsequent passes always contain editorial work, but after their real
	// checkpoint the SAME audit can recertify without waiting for idle.
	$runActivePass = static function ( string $body, bool $observe ) use (
		$save, $childTitle, $cold, $child, $parent, $db, $language, $contract, $commit,
		$lifecycleGuard, $observation
	): array {
		$save( $childTitle, '{{Argument|text=' . $body . '}}' );
		$cold( $child->getPageId() );
		$cold( $parent->getPageId() );
		$pass = ArgumentGraphMaintenancePass::run( $db, 1, 0, 0, $commit, $lifecycleGuard,
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observe ? $observation : null );
		same( 'processed', $pass['status'], 'Active fixture completes editorial repair' );
		same( [], Journal::pending( $db ), 'Active fixture acknowledges actual edit' );
		$commit();
		$checkpointResult = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 300,
			$pass, $commit, $lifecycleGuard );
		same( 'checkpoint-written', $checkpointResult['status'], 'Global checkpoint precedes optional audit' );
		return [ $pass, $checkpointResult ];
	};
	$runActivePass( 'Index observer omitted for a verified edit', false );
	$stale = $observation->runLocked( 'status' );
	check( !$stale['generation_matches_observed'] && $stale['seal']['retained_candidate'],
		'Actual ordinary write leaves a stale retained index' );
	[ $activePass, $activeCheckpoint ] = $runActivePass( 'Active wiki edit before a superseding change', true );
	same( null, $activePass['dependency_observation']['seal_audit_status'], 'No full audit before checkpoint' );
	$save( $childTitle, '{{Argument|text=Superseding edit before recertification}}' );
	$cold( $child->getPageId() );
	$cold( $parent->getPageId() );
	$dirtyBeforeAudit = Journal::pending( $db );
	check( $dirtyBeforeAudit !== [], 'Actual new edit supersedes checkpoint' );
	$commit();
	$recert = ArgumentGraphMaintenancePass::recertifyAfterCheckpoint( $db, $contract,
		$activePass, $activeCheckpoint, $observation, $commit, $lifecycleGuard,
		static function ( string $event, array $data ): void {
			throw new LogicException( 'No recertification event with pending edits' );
		} );
	same( $activePass, $recert, 'New edit defers optional audit' );
	same( $dirtyBeforeAudit, Journal::pending( $db ), 'Deferred audit leaves exact tokens untouched' );
	$commit();
	[ $activePass, $activeCheckpoint ] = $runActivePass( 'Active wiki next edit with stale retained index', true );
	same( null, $activePass['dependency_observation']['seal_audit_status'], 'Still no audit before publication' );
	$epochBeforeAudit = Journal::epoch( $db );
	$commit();
	$recertProgress = null;
	$recert = ArgumentGraphMaintenancePass::recertifyAfterCheckpoint( $db, $contract,
		$activePass, $activeCheckpoint, $observation, $commit, $lifecycleGuard,
		static function ( string $event, array $data ) use ( &$recertProgress ): void {
			same( 'maintenance-dependency-recertification', $event, 'One distinct post-publication event' );
			$recertProgress = $data;
		} );
	$recertReport = $recert['dependency_observation'];
	same( 'sealed', $recertReport['seal_audit_status'], 'Active pass recertifies retained index: ' .
		json_encode( $recertReport, JSON_THROW_ON_ERROR ) );
	check( $recertReport['generation_matches_observed'] && $recertReport['seal']['planner_current'],
		'Actual generation and planner seal are current' );
	same( $recertReport, $recertProgress, 'Existing final report includes recertification' );
	same( $epochBeforeAudit, Journal::epoch( $db ), 'Optional audit never advances graph epoch' );
	same( [], Journal::pending( $db ), 'Optional audit never acknowledges unrelated edits' );
	check( Journal::matchesFence( $db, $contract, time() ), 'Already published global checkpoint remains live' );
	$commit();
	echo "WD_GRAPH_ACTIVE_INDEX_RECERTIFICATION=PASS $language mysql\n";
	// Parked index recovery must remain exceptional: normal maintenance
	// refuses >256 differences, and the explicit path keeps finite bounds.
	$extraIndexRows = static function ( int $count, int $sources ) use ( $db, $commit ): void {
		$rows = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = [
				'wdi_source' => 4000000000 + $i % $sources, 'wdi_namespace' => NS_MAIN,
				'wdi_title' => 'Fixture_extra_' . $i, 'wdi_page' => 0, 'wdi_reason' => 'target',
			];
		}
		foreach ( array_chunk( $rows, 100 ) as $chunk ) {
			$db->insert( ArgumentGraphDependencyIndex::TABLE, $chunk, __METHOD__ );
		}
		$commit();
	};
	$extraIndexRows( 1025, 1025 );
	$normalRefusal = $observation->runLocked( 'seal-audit', 50, false, true, true );
	same( 'seal-recovery-budget-or-shape', $normalRefusal['detail']['reason'],
		'Ordinary audit keeps the tight recovery limit' );
	$explicitRefusal = $observation->runLocked( 'seal-recover' );
	same( 'seal-recovery-budget-or-shape', $explicitRefusal['detail']['reason'],
		'Explicit recovery refuses beyond its source budget' );
	check( $explicitRefusal['seal']['audit_parked'], 'Beyond-budget rows are still parked' );
	$db->delete( ArgumentGraphDependencyIndex::TABLE, [ $db->expr( 'wdi_source', '>=', 4000000000 ) ], __METHOD__ );
	same( 1025, $db->affectedRows(), 'No partial explicit recovery on refusal' );
	$commit();
	$extraIndexRows( 257, 40 );
	$normalRefusal = $observation->runLocked( 'seal-audit', 50, false, true, true );
	same( 'seal-recovery-budget-or-shape', $normalRefusal['detail']['reason'],
		'Normal recovery still refuses the wider exact delta' );
	check( $normalRefusal['seal']['audit_parked'], 'Wide recovery is parked until explicitly selected' );
	$fixed = $observation->runLocked( 'seal-recover' );
	same( 'sealed', $fixed['detail']['status'], 'Explicit recovery repairs parked exact delta' );
	same( [ 'sources' => 40, 'inserted' => 0, 'deleted' => 257 ], $fixed['detail']['recovery'],
		'Only exact differing rows repaired across bounded source batches' );
	check( $fixed['generation_matches_observed'] && $fixed['seal']['planner_current'],
		'Explicit recovery establishes exact current generation and seal' );
	$verified = $observation->runLocked( 'audit' );
	same( 'matching', $verified['detail']['status'], 'Full independent follow-up row audit' );
	same( $epochBeforeAudit, Journal::epoch( $db ), 'Explicit index repair never advances graph epoch' );
	same( [], Journal::pending( $db ), 'Explicit repair does not acknowledge or create journal entries' );
	check( Journal::matchesFence( $db, $contract, time() ), 'Global reader fence remains valid' );
	$commit();
	echo "WD_GRAPH_EXPLICIT_INDEX_RECOVERY=PASS $language mysql\n";
	// Actual partial history merge, then an editorial relation change
	// while the exceptional global marker is still pending. No synthetic
	// Journal::invalidateAll call is used to establish this quarantine.
	$historySourceId = $historyLatest->getPageId();
	$historyDestinationId = $historyDestination->getPageId();
	$children = static function ( int $parentId ) use ( $db, $commit ): array {
		$ids = array_map( 'intval', $db->newSelectQueryBuilder()->select( 'wage_child' )
			->from( GraphStore::EDGES )->where( [ 'wage_parent' => $parentId ] )
			->orderBy( [ 'wage_type', 'wage_position' ] )->caller( __METHOD__ )->fetchFieldValues() );
		$commit();
		return $ids;
	};
	same( [ $historyOldChild->getPageId() ], $children( $historySourceId ), 'Original current source relation' );
	same( [], $children( $historyDestinationId ), 'Destination initially has no relation' );
	same( [], Journal::pending( $db ), 'Actual merge starts from clean graph' );
	$commit();
	if ( $httpLab !== null ) {
		// Populate the old relation in both skins, both viewer classes
		// and saved-page API before the actual revision reassignment.
		$httpLab->scopedViews( 'WD reviewed history old child', $historySourceTitle->getPrefixedText(),
			'global', $registered );
		$httpLab->scopedViews( 'WD reviewed history new child', $historySourceTitle->getPrefixedText(),
			'removed', $registered );
	}
	$merge = $services->getMergeHistoryFactory()->newMergeHistory(
		Title::makeTitle( NS_MAIN, $historySourceTitle->getDBkey() ),
		Title::makeTitle( NS_MAIN, $historyDestinationTitle->getDBkey() ), '20010101000000' );
	check( $merge->merge( $user, 'Graph partial history recovery fixture' )->isOK(), 'Actual partial history merge' );
	same( 1, $merge->getMergedRevisionCount(), 'Only earlier revision reassigned' );
	$flush();
	same( $historyDestinationId, (int)$db->newSelectQueryBuilder()->select( 'rev_page' )->from( 'revision' )
		->where( [ 'rev_id' => $historyFirst->getId() ] )->caller( __METHOD__ )->fetchField(),
		'Historical revision really transferred' );
	same( $historyLatest->getId(), (int)$db->newSelectQueryBuilder()->select( 'page_latest' )->from( 'page' )
		->where( [ 'page_id' => $historySourceId ] )->caller( __METHOD__ )->fetchField(),
		'Merge preserves current source revision' );
	same( $historyDestination->getId(), (int)$db->newSelectQueryBuilder()->select( 'page_latest' )->from( 'page' )
		->where( [ 'page_id' => $historyDestinationId ] )->caller( __METHOD__ )->fetchField(),
		'Merge preserves destination current revision' );
	$mergeTokens = Journal::pending( $db );
	same( -2, $mergeTokens[0]['namespace'] ?? null, 'Actual history reassignment quarantines graph' );
	$commit();
	same( 'unavailable', $read()['status'], 'Global history quarantine closes independent reader' );
	$commit();
	$editedHistory = $save( Title::makeTitle( NS_MAIN, $historySourceTitle->getDBkey() ),
		'{{Argument|justifications={{Justification|page=WD reviewed history new child}}}}' );
	same( $historySourceId, $editedHistory->getPageId(), 'Current editorial edit retains source page' );
	$cold( $historySourceId );
	$cold( $historyDestinationId );
	$cold( $historyOldChild->getPageId() );
	$cold( $historyNewChild->getPageId() );
	$mergeTokens = Journal::pending( $db );
	same( -2, $mergeTokens[0]['namespace'] ?? null, 'Current edit cannot clear exceptional marker' );
	check( count( $mergeTokens ) > 1, 'Actual local edit recorded alongside global marker' );
	$commit();
	if ( $httpLab !== null ) {
		// Neither cached old HTML nor an apparently independent page
		// can inherit authority from a global history quarantine.
		$httpLab->scopedViews( 'WD reviewed history old child', $historySourceTitle->getPrefixedText(),
			'closed', $registered );
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'closed', $registered );
	}
	same( 'discrepancies', $recover()['reason'], 'Final publication refuses old relation state' );
	same( $mergeTokens, Journal::pending( $db ), 'Refused publication leaves actual capture intact' );
	$commit();
	$healthy = (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $independentParent->getPageId() ] )->caller( __METHOD__ )->fetchRow();
	$commit();
	$began = hrtime( true );
	$repairedHistory = GraphRepairBatch::repairQuarantine( $language, 100000 );
	same( 'quarantine-candidates-repaired', $repairedHistory['status'], 'Selective repair of actual history and edit: ' .
		json_encode( $repairedHistory, JSON_THROW_ON_ERROR ) );
	same( $mergeTokens, Journal::pending( $db ), 'Repair retains exact global and local history tokens' );
	$repairEpoch = Journal::epoch( $db );
	$commit();
	same( [ $historyNewChild->getPageId() ], $children( $historySourceId ), 'New current relation staged' );
	same( [], $children( $historyDestinationId ), 'Historical transfer does not create destination current relation' );
	same( $healthy, (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $independentParent->getPageId() ] )->caller( __METHOD__ )->fetchRow(),
		'Unrelated staged state remains byte-for-byte unchanged' );
	$commit();

	// Simulate a cancelled invocation after the repair committed, but
	// before publication. No report/cursor is reused by the next attempt.
	// This is an interruption boundary, not a process-kill experiment.
	try {
		$recover( 100000, static function ( array $report ): void {
			throw new RuntimeException( 'fixture-recovery-interrupted' );
		} );
		throw new LogicException( 'Expected fixture interruption' );
	} catch ( RuntimeException $error ) {
		same( 'fixture-recovery-interrupted', $error->getMessage(), 'Only deliberate interruption caught' );
	}
	same( $mergeTokens, Journal::pending( $db ), 'Interrupted invocation preserves all exact tokens' );
	same( $repairEpoch, Journal::epoch( $db ), 'Interrupted audit does not advance repair epoch' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'No publication across interruption' );
	$commit();
	same( 'quarantine-no-repair-needed', GraphRepairBatch::repairQuarantine( $language, 100000 )['status'],
		'Fresh retry does not rewrite matching states' );
	$reopened = new ArgumentGraphDependencyObservationInstallation( $db, $token,
		$installed['database_sha256'], $contract );
	$recoveredPass = $runRecovery( $reopened );
	same( 'processed', $recoveredPass['status'], 'Actual reviewed one-shot recovers after interruption: ' .
		json_encode( $recoveredPass, JSON_THROW_ON_ERROR ) );
	same( 0, $recoveredPass['processed_sources'], 'Resumption never rewrites matching graph' );
	$recoveredHistory = $recoveredPass['quarantine_publication'];
	same( 'quarantine-recovered', $recoveredHistory['status'], 'Fresh history recovery after interruption: ' .
		json_encode( $recoveredHistory, JSON_THROW_ON_ERROR ) );
	echo "WD_GRAPH_QUARANTINE_REVIEWED_PASS=PASS $language mysql\n";
	same( count( $mergeTokens ), $recoveredHistory['acknowledged'], 'Exact original global and local tokens acknowledged' );
	same( [], Journal::pending( $db ), 'Actual history recovery commits clean journal' );
	same( $repairEpoch + count( $mergeTokens ), Journal::epoch( $db ), 'Fresh publication binds acknowledgement epoch' );
	$commit();
	check( $reopened->runLocked( 'status' )['seal']['planner_current'], 'Actual index recertified after history recovery' );
	same( 'candidate', $read()['status'], 'Independent reader restored after history recovery' );
	$commit();
	$repairAndRetryMs = round( ( hrtime( true ) - $began ) / 1e6, 3 );
	$historyHttpMs = null;
	if ( $httpLab !== null ) {
		$firstViews = hrtime( true );
		// No purge or manual cache cleanup between publication and
		// these first real requests. Check the original warm session.
		$httpLab->scopedViews( 'WD reviewed history old child', $historySourceTitle->getPrefixedText(),
			'removed', $registered );
		$httpLab->scopedViews( 'WD reviewed history new child', $historySourceTitle->getPrefixedText(),
			'global', $registered );
		$httpLab->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			'global', $registered );
		$historyHttpMs = round( ( hrtime( true ) - $firstViews ) / 1e6, 3 );
		echo "WD_GRAPH_QUARANTINE_HISTORY_HTTP=PASS $language mysql\n";
	}
	$oldHtml = $render( Title::newFromText( 'WD reviewed history old child' ), $historyOldChild->getId() )->getText();
	$newHtml = $render( Title::newFromText( 'WD reviewed history new child' ), $historyNewChild->getId() )->getText();
	$hasHistoryParent = static fn ( string $html ): bool =>
		str_contains( $html, $historySourceTitle->getPrefixedText() ) ||
		str_contains( $html, $historySourceTitle->getDBkey() );
	check( !$hasHistoryParent( $oldHtml ) && !str_contains( $oldHtml, 'wk-graph-navigation-unavailable' ),
		'First native rendering of old child does not show obsolete relation' );
	check( $hasHistoryParent( $newHtml ) && !str_contains( $newHtml, 'wk-graph-navigation-unavailable' ),
		'First native rendering of new child shows current relation' );
	$commit();
	echo 'WD_GRAPH_QUARANTINE_HISTORY_RECOVERY ' . json_encode( [
		'language' => $language, 'tokens' => count( $mergeTokens ),
		'processed_sources' => $repairedHistory['processed_sources'],
		'repair_and_retry_ms' => $repairAndRetryMs,
		'state_boundary_ms' => $recoveredHistory['state_boundary_ms'],
		'interrupted_before_publication' => true, 'http' => $historyHttpMs !== null,
		'first_views_ms' => $historyHttpMs,
	], JSON_THROW_ON_ERROR ) . "\n";
	echo "WD_GRAPH_QUARANTINE_HISTORY_RECOVERY=PASS $language mysql\n";
	$httpLab?->close();
	$httpLab = null;


	// Real graph gate + native reviewed migration on the same restricted
	// disposable MariaDB fixture. No synthetic health success callback,
	// no production checkpoint or write entrypoint is introduced.
	$refresh = static function () use ( $db, $owner, $contract, $commit, $observation, $language, $checkpoint ): void {
		$result = ArgumentGraphMaintenancePass::run( $db, 2, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $result['status'], 'Actual migration fixture repair: ' .
			json_encode( array_intersect_key( $result, array_flip( [ 'status', 'reason', 'rounds', 'processed_sources', 'acknowledged' ] ) ), JSON_THROW_ON_ERROR ) );
		same( [], Journal::pending( $db ), 'Actual worker acknowledges exact tokens' );
		$commit();
		$checkpoint();
	};
	$target = $independentTitle->getText();
	$label = $config['childDisplayTitleParam'];
	$oldText = '{{Argument|justifications={{Justification|page=' . $target . '|' . $label . '=' . $target . '}}}}';
	$newText = '{{Argument|justifications={{Justification|page=' . $target . '}}}}';
	$seed = $save( $independentParentTitle, $oldText );
	$cold( $seed->getPageId() );
	$cold( $independent->getPageId() );
	$refresh();
	$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
	// Dedicated registered bot in this disposable database only.
	$bot = User::newSystemUser( 'Wikirobot', [ 'steal' => false ] );
	check( $bot !== null, 'Disposable migration bot exists' );
	$services->getUserGroupManager()->addUserToGroup( $bot, 'bot' );
	$botContext = new RequestContext();
	$botContext->setUser( $bot );
	$commit();
	$writer = new \MediaWiki\Extension\Wikidebates\ArgumentTargetMaintenance( $botContext, false, true );
	$cursor = $seed->getPageId() - 1;
	$preview = $writer->previewDisplayedTitleBatch( $wiki, $cursor, 1 );
	same( 1, $preview['candidate_removals'], 'Exact direct label eligible in certified graph' );
	$gate = new \MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationGraphGate( $wiki );
	check( !$gate( 'after', $seed->getPageId(), $seed->getId() ), 'Unbound after observation refused' );
	same( [ 'reason' => 'wrong-phase' ], $gate->diagnostic(), 'Unbound gate diagnostic' );
	$wrong = new \MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationGraphGate( $wiki );
	check( !$wrong( 'before', $seed->getPageId(), $seed->getId() + 1 ), 'Wrong source revision refused' );
	same( 'source-not-current-certified-candidate', $wrong->diagnostic()['reason'], 'Precise refusal for wrong source revision' );
	same( null, $wrong->beforeEvidence(), 'Refusal never creates a before proof' );
	same( [ 'status' => 'not-saved', 'revision' => $seed->getId() ],
		$writer->inspectDisplayedTitleAttempt( $preview['pages'][0] ), 'Read-only recovery sees exactly old revision' );
	$events = [];
	$result = $writer->executeReviewedDisplayedTitleBatch( $wiki, $cursor, 1, $preview['review_sha256'],
		$gate, static function ( array $event ) use ( &$events ): void { $events[] = $event; } );
	if ( $result['status'] !== 'post-save-health-refused' ) {
		// MediaWiki intentionally catches deferred exceptions outside PHPUnit.
		// This guarded disposable lab has only synthetic pages and accounts.
		fwrite( STDERR, 'WD_MIGRATION_RESULT=' . json_encode( $events, JSON_THROW_ON_ERROR ) . "\n" );
		foreach ( [ 'exception', 'DeferredUpdates' ] as $channel ) {
			$logfile = $temporary . '/migration-' . $channel . '.log';
			if ( is_file( $logfile ) ) {
				fwrite( STDERR, "WD_MIGRATION_LOG $channel\n" . substr( file_get_contents( $logfile ), -24000 ) . "\n" );
			}
		}
	}
	same( 'post-save-health-refused', $result['status'], 'A committed migration waits for a new certified graph' );
	same( 1, $result['saved'], 'Committed edit counted' );
	same( $cursor, $result['resume_after'], 'No advancement before graph repair and proof' );
	same( [ 'attempt', 'result' ], array_column( $events, 'type' ), 'Exact committed edit receipt' );
	$newRevision = $events[1]['new_revision'];
	$recordedBefore = $gate->beforeEvidence();
	check( $recordedBefore !== null, 'Durable before observation available after stopped save' );
	same( [ 'status' => 'committed', 'revision' => $newRevision ],
		$writer->inspectDisplayedTitleAttempt( $events[0] ), 'Recovery identifies exact native bot commit' );
	$reopenedGate = new \MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationGraphGate( $wiki );
	check( !$reopenedGate->verifyRecordedAfter( $recordedBefore, $seed->getPageId(), $newRevision ),
		'Recovery does not accept a dirty graph' );
	check( $newRevision > $seed->getId(), 'Real native revision advanced' );
	$revision = $services->getRevisionLookup()->getRevisionById( $newRevision, IDBAccessObject::READ_LATEST );
	same( $seed->getId(), $revision->getParentId(), 'Exact native predecessor' );
	same( $newText, $revision->getContent( SlotRecord::MAIN )->getText(), 'Exact omitted label, no other edit' );
	same( 'Wikirobot', $revision->getUser()->getName(), 'Exact migration author' );
	same( $bot->getId(), $revision->getUser()->getId(), 'Exact registered bot identity' );
	same( $language === 'fr' ? 'Suppression du paramètre « titre-affiché » identique au nom de la page (simplification du wikicode)' :
		'Removal of the "displayed-title" parameter identical to the page name (wikitext simplification)', $revision->getComment()->text, 'Exact migration summary in wiki language' );
	// Use a fresh primary observation of the exact native edit (not a
	// categorization row associated with the same revision). RecentChange
	// notification is native POSTSEND work, so finish the ordinary deferred
	// updates at this disposable CLI request boundary before inspection.
	$flush();
	$rcDb = $services->getConnectionProvider()->getPrimaryDatabase();
	$rcFlags = $rcDb->newSelectQueryBuilder()
		->select( 'rc_bot' )->from( 'recentchanges' )->where( [
			'rc_source' => 'mw.edit', 'rc_cur_id' => $seed->getPageId(),
			'rc_this_oldid' => $newRevision, 'rc_last_oldid' => $seed->getId(),
		] )->caller( __METHOD__ )->fetchFieldValues();
	if ( array_map( 'intval', $rcFlags ) !== [ 1 ] ) {
		// Distinguish no native RC record from a mismatched source, parent
		// or flag. Only the disposable fixture's scalar identifiers are logged.
		$rows = [];
		foreach ( $rcDb->newSelectQueryBuilder()
			->select( [ 'rc_cur_id', 'rc_this_oldid', 'rc_last_oldid', 'rc_source', 'rc_bot' ] )
			->from( 'recentchanges' )->where( [ 'rc_cur_id' => $seed->getPageId() ] )
			->orderBy( 'rc_id', 'DESC' )->limit( 20 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$rows[] = (array)$row;
		}
		fwrite( STDERR, 'WD_MIGRATION_RC_DIAGNOSTIC=' . json_encode( [
			'page' => $seed->getPageId(), 'old_revision' => $seed->getId(),
			'new_revision' => $newRevision, 'recentchanges' => $rows,
		], JSON_THROW_ON_ERROR ) . "\n" );
	}
	same( [ 1 ], array_map( 'intval', $rcFlags ), 'Exactly one native edit recentchanges row is bot-marked' );
	$commit();
	check( Journal::pending( $db ) !== [], 'Native capture must record the title-only edit' );
	$commit();
	$cold( $seed->getPageId() );
	$cold( $independent->getPageId() );
	$refresh();
	check( $reopenedGate->verifyRecordedAfter( $recordedBefore, $seed->getPageId(), $newRevision ),
		'Independent reopened gate validates durable before evidence' );
	// Simulate provenance from a predecessor deployment; the current proof
	// still must pass every live contract, parser and storage check.
	$previousDeployment = array_replace( $recordedBefore, [ 'contract' => hash( 'sha256', 'previous deployment' ) ] );
	check( $reopenedGate->verifyRecordedAfter( $previousDeployment, $seed->getPageId(), $newRevision ),
		'Recovery accepts an independently certified unchanged projection after a contract renewal' );
	$previousDeployment['edges'] = hash( 'sha256', 'different edges' );
	check( !$reopenedGate->verifyRecordedAfter( $previousDeployment, $seed->getPageId(), $newRevision ),
		'Recovery still refuses changed edges across deployments' );
	same( 'projection-changed', $reopenedGate->diagnostic()['reason'], 'Changed projection diagnostic' );
	check( !$reopenedGate->verifyRecordedAfter( $recordedBefore, $seed->getPageId(), $newRevision + 1 ),
		'Recovery refuses other revision' );
	check( $gate( 'after', $seed->getPageId(), $newRevision ), 'Fresh independently witnessed graph is equivalent: ' . $gate->lastStatus() );
	same( 'after-verified', $gate->lastStatus(), 'Actual post-edit proof completed' );
	same( [ 'reason' => 'verified' ], $gate->diagnostic(), 'Successful proof diagnostic' );
	same( 'candidate', $read()['status'], 'Unchanged child has complete current parent navigation' );
	$commit();
	same( 0, $writer->previewDisplayedTitleBatch( $wiki, $cursor, 1 )['candidate_removals'], 'Clean source has no residual candidate' );
	same( 'review-mismatch', $writer->executeReviewedDisplayedTitleBatch( $wiki, $cursor, 1,
		$preview['review_sha256'], $gate, static function (): void { throw new RuntimeException( 'Replay attempted a write' ); } )['status'],
		'No duplicate revision after recovery' );
	$commit();
	echo "WD_REDUNDANT_TITLE_NATIVE_GRAPH_GATE=PASS $language mysql\n";

	// Real clean-produced semantic cache proof, first unaffected dirty
	// scope and then a newer clean epoch. Existing real publication/writer,
	// no extra index, cache or synthetic checkpoint authority.
	check( GraphRenderCache::semanticEnabled(), 'Explicit disposable semantic proof enabled' );
	$prepareLocal = static function () use ( $observation ): ArgumentGraphNavigationImpact {
		$result = ArgumentGraphNavigationImpact::prepareReviewed( $observation, 10 );
		same( 'prepared', $result['status'], 'Reviewed compact producer prepares exact scope' );
		same( true, $result['local_adjacency'], 'Uses direct incoming delta, no descendant expansion' );
		$reference = $result['reference'];
		same( 'published', $reference->publishReviewed()['status'], 'Actual local proof atomically published' );
		return $reference;
	};
	$output = $render( $independentTitle, $independent->getId() );
	$proof = $output->getExtensionData( GraphRenderCache::DATA_KEY );
	same( GraphRenderCache::SEMANTIC_PROOF_VERSION, $proof['version'] ?? null, 'Actual parser records v4 proof' );
	if ( $httpEnabled ) {
		// Keep the existing router's exact /tmp/wikidebates-<nonce>/graph-http
		// private path guard. Preserve baseline files under a sibling name.
		check( rename( $temporary . '/graph-http', $temporary . '/graph-http-before-semantic' ),
			'Preserve closed baseline and create a fresh guarded HTTP state' );
		$httpLab = new WDGraphHttpLab( $temporary, MW_INSTALL_PATH, $testSocket, $testDatabase,
			$language, $review, $independentParentTitle->getDBkey(), $contract );
		$httpLab->setFlag( 'semantic-cache', true );
		$registered = $httpLab->scopedLogin( $readerName, $password );
		$httpLab->warm( $independentTitle->getPrefixedText(), [ $independentParentTitle->getPrefixedText() ],
			[ 'wk-graph-navigation-unavailable' ] );
	}
	$subjectId = $independent->getPageId();
	$subjectRevision = $independent->getId();
	$touched = $db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
		->where( [ 'page_id' => $subjectId ] )->caller( __METHOD__ )->fetchField();
	$commit();
	$admit = static fn ( array $stamp ): bool =>
		GraphRenderCache::admits( $stamp, $independentTitle, $subjectId, $subjectRevision, $touched, 'page-view' );
	$measure = static function ( callable $operation ): array {
		$samples = [];
		for ( $i = 0; $i < 9; $i++ ) {
			$start = hrtime( true );
			check( $operation(), 'Measured operation remains correct' );
			$samples[] = ( hrtime( true ) - $start ) / 1e6;
		}
		sort( $samples, SORT_NUMERIC );
		return [ 'median_ms' => $samples[4], 'max_ms' => $samples[8], 'n' => count( $samples ) ];
	};
	$timings = [ 'same_epoch' => $measure( static fn () => $admit( $proof ) ) ];
	$reads = [];
	$counter = $services->getHookContainer()->scopedRegister( 'getUserPermissionsErrors',
		static function ( $title, $viewer, $action, &$result ) use ( &$reads ): bool {
			if ( $action === 'read' ) {
				$reads[$title->getDBkey()][] = $viewer->isRegistered();
			}
			return true;
		} );
	try {
		check( $admit( $proof ), 'Original clean semantic cache is admissible' );
		foreach ( $proof['nodes'] as $node ) {
			same( [ false, true ], $reads[$node['title']] ?? [], 'One public and one viewer check per node' );
		}
	} finally { $counter = null; }
	check( !GraphRenderCache::admits( $proof, $independentTitle, $subjectId, $subjectRevision,
		'20000101000000', 'page-view' ), 'Same epoch still checks the exact subject touch' );
	$missing = $proof;
	$missing['nodes'] = array_values( array_filter( $proof['nodes'], static fn ( $node ) => $node['id'] !== $subjectId ) );
	check( !$admit( $missing ), 'A semantic proof cannot omit the subject' );
	$commit();
	$repairScoped = static function ( ArgumentGraphNavigationImpact $reference ) use ( $observation, $commit ): void {
		$planner = $observation->plannerSeal();
		$result = $reference->runPublishedReviewed( 10, static function (
			IDatabase $connection, int $before, int $after, array $ids
		) use ( $planner ): void {
			same( 'synchronized', ArgumentGraphDependencyIndex::synchronizeForObservation( $connection, $before, $after, $ids ),
				'Actual reviewed writer updates dependency rows' );
			$planner->finish( $connection, $before, $after, true );
		} );
		same( 'reconciled-candidates', $result['status'], 'Actual scoped semantic repair' );
		$commit();
	};
	// Exact unchanged revision: the sealed producer revalidates the
	// relation projection independently of the old parser observation.
	// The relation lifetime is permanent without renewing the reader.
	$reuseId = $independentParent->getPageId();
	$directReuse = $db->doAtomicSection( __METHOD__, static fn () =>
		GraphStore::preparePage( $reuseId, true, true, true, true ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( 'reviewed-reuse', $directReuse['origin'], 'Exact previously reviewed source reused' );
	same( 0, $directReuse['template_evidence']['calls'], 'No template parser calls on reused source' );
	same( GraphCandidate::LITERAL_VALID_UNTIL, $directReuse['candidate']->validUntil,
		'Independent literal evidence has no parser expiry' );
	$freshReference = GraphStore::preparePage( $reuseId, true, true, true );
	$commit();
	same( $freshReference['candidate']->edges, $directReuse['candidate']->edges,
		'Reused exact relation rows match separate private reconstruction' );
	same( null, GraphLiteralEvidence::staticModels( '{{Argument|text={{REVISIONID}}}}', $language ),
		'Dynamic unrelated field cannot use whole-source shortcut' );
	same( '{{Argument}}', GraphLiteralEvidence::relationSource( '{{Argument|text={{REVISIONID}}}}', $language ),
		'Graph projection never evaluates a dynamic editorial field' );
	same( '{{Argument}}', GraphLiteralEvidence::relationSource(
		'{{Argument|summary={{WD editorial summary text|text={{Argument}}}}|keywords=[[Ordinary link]]}}', $language ),
		'Graph input is defined by the canonical relation fields, not by any editorial field list' );
	same( null, GraphLiteralEvidence::relationSource(
		'{{Argument|justifications={{Justification|page=WD {{REVISIONID}}}}}}', $language ),
		'Actually dynamic relation fields keep the native parser path' );
	check( GraphLiteralEvidence::sameRelations(
		GraphLiteralEvidence::project( $newText, $language ),
		GraphLiteralEvidence::project( str_replace( 'page=' . $target, 'page=' . $target . '|' . $label . '=New display label', $newText ), $language ) ),
		'Changing a displayed child label leaves typed targets unchanged' );
	same( [ 'Argument' ], GraphLiteralEvidence::staticModels( '{{Argument|summary=Text with [[Ordinary link]]}}', $language ),
		'Literal link in an unrelated field does not add a relation model' );
	same( [ 'Argument', 'WD editorial summary text' ], GraphLiteralEvidence::staticModels(
		'{{Argument|summary=Text {{Template:WD editorial summary text}}}}', $language ),
		'Explicit transclusion contributes its exact model dependency' );
	same( null, GraphLiteralEvidence::staticModels( '{{Argument|summary={{Template:Argument}}}}', $language ),
		'A nested relation model is not editorial text' );
	same( [ 'Argument', 'WD editorial summary text' ], GraphLiteralEvidence::staticModels(
		'{{Argument|summary={{WD editorial summary text|text=Words|source=[[Ordinary link]]}}}}', $language ),
		'Literal editorial parameters contribute only their exact model dependency' );
	same( null, GraphLiteralEvidence::staticModels(
		'{{Argument|summary={{WD editorial summary text|text={{Argument}}}}}}', $language ),
		'Dynamic editorial parameters do not enter the literal proof' );
	same( null, GraphLiteralEvidence::staticModels(
		'{{Argument|summary={{#if:1|x|y}}}}', $language ), 'Parser functions remain unknown' );
	check( GraphLiteralEvidence::verifyStaticDefinition( $language, 'WD editorial summary text',
		'<noinclude>Documentation</noinclude><includeonly>{{{text|}}} ({{{source|}}})</includeonly>' ),
		'Editorial serializer with literal parameters is understood' );
	check( !GraphLiteralEvidence::verifyStaticDefinition( $language, 'WD editorial summary text',
		'{{#if:{{{text|}}}|{{Argument}}}}' ), 'A dynamic editorial definition cannot attest relations' );
	$previousLease = (int)$db->newSelectQueryBuilder()->select( 'wagc_valid_until' )->from( Journal::TABLE )
		->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )->caller( __METHOD__ )->fetchField();
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () => GraphRepairBatch::requestRefresh( $db, [ $reuseId ] ),
		IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$reuseScope = ArgumentGraphNavigationImpact::prepareReviewed( $observation, 10 );
	same( 'prepared', $reuseScope['status'], 'Reviewed existing projection scope prepared' );
	check( $reuseScope['reused_sources'] >= 1, 'Real sealed planner reused an unchanged source' );
	same( 'published', $reuseScope['reference']->publishReviewed()['status'], 'Reused scope published' );
	$repairScoped( $reuseScope['reference'] );
	$retainedLease = (int)$db->newSelectQueryBuilder()->select( 'wagc_valid_until' )->from( Journal::TABLE )
		->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )->caller( __METHOD__ )->fetchField();
	$commit();
	same( $previousLease, $retainedLease, 'Equivalent permanent source does not shorten the baseline to the scope deadline' );
	$checkpoint();
	$savedLease = $db->newSelectQueryBuilder()->select( 'wagp_valid_until' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $reuseId ] )->caller( __METHOD__ )->fetchField();
	$commit();
	same( GraphCandidate::LITERAL_VALID_UNTIL, (int)$savedLease, 'Verified literal relation is persisted without expiry' );
	echo "WD_GRAPH_REVIEWED_PROJECTION_REUSE=PASS $language\n";
	$body = substr( $newText, 0, -2 ) . '|text=Semantic cache body edit}}';
	$seed = $save( $independentParentTitle, $body );
	$cold( $seed->getPageId() );
	$cold( $subjectId );
	$changedSource = $db->doAtomicSection( __METHOD__, static fn () =>
		GraphStore::preparePage( $seed->getPageId(), true, true, true, true ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( 'reviewed-reuse', $changedSource['origin'], 'Literal body-only revision reuses equivalent projection' );
	same( 0, $changedSource['template_evidence']['calls'], 'No template parse for equivalent literal body edit' );
	same( GraphCandidate::LITERAL_VALID_UNTIL, $changedSource['candidate']->validUntil,
		'Body-only revision preserves non-expiring literal relation evidence' );
	$freshBody = GraphStore::preparePage( $seed->getPageId(), true, true, true );
	$commit();
	same( $freshBody['candidate']->identity, $changedSource['candidate']->identity,
		'Equivalent reuse observes the actual new revision' );
	same( $freshBody['candidate']->edges, $changedSource['candidate']->edges,
		'Equivalent body-only revision matches independent private parse' );
	$freshHashes = $freshBody['template_evidence']['hashes'];
	$reusedHashes = $changedSource['template_evidence']['hashes'];
	ksort( $freshHashes, SORT_STRING );
	ksort( $reusedHashes, SORT_STRING );
	same( $freshHashes, $reusedHashes, 'Equivalent body-only revision binds current model and source bytes' );
	check( !$admit( $proof ), 'Unknown pending modification cannot bless old reverse proof' );
	$commit();
	$reference = $prepareLocal();
	$witness = Publication::load( $db, $contract, time() );
	$commit();
	same( [], Publication::incomingImpact( $witness ), 'Actual parent body-only edit has no incoming impact' );
	same( true, $witness['directional']['local'], 'Distinct compact scope payload' );
	check( !in_array( $subjectId, $witness['impact'], true ), 'Unchanged child not materialized in scope' );
	same( 'local-adjacency-requires-reverse-witness', $reference->checkSubject( $subjectId )['reason'],
		'No standalone subject shortcut may interpret direct seeds as complete closure' );
	// The bounded worker may finish its pass with this exact local batch
	// still pending, e.g. because an editor superseded a token. The cycle
	// must not revoke the unchanged baseline solely for that reason.
	$pendingEpoch = Journal::epoch( $db );
	$pendingTokens = Journal::pending( $db );
	$commit();
	$deferred = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 300,
		[ 'status' => 'pending', 'journal_pending_observed' => true ], $commit, $lifecycleGuard );
	same( 'blocked', $deferred['status'], 'Pending maintenance is not a clean publication' );
	same( 'retained-local-pending', $deferred['revocation'], 'Ordinary pending batch retains existing baseline' );
	same( false, $deferred['checkpoint_written'], 'No checkpoint issued on pending maintenance' );
	same( $pendingEpoch, Journal::epoch( $db ), 'No unrelated graph generation on local pending' );
	same( $pendingTokens, Journal::pending( $db ), 'Exact pending tokens not acknowledged' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'Global fence remains closed while pending' );
	$commit();
	check( $admit( $proof ), 'Body-only parent revision admits unchanged cached navigation in exact pending scope' );
	check( !GraphRenderCache::admits( $proof, $independentTitle, $subjectId, $subjectRevision,
		'20000101000000', 'page-view' ), 'Final scoped digest binds exact subject touched identity' );
	$timings['pending_scope'] = $measure( static fn () => $admit( $proof ) );
	if ( $httpLab !== null ) {
		$httpLab->semanticReplay( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			true, $prepareLocal );
		$reference = $prepareLocal();
	}
	$bad = $proof;
	$bad['reverse_sha256'] = str_repeat( '0', 64 );
	check( !$admit( $bad ), 'Wrong semantic digest refused during scope' );
	$commit();
	$denyTitle = $independentParentTitle->getDBkey();
	$denial = $services->getHookContainer()->scopedRegister( 'getUserPermissionsErrors',
		static function ( $title, $user, $action, &$result ) use ( $denyTitle ): bool {
			if ( $action === 'read' && !$user->isRegistered() && $title->getDBkey() === $denyTitle ) {
				$result = 'badaccess-group0';
				return false;
			}
			return true;
		} );
	try {
		check( !$admit( $proof ), 'Current permission veto overrides semantic equality during scope' );
	} finally { $denial = null; }
	$commit();
	// Existing mutation guard counts physical dependency/graph mutations.
	// A body-only parent edit must update revision evidence without deleting
	///reinserting its graph state, edges or dependency keys. Only the
	// existing dependency generation update advances this seal counter.
	$sealRevision = static fn (): int => (int)$db->newSelectQueryBuilder()->select( 'wds_revision' )
		->from( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard::TABLE )
		->where( [ 'wds_id' => 1 ] )->caller( __METHOD__ )->fetchField();
	$beforeMutation = $sealRevision();
	$commit();
	$repairScoped( $reference );
	same( $beforeMutation + 1, $sealRevision(), 'Neutral parent edit writes no graph or dependency keys' );
	$commit();
	$checkpoint();
	check( $admit( $proof ), 'Same original proof admitted after new parent revision and clean repair epoch' );
	check( !GraphRenderCache::admits( $proof, $independentTitle, $subjectId, $subjectRevision,
		'20000101000000', 'page-view' ), 'Final clean digest binds exact subject touched identity' );
	$timings['new_epoch'] = $measure( static fn () => $admit( $proof ) );
	$httpLab?->semanticReplay( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(), true );
	if ( $httpLab !== null && getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' ) {
		$httpLab->setFlag( 'disable-html', true );
		try {
			$httpLab->benchmarkCompletePage( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(), 'native-v4' );
			$httpLab->benchmarkCompletePage( $lifecycleLeafTitle->getPrefixedText(),
				[ $lifecycleChildTitle->getPrefixedText(), $lifecycleRootTitle->getPrefixedText() ], 'native-v4', 'transitive' );
			check( $stress !== null, 'Shared calibrated stress fixture exists' );
			// Independently assert the complete current graph, including roots
			// deliberately not displayed by the historical breadcrumb policy.
			$stressTitle = Title::newFromText( $stress['leaf'] );
			$stressRevision = $stressRevisions[0];
			$commit();
			$observedStress = GraphParentNavigation::observeCurrent(
				$stressRevision->getPageId(), $stressTitle->getDBkey(), $stressRevision->getId(),
				$language, $contract );
			same( 'candidate', $observedStress['status'], 'Current compound stress graph' );
			$actualNodes = array_column( $observedStress['cache_witness'], 'title' );
			$expectedNodes = array_map( static fn ( string $name ): string =>
				Title::newFromText( $name )->getDBkey(), array_keys( $stress['pages'] ) );
			sort( $actualNodes, SORT_STRING );
			sort( $expectedNodes, SORT_STRING );
			same( $expectedNodes, $actualNodes, 'Every branch node independently witnessed' );
			$nodeTitles = array_column( $observedStress['cache_witness'], 'title', 'id' );
			$actualRoots = [];
			foreach ( $observedStress['roots'] as $root => $depth ) {
				$actualRoots[$nodeTitles[$root]] = $depth;
			}
			$expectedRoots = [];
			foreach ( $stress['roots'] as $root ) {
				$expectedRoots[Title::newFromText( $root )->getDBkey()] = $stress['depth'];
			}
			ksort( $actualRoots, SORT_STRING );
			ksort( $expectedRoots, SORT_STRING );
			same( $expectedRoots, $actualRoots, 'All expected debate roots and exact depths' );
			$actualParents = $observedStress['navigation']->justificationParents;
			$expectedParents = $stress['direct'];
			sort( $actualParents, SORT_STRING );
			sort( $expectedParents, SORT_STRING );
			same( $expectedParents, $actualParents, 'All expected direct parents' );
			same( [ $stress['roots'][0] ], $observedStress['navigation']->breadcrumbDebates,
				'Historical selection: nearest lexicographic debate when all are distant' );
			$stressProof = $render( $stressTitle, $stressRevision->getId() )->getExtensionData( GraphRenderCache::DATA_KEY );
			same( GraphRenderCache::SEMANTIC_PROOF_VERSION, $stressProof['version'], 'Stress page caches a semantic proof' );
			same( count( $expectedNodes ), count( $stressProof['nodes'] ), 'Complete stress witness' );
			$stressTouched = $db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
				->where( [ 'page_id' => $stressRevision->getPageId() ] )->caller( __METHOD__ )->fetchField();
			$commit();
			$stressArgs = [ $stressProof, $stressTitle, $stressRevision->getPageId(), $stressRevision->getId(),
				$stressTouched, 'page-view' ];
			$timings['stress_same_epoch'] = $measure( static fn () => GraphRenderCache::admits( ...$stressArgs ) );
			// Temporary head-to-head measurement, identical proof and MariaDB connection.
			$before = \MediaWiki\Extension\Wikidebates\ArgumentGraph\BaselineRenderCache::class;
			$after = GraphRenderCache::class;
			foreach ( [ 'pair' => [ $proof, $independentTitle, $subjectId, $subjectRevision, $touched, 'page-view' ],
				'stress' => $stressArgs ] as $case => $args ) {
				// Refresh the small graph proof after the earlier editorial scenario.
				if ( $case === 'pair' ) {
					$args[0] = $render( $independentTitle, $subjectRevision )->getExtensionData( GraphRenderCache::DATA_KEY );
					$commit();
				}
				$primary = $services->getDBLoadBalancer()->getConnection( \Wikimedia\Rdbms\ILoadBalancer::DB_PRIMARY,
					[], false, \Wikimedia\Rdbms\ILoadBalancer::CONN_TRX_AUTOCOMMIT );
				foreach ( [ 4, 3 ] as $version ) {
					if ( $version === 3 ) {
						$args[0]['version'] = GraphRenderCache::REVERSE_PROOF_VERSION;
						$args[0]['reverse_sha256'] = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReverseCacheWitness::digest(
							$primary, array_column( $args[0]['nodes'], null, 'id' ), $language, $contract, $args[0]['epoch'] );
					}
					$results = [];
					for ( $round = 0; $round < 22; $round++ ) {
						foreach ( $round % 2 ? [ $after, $before ] : [ $before, $after ] as $class ) {
							$batch = $measure( static fn () => $class::admits( ...$args ) );
							if ( $round >= 2 ) {
								$results[$class === $before ? 'before' : 'after'][] = $batch['median_ms'];
							}
						}
					}
					echo 'WD_GRAPH_PAIRED_ADMISSION=' . json_encode( [ 'case' => $case, 'version' => $version, 'language' => $language,
						'nodes' => count( $args[0]['nodes'] ), 'times' => $results ], JSON_THROW_ON_ERROR ) . "\n";
				}
			}
			echo 'WD_GRAPH_MATCHED_STRESS_TOPOLOGY=PASS ' . $language . "\n";
			$httpLab->benchmarkCompletePage( $stress['leaf'], $stress['required'], 'native-v4', 'stress',
				$stress['excluded'] );
			if ( $public !== null ) {
				$publicTitle = Title::newFromText( $public['leaf'] );
				$publicRevision = $services->getRevisionLookup()->getRevisionByTitle( $publicTitle );
				$commit();
				$navigation = GraphParentNavigation::observeCurrent(
					$publicRevision->getPageId(), $publicTitle->getDBkey(), $publicRevision->getId(),
					$language, $contract );
				same( 'candidate', $navigation['status'], 'Current public source graph' );
				same( [ $public['root'] ], $navigation['navigation']->breadcrumbDebates,
					'Public snapshot exact expected debate' );
				echo 'WD_GRAPH_MATCHED_PUBLIC_TOPOLOGY=PASS ' . $language . "\n";
				$httpLab->benchmarkCompletePage( $public['leaf'], $public['root'], 'native-v4', 'public' );
			}
		} finally { $httpLab->setFlag( 'disable-html', false ); }
	}
	$timings['parser_render'] = $measure( static function () use ( $render, $independentTitle, $subjectRevision, $showsParent ): bool {
		$output = $render( $independentTitle, $subjectRevision );
		return $output->isCacheable() && $showsParent( $output->getText() );
	} );
	echo 'WD_GRAPH_SEMANTIC_CACHE_TIMINGS=' . json_encode( [ 'language' => $language, 'cli_fixture' => $timings ], JSON_THROW_ON_ERROR ) . "\n";
	check( !$admit( $bad ), 'Wrong semantic digest refused across epoch' );
	$commit();
	$seed = $save( $independentParentTitle, '{{Argument|text=Actual relation removal}}' );
	$cold( $seed->getPageId() );
	$cold( $subjectId );
	$removalSource = $db->doAtomicSection( __METHOD__, static fn () =>
		GraphStore::preparePage( $seed->getPageId(), true, true, true, true ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( 'private-projection', $removalSource['origin'], 'A real relation removal cannot reuse the old projection' );
	$reference = $prepareLocal();
	check( !$admit( $proof ), 'Removed relation rejects old proof even during exact scope' );
	if ( $httpLab !== null ) {
		$httpLab->semanticReplay( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
			false, $prepareLocal );
		$reference = $prepareLocal();
	}
	$commit();
	$repairScoped( $reference );
	$checkpoint();
	check( !$admit( $proof ), 'Removed relation rejects old proof in newer clean epoch' );
	$httpLab?->scopedViews( $independentTitle->getPrefixedText(), $independentParentTitle->getPrefixedText(),
		'removed', $registered );
	$commit();
	// A negative proof must also be closed: a parent entirely absent from
	// the original witness may become a new incoming edge later.
	$empty = $render( $independentTitle, $subjectRevision )->getExtensionData( GraphRenderCache::DATA_KEY );
	same( GraphRenderCache::SEMANTIC_PROOF_VERSION, $empty['version'] ?? null, 'Actual clean empty navigation proof' );
	same( [ $subjectId ], array_column( $empty['nodes'], 'id' ), 'No previous parent in the proof' );
	check( $admit( $empty ), 'Actual clean empty proof admissible' );
	$commit();
	$seed = $save( $independentParentTitle, $body );
	$cold( $seed->getPageId() );
	$cold( $subjectId );
	$reference = $prepareLocal();
	check( !$admit( $empty ), 'Previously unobserved incoming parent rejects empty proof during exact scope' );
	$commit();
	$repairScoped( $reference );
	$checkpoint();
	check( !$admit( $empty ), 'New incoming parent rejects empty proof across clean epoch' );
	check( $showsParent( $render( $independentTitle, $subjectRevision )->getText() ), 'Actual current new parent displayed' );
	$commit();
	// Actual multi-level graph: remove only the debate -> argument edge.
	// The descendant is not listed, but its complete reverse witness reaches
	// the changed child. Both old cache and fresh scoped traversal must refuse.
	$leafStamp = $render( $lifecycleLeafTitle, $lifecycleLeaf->getId() )->getExtensionData( GraphRenderCache::DATA_KEY );
	same( GraphRenderCache::SEMANTIC_PROOF_VERSION, $leafStamp['version'] ?? null, 'Actual transitive v4 witness' );
	$leafId = $lifecycleLeaf->getPageId();
	$leafTouched = $db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
		->where( [ 'page_id' => $leafId ] )->caller( __METHOD__ )->fetchField();
	$commit();
	$admitLeaf = static fn () => GraphRenderCache::admits( $leafStamp, $lifecycleLeafTitle,
		$leafId, $lifecycleLeaf->getId(), $leafTouched, 'page-view' );
	check( $admitLeaf(), 'Transitive clean proof is admissible' );
	$commit();
	$changedRoot = $save( $lifecycleRootTitle, '{{' . $config['debateTemplate'] . '}}' );
	$cold( $changedRoot->getPageId() );
	$reference = $prepareLocal();
	$local = Publication::load( $db, $contract, time() );
	$commit();
	same( [ $restoredRevision->getPageId() ], Publication::incomingImpact( $local ),
		'Only the direct changed child is included, not its descendants' );
	check( !in_array( $leafId, $local['impact'], true ), 'No materialized descendant' );
	check( !$admitLeaf(), 'Complete reverse cache refuses transitive change absent from direct list' );
	same( 'unavailable', $lifecycleRead( $lifecycleLeafTitle, $lifecycleLeaf )['status'],
		'Actual upward traversal refuses transitive change absent from direct list' );
	same( 'candidate', $read()['status'], 'Unrelated navigation remains available during compact scope' );
	$commit();
	$repairScoped( $reference );
	$checkpoint();
	$leafReading = $lifecycleRead( $lifecycleLeafTitle, $lifecycleLeaf );
	same( 'candidate', $leafReading['status'], 'Current transitive navigation recovered' );
	same( [], $leafReading['navigation']->breadcrumbDebates, 'Removed debate not retained' );
	$commit();
	// A compact scope can never degrade into a continuation that assumes
	// its direct list is a conservative descendant closure.
	$save( $independentParentTitle, str_replace( 'Semantic cache body edit', 'Second compact body edit', $body ) );
	$save( $lifecycleLeafTitle, '{{Argument|text=Independent compact edit}}' );
	$commit();
	$tokens = Journal::pending( $db, 101 );
	$oldEpoch = Journal::epoch( $db );
	$commit();
	$reference = $prepareLocal();
	$refusal = $reference->runPublishedReviewed( 1, static function (): void {
		throw new RuntimeException( 'Compact scope must not write a partial chunk' );
	} );
	same( 'scope-publication-unavailable', $refusal['status'], 'Compact proof refuses partial chunk' );
	same( $oldEpoch, Journal::epoch( $db ), 'Refused partial compact proof cannot advance graph' );
	same( $tokens, Journal::pending( $db, 101 ), 'Refusal preserves exact dirty tokens' );
	same( null, Publication::load( $db, $contract, time() ), 'Refused compact proof retired' );
	$commit();
	$repairScoped( $prepareLocal() );
	$checkpoint();

	// A maintenance lease expiring is not an edit. Expire a real relation
	// pair with a clean journal and independently renew its source first,
	// while the terminal target is still expired. No publication may be
	// created by this private renewal; the normal final assessment owns it.
	$expiryParent = $independentParent->getPageId();
	$expiryChild = $independent->getPageId();
	$expiryStamp = $render( $independentTitle, $subjectRevision )->getExtensionData( GraphRenderCache::DATA_KEY );
	$expiryTouched = (string)$db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
		->where( [ 'page_id' => $subjectId ] )->caller( __METHOD__ )->fetchField();
	$admitExpiry = static fn (): bool => GraphRenderCache::admits( $expiryStamp, $independentTitle,
		$subjectId, $subjectRevision, $expiryTouched, 'page-view' );
	check( $admitExpiry(), 'Current semantic proof admitted before expiry' );
	$commit();
	$oldEpoch = Journal::epoch( $db );
	$expired = time() - 1;
	$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => $expired ],
		[ 'wagp_page' => [ $expiryParent, $expiryChild ] ], __METHOD__ );
	$db->update( Journal::TABLE, [ 'wagc_valid_until' => $expired ],
		[ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ], __METHOD__ );
	$commit();
	check( !Journal::matchesFence( $db, $contract, time() ), 'Expired observation does not authorize reads' );
	check( !$admitExpiry(), 'Old semantic proof cannot be served with expired control' );
	same( [], Journal::pending( $db ), 'Clock expiry itself is not a dirty edit' );
	$commit();
	$source = $db->doAtomicSection( __METHOD__, static fn () =>
		GraphStore::preparePage( $expiryParent, false, true, true, true ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( 'reviewed-reuse', $source['origin'], 'Expired parser evidence can be revalidated from literal source' );
	same( 0, $source['template_evidence']['calls'], 'Expired literal source requires no template parse' );
	same( GraphCandidate::LITERAL_VALID_UNTIL, $source['candidate']->validUntil, 'Literal relation is non-expiring' );
	$wrong = GraphStore::renewIdentical( [ $source ], $language, str_repeat( 'f', 64 ), $oldEpoch );
	same( 'refused', $wrong['status'], 'Foreign expired contract cannot renew' );
	$commit();
	$renewed = GraphStore::renewIdentical( [ $source ], $language, $contract, $oldEpoch );
	same( 'renewed-identically', $renewed['status'], 'Exact expired source renews without rewriting adjacency: ' .
		json_encode( $renewed, JSON_THROW_ON_ERROR ) );
	$commit();
	same( $oldEpoch, Journal::epoch( $db ), 'Expired source renewal does not advance graph' );
	same( [], Journal::pending( $db ), 'Expired source renewal creates no synthetic dirty token' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'Renewing source cannot resurrect checkpoint' );
	check( !$admitExpiry(), 'Partially renewed graph does not admit old proof' );
	same( $expired, (int)$db->newSelectQueryBuilder()->select( 'wagp_valid_until' )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $expiryChild ] )
		->caller( __METHOD__ )->fetchField(), 'Renewal did not touch expired terminal' );
	$commit();
	// Reproduce a finite historical parser observation with one extra
	// presentation dependency. Seed the exact index in this disposable
	// fixture, and independently seal it before the ordinary maintenance.
	$extraModel = Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] );
	$extraIdentity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $extraModel );
	check( $extraIdentity !== null, 'Historical extra model identity exists' );
	$legacyDependencies = json_decode( $db->newSelectQueryBuilder()->select( 'wagp_dependencies' )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $expiryChild ] )
		->caller( __METHOD__ )->fetchField(), true, 512, JSON_THROW_ON_ERROR );
	check( !in_array( $extraModel->getDBkey(), array_column( $legacyDependencies, 'title' ), true ),
		'Historical presentation dependency is not a canonical relation model' );
	$legacyDependencies[] = [
		'namespace' => NS_TEMPLATE, 'title' => $extraModel->getDBkey(),
		'page' => $extraIdentity['pageId'], 'revision' => $extraIdentity['revisionId'],
		'fingerprint' => $extraIdentity['fingerprint'],
	];
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $expiryChild, $oldEpoch, $legacyDependencies ): void {
		same( $oldEpoch, Journal::epoch( $db, true ), 'Seed finite observation at original epoch' );
		$before = ArgumentGraphDependencyIndex::expected( $db, [ $expiryChild ], true );
		same( 'candidate', $before['status'], 'Old exact index keys' );
		$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => json_encode( $legacyDependencies, JSON_THROW_ON_ERROR ) ],
			[ 'wagp_page' => $expiryChild ], __METHOD__ );
		ArgumentGraphDependencyIndex::synchronize( $db, $oldEpoch, $oldEpoch, [ $expiryChild ], $before['rows'] );
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( 'sealed', $observation->runLocked( 'seal-audit' )['detail']['status'],
		'Actual finite historical dependencies independently sealed' );
	// The production maintenance entry point must be able to finish the
	// same expiry recovery without queueing or reparsing unrelated pages.
	$renewal = ArgumentGraphMaintenancePass::run( $db, 1, 1, 0, $commit, $lifecycleGuard,
		static function ( string $event, array $data ): void {},
		[ 'language' => $language, 'contract' => $contract ], $observation );
	same( 1, $renewal['renewal_identical'], 'Existing maintenance renews remaining expired target' );
	same( 0, $renewal['renewal_queued'], 'No synthetic repair requested' );
	$converted = json_decode( $db->newSelectQueryBuilder()->select( 'wagp_dependencies' )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $expiryChild ] )
		->caller( __METHOD__ )->fetchField(), true, 512, JSON_THROW_ON_ERROR );
	check( !in_array( $extraModel->getDBkey(), array_column( $converted, 'title' ), true ),
		'Renewal removes the extra presentation dependency only' );
	same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Migrated index matches actual stored graph' );
	$commit();
	check( $observation->runLocked( 'status' )['seal']['planner_current'],
		'Migrated dependency index remains sealed at unchanged epoch' );
	echo "WD_GRAPH_FINITE_RELATION_MIGRATION=PASS $language\n";
	$permanent = $db->newSelectQueryBuilder()->select( 'wagp_valid_until' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => [ $expiryParent, $expiryChild ] ] )->caller( __METHOD__ )->fetchFieldValues();
	same( [ GraphCandidate::LITERAL_VALID_UNTIL, GraphCandidate::LITERAL_VALID_UNTIL ],
		array_map( 'intval', $permanent ), 'Both literal sources leave the expiry schedule permanently' );
	same( $oldEpoch, Journal::epoch( $db ), 'Whole expiry recovery keeps graph epoch' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'Maintenance pass has no publication authority' );
	$commit();
	$restoredSeal = ArgumentGraphCheckpointCycle::finish( $db, $language, $contract, 300,
		$renewal, $commit, $lifecycleGuard, null, true );
	same( 'checkpoint-written', $restoredSeal['status'], 'Only full checkpoint assessment restores live authority: ' .
		json_encode( $restoredSeal, JSON_THROW_ON_ERROR ) );
	same( $restoredSeal['expiry']['min_valid_until'], $restoredSeal['potential_valid_until'],
		'Persistent checkpoint lifetime is actual verified evidence, not the cron interval' );
	same( $oldEpoch, Journal::epoch( $db ), 'Republished exact graph keeps epoch' );
	same( 'candidate', $read()['status'], 'Current parent navigation restored' );
	check( $admitExpiry(), 'Exact graph and separately renewed checkpoint admit unchanged proof again' );
	$commit();
	// Exercise a real registered first-view continuation after a second,
	// independent session has already cached that exact saved revision.
	// Another parent's body then changes; the full v4 proof is still
	// admissible during its sealed pending scope. No forced reparse or
	// global-generation wait is justified. Never forge a session target.
	if ( $httpLab !== null ) {
		$editor = $httpLab->scopedLogin( $readerName, $password );
		$cacheReader = $httpLab->scopedLogin( $readerName, $password );
		$expectedObservationEpoch = 0;
		$beforeNeutralSave = static function () use ( $db, $commit, &$expectedObservationEpoch ): void {
			$commit();
			$expectedObservationEpoch = Journal::epoch( $db );
			$commit();
		};
		$assertImmediate = static function () use ( $db, $contract, $commit, &$expectedObservationEpoch ): void {
			$commit();
			same( $expectedObservationEpoch, Journal::epoch( $db ), 'Neutral web save does not advance the relationship generation' );
			check( Journal::matchesFence( $db, $contract, time() ), 'Neutral web save retains current graph baseline' );
			$commit();
			if ( Journal::pending( $db ) ) {
				$commit();
				$report = ArgumentGraphDependencySeal::reconcileNeutralWorker();
				$commit();
				check( $report && $report['equivalent_checkpoint'], 'Only maintenance consumes neutral tokens' );
				same( [], Journal::pending( $db ), 'Neutral journal drained' );
				same( $expectedObservationEpoch, Journal::epoch( $db ), 'Maintenance preserves generation' );
			}
			$commit();
		};
		$beforeNeutralSave();
		$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(),
			'{{Argument|summary=Immediate literal summary with [[WD ordinary link]]}}', $independentParentTitle->getPrefixedText(), $editor );
		$assertImmediate();
		$beforeNeutralSave();
		$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(),
			'{{Argument|summary=Revision {{REVISIONID}}|citation=[[WD ordinary link]]|keywords=New keyword}}',
			$independentParentTitle->getPrefixedText(), $editor );
		$assertImmediate();
		$httpLab->setFlag( 'production-relation-profile', true );
		// Actual FR/EN editorial fields, independently changed, not the
		// fallback English aliases on a French fixture.
		[ $summaryField, $quoteField, $sectionField, $keywordField ] = $language === 'fr' ?
			[ 'résumé', 'citations', 'rubriques', 'mots-clés' ] : [ 'summary', 'quotes', 'sections', 'keywords' ];
		$editorialText = '{{Argument|' . $summaryField . '=WD real editorial summary';
		foreach ( [ $quoteField, $sectionField, $keywordField ] as $field ) {
			$editorialText .= '|' . $field . '=WD independent editorial field';
			$beforeNeutralSave();
			$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(), $editorialText . '}}',
				$independentParentTitle->getPrefixedText(), $editor );
			$assertImmediate();
		}
		echo "WD_GRAPH_LOCALIZED_EDITORIAL_FIELDS=PASS $language\n";
		// A summary can transclude a text-only template. Seed the real
		// parser observation once, then a word change is still immediate.
		$summaryModelTitle = Title::makeTitle( NS_TEMPLATE, 'WD editorial summary text' );
		$save( $summaryModelTitle, 'Editorial transclusion text' );
		$save( $independentTitle, '{{Argument|summary=Before {{Template:WD editorial summary text}}}}' );
		$refresh();
		$beforeNeutralSave();
		$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(),
			'{{Argument|summary=After {{Template:WD editorial summary text}}}}',
			$independentParentTitle->getPrefixedText(), $editor );
		$assertImmediate();
		$reused = $db->doAtomicSection( __METHOD__, static fn () =>
			GraphStore::preparePage( $independentTitle->getArticleID(), true, true, true, true ),
			IDatabase::ATOMIC_CANCELABLE );
		$commit();
		same( 'reviewed-reuse', $reused['origin'], 'Explicit text template is independently reusable' );
		$parsed = GraphStore::preparePage( $independentTitle->getArticleID(), true, true, true );
		$commit();
		same( $parsed['candidate']->edges, $reused['candidate']->edges,
			'Editorial transclusion matches separate native projection' );
		// Ordinary quote/reference models have literal parameters. Reuse
		// the same dependency proof for edits within the quoted text.
		$save( $summaryModelTitle, '<noinclude>Documentation</noinclude><includeonly>{{{text|}}} ({{{source|}}})</includeonly>' );
		$save( $independentTitle, '{{Argument|summary={{WD editorial summary text|text=Before|source=[[WD ordinary link]]}}}}' );
		$refresh();
		$beforeNeutralSave();
		$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(),
			'{{Argument|summary={{WD editorial summary text|text=After|source=[[WD ordinary link]]}}}}',
			$independentParentTitle->getPrefixedText(), $editor );
		$assertImmediate();
		$reused = $db->doAtomicSection( __METHOD__, static fn () =>
			GraphStore::preparePage( $independentTitle->getArticleID(), true, true, true, true ),
			IDatabase::ATOMIC_CANCELABLE );
		$commit();
		same( 'reviewed-reuse', $reused['origin'], 'Parameterized editorial model is independently reusable' );
		$parsed = GraphStore::preparePage( $independentTitle->getArticleID(), true, true, true );
		$commit();
		same( $parsed['candidate']->edges, $reused['candidate']->edges,
			'Parameterized editorial transclusion matches separate native projection' );
		echo "WD_GRAPH_IMMEDIATE_EDITORIAL_SERIALIZER=PASS $language\n";
		// A model used only by the summary is not a relation dependency,
		// even when it expands nested renderers. Only the canonical root
		// wrapper contributes this parent's outgoing relations.
		$beforeNeutralSave();
		$httpLab->commitEditorialSave( $summaryModelTitle->getPrefixedText(),
			'<noinclude>Documentation</noinclude><includeonly>{{{text|}}} updated ({{{source|}}})</includeonly>', $editor );
		$assertImmediate();
		$httpLab->scopedViews( $independentTitle->getPrefixedText(),
			$independentParentTitle->getPrefixedText(), 'global', $editor );
		$assertImmediate();
		echo "WD_GRAPH_UNUSED_TEMPLATE_EDIT=PASS $language\n";
		$save( $summaryModelTitle, '{{Argument|summary=Unexpected nested argument}}' );
		$unsafe = $db->doAtomicSection( __METHOD__, static fn () =>
			GraphStore::preparePage( $independentTitle->getArticleID(), true, true, true, true ),
			IDatabase::ATOMIC_CANCELABLE );
		$commit();
		same( 'reviewed-reuse', $unsafe['origin'], 'Editorial model change does not change relation evidence' );
		check( !in_array( $summaryModelTitle->getDBkey(), array_column( $unsafe['candidate']->dependencies, 'title' ), true ),
			'Presentation model excluded from graph dependencies' );
		$save( $summaryModelTitle, 'Editorial transclusion text' );
		$save( $independentTitle, '{{Argument|summary=Literal summary again}}' );
		$refresh();
		echo "WD_GRAPH_IMMEDIATE_TEXT_TRANSCLUSION=PASS $language\n";
		// A rich editorial field must not create dynamic graph evidence
		// or force a fresh projection of an unchanged parent relation.
		$dynamicParent = substr( $newText, 0, -2 ) . '|summary=Parent {{REVISIONID}}}}';
		$parentRevision = $save( $independentParentTitle, $dynamicParent );
		$refresh();
		$parentId = $parentRevision->getPageId();
		$parentExpiry = static function () use ( $db, $parentId, $commit ): int {
			$value = (int)$db->newSelectQueryBuilder()->select( 'wagp_valid_until' )->from( GraphStore::PAGES )
				->where( [ 'wagp_page' => $parentId ] )->caller( __METHOD__ )->fetchField();
			$commit();
			return $value;
		};
		$finite = $parentExpiry();
		same( GraphCandidate::LITERAL_VALID_UNTIL, $finite,
			'Literal relations have no parser expiry despite dynamic editorial content' );
		$beforeNeutralSave();
		$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(),
			'{{Argument|summary=Child of a rich parent}}', $independentParentTitle->getPrefixedText(), $editor );
		$assertImmediate();
		same( $finite, $parentExpiry(), 'Neutral child edit does not extend parent parser evidence' );
		$save( $independentParentTitle, str_replace( 'Parent ', 'Modified parent ', $dynamicParent ) );
		$changedDynamic = $db->doAtomicSection( __METHOD__, static fn () =>
			GraphStore::preparePage( $parentId, true, true, true, true ), IDatabase::ATOMIC_CANCELABLE );
		$commit();
		same( 'reviewed-reuse', $changedDynamic['origin'], 'Changing a dynamic editorial field preserves graph relations' );
		$save( $independentParentTitle, $body );
		$refresh();
		echo "WD_GRAPH_IMMEDIATE_UNCHANGED_DYNAMIC_PARENT=PASS $language\n";
		$beforeNeutralSave();
		$httpLab->pageFormsSaveViews( $independentTitle->getPrefixedText(), $readerName, $password,
			$config, static function ( string $summary ) use ( $assertImmediate, $services, $independentTitle, $commit ): void {
				$commit();
				$current = $services->getRevisionLookup()->getRevisionByTitle( $independentTitle, 0, IDBAccessObject::READ_LATEST );
				check( $current && str_contains( $current->getContent( SlotRecord::MAIN )->getText(), $summary ),
					'Actual PageForms summary saved' );
				$assertImmediate();
			}, static function () use ( $refresh, $beforeNeutralSave ): void {
				// The fixture first creates a form page, separately from
				// either argument edit. Compare generation only across saves.
				$refresh();
				$beforeNeutralSave();
			}, [ $independentParentTitle->getPrefixedText() ], true );
		echo "WD_GRAPH_NEUTRAL_GENERATION=PASS $language\n";
		$httpLab->setFlag( 'production-relation-profile', false );
		$editorialScope = null;
		$beforeNeutralSave();
		$httpLab->directionalEditorialSave( $independentTitle->getPrefixedText(),
			'{{Argument|text=Editorial semantic cache reuse}}', $independentParentTitle->getPrefixedText(),
			$editor, $assertImmediate, $cacheReader, static function () use (
				$save, $independentParentTitle, $body, $prepareLocal, &$editorialScope
			): void {
				$save( $independentParentTitle, str_replace( 'Semantic cache body edit', 'Editorial parent body edit', $body ) );
				$editorialScope = $prepareLocal();
			} );
		check( $editorialScope instanceof ArgumentGraphNavigationImpact, 'No editorial read repairs the graph' );
		check( Journal::pending( $db ) !== [], 'Editorial cache admission did not acknowledge pending tokens' );
		$commit();
		$repairScoped( $editorialScope );
		$checkpoint();
		// A neutral token must be a property of the exact native revision,
		// never a permanent exemption of the page from journal capture.
		$neutralRevision = $save( $independentParentTitle,
			substr( $newText, 0, -2 ) . '|summary=Neutral token cancellation fixture}}' );
		$neutralId = $neutralRevision->getPageId();
		$db->doAtomicSection( __METHOD__, static function () use ( $independentParentTitle, $neutralRevision, $contract ): void {
			check( GraphStore::markNeutralEditorialRevision( $independentParentTitle, $neutralRevision, $contract ), 'Independent exact equivalent source certifies existing token' );
		}, IDatabase::ATOMIC_CANCELABLE );
		$commit();
		check( Journal::matchesFence( $db, $contract, time() ), 'Neutral token preserves existing live fence' );
		$commit();
		$db->doAtomicSection( __METHOD__, static fn () => GraphRepairBatch::requestRefresh( $db, [ $neutralId ] ),
			IDatabase::ATOMIC_CANCELABLE );
		$commit();
		check( !Journal::matchesFence( $db, $contract, time() ), 'A replacement token cancels old neutral proof' );
		$commit();
		$refresh();
		// The source article must render its new local child list before
		// even a private scope has been prepared. Check the real pending
		// tokens and outgoing rows on both sides of each registered GET.
		$httpLab->setFlag( 'production-relation-profile', true );
		$immediateParentTitle = Title::newFromText( 'WD immediate existing parent' );
		$unrelatedParentTitle = Title::newFromText( 'WD immediate unrelated parent' );
		$unrelatedChildTitle = Title::newFromText( 'WD immediate unrelated child' );
		$save( $unrelatedChildTitle, '{{Argument}}' );
		$save( $unrelatedParentTitle, '{{Argument|justifications={{Justification|page=' .
			$unrelatedChildTitle->getText() . '}}}}' );
		$save( $immediateParentTitle, '{{Argument|justifications={{Justification|page=' .
			$independentParentTitle->getText() . '}}}}' );
		$refresh();
		$sourceId = $independentParent->getPageId();
		$sourceEdges = static function () use ( $db, $sourceId, $commit ): array {
			$rows = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
				->from( GraphStore::EDGES )->where( [ 'wage_parent' => $sourceId ] )
				->orderBy( [ 'wage_type', 'wage_position' ] )->caller( __METHOD__ )->fetchResultSet(), false );
			$commit();
			return array_map( static fn ( object $row ): array => (array)$row, $rows );
		};
		foreach ( [
			[ '{{Argument|summary=WD immediate topology removal}}',
				[ 'WD immediate topology removal' ], [ $target ], false ],
			[ substr( $newText, 0, -2 ) . '|summary=WD immediate topology addition}}',
				[ 'WD immediate topology addition', $target ], [], true ],
		] as [ $sourceText, $required, $absent, $present ] ) {
			$beforeEdges = $sourceEdges();
			$beforeEpoch = Journal::epoch( $db );
			$commit();
			$httpLab->savedBodyBeforeGraphRepair( $independentParentTitle->getPrefixedText(),
				$sourceText, [ ...$required, $immediateParentTitle->getText() ], $absent, $editor,
				static function () use ( $db, $commit, $contract, $sourceId, $sourceEdges, $beforeEdges, $beforeEpoch ): void {
					$commit();
					$pending = Journal::pending( $db );
					check( in_array( $sourceId, array_column( $pending, 'page' ), true ),
						'Saved source still pending, not silently repaired by GET' );
					same( $beforeEpoch, Journal::epoch( $db ), 'Source view performs no graph write' );
					check( !Journal::matchesFence( $db, $contract, time() ),
						'Changed relations not globally certified before repair' );
					$commit();
					same( $beforeEdges, $sourceEdges(), 'Old outgoing rows remain until worker' );
				} );
			$httpLab->scopedViews( $unrelatedChildTitle->getPrefixedText(),
				$unrelatedParentTitle->getPrefixedText(), 'scoped', $editor, null, true );
			$httpLab->scopedViews( $independentTitle->getPrefixedText(),
				$independentParentTitle->getPrefixedText(), $present ? 'snapshot-removed' : 'scoped', $editor, null, true );
			check( Journal::pending( $db ) !== [], 'Views never repair pending graph' );
			$commit();
			$refresh();
			// The production profile deliberately retains historical anonymous
			// HTML. Test the actual current graph, both registered skins,
			// and saved-page API for registered and anonymous requests.
			$updatedEdges = $sourceEdges();
			same( $present ? 1 : 0, count( $updatedEdges ), 'Worker writes exact new outgoing relation count' );
			if ( $present ) {
				same( $independent->getPageId(), (int)$updatedEdges[0]['wage_child'],
					'Worker resolves the exact added child' );
			}
			$httpLab->scopedViews( $independentTitle->getPrefixedText(),
				$independentParentTitle->getPrefixedText(), $present ? 'global' : 'removed', $editor, null, true );
		}
		$httpLab->setFlag( 'production-relation-profile', false );
		// More parents than the old web reconciliation budget, two actual
		// consecutive API edits, both first views, then the actual worker.
		// Only the saved article observation is rebound, never its parents.
		for ( $n = 1; $n <= 11; $n++ ) {
			$save( Title::newFromText( 'WD neutral fanout parent ' . $n ), $newText );
		}
		$refresh();
		$fanoutId = $independent->getPageId();
		$fanoutRows = static function () use ( $db, $fanoutId, $commit ): array {
			$rows = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
				->from( GraphStore::EDGES )->where( [ 'wage_child' => $fanoutId ] )
				->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )
				->caller( __METHOD__ )->fetchResultSet(), false );
			$commit();
			return array_map( static fn ( object $row ): array => (array)$row, $rows );
		};
		$oldFanout = $fanoutRows();
		check( count( array_unique( array_column( $oldFanout, 'wage_parent' ) ) ) > 10, 'Real high-fanout graph fixture' );
		$fanoutEpoch = Journal::epoch( $db );
		$parentIds = array_values( array_unique( array_map( 'intval', array_column( $oldFanout, 'wage_parent' ) ) ) );
		$parentStates = static function () use ( $db, $parentIds, $commit ): array {
			$rows = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
				->from( GraphStore::PAGES )->where( [ 'wagp_page' => $parentIds ] )
				->orderBy( 'wagp_page' )->caller( __METHOD__ )->fetchResultSet(), false );
			$commit();
			return array_map( static fn ( object $row ): array => (array)$row, $rows );
		};
		$commit();
		$oldParentStates = $parentStates();
		// Neither web save may advance the stored observation. The second
		// save replaces the token while keeping the same graph revision.
		$observedRevision = static fn (): int => (int)$db->newSelectQueryBuilder()
			->select( 'wagp_revision' )->from( GraphStore::PAGES )->where( [ 'wagp_page' => $fanoutId ] )
			->caller( __METHOD__ )->fetchField();
		$beforeSaves = $observedRevision();
		$commit();
		foreach ( [ 'First neutral high-fanout summary', 'Second neutral high-fanout summary' ] as $summary ) {
			$httpLab->immediateEditorialSave( $independentTitle->getPrefixedText(),
				'{{Argument|summary=' . $summary . '}}', $independentParentTitle->getPrefixedText(), $editor, $beforeSaves );
			$commit();
			same( [ $fanoutId ], array_column( Journal::pending( $db ), 'page' ), 'Only the latest source observation remains' );
			same( $fanoutEpoch, Journal::epoch( $db ), 'High-fanout neutral save leaves relationship generation' );
			check( Journal::matchesFence( $db, $contract, time() ), 'High-fanout neutral save leaves live certification' );
			$commit();
			same( $oldFanout, $fanoutRows(), 'Native edit and GET leave every incoming edge byte unchanged' );
			same( $oldParentStates, $parentStates(), 'Native edit and GET do not rebind any parent observation' );
		}
		$idle = ArgumentGraphMaintenancePass::run( $db, 2, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $idle['status'], 'Worker coalesces consecutive neutral saves' );
		same( [], Journal::pending( $db ), 'One worker pass drains both saves' );
		same( 0, $idle['dependency_observation']['scope_published'], 'No scope for a neutral batch' );
		$latest = (int)$db->newSelectQueryBuilder()->select( 'page_latest' )->from( 'page' )
			->where( [ 'page_id' => $fanoutId ] )->caller( __METHOD__ )->fetchField();
		check( $latest > $beforeSaves, 'Both edits committed against the previous graph observation' );
		same( $latest, $observedRevision(), 'Worker records the latest revision only' );
		same( $fanoutEpoch, Journal::epoch( $db ), 'Worker leaves relation generation' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Worker retains live certification' );
		$commit();
		same( $oldFanout, $fanoutRows(), 'Worker leaves every incoming edge byte unchanged' );
		same( $oldParentStates, $parentStates(), 'Worker leaves every parent observation byte unchanged' );
		$audit = GraphStoredAudit::inspectBatch( $parentIds, $language, time(), true, true, true );
		same( 'observations-match', $audit['status'], 'Independent fresh audit accepts current relation identity despite historical target revision: ' .
			json_encode( $audit['issues'], JSON_THROW_ON_ERROR ) );
		$commit();
		$terminal = GraphStoredAudit::terminalCoverageCompact( $db, $language, time() );
		same( 'observations-match', $terminal['status'], 'Independent terminal coverage accepts current type/identity' );
		$commit();
		echo "WD_GRAPH_NEUTRAL_HIGH_FANOUT=PASS $language\n";
		// Simulate actual MediaWiki's presentation/cache timestamp write.
		// No revision or relation has changed, even for this many parents.
		$oldTouch = (string)$db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
			->where( [ 'page_id' => $fanoutId ] )->caller( __METHOD__ )->fetchField();
		$commit();
		$newTouch = wfTimestamp( TS_MW, (int)wfTimestamp( TS_UNIX, $oldTouch ) + 1 );
		$db->update( 'page', [ 'page_touched' => $newTouch ], [ 'page_id' => $fanoutId ], __METHOD__ );
		$commit();
		$touchPending = Journal::pending( $db );
		check( $touchPending !== [], 'Actual timestamp capture is observed, not silently dropped' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Pure cache touch leaves relation certification live' );
		same( $fanoutEpoch, Journal::epoch( $db ), 'Pure cache touch does not change relation generation' );
		$commit();
		$httpLab->scopedViews( $independentTitle->getPrefixedText(),
			$independentParentTitle->getPrefixedText(), 'global', $editor );
		$rebind = ArgumentGraphMaintenancePass::run( $db, 2, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		$commit();
		same( [], Journal::pending( $db ), 'Pure cache touch observation consumed without a relation repair' );
		same( $fanoutEpoch, Journal::epoch( $db ), 'Cache touch maintenance keeps generation' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Cache touch maintenance keeps certification' );
		$commit();
		same( $oldFanout, $fanoutRows(), 'Cache touch does not rewrite incoming edges' );
		same( $oldParentStates, $parentStates(), 'Cache touch does not rewrite parent observations' );
		echo "WD_GRAPH_NEUTRAL_CACHE_TOUCH=PASS $language\n";
		// The same native path must not exempt a model with actual relation
		// consumers. Restore the exact fixture before ordinary repair.
		$modelTitle = Title::makeTitle( NS_TEMPLATE, 'Justification' );
		$model = $services->getRevisionLookup()->getRevisionByTitle( $modelTitle, 0, IDBAccessObject::READ_LATEST );
		$modelText = $model->getContent( SlotRecord::MAIN )->getText();
		$changedModel = str_replace( '{{{page|}}}', '{{{' . $config['childDisplayTitleParam'] . '|}}}', $modelText );
		check( $changedModel !== $modelText, 'Actual relation model forwarding change' );
		$httpLab->commitEditorialSave( $modelTitle->getPrefixedText(), $changedModel, $editor );
		$commit();
		check( !Journal::matchesFence( $db, $contract, time() ), 'Referenced relation model cannot be exempted' );
		check( Journal::pending( $db ) !== [], 'Referenced model stays pending' );
		$commit();
		$save( $modelTitle, $modelText );
		$refresh();
		echo "WD_GRAPH_REFERENCED_MODEL_CAPTURE=PASS $language\n";
		// The same serializer's documentation is not its relation
		// definition. Its actual dependents have just been independently
		// repaired. Preserve historical dependency revisions and all edges.
		$documentedModel = str_replace( '<noinclude>', '<noinclude>WD documentation updated. ', $modelText );
		check( $documentedModel !== $modelText &&
			GraphLiteralEvidence::verifyDefinition( $language, 'Justification', $documentedModel ),
			'Actual model documentation changes no relation definition' );
		$docEpoch = Journal::epoch( $db );
		$commit();
		$docEdges = $fanoutRows();
		$docDeps = array_column( $parentStates(), 'wagp_dependencies', 'wagp_page' );
		$httpLab->commitEditorialSave( $modelTitle->getPrefixedText(), $documentedModel, $editor );
		$commit();
		check( Journal::matchesFence( $db, $contract, time() ), 'Compatible relation model documentation leaves graph live' );
		same( $docEpoch, Journal::epoch( $db ), 'Compatible model edit leaves graph generation' );
		$commit();
		if ( Journal::pending( $db ) ) {
			$commit();
			ArgumentGraphMaintenancePass::run( $db, 2, 0, 0, $commit,
				static fn () => $owner->verifyInstalled( $contract ),
				static function ( string $event, array $data ): void {},
				[ 'language' => $language, 'contract' => $contract ], $observation );
		}
		$commit();
		same( [], Journal::pending( $db ), 'Model documentation has no relationship repair' );
		same( $docEpoch, Journal::epoch( $db ), 'Documentation maintenance leaves graph generation' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Documentation maintenance retains certification' );
		$commit();
		same( $docEdges, $fanoutRows(), 'Model documentation retains incoming edges' );
		same( $docDeps, array_column( $parentStates(), 'wagp_dependencies', 'wagp_page' ),
			'Model documentation never rewrites parent dependency observations' );
		// Reset the fixture's process-local title cache after the separate HTTP
		// process edited a model; the independent audit must read current bytes.
		Title::clearCaches();
		$audit = GraphStoredAudit::inspectBatch( $parentIds, $language, time(), true, true, true );
		same( 'observations-match', $audit['status'], 'Current compatible model proof accepts historical model revisions: ' .
			json_encode( [ 'issues' => $audit['issues'], 'fresh_unavailable' => $audit['fresh_unavailable'] ], JSON_THROW_ON_ERROR ) );
		$commit();
		echo "WD_GRAPH_MODEL_DOCUMENTATION_NEUTRAL=PASS $language\n";
		// A shared root model can alter every parent's relation input. Reuse
		// the same exact native save and ordinary repair, but discard stale
		// process-local titles after the external edit and restoration.
		$rootModelTitle = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
		$rootModel = $services->getRevisionLookup()->getRevisionByTitle( $rootModelTitle, 0, IDBAccessObject::READ_LATEST );
		$rootText = $rootModel->getContent( SlotRecord::MAIN )->getText();
		$rootChanged = preg_replace( '/(\\|\\s*justifications\\s*=\\s*)\\{\\{\\{justifications\\|\\}\\}\\}/',
			'$1{{{objections|}}}', $rootText, 1, $rootMatches );
		check( $rootMatches === 1 && $rootChanged !== $rootText, 'Actual shared root model relation forwarding change' );
		$httpLab->commitEditorialSave( $rootModelTitle->getPrefixedText(), $rootChanged, $editor );
		$commit();
		check( !Journal::matchesFence( $db, $contract, time() ), 'Changed shared root model invalidates old relations' );
		check( Journal::pending( $db ) !== [], 'Changed shared root model is pending' );
		$commit();
		Title::clearCaches();
		$httpLab->commitEditorialSave( $rootModelTitle->getPrefixedText(), $rootText, $editor );
		$commit();
		Title::clearCaches();
		$refresh();
		check( Journal::matchesFence( $db, $contract, time() ), 'Ordinary worker restores shared root model certification' );
		$commit();
		echo "WD_GRAPH_SHARED_ROOT_RESTORE=PASS $language\n";
	}
	echo "WD_GRAPH_EXPIRED_IDENTICAL_RENEWAL=PASS $language mysql\n";
	echo "WD_GRAPH_LOCAL_ADJACENCY=PASS $language mysql\n";
	echo "WD_GRAPH_SEMANTIC_CACHE_REUSE=PASS $language mysql\n";


	same( 'removed', $observation->runLocked( 'scope-rollback' )['detail']['status'], 'Owned scope storage removed' );
	$observation->runLocked( 'seal-rollback' );
	$observation->runLocked( 'rollback' );
	$owner->rollback();
	$commit();
	echo "WD_GRAPH_REVIEWED_SCOPED_READER=PASS $language mysql\n";
	$failed = false;
} finally {
	$httpLab?->close();
	$owner->release( $failed );
}
