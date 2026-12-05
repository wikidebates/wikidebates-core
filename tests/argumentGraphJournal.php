<?php

/** Transaction and concurrent-observer tests on the disposable MW database only. */
require __DIR__ . '/mediawikiEnvironment.php';
require_once __DIR__ . '/argumentGraphCentralJournal.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCentralJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/argument-graph-change.sql' );
$commit = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$contract = hash( 'sha256', 'synthetic graph contract' );
$now = time();
$observe = static fn (): ?array => Journal::observe( $db );
$matches = static fn (): bool => Journal::matchesCheckpoint( $observe(), $contract, $now );
$checkpoint = static fn ( int $generation ): bool => Journal::checkpoint( $db, $generation, $contract, $now + 3600, $now );
$atomic = static function ( callable $write ) use ( $db, $commit ) {
	$result = $db->doAtomicSection( __METHOD__, $write, IDatabase::ATOMIC_CANCELABLE );
	$commit();
	return $result;
};
same( null, $observe(), 'No implicit publication' );
Journal::initialize( $db );
$commit();
$start = $observe();
same( 1, $start['generation'], 'Initial generation' );
check( !$matches(), 'Unvalidated initial generation cannot match' );
check( $checkpoint( 1 ), 'Synthetic validation checkpoint recorded' );
$commit();
check( $matches(), 'Recorded checkpoint matches' );
check( !Journal::matchesCheckpoint( $observe(), $contract, $now + 3600 ), 'Expiry is exclusive' );
check( !Journal::matchesCheckpoint( $observe(), hash( 'sha256', 'changed contract' ), $now ), 'Contract change invalidates fence' );
Journal::initialize( $db );
$commit();
check( $matches(), 'Initialization cannot reset a published row' );
$commit();

$identity = static fn ( int $id, string $title, int $namespace = NS_MAIN ): array =>
	[ 'namespace' => $namespace, 'title' => $title, 'page' => $id ];
$old = $identity( 10001, 'WD_old' );
$new = $identity( 10001, 'WD_new' );
$replacement = $identity( 10002, 'WD_old' );
$saveRow = [
	'page_id' => 10001, 'page_namespace' => NS_MAIN, 'page_title' => $old['title'],
	'page_is_redirect' => 0, 'page_random' => 0.1, 'page_touched' => gmdate( 'YmdHis', $now ),
	'page_latest' => 1, 'page_len' => 100, 'page_content_model' => 'wikitext',
];
$observer = null;
if ( $db->getType() === 'mysql' ) {
	// The shared harness already verifies the socket and creates a randomly
	// named disposable database. Read via an independent autocommit connection.
	$observer = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$observer->autocommit( true );
}
$independent = static function () use ( $observer, $db ): ?array {
	if ( $observer === null ) {
		return null;
	}
	$table = $db->tableName( Journal::TABLE );
	$row = $observer->query( "SELECT wagc_generation, wagc_checkpoint FROM $table WHERE wagc_namespace=-1" )->fetch_assoc();
	return [ (int)$row['wagc_generation'], $row['wagc_checkpoint'] === null ? null : (int)$row['wagc_checkpoint'] ];
};

// Roll back the actual source mutation and its journal record together.
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
$db->insert( 'page', $saveRow, __METHOD__ );
same( 2, Journal::record( $db, [ $old ] ), 'Uncommitted mutation invalidates within transaction' );
check( !$matches(), 'Writer sees invalidation before commit' );
if ( $observer !== null ) {
	same( [ 1, 1 ], $independent(), 'Uncommitted invalidation not visible to other connection' );
	same( 0, (int)$observer->query( 'SELECT COUNT(*) AS n FROM page WHERE page_id=10001' )->fetch_assoc()['n'],
		'Uncommitted source not visible either' );
}
$db->cancelAtomic( __METHOD__ );
$commit();
check( $matches(), 'Rollback restores previous checkpoint' );
same( [], Journal::pending( $db ), 'Rolled-back mutation leaves no dirty row' );
$commit();

// A committed edit and durable invalidation become visible together.
same( 2, $atomic( static function () use ( $db, $saveRow, $old ): int {
	$db->insert( 'page', $saveRow, __METHOD__ );
	return Journal::record( $db, [ $old ] );
} ), 'Committed new page recorded' );
check( !$matches(), 'Committed source change prevents using old checkpoint' );
if ( $observer !== null ) {
	same( [ 2, null ], $independent(), 'Other connection sees committed invalidation' );
	same( 1, (int)$observer->query( 'SELECT COUNT(*) AS n FROM page WHERE page_id=10001' )->fetch_assoc()['n'],
		'Other connection sees source and invalidation together' );
}
same( false, $checkpoint( 2 ), 'Pending changes block checkpoint' );
$commit();
$entry = Journal::pending( $db )[0];
$commit();
same( 3, $atomic( static function () use ( $db, $old ): int {
	$db->update( 'page', [ 'page_latest' => 2 ], [ 'page_id' => $old['page'] ], __METHOD__ );
	return Journal::record( $db, [ $old, $old ] );
} ), 'Repeated edits coalesce but advance generation' );
same( false, $atomic( static fn (): bool => Journal::acknowledge( $db, $entry ) ), 'Late acknowledgement must not erase a newer edit' );
$entry = Journal::pending( $db )[0];
same( 3, $entry['generation'], 'Latest change retained' );
$commit();
same( true, $atomic( static fn (): bool => Journal::acknowledge( $db, $entry ) ), 'Synthetic successful reconciliation acknowledged' );
same( [], Journal::pending( $db ), 'Queue drained' );
same( false, $checkpoint( 2 ), 'Stale validation generation cannot publish after queue drains' );
$commit();
same( true, $checkpoint( 3 ), 'Current validation generation can checkpoint' );
$commit();

// A move and subsequent title reuse must retain both page identities.
same( 4, $atomic( static function () use ( $db, $old, $new ): int {
	$db->update( 'page', [ 'page_title' => $new['title'] ], [ 'page_id' => $old['page'] ], __METHOD__ );
	return Journal::record( $db, [ $old, $new ] );
} ), 'Both move names recorded' );
same( 5, $atomic( static function () use ( $db, $replacement, $saveRow ): int {
	$db->insert( 'page', array_replace( $saveRow, [ 'page_id' => $replacement['page'] ] ), __METHOD__ );
	return Journal::record( $db, [ $replacement ] );
} ), 'Title reuse recorded separately' );
$pending = Journal::pending( $db );
same( [ 10001, 10001, 10002 ], array_column( $pending, 'page' ), 'Old and new title identities preserved' );
same( [ 'WD_new', 'WD_old', 'WD_old' ], array_column( $pending, 'title' ), 'Move and reuse retained' );
same( [ 4, 4, 5 ], array_column( $pending, 'generation' ), 'Coalescing is by full identity, not only title' );
same( array_slice( $pending, 0, 1 ), Journal::pending( $db, 1 ), 'Bounded pending queue' );
$commit();
foreach ( $pending as $entry ) {
	check( $atomic( static fn (): bool => Journal::acknowledge( $db, $entry ) ), 'Acknowledge exact entry' );
}
same( 6, $atomic( static fn (): int => Journal::invalidateAll( $db ) ), 'Unscoped change gets global pending record' );
$global = Journal::pending( $db )[0];
same( -2, $global['namespace'], 'Global record cannot be confused with ordinary title' );
same( false, $checkpoint( 6 ), 'Global revalidation pending' );
$commit();

// A failed repair must not lose the work item.
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
check( Journal::acknowledge( $db, $global ), 'Acknowledgement inside repair transaction' );
$db->cancelAtomic( __METHOD__ );
$commit();
same( [ $global ], Journal::pending( $db ), 'Rollback leaves the global change pending' );
$commit();
check( $atomic( static fn (): bool => Journal::acknowledge( $db, $global ) ), 'Synthetic global repair acknowledged' );
check( $checkpoint( 6 ), 'Synthetic global checkpoint' );
$commit();
if ( $observer !== null ) {
	$observer->close();
}
echo "OK: {$db->getType()} transactional journal, rollback, concurrent visibility, repeated changes, moves, title reuse, stale workers and expiry\n";
