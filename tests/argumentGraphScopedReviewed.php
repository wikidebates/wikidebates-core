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
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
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
$wrap = static fn ( string $body ): string => '<noinclude>Fixture documentation</noinclude><includeonly>' .
	$body . '</includeonly>';
$save( Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] ),
	$wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' ) );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
$save( Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] ),
	$wrap( '{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' ) );
$childModel = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $type['template'] ) ), $childModel );
}
$childTitle = Title::newFromText( 'WD reviewed affected child' );
$parentTitle = Title::newFromText( 'WD reviewed affected parent' );
$rootTitle = Title::newFromText( 'WD reviewed ancestor' );
$independentTitle = Title::newFromText( 'WD reviewed independent child' );
$independentParentTitle = Title::newFromText( 'WD reviewed independent parent' );
$child = $save( $childTitle, '{{Argument}}' );
$parent = $save( $parentTitle, '{{Argument|justifications={{Justification|page=WD reviewed affected child}}}}' );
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
		$lifecycleLeaf, $lifecycleChild, $lifecycleSource, $lifecycleRoot ] as $revision ) {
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
			'closed', $registered );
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
			'closed', $registered );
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
			'closed', $registered );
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
			'closed', $registered );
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
				'closed', $registered, $prepare );
			$httpLab->scopedViews( $lifecycleLeafTitle->getPrefixedText(), $lifecycleRootTitle->getPrefixedText(),
				'closed', $registered, $prepare );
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
			} );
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
			'closed', $registered, $prepare );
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
		$httpLab->close();
		$httpLab = null;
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

	// Real graph gate + native reviewed migration on the same restricted
	// disposable MariaDB fixture. No synthetic health success callback,
	// no production checkpoint or write entrypoint is introduced.
	$refresh = static function () use ( $db, $owner, $contract, $commit, $observation, $language, $checkpoint ): void {
		$result = ArgumentGraphMaintenancePass::run( $db, 2, 0, 0, $commit,
			static fn () => $owner->verifyInstalled( $contract ),
			static function ( string $event, array $data ): void {},
			[ 'language' => $language, 'contract' => $contract ], $observation );
		same( 'processed', $result['status'], 'Actual migration fixture repair' );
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
