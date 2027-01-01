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
define( 'WD_TEST_GRAPH_QUEUE', true );
// The production panel sends useskin=vector even with graph cache reuse disabled.
define( 'WD_TEST_GRAPH_PANEL_SKIN', true );
$reuse = getenv( 'WD_TEST_GRAPH_CACHE_REUSE' ) === '1';
$httpEnabled = getenv( 'WD_TEST_GRAPH_HTTP' ) === '1';
if ( $httpEnabled && !$reuse ) {
	throw new RuntimeException( 'HTTP lab requires the reviewed render cache' );
}
// Keep the targeted mutation sequence isolated from the existing full
// regression fixture. Farm HTTP CI automatically executes each, with
// separate disposable databases and no changes to production commands.
if ( $httpEnabled && getenv( 'WD_TEST_TARGETED_REPLAY' ) !== '1' &&
	getenv( 'WD_TEST_CHRONOLOGY_COLD' ) !== '1' && getenv( 'WD_TEST_PROFILE_REUSE' ) !== '1' &&
	getenv( 'WD_TEST_REVIEWED_PARALLEL' ) !== '1' &&
	getenv('WD_TEST_STANDARD_MOBILE_PROFILE') !== '1' && getenv('WD_TEST_SHARED_READING') !== '1' ) {
	$process = proc_open( [ PHP_BINARY, __FILE__, $language ], [ STDIN, STDOUT, STDERR ],
		$pipes, null, array_merge( getenv(), [ 'WD_TEST_TARGETED_REPLAY' => '1' ] ) );
	checkTargetedReplayProcess( $process );
	$process = proc_open( [ PHP_BINARY, __FILE__, $language ], [ STDIN, STDOUT, STDERR ],
		$pipes, null, array_merge( getenv(), [ 'WD_TEST_PROFILE_REUSE' => '1' ] ) );
	if ( !is_resource( $process ) || proc_close( $process ) !== 0 ) {
		throw new RuntimeException( 'Isolated reviewed HTML profile regression failed' );
	}
	// The separate scoped reader fixture owns its own disposable DB,
	// reviewed contract, actual HTTP server and real authenticated session.
	$process = proc_open( [ PHP_BINARY, __DIR__ . '/argumentGraphScopedReviewed.php', $language ],
		[ STDIN, STDOUT, STDERR ], $pipes, null, array_merge( getenv(), [ 'WD_TEST_SCOPED_HTTP' => '1' ] ) );
	if ( !is_resource( $process ) || proc_close( $process ) !== 0 ) {
		throw new RuntimeException( 'Isolated sealed scoped HTTP regression failed' );
	}
	// Keep the real supervisor mutation/restart scenario in the required
	// Farm HTTP campaign, not only in a one-off test branch.
	$process = proc_open([PHP_BINARY, __FILE__, $language], [STDIN, STDOUT, STDERR],
		$pipes, null, array_merge(getenv(), ['WD_TEST_REVIEWED_PARALLEL' => '1']));
	if (!is_resource($process) || proc_close($process) !== 0) {
		throw new RuntimeException('Isolated reviewed parallel graph regression failed');
	}
}
function checkTargetedReplayProcess( $process ): void {
	if ( !is_resource( $process ) || proc_close( $process ) !== 0 ) {
		throw new RuntimeException( 'Isolated targeted HTTP replay regression failed' );
	}
}
if ( $reuse ) {
	define( 'WD_TEST_GRAPH_RENDER_CACHE', true );
	define( 'WD_TEST_GRAPH_PREWARM_WINDOW', true );
}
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
// Only the mandatory CI parallel child may use real wiki IDs. The
// environment helper independently requires an empty, network-disabled
// disposable MariaDB instance before creating either named database.
if ($httpEnabled && getenv('WD_TEST_REVIEWED_PARALLEL') === '1' &&
	getenv('GITHUB_ACTIONS') === 'true' && getenv('CI') === 'true') {
	define('WD_TEST_DUAL_WIKI_HTTP', true);
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphJournalProbe.php';
if ( $httpEnabled ) { require __DIR__ . '/argumentGraphHttpLab.php'; }

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Reading\FragmentExtractor;
use MediaWiki\Extension\Wikidebates\Reading\FragmentService;
use MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRecentDebates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMoveReadiness;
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
$saveAt = static function ( string $name, string $source, string $timestamp,
	string $comment = 'Isolated Wikidebates integration test'
): void {
	MWTimestamp::setFakeTime( $timestamp );
	try {
		fsSave( $name, $source, null, $comment );
		fsFlush();
	} finally {
		MWTimestamp::setFakeTime( false );
	}
};
$readingRetainedSecurity = getenv('WD_TEST_READING_RETAINED_SECURITY') === '1';
if ($readingRetainedSecurity) {
	check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
		getenv('WD_TEST_READING_RETAINED_HTML') === '1' &&
		getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
		getenv('WD_TEST_INDIRECT_FILE_RETENTION') === '1', 'Explicit disposable retained Reading security fixture');
	fsSave('Template:WD retained source witness', 'WD updated public template bytes');
	fsFlush();
	$commit();
}
$childSource = $argument( '|summary=WD graph readable summary' . ($readingRetainedSecurity ? ' changed' : '') );
// Exercise both legacy HTML-encoded and ordinary Unicode revision comments.
$encodedComment = 'WD encoded c&#39;est &quot;cit&eacute;&quot; &amp; d&#xE9;bat &rsquo; ' .
	'&lt;img src=x onerror=alert(1)&gt; &#91;&#91;WD encoded link&#93;&#93; &amp;lt;';
$plainComment = 'WD plain c\'est "cité" & débat ’ <img src=x onerror=alert(1)> &unknown;';
$saveAt( $b, $childSource, '20260105000000', $encodedComment );
$saveAt( $a, $argument( $field( 'Justification', $b ) ), '20260104000000', $plainComment );
$saveAt( $alpha, $debate( $field( $roles[0], $a ) ), '20260101000000' );
$saveAt( $beta, $debate( $field( $roles[1], $a ) ), '20260102000000' );
$saveAt( $orphan, $argument(), '20260103000000' );
$fsUser = $bot;
$saveAt( $a, $argument( $field( 'Justification', $b ) . '|summary=Robot edit' ), '20260106000000' );
$saveAt( $robotOnly, $argument(), '20260107000000' );
$fsUser = $human;
$commit();

// Real outer pages for testing parser-cache admission; never cache the
// synthetic diagnostic portal output under the child's revision.
$portalName = 'Project:WD reviewed recent portals';
$portalSource = '{{#recentdebates:modified|publish=no}}' . "\n" . '{{#recentdebates:active|publish=no}}';
$neutralName = 'Project:WD reviewed ordinary page';
if ( $reuse ) {
	fsSave( $portalName, $portalSource );
	fsSave( $neutralName, 'Ordinary content independent of the graph' );
	if (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1') {
		fsSave(Title::makeTitle(NS_MEDIAWIKI, 'Wd-durable-source-fixture')->getPrefixedText(),
			'WD original public interface source');
	}
	fsFlush();
	$commit();
}
$owner = new GraphInstallation( $db, str_repeat( 'd', 32 ) );
$owner->acquire();
$httpLab = null;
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
	$probeDb = ArgumentGraphJournalProbe::primary();
	$probeTimes = [];
	for ( $i = 0; $i < 25; $i++ ) {
		$probeStart = hrtime( true );
		same( 'idle', ArgumentGraphJournalProbe::observe( $probeDb ), 'Clean journal never signals an early wakeup' );
		$probeTimes[] = ( hrtime( true ) - $probeStart ) / 1e6;
	}
	sort( $probeTimes, SORT_NUMERIC );
	echo json_encode( [ 'type' => 'wd-graph-journal-probe-lab', 'language' => $language,
		'cache_reuse' => $reuse, 'samples' => count( $probeTimes ),
		'median_ms' => round( $probeTimes[12], 3 ), 'max_ms' => round( $probeTimes[24], 3 ),
	], JSON_THROW_ON_ERROR ) . "\n";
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
	$snapshot = $childRender();
	check( !str_contains( $snapshot->getText(), 'wk-graph-navigation-unavailable' ) &&
		$shows( $snapshot, $alpha ) && $shows( $snapshot, $beta ),
		'Committed navigation is visible without a checkpoint' );
	same( 0, $snapshot->getCacheExpiry(), 'Uncertified navigation is not cacheable' );
	same( [ 'status' => 'blocked' ], $snapshot->getExtensionData( GraphRenderCache::DATA_KEY ),
		'Uncertified navigation cannot enter shared cache' );
	$snapshotApi = $apiHtml( [ 'page' => $b ] );
	check( !str_contains( $snapshotApi, 'wk-graph-navigation-unavailable' ) &&
		$hasTitle( $snapshotApi, $alpha ) && $hasTitle( $snapshotApi, $beta ),
		'Saved-page API displays committed navigation without a checkpoint' );
	check( str_contains( FragmentExtractor::canonical( $snapshotApi ), 'WD graph readable summary' ),
		'Reading content remains available with committed navigation' );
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
	$contributions = static fn ( string $name, int $limit = 100 ): ParserOutput =>
		$render( '{{#recentdebatechanges:page=' . $name . '|limit=' . $limit . '}}' );
	$nativeContributions = new ReflectionMethod(
		\MediaWiki\Extension\Wikidebates\RecentDebateChanges::class, 'queryNativeRecentChanges' );
	$inspectContributions = static function ( string $name ) use ( $nativeContributions ): array {
		$diagnostic = [];
		$result = $nativeContributions->invokeArgs( null, [ Title::newFromText( $name ), 100, &$diagnostic ] );
		return [ $result, $diagnostic ];
	};
	$panelRequest = static fn ( string $name ): array => [
		'text' => '{{#recentdebatechanges: page=' . $name . '|limit=100}}',
		'contentmodel' => 'wikitext', 'usearticle' => 1, 'redirects' => 1,
		'useskin' => 'vector', 'uselang' => $language,
	];
	$closed( $read(), 'No seal is not an empty ranking' );
	[ $refusal, $diagnostic ] = $inspectContributions( $alpha );
	check( is_string( $refusal ), 'Unavailable contribution diagnostic does not return rows' );
	same( 'fence-unavailable', $diagnostic['stage'], 'Closed certificate has an exact internal reason' );
	$refusedPanel = $apiHtml( $panelRequest( $alpha ) );
	check( str_contains( $refusedPanel, 'class="error"' ) &&
		!$hasTitle( $refusedPanel, $b ), 'Actual button ApiParse refuses a closed fence' );
	same( null, GraphPreparationWindow::open(), 'Unsealed graph cannot start background preparation' );
	check( str_contains( $contributions( $alpha )->getText(), 'class="error"' ),
		'Closed graph is not an empty contribution panel' );
	$epoch = $publish();
	$preparationWindow = null;
	$preparationFence = null;
	if ( $reuse ) {
		// Near expiry is a scheduling deferral, not an outage for ordinary readers.
		check( Journal::checkpoint( $db, $epoch, $contract, time() + 5, time() ), 'Fixture near-expiry seal' );
		$commit();
		same( null, GraphPreparationWindow::open(), 'Too little certificate lifetime to start a new page' );
		same( $epoch, $publish(), 'Ordinary checkpoint renewal keeps the graph generation' );
		$preparationFence = GraphPreparationWindow::capture();
		same( [ 'contract' => $contract, 'epoch' => $epoch ], $preparationFence,
			'Parallel supervisor captures the exact clean contract and generation' );
		same( null, GraphPreparationWindow::open( [ 'contract' => $contract, 'epoch' => $epoch + 1 ] ),
			'Worker cannot open a different reserved generation' );
		same( null, GraphPreparationWindow::open( [ 'contract' => str_repeat( 'f', 64 ), 'epoch' => $epoch ] ),
			'Worker cannot open a different reserved contract' );
		$preparationWindow = GraphPreparationWindow::open( $preparationFence );
		check( $preparationWindow instanceof Closure && $preparationWindow(), 'Real MariaDB clean window opens' );
		same( $epoch, $publish(), 'Renewal without graph changes keeps the window' );
		check( $preparationWindow(), 'Live window survives certificate renewal' );
		same( $preparationFence, GraphPreparationWindow::capture(), 'Renewal keeps the reserved fence' );
		check( GraphPreparationWindow::open( $preparationFence ) instanceof Closure,
			'New worker page admits the same renewed generation' );
	} else {
		same( null, GraphPreparationWindow::open(), 'Disabled reviewed cache cannot launch background preparation' );
	}
	$fetchContributions = new ReflectionMethod(
		\MediaWiki\Extension\Wikidebates\RecentDebateChanges::class, 'fetchRecentChanges' );
	$items = $fetchContributions->invoke( null, $alpha, 100 );
	check( is_array( $items ), 'Native contributions without SMW' );
	[ $diagnosticItems, $diagnostic ] = $inspectContributions( $alpha );
	same( $items, $diagnosticItems, 'Diagnostic observes the actual native reader' );
	same( 'available', $diagnostic['status'], 'Successful native contribution diagnostic' );
	same( count( $items ), $diagnostic['count'], 'No revision content in the diagnostic' );
	same( [ $encodedComment, $plainComment ], array_column( $items, 'summary' ),
		'Original stored revision comments are unchanged' );
	foreach ( [ false, true ] as $registered ) {
		$panelHtml = $apiHtml( $panelRequest( $alpha ), $registered );
		check( str_contains( $panelHtml, 'onglet-externe' ) &&
			!str_contains( $panelHtml, 'class="error"' ) &&
			$hasTitle( $panelHtml, $b ) && $hasTitle( $panelHtml, $a ),
			'Actual button ApiParse succeeds for both visitor types' );
		// Strip real markup before decoding references, as in the browser's visible text.
		$panelText = html_entity_decode( strip_tags( $panelHtml ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		check( str_contains( $panelText, 'WD encoded c\'est "cité" & débat ’ ' .
			'<img src=x onerror=alert(1)> [[WD encoded link]] &lt;' ),
			'Legacy decimal, hexadecimal and named entities render once as literal text' );
		check( str_contains( $panelText, $plainComment ), 'Ordinary Unicode, raw HTML and unknown entities stay literal' );
		check( !preg_match( '/<img\b[^>]*onerror/i', $panelHtml ), 'Neither encoded nor raw HTML can inject an element' );
	}
	same( [ $b, $a ], array_column( $items, 'title' ), 'Nested and direct human contributions sorted' );
	same( [ $a, '' ], array_column( $items, 'argument_concerne' ), 'Debate-specific first argument on the selected path' );
	same( [ $human->getName(), $human->getName() ], array_column( $items, 'user_label' ),
		'Later robot edit does not replace the human author' );
	same( [ $b ], array_column( $fetchContributions->invoke( null, $alpha, 1 ), 'title' ),
		'Native limit applies after membership' );
	same( [ $b, $a ], array_column( $fetchContributions->invoke( null, $beta, 100 ), 'title' ),
		'Same argument legitimately contributes to two debates' );
	$contributionOutput = $contributions( $alpha );
	check( str_contains( $contributionOutput->getText(), 'onglet-externe' ) &&
		!str_contains( $contributionOutput->getText(), 'class="error"' ), 'Parser contribution panel renders without SMW' );
	same( 0, $contributionOutput->getCacheExpiry(), 'Historical metadata never enters reusable ParserCache' );
	same( [ 'status' => 'blocked' ], $contributionOutput->getExtensionData( GraphRenderCache::DATA_KEY ),
		'Native contribution panel prevents HTML reuse' );
	$commit();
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
	if ( $reuse ) {
		check( $native->getCacheExpiry() > 0, 'Reviewed argument has bounded reusable output' );
	} else {
		same( 0, $native->getCacheExpiry(), 'Native HTML not cached during transition' );
	}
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
		if ( $reuse ) {
			check( $portalOutput->getCacheExpiry() > 0, 'Reviewed portal output can be cached' );
		} else {
			same( 0, $portalOutput->getCacheExpiry(), 'Native portal output not cached during transition' );
		}
	}
	$commit();

	$cache = $services->getParserCache();
	$viewOptions = static function (): ParserOptions {
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason( 'page-view' );
		return $options;
	};
	$cachedPage = static function ( string $name ) use ( $services ) {
		$title = Title::newFromText( $name );
		return $services->getPageStore()->getPageByName( $title->getNamespace(), $title->getDBkey(),
			\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
	};
	$hit = static fn ( string $name ) => $cache->get( $cachedPage( $name ), $viewOptions() );
	$fragment = static function () use ( $context, $services, $b, $human ): array {
		$originalRequest = $context->getRequest();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		$context->setRequest( new FauxRequest( [ 'action' => 'wikidebatesreading', 'page' => $b, 'useskin' => 'vector' ] ) );
		try {
			return FragmentService::read( $context, $b, 'vector' );
		} finally {
			$context->setRequest( $originalRequest );
			$context->setUser( $human );
		}
	};
	if ( $reuse ) {
		check( GraphRenderCache::enabled(), 'Reviewed no-SMW cache admission explicitly enabled' );
		$stamp = $native->getExtensionData( GraphRenderCache::DATA_KEY );
		same( $epoch, $stamp['epoch'], 'Argument witness binds exact SQL epoch' );
		same( GraphRenderCache::REVERSE_PROOF_VERSION, $stamp['version'], 'Complete reverse proof version' );
		check( $native->getCacheExpiry() > $stamp['valid_until'] - time(), 'Static parser output is not clamped to original lease' );
		same( 4, count( $stamp['nodes'] ), 'Witness includes child, intermediate parent and both roots' );
		$cache->save( $native, $cachedPage( $b ), $viewOptions() );
		$commit();
		check( $hit( $b ) instanceof ParserOutput, 'Real ParserCache hit for native argument' );
		$commit();
		foreach ( [ $portalName => $portalSource, $neutralName => 'Ordinary content independent of the graph' ] as $name => $source ) {
			$title = Title::newFromText( $name );
			$context->setTitle( $title );
			$context->setUser( $services->getUserFactory()->newAnonymous() );
			$context->setRequest( new FauxRequest() );
			$options = $viewOptions();
			$page = $cachedPage( $name );
			$po = $services->getParserFactory()->create()->parse( $source, $title, $options, true, true, $page->getLatest() );
			$context->setUser( $human );
			$proof = $po->getExtensionData( GraphRenderCache::DATA_KEY );
			check( is_array( $proof ) && $po->isCacheable(), 'Complete current outer-page proof' );
			if ( $name === $portalName ) {
				check( is_string( $proof['recent_sample'] ) && $proof['epoch'] === $epoch,
					'Combined portal witness includes exact human sample' );
			} else {
				same( null, $proof['epoch'], 'Independent page is not tied to graph epoch' );
			}
			$cache->save( $po, $page, $options );
			$commit();
			check( $hit( $name ) instanceof ParserOutput, 'Actual ParserCache accepts ' . $name );
			$commit();
		}
		$context->setTitle( $childTitle );
		$projectionOptions = ParserOptions::newFromAnon();
		$projectionOptions->setRenderReason( 'wikidebates-argument-map' );
		check( !$cache->get( $cachedPage( $b ), $projectionOptions ), 'Graph HTML cannot be replayed as private projection' );
		$commit();
		$first = $fragment();
		same( 'parser', $first['source'], 'Cold reading request renders current page' );
		check( str_contains( $first['html'], 'WD graph readable summary' ) && !isset( $first['_graph_cache'] ),
			'Reading result excludes internal witness' );
		$commit();
		$warm = $fragment();
		same( 'fragment-cache', $warm['source'], 'Actual disk reading-fragment hit' );
		same( $first['html'], $warm['html'], 'Identical reading bytes on admitted hit' );
		check( !isset( $warm['_graph_cache'] ), 'Cached result excludes internal witness' );
		$commit();
		$denied = Title::newFromText( $a )->getDBkey();
		$deny = $services->getHookContainer()->scopedRegister( 'getUserPermissionsErrors',
			static function ( $title, $user, $action, &$result ) use ( $denied ): bool {
				if ( $action === 'read' && !$user->isRegistered() && $title->getDBkey() === $denied ) {
					$result = 'badaccess-group0';
					return false;
				}
				return true;
			} );
		try {
			check( is_string( $fetchContributions->invoke( null, $alpha, 100 ) ),
				'Hidden ancestor refuses contribution membership even without a new journal token' );
			check( !$hit( $b ) && !$hit( $portalName ), 'Permission revocation vetoes all graph-dependent cached output' );
			check( $hit( $neutralName ) instanceof ParserOutput, 'Independent cache unaffected by unrelated permission change' );
			$commit();
			same( 'parser', $fragment()['source'], 'Permission revocation vetoes previous reading fragment' );
			$commit();
			same( $epoch, Journal::epoch( $db ), 'Permission-only cache veto never advances epoch' );
			same( [], Journal::pending( $db ), 'Permission-only cache veto never touches pages' );
			$commit();
		} finally { $deny = null; }
		check( $hit( $b ) instanceof ParserOutput, 'Restored public permission readmits original valid cache' );
		$commit();
	}

	if ( getenv( 'WD_TEST_TARGETED_REPLAY' ) === '1' ) {
		check( $reuse, 'Targeted cache replay requires reviewed reuse' );
		require __DIR__ . '/argumentGraphTargetedReplay.php';
		return;
	}

	if ( $httpEnabled ) {
		$commit();
		$httpLab = new WDGraphHttpLab( $temporary, MW_INSTALL_PATH, $testSocket, $testDatabase, $language,
			WD_TEST_GRAPH_READ_REVIEW, Title::newFromText( $a )->getDBkey() );
		if (getenv('WD_TEST_SHARED_READING') === '1') {
			check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true',
				'Isolated shared Reading HTTP fixture only');
			$publish();
			if (getenv('WD_TEST_READING_PARSER_DEADLINE') === '1') {
				$httpLab->assertReadingParserDeadline($b);
				return;
			}
			if (getenv('WD_TEST_READING_RETAINED_HTML') !== '1') {
				$httpLab->warmGroup( [ [ $b, [ $alpha, $beta ], [] ] ] );
			}
			$readerName = 'WD graph reading reader';
			$reader = $services->getUserFactory()->newFromName( $readerName );
			check( $reader !== null && !$reader->isRegistered(), 'New disposable Reading account' );
			$reader->addToDatabase();
			$readerPassword = 'Reading-' . bin2hex( random_bytes( 20 ) ) . '!';
			$readingAuth = new \MediaWiki\Auth\PasswordAuthenticationRequest();
			$readingAuth->username = $readerName;
			$readingAuth->password = $readingAuth->retype = $readerPassword;
			$readingAuth->action = \MediaWiki\Auth\AuthManager::ACTION_CHANGE;
			$services->getAuthManager()->changeAuthenticationData( $readingAuth );
			$commit();
			if (getenv('WD_TEST_READING_RETAINED_HTML') === '1') {
				$httpLab->assertReadingRetainedHtml($b, $a, $human->getId(), $readerName, $readerPassword);
				return;
			}
			$httpLab->assertSharedRegisteredReading( $b, $readerName, $readerPassword, $neutralName );
			return;
		}
		if (getenv('WD_TEST_STANDARD_MOBILE_PROFILE') === '1') {
			check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true',
				'Disposable standard mobile CI only');
			$publish();
			if (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1') {
				$httpLab->probeDurablePublicScope($b, $alpha, $neutralName, $human->getId(),
					static function () use ($db, $commit, $probeDb): void {
						$commit();
						$db->doAtomicSection(__METHOD__, static fn () => Journal::invalidateAll($db));
						$commit();
						same('quarantined', ArgumentGraphJournalProbe::observe($probeDb),
							'Native journal records global quarantine');
					}, $beta);
			} else {
				$httpLab->probeStandardMobileProfile($b, $orphan, $alpha);
			}
			return;
		}
		if (getenv('WD_TEST_REVIEWED_PARALLEL') === '1') {
			$publish();
			$httpLab->probeReviewedParallel($b, $neutralName, $alpha, $beta, $publish,
				static function () use ($beta, $debate, $commit, $db): void {
					fsSave($beta, $debate());
					fsFlush();
					$commit();
					check(Journal::pending($db) !== [], 'Real in-flight ancestor edit closes the graph');
					same(null, GraphPreparationWindow::capture(), 'Dirty generation refuses new preparation');
					$commit();
				},
				static function () use ($db, $commit, $publish): int {
					$result = GraphRepairBatch::runCampaign(100, 10, false, 50, null, true, true, true);
					same('reconciled-candidates', $result['status'], 'Real graph repair after paused supervisor');
					same([], Journal::pending($db), 'Real dirty journal drained');
					$commit();
					return $publish();
				},
				static function () use ($alpha, $debate, $commit, $db): void {
					// Start the second edit with no read transaction carried over
					// from the first graph repair or the historical fixture.
					$commit();
					fsSave($alpha, $debate());
					fsFlush();
					$commit();
					check(Journal::pending($db) !== [], 'Second real relation edit closes graph');
					same(null, GraphPreparationWindow::capture(), 'Second dirty generation refuses preparation');
					$commit();
				});
			return;
		}
		if ( getenv( 'WD_TEST_PROFILE_REUSE' ) === '1' ) {
			$publish();
			$httpLab->probeReviewedProfile( $b, $neutralName, $orphan );
			return;
		}
		if ( getenv( 'WD_TEST_CHRONOLOGY_COLD' ) === '1' ) {
			$publish();
			$httpLab->probeChronologyCold( [ $b, $neutralName ] );
			return;
		}
		$httpLab->seedLegacy( $b );
		$httpLab->assertExternalVeto( $b, 'veto-output', 'not-public' );
		$httpLab->assertExternalVeto( $b, 'veto-messages', 'header-x-response-substitute' );
		$httpLab->assertExternalVeto( $b, 'elapsed-parser-deadline', 'parser-deadline-elapsed' );
		// Use a real short fixture lease, not an edited cache timestamp.
		// Warm all three paths before expiry, then renew the same generation.
		$firstLease = time() + 30;
		check( Journal::checkpoint( $db, $epoch, $contract, $firstLease, time() ), 'Short live HTTP fixture lease' );
		$commit();
		$leaseOutput = $childRender();
		$leaseStamp = $leaseOutput->getExtensionData( GraphRenderCache::DATA_KEY );
		same( $firstLease, $leaseStamp['valid_until'], 'Parser proof observes the short original deadline' );
		$cache->save( $leaseOutput, $cachedPage( $b ), $viewOptions() );
		$commit();
		$httpLab->warmGroup( [
			[ $b, [ $alpha, $beta ], [] ],
			[ $portalName, [ $alpha, $beta ], [] ],
			[ $neutralName, [ 'Ordinary content independent of the graph' ], [] ],
		] );
		// Both normal cold requests above must still have been MISS, so
		// the expired candidate was not published. Recovery must HIT.
		echo "WD_REVIEWED_PARSER_DEADLINE_HTTP=PASS\n";
		$leaseCold = $httpLab->readApi( $b, 'vector', 'parser', 'short-lease-cold' );
		$leaseWarm = $httpLab->readApi( $b, 'minerva', 'fragment-cache', 'short-lease-warm' );
		same( $leaseCold['html'], $leaseWarm['html'], 'Same reviewed API bytes within original lease' );
		check( time() < $firstLease, 'Warming completed under original live lease' );
		same( $epoch, $publish(), 'Renew without graph generation change' );
		while ( time() <= $firstLease ) { usleep( 100000 ); }
		$afterLease = $hit( $b );
		check( $afterLease instanceof ParserOutput, 'ParserCache survives original lease deadline' );
		same( $leaseStamp, $afterLease->getExtensionData( GraphRenderCache::DATA_KEY ), 'No new parser proof was generated' );
		$httpLab->assertHit( $b );
		$httpLab->assertHit( $portalName );
		$httpLab->assertLocal( $b, true );
		$afterApi = $httpLab->readApi( $b, 'vector', 'fragment-cache', 'renewed-lease-api' );
		same( $leaseWarm['html'], $afterApi['html'], 'Existing API fragment survives original lease' );
		$commit();
		// Disposable fixture only: let the CURRENT lease become expired.
		// No authorization is inferred from old bytes while the gate is closed.
		$db->update( Journal::TABLE, [ 'wagc_valid_until' => time() - 1 ],
			[ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ], __METHOD__ );
		$commit();
		check( !$hit( $b ), 'Expired current certificate vetoes ParserCache' );
		$commit();
		$httpLab->assertLocal( $b, false );
		$httpLab->readApi( $b, 'vector', 'parser', 'expired-current-lease' );
		same( $epoch, $publish(), 'Fresh clean lease recovers unchanged graph' );
		$httpLab->assertHit( $b );
		$httpLab->readApi( $b, 'minerva', 'fragment-cache', 'recertified-same-epoch' );
		// In the disposable fixture, make the current projection due but
		// keep its earlier expiry beyond the live 300-second lease. Use
		// the real traced no-op transaction, never forge a cache witness.
		$renewProjection = static function () use ( $db, $b, $cachedPage, $language, $contract, $epoch, $commit ): void {
			$id = $cachedPage( $b )->getId();
			$oldExpiry = time() + 600;
			$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => $oldExpiry ],
				[ 'wagp_page' => $id ], __METHOD__ );
			$commit();
			$source = GraphStore::preparePage( $id, false, true, true );
			$commit();
			$renewed = GraphStore::renewIdentical( [ $source ], $language, $contract, $epoch );
			$commit();
			same( 'renewed-identically', $renewed['status'], 'Traced identical expiry renewal: ' . ( $renewed['reason'] ?? 'ok' ) );
			same( $epoch, Journal::epoch( $db ), 'Projection renewal retains exact cache generation' );
			same( [], Journal::pending( $db ), 'Projection renewal creates no dirty token' );
			$commit();
		};
		$renewProjection();
		$afterProjection = $hit( $b );
		check( $afterProjection instanceof ParserOutput, 'ParserCache survives an actual no-op projection renewal' );
		same( $leaseStamp, $afterProjection->getExtensionData( GraphRenderCache::DATA_KEY ), 'Original parser witness retained' );
		$httpLab->assertHit( $b );
		$httpLab->assertLocal( $b, true );
		$projectionApi = $httpLab->readApi( $b, 'vector', 'fragment-cache', 'projection-renewal-api' );
		same( $leaseWarm['html'], $projectionApi['html'], 'Direct API bytes unchanged after no-op projection renewal' );
		$commit();
		$httpLab->assertExternalVeto( $b, 'veto-eligibility', 'extension-veto' );
		$httpLab->assertCookieBypass( $b );
		$httpLab->assertHit( $b );
		$httpLab->assertLocal( $b, true );
		$httpLab->benchmarkReadingApi( $b );
		$httpLab->assertReviewedCookieReplay( $b );
		$readerName = 'WD graph reading reader';
		$reader = $services->getUserFactory()->newFromName( $readerName );
		check( $reader !== null && !$reader->isRegistered(), 'New disposable Reading account' );
		$reader->addToDatabase();
		$readerPassword = 'Reading-' . bin2hex( random_bytes( 20 ) ) . '!';
		$readingAuth = new \MediaWiki\Auth\PasswordAuthenticationRequest();
		$readingAuth->username = $readerName;
		$readingAuth->password = $readingAuth->retype = $readerPassword;
		$readingAuth->action = \MediaWiki\Auth\AuthManager::ACTION_CHANGE;
		$services->getAuthManager()->changeAuthenticationData( $readingAuth );
		$commit();
		$httpLab->assertSharedRegisteredReading( $b, $readerName, $readerPassword );
		$preparedReading = $httpLab->assertReading( $b, 'created', 'vector-file' );
		$cachedReading = $httpLab->assertReading( $b, 'already-valid', 'fragment-cache', 'read' );
		same( $preparedReading['html'], $cachedReading['html'], 'Derived reading bytes replay unchanged' );
		$renewProjection();
		$httpLab->assertHit( $b );
		$afterDerivedRenewal = $httpLab->readApi( $b, 'minerva', 'fragment-cache', 'projection-renewal-derived' );
		same( $preparedReading['html'], $afterDerivedRenewal['html'], 'Derived fragment survives actual no-op projection renewal' );
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$apiReading = $httpLab->readApi( $b, $skin, 'fragment-cache', 'prepared-html' );
			same( $preparedReading['html'], $apiReading['html'],
				'Real API reuses the background-prepared fragment on both skins' );
		}
		foreach ( [ 'body', 'reason', 'expiry' ] as $corruption ) {
			$httpLab->corruptReading( $b, $corruption );
			$repaired = $httpLab->assertReading( $b, 'created', 'vector-file' );
			same( $preparedReading['html'], $repaired['html'], 'Invalid derived proof is rebuilt from the valid HTML' );
		}
		$httpLab->setFlag( 'deny-parent', true );
		try {
			$httpLab->closed( $b, [ $alpha, $beta ], 'wk-graph-navigation-unavailable' );
			$httpLab->assertLocal( $b, false );
			$httpLab->assertReading( $b, 'deferred-reviewed-html', null );
			$httpLab->closed( $portalName, [ $alpha, $beta ], 'class="error"' );
			$httpLab->assertHit( $neutralName );
		} finally { $httpLab->setFlag( 'deny-parent', false ); }
		$httpLab->assertHit( $b );
		$httpLab->assertHit( $portalName );
		$httpLab->setFlag( 'disable-html', true );
		try {
			$httpLab->assertBypass( $b );
			$httpLab->assertReading( $b, 'deferred-reviewed-html', null );
		} finally { $httpLab->setFlag( 'disable-html', false ); }
		$httpLab->setFlag( 'rotate-domain', true );
		$httpLab->warmMinervaFirst( $b, [ $alpha, $beta ] );
		$httpLab->warmGroup( [
			[ $portalName, [ $alpha, $beta ], [] ],
			[ $neutralName, [ 'Ordinary content independent of the graph' ], [] ],
		] );
	}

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
	same( 'dirty', ArgumentGraphJournalProbe::observe( $probeDb ), 'Committed editorial mutation signals wakeup' );
	if ( $preparationWindow !== null ) {
		check( !$preparationWindow(), 'Actual native source edit closes the open preparation window' );
		same( null, GraphPreparationWindow::open(), 'Dirty journal prevents a new background page' );
	}
	check( is_string( $fetchContributions->invoke( null, $beta, 100 ) ),
		'Dirty graph refuses former membership rather than using a stale cache' );
	if ( $httpLab ) {
		$commit();
		$httpLab->uncachedSnapshot( $b, [ $alpha, $beta ] );
		$httpLab->assertLocal( $b, false );
		$httpLab->assertReading( $b, 'deferred-reviewed-html', null );
		$httpLab->closed( $portalName, [ $alpha, $beta ], 'class="error"' );
		$httpLab->assertHit( $neutralName );
	}
	if ( $reuse ) {
		check( !$hit( $b ) && !$hit( $portalName ), 'Dirty journal vetoes real dependent ParserCache values' );
		check( $hit( $neutralName ) instanceof ParserOutput, 'Independent cache survives dirty journal' );
		$commit();
		same( 'parser', $fragment()['source'], 'Dirty journal refuses old reading-fragment hit' );
		$commit();
	}
	$dirtyView = $childRender();
	check( !str_contains( $dirtyView->getText(), 'wk-graph-navigation-unavailable' ) &&
		$shows( $dirtyView, $alpha ) && $shows( $dirtyView, $beta ),
		'Pending repair leaves both committed parent links visible' );
	same( 0, $dirtyView->getCacheExpiry(), 'Pending repair output is not cacheable' );
	check( str_contains( $portal()->getText(), 'class="error"' ), 'Dirty graph closes real portal' );
	$dirtyApi = $apiHtml( [ 'page' => $b ] );
	check( !str_contains( $dirtyApi, 'wk-graph-navigation-unavailable' ) &&
		$hasTitle( $dirtyApi, $alpha ) && $hasTitle( $dirtyApi, $beta ),
		'Real ApiParse displays committed relationships until repair' );
	check( str_contains( FragmentExtractor::canonical( $dirtyApi ), 'WD graph readable summary' ),
		'Dirty graph does not hide the main reading content' );
	$commit();
	$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $repair['status'], 'Verified incremental relation repair' );
	same( [], Journal::pending( $db ), 'Exact dirty tokens acknowledged' );
	$commit();
	same( 'idle', ArgumentGraphJournalProbe::observe( $probeDb ), 'Repaired journal stops signalling wakeup without certifying readers' );
	$closed( $read(), 'Repair alone cannot republish authority' );
	$repairedView = $childRender();
	check( $shows( $repairedView, $alpha ) && !$shows( $repairedView, $beta ) &&
		!str_contains( $repairedView->getText(), 'wk-graph-navigation-unavailable' ),
		'Committed repair is visible even before the next checkpoint' );
	same( 0, $repairedView->getCacheExpiry(), 'Uncertified repaired output is not cacheable' );
	same( null, GraphPreparationWindow::open(), 'Repaired but unsealed generation cannot begin a prewarm' );
	$epoch = $publish();
	if ( $preparationWindow !== null ) {
		check( !$preparationWindow(), 'Old window cannot revive in a newly certified generation' );
		same( null, GraphPreparationWindow::open( $preparationFence ),
			'An old parallel session cannot silently adopt a later clean generation' );
		check( GraphPreparationWindow::capture() !== $preparationFence,
			'A new explicit supervisor session may reserve the new generation' );
		$newWindow = GraphPreparationWindow::open();
		check( $newWindow instanceof Closure && $newWindow(), 'Freshly certified generation resumes prewarm' );
	}
	$result = $read();
	same( 'candidate', $result['status'], 'Fresh ranking after incremental repair' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $b )], 'Unedited descendant loses old inherited root' );
	same( [], $fetchContributions->invoke( null, $beta, 100 ), 'Removed relation yields genuine empty panel after repair' );
	$emptyPanel = $apiHtml( $panelRequest( $beta ) );
	check( str_contains( $emptyPanel, 'aucun-contenu' ) && !str_contains( $emptyPanel, 'class="error"' ),
		'Actual button ApiParse distinguishes successful emptiness from refusal' );
	same( [ $b, $a ], array_column( $fetchContributions->invoke( null, $alpha, 100 ), 'title' ),
		'Other debate retains contributions after repair' );
	same( [ $key( $alpha ), $key( $beta ) ], $result['active'], 'Remaining active counts reflect actual graph' );
	$updated = $childRender();
	check( $shows( $updated, $alpha ) && !$shows( $updated, $beta ),
		'Unedited child HTML reflects repaired native relationships' );
	if ( $reuse ) {
		check( !$hit( $b ) && !$hit( $portalName ), 'New epoch cannot readmit former graph output' );
		check( $hit( $neutralName ) instanceof ParserOutput, 'Independent cache survives completed repair' );
		$commit();
		$cache->save( $updated, $cachedPage( $b ), $viewOptions() );
		$commit();
		$refreshed = $hit( $b );
		check( $refreshed instanceof ParserOutput && !$shows( $refreshed, $beta ),
			'Fresh repaired ParserCache output has no former root' );
		$commit();
		same( 'parser', $fragment()['source'], 'Old fragment epoch requires one fresh render' );
		$commit();
		same( 'fragment-cache', $fragment()['source'], 'Fresh repaired fragment is reusable' );
		$commit();
	}
	if ( $httpLab ) {
		$commit();
		$httpLab->warm( $b, [ $alpha ], [ $beta ] );
		$httpLab->assertHit( $neutralName );
	}
	$updatedApi = $apiHtml( [ 'page' => $b ] );
	check( $hasTitle( $updatedApi, $alpha ) && !$hasTitle( $updatedApi, $beta ),
		'Unedited child saved-page API reflects repaired graph' );
	$commit();

	// Creation and existing-child attachment share this deferred refresh.
	// Run it after the graph has already been certified, with a different
	// timestamp: a redundant touch must not reopen the clean journal.
	$linkChild = Title::newFromText( $b );
	$linkParent = Title::newFromText( $a );
	$linkRow = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest', 'page_touched' ] )
		->from( 'page' )->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $linkChild->getDBkey() ] )
		->caller( __METHOD__ )->fetchRow();
	check( $linkRow !== false, 'Linked child exists on primary' );
	$linkEpoch = Journal::epoch( $db );
	$commit();
	MWTimestamp::setFakeTime( wfTimestamp( TS_MW, max( time(), (int)wfTimestamp( TS_UNIX, $linkRow->page_touched ) ) + 5 ) );
	try {
		AutoParentLink::refreshLinkedArgument( $linkParent, $linkChild,
			(int)$linkRow->page_latest, 'Justification', $config, true );
		fsFlush();
	} finally {
		MWTimestamp::setFakeTime( false );
	}
	$linkAfter = $db->newSelectQueryBuilder()->select( [ 'page_latest', 'page_touched' ] )
		->from( 'page' )->where( [ 'page_id' => (int)$linkRow->page_id ] )
		->caller( __METHOD__ )->fetchRow();
	check( $linkAfter !== false, 'Linked child still exists' );
	same( (int)$linkRow->page_latest, (int)$linkAfter->page_latest, 'Refresh never revises the existing child' );
	same( $linkRow->page_touched, $linkAfter->page_touched, 'Late link refresh never touches the child' );
	same( [], Journal::pending( $db ), 'Late link refresh never dirties the repaired graph' );
	same( $linkEpoch, Journal::epoch( $db ), 'Late link refresh preserves the certified generation' );
	check( Journal::matchesFence( $db, $contract, time() ), 'Late link refresh preserves reader authority' );
	$commit();
	$linkApi = $apiHtml( [ 'page' => $b ] );
	check( !str_contains( $linkApi, 'wk-graph-navigation-unavailable' ) && $hasTitle( $linkApi, $alpha ),
		'Late link refresh preserves current inherited navigation' );
	$commit();

	// Real argument move: parent and descendant are connected through the
	// old redirect until the editorial follow-up rewrites the literal link.
	$renamed = 'WD native recent renamed parent';
	$old = Title::newFromText( $a );
	$new = Title::newFromText( $renamed );
	$queue = new \MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue(
		$temporary, \MediaWiki\WikiMap\WikiMap::getCurrentWikiId() );
	$signalPath = $temporary . '/' . hash( 'sha256', \MediaWiki\WikiMap\WikiMap::getCurrentWikiId() ) .
		'/locks/graph-mutation-hint';
	clearstatcache( true, $signalPath );
	$signalBefore = lstat( $signalPath );
	check( is_array( $signalBefore ) && $signalBefore['size'] === 0 &&
		( $signalBefore['mode'] & 0170777 ) === 0100600, 'Actual direct edit published a private graph mutation hint' );
	// Keep the old inode open until the move completes. A move can publish
	// more than one hint, and otherwise the filesystem may reuse an inode.
	$signalHandle = fopen( $signalPath, 'rb' );
	check( is_resource( $signalHandle ), 'Hold the old fixture hint inode for exact comparison' );
	$movedId = $old->getArticleID();
	$queuedBefore = $queue->current( $movedId );
	check( is_array( $queuedBefore ), 'Direct edit already queued before move' );
	$move = $services->getMovePageFactory()->newMovePage( $old, $new )->move( $human, 'Fixture move', true );
	check( $move->isOK(), 'Real move with redirect succeeds without SMW' );
	fsFlush();
	Title::clearCaches();
	clearstatcache( true, $signalPath );
	$signalAfter = lstat( $signalPath );
	fclose( $signalHandle );
	check( is_array( $signalAfter ) && $signalAfter['ino'] !== $signalBefore['ino'],
		'Committed move published an editorial graph hint' );
	$queuedAfter = $queue->current( $movedId );
	check( is_array( $queuedAfter ) && $queuedAfter['generation'] !== $queuedBefore['generation'],
		'Committed move republishes the existing queue generation even if the revision is unchanged' );
	same( $services->getRevisionLookup()->getRevisionByTitle( $new )->getId(), $queuedAfter['revisionId'],
		'Move queue records the current canonical revision' );
	$closed( $read(), 'Real move closes the old graph fence' );
	same( 'dirty', ArgumentGraphJournalProbe::observe( $probeDb ), 'Committed rename signals wakeup' );
	$moveRevision = $queuedAfter['revisionId'];
	$moveReady = static fn (): string => GraphMoveReadiness::observeOnPrimary(
		$probeDb, $new, $movedId, $moveRevision, $language, $contract );
	same( 'pending', $moveReady(), 'Committed rename is not ready while its journal is dirty' );
	$moveApi = $apiHtml( [ 'page' => $renamed ] );
	check( !str_contains( $moveApi, 'wk-graph-navigation-unavailable' ) && $hasTitle( $moveApi, $alpha ),
		'Ordinary saved-page API can read committed parents by the renamed page identity' );
	$commit();
	$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $repair['status'], 'Verified repair covers old and new names and affected source' );
	same( [], Journal::pending( $db ), 'Move journal drained without source rewrites' );
	$commit();
	same( 'pending', $moveReady(), 'Drained journal is not sufficient until a new checkpoint is published' );
	$publish();
	same( 'ready', $moveReady(), 'Actual current parent reader is ready after certification' );
	same( 'unavailable', GraphMoveReadiness::observeOnPrimary( $probeDb, $old, $movedId, $moveRevision,
		$language, $contract ), 'Old title cannot be reported as ready for the moved identity' );
	$result = $read();
	same( 'candidate', $result['status'], 'Current ranking after real move' );
	check( !isset( $result['parents'][$key( $a )] ) && isset( $result['parents'][$key( $renamed )] ),
		'Renamed source replaces old identity, not a duplicate source' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $b )], 'Descendant still inherits root through redirected relation' );
	same( [ $key( $alpha ) ], $result['parents'][$key( $renamed )], 'New canonical source retains root' );
	$renamedContributions = $fetchContributions->invoke( null, $alpha, 100 );
	check( is_array( $renamedContributions ), 'Current contributions after rename' );
	// MediaWiki can create a newer human null revision during the move.
	// Assert identity and path rather than assuming pre-move timestamps.
	$renamedByTitle = array_column( $renamedContributions, 'argument_concerne', 'title' );
	ksort( $renamedByTitle, SORT_STRING );
	same( [ $b => $renamed, $renamed => '' ], $renamedByTitle,
		'Canonical renamed contribution and related argument follow the redirect destination' );

	$moveApi = $apiHtml( [ 'page' => $renamed ] );
	check( !str_contains( $moveApi, 'wk-graph-navigation-unavailable' ) && $hasTitle( $moveApi, $alpha ),
		'Renamed argument renders its real parent after repair' );
	$commit();

	// A queued rename refresh may run after the maintenance worker has
	// already repaired and certified the move (or the editorial source edit).
	// It must not create another source mutation just to invalidate caches.
	$lateRefresh = static function ( Title $title, array $sources ) use ( $db, $commit, $contract ): void {
		$row = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_touched' ] )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )->fetchRow();
		check( $row !== false, 'Renamed page exists on primary' );
		$epoch = Journal::epoch( $db );
		$commit();
		// Use a later timestamp so a redundant purge cannot pass merely
		// because the repair and callback happen in the same second.
		MWTimestamp::setFakeTime( wfTimestamp( TS_MW, max( time(), (int)wfTimestamp( TS_UNIX, $row->page_touched ) ) + 5 ) );
		try {
			\MediaWiki\Extension\Wikidebates\ArgumentRelationRefresh::afterRename(
				$title, (int)$row->page_id );
			fsFlush();
		} finally {
			MWTimestamp::setFakeTime( false );
		}
		$touched = $db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
			->where( [ 'page_id' => (int)$row->page_id ] )->caller( __METHOD__ )->fetchField();
		same( $row->page_touched, $touched, 'Late rename cache invalidation does not touch the page' );
		same( [], Journal::pending( $db ), 'Late rename refresh never dirties the repaired graph' );
		same( $epoch, Journal::epoch( $db ), 'Late rename refresh preserves the certified generation' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Late rename refresh preserves reader authority' );
		$commit();
	};
	$redirectId = (int)$db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
		->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $old->getDBkey(), 'page_is_redirect' => 1 ] )
		->caller( __METHOD__ )->fetchField();
	check( $redirectId > 0, 'Actual move redirect exists' );
	$lateRefresh( $new, [ [ 'title' => $old, 'id' => $redirectId, 'revision' => null ] ] );
	check( $hasTitle( $apiHtml( [ 'page' => $renamed ] ), $alpha ),
		'Late refresh cannot make the repaired parent disappear' );
	$commit();

	if ( $httpLab ) {
		// Match a real capitalization-only rename (within the title).
		// This time the MovePage hook executes in the HTTP process, not
		// in this CLI fixture. Its first article response must be ready.
		$finalName = 'WD native recent Renamed parent';
		$before = $queue->current( $movedId );
		$commit();
		$httpLab->moveWithWorker( $renamed, $finalName, $human->getId(),
			static function () use ( $queue, $movedId, $before, $finalName, $probeDb,
				$language, $contract, $db, $commit, $publish ): void {
				Title::clearCaches();
				$record = $queue->current( $movedId );
				check( is_array( $record ) && $record['generation'] !== $before['generation'],
					'HTTP move committed and published its queue hint before waiting' );
				$title = Title::newFromText( $finalName );
				same( 'pending', GraphMoveReadiness::observeOnPrimary( $probeDb, $title, $movedId,
					$record['revisionId'], $language, $contract ), 'HTTP move is genuinely pending' );
				$commit();
				$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
				same( 'reconciled-candidates', $repair['status'], 'Independent fixture worker repairs actual HTTP move' );
				same( [], Journal::pending( $db ), 'HTTP move journal drained' );
				$commit();
				$publish();
			}, [ $alpha ], [ $beta ] );
		$commit();
		// Confirming an explicit parent label is a second, independent SQL mutation.
		$confirmedName = 'WD native recent renamed Parent';
		$map = $config['types'][$roles[0]];
		$label = $config['childDisplayTitleParam'];
		$source = $debate( '|' . $map['parameter'] . '={{' . $map['template'] .
			'|page=' . $finalName . '|' . $label . '=' . $finalName . '}}' );
		fsSave( $alpha, $source );
		fsFlush();
		$commit();
		$repairForRename = static function () use ( $db, $commit, $publish ): void {
			$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
			same( 'reconciled-candidates', $repair['status'], 'Independent fixture worker reconciles rename: ' .
				json_encode( array_intersect_key( $repair, array_flip( [ 'status', 'reason', 'source_id', 'parser_limit_issues' ] ) ),
					JSON_THROW_ON_ERROR ) );
			same( [], Journal::pending( $db ), 'Combined rename journal drained' );
			$commit();
			$publish();
		};
		$repairForRename();
		Title::clearCaches();
		$parentId = Title::newFromText( $alpha )->getArticleID();
		$parentBefore = $queue->current( $parentId );
		check( is_array( $parentBefore ), 'Parent edit hint before confirmation' );
		$editorName = 'WD graph rename editor';
		$editor = $services->getUserFactory()->newFromName( $editorName );
		check( $editor !== null && !$editor->isRegistered(), 'New disposable editor' );
		$editor->addToDatabase();
		$password = 'Disposable-graph-combined-rename-2026!';
		$auth = new \MediaWiki\Auth\PasswordAuthenticationRequest();
		$auth->username = $editorName;
		$auth->password = $auth->retype = $password;
		$auth->action = \MediaWiki\Auth\AuthManager::ACTION_CHANGE;
		$services->getAuthManager()->changeAuthenticationData( $auth );
		$commit();
		$httpLab->confirmRenameWithWorker( $finalName, $confirmedName, $editorName, $password,
			$parentId, $repairForRename, static function () use ( $queue, $parentId, $parentBefore, $confirmedName,
				$alpha, $label, $commit, $services, $repairForRename, $probeDb, $movedId, $language, $contract ): void {
				Title::clearCaches();
				$record = $queue->current( $parentId );
				check( is_array( $record ) && $record['revisionId'] > $parentBefore['revisionId'] &&
					$record['generation'] !== $parentBefore['generation'], 'Real parent save committed and queued before readiness' );
				$rev = $services->getRevisionLookup()->getRevisionByTitle( Title::newFromText( $alpha ), 0,
					\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
				check( $rev !== null && $rev->getId() === $record['revisionId'], 'Parent queue reflects saved revision' );
				$content = $rev->getContent( \MediaWiki\Revision\SlotRecord::MAIN );
				check( $content instanceof \MediaWiki\Content\WikitextContent &&
					str_contains( $content->getText(), '|page=' . $confirmedName ) &&
					str_contains( $content->getText(), '|' . $label . '=' . $confirmedName ), 'Target and exact displayed label saved' );
				$child = Title::newFromText( $confirmedName );
				$revision = $services->getRevisionLookup()->getRevisionByTitle( $child, 0,
					\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
				$commit();
				check( $revision !== null, 'Current moved revision exists' );
				same( 'pending', GraphMoveReadiness::observeOnPrimary( $probeDb, $child, $movedId,
					$revision->getId(), $language, $contract ), 'Parent confirmation really dirtied the graph' );
				$repairForRename();
			}, [ $alpha ] );
		$commit();

		// The production regression occurred when the fast worker did
		// not finish before the return. Exercise that path too, retaining
		// the active-worker case above and without any real public edits.
		$slowName = 'WD native recent delayed parent';
		Title::clearCaches();
		$beforeSlow = $queue->current( $parentId );
		$httpLab->confirmRenameWithWorker( $confirmedName, $slowName, $editorName, $password,
			$parentId, $repairForRename, static function () use ( $queue, $parentId, $beforeSlow,
				$slowName, $alpha, $label, $commit, $services, $repairForRename, $probeDb,
				$movedId, $language, $contract ): void {
				Title::clearCaches();
				$record = $queue->current( $parentId );
				check( is_array( $record ) && $record['revisionId'] > $beforeSlow['revisionId'] &&
					$record['generation'] !== $beforeSlow['generation'], 'Delayed confirmation committed a new parent revision' );
				$rev = $services->getRevisionLookup()->getRevisionByTitle( Title::newFromText( $alpha ), 0,
					\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
				$content = $rev?->getContent( \MediaWiki\Revision\SlotRecord::MAIN );
				check( $content instanceof \MediaWiki\Content\WikitextContent &&
					str_contains( $content->getText(), '|page=' . $slowName ) &&
					str_contains( $content->getText(), '|' . $label . '=' . $slowName ), 'Delayed confirmation actually saves target and label' );
				$child = Title::newFromText( $slowName );
				$revision = $services->getRevisionLookup()->getRevisionByTitle( $child, 0,
					\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
				$commit();
				check( $revision !== null, 'Delayed move has the current child revision' );
				same( 'pending', GraphMoveReadiness::observeOnPrimary( $probeDb, $child, $movedId,
					$revision->getId(), $language, $contract ), 'Delayed confirmation remains dirty before real repair' );
				$repairForRename();
			}, [ $alpha ], true, static function () use ( $db, $parentId, $commit ): void {
				// Real page_touched trigger, without an editorial hook or new
				// revision, reproduces a late indirect invalidation after seal.
				$commit();
				$row = $db->newSelectQueryBuilder()->select( [ 'page_touched', 'page_latest' ] )->from( 'page' )
					->where( [ 'page_id' => $parentId ] )->caller( __METHOD__ )->fetchRow();
				check( $row && (int)$row->page_latest > 0, 'Late touch has an exact existing source' );
				$commit();
				// CacheTime::expired rejects a parse older than page_touched.
				// Wait for a genuine new second instead of putting the
				// disposable source in the future relative to the worker.
				$deadline = hrtime( true ) + 5000000000;
				do {
					$next = wfTimestampNow();
					if ( $next > $row->page_touched ) {
						break;
					}
					usleep( 20000 );
				} while ( hrtime( true ) < $deadline );
				check( $next > $row->page_touched && $next <= wfTimestamp( TS_MW, time() ),
					'Late touch is strictly newer, never ahead of the real clock' );
				$db->newUpdateQueryBuilder()->update( 'page' )->set( [ 'page_touched' => $next ] )
					->where( [ 'page_id' => $parentId, 'page_latest' => $row->page_latest,
						'page_touched' => $row->page_touched ] )->caller( __METHOD__ )->execute();
				same( 1, $db->affectedRows(), 'Exact current source touched without saving a revision' );
				$commit();
				Title::clearCaches();
				check( Journal::pending( $db, 1 ) !== [], 'Real SQL capture records the unannounced late touch' );
				$commit();
			} );
		$commit();
		// The subsequent reuse fixture must use the current canonical title,
		// never the redirect left by the additional real rename above.
		$confirmedName = $slowName;
	}

	// Real move without redirect, followed by the same delayed cache refresh.
	$renamedOrphan = 'WD native recent renamed orphan';
	$oldOrphan = Title::newFromText( $orphan );
	$newOrphan = Title::newFromText( $renamedOrphan );
	$orphanId = $oldOrphan->getArticleID();
	$before = $queue->current( $orphanId );
	check( is_array( $before ), 'Orphan direct edit already queued' );
	$move = $services->getMovePageFactory()->newMovePage( $oldOrphan, $newOrphan )
		->move( $human, 'Fixture move without redirect', false );
	check( $move->isOK(), 'Real move without redirect succeeds' );
	fsFlush();
	Title::clearCaches();
	$after = $queue->current( $orphanId );
	check( is_array( $after ) && $after['generation'] !== $before['generation'],
		'Move without redirect republishes the preparation generation' );
	same( $services->getRevisionLookup()->getRevisionByTitle( $newOrphan )->getId(), $after['revisionId'],
		'Move without redirect queues the current revision' );
	same( 'dirty', ArgumentGraphJournalProbe::observe( $probeDb ), 'Move without redirect signals SQL mutation' );
	$orphanReady = static fn (): string => GraphMoveReadiness::observeOnPrimary( $probeDb, $newOrphan,
		$orphanId, $after['revisionId'], $language, $contract );
	same( 'pending', $orphanReady(), 'Move without redirect still requires a current seal' );
	$closed( $read(), 'Move without redirect closes the old graph fence' );
	$repair = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $repair['status'], 'Verified repair covers a move without redirect' );
	same( [], Journal::pending( $db ), 'Move without redirect journal drained' );
	$commit();
	$publish();
	same( 'ready', $orphanReady(), 'Certified genuine orphan is also ready' );
	$lateRefresh( $newOrphan, [] );
	check( !str_contains( $apiHtml( [ 'page' => $renamedOrphan ] ), 'wk-graph-navigation-unavailable' ),
		'Current parent navigation is available for a renamed genuine orphan' );
	$commit();
	$orphan = $renamedOrphan;

	if ( $httpLab ) {
		require __DIR__ . '/argumentGraphLinkHttp.php';
		// A separate graph with two actual argument parents. No existing
		// ranking or reuse expectation is changed by the additional move.
		$parentViewChild = 'WD direct parent view child';
		$parentViewNew = 'WD direct parent view renamed child';
		$parentViewA = 'WD direct parent view first';
		$parentViewB = 'WD direct parent view second';
		$parentViewRoot = 'WD direct parent view debate';
		$customLabel = 'WD distinct custom label';
		$map = $config['types']['Justification'];
		$label = $config['childDisplayTitleParam'];
		$parentViewSource = static fn ( string $display ): string => $argument(
			'|' . $map['parameter'] . '={{' . $map['template'] . '|page=' . $parentViewChild .
			'|' . $label . '=' . $display . '}}' );
		fsSave( $parentViewChild, $argument( '|summary=WD parent-view regression child' ) );
		fsSave( $parentViewA, $parentViewSource( $parentViewChild ) );
		fsSave( $parentViewB, $parentViewSource( $customLabel ) );
		fsSave( $parentViewRoot, $debate( $field( $roles[0], $parentViewA ) . $field( $roles[1], $parentViewB ) ) );
		fsFlush();
		$commit();
		$repairForRename();
		Title::clearCaches();
		$viewParentId = Title::newFromText( $parentViewA )->getArticleID();
		$beforeA = $linkSnapshot( $parentViewA );
		$beforeB = $linkSnapshot( $parentViewB );
		check( $beforeA !== null && $beforeB !== null && $beforeA['id'] === $viewParentId, 'Exact real parent sources' );
		$httpLab->parentViewsAfterMove( $parentViewChild, $parentViewNew, $editorName, $password,
			$viewParentId, [ $parentViewA, $parentViewB ], $parentViewRoot, $customLabel, $orphan,
			$repairForRename, static function () use ( $linkSnapshot, $parentViewA, $parentViewB, $beforeA, $beforeB,
				$parentViewNew, $label, $db, $commit ): void {
				$after = $linkSnapshot( $parentViewA );
				check( $after !== null && $after['id'] === $beforeA['id'] &&
					$after['revision'] > $beforeA['revision'] &&
					str_contains( $after['text'], '|page=' . $parentViewNew ) &&
					str_contains( $after['text'], '|' . $label . '=' . $parentViewNew ),
					'Exact selected parent revision really committed' );
				same( $beforeB, $linkSnapshot( $parentViewB ), 'Customized parent was not edited' );
				check( Journal::pending( $db, 1 ) !== [], 'Real confirmation closes the native graph before parent view' );
				$commit();
			}, static function () use ( $db, $viewParentId, $commit ): void {
				$commit();
				$row = $db->newSelectQueryBuilder()->select( [ 'page_touched', 'page_latest' ] )->from( 'page' )
					->where( [ 'page_id' => $viewParentId ] )->caller( __METHOD__ )->fetchRow();
				check( $row && (int)$row->page_latest > 0, 'Exact source for late parent touch' );
				$commit();
				$deadline = hrtime( true ) + 5000000000;
				do {
					$next = wfTimestampNow();
					if ( $next > $row->page_touched ) { break; }
					usleep( 20000 );
				} while ( hrtime( true ) < $deadline );
				check( $next > $row->page_touched && $next <= wfTimestamp( TS_MW, time() ),
					'Real elapsed parent timestamp' );
				$db->newUpdateQueryBuilder()->update( 'page' )->set( [ 'page_touched' => $next ] )
					->where( [ 'page_id' => $viewParentId, 'page_latest' => $row->page_latest,
						'page_touched' => $row->page_touched ] )->caller( __METHOD__ )->execute();
				same( 1, $db->affectedRows(), 'Genuine late parent touch' );
				$commit();
				Title::clearCaches();
				check( Journal::pending( $db, 1 ) !== [], 'Native capture records late parent touch' );
				$commit();
			} );
		$commit();
		$undoBefore = $linkSnapshot( $parentViewNew );
		check( $undoBefore !== null && str_contains( $undoBefore['text'], 'WD parent-view regression child' ),
			'Actual renamed fixture has an exact undo baseline' );
		$undoModified = str_replace( 'WD parent-view regression child', 'WD ordinary save regression child',
			$undoBefore['text'] );
		check( $undoModified !== $undoBefore['text'], 'Native edit changes actual source text' );
		$httpLab->nativeSaveUndoViews( $parentViewNew, $editorName, $password, $undoModified,
			static function ( bool $undone, int $savedRevision ) use (
				$linkSnapshot, $parentViewNew, $undoBefore, $undoModified, $db, $commit
			): void {
				$commit();
				$current = $linkSnapshot( $parentViewNew );
				check( $current !== null && $current['id'] === $undoBefore['id'],
					'Same exact argument identity after native save or undo' );
				same( $undone ? $undoBefore['text'] : $undoModified, $current['text'],
					'Actual committed source matches the native operation' );
				check( $undone ? $current['revision'] > $savedRevision : $current['revision'] === $savedRevision,
					'Native save and undo have actual distinct committed revisions' );
				check( Journal::pending( $db, 1 ) !== [], 'Native operation closes the journal before repair' );
				$commit();
			}, $repairForRename, [ $parentViewA, $parentViewB, $parentViewRoot ], sourceForm: true );
		$commit();

		// Existing public argument, ordinary form (no VisualEditor or
		// AddArgument handoff). Check both real skin views before/after repair.
		$formBefore = $linkSnapshot( $parentViewNew );
		check( $formBefore !== null, 'Exact ordinary form edit baseline' );
		$formRevision = $formBefore['revision'];
		$httpLab->pageFormsSaveViews( $parentViewNew, $editorName, $password, $config,
			static function ( string $summary ) use ( $linkSnapshot, $parentViewNew, $formBefore,
				&$formRevision, $db, $commit ): void {
				$commit();
				$current = $linkSnapshot( $parentViewNew );
				check( $current && $current['id'] === $formBefore['id'] && $current['revision'] > $formRevision &&
					str_contains( $current['text'], $summary ), 'Ordinary PageForms saved the actual current argument' );
				$formRevision = $current['revision'];
				check( Journal::pending( $db, 1 ) !== [], 'Real form save closes the journal before repair' );
				$commit();
			}, $repairForRename, [ $parentViewA, $parentViewB ] );
		$commit();

		// Real replacement of a direct child, then native undo. Neither
		// the former nor the newly attached child's revision may change.
		$relationBefore = $linkSnapshot( $parentViewA );
		$formerChild = $linkSnapshot( $parentViewNew );
		$newChild = $linkSnapshot( $orphan );
		check( $relationBefore && $formerChild && $newChild, 'Exact relation replacement identities' );
		$relationModified = str_replace( '|page=' . $parentViewNew, '|page=' . $orphan, $relationBefore['text'] );
		check( $relationModified !== $relationBefore['text'], 'Replace actual direct relation in native edit' );
		$httpLab->nativeSaveUndoViews( $parentViewA, $editorName, $password, $relationModified,
			static function ( bool $undone, int $savedRevision ) use (
				$linkSnapshot, $parentViewA, $parentViewNew, $orphan, $relationBefore, $relationModified,
				$formerChild, $newChild, $db, $commit
			): void {
				$commit();
				$current = $linkSnapshot( $parentViewA );
				check( $current && $current['id'] === $relationBefore['id'], 'Same parent identity' );
				same( $undone ? $relationBefore['text'] : $relationModified, $current['text'],
					'Actual direct relation changes and is restored by native undo' );
				check( $undone ? $current['revision'] > $savedRevision : $current['revision'] === $savedRevision,
					'Exact committed parent revision' );
				same( $formerChild, $linkSnapshot( $parentViewNew ), 'Former child source unchanged' );
				same( $newChild, $linkSnapshot( $orphan ), 'New child source unchanged' );
				check( Journal::pending( $db, 1 ) !== [], 'Real relation mutation requires repair' );
				$commit();
			}, $repairForRename, [ $parentViewRoot ], [
				[
					$parentViewNew => [ 'present' => [ $parentViewB ], 'absent' => [ $parentViewA ] ],
					$orphan => [ 'present' => [ $parentViewA ], 'absent' => [] ],
				],
				[
					$parentViewNew => [ 'present' => [ $parentViewA, $parentViewB ], 'absent' => [] ],
					$orphan => [ 'present' => [], 'absent' => [ $parentViewA ] ],
				],
			] );
		$commit();

		// Native rollback is distinct from the edit-form undo. Each real
		// API/Web route needs a fresh baseline by the fixture author,
		// not by the reverting editor. Only the disposable account gets
		// the rollback right, and only for these scenarios.
		$groups = $services->getUserGroupManager();
		$groups->addUserToGroup( $editor, 'sysop' );
		$commit();
		try {
			foreach ( [ 'api', 'web' ] as $reversion ) {
				$rollbackParent = 'WD native ' . $reversion . ' rollback parent';
				$rollbackRoot = 'WD native ' . $reversion . ' rollback debate';
				fsSave( $rollbackParent, $argument( $field( 'Justification', $parentViewNew ) ) );
				fsSave( $rollbackRoot, $debate( $field( $roles[0], $rollbackParent ) ) );
				fsFlush();
				$commit();
				$repairForRename();
				$rollbackBefore = $linkSnapshot( $rollbackParent );
				$rollbackFormer = $linkSnapshot( $parentViewNew );
				$rollbackNew = $linkSnapshot( $orphan );
				check( $rollbackBefore && $rollbackFormer && $rollbackNew, 'Exact rollback fixture identities' );
				$rollbackModified = str_replace( '|page=' . $parentViewNew, '|page=' . $orphan, $rollbackBefore['text'] );
				check( $rollbackModified !== $rollbackBefore['text'], 'Rollback fixture changes actual direct relation' );
				$httpLab->nativeSaveUndoViews( $rollbackParent, $editorName, $password, $rollbackModified,
					static function ( bool $reverted, int $savedRevision ) use (
						$linkSnapshot, $rollbackParent, $parentViewNew, $orphan, $rollbackBefore, $rollbackModified,
						$rollbackFormer, $rollbackNew, $db, $commit
					): void {
						$commit();
						$current = $linkSnapshot( $rollbackParent );
						check( $current && $current['id'] === $rollbackBefore['id'], 'Same parent identity during rollback' );
						same( $reverted ? $rollbackBefore['text'] : $rollbackModified, $current['text'],
							'Rollback restores exact original relation source' );
						check( $reverted ? $current['revision'] > $savedRevision : $current['revision'] === $savedRevision,
							'Distinct committed rollback revision' );
						same( $rollbackFormer, $linkSnapshot( $parentViewNew ), 'Former child source unchanged by rollback' );
						same( $rollbackNew, $linkSnapshot( $orphan ), 'New child source unchanged by rollback' );
						check( Journal::pending( $db, 1 ) !== [], 'Real rollback path requires reviewed repair' );
						$commit();
					}, $repairForRename, [ $rollbackRoot ], [
						[
							$parentViewNew => [ 'present' => [ $parentViewA, $parentViewB ], 'absent' => [ $rollbackParent ] ],
							$orphan => [ 'present' => [ $rollbackParent ], 'absent' => [] ],
						],
						[
							$parentViewNew => [ 'present' => [ $parentViewA, $parentViewB, $rollbackParent ], 'absent' => [] ],
							$orphan => [ 'present' => [], 'absent' => [ $rollbackParent ] ],
						],
					], $reversion );
				$commit();
			}
		} finally {
			$groups->removeUserFromGroup( $editor, 'sysop' );
			$commit();
		}
		// Finish the final rollback's refreshLinksDynamic jobs while their
		// target still exists, just as between the API and web scenarios.
		fsFlush();
	}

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
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ) );
	$commit();
	same( 'quarantined', ArgumentGraphJournalProbe::observe( $probeDb ), 'Known global quarantine does not request targeted repair' );
	same( 'unavailable', $orphanReady(), 'Move readiness does not wait through global quarantine' );
} catch ( \Throwable $failure ) {
	// Preserve the original disposable failure if cleanup subsequently
	// detects an aborted transaction.
	if ( getenv( 'WD_TEST_PARENT_FILE_RETENTION' ) === '1' || getenv( 'WD_TEST_REVIEWED_PARALLEL' ) === '1' ) {
		fwrite( STDERR, 'WD_PARENT_FIXTURE_FAILURE ' . get_class( $failure ) . ': ' . $failure->getMessage() . "\n" );
		fwrite( STDERR, $failure->getTraceAsString() . "\n" );
	}
	throw $failure;
} finally {
	try { $httpLab?->close(); }
	finally { $owner->release(); }
}
echo "OK: $language real no-SMW recent graph ranking, human order, save/repair, rename/redirect, delete and restore fence\n";
