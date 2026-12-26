<?php

/** Synthetic stored observations, including missing nested dependencies. */
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;

$db = GraphStore::database();
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$sourceRow = static function ( int $id, string $title, array $dependencies ): array {
	return [
		'wagp_page' => $id, 'wagp_revision' => $id * 3, 'wagp_title' => $title,
		'wagp_touched' => '20010101000000', 'wagp_fingerprint' => str_repeat( 'a', 64 ),
		'wagp_kind' => 2, 'wagp_language' => 'en', 'wagp_status' => 'candidate',
		'wagp_format' => ArgumentMapProjection::DATA_KEY, 'wagp_valid_until' => time() + 600,
		'wagp_dependencies' => json_encode( $dependencies, JSON_THROW_ON_ERROR ),
		'wagp_edges_hash' => str_repeat( 'b', 64 ),
	];
};
$source = static function ( int $id, string $title, array $dependencies ) use ( $db, $sourceRow ): void {
	$db->insert( GraphStore::PAGES, $sourceRow( $id, $title, $dependencies ), __METHOD__ );
};
$source( 10, 'Source_A', [
	[ 'namespace' => NS_TEMPLATE, 'title' => '123', 'page' => 0, 'revision' => 0, 'fingerprint' => 'missing' ],
	[ 'namespace' => NS_TEMPLATE, 'title' => 'Old_template', 'page' => 70, 'revision' => 71,
		'fingerprint' => str_repeat( 'c', 64 ) ],
] );
$source( 20, 'Source_B', [] );
$source( 30, 'Source_C', [] );
$source( 40, 'Reused', [] );
$db->insert( 'page', [
	'page_id' => 41, 'page_namespace' => NS_MAIN, 'page_title' => 'Reused', 'page_is_redirect' => 0,
	'page_random' => 0.1, 'page_touched' => '20010101000000',
	'page_latest' => 100, 'page_len' => 100, 'page_content_model' => 'wikitext',
], __METHOD__ );
$lookup = static fn ( string $name ): array => match ( $name ) {
	'Alias' => [ 'status' => 'redirect', 'id' => 80, 'revision' => 81, 'redirect' => 'Intermediate' ],
	'Intermediate' => [ 'status' => 'redirect', 'id' => 82, 'revision' => 83, 'redirect' => '123' ],
	'Resolved' => [ 'status' => 'argument', 'id' => 90, 'revision' => 91 ],
	default => [ 'status' => 'missing' ],
};
foreach ( [ 20 => [ 'Alias' ], 30 => [ 'Resolved' ], 40 => [ 'Reused' ] ] as $id => $targets ) {
	$projection = [
		'kind' => 'argument', 'language' => 'en', 'right' => [],
		'left' => array_map( static fn ( string $target ): array => [ 'page' => $target, 'title' => 'Label' ], $targets ),
	];
	$rows = RelationRows::build( $projection, 'en', static fn ( string $title ): string => $title, $lookup );
	foreach ( $rows['edges'] as $edge ) {
		$db->insert( GraphStore::EDGES, [ 'wage_parent' => $id ] + $edge, __METHOD__ );
	}
}
$change = static fn ( int $namespace, string $title, int $id ): array =>
	[ 'namespace' => $namespace, 'title' => $title, 'page' => $id ];
$plan = static fn ( array ...$entries ): array => GraphRepairScope::plan( $db, $entries );
$ids = static fn ( array $plan ): array => array_keys( $plan['sources'] );

same( [ 10, 100 ], $ids( $plan( $change( NS_TEMPLATE, '123', 100 ) ) ),
	'Missing template creation matched by exact namespace and title, not a main namespace alias' );
same( [ 20, 101 ], $ids( $plan( $change( NS_MAIN, '123', 101 ) ) ),
	'Missing terminal redirect destination matched by its exact title' );
same( [ 20, 82 ], $ids( $plan( $change( NS_MAIN, 'Intermediate', 82 ) ) ),
	'Intermediate redirect observed without direct link from source' );
same( [ 10, 70 ], $ids( $plan( $change( NS_TEMPLATE, 'Renamed_template', 70 ) ) ),
	'Renamed template matched by observed ID' );
same( [ 30, 90 ], $ids( $plan( $change( NS_MAIN, 'Renamed_child', 90 ) ) ),
	'Renamed child matched by observed ID' );
same( [ 40, 41 ], $ids( $plan( $change( NS_MAIN, 'Reused', 40 ) ) ),
	'Old source retained, new page using same title included' );
same( [ 10, 20, 40, 41, 100, 101 ], $ids( $plan(
	$change( NS_TEMPLATE, '123', 100 ), $change( NS_MAIN, '123', 101 ),
	$change( NS_MAIN, 'Reused', 40 ), $change( NS_MAIN, 'Reused', 40 )
) ), 'Combined batch deduplicated and sorted' );
same( 'global-change', $plan( $change( -2, '', 0 ) )['reason'], 'Global record requires full audit' );

// An old revision transaction may supply a stale title after the move
// itself has already been reconciled. Both current identities must be
// recovered: the moved page by ID, and the page that reused its old name.
$db->insert( 'page', [
	'page_id' => 40, 'page_namespace' => NS_MAIN, 'page_title' => 'Moved_to', 'page_is_redirect' => 0,
	'page_random' => 0.2, 'page_touched' => '20010101000000',
	'page_latest' => 101, 'page_len' => 100, 'page_content_model' => 'wikitext',
], __METHOD__ );
$source( 50, 'Current_name_dependency', [ [
	'namespace' => NS_MAIN, 'title' => 'Moved_to', 'page' => 0, 'revision' => 0, 'fingerprint' => 'missing',
] ] );
$late = $plan( $change( NS_MAIN, 'Reused', 40 ) );
same( [ 40, 41, 50 ], $ids( $late ), 'Stale name, reused old name and current-name dependency all covered' );
same( [ 'transclusion' ], $late['sources'][50], 'Current title recovered from stable ID' );

// Disposable shadow index only. No installation path or production schema.
// Add unrelated states to demonstrate lookup work is proportional to matches,
// not to the total stored state count.
for ( $i = 1000; $i < 3000; $i++ ) {
	$source( $i, 'Independent_' . $i, [] );
}
$db->sourceFile( __DIR__ . '/fixtures/argumentGraphDependencyIndex-' . $db->getType() . '.sql' );
$index = ArgumentGraphDependencyIndex::TABLE;
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/argument-graph-change.sql' );
Journal::initialize( $db );
$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$commit();
// Add an edge-only source beyond the largest state. Keyset enumeration
// must include it, not just existing page states.
$db->insert( GraphStore::EDGES, [
	'wage_parent' => 9000, 'wage_type' => 3, 'wage_position' => 1,
	'wage_target_raw' => 'Orphan target', 'wage_target_title' => 'Orphan_target',
	'wage_target_page' => null, 'wage_target_revision' => null, 'wage_child' => null,
	'wage_resolution' => 'missing', 'wage_trace' => null,
], __METHOD__ );
$commit();
$start = static function () use ( $db, $commit ): void {
	same( 'building', ArgumentGraphDependencyIndex::startBackfillFixture( $db )['status'], 'Start empty shadow build' );
	$commit();
};
$step = static function ( int $limit = 100 ) use ( $db, $commit ): array {
	$result = ArgumentGraphDependencyIndex::backfillFixtureStep( $db, $limit );
	$commit();
	return $result;
};
$notReady = static function () use ( $db, $commit ): void {
	check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Incomplete index is never a completed generation' );
	$commit();
};
$discard = static function () use ( $db, $commit, $notReady ): void {
	for ( $i = 0; $i < 100; $i++ ) {
		$result = ArgumentGraphDependencyIndex::discardBackfillFixtureStep( $db );
		$commit();
		$notReady();
		if ( $result['status'] === 'discarded' ) {
			return;
		}
		same( 'discarding', $result['status'], 'Bounded discard progresses' );
		check( $result['rows'] <= 5000, 'Discard row budget' );
	}
	throw new RuntimeException( 'Discard did not finish in test budget' );
};
$start();
same( 'building', $step( 3 )['status'], 'First bounded fill commits' );
$notReady();
$first = $db->newSelectQueryBuilder()->select( 'wdb_after' )->from( ArgumentGraphDependencyIndex::BUILD )
	->where( [ 'wdb_id' => 1 ] )->caller( __METHOD__ )->fetchField();
$commit();
same( 30, (int)$first, 'Durable keyset cursor after three sources' );
// A competing graph writer inserts a source BEHIND the saved cursor
// and advances the epoch in its transaction. The old build must refuse.
$db->doAtomicSection( __METHOD__, static function () use ( $db, $source ): void {
	$epoch = Journal::epoch( $db, true );
	$source( 15, 'Inserted_behind_cursor', [] );
	Journal::advance( $db, $epoch );
}, IDatabase::ATOMIC_CANCELABLE );
$commit();
same( 'backfill-stale-epoch', $step()['reason'], 'Changed graph epoch cannot reuse old cursor' );
$notReady();
$discard();

// Fill again with a stable epoch, then corrupt a required row before
// verification. A preserved row count must not allow publication.
$start();
for ( $i = 0; $i < 100; $i++ ) {
	$filled = $step();
	$notReady();
	if ( $filled['status'] === 'auditing' ) {
		break;
	}
	same( 'building', $filled['status'], 'Stable build progresses' );
}
same( 'auditing', $filled['status'], 'Fill phase finished within budget' );
$badKey = [ 'wdi_source' => 20, 'wdi_namespace' => NS_MAIN, 'wdi_title' => 'Intermediate',
	'wdi_page' => 82, 'wdi_reason' => 'redirect-chain' ];
$db->delete( $index, $badKey, __METHOD__ );
same( 1, $db->affectedRows(), 'Remove one necessary observation before second pass' );
$db->insert( $index, array_replace( $badKey, [ 'wdi_title' => 'Wrong', 'wdi_page' => 83 ] ), __METHOD__ );
$commit();
same( 'backfill-row-mismatch', $step()['reason'], 'Verification rejects equal-count corruption' );
$notReady();
$discard();

// Final build continues even as explicitly indexed writers commit.
// Synthetic writer uses exactly the graph writer's epoch + source contract.
$writeIndexed = static function ( array $ids, callable $mutate, bool $fail = false ) use ( $db, $commit ): void {
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $ids, $mutate, $fail ): void {
		$before = Journal::epoch( $db, true );
		$mutate();
		Journal::advance( $db, $before );
		ArgumentGraphDependencyIndex::synchronize( $db, $before, $before + 1, $ids );
		if ( $fail ) {
			throw new RuntimeException( 'injected-live-build-rollback' );
		}
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
$start();
$first = $step( 3 );
same( 'building', $first['status'], 'New build has a durable prefix' );
same( 20, $first['after'], 'Includes source inserted during abandoned build' );
$writeIndexed( [ 12, 15, 9001 ], static function () use ( $db, $source ): void {
	$source( 12, 'Indexed_behind_fill', [] );
	$db->delete( GraphStore::PAGES, [ 'wagp_page' => 15 ], __METHOD__ );
	$source( 9001, 'Indexed_beyond_upper_bound', [] );
} );
$notReady();
$rowsFor = static function ( int $id ) use ( $db, $index, $commit ): int {
	$count = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $index )
		->where( [ 'wdi_source' => $id ] )->caller( __METHOD__ )->fetchField();
	$commit();
	return $count;
};
same( 1, $rowsFor( 12 ), 'New source behind fill cursor indexed immediately' );
same( 0, $rowsFor( 15 ), 'Removed source behind fill cursor has no obsolete rows' );
same( 0, $rowsFor( 9001 ), 'Future source remains for bounded scan' );
$buildSnapshot = static function () use ( $db, $commit ): array {
	$row = (array)$db->newSelectQueryBuilder()->select( '*' )->from( ArgumentGraphDependencyIndex::BUILD )
		->where( [ 'wdb_id' => 1 ] )->caller( __METHOD__ )->fetchRow();
	$epoch = Journal::epoch( $db );
	$commit();
	return [ $row, $epoch ];
};
$assertBuildRollback = static function ( int $id ) use ( $db, $commit, $writeIndexed, $source,
	$rowsFor, $buildSnapshot, $notReady ): void {
	$before = $buildSnapshot();
	try {
		$writeIndexed( [ $id ], static function () use ( $id, $source ): void {
			$source( $id, 'Must_rollback', [] );
		}, true );
		throw new RuntimeException( 'Expected live build rollback' );
	} catch ( RuntimeException $error ) {
		same( 'injected-live-build-rollback', $error->getMessage(), 'Post-index-write failure propagated' );
	}
	$commit();
	same( $before, $buildSnapshot(), 'Graph epoch, live build cursor and counters rolled back together' );
	same( 0, $rowsFor( $id ), 'Uncommitted live index row rolled back' );
	same( false, $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchField(), 'Graph row rolled back too' );
	$commit();
	$notReady();
};
$assertBuildRollback( 13 );
$steps = 1;
$fillSteps = 1;
$auditSteps = 0;
$mutatedAudit = false;
for ( $i = 0; $i < 100; $i++ ) {
	$built = $step();
	$steps++;
	if ( $built['status'] === 'complete' ) {
		break;
	}
	check( in_array( $built['status'], [ 'building', 'auditing' ], true ), 'Bounded fill or audit step succeeds' );
	check( ( $built['sources'] ?? 0 ) <= 100, 'Per-chunk source budget' );
	if ( $built['status'] === 'building' ) {
		$fillSteps++;
	} else {
		$auditSteps++;
		if ( !$mutatedAudit && ( $built['after'] ?? 0 ) > 30 ) {
			// Remove an already verified source, add one behind the
			// cursor, change an already checked dependency set, and
			// extend the as-yet-unchecked inventory. No cursor reset.
			$beforeCursor = $built['after'];
			$writeIndexed( [ 10, 11, 12, 9002 ], static function () use ( $db, $source ): void {
				$db->delete( GraphStore::PAGES, [ 'wagp_page' => 12 ], __METHOD__ );
				$source( 11, 'Indexed_behind_audit', [] );
				$source( 9002, 'Indexed_beyond_audit_bound', [] );
				$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => '[]' ], [ 'wagp_page' => 10 ], __METHOD__ );
			} );
			same( 0, $rowsFor( 12 ), 'Verified deleted source removed' );
			same( 1, $rowsFor( 11 ), 'New source behind audit cursor checked immediately' );
			same( 1, $rowsFor( 10 ), 'Obsolete verified transclusion rows removed' );
			same( 1, $rowsFor( 9002 ), 'New source above audit bound indexed' );
			$control = $db->newSelectQueryBuilder()->select( [ 'wdb_after', 'wdb_through' ] )
				->from( ArgumentGraphDependencyIndex::BUILD )->where( [ 'wdb_id' => 1 ] )
				->caller( __METHOD__ )->fetchRow();
			$commit();
			same( $beforeCursor, (int)$control->wdb_after, 'Concurrent writer preserves audit cursor' );
			same( 9002, (int)$control->wdb_through, 'Concurrent writer extends audit upper bound' );
			$assertBuildRollback( 13 );
			$mutatedAudit = true;
		}
	}
	$notReady();
}
same( 'complete', $built['status'], 'Completed two-pass shadow generation' );
check( $mutatedAudit, 'Concurrent audit mutation actually exercised' );
same( false, $built['authoritative'], 'Backfill does not authorize graph reads' );
check( $fillSteps > 1 && $auditSteps > 1, 'Both phases use multiple transactions' );
check( ArgumentGraphDependencyIndex::generationMatches( $db ), 'Terminal generation matches actual epoch' );
$commit();
$expected = ArgumentGraphDependencyIndex::expected( $db );
same( 'candidate', $expected['status'], 'Complete shadow index proposal' );
same( false, $expected['authoritative'], 'No authority from normalized rows' );
same( count( $expected['rows'] ), $built['rows'], 'Generation row count independently checked' );
check( in_array( 9000, array_column( $expected['rows'], 'source' ), true ), 'Edge-only source included' );
$commit();
// Restore the original two transclusion observations for the unchanged
// scope parity tests, through the completed generation writer.
$writeIndexed( [ 10 ], static function () use ( $db ): void {
	$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => json_encode( [
		[ 'namespace' => NS_TEMPLATE, 'title' => '123', 'page' => 0, 'revision' => 0, 'fingerprint' => 'missing' ],
		[ 'namespace' => NS_TEMPLATE, 'title' => 'Old_template', 'page' => 70, 'revision' => 71,
			'fingerprint' => str_repeat( 'c', 64 ) ],
	], JSON_THROW_ON_ERROR ) ], [ 'wagp_page' => 10 ], __METHOD__ );
} );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Completed generation catches up exactly' );
$commit();
echo 'WD_DEPENDENCY_INDEX_LIVE_BUILD=PASS ' . $db->getType() . "\n";
same( 'generation-already-exists', ArgumentGraphDependencyIndex::discardBackfillFixtureStep( $db )['reason'],
	'Completed generation cannot be discarded by incomplete-build path' );
$commit();
same( 'generation-already-exists', ArgumentGraphDependencyIndex::startBackfillFixture( $db )['reason'],
	'Completed generation cannot be implicitly replaced' );
$commit();
echo 'WD_DEPENDENCY_INDEX_BACKFILL=PASS ' . $db->getType() .
	' steps=' . $steps . ' rows=' . $built['rows'] . "\n";
$audit = ArgumentGraphDependencyIndex::audit( $db );
same( 'matching', $audit['status'], 'Exact independently normalized rows match' );
same( false, $audit['authoritative'], 'Index audit not a certificate' );
$queries = [
	[ $change( NS_TEMPLATE, '123', 100 ) ],
	[ $change( NS_MAIN, '123', 101 ) ],
	[ $change( NS_MAIN, 'Intermediate', 82 ) ],
	[ $change( NS_TEMPLATE, 'Renamed_template', 70 ) ],
	[ $change( NS_MAIN, 'Renamed_child', 90 ) ],
	[ $change( NS_MAIN, 'Reused', 40 ) ],
	[ $change( NS_MAIN, 'Absent', 200 ) ],
	[ $change( NS_MAIN, 'Independent_2500', 2500 ) ],
	[ $change( NS_MAIN, 'Renamed_source', 20 ) ],
	[ $change( NS_TEMPLATE, '123', 100 ), $change( NS_MAIN, '123', 101 ),
		$change( NS_MAIN, 'Reused', 40 ), $change( NS_MAIN, 'Reused', 40 ) ],
];
$maximum = 0;
foreach ( $queries as $entries ) {
	$scan = $plan( ...$entries );
	$indexed = ArgumentGraphDependencyIndex::lookupUnverified( $db, $entries );
	same( 'targeted', $scan['mode'], 'Scan reference is complete' );
	same( 'candidate', $indexed['status'], 'Indexed scope candidate' );
	same( $scan['sources'], $indexed['sources'], 'Exact source and reason parity, not merely count' );
	same( false, $indexed['authoritative'], 'Indexed lookup never authorizes rendering' );
	$maximum = max( $maximum, $indexed['matched_rows'] );
}
check( $expected['states'] >= 2000 && $maximum < 50, 'Bounded lookup result despite many unrelated states' );
same( 'global-change', ArgumentGraphDependencyIndex::lookupUnverified( $db,
	[ $change( -2, '', 0 ) ] )['reason'], 'Global quarantine never receives local scope' );

// Replace a required observation with a bogus row. Count is unchanged;
// exact audit must detect both the missing and extra record.
$required = [ 'wdi_source' => 20, 'wdi_namespace' => NS_MAIN, 'wdi_title' => 'Intermediate',
	'wdi_page' => 82, 'wdi_reason' => 'redirect-chain' ];
$db->delete( $index, $required, __METHOD__ );
same( 1, $db->affectedRows(), 'Delete one necessary redirect dependency' );
$db->insert( $index, array_replace( $required, [ 'wdi_title' => 'Bogus', 'wdi_page' => 83 ] ), __METHOD__ );
$bad = ArgumentGraphDependencyIndex::audit( $db );
same( 'different', $bad['status'], 'Equal cardinality cannot conceal incorrect dependency index' );
same( $bad['expected'], $bad['actual'], 'Counts deliberately still equal' );
same( 1, $bad['missing'], 'Missing row detected' );
same( 1, $bad['extra'], 'Unexpected row detected' );
$db->delete( $index, array_replace( $required, [ 'wdi_title' => 'Bogus', 'wdi_page' => 83 ] ), __METHOD__ );
$db->insert( $index, $required, __METHOD__ );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Restored exact index' );
$db->update( GraphStore::PAGES, [ 'wagp_title' => '' ], [ 'wagp_page' => 10 ], __METHOD__ );
same( 'invalid-source-title', ArgumentGraphDependencyIndex::audit( $db )['reason'],
	'An empty stored source title is not an ID-only dependency' );
$db->update( GraphStore::PAGES, [ 'wagp_title' => 'Source_A' ], [ 'wagp_page' => 10 ], __METHOD__ );
echo 'WD_DEPENDENCY_INDEX_PARITY=PASS ' . $db->getType() . ' states=' . $expected['states'] .
	' index_rows=' . count( $expected['rows'] ) . ' max_matched_rows=' . $maximum . "\n";

// Retain the exact previous rows, so the scale exercise reuses this
// same independently checked generation after the negative tests.
$priorDependencies = $db->newSelectQueryBuilder()->select( 'wagp_dependencies' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => 10 ] )->caller( __METHOD__ )->fetchField();
$priorTrace = $db->newSelectQueryBuilder()->select( 'wage_trace' )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => 20 ] )->caller( __METHOD__ )->fetchField();
$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => '{' ], [ 'wagp_page' => 10 ], __METHOD__ );
same( 'invalid-dependencies', $plan( $change( NS_MAIN, 'Unrelated', 200 ) )['reason'],
	'Malformed dependency cannot silently narrow scope' );
same( 'invalid-dependencies', ArgumentGraphDependencyIndex::audit( $db )['reason'],
	'Cannot audit against a malformed baseline, even with a populated index' );
$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => '[]' ], [ 'wagp_page' => 10 ], __METHOD__ );
$db->update( GraphStore::EDGES, [ 'wage_trace' => '{' ], [ 'wage_parent' => 20 ], __METHOD__ );
same( 'invalid-target-observation', $plan( $change( NS_MAIN, 'Unrelated', 200 ) )['reason'],
	'Malformed redirect trace cannot silently narrow scope' );
same( 'invalid-target-observation', ArgumentGraphDependencyIndex::audit( $db )['reason'],
	'Malformed redirect trace cannot be certified by the index' );
echo "OK: {$db->getType()} targeted repair scope, missing names, nested redirects, namespace, title reuse, corruption and global fallback\n";

// This is explicitly a synthetic *index workload*, not corpus or HTTP
// performance. Reuse the same disposable MariaDB fixture, source writer,
// independent scan and audit; no second benchmark schema or production work.
// Scale by index rows (not page counts): the current FR/EN observations
// were approximately 138853 and 50101 index rows. One synthetic source
// contributes one stored source, one dependency, and two edge observations.
if ( $db->getType() === 'mysql' ) {
	$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => $priorDependencies ],
		[ 'wagp_page' => 10 ], __METHOD__ );
	$db->update( GraphStore::EDGES, [ 'wage_trace' => $priorTrace ], [ 'wage_parent' => 20 ], __METHOD__ );
	$commit();
	same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Restore precise small-scale baseline' );
	$commit();
	$nextId = 10000;
	$summary = static function ( array $samples ): array {
		sort( $samples, SORT_NUMERIC );
		$n = count( $samples );
		return [
			'n' => $n, 'p50_ms' => round( $samples[(int)ceil( $n * .5 ) - 1], 3 ),
			'p95_ms' => round( $samples[(int)ceil( $n * .95 ) - 1], 3 ),
		];
	};
	foreach ( [ 50101, 138853 ] as $targetRows ) {
		$beforeRows = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $index )
			->caller( __METHOD__ )->fetchField();
		$commit();
		$add = (int)ceil( ( $targetRows - $beforeRows ) / 4 );
		$firstId = $nextId;
		$started = hrtime( true );
		foreach ( array_chunk( range( $nextId, $nextId + $add - 1 ), 100 ) as $chunk ) {
			$writeIndexed( $chunk, static function () use ( $db, $sourceRow, $chunk ): void {
				$states = $edges = [];
				foreach ( $chunk as $id ) {
					$states[] = $sourceRow( $id, 'Scale_source_' . $id, [ [
						'namespace' => NS_TEMPLATE, 'title' => 'Scale_model_' . ( $id % 100 ),
						'page' => 0, 'revision' => 0, 'fingerprint' => 'missing',
					] ] );
					$rows = RelationRows::build( [
						'kind' => 'argument', 'language' => 'en', 'right' => [],
						'left' => [ [ 'page' => 'Scale_target_' . $id, 'title' => 'Label' ] ],
					], 'en', static fn ( string $name ): string => $name,
						static fn ( string $name ): array => [ 'status' => 'missing' ] );
					same( 1, count( $rows['edges'] ), 'One synthetic direct target observation' );
					$edges[] = [ 'wage_parent' => $id ] + $rows['edges'][0];
				}
				$db->insert( GraphStore::PAGES, $states, __METHOD__ );
				$db->insert( GraphStore::EDGES, $edges, __METHOD__ );
			} );
		}
		$nextId += $add;
		$buildMs = ( hrtime( true ) - $started ) / 1e6;
		$actual = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $index )
			->caller( __METHOD__ )->fetchField();
		same( $beforeRows + 4 * $add, $actual, 'Exact scaled observation cardinality' );
		check( $actual >= $targetRows && $actual < $targetRows + 4, 'Production-order synthetic index size' );
		$commit();
		$started = hrtime( true );
		$audit = ArgumentGraphDependencyIndex::audit( $db );
		same( 'matching', $audit['status'], 'Independently audit every scaled graph/index row' );
		$auditMs = ( hrtime( true ) - $started ) / 1e6;
		$commit();
		$cases = [
			'known-redirect' => [ $change( NS_MAIN, 'Intermediate', 82 ) ],
			'newly-created-target' => [ $change( NS_MAIN, 'Scale_target_' . $firstId, 700000 ) ],
			'changed-source' => [ $change( NS_MAIN, 'Scale_source_' . $firstId, $firstId ) ],
			'absent-unrelated' => [ $change( NS_MAIN, 'Never_indexed', 700001 ) ],
		];
		$results = [];
		foreach ( $cases as $name => $entries ) {
			$scanTimes = $indexTimes = [];
			$reference = null;
			for ( $i = 0; $i < 9; $i++ ) {
				$start = hrtime( true );
				$scan = $plan( ...$entries );
				$scanTimes[] = ( hrtime( true ) - $start ) / 1e6;
				same( 'targeted', $scan['mode'], 'Scaled complete scan remains within state and edge bounds' );
				$reference = $scan['sources'];
				$commit();
			}
			for ( $i = 0; $i < 25; $i++ ) {
				$start = hrtime( true );
				$indexed = ArgumentGraphDependencyIndex::lookupUnverified( $db, $entries );
				$indexTimes[] = ( hrtime( true ) - $start ) / 1e6;
				same( 'candidate', $indexed['status'], 'Scaled indexed result available' );
				same( $reference, $indexed['sources'], 'Exact scaled scope and reasons match independent scan' );
				same( false, $indexed['authoritative'], 'Synthetic scale never grants authority' );
				check( $indexed['matched_rows'] < 50, 'Local match count independent of scaled row count' );
				$commit();
			}
			$results[$name] = [
				'scan' => $summary( $scanTimes ), 'index' => $summary( $indexTimes ),
				'matched_rows' => $indexed['matched_rows'], 'sources' => count( $reference ),
				'scanned' => $scan['scanned'],
			];
		}
		echo 'WD_DEPENDENCY_INDEX_SCALE=' . json_encode( [
			'synthetic' => true, 'authoritative' => false, 'engine' => $db->getType(),
			'target_rows' => $targetRows, 'actual_rows' => $actual,
			'build_ms' => round( $buildMs, 3 ), 'audit_ms' => round( $auditMs, 3 ),
			'cases' => $results,
		], JSON_THROW_ON_ERROR ) . "\n";
	}
}
