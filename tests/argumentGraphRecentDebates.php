<?php

/** Real no-SMW/SRF recent-debate observations on disposable MariaDB only. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected fr/en and disposable MariaDB' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
define( 'WD_TEST_CREATION_CACHE', true );
define( 'WD_TEST_GRAPH_READ_REVIEW', [
	'language' => $language, 'campaign_id' => str_repeat( 'd', 32 ),
	'database_sha256' => str_repeat( 'b', 64 ), 'capture_sha256' => str_repeat( 'c', 64 ),
	'producer_runtime_sha256' => str_repeat( 'd', 64 ), 'maintenance_runtime_sha256' => str_repeat( 'e', 64 ),
	'review_sha256' => str_repeat( 'f', 64 ), 'web_deployment_sha256' => str_repeat( 'a', 64 ),
	'reader_review_sha256' => str_repeat( '9', 64 ),
	'schema_sha256' => [
		'wk_argument_graph_change' => str_repeat( '1', 64 ),
		'wk_argument_graph_edge' => str_repeat( '2', 64 ),
		'wk_argument_graph_page' => str_repeat( '3', 64 ),
	],
] );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Reading\FragmentExtractor;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRecentDebates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\RecentDebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\ILoadBalancer;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
same( 'mysql', $db->getType(), 'Disposable MariaDB adapter' );
foreach ( [ 'SemanticMediaWiki', 'SemanticResultFormats' ] as $extension ) {
	check( !ExtensionRegistry::getInstance()->isLoaded( $extension ), 'Test never loads ' . $extension );
}
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$fsUser = User::newSystemUser( 'WD native recent fixture', [ 'steal' => false ] );
$bot = User::newSystemUser( 'Wikirobot', [ 'steal' => false ] );
check( $fsUser !== null && $bot !== null, 'Distinct real human and automated actors' );
$human = $fsUser;
$services->getUserGroupManager()->addUserToGroup( $human, 'sysop' );
RequestContext::getMain()->setUser( $human );
foreach ( [ 'mw-new-redirect', 'mw-changed-redirect-target', 'mw-removed-redirect' ] as $tag ) {
	$db->insert( 'change_tag_def', [
		'ctd_name' => $tag, 'ctd_user_defined' => 0, 'ctd_count' => 0,
	], __METHOD__, [ 'IGNORE' ] );
}
$commit();
$config = AutoParentLink::supportedConfig( $language );
$wrap = static fn ( string $body ): string => '<noinclude>Fixture</noinclude><includeonly>' . $body . '</includeonly>';
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
fsSave( 'Template:' . $config['argumentTemplate'], $wrap(
	'{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}|summary={{{summary|}}}}}' ) );
fsSave( 'Template:' . $config['debateTemplate'], $wrap(
	'{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' ) );
$model = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $map ) {
	fsSave( 'Template:' . $map['template'], $model );
}
fsFlush();
same( 'compatible-models', GraphLiteralEvidence::inspectModels( $language )['status'],
	'Same independent literal template contract as the private producer' );
$commit();
$argument = static fn ( string $fields = '' ): string => '{{' . $config['argumentTemplate'] . $fields . '}}';
$debate = static fn ( string $fields = '' ): string => '{{' . $config['debateTemplate'] . $fields . '}}';
$field = static fn ( string $role, string $target ): string =>
	'|' . $config['types'][$role]['parameter'] . '={{' . $config['types'][$role]['template'] . '|page=' . $target . '}}';
$roles = array_keys( $config['types'] );
$alpha = 'WD native recent Alpha';
$beta = 'WD native recent Beta';
$a = 'WD native recent A parent';
$b = 'WD native recent B child';
$orphan = 'WD native recent orphan';
$robotOnly = 'WD native recent robot only';
$key = static fn ( string $name ): string => str_replace( ' ', '_', $name );
$saveAt = static function ( string $name, string $source, string $timestamp ): void {
	MWTimestamp::setFakeTime( $timestamp );
	try {
		fsSave( $name, $source );
		fsFlush();
	} finally {
		MWTimestamp::setFakeTime( false );
	}
};
$childSource = $argument( '|summary=WD graph readable summary' );
$saveAt( $b, $childSource, '20260105000000' );
$saveAt( $a, $argument( $field( 'Justification', $b ) ), '20260104000000' );
$saveAt( $alpha, $debate( $field( $roles[0], $a ) ), '20260101000000' );
$saveAt( $beta, $debate( $field( $roles[1], $a ) ), '20260102000000' );
$saveAt( $orphan, $argument(), '20260103000000' );
$fsUser = $bot;
$saveAt( $a, $argument( $field( 'Justification', $b ) . '|summary=Robot edit' ), '20260106000000' );
$saveAt( $robotOnly, $argument(), '20260107000000' );
$fsUser = $human;
$commit();

$owner = new GraphInstallation( $db, str_repeat( 'd', 32 ) );
$owner->acquire();
try {
	$owner->configure();
	$owner->install();
	$ids = GraphInventory::nextIds( $db, true, 0, GraphInventory::upperBound( $db, true ), 50 );
	same( 6, count( $ids ), 'Exactly six real fixture pages' );
	$commit();
	foreach ( $ids as $id ) {
		$source = GraphStore::preparePage( $id, false, true, true );
		check( GraphStore::actionable( $source ), 'Actual private source observation: ' . $source['status'] );
		$commit();
		check( in_array( GraphStore::applyPrepared( $source ), [ 'staged', 'unchanged-edges' ], true ),
			'Actual native projection staged' );
		$commit();
	}
	same( [], Journal::pending( $db ), 'Clean disposable journal' );
	$contract = GraphReadReview::configuredContract( $language );
	check( is_string( $contract ), 'Explicit synthetic reader review configured' );
	check( GraphNavigationCache::protectsTitle( Title::newFromText( 'Project:Fixture' ) ),
		'Transition also isolates non-main portal HTML' );
	$context = RequestContext::getMain();
	$childTitle = Title::newFromText( $b );
	$revision = $services->getRevisionLookup()->getRevisionByTitle( $childTitle );
	check( $revision !== null, 'Current child revision' );
	$render = static function ( string $source, string $reason = 'page-view', bool $registered = false ) use (
		$services, $context, $childTitle, $revision, $human
	): ParserOutput {
		$context->setTitle( $childTitle );
		$context->setUser( $registered ? $human : $services->getUserFactory()->newAnonymous() );
		$context->setRequest( new FauxRequest() );
		try {
			$options = $registered ? ParserOptions::newFromContext( $context ) : ParserOptions::newFromAnon();
			$options->setRenderReason( $reason );
			return $services->getParserFactory()->create()->parse( $source, $childTitle, $options, true, true, $revision->getId() );
		} finally {
			$context->setUser( $human );
		}
	};
	$portal = static fn (): ParserOutput => $render( '{{#recentdebates:modified|publish=no}}' );
	$activePortal = static fn (): ParserOutput => $render( '{{#recentdebates:active|publish=no}}' );
	$childRender = static fn (): ParserOutput => $render( $childSource );
	$apiHtml = static function ( array $params, bool $registered = false ) use ( $context, $services, $human ): string {
		$originalRequest = $context->getRequest();
		$originalTitle = $context->getTitle();
		$originalUser = $context->getUser();
		$derived = new DerivativeContext( $context );
		$derived->setUser( $registered ? $human : $services->getUserFactory()->newAnonymous() );
		$derived->setRequest( new FauxRequest( $params + [
			'action' => 'parse', 'prop' => 'text|revid', 'formatversion' => 2,
		] ) );
		// Match the reading service's synchronous internal API boundary.
		$context->setRequest( $derived->getRequest() );
		$context->setUser( $derived->getUser() );
		try {
			$api = new ApiMain( $derived, false, true );
			$api->execute();
			$result = $api->getResult()->getResultData( [ 'parse' ], [ 'Strip' => 'all' ] );
			$html = $result['text'] ?? null;
			check( is_string( $html ) && $html !== '', 'Real ApiParse returns HTML' );
			return $html;
		} finally {
			$context->setRequest( $originalRequest );
			$context->setTitle( $originalTitle );
			$context->setUser( $originalUser );
		}
	};
	$hasTitle = static fn ( string $html, string $title ): bool =>
		str_contains( $html, $title ) || str_contains( $html, str_replace( ' ', '_', $title ) );
	$shows = static fn ( ParserOutput $po, string $title ): bool =>
		str_contains( $po->getText(), $title ) || str_contains( $po->getText(), str_replace( ' ', '_', $title ) );
	$unavailable = $childRender();
	check( str_contains( $unavailable->getText(), 'wk-graph-navigation-unavailable' ),
		'Unavailable graph is not an orphan classification' );
	same( 0, $unavailable->getCacheExpiry(), 'Unavailable graph output is not cacheable' );
	$closedApi = $apiHtml( [ 'page' => $b ] );
	check( str_contains( $closedApi, 'wk-graph-navigation-unavailable' ) &&
		!$hasTitle( $closedApi, $alpha ) && !$hasTitle( $closedApi, $beta ),
		'Closed saved-page API refuses stale navigation' );
	check( str_contains( FragmentExtractor::canonical( $closedApi ), 'WD graph readable summary' ),
		'Reading content remains available while graph navigation is closed' );
	check( str_contains( $portal()->getText(), 'class="error"' ), 'Closed portal is an error, not empty ranking' );
	check( str_contains( $activePortal()->getText(), 'class="error"' ), 'Closed active portal is also an error' );
	$cold = $render( $argument(), 'wikidebates-argument-map' );
	check( $cold->getCacheExpiry() > 0, 'Private projection retains observation expiry while public seal is closed' );
	same( null, $cold->getExtensionData( GraphNavigationCache::DATA_KEY ), 'Private projection never uses reader authority' );
	$commit();
	$read = static fn (): array => RecentDebatePortal::observeGraphRankings( $services, $language, $contract );
	$closed = static function ( array $result, string $label ): void {
		same( 'unavailable', $result['status'], $label );
		check( !isset( $result['parents'], $result['modified'], $result['active'] ), 'No partial ranking' );
	};
	$publish = static function () use ( $db, $commit, $contract ): int {
		$epoch = Journal::epoch( $db );
		$commit();
		check( Journal::checkpoint( $db, $epoch, $contract, time() + 300, time() ), 'Fixture-only seal' );
		$commit();
		return $epoch;
	};
	$closed( $read(), 'No seal is not an empty ranking' );
	$epoch = $publish();
	$result = $read();
	same( 'candidate', $result['status'], 'Current recent source batch: ' . ( $result['reason'] ?? 'ok' ) );
	same( false, $result['authoritative'], 'Disposable observation grants no production authority' );
	same( array_map( $key, [ $b, $a, $orphan, $beta, $alpha ] ), array_keys( $result['parents'] ),
		'Human revision order survives later robot edit and excludes robot-only page' );
	$parents = array_map( $key, [ $alpha, $beta ] );
	same( $parents, $result['parents'][$key( $b )], 'Inherited roots through real argument relations' );
	same( $parents, $result['parents'][$key( $a )], 'Both direct debate roles count' );
	same( [], $result['parents'][$key( $orphan )], 'Genuine observed orphan contributes no root' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $alpha )], 'Debate contributes itself' );
	same( $parents, $result['modified'], 'Modified ranking first appearance and canonical title order' );
	same( array_reverse( $parents ), $result['active'], 'Equal distinct counts keep descending title tie' );
	$native = $childRender();
	check( is_array( $native->getExtensionData( GraphNavigationCache::DATA_KEY ) ),
		'Real no-SMW argument renderer selects reviewed SQL reader' );
	check( $shows( $native, $alpha ) && $shows( $native, $beta ) &&
		!str_contains( $native->getText(), 'wk-graph-navigation-unavailable' ), 'Both native roots visible in actual HTML' );
	same( 0, $native->getCacheExpiry(), 'Native HTML not cached during transition' );
	$registeredView = $render( $childSource, 'page-view', true );
	check( $shows( $registeredView, $alpha ) && $shows( $registeredView, $beta ),
		'Registered current page view uses public native relationships' );
	foreach ( [ false, true ] as $registered ) {
		foreach ( [ [ 'page' => $b ], [ 'pageid' => $childTitle->getArticleID() ] ] as $params ) {
			$html = $apiHtml( $params, $registered );
			check( $hasTitle( $html, $alpha ) && $hasTitle( $html, $beta ) &&
				!str_contains( $html, 'wk-graph-navigation-unavailable' ),
				'Real current saved-page ApiParse exposes both native roots' );
			check( str_contains( FragmentExtractor::canonical( $html ), 'WD graph readable summary' ),
				'Canonical reading content preserved for both API user types' );
		}
	}
	foreach ( [
		[ 'oldid' => $revision->getId() ],
		[ 'text' => $childSource, 'title' => $b, 'revid' => $revision->getId(), 'preview' => 1 ],
	] as $params ) {
		$refused = $apiHtml( $params );
		check( !$hasTitle( $refused, $alpha ) && !$hasTitle( $refused, $beta ) &&
			str_contains( $refused, 'wk-graph-navigation-unavailable' ),
			'Explicit oldid and supplied text/revid cannot impersonate current navigation' );
	}
	foreach ( [ $portal(), $activePortal() ] as $portalOutput ) {
		check( $shows( $portalOutput, $alpha ) && $shows( $portalOutput, $beta ) &&
			!str_contains( $portalOutput->getText(), 'class="error"' ), 'Real no-SMW recent portal renders native ranking' );
		same( 0, $portalOutput->getCacheExpiry(), 'Native portal output not cached during transition' );
	}
	$commit();

	$readDb = $services->getDBLoadBalancer()->getConnection(
		ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
	$names = RecentDebatePortal::names( $language );
	$sources = iterator_to_array( RecentDebatePortal::scanHumanSourceRows( $services, $names, 2, $readDb ), false );
	same( 5, count( $sources ), 'Keyset paging retains distinct human pages' );
	$wrong = $sources;
	$wrong[0]['revision']++;
	$closed( GraphRecentDebates::observeOnPrimary( $readDb, $services, $wrong, $language, $contract, $epoch ),
		'Stale current revision rejects the entire sample' );
	$closed( GraphRecentDebates::observeOnPrimary( $readDb, $services, $sources, $language, $contract, $epoch + 1 ),
		'Mixed epoch refuses entire sample' );

	// Real edit and exact-token repair, without SMW or descendant
	// semantic rewrites. The child's inherited ranking changes immediately
	// on a new verified graph observation even though it was not edited.
	fsSave( $beta, $debate() );
	fsFlush();
	$closed( $read(), 'Real committed relation removal closes fence' );
	check( str_contains( $childRender()->getText(), 'wk-graph-navigation-unavailable' ),
		'Dirty graph no longer renders former parent links as current' );
	check( str_contains( $portal()->getText(), 'class="error"' ), 'Dirty graph closes real portal' );
	$dirtyApi = $apiHtml( [ 'page' => $b ] );
	check( str_contains( $dirtyApi, 'wk-graph-navigation-unavailable' ) &&
		!$hasTitle( $dirtyApi, $alpha ) && !$hasTitle( $dirtyApi, $beta ),
		'Real ApiParse rejects previously read relationships after mutation' );
	check( str_contains( FragmentExtractor::canonical( $dirtyApi ), 'WD graph readable summary' ),
		'Dirty graph does not hide the main reading content' );
	$commit();
	$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $repair['status'], 'Verified incremental relation repair' );
	same( [], Journal::pending( $db ), 'Exact dirty tokens acknowledged' );
	$commit();
	$closed( $read(), 'Repair alone cannot republish authority' );
	$epoch = $publish();
	$result = $read();
	same( 'candidate', $result['status'], 'Fresh ranking after incremental repair' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $b )], 'Unedited descendant loses old inherited root' );
	same( [ $key( $alpha ), $key( $beta ) ], $result['active'], 'Remaining active counts reflect actual graph' );
	$updated = $childRender();
	check( $shows( $updated, $alpha ) && !$shows( $updated, $beta ),
		'Unedited child HTML reflects repaired native relationships' );
	$updatedApi = $apiHtml( [ 'page' => $b ] );
	check( $hasTitle( $updatedApi, $alpha ) && !$hasTitle( $updatedApi, $beta ),
		'Unedited child saved-page API reflects repaired graph' );
	$commit();

	// Real argument move: parent and descendant are connected through the
	// old redirect until the editorial follow-up rewrites the literal link.
	$renamed = 'WD native recent renamed parent';
	$old = Title::newFromText( $a );
	$new = Title::newFromText( $renamed );
	$move = $services->getMovePageFactory()->newMovePage( $old, $new )->move( $human, 'Fixture move', true );
	check( $move->isOK(), 'Real move with redirect succeeds without SMW' );
	fsFlush();
	Title::clearCaches();
	$closed( $read(), 'Real move closes the old graph fence' );
	$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $repair['status'], 'Verified repair covers old and new names and affected source' );
	same( [], Journal::pending( $db ), 'Move journal drained without source rewrites' );
	$commit();
	$publish();
	$result = $read();
	same( 'candidate', $result['status'], 'Current ranking after real move' );
	check( !isset( $result['parents'][$key( $a )] ) && isset( $result['parents'][$key( $renamed )] ),
		'Renamed source replaces old identity, not a duplicate source' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $b )], 'Descendant still inherits root through redirected relation' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $renamed )], 'New canonical source retains root' );

	// Destructive operations must not turn a closed or quarantined graph
	// into a successful empty ranking. Do not waive quarantine in tests.
	$page = $services->getWikiPageFactory()->newFromTitle( Title::newFromText( $orphan ) );
	$status = $services->getDeletePageFactory()->newDeletePage( $page, $human )
		->forceImmediate( true )->deleteUnsafe( 'Fixture delete' );
	check( $status->isOK(), 'Real delete without SMW' );
	fsFlush();
	$closed( $read(), 'Deleted source closes ranking authority' );
	$page = $services->getWikiPageFactory()->newFromTitle( Title::newFromText( $orphan ) );
	$status = $services->getUndeletePageFactory()->newUndeletePage( $page, $human )->undeleteUnsafe( 'Fixture restore' );
	check( $status->isOK(), 'Real restore without SMW' );
	fsFlush();
	$closed( $read(), 'Restore cannot reuse old checkpoint' );
} finally {
	$owner->release();
}
echo "OK: $language real no-SMW recent graph ranking, human order, save/repair, rename/redirect, delete and restore fence\n";
