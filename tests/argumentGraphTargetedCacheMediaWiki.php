<?php

/**
 * TEST ONLY. Included by the existing real-page FR/EN integration fixture.
 * Compare a hypothetical cross-generation decision with current production
 * admission. No cache stamp is changed on disk; no production caller exists.
 */
if ( getenv( 'WD_TEST_TARGETED_WITNESS' ) !== '1' ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Explicit disposable targeted-witness experiment required' );
}

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

$readDb = $services->getDBLoadBalancer()->getConnection(
	ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
$observe = static function ( array $nodes, int $generation ) use ( $readDb, $contract, $language ): ?string {
	if ( $nodes === [] || count( $nodes ) > 2000 || $readDb->getType() !== 'mysql' ||
		$readDb->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
		$readDb->trxLevel() || $readDb->getFlag( IDatabase::DBO_TRX ) ) {
		return null;
	}
	$expected = [];
	foreach ( $nodes as $node ) {
		$id = $node['id'] ?? null;
		if ( !is_int( $id ) || $id < 1 || $id > 4294967295 || isset( $expected[$id] ) ||
			!is_int( $node['revision'] ?? null ) || !is_string( $node['title'] ?? null ) ) {
			return null;
		}
		$expected[$id] = $node;
	}
	$list = implode( ',', array_keys( $expected ) );
	$pages = $readDb->tableName( GraphStore::PAGES );
	$edges = $readDb->tableName( GraphStore::EDGES );
	$pageTable = $readDb->tableName( 'page' );
	$revisionTable = $readDb->tableName( 'revision' );
	$now = time();
	$predicate = Journal::fencePredicate( $readDb, $contract, $now, $generation );
	$lang = $readDb->addQuotes( $language );
	$format = $readDb->addQuotes( ArgumentMapProjection::DATA_KEY );
	$sql = "SELECT g.wagp_page, g.wagp_revision, g.wagp_title, g.wagp_touched,
			g.wagp_kind, g.wagp_fingerprint, e.wage_parent, e.wage_type, e.wage_resolution
		FROM $pages AS g
		JOIN $pageTable AS p ON p.page_id=g.wagp_page
		JOIN $revisionTable AS r ON r.rev_id=p.page_latest AND r.rev_page=p.page_id
		LEFT JOIN $edges AS e FORCE INDEX (wage_child_parent) ON e.wage_child=g.wagp_page
		WHERE g.wagp_page IN ($list) AND g.wagp_status='candidate'
			AND g.wagp_language=$lang AND g.wagp_format=$format
			AND g.wagp_valid_until>$now AND p.page_namespace=0
			AND p.page_is_redirect=0 AND p.page_content_model='wikitext' AND r.rev_deleted=0
			AND p.page_latest=g.wagp_revision AND p.page_title=g.wagp_title
			AND p.page_touched=g.wagp_touched AND ($predicate)
		ORDER BY g.wagp_page, e.wage_parent, e.wage_type, e.wage_position LIMIT 10001";
	$hash = hash_init( 'sha256' );
	$seen = [];
	$count = 0;
	foreach ( $readDb->query( $sql, __METHOD__ ) as $row ) {
		$id = (int)$row->wagp_page;
		$parent = $row->wage_parent === null ? null : (int)$row->wage_parent;
		if ( ++$count > 10000 || !isset( $expected[$id] ) ||
			$expected[$id]['title'] !== $row->wagp_title ||
			$expected[$id]['revision'] !== (int)$row->wagp_revision ||
			( $parent !== null && !isset( $expected[$parent] ) ) ) {
			return null;
		}
		$seen[$id] = true;
		hash_update( $hash, serialize( [
			$id, (int)$row->wagp_revision, $row->wagp_title, $row->wagp_touched,
			(int)$row->wagp_kind, $row->wagp_fingerprint, $parent,
			$row->wage_type === null ? null : (int)$row->wage_type, $row->wage_resolution,
		] ) );
	}
	if ( count( $seen ) !== count( $expected ) || $readDb->trxLevel() ) {
		return null;
	}
	return hash_final( $hash );
};

$original = $hit( $b );
check( $original instanceof \MediaWiki\Parser\ParserOutput, 'Real original ParserCache value' );
$originalStamp = $original->getExtensionData( GraphRenderCache::DATA_KEY );
check( is_array( $originalStamp ) && $originalStamp['epoch'] === $epoch &&
	count( $originalStamp['nodes'] ) === 4, 'Original complete reviewed proof' );
$subject = $cachedPage( $b );
$id = (int)$subject->getId();
$rev = (int)$subject->getLatest();
$touched = (string)$subject->getTouched();
$initial = $observe( $originalStamp['nodes'], $epoch );
check( is_string( $initial ), 'Record original incoming-edge digest from the genuine render generation' );
$admit = static fn ( array $proof ): bool => GraphRenderCache::admits(
	$proof, $childTitle, $id, $rev, $touched, 'page-view' );
// This copies a proof ONLY to exercise the existing permission and final
// same-generation gates in this experiment. Nothing is published or replayed.
$candidate = static function ( int $generation ) use ( $observe, $initial, $originalStamp, $admit ): bool {
	$digest = $observe( $originalStamp['nodes'], $generation );
	if ( $digest === null || !hash_equals( $initial, $digest ) ) {
		return false;
	}
	$comparison = $originalStamp;
	$comparison['epoch'] = $generation;
	return $admit( $comparison );
};
check( $admit( $originalStamp ) && $candidate( $epoch ), 'Both original and proposed same-generation decision succeed' );
$commit();

$repairAndSeal = static function () use ( $db, $commit, $publish ): int {
	$result = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $result['status'], 'Actual incremental native repair' );
	same( [], Journal::pending( $db ), 'Exact dirty tokens acknowledged' );
	$commit();
	return $publish();
};
$originalEpoch = $epoch;
$fsUser = $bot;
try {
	fsSave( $robotOnly, $argument( '|summary=Unrelated actual robot edit' ) );
	fsFlush();
} finally {
	$fsUser = $human;
}
check( !$candidate( $originalEpoch ) && !$admit( $originalStamp ), 'Dirty graph closes both decisions' );
$commit();
$epoch = $repairAndSeal();
check( $epoch > $originalEpoch, 'Real edit and verified repair advance generation' );
same( $rev, (int)$cachedPage( $b )->getLatest(), 'Unrelated edit did not revise subject' );
same( $touched, (string)$cachedPage( $b )->getTouched(), 'Unrelated edit did not touch subject' );
same( false, $admit( $originalStamp ), 'Existing policy refuses original proof after global generation change' );
same( $initial, $observe( $originalStamp['nodes'], $epoch ), 'Unchanged closed graph has same digest' );
check( $candidate( $epoch ), 'Proposed decision can retain original proof after independent actual edit' );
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
	check( !$candidate( $epoch ), 'Matching digest cannot bypass actual MediaWiki permission denial' );
	$commit();
} finally {
	$deny = null;
}
check( $candidate( $epoch ), 'Restoring public access permits candidate comparison again' );

$comparison = $originalStamp;
$comparison['epoch'] = $epoch;
$durations = [ 'existing_admission' => [], 'candidate_admission' => [] ];
for ( $i = 0; $i < 40; $i++ ) {
	foreach ( $i % 2 === 0 ? [ 'existing_admission', 'candidate_admission' ] :
		[ 'candidate_admission', 'existing_admission' ] as $mode ) {
		$start = hrtime( true );
		$valid = $mode === 'existing_admission' ? $admit( $comparison ) : $candidate( $epoch );
		$durations[$mode][] = ( hrtime( true ) - $start ) / 1000000;
		check( $valid, 'Measured actual identity and permission checks succeed' );
		$commit();
	}
}
$metrics = [];
foreach ( $durations as $mode => $values ) {
	sort( $values, SORT_NUMERIC );
	$metrics[$mode] = [ 'p50_ms' => round( ( $values[19] + $values[20] ) / 2, 3 ),
		'p95_ms' => round( $values[37], 3 ) ];
}

$fsUser = $bot;
try {
	fsSave( $robotOnly, $argument( $field( 'Justification', $b ) . '|summary=New parent of existing subject' ) );
	fsFlush();
} finally {
	$fsUser = $human;
}
check( !$candidate( $epoch ), 'New relation closes original decision before repair' );
$commit();
$epoch = $repairAndSeal();
same( $rev, (int)$cachedPage( $b )->getLatest(), 'New parent did not revise subject' );
$new = GraphParentNavigation::observeCurrent( $id, $childTitle->getDBkey(), $rev, $language, $contract );
same( 'candidate', $new['status'], 'Actual current navigation after new parent' );
$newId = (int)$cachedPage( $robotOnly )->getId();
check( in_array( $newId, array_column( $new['cache_witness'], 'id' ), true ) &&
	!in_array( $newId, array_column( $originalStamp['nodes'], 'id' ), true ),
	'Independent recursive reader sees a genuinely new parent outside old closure' );
same( null, $observe( $originalStamp['nodes'], $epoch ), 'New incoming parent defeats original witness' );
check( !$candidate( $epoch ), 'No stale candidate admission after new parent' );
$commit();
same( $originalEpoch, $originalStamp['epoch'], 'Original stamp remains unchanged' );
echo json_encode( [
	'type' => 'test-only-targeted-cache-real-mediawiki',
	'language' => $language, 'status' => 'pass', 'production_authority' => false,
	'real_page_edits' => true, 'real_permission_checks' => true,
	'actual_cross_generation_cache_replay' => false, 'nodes' => count( $originalStamp['nodes'] ),
	'samples_per_method' => 40, 'timings' => $metrics,
], JSON_THROW_ON_ERROR ) . "\n";
