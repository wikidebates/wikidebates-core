<?php

/** Opt-in isolated test; default strict graph replay tests remain unchanged. */
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\Reading\GraphFileRetention;
use MediaWiki\Title\Title;

if ( getenv( 'WD_TEST_PARENT_FILE_RETENTION' ) !== '1' ||
	getenv( 'WD_TEST_TARGETED_REPLAY' ) !== '1' ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
	!getenv( 'WD_TEST_MARIADB_SOCKET' ) || !$httpEnabled ) {
	throw new RuntimeException( 'Explicit disposable retained-file HTTP fixture required' );
}
// Exercise the SQL predicate separately; only fileAdmitted() may call it
// in serving code, after verifying the original publication MAC.
$predicate = new ReflectionMethod( GraphFileRetention::class, 'admitsStamp' );
$retain = static fn ( array $stamp ): bool => $predicate->invoke(
	null, $stamp, $childTitle, $id, $rev, $touched, 'page-view' );
check( $retain( $proof ), 'The direct file policy also admits the original clean generation' );
$before = $httpLab->parentRetentionSnapshot( $b, true );
$directFiles = $httpLab->targetedFragmentFiles( $b );
// Same process, same proof, real PRIMARY connection. Compare only the
// validation predicates, not total HTTP latency or file/HMAC I/O.
$paired = [ 'strict' => [], 'file' => [] ];
for ( $i = 0; $i < 40; $i++ ) {
	$order = $i % 2 ? [ 'file' => $retain, 'strict' => $admit ] : [ 'strict' => $admit, 'file' => $retain ];
	foreach ( $order as $name => $validator ) {
		$start = hrtime( true );
		check( $validator( $proof ), 'Both validators admit the same fresh proof' );
		$paired[$name][] = ( hrtime( true ) - $start ) / 1000;
	}
}
$stats = static function ( array $times ): array {
	sort( $times, SORT_NUMERIC );
	return [ 'n' => count( $times ), 'median_us' => round( ( $times[19] + $times[20] ) / 2, 2 ),
		'p95_us' => round( $times[37], 2 ) ];
};
echo 'WD_PARENT_FILE_VALIDATION_COST ' . json_encode( [
	'language' => $language, 'nodes' => count( $proof['nodes'] ),
	'strict' => $stats( $paired['strict'] ), 'file' => $stats( $paired['file'] ),
	'predicate_only' => true, 'production_authority' => false,
], JSON_THROW_ON_ERROR ) . "\n";
$commit();
$oldParent = $cachedPage( $beta );
$oldParentId = (int)$oldParent->getId();
$oldParentRev = (int)$oldParent->getLatest();

fsSave( $beta, $debate() );
fsFlush();
$commit();
check( !$hit( $b ) && !$retain( $proof ), 'Dirty graph closes strict and retention admission' );
$commit();
$epoch = $repair();
same( $rev, (int)$cachedPage( $b )->getLatest(), 'Parent edit does not revise child' );
same( $touched, (string)$cachedPage( $b )->getTouched(), 'Parent edit does not touch child' );
check( !$hit( $b ) && !$admit( $proof ) && $retain( $proof ), 'Only retained-file policy allows original witness' );
$commit();
$registered = $render( $childSource, 'page-view', true );
check( $shows( $registered, $alpha ) && !$shows( $registered, $beta ), 'Registered parser sees corrected parents' );
$commit();
same( $before, $httpLab->parentRetentionSnapshot( $b ), 'All three original HTML files are physically unchanged' );
same( $api['html'], $httpLab->readApi( $b, 'minerva', 'fragment-cache', 'parent-retained-direct' )['html'],
	'Existing HTTP direct fragment retained' );
same( $directFiles, $httpLab->targetedFragmentFiles( $b ), 'Direct HTTP fragment bytes, inode and mtime unchanged' );
same( $cli['html'], $fragment()['html'], 'Original direct CLI fragment remains readable' );
same( 'fragment-cache', $fragment()['source'], 'Actual direct CLI file hit' );
$httpLab->parentRetentionFreshView( $b, [ $alpha ], [ $beta ] );
$commit();
// Use a separate real template so the existing reviewed literal model
// inventory and subsequent graph/editorial fixture remain unchanged.
$witnessName = 'Template:WD retained source witness';
$witnessTitle = Title::newFromText($witnessName);
fsSave($witnessName, 'WD original public template bytes');
fsFlush();
$commit();
$sourceOutput = $render('{{' . $witnessName . '}}');
$commit();
$sourceWitness = \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($sourceOutput);
check(is_array($sourceWitness) && count($sourceWitness) === 1,
	'Real ParserOutput records the original transclusion');
$originalTemplateRevision = $sourceWitness[0]['revision'];
same($witnessTitle->getDBkey(), $sourceWitness[0]['title'], 'Native template name');
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($sourceWitness),
	'Original template is public');
$commit();
fsSave($witnessName, 'WD updated public template bytes');
fsFlush();
$commit();
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($sourceWitness),
	'Ordinary template edit preserves the public historical revision');
$commit();
$deniedTemplate = $witnessTitle->getDBkey();
$denyTemplate = $services->getHookContainer()->scopedRegister('getUserPermissionsErrors',
	static function ($title, $user, $action, &$result) use ($deniedTemplate): bool {
		if ($action === 'read' && !$user->isRegistered() && $title->getNamespace() === NS_TEMPLATE &&
			$title->getDBkey() === $deniedTemplate) {
			$result = 'badaccess-group0';
			return false;
		}
		return true;
	});
try {
	check(!\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($sourceWitness),
		'Current permissions veto a previously public transclusion');
} finally { $denyTemplate = null; }
$commit();
$setTemplateVisibility = static function (int $value) use (
	$context, $human, $witnessName, $originalTemplateRevision, $commit
): void {
	$context->setUser($human);
	$list = \RevisionDeleter::createList('revision', $context, Title::newFromText($witnessName), [$originalTemplateRevision]);
	$status = $list->setVisibility(['value' => [\MediaWiki\Revision\RevisionRecord::DELETED_TEXT => $value],
		'comment' => 'Disposable retained transclusion regression']);
	check($status->isOK() && $status->successCount === 1, 'Real historical template RevDel');
	fsFlush();
	$commit();
};
$setTemplateVisibility(1);
try {
	check(!\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($sourceWitness),
		'Hidden historical template revision is refused even when latest remains public');
} finally { $setTemplateVisibility(0); }
$commit();
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($sourceWitness),
	'Restored historical visibility is public again');
$mediaOutput = clone $sourceOutput;
$mediaOutput->addImage('WD_fixture.png');
same(null, \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($mediaOutput),
	'Unsupported media dependency must not pretend to be a complete witness');
$commit();
if (Journal::pending($db) !== []) { $epoch = $repair(); }
$commit();
echo "WD_FILE_TRANSCLUSION_WITNESS=PASS\n";
// Compare the real legacy reverse predicate plus the independent
// historical source check with the same input to the unified predicate.
// Test-only reflection: production always authenticates the original seal.
$separate = static fn (): bool =>
	\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($sourceWitness) && $retain($proof);
$combined = static fn (): bool => $predicate->invoke(null, $proof, $childTitle,
	$id, $rev, $touched, 'page-view', null, $sourceWitness);
$pairedSources = ['separate' => [], 'combined' => []];
for ($i = 0; $i < 40; $i++) {
	$order = $i % 2 ? ['combined' => $combined, 'separate' => $separate] :
		['separate' => $separate, 'combined' => $combined];
	foreach ($order as $name => $validator) {
		$start = hrtime(true);
		check($validator(), 'Same actual historical template and reverse witness admitted');
		$pairedSources[$name][] = (hrtime(true) - $start) / 1000;
	}
}
echo 'WD_UNIFIED_FILE_VALIDATION_COST ' . json_encode([
	'language' => $language, 'nodes' => count($proof['nodes']), 'sources' => count($sourceWitness),
	'separate' => $stats($pairedSources['separate']), 'combined' => $stats($pairedSources['combined']),
	'predicate_only' => true, 'explicit_selects' => ['separate' => 4, 'combined' => 2],
	'production_authority' => false,
], JSON_THROW_ON_ERROR) . "\n";
$commit();
$badSource = $sourceWitness;
$badSource[0]['pageid'] = $id;
check(!$predicate->invoke(null, $proof, $childTitle, $id, $rev, $touched, 'page-view', null, $badSource),
	'Combined predicate rejects an incorrect source page identity');
$commit();
echo "WD_UNIFIED_FILE_VALIDATION=PASS\n";
// Created portals are graph-independent but NOT source-independent:
// the original author's identity/date come from the first revision.
$creationOutput = $render('{{#recentdebates:created|publish=no}}');
$commit();
$creationWitness = \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($creationOutput);
check(is_array($creationWitness) && $creationWitness !== [], 'Created portal records actual historical and current sources');
$betaLatest = (int)$cachedPage($beta)->getLatest();
check($betaLatest !== $oldParentRev, 'Created portal fixture includes an edited debate');
$betaSources = array_values(array_filter($creationWitness,
	static fn(array $source): bool => $source['pageid'] === $oldParentId));
same([$oldParentRev, $betaLatest], array_column($betaSources, 'revision'),
	'Created portal witnesses both the original author and the latest public identity');
$commit();
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($creationWitness),
	'Original creation sources are public');
$commit();
$creatorVisibility = static function (int $value) use ($context, $human, $beta, $oldParentRev, $commit): void {
	$context->setUser($human);
	$list = \RevisionDeleter::createList('revision', $context, Title::newFromText($beta), [$oldParentRev]);
	$status = $list->setVisibility(['value' => [\MediaWiki\Revision\RevisionRecord::DELETED_USER => $value],
		'comment' => 'Disposable retained creation author regression']);
	check($status->isOK() && $status->successCount === 1, 'Real historical creation author RevDel');
	fsFlush();
	$commit();
};
$creatorVisibility(1);
try {
	check(!\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($creationWitness),
		'Original author suppression vetoes a historical creation list');
} finally { $creatorVisibility(0); }
$commit();
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($creationWitness),
	'Restored historical author visibility permits the original witness');
$commit();
if (Journal::pending($db) !== []) { $epoch = $repair(); }
$commit();
$rankingOutput = $render('{{#recentdebates:active|publish=no}}');
$rankingWitness = \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($rankingOutput);
check(is_array($rankingWitness) && $rankingWitness !== [], 'Actual ranking records historical and graph sources');
$commit();
$humanSources = iterator_to_array(
	\MediaWiki\Extension\Wikidebates\RecentDebatePortal::scanHumanSourceRows($services,
		\MediaWiki\Extension\Wikidebates\RecentDebatePortal::names($language)), false);
$parentId = (int)$cachedPage($a)->getId();
$parentHuman = array_values(array_filter($humanSources,
	static fn(array $source): bool => $source['id'] === $parentId));
same(1, count($parentHuman), 'One actual human source for bot-edited argument');
$humanRevision = $parentHuman[0]['human_revision'];
$latestRevision = $parentHuman[0]['revision'];
check($humanRevision !== $latestRevision, 'Actual human source predates the latest bot revision');
$rankingParentSources = array_column(array_filter($rankingWitness,
	static fn(array $source): bool => $source['pageid'] === $parentId), 'revision');
check(in_array($humanRevision, $rankingParentSources, true) &&
	in_array($latestRevision, $rankingParentSources, true), 'Ranking witnesses both historical human and current graph revisions');
$commit();
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($rankingWitness),
	'Original ranking sources are public');
$commit();
$humanVisibility = static function (int $value) use ($context, $human, $a, $humanRevision, $commit): void {
	$context->setUser($human);
	$list = \RevisionDeleter::createList('revision', $context, Title::newFromText($a), [$humanRevision]);
	$status = $list->setVisibility(['value' => [\MediaWiki\Revision\RevisionRecord::DELETED_USER => $value],
		'comment' => 'Disposable retained ranking historical author regression']);
	check($status->isOK() && $status->successCount === 1, 'Real historical human revision RevDel');
	fsFlush();
	$commit();
};
$humanVisibility(1);
try {
	check(!\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($rankingWitness),
		'Original human ranking source suppression refuses the original manifest');
	same($latestRevision, (int)$cachedPage($a)->getLatest(), 'Historical suppression leaves current revision unchanged');
} finally { $humanVisibility(0); }
$commit();
check(\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic($rankingWitness),
	'Restored historical human ranking source permits original manifest');
$commit();
if (Journal::pending($db) !== []) { $epoch = $repair(); }
$commit();
echo "WD_RANKING_HISTORICAL_SOURCE_WITNESS=PASS\n";
$combinedOutput = clone $creationOutput;
\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::recordDynamic($combinedOutput, null);
\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::recordDynamic($combinedOutput, $creationWitness);
same(null, \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($combinedOutput),
	'An unsupported dynamic dependency cannot be erased by a later supported reader');
$commit();
echo "WD_CREATED_PORTAL_SOURCE_WITNESS=PASS\n";
// A separate ordinary main-namespace page has no reverse/ranking witness.
// Create it after the fixed initial graph inventory has been checked.
$neutralFileName = 'WD retained neutral content';
$neutralDerivedName = 'WD retained neutral derived';
$neutralText = "== Summary ==\nWD ordinary retained neutral text. WD graph readable summary (neutral fixture).\n" .
	"WD config marker: {{SITENAME}}.\n== Parent debates ==\nNo graph dependencies.";
fsSave($neutralFileName, $neutralText);
fsSave($neutralDerivedName, $neutralText);
fsFlush();
$commit();
if (Journal::pending($db) !== []) { $epoch = $repair(); }
$commit();
$createdFileName = 'WD retained creation portal';
$rankingFileName = 'WD retained ranking portal';
$sharedFileName = 'WD retained shared profile';
fsSave($sharedFileName, $neutralText);
$portalText = "== Summary ==\nWD graph readable summary (portal fixture).\n";
fsSave($createdFileName, $portalText . '{{#recentdebates:created|publish=no}}' . "\n== Parent debates ==\nPortal.");
fsSave($rankingFileName, $portalText . '{{#recentdebates:created|publish=no}}' . "\n" .
	'{{#recentdebates:modified|publish=no}}' . "\n" . '{{#recentdebates:active|publish=no}}' .
	"\n== Parent debates ==\nPortal.");
fsFlush();
$commit();
if (Journal::pending($db) !== []) { $epoch = $repair(); }
$commit();
$httpLab->parentRetentionAcrossRelease( $b, $beta, $neutralFileName, $neutralDerivedName,
	$createdFileName, $rankingFileName, $a, $sharedFileName, [
		$createdFileName => [$oldParentId, $oldParentRev, $creatorVisibility],
		$rankingFileName => [$parentId, $humanRevision, $humanVisibility],
	], static function () use ($db, $repair, $commit): void {
		if (Journal::pending($db) !== []) { $repair(); }
		same([], Journal::pending($db), 'Source visibility or edit repaired before file admission');
		$commit();
	}, static function () use ($services, $context, $human, $a, $b, $argument, $field, $cachedPage, $commit): void {
		$context->setUser($human);
		$before = (int)$cachedPage($a)->getLatest();
		$revision = $services->getRevisionLookup()->getRevisionById($before);
		$content = $revision?->getContent(\MediaWiki\Revision\SlotRecord::MAIN);
		check($content instanceof \MediaWiki\Content\WikitextContent, 'Actual ranking source wikitext');
		same($argument($field('Justification', $b) . '|summary=Robot edit'), $content->getText(),
			'Exact original literal argument source');
		$commit();
		// Modify a genuine field inside the supported literal model. An
		// outer HTML comment is not a valid native graph source shape.
		fsSave($a, $argument($field('Justification', $b) . '|summary=WD dynamic source revision change'));
		fsFlush();
		$commit();
		check((int)$cachedPage($a)->getLatest() !== $before, 'Actual new public ranking source revision');
		$commit();
	} );
$commit();

$denied = Title::newFromText( $beta )->getDBkey();
$deny = $services->getHookContainer()->scopedRegister( 'getUserPermissionsErrors',
	static function ( $title, $user, $action, &$result ) use ( $denied ): bool {
		if ( $action === 'read' && !$user->isRegistered() && $title->getDBkey() === $denied ) {
			$result = 'badaccess-group0';
			return false;
		}
		return true;
	} );
try {
	check( !$retain( $proof ), 'Even former parent permission vetoes retained witness' );
} finally { $deny = null; }
$commit();
$httpLab->parentRetentionDeniedTitle( $beta );
try {
	$securityRefusals = $httpLab->parentRetentionSecurityRefusal( $b, $beta, 'former-parent-denied' );
} finally {
	$httpLab->parentRetentionDeniedTitle( null );
}
$commit();

// Use the real native RevDel list, logging, CAS update and postcommit
// visibility hook rather than substituting a direct SQL update.
$visibilityEvents = [];
$observeVisibility = $services->getHookContainer()->scopedRegister( 'ArticleRevisionVisibilitySet',
	static function ( $title, $ids, $changes ) use ( &$visibilityEvents, $oldParentRev ): void {
		if ( in_array( $oldParentRev, $ids, true ) ) {
			$visibilityEvents[] = $changes[$oldParentRev];
		}
	} );
$setVisibility = static function ( int $value ) use (
	$context, $human, $beta, $oldParentRev, $oldParentId, $services, $db, $commit
): void {
	$title = Title::newFromText( $beta );
	$context->setUser( $human );
	$list = \RevisionDeleter::createList( 'revision', $context, $title, [ $oldParentRev ] );
	$status = $list->setVisibility( [
		'value' => [ \MediaWiki\Revision\RevisionRecord::DELETED_TEXT => $value ],
		'comment' => 'Disposable former-parent visibility regression',
	] );
	check( $status->isOK() && $status->successCount === 1, 'Native historical RevDel succeeds' );
	fsFlush();
	$commit();
	same( $value, (int)$db->newSelectQueryBuilder()->select( 'rev_deleted' )->from( 'revision' )
		->where( [ 'rev_id' => $oldParentRev, 'rev_page' => $oldParentId ] )->caller( __METHOD__ )->fetchField(),
		'Actual historical visibility persisted' );
	$commit();
};
$setVisibility( 1 );
if ( Journal::pending( $db ) !== [] ) { $epoch = $repair(); }
$commit();
check( !$retain( $proof ), 'Original historical source visibility veto survives new public revision' );
$commit();
$securityRefusals += $httpLab->parentRetentionSecurityRefusal( $b, $beta, 'former-parent-historical-revdel' );
$setVisibility( 0 );
$observeVisibility = null;
same( [ [ 'oldBits' => 0, 'newBits' => 1 ], [ 'oldBits' => 1, 'newBits' => 0 ] ],
	$visibilityEvents, 'Real native postcommit visibility hooks observed' );
if ( Journal::pending( $db ) !== [] ) { $epoch = $repair(); }
$commit();
check( $retain( $proof ), 'Restoring public source recovers original eligibility' );
same( 8, $securityRefusals, 'Actual three HTML and one API refusals for each safety case' );
$bad = $proof;
$bad['contract'] = str_repeat( '0', 64 );
check( !$retain( $bad ) && !$retain( $portalProof ) && !$retain( $legacy ), 'No cross-contract, recent or v2 fallback' );
$bad = $proof;
$bad['nodes'] = array_values( array_filter( $bad['nodes'], static fn ( $node ) => $node['id'] !== $id ) );
check( !$retain( $bad ), 'Missing subject refuses retention' );
$bad = $proof;
$bad['nodes'][] = $bad['nodes'][0];
check( !$retain( $bad ), 'Duplicate node refuses retention' );
$db->update( Journal::TABLE, [ 'wagc_valid_until' => time() - 1 ],
	[ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ], __METHOD__ );
$commit();
check( !$retain( $proof ), 'Expired current certificate refuses retention' );
$publish();
$commit();
same( $before, $httpLab->parentRetentionSnapshot( $b ), 'Restored public safety retains original HTML' );
$tamperCases = $httpLab->parentRetentionTamper( $b, $oldParentId );
same( 14, $tamperCases, 'Seven actual HTML/local and seven direct Reading refusals' );
same( $before, $httpLab->parentRetentionSnapshot( $b ), 'Untampered files still hit after refusal tests' );
$httpLab->parentRetentionNoNewDerived( $b );
$httpLab->readApi( $b, 'vector', 'parser', 'parent-retained-fresh-fragment' );
$commit();

// A real subject edit must regenerate all files, after which an already
// derived fragment can retain its original source deadline across an edit
// of another parent. The earlier stale file never certifies a new fragment.
fsSave( $b, $argument( '|summary=WD graph readable summary changed' ) );
fsFlush();
$commit();
$epoch = $repair();
check( !$retain( $proof ), 'Own page edit rejects the original retained witness' );
$commit();
$httpLab->warm( $b, [ $alpha, 'WD graph readable summary changed' ], [ $beta ] );
$nextHtml = $httpLab->parentRetentionSnapshot( $b, true );
check( $before !== $nextHtml, 'Own page revision produces different files' );
$derived = $httpLab->targetedDerived( $b );
$derivedFiles = $httpLab->targetedFragmentFiles( $b );
check( $derivedFiles !== [], 'New strict HTML-derived fragment exists' );
$commit();

// Actual ordinary parent rename, not a change to the cached child.
$oldAlpha = Title::newFromText( $alpha );
$alphaId = (int)$oldAlpha->getArticleID();
$newAlphaName = 'WD graph retained renamed parent';
$newAlpha = Title::newFromText( $newAlphaName );
$subjectBeforeMove = $cachedPage( $b );
$move = $services->getMovePageFactory()->newMovePage( $oldAlpha, $newAlpha )
	->move( $human, 'Disposable parent retention rename', true );
check( $move->isOK(), 'Real parent move succeeds' );
fsFlush();
Title::clearCaches();
$commit();
$epoch = $repair();
same( $alphaId, (int)$cachedPage( $newAlphaName )->getId(), 'Moved parent keeps its stable ID' );
same( (int)$subjectBeforeMove->getLatest(), (int)$cachedPage( $b )->getLatest(),
	'Renaming the parent does not revise the child' );
$commit();
same( $nextHtml, $httpLab->parentRetentionSnapshot( $b ), 'Parent rename retains exact HTML and local hits' );
same( $derived['html'], $httpLab->readApi( $b, 'vector', 'fragment-cache', 'parent-renamed-derived' )['html'],
	'Parent rename retains original derived Reading' );
same( $derivedFiles, $httpLab->targetedFragmentFiles( $b ), 'Parent rename leaves fragment files unchanged' );
$httpLab->parentRetentionFreshView( $b, [ $newAlphaName, 'WD graph readable summary changed' ], [ $alpha, $beta ] );
$commit();

$childNow = $cachedPage( $b );
\MediaWiki\Extension\Wikidebates\ArgumentRelationRefresh::invalidateParentNavigation( $childTitle );
$commit();
check( !$hit( $b ), 'Navigation-only invalidation deletes ParserCache options' );
same( (string)$childNow->getTouched(), (string)$cachedPage( $b )->getTouched(),
	'Navigation-only invalidation does not touch the child' );
$commit();
same( $nextHtml, $httpLab->parentRetentionSnapshot( $b ), 'Navigation-only invalidation preserves HTML' );
same( $derivedFiles, $httpLab->targetedFragmentFiles( $b ), 'Navigation-only invalidation preserves Reading' );
fsSave( $newAlphaName, $debate() );
fsFlush();
$commit();
$epoch = $repair();
same( $nextHtml, $httpLab->parentRetentionSnapshot( $b ), 'Second parent edit retains all new subject files' );
same( $derived['html'], $httpLab->readApi( $b, 'vector', 'fragment-cache', 'parent-retained-derived' )['html'],
	'Existing derived fragment is retained after a parent edit' );
same( $derivedFiles, $httpLab->targetedFragmentFiles( $b ), 'Derived source deadline and file bytes unchanged' );
$tamperCases += $httpLab->parentRetentionTamper( $b, $alphaId, true );
same( 21, $tamperCases, 'Actual tamper refusals including derived Reading' );
// Deliberate misses during the tamper tests republish scratch fragments
// and may advance the store's known marker. The restored original payload,
// generation, locks and deadline must still be identical.
$afterTamper = $httpLab->targetedFragmentFiles( $b );
same( array_keys( $derivedFiles ), array_keys( $afterTamper ), 'No extra fragment files after tamper tests' );
foreach ( $derivedFiles as $path => $originalFacts ) {
	$actualFacts = $afterTamper[$path];
	if ( basename( $path ) === 'known' ) {
		same( array_slice( $originalFacts, 0, 2 ), array_slice( $actualFacts, 0, 2 ),
			'Known marker retains content and inode' );
		check( $actualFacts[2] >= $originalFacts[2], 'Known marker may advance after a deliberate regeneration' );
	} else {
		same( $originalFacts, $actualFacts, 'Original fragment payload, generation and locks restored unchanged' );
	}
}
$httpLab->parentRetentionFreshView( $b, [ 'WD graph readable summary changed' ], [ $alpha, $newAlphaName, $beta ] );
$commit();

// A new root is added to the existing parent after a scoped shared
// publication. Test the combination, not two independent features.
$httpLab->parentRetentionSharedProfile( $b, static function () use (
	$beta, $debate, $field, $roles, $a, $b, $cachedPage, $commit, $repair, $httpLab
): void {
	$subject = $cachedPage( $b );
	$commit();
	// Use the other native debate role: a genuine new relation, not an
	// identical manual revert or an unsupported outer literal comment.
	fsSave( $beta, $debate( $field( $roles[0], $a ) ) );
	fsFlush();
	$commit();
	$repair();
	same( (int)$subject->getLatest(), (int)$cachedPage( $b )->getLatest(), 'New root does not revise the subject' );
	same( (string)$subject->getTouched(), (string)$cachedPage( $b )->getTouched(), 'New root does not touch the subject' );
	$commit();
	$httpLab->parentRetentionFreshView( $b, [ $beta, 'WD graph readable summary changed' ], [] );
} );
$commit();
if (getenv('WD_TEST_FILE_SOURCE_PUBLICATION') === '1') {
	// Keep the earlier neutral files for the independent lifecycle test.
	// The scoped fixture owns only this new nonpilot control and the
	// subject that the immediately following source fixture rebuilds.
	$scopedControl = 'WD retained scoped control';
	fsSave($scopedControl, $neutralText);
	fsFlush();
	$commit();
	if (Journal::pending($db) !== []) { $repair(); }
	$commit();
	$httpLab->parentRetentionScopedPublication($b, $scopedControl);
	$commit();
	$httpLab->parentRetentionSourcePublication($b, (int)$human->getId(),
		static function (bool $repaired = false) use ($db, $commit, $repair, $publish): void {
			$commit();
			if ($repaired) {
				same([], Journal::pending($db), 'Independent worker drained the actual journal');
				$commit();
				$publish();
			} elseif (Journal::pending($db) !== []) {
				$repair();
			}
			$commit();
			Title::clearCaches();
		});
	$commit();
}

echo 'WD_PARENT_FILE_RETENTION ' . json_encode( [
	'language' => $language, 'parent_only_edits' => 2,
	'parent_rename_retained' => true,
	'navigation_only_invalidation_retained' => true,
	'direct_sealed_file_policy' => true,
	'three_exact_http_and_cli_variants_retained' => true,
	'original_file_hash_inode_mtime_preserved' => true,
	'http_direct_and_derived_fragments_retained' => true,
	'cli_direct_retained' => true, 'registered_parser_fresh' => true,
	'ordinary_bypass_fresh' => true, 'strict_parser_unchanged' => true,
	'new_derived_from_stale_refused' => true, 'own_edit_rebuilds' => true,
	'historical_visibility_permission_contract_expiry_veto' => true,
	'publication_seal_tamper_refusals' => $tamperCases,
	'actual_permission_and_native_revdel_refusals' => $securityRefusals,
	'native_visibility_hook_events' => count( $visibilityEvents ),
	'unsealed_legacy_stale_refused' => true,
	'production_authority' => false,
], JSON_THROW_ON_ERROR ) . "\n";
