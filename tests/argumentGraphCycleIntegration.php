<?php

/**
 * Exercise the two formerly separate PRs on the same real wiki.
 * Only disposable MariaDB; the test checkpoint is not a production authority.
 */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'Expected fr/en and disposable MariaDB' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentCycleGuard;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCycleProof;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCycleAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInstallation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
same( 'mysql', $db->getType(), 'Disposable MariaDB adapter' );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$user = User::newSystemUser( 'WD integrated cycle fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$context = RequestContext::getMain();
$context->setUser( $user );
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Integrated graph cycle fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	$flush();
	return $revision;
};
// PageUpdater must retain the graph write fence in its real save transaction.
$nativeSave = static function ( Title $title, string $text ) use ( $db, $services, $user, $flush ): bool {
	$ok = $db->doAtomicSection( __METHOD__, static function () use ( $services, $user, $title, $text ): bool {
		$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable SQL cycle proof save' ) );
		return $updater->wasSuccessful() && $updater->wasRevisionCreated();
	} );
	$flush();
	return $ok;
};
$wrap = static fn ( string $body ): string => '<noinclude>Fixture</noinclude><includeonly>' . $body . '</includeonly>';
$save( Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] ),
	$wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' ) );
$model = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $map ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $map['template'] ) ), $model );
}
$argument = static fn ( string $fields = '' ): string => '{{' . $config['argumentTemplate'] . $fields . '}}';
$field = static fn ( string $role, Title $target ): string =>
	'|' . $config['types'][$role]['parameter'] . '={{' . $config['types'][$role]['template'] .
	'|page=' . $target->getText() . '}}';
$validate = static fn ( Title $subject, ?string $before, string $after ): string =>
	ArgumentCycleGuard::validate( $context, $subject, $before, $after, $config );
$a = Title::newFromText( 'WD integration A' );
$b = Title::newFromText( 'WD integration B' );
$c = Title::newFromText( 'WD integration C' );
$leaf = Title::newFromText( 'WD integration leaf' );
$alias = Title::newFromText( 'WD integration alias' );
$missing = Title::newFromText( 'WD integration missing' );
$incoming = Title::newFromText( 'WD integration incoming' );
$wide = Title::newFromText( 'WD integration wide argument' );
$blank = $argument();
$ar = $save( $a, $blank );
$aliasRevision = $save( $alias, '#REDIRECT [[' . $a->getText() . ']]' );
$br = $save( $b, $argument( $field( 'Objection', $alias ) ) );
$cr = $save( $c, $argument( $field( 'Justification', $b ) ) );
$lr = $save( $leaf, $blank );
$ir = $save( $incoming, $argument( $field( 'Justification', $missing ) ) );
$wideList = '';
for ( $i = 0; $i < 251; $i++ ) {
	$wideList .= '{{' . $config['types']['Justification']['template'] . '|page=WD integration wide missing ' . $i . '}}';
}
$wideText = $argument( '|' . $config['types']['Justification']['parameter'] . '=' . $wideList );
$wr = $save( $wide, $wideText );
$aid = $ar->getPageId();
$bid = $br->getPageId();
$cid = $cr->getPageId();
$lid = $lr->getPageId();

$toCycle = $argument( $field( 'Justification', $c ) );
$toLeaf = $argument( $field( 'Objection', $leaf ) );
same( false, GraphStore::available( $db ), 'Ordinary edits do not create SQL tables' );
same( 'cycle', $validate( $a, $blank, $toCycle ), 'Literal guard works without SQL' );
same( 'ok', $validate( $a, $blank, $toLeaf ), 'Safe literal edit works without SQL' );
same( 'cycle', $validate( $missing, null, $argument( $field( 'Objection', $incoming ) ) ),
	'Prospective missing subject must not be reduced to a missing SQL row' );
$commit();

$owner = new GraphInstallation( $db, str_repeat( 'c', 32 ) );
$owner->acquire();
try {
	$owner->configure();
	$owner->install();
	foreach ( [ $aid, $bid, $cid, $lid, $ir->getPageId(), $wr->getPageId() ] as $id ) {
		$source = GraphStore::preparePage( $id, false, true );
		check( GraphStore::actionable( $source ), 'Fresh source available' );
		$commit();
		check( in_array( GraphStore::applyPrepared( $source ), [ 'staged', 'unchanged-edges' ], true ),
			'Persistent graph source staged' );
		$commit();
	}

	// All added existing targets can be checked against one inverse CTE
	// rooted at the subject. Compare with the real literal edit contract.
	$walk = GraphTraversal::walk( $db, $aid, 'up', 1500 );
	same( 'candidate', $walk['status'], 'Single reverse CTE available' );
	same( false, $walk['authoritative'], 'Observation is not a save proof' );
	same( 1, $walk['distances'][$bid] ?? null, 'Alias resolves to actual subject' );
	same( 2, $walk['distances'][$cid] ?? null, 'Mixed role ancestry reaches proposed child' );
	same( false, isset( $walk['distances'][$lid] ), 'Unrelated leaf outside ancestry' );
	same( 'cycle', $validate( $a, $blank, $toCycle ), 'Cycle candidate agrees with live literal guard' );
	same( 'ok', $validate( $a, $blank, $toLeaf ), 'Unrelated candidate agrees with live literal guard' );
	$commit();

	// Observe full lexical parity against the *maintenance-only* domain
	// without enabling the public graph reader or the SQL writer.
	$runtime = GraphValidationContext::runtime();
	$installed = $owner->verifyInstalled();
	$commit();
	$maintenanceReview = [
		'language' => $language, 'campaign_id' => str_repeat( 'c', 32 ),
		'database_sha256' => $installed['database_sha256'],
		'capture_sha256' => $installed['capture']['metadata_sha256'],
		'schema_sha256' => $installed['schema_sha256'],
		'producer_runtime_sha256' => str_repeat( '3', 64 ),
		'maintenance_runtime_sha256' => $runtime['runtime_sha256'],
		'review_sha256' => str_repeat( '5', 64 ),
	];
	$maintenanceContract = GraphReadReview::maintenanceContract( $maintenanceReview, $language );
	check( $maintenanceContract !== null, 'Maintenance-only fixture descriptor' );
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $maintenanceContract, time() + 600, time() ),
		'Fixture maintenance-only seal' );
	$commit();
	same( false, GraphReadReview::enabled(), 'Web reader remains disabled during writer audit' );
	$audit = GraphCycleAudit::run( $context, 100000, 30, $commit, $maintenanceReview );
	same( 'literal-parity-observed', $audit['status'], 'Full real lexical parity against maintenance seal' );
	same( 'maintenance', $audit['checkpoint_domain'], 'Correct diagnostic seal domain' );
	same( null, $audit['reader_contract'], 'Maintenance cannot masquerade as reader approval' );
	same( false, $audit['write_authorized'], 'Even complete parity is not writer authority' );
	same( false, $audit['checkpoint_written'], 'Audit writes no checkpoint' );
	same( $epoch, Journal::epoch( $db ), 'Audit does not advance repair epoch' );
	$commit();
	$badReview = [ 'maintenance_runtime_sha256' => str_repeat( 'a', 64 ) ] + $maintenanceReview;
	$badAudit = GraphCycleAudit::run( $context, 100000, 30, $commit, $badReview );
	same( 'reviewed-runtime-mismatch', $badAudit['reason'], 'Drift refuses the writer audit' );
	$commit();
	$partial = GraphCycleAudit::run( $context, 1, 30, $commit, $maintenanceReview );
	same( 'page-budget', $partial['reason'], 'Partial lexical scan is never a successful audit' );
	$commit();
	$db->doAtomicSection( __METHOD__, static fn () => Journal::advance( $db, $epoch ) );
	$commit();

	// Fixture-only configured reader approval; it is not sufficient for
	// SQL writes and never leaves the disposable test process.
	$readerReview = [
		'language' => $language, 'campaign_id' => str_repeat( 'c', 32 ),
		'database_sha256' => str_repeat( '1', 64 ), 'capture_sha256' => str_repeat( '2', 64 ),
		'producer_runtime_sha256' => str_repeat( '3', 64 ), 'maintenance_runtime_sha256' => str_repeat( '4', 64 ),
		'review_sha256' => str_repeat( '5', 64 ), 'web_deployment_sha256' => str_repeat( '6', 64 ),
		'reader_review_sha256' => str_repeat( '7', 64 ), 'schema_sha256' => [
			Journal::TABLE => str_repeat( '8', 64 ),
			GraphStore::EDGES => str_repeat( '9', 64 ), GraphStore::PAGES => str_repeat( '0', 64 ),
		],
	];
	$GLOBALS['wgWikidebatesNativeGraphReadReview'] = $readerReview;
	$contract = GraphReadReview::configuredContract( $language );
	check( $contract !== null, 'Fixture reader contract configured' );
	$now = time();
	same( 'unavailable', GraphTraversal::walk( $db, $aid, 'up', 1500, $contract, $now )['status'],
		'Absent checkpoint does not yield an empty authoritative graph' );
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, $now + 600, $now ), 'Fixture-only checkpoint' );
	$commit();
	same( true, GraphTraversal::walk( $db, $aid, 'up', 1500, $contract, $now )['fence_matched'],
		'Fixture fence matched' );
	$commit();

	// Compare the real edit guard's lexical relation set, including an
	// alias. A parser-derived graph can be structurally intact yet omit
	// a literal edge, so a reader-only checkpoint is not enough.
	$literalResolve = static fn ( string $name ): ?array =>
		GraphCycleAudit::resolveTarget( $context, $name, $config );
	$bText = $argument( $field( 'Objection', $alias ) );
	$actualEdge = (object)[ 'wage_type' => RelationRows::OBJECTION, 'wage_position' => 1,
		'wage_target_raw' => $alias->getText(), 'wage_target_title' => $alias->getDBkey(),
		'wage_target_page' => $aliasRevision->getPageId(), 'wage_target_revision' => $aliasRevision->getId(),
		'wage_resolution' => 'argument', 'wage_child' => $aid, 'wage_trace' => json_encode( [
			[ 'title' => $alias->getDBkey(), 'id' => (int)$aliasRevision->getPageId(),
				'revision' => (int)$aliasRevision->getId(), 'status' => 'redirect' ],
			[ 'title' => $a->getDBkey(), 'id' => (int)$aid,
				'revision' => (int)$ar->getId(), 'status' => 'argument' ],
		], JSON_THROW_ON_ERROR ) ];
	same( 'argument', GraphCycleAudit::compareSource( $bText, $config, false, RelationRows::ARGUMENT,
		[ $actualEdge ], $literalResolve ), 'Literal guard alias resolves through the exact SQL trace' );
	same( 'literal-name-set-mismatch', GraphCycleAudit::compareSource( $bText, $config, false,
		RelationRows::ARGUMENT, [], $literalResolve ), 'Missing SQL name prevents cycle approval' );
	$direct = (object)array_replace( (array)$actualEdge, [
		'wage_target_raw' => $a->getText(), 'wage_target_title' => $a->getDBkey(),
		'wage_target_page' => $aid, 'wage_target_revision' => $ar->getId(), 'wage_trace' => null,
	] );
	same( 'literal-name-set-mismatch', GraphCycleAudit::compareSource( $bText, $config, false,
		RelationRows::ARGUMENT, [ $direct ], $literalResolve ),
		'Same resolved child does not excuse a lost alias dependency' );
	$staleTrace = json_decode( $actualEdge->wage_trace, true, 512, JSON_THROW_ON_ERROR );
	$staleTrace[1]['revision']++;
	$stale = (object)array_replace( (array)$actualEdge, [ 'wage_trace' => json_encode( $staleTrace, JSON_THROW_ON_ERROR ) ] );
	same( 'target-witness-mismatch', GraphCycleAudit::compareSource( $bText, $config, false,
		RelationRows::ARGUMENT, [ $stale ], $literalResolve ), 'Stale redirect terminal revision refused' );
	$missingText = $argument( $field( 'Justification', $missing ) );
	$missingEdge = (object)[ 'wage_type' => RelationRows::JUSTIFICATION, 'wage_position' => 1,
		'wage_target_raw' => $missing->getText(), 'wage_target_title' => $missing->getDBkey(),
		'wage_target_page' => null, 'wage_target_revision' => null, 'wage_resolution' => 'missing',
		'wage_child' => null, 'wage_trace' => null ];
	same( 'argument', GraphCycleAudit::compareSource( $missingText, $config, false,
		RelationRows::ARGUMENT, [ $missingEdge ], $literalResolve ), 'Exact missing title is witnessed' );
	same( 'literal-name-set-mismatch', GraphCycleAudit::compareSource( $missingText, $config, false,
		RelationRows::ARGUMENT, [], $literalResolve ), 'Omitting a missing title breaks incremental scope completeness' );
	same( 'unverified-literal-target', GraphCycleAudit::compareSource( $bText, $config, false,
		RelationRows::ARGUMENT, [ $actualEdge ], static fn () => null ), 'Unknown live target prevents approval' );
	same( 'source-kind-mismatch', GraphCycleAudit::compareSource( $bText, $config, false,
		RelationRows::DEBATE, [ $actualEdge ], $literalResolve ), 'Misclassified argument prevents approval' );
	same( 'redirect', GraphCycleAudit::compareSource( '#REDIRECT [[' . $a->getText() . ']]',
		$config, true, null, [], $literalResolve ), 'Redirect sources do not masquerade as argument nodes' );

	// The fixture approval is deliberately separate from the reader seal,
	// bound to a single exact epoch and not a production certificate.
	$review = [
		'format' => GraphCycleProof::FORMAT, 'language' => $language, 'reader_contract' => $contract,
		'epoch' => $epoch, 'valid_until' => $now + 600, 'audit_sha256' => str_repeat( 'a', 64 ),
		'write_review_sha256' => str_repeat( 'b', 64 ),
	];
	$wideRedirect = '#REDIRECT [[' . $wide->getText() . ']]';
	$liveProof = $sqlProof = [];
	same( 'ok', ArgumentCycleGuard::validate( $context, $a, $blank, $wideRedirect, $config,
		$liveProof, $sqlProof ), 'Wide redirect accepted by live fallback before writer review' );
	check( count( $liveProof ) > 250 && !$sqlProof, 'Reader-only configuration retains the full literal proof' );
	$commit();
	$GLOBALS['wgWikidebatesNativeGraphCycleReview'] = $review;
	$liveProof = $sqlProof = [];
	same( 'ok', ArgumentCycleGuard::validate( $context, $a, $blank, $wideRedirect, $config,
		$liveProof, $sqlProof ), 'Reviewed SQL path accepts the same wide redirect' );
	check( count( $liveProof ) === 2 && $sqlProof, 'Wide redirect proof contains only the two live endpoint identities' );
	same( false, ArgumentCycleGuard::stage( $a, $ar, '#REDIRECT [[' . $leaf->getText() . ']]', $config,
		$liveProof, $sqlProof ), 'SQL proof cannot be staged for a different redirect destination' );
	$commit();

	$approval = GraphCycleProof::approval( $review, $contract, $language, $now );
	check( $approval !== null, 'Explicit fixture-only cycle approval' );
	same( null, GraphCycleProof::approval( false, $contract, $language, $now ),
		'Reader seal alone cannot authorize SQL writes' );
	same( null, GraphCycleProof::approval( $review, hash( 'sha256', 'other reader' ), $language, $now ),
		'Cycle approval cannot adopt a different graph contract' );
	same( null, GraphCycleProof::approval( $review, $contract, $language, $now + 600 ),
		'Expired cycle approval refused' );
	$identity = static fn ( Title $title, RevisionRecord $rev ): array => [
		'id' => (int)$rev->getPageId(), 'revision' => (int)$rev->getId(), 'title' => $title->getDBkey(),
	];
	$source = $identity( $a, $ar );
	$negative = GraphCycleProof::probe( $db, $approval, $source, $identity( $leaf, $lr ), $now );
	check( $negative !== null, 'Adaptive SQL finds a safe unrelated destination' );
	same( null, GraphCycleProof::probe( $db, $approval, $source, $identity( $c, $cr ), $now ),
		'A positive SQL candidate requires the live guard, including the alias path' );
	same( null, GraphCycleProof::probe( $db, $approval, [ 'revision' => 999999999 ] + $source,
		$identity( $leaf, $lr ), $now ), 'An endpoint revision mismatch cannot authorize a save' );
	$commit();
	$lockProof = static fn ( array $proof ): bool => $db->doAtomicSection( __METHOD__, static fn () =>
		GraphCycleProof::lock( $db, $approval, $proof, time() ) );
	same( true, $lockProof( $negative ), 'Negative proof rechecked under the originating transaction fence' );
	$commit();

	$leafRedirect = '#REDIRECT [[' . $leaf->getText() . ']]';
	$liveProof = $sqlProof = [];
	same( 'ok', ArgumentCycleGuard::validate( $context, $a, $blank, $leafRedirect, $config,
		$liveProof, $sqlProof ), 'Stage the prospective redirect before the conflicting edit' );
	check( $sqlProof && ArgumentCycleGuard::stage( $a, $ar, $leafRedirect, $config, $liveProof, $sqlProof ),
		'Exact SQL proof staged for native PageUpdater' );
	$commit();

	// A real edit makes the formerly safe leaf an ancestor. The stored
	// edge has not been repaired yet. No negative SQL result may permit A->leaf.
	$save( $leaf, $argument( $field( 'Justification', $a ) ) );
	same( false, $nativeSave( $a, $leafRedirect ), 'Native PageUpdater refuses the now-cyclic staged redirect' );
	$remaining = $services->getRevisionLookup()->getRevisionByTitle( $a, 0,
		\Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
	same( (int)$ar->getId(), (int)$remaining->getId(), 'Refused redirect did not replace the source' );
	$commit();
	same( false, $lockProof( $negative ), 'An intervening captured edit invalidates a staged SQL proof' );
	$commit();
	same( false, isset( GraphTraversal::walk( $db, $aid, 'up', 1500 )['distances'][$lid] ),
		'Unfenced staged graph is deliberately stale' );
	same( 'unavailable', GraphTraversal::walk( $db, $aid, 'up', 1500, $contract, $now )['status'],
		'Real SQL capture closes the dirty fence' );
	same( 'cycle', $validate( $a, $blank, $toLeaf ), 'Live literal guard rejects despite stale negative' );
	$commit();
	$observed = [];
	$repair = GraphRepairBatch::runCampaign( 100, 10, false, 10, null, true, true, true,
		static function ( array $prepared ) use ( $context, $language, &$observed ): void {
			$observed[] = GraphCycleAudit::inspectPrepared( $context, $prepared, $language );
		} );
	same( 'reconciled-candidates', $repair['status'], 'Exact-token repair on real captured edit' );
	check( $observed !== [], 'Incremental literal diagnostics invoked before verified repair' );
	foreach ( $observed as $observation ) {
		same( 'prepared-parity-observed', $observation['status'], 'Changed source and dependants have exact lexical witnesses' );
		same( false, $observation['write_authorized'], 'Prepared parity does not grant write authority' );
		same( false, $observation['checkpoint_written'], 'Prepared parity does not publish a seal' );
	}
	same( [], Journal::pending( $db ), 'Dirty journal drained' );
	same( 1, GraphTraversal::walk( $db, $aid, 'up', 1500 )['distances'][$lid] ?? null,
		'Repaired reverse CTE now contains the new ancestor' );
	$commit();
	same( false, $lockProof( $negative ), 'Repair to another generation cannot revive an earlier SQL proof' );
	$commit();

	// Renew ONLY this disposable fixture's approval for the new epoch.
	// An unrelated existing argument can now safely become a redirect.
	$now = time();
	$newEpoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $newEpoch, $contract, $now + 600, $now ), 'New fixture checkpoint' );
	$commit();
	$GLOBALS['wgWikidebatesNativeGraphCycleReview'] =
		[ 'epoch' => $newEpoch, 'valid_until' => $now + 600 ] + $review;
	$liveProof = $sqlProof = [];
	same( 'ok', ArgumentCycleGuard::validate( $context, $c, $argument( $field( 'Justification', $b ) ),
		$wideRedirect, $config, $liveProof, $sqlProof ), 'Safe conversion with a current SQL proof' );
	check( $sqlProof && ArgumentCycleGuard::stage( $c, $cr, $wideRedirect, $config, $liveProof, $sqlProof ),
		'Stage exact safe SQL redirect' );
	$commit();
	same( true, $nativeSave( $c, $wideRedirect ), 'Current SQL proof authorizes a real native redirect save' );
	check( Journal::pending( $db, 1 ) !== [], 'The committed redirect itself dirties the graph' );
	$commit();
	$GLOBALS['wgWikidebatesNativeGraphCycleReview'] = false;
	$GLOBALS['wgWikidebatesNativeGraphReadReview'] = false;

	// Existing alias retargeting is deliberately literal, even if a
	// previously certified resolved graph exists. The new destination
	// must not reach the edited alias through another argument.
	$aliasToB = '#REDIRECT [[' . $b->getText() . ']]';
	$aliasToLeaf = '#REDIRECT [[' . $wide->getText() . ']]';
	$aliasBefore = '#REDIRECT [[' . $a->getText() . ']]';
	same( 'cycle', $validate( $alias, $aliasBefore, $aliasToB ),
		'Retargeting a referenced alias into its own parent is rejected' );
	$liveProof = $sqlProof = [];
	same( 'ok', ArgumentCycleGuard::validate( $context, $alias, $aliasBefore, $aliasToLeaf, $config,
		$liveProof, $sqlProof ), 'Independent alias retarget remains available without SMW or SQL writer' );
	check( !$sqlProof && ArgumentCycleGuard::stage( $alias, $aliasRevision, $aliasToLeaf, $config, $liveProof ),
		'Retarget stages the literal read set' );
	$commit();
	same( true, $nativeSave( $alias, $aliasToLeaf ), 'Native alias retarget commits with literal proof' );
	$commit();

	$owner->rollback();
	same( false, GraphStore::available( $db ), 'Experimental index removed' );
	same( 'cycle', $validate( $a, $blank, $toLeaf ), 'Literal guard survives rollback of the index' );
	$commit();
} finally {
	$owner->release();
}
echo "OK: $language integrated cycle guard, reverse CTE parity, dirty capture, repair and fallback after rollback\n";
