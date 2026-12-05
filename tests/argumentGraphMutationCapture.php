<?php

/**
 * Exercise real MediaWiki commands, not manually synthesized journal calls.
 * Only the disposable wiki from mediawikiEnvironment.php gets these hooks.
 */
require __DIR__ . '/mediawikiEnvironment.php';
require_once __DIR__ . '/argumentGraphCentralJournal.php';
require_once __DIR__ . '/argumentGraphCentralCapture.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCentralJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMutationCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

$mode = $argv[1] ?? 'hooks';
if ( !in_array( $mode, [ 'hooks', 'sql-complement', 'sql-only' ], true ) ) {
	throw new RuntimeException( 'Expected hooks, sql-complement or sql-only' );
}
$complement = $mode !== 'hooks';
$useHooks = $mode !== 'sql-only';
$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
if ( $complement && $db->getType() !== 'mysql' ) {
	throw new RuntimeException( 'SQL complement experiment requires disposable MariaDB' );
}
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/argument-graph-change.sql' );
Journal::initialize( $db );
$commit = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$flush();
// The bare tables-generated.sql fixture has no initial software-tag rows.
// Seed the three redirect tags before the move transaction. Otherwise core
// can allocate a new tag on another connection and fail at the pre-commit
// change_tag_def count update (MariaDB error 1020). Do not alter core's
// transaction isolation or suppress the actual tagging behavior.
foreach ( [ 'mw-new-redirect', 'mw-changed-redirect-target', 'mw-removed-redirect' ] as $tag ) {
	$db->insert( 'change_tag_def', [
		'ctd_name' => $tag, 'ctd_user_defined' => 0, 'ctd_count' => 0,
	], __METHOD__, [ 'IGNORE' ] );
}
$commit();
if ( $complement ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase );
}
$hooks = $services->getHookContainer();
$capture = new GraphMutationCapture( $db );
$events = [];
foreach ( [ 'RevisionFromEditComplete', 'PageMoveCompleting', 'RevisionUndeleted', 'ArticleMergeComplete' ] as $hook ) {
	if ( $useHooks ) {
		$hooks->register( $hook, [ $capture, 'on' . $hook ] );
	}
	$hooks->register( $hook, static function () use ( $db, &$events, $hook ): void {
		$events[$hook][] = $db->trxLevel() > 0;
	} );
}
// Observe these late hooks but do not pretend they supply pre-commit coverage.
foreach ( [ 'PageSaveComplete', 'PageDeleteComplete', 'PageUndeleteComplete', 'ArticleRevisionVisibilitySet' ] as $hook ) {
	$hooks->register( $hook, static function () use ( &$events, $hook ): void {
		$events[$hook][] = true;
	} );
}
$user = User::newSystemUser( 'WD mutation fixture', [ 'steal' => false ] );
check( $user !== null, 'Test author exists' );
$services->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
RequestContext::getMain()->setUser( $user );
$flush();

$now = time();
$contract = hash( 'sha256', 'synthetic mutation capture fixture' );
$observe = static fn (): ?array => Journal::observe( $db );
$matches = static fn (): bool => Journal::matchesCheckpoint( $observe(), $contract, $now );
$reset = static function () use ( $db, $flush, $commit, $observe, $matches, $contract, $now ): int {
	// Test harness only. A real reconciler must repair the affected graph
	// and validate coverage before acknowledging or recording a checkpoint.
	$flush();
	$entries = Journal::pending( $db, 500 );
	$commit();
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $entries ): void {
		foreach ( $entries as $entry ) {
			check( Journal::acknowledge( $db, $entry ), 'Fixture acknowledges exact observation' );
		}
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$generation = $observe()['generation'];
	$commit();
	check( Journal::checkpoint( $db, $generation, $contract, $now + 3600, $now ), 'Fixture checkpoint recorded' );
	$commit();
	check( $matches(), 'Fixture checkpoint current' );
	$commit();
	return $generation;
};
$save = static function ( Title $title, string $text ) use ( $services, $user, $commit ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph mutation fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Fixture revision returned' );
	$commit();
	return $revision;
};
$hasIdentity = static function ( int $namespace, string $title, int $page ) use ( $db ): bool {
	foreach ( Journal::pending( $db, 500 ) as $entry ) {
		if ( $entry['namespace'] === $namespace && $entry['title'] === $title && $entry['page'] === $page ) {
			return true;
		}
	}
	return false;
};
$assertCapture = static function ( int $generation, int $namespace, string $title, int $id )
	use ( $observe, $matches, $hasIdentity, $commit ): void {
	check( $observe()['generation'] > $generation, 'Real mutation advanced generation' );
	check( !$matches(), 'Real committed mutation invalidated checkpoint' );
	check( $hasIdentity( $namespace, $title, $id ), 'Affected title and page identity recorded' );
	$commit();
};

// An independent MariaDB observer confirms the committed primary state.
// In SQLite, the same assertions use the actual primary after the commit.
$observer = $db->getType() === 'mysql' ? new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket ) : null;
$assertCommitted = static function ( int $id, bool $exists, bool $clean, ?int $revisionId = null, ?int $deleted = null )
	use ( $observer, $db, $matches, $contract, $now ): void {
	same( $clean, $matches(), 'Primary journal checkpoint state' );
	if ( $observer === null ) {
		$row = $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
			->where( [ 'page_id' => $id ] )->caller( __METHOD__ )->fetchField();
		same( $exists, $row !== false, 'Committed source existence' );
		if ( $revisionId !== null ) {
			same( $deleted, (int)$db->newSelectQueryBuilder()->select( 'rev_deleted' )->from( 'revision' )
				->where( [ 'rev_id' => $revisionId ] )->caller( __METHOD__ )->fetchField(), 'Committed visibility' );
		}
		return;
	}
	$table = $db->tableName( Journal::TABLE );
	$row = $observer->query( "SELECT wagc_generation, wagc_checkpoint, wagc_contract, wagc_valid_until
		FROM $table WHERE wagc_namespace=-1" )->fetch_assoc();
	$state = [
		'generation' => (int)$row['wagc_generation'],
		'checkpoint' => $row['wagc_checkpoint'] === null ? null : (int)$row['wagc_checkpoint'],
		'contract' => $row['wagc_contract'], 'valid_until' => (int)$row['wagc_valid_until'],
	];
	same( $clean, Journal::matchesCheckpoint( $state, $contract, $now ), 'Other connection sees committed checkpoint state' );
	same( $exists ? 1 : 0, (int)$observer->query( "SELECT COUNT(*) AS n FROM page WHERE page_id=$id" )->fetch_assoc()['n'],
		'Other connection sees committed source existence' );
	if ( $revisionId !== null ) {
		same( $deleted, (int)$observer->query( "SELECT rev_deleted FROM revision WHERE rev_id=$revisionId" )->fetch_assoc()['rev_deleted'],
			'Other connection sees committed revision visibility' );
	}
};

$generation = $reset();
$parent = Title::newFromText( 'WD graph mutation parent' );
$first = $save( $parent, 'Initial graph fixture' );
$id = $first->getPageId();
$assertCapture( $generation, NS_MAIN, $parent->getDBkey(), $id );
$assertCommitted( $id, true, false );
$generation = $reset();
$second = $save( $parent, 'Changed graph fixture' );
same( $id, $second->getPageId(), 'Edit preserves page ID' );
$assertCapture( $generation, NS_MAIN, $parent->getDBkey(), $id );
$assertCommitted( $id, true, false );

$generation = $reset();
$template = Title::newFromText( 'Template:WD graph mutation template' );
$templateRevision = $save( $template, 'Template fixture' );
$assertCapture( $generation, NS_TEMPLATE, $template->getDBkey(), $templateRevision->getPageId() );
$generation = $reset();
$templateRevision = $save( $template, 'Updated template fixture' );
$assertCapture( $generation, NS_TEMPLATE, $template->getDBkey(), $templateRevision->getPageId() );

$generation = $reset();
$moved = Title::newFromText( 'WD graph mutation renamed' );
$status = $services->getMovePageFactory()->newMovePage( $parent, $moved )->move( $user, 'Fixture move', true );
check( $status->isOK(), 'Real move with redirect succeeded' );
$commit();
$assertCapture( $generation, NS_MAIN, $moved->getDBkey(), $id );
check( $hasIdentity( NS_MAIN, $parent->getDBkey(), $id ), 'Old name of moved page recorded' );
$redirectId = (int)$db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
	->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $parent->getDBkey(), 'page_is_redirect' => 1 ] )
	->caller( __METHOD__ )->fetchField();
check( $redirectId > 0 && $redirectId !== $id, 'Move created an independent redirect' );
check( $hasIdentity( NS_MAIN, $parent->getDBkey(), $redirectId ), 'New redirect identity recorded' );
$assertCommitted( $id, true, false );

$generation = $reset();
$finalTitle = Title::newFromText( 'WD graph mutation final' );
$status = $services->getMovePageFactory()->newMovePage( $moved, $finalTitle )->move( $user, 'Fixture move without redirect', false );
check( $status->isOK(), 'Real move without redirect succeeded' );
$commit();
$assertCapture( $generation, NS_MAIN, $finalTitle->getDBkey(), $id );
check( $hasIdentity( NS_MAIN, $moved->getDBkey(), $id ), 'Vanished old name recorded' );
same( false, $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
	->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $moved->getDBkey() ] )
	->caller( __METHOD__ )->fetchField(), 'Move left no redirect' );

$generation = $reset();
$alias = Title::makeTitle( NS_MAIN, $parent->getDBkey() );
$aliasRevision = $save( $alias, '#REDIRECT [[' . $finalTitle->getPrefixedText() . ']]' );
same( $redirectId, $aliasRevision->getPageId(), 'Retargeting preserves redirect ID' );
$assertCapture( $generation, NS_MAIN, $alias->getDBkey(), $redirectId );

// Compare the known hook-only gap with an explicit database-side complement.
$generation = $reset();
if ( $complement ) {
	$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	$db->delete( 'page', [ 'page_id' => $id ], __METHOD__ );
	check( !$matches(), 'Delete trigger invalidates within source transaction' );
	check( $hasIdentity( NS_MAIN, $finalTitle->getDBkey(), $id ), 'Deleted identity is recorded before commit' );
	$db->cancelAtomic( __METHOD__ );
	$commit();
	same( $generation, $observe()['generation'], 'Rolled-back delete also rolls back the generation' );
	same( [], Journal::pending( $db ), 'Rolled-back delete leaves no pending entry' );
	$assertCommitted( $id, true, true );
	$commit();
}
$wikiPage = $services->getWikiPageFactory()->newFromTitle( Title::makeTitle( NS_MAIN, $finalTitle->getDBkey() ) );
$status = $services->getDeletePageFactory()->newDeletePage( $wikiPage, $user )
	->forceImmediate( true )->deleteUnsafe( 'Fixture delete' );
check( $status->isOK(), 'Real deletion succeeded' );
$commit();
if ( $complement ) {
	$assertCapture( $generation, NS_MAIN, $finalTitle->getDBkey(), $id );
	$assertCommitted( $id, false, false );
} else {
	same( $generation, $observe()['generation'], 'NEGATIVE CONTROL: deletion has no captured pre-commit event' );
	$assertCommitted( $id, false, true );
}
$flush();
check( !empty( $events['PageDeleteComplete'] ), 'Late delete hook observed' );

$generation = $reset();
$restoring = $services->getWikiPageFactory()->newFromTitle( Title::makeTitle( NS_MAIN, $finalTitle->getDBkey() ) );
$status = $services->getUndeletePageFactory()->newUndeletePage( $restoring, $user )->undeleteUnsafe( 'Fixture restore' );
check( $status->isOK(), 'Real undelete succeeded' );
$commit();
$restored = $services->getRevisionLookup()->getRevisionByTitle(
	Title::makeTitle( NS_MAIN, $finalTitle->getDBkey() ), 0, IDBAccessObject::READ_LATEST
);
check( $restored instanceof RevisionRecord, 'Restored revision exists' );
$restoredId = $restored->getPageId();
$assertCapture( $generation, NS_MAIN, $finalTitle->getDBkey(), $restoredId );
$assertCommitted( $restoredId, true, false );

// Real RevisionDeleter operation: hiding only the latest comment is allowed;
// hiding current revision text would be rejected by core. Our current
// AnonymousCacheSafety contract rejects every nonzero visibility bit.
$generation = $reset();
$revisionId = $restored->getId();
if ( $complement ) {
	$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_COMMENT ],
		[ 'rev_id' => $revisionId ], __METHOD__ );
	check( !$matches(), 'Visibility trigger invalidates within source transaction' );
	check( $hasIdentity( NS_MAIN, $finalTitle->getDBkey(), $restoredId ), 'Visibility change uses current page identity' );
	$db->cancelAtomic( __METHOD__ );
	$commit();
	same( $generation, $observe()['generation'], 'Rolled-back visibility change restores generation' );
	same( [], Journal::pending( $db ), 'Rolled-back visibility change leaves no pending entry' );
	$assertCommitted( $restoredId, true, true, $revisionId, 0 );
	$commit();
}
$page = $services->getWikiPageFactory()->newFromTitle( Title::makeTitle( NS_MAIN, $finalTitle->getDBkey() ) );
$list = RevisionDeleter::createList( 'revision', RequestContext::getMain(), $page, [ $revisionId ] );
$status = $list->setVisibility( [
	'value' => [ RevisionRecord::DELETED_COMMENT => 1 ],
	'comment' => 'Fixture hide revision comment',
] );
check( $status->isOK() && $status->successCount === 1, 'Real revision visibility change succeeded' );
$commit();
if ( $complement ) {
	$assertCapture( $generation, NS_MAIN, $finalTitle->getDBkey(), $restoredId );
	$assertCommitted( $restoredId, true, false, $revisionId, RevisionRecord::DELETED_COMMENT );
} else {
	same( $generation, $observe()['generation'], 'NEGATIVE CONTROL: visibility change has no captured pre-commit event' );
	$assertCommitted( $restoredId, true, true, $revisionId, RevisionRecord::DELETED_COMMENT );
}
$flush();
check( !empty( $events['ArticleRevisionVisibilitySet'] ), 'Late visibility hook observed' );

if ( $complement ) {
	$generation = $reset();
	$list = RevisionDeleter::createList( 'revision', RequestContext::getMain(), $page, [ $revisionId ] );
	$status = $list->setVisibility( [
		'value' => [ RevisionRecord::DELETED_COMMENT => 0 ],
		'comment' => 'Fixture restore revision comment',
	] );
	check( $status->isOK() && $status->successCount === 1, 'Real revision visibility restoration succeeded' );
	$commit();
	$assertCapture( $generation, NS_MAIN, $finalTitle->getDBkey(), $restoredId );
	$assertCommitted( $restoredId, true, false, $revisionId, 0 );
	$flush();
}


// The real importer inserts revisions and changes page_latest separately.
// No-updates mode is important for dump imports; this uses the core importer,
// not a fake UPDATE or a manually dispatched hook.
$import = static function ( Title $title, string $timestamp, string $text )
	use ( $services, $user, $commit ): RevisionRecord {
	$revision = new WikiRevision();
	$revision->setTitle( $title );
	$revision->setTimestamp( $timestamp );
	$revision->setUsername( $user->getName() );
	$revision->setComment( 'Graph import fixture' );
	$revision->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	check( $services->getWikiRevisionOldRevisionImporterNoUpdates()->import( $revision ), 'Actual import succeeded' );
	$commit();
	$current = $services->getRevisionLookup()->getRevisionByTitle(
		Title::makeTitle( $title->getNamespace(), $title->getDBkey() ), 0, IDBAccessObject::READ_LATEST
	);
	check( $current instanceof RevisionRecord, 'Imported current revision exists' );
	return $current;
};
$source = Title::newFromText( 'WD graph history source' );
$destination = Title::newFromText( 'WD graph history destination' );
$generation = $reset();
$importedFirst = $import( $source, '20010101000000', 'Imported first revision' );
if ( $complement ) {
	$assertCapture( $generation, NS_MAIN, $source->getDBkey(), $importedFirst->getPageId() );
	$assertCommitted( $importedFirst->getPageId(), true, false );
} else {
	same( $generation, $observe()['generation'], 'NEGATIVE CONTROL: new import bypasses edit hook' );
	$assertCommitted( $importedFirst->getPageId(), true, true );
}
$generation = $reset();
$importedLatest = $import( $source, '20010103000000', 'Imported latest revision' );
same( $importedFirst->getPageId(), $importedLatest->getPageId(), 'Import to existing page preserves ID' );
check( $importedFirst->getId() !== $importedLatest->getId(), 'Import changes latest revision' );
if ( $complement ) {
	$assertCapture( $generation, NS_MAIN, $source->getDBkey(), $importedLatest->getPageId() );
	$assertCommitted( $importedLatest->getPageId(), true, false );
} else {
	same( $generation, $observe()['generation'], 'NEGATIVE CONTROL: latest import bypasses edit hook' );
	$assertCommitted( $importedLatest->getPageId(), true, true );
}
$reset();
$destRevision = $import( $destination, '20010102000000', 'Destination revision' );
$generation = $reset();
$source = Title::makeTitle( NS_MAIN, $source->getDBkey() );
$destination = Title::makeTitle( NS_MAIN, $destination->getDBkey() );
$merge = $services->getMergeHistoryFactory()->newMergeHistory( $source, $destination, '20010101000000' );
$status = $merge->merge( $user, 'Graph partial history merge fixture' );
check( $status->isOK(), 'Real partial history merge succeeded' );
same( 1, $merge->getMergedRevisionCount(), 'Only earlier source revision moved' );
$commit();
if ( $useHooks ) {
	$assertCapture( $generation, NS_MAIN, $source->getDBkey(), $importedLatest->getPageId() );
	check( $hasIdentity( NS_MAIN, $destination->getDBkey(), $destRevision->getPageId() ),
		'Both history identities captured before commit' );
} else {
	// The revision reassignment trigger records an explicit global gap.
	// page_touched can be unchanged if the operation is in the same second;
	// do not require a more precise identity than the actual capture offers.
	$assertCapture( $generation, -2, '', 0 );
}
same( $destRevision->getPageId(), (int)$db->newSelectQueryBuilder()->select( 'rev_page' )->from( 'revision' )
	->where( [ 'rev_id' => $importedFirst->getId() ] )->caller( __METHOD__ )->fetchField(),
	'Actual historical revision now belongs to destination' );
$assertCommitted( $importedLatest->getPageId(), true, false );
$commit();

// A revision can disappear before its page is deleted by a batch job.
if ( $complement ) {
	$generation = $reset();
	$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
	$db->delete( 'revision', [ 'rev_id' => $importedLatest->getId() ], __METHOD__ );
	check( !$matches(), 'Current revision deletion invalidates without page deletion' );
	check( $hasIdentity( NS_MAIN, $source->getDBkey(), $importedLatest->getPageId() ),
		'Partial deletion identifies the source' );
	$db->cancelAtomic( __METHOD__ );
	$commit();
	same( $generation, $observe()['generation'], 'Partial deletion rollback restores generation' );
	same( [], Journal::pending( $db ), 'Partial deletion rollback clears pending observation' );
	$assertCommitted( $importedLatest->getPageId(), true, true, $importedLatest->getId(), 0 );
	$commit();
}

foreach ( [ 'RevisionFromEditComplete', 'PageMoveCompleting', 'RevisionUndeleted', 'ArticleMergeComplete' ] as $hook ) {
	check( !empty( $events[$hook] ), 'Real operation exercised ' . $hook );
	check( !in_array( false, $events[$hook], true ), "$hook ran in an active primary transaction" );
}
if ( $observer !== null ) {
	$observer->close();
}
echo json_encode( [
	'engine' => $db->getType(),
	'mode' => $mode,
	'captured' => array_merge( [ 'create', 'edit', 'template-create', 'template-edit', 'move-redirect',
		'move-no-redirect', 'redirect-retarget', 'undelete', 'partial-history-merge' ],
		$complement ? [ 'delete', 'revision-visibility', 'revision-visibility-restore',
			'import-new', 'import-latest', 'partial-revision-delete-rollback' ] : [] ),
	'uncovered_in_test' => $complement ? [] : [ 'delete', 'revision-visibility', 'import-new', 'import-latest' ],
	'events' => array_map( 'count', $events ),
	'production_coverage_certified' => false,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n";
