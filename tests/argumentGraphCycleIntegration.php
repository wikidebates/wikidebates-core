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
$blank = $argument();
$ar = $save( $a, $blank );
$save( $alias, '#REDIRECT [[' . $a->getText() . ']]' );
$br = $save( $b, $argument( $field( 'Objection', $alias ) ) );
$cr = $save( $c, $argument( $field( 'Justification', $b ) ) );
$lr = $save( $leaf, $blank );
$ir = $save( $incoming, $argument( $field( 'Justification', $missing ) ) );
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
	foreach ( [ $aid, $bid, $cid, $lid, $ir->getPageId() ] as $id ) {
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

	$contract = hash( 'sha256', 'disposable cycle integration fixture only' );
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
	$literalResolve = static fn ( string $name ): ?int =>
		$name === $alias->getText() ? $aid : null;
	$bText = $argument( $field( 'Objection', $alias ) );
	$actualEdge = (object)[ 'wage_type' => RelationRows::OBJECTION,
		'wage_resolution' => 'argument', 'wage_child' => $aid ];
	same( 'argument', GraphCycleAudit::compareSource( $bText, $config, false, RelationRows::ARGUMENT,
		[ $actualEdge ], $literalResolve ), 'Literal guard alias resolves to the same SQL child' );
	same( 'child-set-mismatch', GraphCycleAudit::compareSource( $bText, $config, false,
		RelationRows::ARGUMENT, [], $literalResolve ), 'Missing SQL edge prevents cycle approval' );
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

	// A real edit makes the formerly safe leaf an ancestor. The stored
	// edge has not been repaired yet. No negative SQL result may permit A->leaf.
	$save( $leaf, $argument( $field( 'Justification', $a ) ) );
	same( false, $lockProof( $negative ), 'An intervening captured edit invalidates a staged SQL proof' );
	$commit();
	same( false, isset( GraphTraversal::walk( $db, $aid, 'up', 1500 )['distances'][$lid] ),
		'Unfenced staged graph is deliberately stale' );
	same( 'unavailable', GraphTraversal::walk( $db, $aid, 'up', 1500, $contract, $now )['status'],
		'Real SQL capture closes the dirty fence' );
	same( 'cycle', $validate( $a, $blank, $toLeaf ), 'Live literal guard rejects despite stale negative' );
	$commit();
	$repair = GraphRepairBatch::runCampaign( 100, 25, false, 10, null, true );
	same( 'reconciled-candidates', $repair['status'], 'Exact-token repair on real captured edit' );
	same( [], Journal::pending( $db ), 'Dirty journal drained' );
	same( 1, GraphTraversal::walk( $db, $aid, 'up', 1500 )['distances'][$lid] ?? null,
		'Repaired reverse CTE now contains the new ancestor' );
	$commit();
	same( false, $lockProof( $negative ), 'Repair to another generation cannot revive an earlier SQL proof' );
	$commit();

	$owner->rollback();
	same( false, GraphStore::available( $db ), 'Experimental index removed' );
	same( 'cycle', $validate( $a, $blank, $toLeaf ), 'Literal guard survives rollback of the index' );
	$commit();
} finally {
	$owner->release();
}
echo "OK: $language integrated cycle guard, reverse CTE parity, dirty capture, repair and fallback after rollback\n";
