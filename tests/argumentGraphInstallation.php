<?php

/** Only the private disposable MariaDB fixture may run this DDL test. */
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

if ( !$testSocket || !preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $testDatabase ) ) {
	throw new RuntimeException( 'Expected isolated MariaDB installation fixture' );
}
checkIsolatedSocket( $testSocket );
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$reject = static function ( callable $callback, string $message ): void {
	try {
		$callback();
	} catch ( RuntimeException $e ) {
		check( str_contains( $e->getMessage(), $message ), 'Expected refusal: ' . $message );
		return;
	}
	throw new RuntimeException( 'Missing refusal: ' . $message );
};
$owner = new GraphInstallation( $db, str_repeat( 'a', 32 ) );
$foreign = new GraphInstallation( $db, str_repeat( 'b', 32 ) );
same( true, $owner->readiness()['ready'], 'Read-only readiness before installation' );
same( [], $owner->status()['tables'], 'Readiness creates no graph tables' );
$commit();
$owner->acquire();
try {
	$owner->configure();
	$initial = $owner->status();
	same( [], $initial['tables'], 'No staging tables' );
	same( 0, $initial['capture']['matched_triggers'], 'No graph capture' );
	$installed = $owner->install();
	same( 3, count( $installed['tables'] ), 'Three owned InnoDB tables' );
	same( 21, $installed['capture']['matched_triggers'], 'All selected triggers installed' );
	same( 'metadata-match', $installed['capture']['status'], 'Actual metadata agreement' );
	same( 1, $installed['epoch'], 'Initialized journal' );
	$reject( static fn () => $owner->install(), 'already exists' );
	$reject( static fn () => $foreign->rollback(), 'Conflicting' );
	$commit();
	$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$lock = 'wd-graph-' . substr( hash( 'sha256', $testDatabase ), 0, 48 );
	same( 0, (int)$observer->query( "SELECT GET_LOCK('$lock',0) AS ok" )->fetch_assoc()['ok'],
		'Independent campaign cannot acquire named lock' );

	$user = User::newSystemUser( 'WD installation fixture', [ 'steal' => false ] );
	check( $user !== null, 'Fixture user exists' );
	$title = Title::newFromText( 'WD installed graph source' );
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( 'Plain fixture page.' ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph installation fixture' ) );
	check( $updater->wasSuccessful(), 'Real MediaWiki save with installed triggers' );
	$revision = $updater->getNewRevision();
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	$pending = GraphChangeJournal::pending( $db );
	check( in_array( $revision->getPageId(), array_column( $pending, 'page' ), true ), 'Real save captured' );
	$commit();

	$repair = GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true );
	same( 'reconciled-candidates', $repair['status'], 'Fresh targeted repair through installed tables' );
	check( $repair['acknowledged'] > 0, 'Exact dirty tokens acknowledged' );
	same( [], GraphChangeJournal::pending( $db ), 'Journal drained' );
	$commit();
	$id = $revision->getPageId();
	$expiry = (int)$db->newSelectQueryBuilder()->select( 'wagp_valid_until' )
		->from( GraphStore::PAGES )->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchField();
	check( $expiry > time(), 'Fresh source has a future expiry' );
	same( [], ArgumentGraphMaintenancePass::dueIds( $db, $expiry - 1, 1 ), 'Not due before expiry' );
	same( [ $id ], ArgumentGraphMaintenancePass::dueIds( $db, $expiry, 1 ), 'Exact expiry included' );
	same( [], ArgumentGraphMaintenancePass::dueIds( $db, $expiry, 0 ), 'Renewal can be disabled' );
	same( [], GraphChangeJournal::pending( $db ), 'Expiry selection does not write tokens' );
	$commit();
	$refresh = $db->doAtomicSection( __METHOD__, static fn () =>
		GraphRepairBatch::requestRefresh( $db, [ $id, 2000000000, $id ] ),
		\Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
	same( [ $id ], $refresh['recorded'], 'Known page explicitly marked for ordinary repair' );
	same( [ 2000000000 ], $refresh['absent'], 'Absent page without old state does not fabricate an identity' );
	$commit();
	same( 'reconciled-candidates', GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true )['status'],
		'Explicit refresh uses existing fresh repair path' );
	same( [], GraphChangeJournal::pending( $db ), 'Explicit refresh tokens acknowledged' );
	$commit();
	$verified = $owner->verifyInstalled();
	same( $installed['schema_sha256'], $verified['schema_sha256'], 'Schema unchanged by repair' );
	same( $installed['capture']['metadata_sha256'], $verified['capture']['metadata_sha256'], 'Capture unchanged by repair' );

	// An unrelated trigger vetoes rollback; no DDL must be performed.
	$observer->query( 'CREATE TRIGGER wd_install_fixture_extra AFTER INSERT ON page FOR EACH ROW SET @fixture=1' );
	$reject( static fn () => $owner->rollback(), 'Conflicting' );
	$commit();
	$observer->query( 'DROP TRIGGER wd_install_fixture_extra' );
	same( 21, $owner->verifyInstalled()['capture']['matched_triggers'], 'Conflict left graph triggers intact' );

	// An interrupted/partial install cannot be used for staging, but its
	// owned matching subset can be removed safely.
	$name = array_key_first( GraphSqlCapture::expected() );
	$observer->query( "DROP TRIGGER $name" );
	$reject( static fn () => $owner->verifyInstalled(), 'Incomplete' );
	$commit();
	$removed = $owner->rollback();
	same( [], $removed['tables'], 'Owned tables removed' );
	same( 0, $removed['capture']['matched_triggers'], 'Triggers removed before journal' );
	same( [], $owner->rollback()['tables'], 'Rollback is idempotent' );
	$count = $observer->query( 'SELECT COUNT(*) AS n FROM page WHERE page_id=' .
		(int)$revision->getPageId() )->fetch_assoc();
	same( 1, (int)$count['n'], 'Native wiki page preserved' );
	$observer->close();
} finally {
	$owner->release();
}
echo "OK: owned installation, lock, real capture, fresh repair, conflicts, partial rollback and native page preservation\n";
