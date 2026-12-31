<?php

/** Actual cross-generation ParserCache, fragment and HTTP replay in an isolated lab. */
if ( getenv( 'WD_TEST_TARGETED_REPLAY' ) !== '1' ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Explicit disposable targeted replay lab required' );
}

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;

$original = $hit( $b );
check( $original instanceof ParserOutput, 'Original ParserCache is present' );
$proof = $original->getExtensionData( GraphRenderCache::DATA_KEY );
same( GraphRenderCache::REVERSE_PROOF_VERSION, $proof['version'], 'Actual persisted reverse proof' );
$portalProof = $hit( $portalName )->getExtensionData( GraphRenderCache::DATA_KEY );
same( GraphRenderCache::PROOF_VERSION, $portalProof['version'], 'Recent portal remains epoch-bound' );
$subject = $cachedPage( $b );
$id = (int)$subject->getId();
$rev = (int)$subject->getLatest();
$touched = (string)$subject->getTouched();
$legacy = $proof;
$legacy['version'] = GraphRenderCache::PROOF_VERSION;
unset( $legacy['reverse_sha256'] );
$admit = static fn ( array $stamp ): bool => GraphRenderCache::admits(
	$stamp, $childTitle, $id, $rev, $touched, 'page-view' );
check( $admit( $legacy ), 'Existing v2 remains readable at its exact generation' );
$cli = $fragment();
same( 'fragment-cache', $cli['source'], 'Original direct fragment is already present' );
$commit();

// A zero-parent argument must have a positive, complete witness,
// not a neutral/empty graph proof that can miss its first parent.
$orphanPage = $cachedPage( $orphan );
$orphanTitle = Title::newFromText( $orphan );
$oldTitle = $context->getTitle();
$oldUser = $context->getUser();
$oldRequest = $context->getRequest();
try {
	$context->setTitle( $orphanTitle );
	$context->setUser( $services->getUserFactory()->newAnonymous() );
	$context->setRequest( new \MediaWiki\Request\FauxRequest() );
	$orphanOutput = $services->getParserFactory()->create()->parse(
		$argument(), $orphanTitle, $viewOptions(), true, true, $orphanPage->getLatest() );
} finally {
	$context->setTitle( $oldTitle );
	$context->setUser( $oldUser );
	$context->setRequest( $oldRequest );
}
$orphanProof = $orphanOutput->getExtensionData( GraphRenderCache::DATA_KEY );
same( GraphRenderCache::REVERSE_PROOF_VERSION, $orphanProof['version'], 'Isolated argument has a reverse proof' );
same( [ (int)$orphanPage->getId() ], array_column( $orphanProof['nodes'], 'id' ),
	'Closed zero-parent witness includes the subject' );
$cache->save( $orphanOutput, $orphanPage, $viewOptions() );
$commit();
check( $hit( $orphan ) instanceof ParserOutput, 'Real isolated argument ParserCache' );
$commit();
if ( $httpEnabled ) {
	$httpLab = new WDGraphHttpLab( $temporary, MW_INSTALL_PATH, $testSocket, $testDatabase, $language,
		WD_TEST_GRAPH_READ_REVIEW, Title::newFromText( $a )->getDBkey() );
	$httpLab->warm( $b, [ $alpha, $beta ] );
	$httpLab->readApi( $b, 'vector', 'parser', 'targeted-original-cold' );
	$api = $httpLab->readApi( $b, 'minerva', 'fragment-cache', 'targeted-original-warm' );
	$html = $httpLab->targetedHtmlSnapshot( $b );
	$files = $httpLab->targetedFragmentFiles( $b );
	check( $files !== [], 'Original HTTP fragment exists on disk' );
}
$repair = static function () use ( $db, $commit, $publish ): int {
	$result = GraphRepairBatch::runCampaign( 100, 10, false, 50, null, true, true, true );
	same( 'reconciled-candidates', $result['status'], 'Actual native incremental repair: ' .
		json_encode( $result, JSON_THROW_ON_ERROR ) );
	same( [], Journal::pending( $db ), 'Exact journal drained' );
	$commit();
	return $publish();
};
$robotEdit = static function ( string $source ) use ( $bot, $human, $robotOnly ): void {
	global $fsUser;
	$fsUser = $bot;
	try {
		fsSave( $robotOnly, $source );
		fsFlush();
	} finally {
		$fsUser = $human;
	}
};
if (getenv('WD_TEST_LITERAL_FILE_CLASS') === '1') {
	if (getenv('CI') !== 'true' || getenv('GITHUB_ACTIONS') !== 'true' ||
		!$httpEnabled || $language !== 'fr' || getenv('WD_TEST_PARENT_FILE_RETENTION') !== '1') {
		throw new RuntimeException('Explicit disposable French literal class fixture required');
	}
	require __DIR__ . '/argumentGraphLiteralFileClassHttp.php';
	return;
}
if ( getenv( 'WD_TEST_PARENT_FILE_RETENTION' ) === '1' ) {
	require __DIR__ . '/argumentGraphParentFileRetention.php';
	return;
}
$originalEpoch = $epoch;
$robotEdit( $argument( '|summary=Unrelated actual edit one' ) );
check( !$hit( $b ) && !$admit( $proof ), 'Dirty graph vetoes original proof' );
$commit();
if ( $httpLab ) {
	$httpLab->uncachedSnapshot( $b, [ $alpha, $beta ] );
	$httpLab->readApi( $b, 'vector', 'parser', 'targeted-dirty' );
	$commit();
}
$epoch = $repair();
check( $epoch > $originalEpoch, 'Real independent edit advanced generation' );
same( $rev, (int)$cachedPage( $b )->getLatest(), 'Independent edit did not revise subject' );
same( $touched, (string)$cachedPage( $b )->getTouched(), 'Independent edit did not touch subject' );
check( !$admit( $legacy ), 'Old v2 cannot cross generation' );
check( !GraphRenderCache::admits( $proof, $childTitle, $id, $rev, '20000101000000', 'page-view' ),
	'Matching v3 digest still requires exact outer touched identity after an epoch change' );
$incomplete = $proof;
array_pop( $incomplete['nodes'] );
check( !$admit( $incomplete ), 'A truncated witness cannot cross generations' );
$bad = $proof;
$bad['reverse_sha256'] = str_repeat( '0', 64 );
check( !$admit( $bad ), 'Wrong digest cannot cross generation' );
$bad['reverse_sha256'] = 'malformed';
check( !$admit( $bad ), 'Malformed proof refused' );
$replayed = $hit( $b );
check( $replayed instanceof ParserOutput, 'Actual original ParserCache readmitted' );
same( $proof, $replayed->getExtensionData( GraphRenderCache::DATA_KEY ), 'Original proof persisted unchanged' );
same( $original->getText(), $replayed->getText(), 'Original ParserCache bytes retained' );
check( !$hit( $portalName ), 'Recent portal remains conservatively epoch-bound' );
$isolated = $hit( $orphan );
check( $isolated instanceof ParserOutput, 'Unrelated edit preserves actual isolated argument' );
same( $orphanProof, $isolated->getExtensionData( GraphRenderCache::DATA_KEY ), 'Original zero-parent proof preserved' );
$replayedCli = $fragment();
same( 'fragment-cache', $replayedCli['source'], 'Actual direct CLI fragment retained' );
same( $cli['html'], $replayedCli['html'], 'Original CLI fragment bytes retained' );
$commit();
if ( $httpLab ) {
	same( $html, $httpLab->targetedHtmlSnapshot( $b ), 'Both HTML variants retain exact bytes across real edit' );
	foreach ( [ 'vector', 'minerva' ] as $skin ) {
		$next = $httpLab->readApi( $b, $skin, 'fragment-cache', 'targeted-unrelated-direct' );
		same( $api['html'], $next['html'], 'Direct API bytes retained' );
	}
	same( $files, $httpLab->targetedFragmentFiles( $b ), 'Direct HTTP fragment file unchanged' );
	$httpLab->expireTargetedDirectReading( $b );
	$expiredFiles = $httpLab->targetedFragmentFiles( $b );
	$httpLab->setFlag( 'allow-reading-cookies', true );
	try {
		$httpLab->readApi( $b, 'minerva', 'parser', 'targeted-expired-direct-cookie',
			[ 'Cookie: _ga=fixture' ] );
		same( $expiredFiles, $httpLab->targetedFragmentFiles( $b ), 'Expired cookie replay cannot fill or extend a direct fragment' );
	} finally { $httpLab->setFlag( 'allow-reading-cookies', false ); }
	$httpLab->readApi( $b, 'vector', 'parser', 'targeted-expired-direct' );
	$httpLab->readApi( $b, 'minerva', 'fragment-cache', 'targeted-expired-direct-rebuilt' );
	$derived = $httpLab->targetedDerived( $b );
	$derivedFiles = $httpLab->targetedFragmentFiles( $b );
	check( $derivedFiles !== [], 'Derived fragment file exists' );
	$robotEdit( $argument( '|summary=Unrelated actual edit two' ) );
	check( !$admit( $proof ), 'Second dirty graph still vetoes original proof' );
	$commit();
	$epoch = $repair();
	same( $html, $httpLab->targetedHtmlSnapshot( $b ), 'Both HTML variants survive second generation' );
	foreach ( [ 'vector', 'minerva' ] as $skin ) {
		$next = $httpLab->readApi( $b, $skin, 'fragment-cache', 'targeted-unrelated-derived' );
		same( $derived['html'], $next['html'], 'Derived API bytes retained across second edit' );
	}
	same( $derivedFiles, $httpLab->targetedFragmentFiles( $b ), 'Derived HTTP fragment file unchanged' );
}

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
	check( !$hit( $b ) && !$admit( $proof ), 'Permission veto survives cross-generation proof' );
	$commit();
} finally { $deny = null; }
if ( $httpLab ) {
	$httpLab->setFlag( 'deny-parent', true );
	try {
		$httpLab->closed( $b, [ $alpha, $beta ], 'wk-graph-navigation-unavailable' );
		$httpLab->readApi( $b, 'vector', 'parser', 'targeted-permission-veto' );
	} finally { $httpLab->setFlag( 'deny-parent', false ); }
	same( $html, $httpLab->targetedHtmlSnapshot( $b ), 'Restoring public access recovers original HTML' );
}
check( $admit( $proof ), 'Restored public permission readmits original proof' );
$commit();
// The current certificate, not the original proof or its digest,
// authorizes replay after a generation change.
$db->update( Journal::TABLE, [ 'wagc_valid_until' => time() - 1 ],
	[ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ], __METHOD__ );
$commit();
check( !$admit( $proof ) && !$hit( $b ), 'Expired current certificate vetoes cross-generation proof' );
$commit();
same( $epoch, $publish(), 'Ordinary lease renewal preserves current generation' );
check( $admit( $proof ), 'Fresh certificate permits unchanged witness' );
$wrongContract = $proof;
$wrongContract['contract'] = str_repeat( '0', 64 );
check( !$admit( $wrongContract ), 'Reverse witness never crosses reader contract' );
$commit();

$robotEdit( $argument( $field( 'Justification', $b ) . '|summary=New parent outside original closure' ) );
check( !$admit( $proof ), 'Dirty new relation vetoes original proof' );
$commit();
$epoch = $repair();
same( $rev, (int)$cachedPage( $b )->getLatest(), 'New relation did not revise child' );
$new = GraphParentNavigation::observeCurrent( $id, $childTitle->getDBkey(), $rev, $language, $contract );
same( 'candidate', $new['status'], 'Independent recursive reader is current' );
$newId = (int)$cachedPage( $robotOnly )->getId();
check( in_array( $newId, array_column( $new['cache_witness'], 'id' ), true ) &&
	!in_array( $newId, array_column( $proof['nodes'], 'id' ), true ),
	'New incoming parent was absent from the original witness' );
check( !$admit( $proof ) && !$hit( $b ), 'New parent refuses persisted original ParserCache' );
$commit();
$next = $fragment();
same( 'parser', $next['source'], 'New parent requires a fresh direct fragment' );
$commit();
if ( $httpLab ) {
	$httpLab->warm( $b, [ $alpha, $beta, $robotOnly ] );
	$httpLab->readApi( $b, 'vector', 'parser', 'targeted-new-parent' );
	$httpLab->readApi( $b, 'minerva', 'fragment-cache', 'targeted-new-parent-reused' );
}
$isolated = $hit( $orphan );
check( $isolated instanceof ParserOutput, 'New parent of another argument leaves isolated proof intact' );
same( $orphanProof, $isolated->getExtensionData( GraphRenderCache::DATA_KEY ), 'Isolated proof still has original bytes' );
$commit();
$robotEdit( $argument( $field( 'Justification', $orphan ) . '|summary=First parent of an isolated argument' ) );
check( !$hit( $orphan ), 'Dirty relation vetoes isolated argument' );
$commit();
$epoch = $repair();
same( (int)$orphanPage->getLatest(), (int)$cachedPage( $orphan )->getLatest(),
	'First parent does not revise the previously isolated argument' );
check( !$hit( $orphan ), 'First parent invalidates the formerly empty navigation cache' );
$commit();
echo json_encode( [
	'type' => 'targeted-cache-replay', 'language' => $language, 'status' => 'pass',
	'production_authority' => false, 'actual_parser_cache' => true, 'actual_cli_fragment' => true,
	'actual_http_vector_minerva' => $httpEnabled, 'actual_http_direct_derived_fragments' => $httpEnabled,
	'original_generation' => $originalEpoch, 'final_generation' => $epoch,
], JSON_THROW_ON_ERROR ) . "\n";
