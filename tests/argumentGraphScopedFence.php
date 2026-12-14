<?php

/** Disposable exact-token SQL experiment; never use against a real wiki. */
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphScopedFence.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

$db = GraphStore::database();
foreach ( [ 'page', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
Journal::initialize( $db );
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$now = time();
$until = $now + 600;
$contract = hash( 'sha256', 'disposable exact dirty-set predicate' );
foreach ( [ 1, 2, 3 ] as $id ) {
	$db->insert( GraphStore::PAGES, [
		'wagp_page' => $id, 'wagp_revision' => $id, 'wagp_title' => 'Fixture_' . $id,
		'wagp_touched' => '20010101000000', 'wagp_fingerprint' => str_repeat( 'a', 64 ),
		'wagp_kind' => RelationRows::ARGUMENT, 'wagp_language' => 'en', 'wagp_status' => 'candidate',
		'wagp_format' => ArgumentMapProjection::DATA_KEY, 'wagp_valid_until' => $until,
		'wagp_dependencies' => '[]', 'wagp_edges_hash' => GraphStore::edgeHash( [] ),
	], __METHOD__ );
}
$commit();
check( Journal::checkpoint( $db, 1, $contract, $until, $now ), 'Fixture-only baseline' );
$commit();
$change = static fn ( int $id ): array => [ 'namespace' => NS_MAIN, 'title' => 'Fixture_' . $id, 'page' => $id ];
$record = static function ( array $entry ) use ( $db, $commit ): void {
	$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ $entry ] ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
$record( $change( 1 ) );
$entries = Journal::pending( $db );
$commit();
$proof = [
	'epoch' => 1, 'contract' => $contract, 'valid_until' => $until,
	'entries' => $entries, 'impact' => [ 1, 2 ],
];
$predicate = static fn ( int $id, array $witness, ?int $clock = null, ?string $expectedContract = null ): string =>
	ArgumentGraphScopedFence::predicate( $db, $id, $expectedContract ?? $contract, $witness, $clock ?? $now );
$read = static function ( int $id, array $witness, ?int $clock = null, ?string $expectedContract = null )
	use ( $db, $predicate, $commit ): bool {
	$row = $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $id, $predicate( $id, $witness, $clock, $expectedContract ) ] )
		->caller( __METHOD__ )->fetchField();
	$commit();
	return $row !== false;
};
check( $read( 3, $proof ), 'Exact dirty set and independent graph row in one SELECT' );
check( !$read( 1, $proof ) && !$read( 2, $proof ), 'All affected subjects closed' );
check( !$read( 3, $proof, $until ), 'Expired witness closed' );
check( !$read( 3, $proof, null, str_repeat( 'b', 64 ) ), 'Other review contract closed' );
check( !Journal::matchesFence( $db, $contract, $now ), 'Production global gate unchanged' );
$commit();
foreach ( [
	array_replace( $proof, [ 'entries' => [] ] ),
	array_replace( $proof, [ 'entries' => [ $entries[0], $entries[0] ] ] ),
	array_replace( $proof, [ 'impact' => [ 2 ] ] ),
	array_replace( $proof, [ 'impact' => [ 1, 1 ] ] ),
	array_replace( $proof, [ 'entries' => [ array_replace( $entries[0], [ 'namespace' => -2, 'title' => '', 'page' => 0 ] ) ] ] ),
] as $bad ) {
	same( '1=0', $predicate( 3, $bad ), 'Malformed or global witness closed' );
}

// Writer sees a replacement before commit. Independent connection
// still sees the original exact witness and original graph rows.
$observer = $db->getType() === 'mysql' ? new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ) : null;
$rawRead = static function ( mysqli $conn, string $condition ): bool {
	$result = $conn->query( "SELECT wagp_page FROM wk_argument_graph_page WHERE wagp_page=3 AND $condition" );
	if ( $result === false ) {
		throw new RuntimeException( 'Diagnostic SQL failed' );
	}
	return $result->num_rows === 1;
};
$sql = $predicate( 3, $proof );
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
Journal::record( $db, [ $change( 1 ) ] );
same( false, $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => 3, $sql ] )->caller( __METHOD__ )->fetchField(), 'Same identity, new token closes immediately' );
if ( $observer ) {
	check( $rawRead( $observer, $sql ), 'Uncommitted replacement invisible to independent reader' );
}
$db->cancelAtomic( __METHOD__ );
$commit();
check( $read( 3, $proof ), 'Rolled-back replacement restores exact witness' );
$record( $change( 1 ) );
check( !$read( 3, $proof ), 'Committed new token with same cardinality closes' );
if ( $observer ) {
	check( !$rawRead( $observer, $sql ), 'Fresh independent SELECT rejects superseded token' );
}
$entries = Journal::pending( $db );
$commit();
$proof['entries'] = $entries;
check( $read( 3, $proof ), 'Reconstructed exact test witness' );

// An extra dirty identity must veto the proof even if all the original
// identities are still present. No subset-only check is sufficient.
$record( $change( 2 ) );
check( !$read( 3, $proof ), 'Additional dirty identity closes old witness' );
$entries = Journal::pending( $db );
$commit();
$proof['entries'] = $entries;
check( $read( 3, $proof ), 'New exact two-token test witness' );
$record( [ 'namespace' => -2, 'title' => '', 'page' => 0 ] );
check( !$read( 3, $proof ), 'New global quarantine always vetoes local proof' );

// Only the isolated fixture acknowledges synthetic entries; this is
// NOT a production quarantine recovery procedure.
$all = Journal::pending( $db );
$commit();
$db->doAtomicSection( __METHOD__, static function () use ( $db, $all ): void {
	foreach ( $all as $entry ) {
		check( Journal::acknowledge( $db, $entry ), 'Fixture acknowledgement' );
	}
}, IDatabase::ATOMIC_CANCELABLE );
$commit();
$epoch = Journal::epoch( $db );
$commit();
check( Journal::checkpoint( $db, $epoch, $contract, $until, $now ), 'Fixture new epoch seal' );
$commit();
check( !$read( 3, $proof ), 'New certified epoch does not revive old witness' );
$record( $change( 1 ) );
$entries = Journal::pending( $db );
$commit();
$proof['entries'] = $entries;
$proof['epoch'] = $epoch;
check( $read( 3, $proof ), 'Exact new epoch and tokens' );

// Remove a row within the test transaction without changing the epoch:
// even this unsafe synthetic write cannot satisfy the exact count.
$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
$db->delete( Journal::TABLE, [ 'wagc_namespace' => NS_MAIN, 'wagc_page' => 1 ], __METHOD__ );
same( false, $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => 3, $predicate( 3, $proof ) ] )->caller( __METHOD__ )->fetchField(),
	'Missing token closes even with unchanged epoch' );
$db->cancelAtomic( __METHOD__ );
$commit();
check( $read( 3, $proof ), 'Rollback restored exact witness' );
$observer?->close();
echo 'WD_SCOPED_FENCE_EXACT=PASS ' . $db->getType() . "\n";
