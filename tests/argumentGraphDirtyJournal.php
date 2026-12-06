<?php

/**
 * Disposable experiment: dirty-identity tokens, one-statement read gate,
 * and repair epoch. No production certification or runtime integration.
 */
if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Requires disposable MariaDB' );
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/argumentGraphSqlComplement.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

$db = GraphStore::database();
same( 'mysql', $db->getType(), 'MariaDB adapter' );
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . "/sql/mysql/argument-graph-$table.sql" );
}
Journal::initialize( $db );
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$commit();
$a = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$b = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$a->query( "INSERT INTO page (page_id,page_namespace,page_title,page_random,page_touched,page_latest,page_len,page_content_model)
	VALUES (1,0,'Fixture_A',0.1,'20010101000000',1,10,'wikitext'),
		(2,0,'Fixture_B',0.2,'20010101000000',2,10,'wikitext')" );
$a->query( "INSERT INTO revision (rev_id,rev_page,rev_comment_id,rev_actor,rev_timestamp,rev_deleted)
	VALUES (1,1,0,0,'20010101000000',0),(2,2,0,0,'20010101000000',0)" );
installGraphSqlComplement( $testSocket, $testDatabase, true );
$contract = hash( 'sha256', 'synthetic dirty journal experiment' );
$now = time();
$until = $now + 3600;
$publish = static function ( int $epoch ) use ( $db, $commit, $contract, $now, $until ): bool {
	// Same publication CAS as the old journal: the control generation now
	// changes on repair, not on source edits. Only the fixture supplies
	// synthetic validation; real validation is NOT implemented here.
	$result = Journal::checkpoint( $db, $epoch, $contract, $until, $now );
	$commit();
	return $result;
};
$gate = static function ( mysqli $c ) use ( $contract, $now ): bool {
	// One consistent statement; a generation match by itself is insufficient.
	// A future graph read must use the SAME primary snapshot as this check.
	$result = $c->query( "SELECT 1 FROM wk_argument_graph_change AS control
		WHERE control.wagc_namespace=-1 AND control.wagc_title='' AND control.wagc_page=0
		AND control.wagc_checkpoint=control.wagc_generation
		AND control.wagc_valid_until>$now AND control.wagc_contract='$contract'
		AND NOT EXISTS (SELECT 1 FROM wk_argument_graph_change AS pending WHERE pending.wagc_namespace<>-1)" );
	return $result->num_rows === 1;
};
$epoch = static fn ( mysqli $c ): int => (int)$c->query( "SELECT wagc_generation FROM wk_argument_graph_change
	WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" )->fetch_assoc()['wagc_generation'];
$token = static fn ( mysqli $c, int $id ): ?string => $c->query(
	"SELECT HEX(wagc_token) AS token FROM wk_argument_graph_change WHERE wagc_namespace=0 AND wagc_page=$id"
)->fetch_assoc()['token'] ?? null;
$touch = static function ( mysqli $c, int $id ): void {
	$c->query( "UPDATE page SET page_touched=IF(page_touched='20010101000000','20010102000000','20010101000000')
		WHERE page_id=$id" );
};
$ack = static function ( mysqli $c, int $id, string $observed ): bool {
	if ( !preg_match( '/^[0-9A-F]{32}$/D', $observed ) ) {
		throw new InvalidArgumentException( 'Invalid trial token' );
	}
	// Short repair publication: always lock control before the queue key.
	// In the real worker, successful graph repair must share this transaction.
	// Never acknowledge an identity using only its name, ID, or a resettable
	// per-row integer: a later delete/reinsert must have a different token.
	$c->query( "SELECT wagc_generation FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0 FOR UPDATE" );
	$c->query( "DELETE FROM wk_argument_graph_change WHERE wagc_namespace=0 AND wagc_page=$id
		AND wagc_token=UNHEX('$observed')" );
	if ( $c->affected_rows !== 1 ) {
		return false;
	}
	$c->query( "UPDATE wk_argument_graph_change SET wagc_generation=wagc_generation+1,
		wagc_checkpoint=NULL,wagc_valid_until=0,wagc_contract=NULL
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" );
	return true;
};
check( !$gate( $a ), 'No automatic certification' );
check( $publish( 1 ), 'Fixture validation checkpoint' );
check( $gate( $a ), 'Empty queue and matching checkpoint' );

$a->begin_transaction();
$touch( $a, 1 );
check( !$gate( $a ), 'Writer sees its own dirty row' );
check( $gate( $b ), 'Uncommitted source and dirty row invisible together' );
$a->rollback();
check( $gate( $a ) && $gate( $b ), 'Rollback preserves checkpoint and clears dirty row' );

// A reader with an explicit repeatable-read snapshot observes the old
// committed source and the old gate together, never a mixed pair.
$b->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
$b->begin_transaction();
check( $gate( $b ), 'Reader snapshot starts clean' );
$touch( $a, 1 );
check( !$gate( $a ), 'Committed dirty record vetoes existing checkpoint' );
same( 1, $epoch( $a ), 'Source write does not touch repair epoch' );
check( $gate( $b ), 'Old reader snapshot remains internally consistent' );
same( '20010101000000', $b->query( 'SELECT page_touched FROM page WHERE page_id=1' )->fetch_assoc()['page_touched'],
	'Old reader sees the matching old source' );
$b->commit();
check( !$gate( $b ), 'New snapshot detects dirty identity' );
check( !$publish( 1 ), 'Checkpoint cannot publish with pending changes' );

$first = $token( $a, 1 );
check( is_string( $first ), 'First observed token' );
$touch( $a, 1 );
$second = $token( $a, 1 );
check( $first !== $second, 'Second edit replaces token for same identity' );
$a->begin_transaction();
check( !$ack( $a, 1, $first ), 'Delayed repair cannot remove newer change' );
$a->commit();
same( $second, $token( $a, 1 ), 'New token retained' );
$a->begin_transaction();
check( $ack( $a, 1, $second ), 'Exact token can be acknowledged in fixture repair' );
$a->rollback();
same( $second, $token( $a, 1 ), 'Repair rollback retains token' );
same( 1, $epoch( $a ), 'Repair rollback preserves epoch' );
$a->begin_transaction();
check( $ack( $a, 1, $second ), 'Fixture repair commits' );
$a->commit();
same( null, $token( $a, 1 ), 'Acknowledged identity removed' );
same( 2, $epoch( $a ), 'Only repair advances epoch' );
check( !$gate( $a ), 'Drained queue alone cannot authorize a read' );
check( !$publish( 1 ), 'Older validation cannot publish after repair' );
check( $publish( 2 ), 'Fixture revalidation checkpoint' );
check( $gate( $a ), 'Current validation authorizes fixture snapshot' );

// ABA regression: an identity is removed and then recreated. A token held
// by an earlier worker must not be valid for the newly inserted row.
$touch( $a, 1 );
$third = $token( $a, 1 );
check( $third !== $second, 'Reinserted identity has fresh token' );
$a->begin_transaction();
check( !$ack( $a, 1, $second ), 'No ABA acknowledgement after deletion/reinsertion' );
$a->commit();

// Distinct pages can now be modified concurrently without taking the same
// control lock. Use an actual held transaction and two independent clients.
$a->begin_transaction();
$touch( $a, 1 );
$b->query( 'SET SESSION innodb_lock_wait_timeout=5' );
$b->begin_transaction();
$b->query( "UPDATE page SET page_touched='20010103000000' WHERE page_id=2", MYSQLI_ASYNC );
$read = [ $b ];
$error = $reject = [];
$ready = mysqli_poll( $read, $error, $reject, 1, 0 );
$a->commit();
if ( $ready === 0 ) {
	$read = [ $b ];
	$error = $reject = [];
	mysqli_poll( $read, $error, $reject, 5, 0 );
}
check( $b->reap_async_query() === true, 'Both independent statements succeed' );
$b->commit();
same( 1, $ready, 'Second independent write ready before first commit' );
check( $token( $a, 1 ) !== null && $token( $a, 2 ) !== null, 'Both dirty identities survive' );
same( 2, $epoch( $a ), 'No global generation write by distinct source changes' );
check( !$gate( $a ), 'Pending changes still veto read gate' );

// A fixture-only reconciliation of synthetic rows. Unlike production
// this does not prove any parser input; it lets us isolate the sequence
// in which a later revision mutation observes a previously moved page.
$drainFixture = static function () use ( $db, $commit ): void {
	$entries = Journal::pending( $db );
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $entries ): void {
		foreach ( $entries as $entry ) {
			check( Journal::acknowledge( $db, $entry ), 'Fixture exact-token acknowledgement' );
		}
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
$drainFixture();
check( $publish( $epoch( $a ) ), 'Synthetic baseline before rename race' );

// Establish the revision trigger independently before introducing the
// stale snapshot. A fresh third connection distinguishes a failed
// capture from an unexpectedly retained observer snapshot.
$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
$observer->autocommit( true );
$revisionState = static function ( mysqli $c ): ?array {
	$row = $c->query( 'SELECT rev_id,rev_page,rev_deleted FROM revision WHERE rev_id=1' )->fetch_assoc();
	return $row === null ? null : array_map( 'intval', $row );
};
$dirtyRows = static fn ( mysqli $c ): array => $c->query(
	'SELECT wagc_namespace,wagc_title,wagc_page,HEX(wagc_token) AS token
	FROM wk_argument_graph_change WHERE wagc_namespace<>-1 ORDER BY wagc_namespace,wagc_title,wagc_page'
)->fetch_all( MYSQLI_ASSOC );
same( [ 'rev_id' => 1, 'rev_page' => 1, 'rev_deleted' => 0 ], $revisionState( $observer ),
	'Actual revision fixture exists with explicit public metadata' );
check( $gate( $observer ), 'Fresh observer sees the baseline' );
$b->begin_transaction();
$b->query( 'UPDATE revision SET rev_deleted=2 WHERE rev_id=1 AND rev_page=1 AND rev_deleted=0' );
same( 1, $b->affected_rows, 'Ordinary revision visibility probe changed one actual row' );
echo json_encode( [
	'experiment' => 'revision-visibility-before-rename',
	'writer_revision' => $revisionState( $b ), 'writer_pending' => $dirtyRows( $b ),
	'observer_revision' => $revisionState( $observer ), 'observer_pending' => $dirtyRows( $observer ),
], JSON_THROW_ON_ERROR ) . "\n";
check( !$gate( $b ) && $gate( $observer ), 'Ordinary revision trigger is transactional before rename' );
$b->rollback();
same( 0, $revisionState( $observer )['rev_deleted'], 'Probe rollback restores revision visibility' );
same( [], $dirtyRows( $observer ), 'Probe rollback restores empty journal' );
check( $gate( $observer ), 'Probe rollback preserves checkpoint' );
$pageName = static fn ( mysqli $c ): string => $c->query(
	'SELECT page_title FROM page WHERE page_id=1'
)->fetch_assoc()['page_title'];
$b->begin_transaction();
same( 'Fixture_A', $pageName( $b ), 'Revision writer starts old repeatable-read snapshot' );
$a->query( "UPDATE page SET page_title='Fixture_A_renamed' WHERE page_id=1" );
same( 'Fixture_A_renamed', $pageName( $a ), 'Rename commits on independent connection' );
same( 'Fixture_A', $pageName( $b ), 'Old snapshot still sees original page title' );
$moveTokens = Journal::pending( $db );
$commit();
same( [ 'Fixture_A', 'Fixture_A_renamed' ], array_column( $moveTokens, 'title' ),
	'Page trigger captures both exact titles' );
same( [ 1, 1 ], array_column( $moveTokens, 'page' ), 'Both move entries preserve stable page ID' );

// Represent the graph AFTER the move has been reconciled. The two
// synthetic parents retain the current title and ID in different
// observations. A name-only missing observation is a conservative
// scope probe, not a claim that the stored projection is authoritative.
$state = [
	'wagp_revision' => 2, 'wagp_touched' => '20010101000000',
	'wagp_fingerprint' => str_repeat( 'a', 64 ), 'wagp_kind' => 2,
	'wagp_language' => 'en', 'wagp_status' => 'candidate',
	'wagp_format' => ArgumentMapProjection::DATA_KEY, 'wagp_valid_until' => $until,
	'wagp_edges_hash' => hash( 'sha256', '[]' ),
];
$db->insert( GraphStore::PAGES, [
	$state + [ 'wagp_page' => 2, 'wagp_title' => 'Fixture_B', 'wagp_dependencies' => '[]' ],
	$state + [ 'wagp_page' => 3, 'wagp_title' => 'Fixture_Dependency', 'wagp_dependencies' => json_encode( [ [
		'namespace' => NS_MAIN, 'title' => 'Fixture_A_renamed', 'page' => 0,
		'revision' => 0, 'fingerprint' => 'missing',
	] ], JSON_THROW_ON_ERROR ) ],
], __METHOD__ );
$db->insert( GraphStore::EDGES, [
	'wage_parent' => 2, 'wage_type' => RelationRows::JUSTIFICATION, 'wage_position' => 1,
	'wage_target_raw' => 'Fixture_A_renamed', 'wage_target_title' => 'Fixture_A_renamed',
	'wage_target_page' => 1, 'wage_target_revision' => 1, 'wage_child' => 1,
	'wage_resolution' => 'argument', 'wage_trace' => null,
], __METHOD__ );
$commit();
$drainFixture();
check( $publish( $epoch( $a ) ), 'Fixture move already reconciled and baseline republished' );
check( $gate( $a ), 'No remaining rename token to help the later revision capture' );

// The old transaction now updates the real revision table. Its trigger
// may observe an old title or a current title (server read semantics).
// The stable page ID must be sufficient in EITHER case. A conservative
// global marker would also be safe, but is unnecessary for this fixture.
// Capture the SQL error immediately, before any observer query resets
// mysqli's diagnostics. MW can disable mysqli's strict reporting.
$updateVisibility = static function ( mysqli $c ): array {
	try {
		$ok = $c->query( 'UPDATE revision SET rev_deleted=2 WHERE rev_id=1 AND rev_page=1 AND rev_deleted=0' );
		return [
			'ok' => $ok === true, 'affected_rows' => $c->affected_rows,
			'errno' => $c->errno, 'sqlstate' => $c->sqlstate, 'error' => $c->error,
		];
	} catch ( mysqli_sql_exception $e ) {
		return [
			'ok' => false, 'affected_rows' => -1, 'errno' => (int)$e->getCode(),
			'sqlstate' => $e->getSqlState(), 'error' => $e->getMessage(),
		];
	}
};
$attempt = $updateVisibility( $b );
echo json_encode( [
	'experiment' => 'late-revision-sql-attempt', 'sql' => $attempt,
], JSON_THROW_ON_ERROR ) . "\n";
$retried = false;
if ( !$attempt['ok'] ) {
	// Only recognized transient engine conflicts are a legitimate
	// alternative to a successful stale-snapshot statement. An unknown
	// SQL failure, a no-op, or a committed uncaptured mutation is NOT.
	// 1020: record changed since read; 1205: lock wait; 1213: deadlock.
	check( in_array( $attempt['errno'], [ 1020, 1205, 1213 ], true ),
		'Unexpected late revision SQL failure: ' . json_encode( $attempt, JSON_THROW_ON_ERROR ) );
	same( 0, $revisionState( $observer )['rev_deleted'], 'Rejected mutation did not change committed revision' );
	same( [], $dirtyRows( $observer ), 'Rejected mutation did not commit dirty entries' );
	check( $gate( $observer ), 'Unchanged committed state retains its baseline' );
	check( $b->rollback(), 'Discard conflicting transaction completely' );
	same( 0, $revisionState( $b )['rev_deleted'], 'Rollback leaves revision unchanged' );
	same( [], $dirtyRows( $b ), 'Rollback leaves no pending token' );
	check( $gate( $b ), 'Rollback leaves internally consistent baseline' );

	// Retry the whole operation in a fresh transaction. This is a
	// fixture, not a production retry mechanism or an availability
	// claim: record the first conflict so it can be investigated.
	$b->begin_transaction();
	same( 'Fixture_A_renamed', $pageName( $b ), 'Retry starts with current title' );
	$attempt = $updateVisibility( $b );
	$retried = true;
	echo json_encode( [
		'experiment' => 'late-revision-sql-retry', 'sql' => $attempt,
	], JSON_THROW_ON_ERROR ) . "\n";
}
check( $attempt['ok'], 'Revision update must ultimately succeed: ' . json_encode( $attempt, JSON_THROW_ON_ERROR ) );
same( 1, $attempt['affected_rows'], 'Late revision mutation actually changes one current revision' );
echo json_encode( [
	'experiment' => 'late-revision-before-commit', 'affected_rows' => $attempt['affected_rows'],
	'retried' => $retried,
	'writer_revision' => $revisionState( $b ), 'writer_pending' => $dirtyRows( $b ),
	'writer_gate' => $gate( $b ), 'observer_revision' => $revisionState( $observer ),
	'observer_pending' => $dirtyRows( $observer ), 'observer_gate' => $gate( $observer ),
], JSON_THROW_ON_ERROR ) . "\n";
same( 2, $revisionState( $b )['rev_deleted'], 'Writer sees changed metadata' );
check( !$gate( $b ), 'Writer sees its own revision dirty token' );
check( $gate( $a ) && $gate( $observer ), 'Uncommitted revision mutation still invisible' );
$b->commit();
echo json_encode( [
	'experiment' => 'late-revision-after-commit',
	'observer_revision' => $revisionState( $observer ), 'observer_pending' => $dirtyRows( $observer ),
	'observer_gate' => $gate( $observer ), 'original_observer_gate' => $gate( $a ),
	'original_observer_pending' => $dirtyRows( $a ),
], JSON_THROW_ON_ERROR ) . "\n";
same( 2, $revisionState( $observer )['rev_deleted'], 'Independent observer sees actual committed revision change' );
check( !$gate( $observer ), 'Late revision mutation closes newly published baseline for fresh observer' );
check( !$gate( $a ), 'Late revision mutation closes newly published baseline for original observer' );
$entries = Journal::pending( $db );
same( 1, count( $entries ), 'One late revision token, not old move tokens' );
same( 1, $entries[0]['page'], 'Late capture retains stable page ID' );
check( in_array( $entries[0]['title'], [ 'Fixture_A', 'Fixture_A_renamed' ], true ),
	'Captured title belongs to old or current snapshot' );
$plan = GraphRepairScope::plan( $db, $entries );
same( 'targeted', $plan['mode'], 'Late revision mutation remains local' );
same( [ 1, 2, 3 ], array_keys( $plan['sources'] ), 'Stable ID recovers current title, parent and name-only dependency' );
same( [ 'transclusion' ], $plan['sources'][3], 'Current name recovered even for dependency without observed ID' );
$commit();
echo json_encode( [
	'experiment' => 'rename-before-late-revision',
	'captured_title' => $entries[0]['title'],
	'stale_title_observed' => $entries[0]['title'] === 'Fixture_A',
	'retried_after_sql_conflict' => $retried,
	'planned_sources' => array_keys( $plan['sources'] ),
], JSON_THROW_ON_ERROR ) . "\n";

// Independently force a stale-name token, even on a server that happens
// to use a current read inside the trigger. This is the planner's
// required input contract and avoids relying on optimizer/isolation
// details for the regression coverage.
$forced = $entries;
$forced[0]['title'] = 'Fixture_A';
$plan = GraphRepairScope::plan( $db, $forced );
same( [ 1, 2, 3 ], array_keys( $plan['sources'] ), 'Explicit stale name cannot lose current-name dependents' );
$commit();
$drainFixture();
check( $publish( $epoch( $a ) ), 'Fixture baseline before revision delete rollback' );
$b->begin_transaction();
$b->query( 'DELETE FROM revision WHERE rev_id=1' );
check( !$gate( $b ) && $gate( $a ), 'Revision delete token is transactional' );
$b->rollback();
check( $gate( $a ) && $gate( $b ), 'Revision delete rollback preserves baseline' );
same( 1, (int)$a->query( 'SELECT COUNT(*) AS n FROM revision WHERE rev_id=1' )->fetch_assoc()['n'],
	'Rolled-back deletion retains actual revision' );
$observer->close();
$a->close();
$b->close();
echo "OK: dirty identity tokens, atomic veto, snapshot consistency, stale repair rejection, rollback, ABA, publication CAS, independent source writes and late revision after rename\n";
