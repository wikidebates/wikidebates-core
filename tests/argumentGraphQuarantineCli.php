<?php

/**
 * Actual CLI processes, including original reconstruction, verified
 * migration, reviewed index setup and one-shot recovery. Deliberate
 * abrupt interruption is restricted to this new socket-only database.
 */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected isolated FR/EN recovery CLI fixture' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
// The original crash test continues to use the restricted account.
// The simultaneous bilingual launcher lab uses two separate direct
// identity databases: the existing single-wiki restricted fixture owns
// fixed view/definer names and cannot coexist with another such fixture.
$ordinaryLauncher = ( $argv[2] ?? '' ) === '--ordinary-launcher-fixture';
$launcherFixture = $ordinaryLauncher || ( $argv[2] ?? '' ) === '--launcher-fixture';
if ( $launcherFixture ) {
	checkLauncherFixtureEnvironment();
} else {
	define( 'WD_TEST_GRAPH_RESTRICTED_IDENTITY', true );
}
function checkLauncherFixtureEnvironment(): void {
	if ( getenv( 'GITHUB_ACTIONS' ) !== 'true' || getenv( 'CI' ) !== 'true' ||
		!preg_match( '~^/tmp/wikidebates-lab-[A-Za-z0-9]{8}/mariadb\.sock$~D',
			(string)getenv( 'WD_TEST_MARIADB_SOCKET' ) ) ) {
		throw new RuntimeException( 'Only the disposable bilingual CI fixture is allowed' );
	}
}
define( 'WD_TEST_GRAPH_PANEL_SKIN', true );
require __DIR__ . '/mediawikiEnvironment.php';
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphDependencyMutationGuard as Capture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;

checkIsolatedSocket( $testSocket );
check( preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $testDatabase ) === 1,
	'Fresh isolated database' );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$user = User::newSystemUser( 'WD recovery CLI fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$save = static function ( Title $title, string $text ) use ( $services, $user, $commit ): RevisionRecord {
	$page = $services->getWikiPageFactory()->newFromTitle( $title );
	$updater = $page->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable CLI fixture' ), EDIT_SUPPRESS_RC );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	return $revision;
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
$model = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $type['template'] ) ), $model );
}
$child = $save( Title::newFromText( 'WD CLI child' ), '{{Argument}}' );
$parent = $save( Title::newFromText( 'WD CLI parent' ),
	'{{Argument|justifications={{Justification|page=WD CLI child}}}}' );
$population = $launcherFixture && !$ordinaryLauncher ? ( $language === 'fr' ? 512 : 128 ) : 0;
// Real native pages/revisions, not invented graph state. Distinct pairs
// limit fanout. This is a moderate size full-path benchmark, not a
// production-sized inventory or representative editorial distribution.
for ( $i = 0; $i < $population; $i += 2 ) {
	$name = 'WD CLI scale child ' . $i;
	$save( Title::newFromText( $name ), '{{Argument}}' );
	$save( Title::newFromText( 'WD CLI scale parent ' . $i ),
		'{{Argument|justifications={{Justification|page=' . $name . '}}}}' );
}
$commit();

$directory = $temporary . '/recovery-cli';
check( mkdir( $directory, 0700 ), 'Private process fixture directory' );
$configPath = $directory . '/config.json';
$statePath = $directory . '/state.json';
$reviewPath = $directory . '/review.json';
$write = static function ( string $path, array $data ): void {
	$bytes = json_encode( $data, JSON_THROW_ON_ERROR ) . "\n";
	check( file_put_contents( $path, $bytes ) === strlen( $bytes ) && chmod( $path, 0600 ), 'Private fixture file' );
};
$fixture = [ 'socket' => $testSocket, 'database' => $testDatabase, 'language' => $language,
	'launcher_fixture' => $launcherFixture, 'ordinary_launcher_fixture' => $ordinaryLauncher ];
$write( $configPath, $fixture );
$token = bin2hex( random_bytes( 16 ) );
$command = [ PHP_BINARY, dirname( __DIR__ ) . '/maintenance/RunArgumentGraphCampaign.php',
	'--conf=' . __DIR__ . '/argumentGraphQuarantineCliSettings.php',
	'--language=' . $language, '--campaign-id=' . $token ];
$environment = array_merge( getenv(), [ 'WD_GRAPH_QUARANTINE_CLI_CONFIG' => $configPath ] );
$settingsPath = $directory . '/settings.php';
if ( $launcherFixture ) {
	$settings = "<?php\n" .
		'putenv( ' . var_export( 'WD_GRAPH_QUARANTINE_CLI_CONFIG=' . $configPath, true ) . ");\n" .
		'putenv( ' . var_export( 'WD_TEST_LANGUAGE=' . $language, true ) . ");\n" .
		'require ' . var_export( __DIR__ . '/argumentGraphQuarantineCliSettings.php', true ) . ";\n";
	check( file_put_contents( $settingsPath, $settings ) === strlen( $settings ) &&
		chmod( $settingsPath, 0600 ), 'Private per-wiki base settings' );
	// Use precisely the same production config wrapper and arguments as
	// the companion when deriving the disposable fixture's own review.
	$command[2] = '--conf=' . dirname( __DIR__ ) . '/maintenance/ArgumentGraphSettings.php';
	$environment['WD_GRAPH_BASE_SETTINGS'] = $settingsPath;
	$environment['WD_GRAPH_SERVER'] = '';
}
$sequence = 0;
$start = static function ( array $args ) use ( $command, $environment, $directory, &$sequence ): array {
	$log = $directory . '/run-' . ++$sequence . '.log';
	$process = proc_open( [ ...$command, ...$args ],
		[ [ 'pipe', 'r' ], [ 'file', $log, 'w' ], [ 'file', $log, 'a' ] ],
		$pipes, MW_INSTALL_PATH, $environment );
	check( is_resource( $process ), 'Actual CLI process' );
	fclose( $pipes[0] );
	return [ $process, $log ];
};
$run = static function ( array $args, string $event, bool $success = true ) use ( $start ): array {
	[ $process, $log ] = $start( $args );
	$deadline = hrtime( true ) + 60_000_000_000;
	do {
		$status = proc_get_status( $process );
		if ( !$status['running'] ) {
			break;
		}
		usleep( 20000 );
	} while ( hrtime( true ) < $deadline );
	if ( $status['running'] ) {
		proc_terminate( $process, 9 );
		proc_close( $process );
		throw new RuntimeException( 'Disposable recovery CLI timed out' );
	}
	$code = $status['exitcode'];
	proc_close( $process );
	$last = null;
	foreach ( file( $log, FILE_IGNORE_NEW_LINES ) as $line ) {
		$row = json_decode( $line, true );
		if ( is_array( $row ) && ( $row['event'] ?? null ) === $event ) {
			$last = $row;
		}
	}
	check( ( $code === 0 ) === $success && $last !== null,
		'Actual CLI ' . $event . ' result: ' . substr( file_get_contents( $log ), -4000 ) );
	return $last;
};
$preflight = $run( [ '--mode=preflight' ], 'preflight' );
check( $preflight['ready'], 'Actual initialized runtime preflight' );
$base = [ '--state=' . $statePath, '--expected-database=' . $preflight['database_sha256'] ];
$complete = $run( [ ...$base, '--mode=run', '--confirm=install-experiment', '--pause-ms=0' ], 'complete' );
same( 'experimental-observations-match', $complete['status'], 'Actual original installation' );
$migrated = $run( [ ...$base, '--mode=migrate', '--confirm=migrate-experiment', '--pause-ms=0' ], 'migrated' );
same( 'experimental-migration-observed', $migrated['status'], 'Actual verified migration' );
$originalState = file_get_contents( $statePath );
$state = json_decode( $originalState, true, 32, JSON_THROW_ON_ERROR );
check( $state['scan_complete'] && $state['migration'] === 'verified-refresh-v1', 'Actual completed cursor' );

// Reproduce a completed pre-upgrade installation in the isolated fixture.
// The graph was built from the same real pages; only the capture body's
// exact legacy bytes differ. Bind the test review to the actual old digest.
$replacePageCapture = static function ( bool $touchAware ) use ( $db, $commit ): array {
	$name = 'wd_graph_lab_page_update';
	$definition = GraphSqlCapture::complement( true, $touchAware )[$name];
	$sql = GraphSqlCapture::statement( $name, $definition );
	$commit();
	$db->query( preg_replace( '/^CREATE TRIGGER /', 'CREATE OR REPLACE TRIGGER ', $sql ),
		__METHOD__, IDatabase::QUERY_CHANGE_SCHEMA | IDatabase::QUERY_NO_RETRY );
	$commit();
	$capture = GraphSqlCapture::inspect( $db );
	same( 'metadata-match', $capture['status'], 'Exact capture installed' );
	same( $touchAware, $capture['touch_aware'], 'Expected actual capture version' );
	$commit();
	return $capture;
};
if ( !$launcherFixture || $ordinaryLauncher ) {
	$legacy = $replacePageCapture( false );
	$state['capture_sha256'] = $legacy['metadata_sha256'];
	$write( $statePath, $state );
	$originalState = file_get_contents( $statePath );
}

// Test-only review of the installation just produced by the CLI. This
// is never an auto-approval of a production runtime or descriptor.
$review = [
	'language' => $language, 'campaign_id' => $token,
	'database_sha256' => $state['database_sha256'], 'capture_sha256' => $state['capture_sha256'],
	'producer_runtime_sha256' => $state['runtime_sha256'], 'maintenance_runtime_sha256' => $state['runtime_sha256'],
	'review_sha256' => str_repeat( 'f', 64 ), 'web_deployment_sha256' => str_repeat( 'a', 64 ),
	'reader_review_sha256' => str_repeat( '9', 64 ), 'schema_sha256' => $state['schema_sha256'],
];
$configure = static function ( array $review ) use ( $fixture, $write, $configPath, $reviewPath, $language ): string {
	$contract = GraphReadReview::readerContract( $review, $language );
	check( is_string( $contract ), 'Valid isolated reader descriptor' );
	$write( $reviewPath, $review );
	$write( $configPath, $fixture + [ 'review' => $review, 'contract' => $contract ] );
	return $contract;
};
$configure( $review );
$reviewedRuntime = $run( [ '--mode=preflight', '--observe-review-installation' ], 'preflight' );
$review['maintenance_runtime_sha256'] = $reviewedRuntime['runtime_sha256'];
$contract = $configure( $review );
$confirmed = $run( [ '--mode=preflight', '--observe-review-installation' ], 'preflight' );
same( $review['maintenance_runtime_sha256'], $confirmed['runtime_sha256'], 'Stable actual reviewed CLI runtime' );
$reviewed = [ ...$base, '--reviewed-maintenance-file=' . $reviewPath ];
$maintain = [ ...$reviewed, '--mode=maintain-reviewed', '--reviewed-checkpoint-seconds=300' ];
$initial = $run( [ ...$maintain, '--confirm=maintain-reviewed-graph' ], 'maintained' );
same( 'checkpoint-written', $initial['reviewed_maintenance_checkpoint']['status'], 'Actual reviewed checkpoint' );
$observe = static function ( string $action ) use ( $reviewed, $run, $launcherFixture ): array {
	$args = [ ...$reviewed, '--mode=dependency-observation', '--dependency-observation-action=' . $action,
		'--confirm=dependency-observation-' . $action ];
	if ( $launcherFixture && $action === 'step' ) {
		$args[] = '--dependency-observation-limit=100';
	}
	return $run( $args, 'dependency-observation' );
};
$observe( 'install' );
$observe( 'start' );
for ( $i = 0; $i < ( $launcherFixture ? 40 : 10 ); $i++ ) {
	$observed = $observe( 'step' );
	if ( $observed['generation_matches_observed'] ) {
		break;
	}
}
check( $observed['generation_matches_observed'], 'Actual CLI index generation' );
$observe( 'seal-install' );
same( 'sealed', $observe( 'seal-audit' )['detail']['status'], 'Actual CLI index seal' );
same( 'installed', $observe( 'scope-install' )['detail']['status'], 'Actual CLI scope storage' );
if ( $ordinaryLauncher ) {
	// Reproduce the actual production path: legacy reviewed descriptor,
	// current trigger body, historical parent retention, unchanged settings.
	$beforeEpoch = Journal::epoch( $db );
	$edges = static function () use ( $db, $commit ): string {
		$result = json_encode( iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
			->from( GraphStore::EDGES )->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )
			->caller( __METHOD__ )->fetchResultSet() ), JSON_THROW_ON_ERROR );
		$commit();
		return $result;
	};
	$beforeEdges = $edges();
	$upgrade = $run( [ ...$reviewed, '--mode=upgrade-touch-capture',
		'--confirm=upgrade-reviewed-touch-capture' ], 'touch-capture-upgraded' );
	same( 'upgraded', $upgrade['status'], 'Actual migration before ordinary scheduled maintenance' );
	same( $review['capture_sha256'], $upgrade['capture']['previous_touch_capture_sha256'], 'Verified predecessor' );
	$binding = $run( [ ...$reviewed, '--mode=migrate-relation-binding', '--confirm=migrate-reviewed-relation-binding' ],
		'relation-binding-migrated' );
	same( 'migrated', $binding['status'], 'Actual migration before bilingual launcher' );
	$originalState = file_get_contents( $statePath );

	echo 'WD_GRAPH_QUARANTINE_LAUNCHER_FIXTURE ' . json_encode( [
		'language' => $language, 'settings' => $settingsPath, 'state' => $statePath,
		'review' => $reviewPath, 'token' => $token, 'database_sha256' => $state['database_sha256'],
	], JSON_THROW_ON_ERROR ) . "\n";
	flush();
	same( 'prepare-retained', trim( (string)fgets( STDIN ) ), 'Prepare neutral deployment fixture' );
	// Reproduce the actual residual: a finite historical parser proof has
	// an additional presentation dependency, with an exact sealed index.
	$childId = $child->getPageId();
	$extra = Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] );
	$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $extra );
	check( $identity !== null, 'Historical extra model identity' );
	$dependencies = json_decode( $db->newSelectQueryBuilder()->select( 'wagp_dependencies' )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $childId ] )
		->caller( __METHOD__ )->fetchField(), true, 512, JSON_THROW_ON_ERROR );
	check( !in_array( $extra->getDBkey(), array_column( $dependencies, 'title' ), true ),
		'Extra presentation model is not a canonical relation model' );
	$dependencies[] = [ 'namespace' => NS_TEMPLATE, 'title' => $extra->getDBkey(),
		'page' => $identity['pageId'], 'revision' => $identity['revisionId'], 'fingerprint' => $identity['fingerprint'] ];
	$commit();
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $childId, $beforeEpoch, $dependencies ): void {
		same( $beforeEpoch, Journal::epoch( $db, true ), 'Seed at original epoch' );
		$before = ArgumentGraphDependencyIndex::expected( $db, [ $childId ], true );
		same( 'candidate', $before['status'], 'Previous exact index keys' );
		$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => json_encode( $dependencies, JSON_THROW_ON_ERROR ),
			'wagp_valid_until' => time() + 600 ], [ 'wagp_page' => $childId ], __METHOD__ );
		ArgumentGraphDependencyIndex::synchronize( $db, $beforeEpoch, $beforeEpoch, [ $childId ], $before['rows'] );
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
	same( 'sealed', $observe( 'seal-audit' )['detail']['status'], 'Exact finite observation sealed' );
	echo "WD_GRAPH_RETAINED_FINITE=PASS $language\n";
	flush();
	same( 'suspended', trim( (string)fgets( STDIN ) ), 'Retained deployment suspension' );
	$commit();
	same( $beforeEpoch, Journal::epoch( $db ), 'Suspension preserves graph epoch' );
	same( [], Journal::pending( $db ), 'Suspension creates no dirty tokens' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'Suspension closes global reader fence' );
	$commit();
	check( $observe( 'status' )['seal']['planner_current'], 'Suspension preserves current sealed index' );
	echo "WD_GRAPH_RETAINED_SUSPENDED=PASS $language\n";
	flush();
	same( 'finish', trim( (string)fgets( STDIN ) ), 'Ordinary wrapper completed' );
	$commit();
	same( $beforeEpoch, Journal::epoch( $db ), 'Ordinary maintenance preserves graph epoch' );
	same( [], Journal::pending( $db ), 'No synthetic dirty tokens' );
	check( Journal::matchesFence( $db, $contract, time() ), 'Original reviewed fence live after ordinary wrapper' );
	$commit();
	same( $beforeEdges, $edges(), 'All graph edges unchanged' );
	check( $observe( 'status' )['seal']['planner_current'], 'Retained maintenance preserves sealed index' );
	$after = $db->newSelectQueryBuilder()->select( [ 'wagp_dependencies', 'wagp_valid_until' ] )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $childId ] )->caller( __METHOD__ )->fetchRow();
	same( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate::LITERAL_VALID_UNTIL,
		(int)$after->wagp_valid_until, 'Finite parser proof converted to literal' );
	check( !in_array( $extra->getDBkey(), array_column( json_decode( $after->wagp_dependencies, true,
		512, JSON_THROW_ON_ERROR ), 'title' ), true ), 'Only extra presentation dependency removed' );
	$commit();
	same( 'matching', $observe( 'audit' )['detail']['status'], 'Index exactly matches renewed graph' );
	same( $originalState, file_get_contents( $statePath ), 'Original cursor preserved' );
	echo "WD_GRAPH_ORDINARY_LAUNCHER_NATIVE=PASS $language\n";
	return;
}
if ( !$launcherFixture ) {
	// Keep the exact original reconstruction, review and SQL installation.
	// Change only an unrelated setting in a fresh CLI process.
	$write( $configPath, $fixture + [
		'review' => $review, 'contract' => $contract, 'semantic_maintenance' => true,
	] );
	try {
		$changed = $run( [ '--mode=preflight', '--observe-review-installation' ], 'preflight' );
		check( $changed['runtime_sha256'] !== $review['maintenance_runtime_sha256'],
			'Actual unrelated setting changes the historical runtime digest' );
		$relations = $run( [
			'--mode=preflight', '--observe-review-installation', '--relation-only-maintenance',
		], 'preflight' );
		check( $relations['ready'] && $relations['relation_only_maintenance'] &&
			!isset( $relations['runtime_sha256'] ), 'Ordinary semantic preflight uses no runtime digest' );
		$commit();
		$beforeIdle = Journal::epoch( $db );
		$commit();
		$run( [ ...$maintain, '--maintain-dependency-observation',
			'--confirm=maintain-reviewed-graph-observation' ], 'maintained' );
		$commit();
		same( $beforeIdle, Journal::epoch( $db ), 'Unrelated setting alone leaves graph generation unchanged' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Unrelated setting alone leaves certification live' );
		same( [], Journal::pending( $db ), 'No edit or repair for unrelated setting' );
		$commit();
		$save( Title::newFromText( 'WD CLI parent' ),
			'{{Argument|justifications={{Justification|page=WD CLI child}}|summary=Neutral summary.}}' );
		$repaired = $run( [ ...$maintain, '--maintain-dependency-observation',
			'--confirm=maintain-reviewed-graph-observation' ], 'maintained' );
		same( 'checkpoint-written', $repaired['reviewed_maintenance_checkpoint']['status'],
			'Actual semantic repair keeps original review after unrelated settings drift' );
		$commit();
		check( Journal::matchesFence( $db, $contract, time() ), 'Original contract remains live' );
		same( [], Journal::pending( $db ), 'Actual neutral edit acknowledged' );
		$commit();

		// Upgrade the populated, certified legacy installation in place.
		// Use the original review and cursor; never rebuild or rewrite them.
		$beforeUpgrade = Journal::epoch( $db );
		$edgesBefore = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
			->from( GraphStore::EDGES )->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )
			->caller( __METHOD__ )->fetchResultSet() );
		$edgesBefore = json_encode( $edgesBefore, JSON_THROW_ON_ERROR );
		$commit();
		$upgradeArgs = [ ...$reviewed, '--mode=upgrade-touch-capture', '--confirm=upgrade-reviewed-touch-capture' ];
		$upgrade = $run( $upgradeArgs, 'touch-capture-upgraded' );
		same( 'upgraded', $upgrade['status'], 'Actual explicit upgrade CLI' );
		$upgraded = $upgrade['capture'];
		same( 'already-current', $run( $upgradeArgs, 'touch-capture-upgraded' )['status'],
			'Actual upgrade is safely idempotent' );
		same( $review['capture_sha256'], $upgraded['previous_touch_capture_sha256'],
			'Actual predecessor metadata differs only in the reviewed body' );
		check( $upgraded['metadata_sha256'] !== $review['capture_sha256'] &&
			!GraphSqlCapture::matchesBinding( $upgraded, str_repeat( '0', 64 ) ),
			'Unexpected binding is not accepted' );
		// The migration observation is not a new approval. Replaying a
		// different MariaDB version cannot replace the actual or reviewed
		// hash, and the stable capture/schema observations do not depend on
		// that historical version argument.
		$version = $db->query( 'SELECT VERSION() AS version', __METHOD__ )->fetchObject()->version;
		$commit();
		$bindingObservationArgs = [ '--mode=preflight', '--observe-review-installation', '--relation-only-maintenance' ];
		$exact = $run( [ ...$bindingObservationArgs, '--observe-legacy-sql-version=' . $version ], 'preflight' );
		$different = $run( [ ...$bindingObservationArgs, '--observe-legacy-sql-version=0.0.0-MariaDB' ], 'preflight' );
		same( $review['database_sha256'], $exact['legacy_server_database_sha256'], 'Exact historical database replay' );
		same( $review['capture_sha256'], $exact['capture']['legacy_server_previous_touch_capture_sha256'],
			'Exact historical touch predecessor replay' );
		check( $different['legacy_server_database_sha256'] !== $review['database_sha256'] &&
			$different['capture']['legacy_server_previous_touch_capture_sha256'] !== $review['capture_sha256'],
			'Wrong historical version cannot reproduce reviewed bindings' );
		same( $exact['database_sha256'], $different['database_sha256'], 'Actual selected database never replaced' );
		same( $upgraded['metadata_sha256'], $different['capture']['metadata_sha256'], 'Actual capture never replaced' );
		same( $exact['capture']['relation_metadata_sha256'], $different['capture']['relation_metadata_sha256'],
			'Relation capture observation independent of historical version' );
		same( $exact['relation_schema_sha256'], $different['relation_schema_sha256'], 'Structured relation schema stable' );
		same( $exact['relation_owner_sha256'], $different['relation_owner_sha256'], 'Logical owned campaign stable' );
		same( 3, count( $exact['relation_schema_sha256'] ), 'All three graph table observations' );
		same( $originalState, file_get_contents( $statePath ), 'Binding observation does not rewrite provenance' );

		$run( [ ...$maintain, '--maintain-dependency-observation',
			'--confirm=maintain-reviewed-graph-observation' ], 'maintained' );
		$commit();
		same( $beforeUpgrade, Journal::epoch( $db ), 'Capture upgrade leaves graph epoch unchanged' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Original reviewed fence remains valid' );
		same( [], Journal::pending( $db ), 'No graph rebuild after capture upgrade' );
		$edgesAfter = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )
			->from( GraphStore::EDGES )->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )
			->caller( __METHOD__ )->fetchResultSet() );
		same( $edgesBefore, json_encode( $edgesAfter, JSON_THROW_ON_ERROR ), 'Capture upgrade preserves edge bytes' );
		same( $originalState, file_get_contents( $statePath ), 'Original migration provenance retained' );
		$commit();
		// Only the checked migration may add a relation binding. The exact
		// old review, certificate and producer cursor are not overwritten.
		$migrationArgs = [ ...$reviewed, '--mode=migrate-relation-binding',
			'--confirm=migrate-reviewed-relation-binding' ];
		$run( [ ...$migrationArgs, '--observe-legacy-sql-version=0.0.0-MariaDB' ], 'stopped', false );
		same( $originalState, file_get_contents( $statePath ), 'Wrong legacy evidence cannot migrate' );
		$bindingResult = $run( [ ...$migrationArgs, '--observe-legacy-sql-version=' . $version ], 'relation-binding-migrated' );
		same( 'migrated', $bindingResult['status'], 'Reviewed legacy binding migrated once' );
		same( false, $bindingResult['checkpoint_written'], 'Migration does not publish a certificate' );
		$migrationState = json_decode( file_get_contents( $statePath ), true, 32, JSON_THROW_ON_ERROR );
		same( $bindingResult['relation_binding'], $migrationState['relation_binding'], 'Persisted migration evidence' );
		unset( $migrationState['relation_binding'] );
		same( json_decode( $originalState, true, 32, JSON_THROW_ON_ERROR ), $migrationState, 'All original provenance preserved' );
		$originalState = file_get_contents( $statePath );
		same( 'already-current', $run( $migrationArgs, 'relation-binding-migrated' )['status'], 'Retry is idempotent' );
		same( $originalState, file_get_contents( $statePath ), 'Retry does not rewrite cursor' );
		$commit();
		same( $beforeUpgrade, Journal::epoch( $db ), 'Migration does not change relation epoch' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Migration preserves the original certificate' );
		$commit();
		$run( [ ...$maintain, '--maintain-dependency-observation',
			'--confirm=maintain-reviewed-graph-observation' ], 'maintained' );
		same( $originalState, file_get_contents( $statePath ), 'Stable maintenance leaves migrated cursor unchanged' );
		$commit();
		// Reproduce the four formerly conservative bodies under the real
		// stable binding. A resumed upgrade must use this same contract.
		foreach ( GraphSqlCapture::quarantine( true ) as $name => $old ) {
			if ( $old !== GraphSqlCapture::expected()[$name] ) {
				$db->query( preg_replace( '/^CREATE TRIGGER /', 'CREATE OR REPLACE TRIGGER ',
					GraphSqlCapture::statement( $name, $old ) ), __METHOD__,
					IDatabase::QUERY_CHANGE_SCHEMA | IDatabase::QUERY_NO_RETRY );
				$commit();
			}
		}
		$before = GraphSqlCapture::inspect( $db );
		$commit();
		same( 4, count( $before['quarantine_upgrades'] ), 'Four exact older definitions' );
		$upgradeCapture = [ ...$reviewed, '--mode=upgrade-relation-capture', '--confirm=upgrade-reviewed-relation-capture' ];
		$newCapture = $run( $upgradeCapture, 'relation-capture-upgraded' );
		same( 'upgraded', $newCapture['status'], 'Reviewed SQL capture upgrade' );
		same( [], $newCapture['capture']['quarantine_upgrades'], 'All predecessor bodies upgraded' );
		same( $before['relation_metadata_sha256'], $newCapture['capture']['relation_metadata_sha256'],
			'Stable relationship binding across replacement' );
		check( $before['metadata_sha256'] !== $newCapture['capture']['metadata_sha256'], 'Raw metadata changes' );
		same( 'already-current', $run( $upgradeCapture, 'relation-capture-upgraded' )['status'], 'No repeated DDL' );
		same( $beforeUpgrade, Journal::epoch( $db ), 'Capture change leaves graph epoch intact' );
		same( [], Journal::pending( $db ), 'No synthetic graph mutations' );
		same( $originalState, file_get_contents( $statePath ), 'No rewritten review or migration state' );
		$commit();
		// SQL formatting is not new capture semantics; string literals are.
		$name = 'wd_graph_lab_page_update';
		$definition = GraphSqlCapture::complement( true, true )[$name];
		$formatted = $definition;
		$formatted['body'] = str_replace( 'DECLARE next_generation', 'DECLARE  next_generation', $definition['body'] );
		$replaceBody = static function ( array $definition ) use ( $db, $commit, $name ): void {
			$commit();
			$db->query( preg_replace( '/^CREATE TRIGGER /', 'CREATE OR REPLACE TRIGGER ',
				GraphSqlCapture::statement( $name, $definition ) ), __METHOD__,
				IDatabase::QUERY_CHANGE_SCHEMA | IDatabase::QUERY_NO_RETRY );
			$commit();
		};
		try {
			$replaceBody( $formatted );
			$formatCapture = GraphSqlCapture::inspect( $db );
			$commit();
			same( 'metadata-match', $formatCapture['status'], 'SQL whitespace does not alter capture semantics' );
			same( $exact['capture']['relation_metadata_sha256'], $formatCapture['relation_metadata_sha256'],
				'Relation capture binding is formatting independent' );
			$run( [ ...$maintain, '--maintain-dependency-observation',
				'--confirm=maintain-reviewed-graph-observation' ], 'maintained' );
			$semanticChange = $definition;
			$semanticChange['body'] = str_replace( 'wd-touch-v1:', 'wd-touch-v1: ', $definition['body'] );
			$replaceBody( $semanticChange );
			$changedCapture = GraphSqlCapture::inspect( $db );
			$commit();
			same( 'metadata-different', $changedCapture['status'], 'Literal changes cannot pass as SQL formatting' );
			$run( [ ...$maintain, '--maintain-dependency-observation',
				'--confirm=maintain-reviewed-graph-observation' ], 'stopped', false );
		} finally {
			$replaceBody( $definition );
		}
		same( $originalState, file_get_contents( $statePath ), 'Capture tests never rewrite migration state' );
		$foreignReview = $review;
		$foreignReview['reader_review_sha256'] = str_repeat( '8', 64 );
		$foreignReviewPath = $directory . '/foreign-review.json';
		$write( $foreignReviewPath, $foreignReview );
		$readerRefusal = $run( [ ...$base, '--mode=migrate-relation-binding',
			'--reviewed-maintenance-file=' . $foreignReviewPath, '--confirm=migrate-reviewed-relation-binding' ],
			'stopped', false );
		same( 'ArgumentGraphReaderAuthorityChanged', $readerRefusal['error_class'], 'Reader authority failure is distinct' );
		same( $originalState, file_get_contents( $statePath ), 'Reader refusal does not rebind the graph' );
		$commit();
		same( [], Journal::pending( $db ), 'Reader refusal does not introduce global quarantine' );
		$commit();

		// A physical relocation is never accepted just because its owner and
		// schema match. Simulate the old anchor in the isolated cursor and
		// require the complete fresh audit before another observation binds.
		$relocated = json_decode( $originalState, true, 32, JSON_THROW_ON_ERROR );
		$relocated['relation_binding']['continuity_sha256'] = str_repeat( '0', 64 );
		$write( $statePath, $relocated );
		$run( $migrationArgs, 'stopped', false );
		$run( [ ...$maintain, '--maintain-dependency-observation',
			'--confirm=maintain-reviewed-graph-observation' ], 'stopped', false );
		$relocation = $run( [ ...$reviewed, '--mode=migrate-relation-binding',
			'--confirm=verify-relocated-relation-binding' ], 'relation-continuity-verified' );
		same( 'verified', $relocation['status'], 'Fresh full relation audit proves continuity' );
		same( false, $relocation['checkpoint_written'], 'Relocation does not publish a certificate' );
		same( $relocation['relation_binding']['continuity_sha256'],
			$exact['relation_continuity_sha256'], 'Observed physical anchor follows verified continuity' );
		$originalState = file_get_contents( $statePath );
		$commit();
		same( $beforeUpgrade, Journal::epoch( $db ), 'Relocation proof preserves graph epoch' );
		check( Journal::matchesFence( $db, $contract, time() ), 'Relocation proof preserves certificate' );
		$commit();
		echo "WD_GRAPH_RELATION_BINDING_MIGRATION=PASS $language\n";
		echo "WD_GRAPH_CAPTURE_UPGRADE=PASS $language\n";
	} finally {
		$configure( $review );
	}
	echo "WD_GRAPH_RELATION_ONLY_MAINTENANCE=PASS\n";
}
$recovery = [ ...$maintain, '--maintain-dependency-observation', '--recover-quarantine',
	'--confirm=recover-reviewed-graph-quarantine' ];
$noMarker = $run( [ ...$recovery, '--quarantine-inventory-limit=100' ], 'maintained', false );
same( 'quarantine-absent', $noMarker['reason'], 'Actual CLI refuses absent quarantine' );
$commit();
check( Journal::matchesFence( $db, $contract, time() ), 'Absent marker does not revoke current fence' );
$commit();
$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
$tokens = Journal::pending( $db );
$epoch = Journal::epoch( $db );
$commit();
$truncated = $run( [ ...$recovery, '--quarantine-inventory-limit=1' ], 'maintained', false );
same( 'incomplete-scan', $truncated['reason'], 'Actual CLI refuses truncated inventory' );
same( $tokens, Journal::pending( $db ), 'Refused CLI preserves marker' );
same( $epoch, Journal::epoch( $db ), 'Refused CLI preserves epoch' );
$commit();

if ( $launcherFixture ) {
	// Make one real local editorial mutation while the global quarantine
	// is active. The launcher must run the full source repair and re-audit,
	// not only an index correction on already matching graph bytes.
	$save( Title::newFromText( 'WD CLI parent' ), '{{Argument}}' );
	$tokens = Journal::pending( $db );
	$epoch = Journal::epoch( $db );
	$commit();
	check( count( $tokens ) > 1, 'Real local mutation under global quarantine' );
}
// Two extra rows are derived from real dependency rows. In the crash
// fixture the graph already agrees; only the final index delta writes.
foreach ( [ $child->getPageId(), $parent->getPageId() ] as $id ) {
	$row = (array)$db->newSelectQueryBuilder()->select( '*' )->from( ArgumentGraphDependencyIndex::TABLE )
		->where( [ 'wdi_source' => $id ] )->orderBy( [ 'wdi_namespace', 'wdi_title', 'wdi_page', 'wdi_reason' ] )
		->limit( 1 )->caller( __METHOD__ )->fetchRow();
	check( $row !== [], 'Actual dependency row exists' );
	$row['wdi_title'] = 'WD_CLI_extra_' . $id;
	$db->insert( ArgumentGraphDependencyIndex::TABLE, $row, __METHOD__ );
}
$commit();
$delta = $db->doAtomicSection( __METHOD__, static fn () =>
	ArgumentGraphDependencyIndex::auditForRecovery( $db ), IDatabase::ATOMIC_CANCELABLE );
$commit();
same( 2, $delta['extra'], 'Exactly two extra index rows' );
same( 0, $delta['missing'], 'No missing dependency' );
$first = $delta['recovery']['delete'][0];
$second = $delta['recovery']['delete'][1];
check( $first['source'] < $second['source'], 'Fixture deletion order follows source keys' );
$monitor = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$blocker = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$dirtyReader = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
// Test-only dirty reads on the isolated index: prove the first DELETE
// actually happened instead of interpreting a cached InnoDB counter.
// The ordinary committed snapshot remains on a DIFFERENT connection.
$dirtyReader->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED' );
$dirtyCount = static function ( array $row ) use ( $dirtyReader ): int {
	$table = ArgumentGraphDependencyIndex::TABLE;
	$stmt = $dirtyReader->prepare( "SELECT COUNT(*) FROM $table FORCE INDEX (PRIMARY)
		WHERE wdi_source=? AND wdi_namespace=? AND wdi_title=? AND wdi_page=? AND wdi_reason=?" );
	$stmt->execute( [ $row['source'], $row['namespace'], $row['title'], $row['page'], $row['reason'] ] );
	$count = (int)$stmt->get_result()->fetch_row()[0];
	$stmt->close();
	return $count;
};
same( 1, $dirtyCount( $first ), 'First extra row exists before recovery' );
same( 1, $dirtyCount( $second ), 'Second extra row exists before recovery' );
$snapshot = static function () use ( $monitor ): string {
	$hash = hash_init( 'sha256' );
	foreach ( [
		Journal::TABLE => 'wagc_namespace,wagc_title,wagc_page',
		GraphStore::PAGES => 'wagp_page', GraphStore::EDGES => 'wage_parent,wage_type,wage_position',
		ArgumentGraphDependencyIndex::TABLE => 'wdi_source,wdi_namespace,wdi_title,wdi_page,wdi_reason',
		ArgumentGraphDependencyIndex::GENERATION => 'wdg_id',
		ArgumentGraphDependencyIndex::BUILD => 'wdb_id', Capture::TABLE => 'wds_id',
	] as $table => $order ) {
		hash_update( $hash, $table . "\0" );
		$rows = $monitor->query( "SELECT * FROM $table ORDER BY $order" );
		while ( $row = $rows->fetch_assoc() ) {
			hash_update( $hash, serialize( $row ) );
		}
		$rows->free();
	}
	return hash_final( $hash );
};
$before = $snapshot();
if ( $launcherFixture ) {
	$blocker->close();
	$dirtyReader->close();
	$inventory = (int)$monitor->query( 'SELECT COUNT(*) FROM ' . GraphStore::PAGES )->fetch_row()[0];
	$indexRows = (int)$monitor->query( 'SELECT COUNT(*) FROM ' . ArgumentGraphDependencyIndex::TABLE )->fetch_row()[0];
	check( $inventory >= $population + 2, 'Full-path benchmark contains real staged sources' );
	echo 'WD_GRAPH_QUARANTINE_LAUNCHER_FIXTURE ' . json_encode( [
		'language' => $language, 'settings' => $settingsPath, 'state' => $statePath,
		'review' => $reviewPath, 'token' => $token, 'database_sha256' => $state['database_sha256'],
		'states' => $inventory, 'index_rows' => $indexRows, 'tokens' => count( $tokens ),
	], JSON_THROW_ON_ERROR ) . "\n";
	flush();
	// The coordinator retains both independent disposable databases
	// while it runs real bilingual preflights and one selected writer.
	$expectedSnapshot = $before;
	$recoveredOnce = false;
	while ( ( $line = fgets( STDIN ) ) !== false ) {
		$action = trim( $line );
		if ( $action === 'recovered' ) {
			check( !$recoveredOnce, 'One selected recovery only' );
			same( [], Journal::pending( $db ), 'Actual companion cleared selected journal' );
			check( Journal::epoch( $db ) >= $epoch + count( $tokens ), 'Actual companion advanced selected epoch' );
			check( Journal::matchesFence( $db, $contract, time() ), 'Actual companion published reviewed fence' );
			$commit();
			// Old child relation must have disappeared after the real edit.
			same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::EDGES )
				->where( [ 'wage_parent' => $parent->getPageId() ] )->caller( __METHOD__ )->fetchField(),
				'Actual companion repaired edited relation' );
			$commit();
			$index = $db->doAtomicSection( __METHOD__, static fn () =>
				ArgumentGraphDependencyIndex::auditForRecovery( $db ), IDatabase::ATOMIC_CANCELABLE );
			$commit();
			same( 'matching', $index['status'], 'Actual companion corrected exact index' );
			check( $observe( 'status' )['seal']['planner_current'], 'Actual companion current sealed index' );
			$expectedSnapshot = $snapshot();
			$recoveredOnce = true;
		} elseif ( $action === 'unchanged' ) {
			same( $expectedSnapshot, $snapshot(), 'Non-selected or refused invocation preserves every observed byte' );
		} elseif ( $action === 'finish' ) {
			check( $recoveredOnce, 'Selected recovery verified before cleanup' );
			break;
		} else {
			throw new RuntimeException( 'Unexpected disposable coordinator command' );
		}
		same( $originalState, file_get_contents( $statePath ), 'Original fixture cursor unchanged' );
		echo "WD_GRAPH_QUARANTINE_FIXTURE_ACK $language $action\n";
		flush();
	}
	check( $recoveredOnce, 'Actual launcher recovery completed' );
	$monitor->close();
	echo "WD_GRAPH_QUARANTINE_LAUNCHER_NATIVE=PASS $language mysql\n";
	return;
}
$table = ArgumentGraphDependencyIndex::TABLE;
$lock = 'wd-graph-' . substr( hash( 'sha256', $testDatabase ), 0, 48 );
$process = null;
$thread = null;
try {
	// Lock an exact existing primary-key record only, not a preceding
	// secondary-index gap that might prevent the first deletion.
	$blocker->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' );
	$blocker->begin_transaction();
	$stmt = $blocker->prepare( "SELECT wdi_source FROM $table FORCE INDEX (PRIMARY) WHERE wdi_source=? AND wdi_namespace=?
		AND wdi_title=? AND wdi_page=? AND wdi_reason=? FOR UPDATE" );
	$stmt->execute( [ $second['source'], $second['namespace'], $second['title'], $second['page'], $second['reason'] ] );
	$stmt->store_result();
	same( 1, $stmt->num_rows, 'Lock only the second extra dependency' );
	$stmt->close();

	[ $process, $log ] = $start( [ ...$recovery, '--quarantine-inventory-limit=100' ] );
	$deadline = hrtime( true ) + 20_000_000_000;
	$partial = false;
	$lastWitness = [];
	do {
		if ( !proc_get_status( $process )['running'] ) {
			break;
		}
		$owner = $monitor->query( "SELECT IS_USED_LOCK('$lock')" )->fetch_row()[0];
		if ( $owner !== null ) {
			$thread = (int)$owner;
			$observed = $monitor->query( "SELECT DB AS selected_db, USER AS account, INFO AS statement_text
				FROM information_schema.PROCESSLIST WHERE ID=$thread" )->fetch_assoc();
			// A lock on the second row is held continuously by this
			// fixture. Exact dirty/committed bytes plus the current DELETE
			// on that row establish the actual interruption boundary.
			$firstCount = $dirtyCount( $first );
			$secondCount = $dirtyCount( $second );
			$lastWitness = [ 'owner_observed' => (bool)$observed,
				'database_matches' => ( $observed['selected_db'] ?? null ) === $testDatabase,
				'account_matches' => ( $observed['account'] ?? null ) === WD_TEST_GRAPH_IDENTITY_USER,
				'first_visible_dirty' => $firstCount, 'second_visible_dirty' => $secondCount,
				'second_delete' => str_contains( (string)( $observed['statement_text'] ?? '' ), 'DELETE' ) &&
					str_contains( (string)( $observed['statement_text'] ?? '' ), $table ) &&
					str_contains( (string)( $observed['statement_text'] ?? '' ), $second['title'] ),
			];
			if ( $lastWitness['database_matches'] && $lastWitness['account_matches'] &&
				$firstCount === 0 && $secondCount === 1 && $lastWitness['second_delete'] ) {
				// The separate committed snapshot must still be identical.
				same( $before, $snapshot(), 'First deletion is uncommitted, not a partial publication' );
				$partial = true;
				break;
			}
		}
		usleep( 20000 );
	} while ( hrtime( true ) < $deadline );
	check( $partial, 'Actual CLI is blocked on second deletion after uncommitted writes: ' .
		json_encode( $lastWitness, JSON_THROW_ON_ERROR ) . "\n" .
		substr( file_get_contents( $log ), -4000 ) );
	echo 'WD_GRAPH_QUARANTINE_CRASH_BOUNDARY ' . json_encode( $lastWitness, JSON_THROW_ON_ERROR ) . "\n";
	check( proc_terminate( $process, 9 ), 'Abrupt termination of the disposable child process' );
	proc_close( $process );
	$process = null;
	// A server can keep executing a blocked statement after its client
	// dies. Terminate ONLY the verified disposable campaign connection
	// while the independent blocker still holds the second row.
	$owner = $monitor->query( "SELECT IS_USED_LOCK('$lock')" )->fetch_row()[0];
	if ( $owner !== null ) {
		same( $thread, (int)$owner, 'Exact observed campaign thread' );
		try {
			$monitor->query( "KILL CONNECTION $thread" );
		} catch ( mysqli_sql_exception $error ) {
			if ( $error->getCode() !== 1094 ) {
				throw $error;
			}
		}
	}
	$deadline = hrtime( true ) + 5_000_000_000;
	do {
		$owner = $monitor->query( "SELECT IS_USED_LOCK('$lock')" )->fetch_row()[0];
		if ( $owner === null ) {
			break;
		}
		usleep( 20000 );
	} while ( hrtime( true ) < $deadline );
	same( null, $owner, 'Killed campaign database lock released' );
} finally {
	if ( is_resource( $process ) ) {
		proc_terminate( $process, 9 );
		proc_close( $process );
	}
	$blocker->rollback();
	$blocker->close();
	$dirtyReader->close();
}
same( $before, $snapshot(), 'Abrupt loss rolls back every graph/index/journal/control/seal byte' );
same( $originalState, file_get_contents( $statePath ), 'No cursor rewrite during interrupted recovery' );
$recovered = $run( [ ...$recovery, '--quarantine-inventory-limit=100' ], 'maintained' );
same( 'processed', $recovered['status'], 'Actual fresh CLI resumes after interruption' );
same( 'quarantine-recovered', $recovered['reviewed_maintenance_checkpoint']['status'], 'Actual atomic publication' );
same( 2, $recovered['quarantine_publication']['index_recovery']['deleted'], 'Exact delta, no index rebuild' );
same( count( $tokens ), $recovered['acknowledged'], 'Exact global marker acknowledged once' );
same( [], Journal::pending( $db ), 'Clean journal' );
same( $epoch + count( $tokens ), Journal::epoch( $db ), 'No extra repair epoch on retry' );
check( Journal::matchesFence( $db, $contract, time() ), 'Actual reader fence restored' );
$commit();
same( $originalState, file_get_contents( $statePath ), 'Original migration provenance retained' );
$monitor->close();
check( $observe( 'status' )['seal']['planner_current'], 'Actual CLI verifies recovered index' );
echo "WD_GRAPH_QUARANTINE_REAL_CLI_CRASH=PASS $language mysql\n";
