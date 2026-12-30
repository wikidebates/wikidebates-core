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
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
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
$inspectCapture = static function () use ( $db, $commit ): array {
	$commit();
	$result = GraphSqlCapture::inspect( $db );
	$commit();
	same( false, $result['capture_certified'], 'Metadata is never capture certification' );
	return $result;
};
$absent = $inspectCapture();
same( 'metadata-different', $absent['status'], 'Uninstalled capture cannot match' );
same( 21, $absent['expected_triggers'], 'Five complement and sixteen quarantine triggers' );
same( 21, count( $absent['missing_triggers'] ), 'Every absent trigger identified' );
same( [], $absent['missing_or_non_innodb_tables'], 'Disposable graph and covered core tables use InnoDB' );
installGraphSqlComplement( $testSocket, $testDatabase, true );
$partial = $inspectCapture();
same( 5, $partial['matched_triggers'], 'Original five trigger bodies match exactly' );
same( 16, count( $partial['missing_triggers'] ), 'Exceptional capture not yet installed' );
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
$complete = $inspectCapture();
same( 'metadata-match', $complete['status'], 'Complete experimental definitions match actual MariaDB metadata' );
same( 21, $complete['matched_triggers'], 'All expected bodies, timings and tables observed' );
same( $complete, $inspectCapture(), 'Repeat metadata observation stable' );

// Same trigger name and timing but ineffective body is not enough.
// Use a trigger with no other trigger on the same event to preserve
// ordering when recreating the original in this disposable fixture.
$name = 'wd_graph_lab_page_insert';
check( $conn->query( "DROP TRIGGER $name" ) === true, 'Remove one expected trigger' );
$missing = $inspectCapture();
same( [ $name ], $missing['missing_triggers'], 'Dropped trigger identified' );
check( $conn->query( "CREATE TRIGGER $name AFTER INSERT ON page FOR EACH ROW BEGIN SET @wd_capture_fixture=1; END" ) === true,
	'Install deliberately wrong body under expected name' );
$wrong = $inspectCapture();
same( 'metadata-different', $wrong['status'], 'Name match alone insufficient' );
same( [ $name ], $wrong['different_triggers'], 'Altered body detected' );
same( [], $wrong['missing_triggers'], 'Changed trigger is present' );
check( $wrong['metadata_sha256'] !== $complete['metadata_sha256'], 'Metadata digest detects changed body' );
check( $conn->query( "DROP TRIGGER $name" ) === true, 'Remove wrong body' );
check( $conn->query( GraphSqlCapture::statement( $name, GraphSqlCapture::expected()[$name] ) ) === true,
	'Restore exact experimental definition' );
same( 'metadata-match', $inspectCapture()['status'], 'Restored exact body matches' );
check( $conn->query( 'CREATE TRIGGER wd_capture_fixture_extra AFTER INSERT ON page FOR EACH ROW SET @wd_capture_fixture=2' ) === true,
	'Add unrelated visible trigger to covered table' );
$extra = $inspectCapture();
same( 'metadata-different', $extra['status'], 'Unknown trigger cannot be silently ignored' );
same( 1, $extra['unexpected_visible_triggers'], 'Additional trigger counted' );
check( $conn->query( 'DROP TRIGGER wd_capture_fixture_extra' ) === true, 'Remove extra trigger' );
$restored = $inspectCapture();
same( 'metadata-match', $restored['status'], 'Expected definitions restored' );
echo json_encode( [
	'experiment' => 'capture-metadata', 'language' => $language,
	'expected' => $restored['expected_triggers'], 'matched' => $restored['matched_triggers'],
	'capture_certified' => false,
], JSON_THROW_ON_ERROR ) . "\n";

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
$probe( 'Revision timestamp rewrite', "UPDATE revision SET rev_timestamp='20010101000000' WHERE rev_id=$sourceId", false );
$probe( 'Content metadata rewrite', "UPDATE content SET content_sha1='changed' WHERE content_id=$oldContent" );
$probe( 'Content removal', "DELETE FROM content WHERE content_id=$oldContent" );
$address = $conn->query( "SELECT content_address FROM content WHERE content_id=$oldContent" )->fetch_assoc()['content_address'];
check( preg_match( '/^tt:([0-9]+)$/D', $address, $match ) === 1, 'Local SQL blob fixture' );
$textId = (int)$match[1];
$probe( 'Text rewrite', "UPDATE text SET old_text='Different content' WHERE old_id=$textId" );
$probe( 'Text removal', "DELETE FROM text WHERE old_id=$textId" );
$probe( 'Revision length corruption', "UPDATE revision SET rev_len=12345678 WHERE rev_id=$sourceId" );
$restriction = "INSERT INTO page_restrictions (pr_page,pr_type,pr_level,pr_cascade,pr_expiry)";
$probe( 'Unknown read restriction', "$restriction VALUES ($pageId,'read','sysop',0,'infinity')" );
$conn->begin_transaction();
$conn->query( "$restriction VALUES ($pageId,'edit','sysop',0,'infinity')" );
$conn->query( "UPDATE page_restrictions SET pr_type='move' WHERE pr_page=$pageId AND pr_type='edit'" );
$conn->query( "DELETE FROM page_restrictions WHERE pr_page=$pageId AND pr_type='move'" );
same( 0, $pending( $conn ), 'Editing protections never dirty the graph' );
$conn->query( "$restriction VALUES ($pageId,'edit','sysop',0,'infinity')" );
$conn->query( "UPDATE page_restrictions SET pr_type='read' WHERE pr_page=$pageId AND pr_type='edit'" );
check( $global( $conn ) !== null, 'Changing to an unknown restriction still quarantines' );
$conn->rollback();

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
$first = $save( $new, 'First ordinary content' );
$second = $save( $new, 'Second ordinary content' );
same( null, $global( $observer ), 'Ordinary saves do not quarantine whole graph' );
check( $pending( $observer ) > 0, 'Ordinary saves still produce local dirty identities' );
$history = $first->getId();
$current = $second->getId();
$historyPage = $first->getPageId();
$historySlot = $conn->query( "SELECT * FROM slots WHERE slot_revision_id=$history AND slot_role_id=$role" )->fetch_assoc();
check( $historySlot !== null, 'Real historical main slot' );
$historyContent = (int)$historySlot['slot_content_id'];
check( $historyContent !== $otherContent, 'Distinct historical and replacement content' );
$clearFixture();
$probe( 'Historical immutable slot update', "UPDATE slots SET slot_content_id=$otherContent
	WHERE slot_revision_id=$history AND slot_role_id=$role" );
$probe( 'Historical immutable slot deletion', "DELETE FROM slots WHERE slot_revision_id=$history AND slot_role_id=$role" );
$probe( 'Historical immutable revision metadata update', "UPDATE revision SET rev_timestamp='20010101000000' WHERE rev_id=$history", false );

// Old repeatable-read writer observes a historical revision. A different
// connection publishes that revision and clears the fixture's dirty
// queue before the writer changes a slot. The pointer change is raw SQL
// in this disposable fixture, not an actual wiki restore or certification.
// A slot update must not rely on the old page_latest. An extra slot
// insertion must use a current locking observation of the published page.
$conn->query( "INSERT INTO slot_roles (role_name) VALUES ('wd-quarantine-extra')" );
$extraRole = $conn->insert_id;
$latest = static fn ( mysqli $c ): int => (int)$c->query(
	"SELECT page_latest FROM page WHERE page_id=$historyPage"
)->fetch_assoc()['page_latest'];
$storedSlot = static fn ( mysqli $c, int $slotRole ): ?int =>
	( $row = $c->query( "SELECT slot_content_id FROM slots WHERE slot_revision_id=$history AND slot_role_id=$slotRole" )
		->fetch_assoc() ) ? (int)$row['slot_content_id'] : null;
$actor = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$attempt = static function ( mysqli $c, string $sql ): array {
	try {
		$ok = $c->query( $sql );
		return [ 'ok' => $ok === true, 'affected' => $c->affected_rows, 'errno' => $c->errno ];
	} catch ( mysqli_sql_exception $e ) {
		return [ 'ok' => false, 'affected' => -1, 'errno' => (int)$e->getCode() ];
	}
};
$results = [];
foreach ( [ 'OFF', 'ON' ] as $isolation ) {
	foreach ( [
		'update' => [ $role, $historyContent, "UPDATE slots SET slot_content_id=$otherContent
			WHERE slot_revision_id=$history AND slot_role_id=$role" ],
		'insert' => [ $extraRole, null, "INSERT INTO slots (slot_revision_id,slot_role_id,slot_content_id,slot_origin)
			VALUES ($history,$extraRole,$otherContent,$history)" ],
	] as $operation => [ $slotRole, $before, $sql ] ) {
		same( $current, $latest( $observer ), 'Fresh baseline has historical revision' );
		same( $before, $storedSlot( $observer, $slotRole ), 'Original slot state' );
		$clearFixture();
		$writer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
		$writer->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		$writer->query( "SET SESSION innodb_snapshot_isolation=$isolation" );
		$writer->query( 'SET SESSION innodb_lock_wait_timeout=5' );
		$writer->begin_transaction();
		same( $current, $latest( $writer ), 'Writer establishes old snapshot' );
		$actor->query( "UPDATE page SET page_latest=$history WHERE page_id=$historyPage" );
		same( $history, $latest( $observer ), 'Independent publication committed' );
		same( $current, $latest( $writer ), 'Old snapshot still sees historical revision' );
		check( $pending( $observer ) > 0, 'Publication captured' );
		$clearFixture();
		same( 0, $pending( $observer ), 'Fixture simulates completed publication repair' );
		$firstAttempt = $attempt( $writer, $sql );
		$retried = false;
		if ( !$firstAttempt['ok'] ) {
			check( in_array( $firstAttempt['errno'], [ 1020, 1205, 1213 ], true ),
				'Unexpected exceptional SQL failure: ' . json_encode( $firstAttempt, JSON_THROW_ON_ERROR ) );
			same( $before, $storedSlot( $observer, $slotRole ), 'Rejected mutation did not commit' );
			same( 0, $pending( $observer ), 'Rejected mutation did not commit journal entries' );
			$writer->rollback();
			$writer->begin_transaction();
			same( $history, $latest( $writer ), 'Retry starts with current pointer' );
			$result = $attempt( $writer, $sql );
			$retried = true;
		} else {
			$result = $firstAttempt;
		}
		check( $result['ok'] && $result['affected'] === 1,
			'Expected one actual slot mutation: ' . json_encode( $result, JSON_THROW_ON_ERROR ) );
		check( $global( $writer ) !== null, 'Originating slot transaction records quarantine' );
		same( $before, $storedSlot( $observer, $slotRole ), 'Uncommitted content still invisible' );
		same( null, $global( $observer ), 'Uncommitted quarantine still invisible' );
		$writer->commit();
		same( $otherContent, $storedSlot( $observer, $slotRole ), 'Actual slot mutation committed' );
		check( $global( $observer ) !== null, 'Late immutable slot mutation closes fresh observer gate' );
		$writer->close();
		$results[] = [
			'snapshot_isolation' => $isolation, 'operation' => $operation,
			'first_errno' => $firstAttempt['errno'], 'retried' => $retried, 'captured' => true,
		];
		if ( $operation === 'update' ) {
			$conn->query( "UPDATE slots SET slot_content_id=$historyContent
				WHERE slot_revision_id=$history AND slot_role_id=$role" );
		} else {
			$conn->query( "DELETE FROM slots WHERE slot_revision_id=$history AND slot_role_id=$extraRole" );
		}
		$conn->query( "UPDATE page SET page_latest=$current WHERE page_id=$historyPage" );
		$clearFixture();
	}
}
$actor->close();

// Page-first append lock order used by ordinary MW revision insertion:
// while A holds its source page and uncommitted revision/slot rows,
// see whether a second distinct page can complete all four statements.
// Use real public fixture page IDs and existing immutable content,
// without invoking hooks or publishing this synthetic data outside
// the disposable database. Both transactions will be rolled back.
$appendTrials = [];
foreach ( [ 'OFF', 'ON' ] as $isolation ) {
	$clearFixture();
	$writers = [
		new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ),
		new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ),
	];
	foreach ( $writers as $writer ) {
		$writer->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		$writer->query( "SET SESSION innodb_snapshot_isolation=$isolation" );
		$writer->query( 'SET SESSION innodb_lock_wait_timeout=5' );
	}
	$rev = (int)$observer->query( 'SELECT MAX(rev_id) AS n FROM revision' )->fetch_assoc()['n'] + 1000;
	$append = static fn ( int $page, int $revision, int $content ): array => [
		'page-lock' => "SELECT page_latest FROM page WHERE page_id=$page FOR UPDATE",
		'revision' => "INSERT INTO revision (rev_id,rev_page,rev_comment_id,rev_actor,rev_timestamp,rev_deleted)
			VALUES ($revision,$page,0,0,'20030101000000',0)",
		'slot' => "INSERT INTO slots (slot_revision_id,slot_role_id,slot_content_id,slot_origin)
			VALUES ($revision,$role,$content,$revision)",
		'publication' => "UPDATE page SET page_latest=$revision WHERE page_id=$page",
	];
	[ $a, $b ] = $writers;
	$a->begin_transaction();
	foreach ( $append( $pageId, $rev, $oldContent ) as $sql ) {
		check( $a->query( $sql ) !== false, 'First distinct-page append step' );
	}
	check( $global( $a ) === null && $pending( $a ) === 1, 'Ordinary append captures one identity, no quarantine' );
	same( 0, $pending( $observer ), 'First uncommitted append is invisible' );
	$b->begin_transaction();
	$blockedAt = null;
	$aHeld = true;
	foreach ( $append( $historyPage, $rev + 1, $historyContent ) as $step => $sql ) {
		check( $b->query( $sql, MYSQLI_ASYNC ) === true, 'Launch second distinct-page append step' );
		$read = [ $b ];
		$error = $reject = [];
		$ready = mysqli_poll( $read, $error, $reject, 1, 0 );
		check( $ready !== false, 'Poll second append step' );
		if ( $ready === 0 && $aHeld ) {
			$blockedAt = $step;
			$a->rollback();
			$aHeld = false;
			$read = [ $b ];
			$error = $reject = [];
			same( 1, mysqli_poll( $read, $error, $reject, 5, 0 ), 'Second append resumes after first rollback' );
		}
		check( $b->reap_async_query() !== false, 'Second distinct-page append SQL succeeded: ' . $step );
	}
	check( $global( $b ) === null && $pending( $b ) === 1, 'Second ordinary append captures one identity, no quarantine' );
	same( 0, $pending( $observer ), 'Neither uncommitted append published journal entries' );
	$b->rollback();
	if ( $aHeld ) {
		$a->rollback();
	}
	same( 0, $pending( $observer ), 'Both append rollbacks clear tokens' );
	same( 0, (int)$observer->query( "SELECT COUNT(*) AS n FROM revision WHERE rev_id IN ($rev," .
		( $rev + 1 ) . ')' )->fetch_assoc()['n'], 'Both synthetic revisions rolled back' );
	same( 0, (int)$observer->query( "SELECT COUNT(*) AS n FROM slots WHERE slot_revision_id IN ($rev," .
		( $rev + 1 ) . ')' )->fetch_assoc()['n'], 'Both synthetic slots rolled back' );
	$a->close();
	$b->close();
	$appendTrials[] = [
		'snapshot_isolation' => $isolation, 'second_completed_while_first_held' => $blockedAt === null,
		'first_blocked_step' => $blockedAt, 'no_global_quarantine' => true,
	];
}
echo json_encode( [
	'experiment' => 'distinct-page-append-lock-order', 'language' => $language,
	'results' => $appendTrials, 'coverage_certified' => false,
], JSON_THROW_ON_ERROR ) . "\n";
echo json_encode( [
	'experiment' => 'late-immutable-slot-capture', 'language' => $language,
	'results' => $results, 'coverage_certified' => false,
], JSON_THROW_ON_ERROR ) . "\n";
$observer->close();
$conn->close();
echo "OK: $language MariaDB immutable content capture gap demonstrated, exceptional SQL quarantine, rollback, independent observer and ordinary save negative control\n";
