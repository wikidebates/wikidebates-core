<?php

/** MariaDB: demonstrate silent immutable-input changes and transactional quarantine. */
if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Requires disposable MariaDB' );
}
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
Journal::initialize( $db );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$flush();
$user = User::newSystemUser( 'WD quarantine fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph quarantine fixture' ) );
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
require __DIR__ . '/argumentGraphSqlComplement.php';
require __DIR__ . '/argumentGraphSqlQuarantine.php';
$template = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$save( $template, '{{#argument:render|lang=' . $language . '|justifications={{{fixture|}}}}}' );
$target = Title::newFromText( 'WD quarantine child' );
$child = $save( $target, '{{' . $config['argumentTemplate'] . '}}' );
$parent = Title::newFromText( 'WD quarantine parent' );
$source = $save( $parent, '{{' . $config['argumentTemplate'] . '|fixture=' .
	$target->getPrefixedText() . '⟬Child⟬⟭}}' );
$plain = $save( Title::newFromText( 'WD quarantine ordinary' ), 'Ordinary page' );
foreach ( [ $child, $source, $plain ] as $revision ) {
	$id = $revision->getPageId();
	$cold( $id );
	same( 'staged', GraphStore::inspectPage( $id, true, true )['write'], 'Stage real current projection' );
	$commit();
}
$run = static fn (): array => GraphStoredAudit::run( $language, 100000, 2 );
same( 'observations-match', $run()['status'], 'Clean staged fixture' );
installGraphSqlComplement( $testSocket, $testDatabase, true );
$conn = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$sourceId = $source->getId();
$pageId = $source->getPageId();
$plainId = $plain->getId();
$slot = $conn->query( "SELECT * FROM slots WHERE slot_revision_id=$sourceId" )->fetch_assoc();
$oldContent = (int)$slot['slot_content_id'];
$role = (int)$slot['slot_role_id'];
$otherContent = (int)$conn->query( "SELECT slot_content_id FROM slots WHERE slot_revision_id=$plainId" )
	->fetch_assoc()['slot_content_id'];
check( $oldContent !== $otherContent, 'Distinct real content rows' );
$changedSlot = "UPDATE slots SET slot_content_id=$otherContent WHERE slot_revision_id=$sourceId AND slot_role_id=$role";
$restoreSlot = "UPDATE slots SET slot_content_id=$oldContent WHERE slot_revision_id=$sourceId AND slot_role_id=$role";
$pending = static fn ( mysqli $c ): int => (int)$c->query(
	'SELECT COUNT(*) AS n FROM wk_argument_graph_change WHERE wagc_namespace<>-1'
)->fetch_assoc()['n'];
$global = static fn ( mysqli $c ): ?string => $c->query(
	"SELECT HEX(wagc_token) AS token FROM wk_argument_graph_change WHERE wagc_namespace=-2 AND wagc_title='' AND wagc_page=0"
)->fetch_assoc()['token'] ?? null;
$contract = hash( 'sha256', 'fixture only immutable content quarantine' );
$epoch = Journal::epoch( $db );
$commit();
check( Journal::checkpoint( $db, $epoch, $contract, time() + 3600, time() ), 'Fixture-only checkpoint' );
$commit();

// Negative control: the original five triggers miss a real content
// reassignment. No page ID, current revision ID or touched time changes.
// A stored-evidence audit can still pass; this is NOT an authoritative
// validation, and no renderer is connected to its results.
$conn->query( $changedSlot );
same( $otherContent, (int)$observer->query( "SELECT slot_content_id FROM slots
	WHERE slot_revision_id=$sourceId AND slot_role_id=$role" )->fetch_assoc()['slot_content_id'], 'Actual content reassigned' );
same( 0, $pending( $observer ), 'NEGATIVE CONTROL: original capture misses current slot update' );
same( 'observations-match', $run()['status'], 'NEGATIVE CONTROL: identities alone cannot detect immutable content changes' );
check( Journal::matchesFence( $db, $contract, time() ), 'NEGATIVE CONTROL: old experimental fence still matches' );
$commit();
$conn->query( $restoreSlot );
installGraphSqlQuarantine( $testSocket, $testDatabase );

// Verify transactional visibility and rollback of the new global veto.
$conn->begin_transaction();
$conn->query( $changedSlot );
check( is_string( $global( $conn ) ), 'Current slot update quarantined' );
same( null, $global( $observer ), 'Independent connection sees old state during mutation' );
$conn->rollback();
same( 0, $pending( $observer ), 'Rollback clears new token with content mutation' );
$conn->query( $changedSlot );
$token = $global( $observer );
check( is_string( $token ) && strlen( $token ) === 32, 'Committed immutable change visible in journal' );
same( 'journal-not-stable', $run()['status'], 'Stored audit refuses clean report' );
check( !Journal::matchesFence( $db, $contract, time() ), 'Global token vetoes matching checkpoint' );
$commit();
same( 'full-audit-required', GraphRepairBatch::runCampaign()['status'], 'Targeted repair cannot remove quarantine' );
$conn->query( $restoreSlot );
check( $token !== $global( $observer ), 'Restoring bytes still records a new exceptional operation' );

// Only the disposable test knows the exact original bytes were restored.
// NEVER use this fixture cleanup to clear a real quarantine.
$clearFixture = static function () use ( $conn ): void {
	$conn->query( 'DELETE FROM wk_argument_graph_change WHERE wagc_namespace<>-1' );
};
$clearFixture();
$probe = static function ( string $label, string $sql, bool $expect = true )
	use ( $conn, $observer, $global, $pending ): void {
	$conn->begin_transaction();
	$conn->query( $sql );
	same( $expect, $global( $conn ) !== null, "$label: expected global marker" );
	same( null, $global( $observer ), "$label: no premature publication" );
	$conn->rollback();
	same( 0, $pending( $observer ), "$label: rollback leaves no dirty row" );
};
$probe( 'Current slot removal', "DELETE FROM slots WHERE slot_revision_id=$sourceId AND slot_role_id=$role" );
$probe( 'Revision timestamp rewrite', "UPDATE revision SET rev_timestamp='20010101000000' WHERE rev_id=$sourceId" );
$probe( 'Content metadata rewrite', "UPDATE content SET content_sha1='changed' WHERE content_id=$oldContent" );
$probe( 'Content removal', "DELETE FROM content WHERE content_id=$oldContent" );
$address = $conn->query( "SELECT content_address FROM content WHERE content_id=$oldContent" )->fetch_assoc()['content_address'];
check( preg_match( '/^tt:([0-9]+)$/D', $address, $match ) === 1, 'Local SQL blob fixture' );
$textId = (int)$match[1];
$probe( 'Text rewrite', "UPDATE text SET old_text='Different content' WHERE old_id=$textId" );
$probe( 'Text removal', "DELETE FROM text WHERE old_id=$textId" );
$probe( 'Restriction insertion', "INSERT INTO page_restrictions (pr_page,pr_type,pr_level,pr_cascade,pr_expiry)
	VALUES ($pageId,'edit','sysop',0,'infinity')" );

// Test the unusual reappearance of a missing current slot/revision.
// Isolate the insert's token from the original delete in the same rolled-
// back transaction; do not remove a real queue entry in production.
$conn->begin_transaction();
$conn->query( "DELETE FROM slots WHERE slot_revision_id=$sourceId AND slot_role_id=$role" );
$clearFixture();
$origin = (int)$slot['slot_origin'];
$conn->query( "INSERT INTO slots (slot_revision_id,slot_role_id,slot_content_id,slot_origin)
	VALUES ($sourceId,$role,$oldContent,$origin)" );
check( $global( $conn ) !== null, 'Current slot insertion quarantined' );
$conn->rollback();
same( 0, $pending( $observer ), 'Current slot delete/reinsert rollback' );

// Normal immutable revision insertion must remain a targeted capture,
// not a global event that would force whole-wiki rebuilding on every edit.
$new = Title::newFromText( 'WD quarantine normal edit' );
$save( $new, 'First ordinary content' );
$save( $new, 'Second ordinary content' );
same( null, $global( $observer ), 'Ordinary saves do not quarantine whole graph' );
check( $pending( $observer ) > 0, 'Ordinary saves still produce local dirty identities' );
$observer->close();
$conn->close();
echo "OK: $language MariaDB immutable content capture gap demonstrated, exceptional SQL quarantine, rollback, independent observer and ordinary save negative control\n";
