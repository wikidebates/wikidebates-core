<?php

/** Hold one independently created, disposable wiki for native preflight measurements. */
$language = $argv[1] ?? '';
$socket = getenv( 'WD_TEST_MARIADB_SOCKET' );
if ( PHP_SAPI !== 'cli' || getenv( 'GITHUB_ACTIONS' ) !== 'true' || getenv( 'CI' ) !== 'true' ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !in_array( $language, [ 'fr', 'en' ], true ) ||
	!is_string( $socket ) || !preg_match( '~^/tmp/wikidebates-lab-[A-Za-z0-9]{8}/mariadb\.sock$~D', $socket ) ||
	is_link( $socket ) || filetype( $socket ) !== 'socket' ) {
	throw new RuntimeException( 'Expected the disposable CI MariaDB socket' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
umask( 0077 );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

check( $testSocket === $socket && preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $testDatabase ),
	'Only newly created random fixture database' );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$user = User::newSystemUser( 'WD preflight fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$save = static function ( string $name, string $body ) use ( $services, $user, $commit ): void {
	$title = Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $name ) );
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN,
		new WikitextContent( '<noinclude>Fixture</noinclude><includeonly>' . $body . '</includeonly>' ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable preflight model' ) );
	check( $updater->wasSuccessful(), 'Fixture model saved' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$model = AutoParentLink::supportedConfig( $language );
$save( $model['argumentTemplate'], '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
$save( $model['debateTemplate'],
	'{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' );
$child = '{{{page|}}}⟬{{{' . $model['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$model['childWarningsParam'] . '|}}}⟭';
foreach ( $model['types'] as $type ) {
	$save( $type['template'], $child );
}
same( 'compatible-models', GraphLiteralEvidence::inspectModels( $language )['status'], 'Actual literal models' );
$commit();
$token = str_repeat( $language === 'fr' ? 'a' : 'b', 32 );
$owner = new GraphInstallation( $db, $token );
$owner->acquire();
$failed = true;
try {
	$owner->configure();
	$owner->install();
	$failed = false;
} finally {
	$owner->release( $failed );
}
// One actual source save after installation supplies a real captured token;
// the other wiki remains idle. Both stay unsealed throughout this test.
if ( $language === 'fr' ) {
	$title = Title::makeTitle( NS_MAIN, 'WD_wake_fixture' );
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( '{{' . $model['argumentTemplate'] . '}}' ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable wake sample' ) );
	check( $updater->wasSuccessful(), 'Actual dirty fixture saved' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
}
$before = $owner->readiness( true );
$epoch = GraphChangeJournal::epoch( $db );
$pending = GraphChangeJournal::pending( $db );
check( $language === 'fr' ? $pending && $pending[0]['namespace'] >= 0 : !$pending,
	'Actual ordinary dirty FR and idle EN journal fixtures' );
$commit();

// Ordinary minimal fixture settings; the actual campaign wrapper must
// load the real manifest and perform its full native preflight.
$settings = [
	'Server' => 'https://example.test', 'ScriptPath' => '/w', 'ArticlePath' => '/wiki/$1',
	'Sitename' => 'Wikidebates tests', 'LanguageCode' => $language, 'DBtype' => 'mysql',
	'DBserver' => 'localhost:' . $testSocket, 'DBname' => $testDatabase, 'DBuser' => 'root',
	'DBpassword' => '', 'DBprefix' => '', 'SecretKey' => 'disposable-preflight-fixture',
	'CacheDirectory' => $temporary, 'JobRunRate' => 0, 'UseDatabaseMessages' => false,
	'CacheEpoch' => '20200101000000',
];
$source = "<?php\n";
foreach ( $settings as $key => $value ) {
	$source .= '$wg' . $key . ' = ' . var_export( $value, true ) . ";\n";
}
$source .= '$wgMainCacheType = $wgMessageCacheType = $wgParserCacheType = CACHE_NONE;' . "\n";
$source .= 'wfLoadExtension( "Wikidebates", ' . var_export( dirname( __DIR__ ) . '/extension.json', true ) . " );\n";
$path = $temporary . '/preflight-settings.php';
check( file_put_contents( $path, $source ) === strlen( $source ) && chmod( $path, 0600 ), 'Private fixture settings' );
// Separate CLI-only probe settings. These syntactic fixture digests grant
// no coverage or checkpoint, and are never loaded by the preflight or web.
$fixtureDigest = str_repeat( 'd', 64 );
$probeReview = [
	'language' => $language, 'campaign_id' => $token,
	'schema_sha256' => $before['reviewed_installation']['schema_sha256'],
	'database_sha256' => $before['database_sha256'],
	'capture_sha256' => $before['reviewed_installation']['capture_sha256'], 'producer_runtime_sha256' => $fixtureDigest,
	'maintenance_runtime_sha256' => $fixtureDigest, 'review_sha256' => $fixtureDigest,
	'web_deployment_sha256' => $fixtureDigest, 'reader_review_sha256' => $fixtureDigest,
];
$probeSource = $source . '$wgWikidebatesNativeGraphReadReview = ' . var_export( $probeReview, true ) . ";\n";
$probePath = $temporary . '/wake-probe-settings.php';
check( file_put_contents( $probePath, $probeSource ) === strlen( $probeSource ) &&
	chmod( $probePath, 0600 ), 'Private probe settings' );
echo 'WD_GRAPH_PREFLIGHT_FIXTURE ' . json_encode( [
	'settings' => $path, 'probe_settings' => $probePath, 'token' => $token, 'database_sha256' => $before['database_sha256'],
	'reviewed_installation' => $before['reviewed_installation'],
], JSON_THROW_ON_ERROR ) . "\n";
flush();
// The parent retains this pipe until every read-only child has drained.
fgets( STDIN );
same( $before, $owner->readiness( true ), 'Native preflights preserve installation metadata' );
same( $epoch, GraphChangeJournal::epoch( $db ), 'Native preflights preserve the graph epoch' );
same( $pending, GraphChangeJournal::pending( $db ), 'Native preflights preserve the dirty journal' );
$commit();
echo "WD_GRAPH_PREFLIGHT_FIXTURE_UNCHANGED\n";
