<?php

/** Run both maintenance scripts in the real isolated wiki, without the index table. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Bibliography\CorrectionWriter;
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

(static function (): void {
	require_once __DIR__ . '/../maintenance/ExportBibliography.php';
	require_once __DIR__ . '/../maintenance/PreviewBibliographyCorrections.php';
	require_once __DIR__ . '/../maintenance/ApplyBibliographyCorrections.php';
})();

$services = MediaWikiServices::getInstance();
$db = ReferenceIndex::database();
check( !ReferenceIndex::available( $db ), 'Export independent of autocomplete index' );
$user = User::newSystemUser( 'WD reconciliation fixture', [ 'steal' => false ] );
check( $user !== null, 'Test author exists' );
$services->getUserGroupManager()->addUserToGroup( $user, 'bot' );
check( $services->getPermissionManager()->userHasRight( $user, 'bot' ), 'Fixture bot right granted' );
$factory = $services->getWikiPageFactory();
$lookup = $services->getRevisionLookup();
$save = static function ( string $name, string $text ) use ( $user, $factory, $lookup, $services ): RevisionRecord {
	$title = Title::newFromText( $name );
	$updater = $factory->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture saved' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	return $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
};
$source = $language === 'fr' ?
	'{{Argument|citations={{Citation|auteurs=E. Durkheim|ouvrage=Le Suicide|date=1960|page=42|citation=SECRET EXCERPT}}}}' :
	'{{Argument|quotes={{Quote|authors=E. Durkheim|work=Le Suicide|date=1960|page=42|quote=SECRET EXCERPT}}}}';
$target = str_replace( 'E. Durkheim', 'Émile Durkheim', $source );
$first = $save( 'WD reconciliation first', $source );
$second = $save( 'WD reconciliation second', $target );
$third = $save( 'WD reconciliation third', $source );
$fourth = $save( 'WD reconciliation fourth', $source );
$hidden = $save( 'WD reconciliation hidden', str_replace( 'Le Suicide', 'Hidden source', $source ) );
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $hidden->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );

$work = sys_get_temp_dir() . '/wd-bibliography-reconciliation-' . bin2hex( random_bytes( 8 ) );
mkdir( $work, 0700 );
try {
	$export = new ExportBibliography();
	$export->setOption( 'output', $work . '/export.json' );
	$export->execute();
	$input = Reconciliation::readJson( $work . '/export.json' );
	$snapshot = $input['data'];
	$refs = Reconciliation::snapshot( $snapshot );
	$from = ReferenceExtractor::extract( $source, $language )[0]['hash'];
	$to = ReferenceExtractor::extract( $target, $language )[0]['hash'];
	same( 2, count( $refs ), 'Only current visible distinct metadata exported' );
	same( 3, count( $refs[$from]['pages'] ), 'Source used on three pages' );
	check( !str_contains( json_encode( $snapshot ), 'SECRET EXCERPT' ), 'Excerpt not exported' );
	check( !str_contains( json_encode( $snapshot ), 'Hidden source' ), 'Hidden revision not exported' );

	$command = [ PHP_BINARY, dirname( __DIR__ ) . '/maintenance/AuditBibliography.php',
		$work . '/export.json', $work . '/audit.json' ];
	$process = proc_open( $command, [ STDIN, STDOUT, STDERR ], $pipes );
	check( is_resource( $process ) && proc_close( $process ) === 0, 'Offline audit command runs without wiki settings' );
	$audit = Reconciliation::readJson( $work . '/audit.json' )['data'];
	same( $input['sha256'], $audit['snapshot_sha256'], 'Audit bound to export' );
	same( 1, count( $audit['candidate_groups'] ), 'One group of two spelling variants' );
	check( !array_key_exists( 'pages', $audit['references'][0] ), 'AI audit excludes page identities' );
	Reconciliation::writeJson( $work . '/plan.json', [
		'version' => 1, 'wiki' => $snapshot['wiki'], 'snapshot_sha256' => $input['sha256'],
		'corrections' => [ [ 'from' => $from, 'to' => $to, 'reason' => 'Verified author name' ] ],
	] );
	$newThird = $save( 'WD reconciliation third', $source . "\nConcurrent change" );
	$preview = new PreviewBibliographyCorrections();
	$preview->setOption( 'snapshot', $work . '/export.json' );
	$preview->setOption( 'plan', $work . '/plan.json' );
	$preview->setOption( 'output', $work . '/preview.json' );
	$preview->execute();
	$report = Reconciliation::readJson( $work . '/preview.json' )['data'];
	$pages = array_column( $report['pages'], null, 'id' );
	same( 'ready', $pages[$first->getPageId()]['status'], 'Current matching source previewed' );
	same( hash( 'sha256', $target ), $pages[$first->getPageId()]['new_sha256'], 'Preview exact new content' );
	same( 'stale_or_unavailable', $pages[$third->getPageId()]['status'], 'Concurrent edit excluded' );
	same( 'ready', $pages[$fourth->getPageId()]['status'], 'Fourth source initially ready' );
	foreach ( [ $first, $second, $newThird, $fourth ] as $revision ) {
		$current = $lookup->getRevisionById( $revision->getId(), IDBAccessObject::READ_LATEST );
		$page = $factory->newFromID( $revision->getPageId() );
		same( $revision->getId(), $lookup->getRevisionByTitle(
			$page->getTitle(), 0, IDBAccessObject::READ_LATEST
		)->getId(), 'Simulation does not create revisions' );
	}
	check( !ReferenceIndex::available( $db ), 'No index table created by the audit' );
	echo "OK: $language live export and offline audit, exact preview and stale revision rejection without any writes\n";

	// Everything above was read-only, even with no index table. Test the
	// distinct, explicitly approved writer only in this disposable database.
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/bibliography.sql' );
	foreach ( [ $first, $second, $newThird, $fourth ] as $revision ) {
		ReferenceIndex::refresh( (int)$revision->getPageId(), $language );
	}
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$approved = Reconciliation::readJson( $work . '/preview.json' );
	$apply = static function ( string $name, bool $write, string $approval, int $limit = 20, int $after = 0 ) use ( $work, $user ): ApplyBibliographyCorrections {
		$command = new ApplyBibliographyCorrections();
		$command->setOption( 'snapshot', $work . '/export.json' );
		$command->setOption( 'plan', $work . '/plan.json' );
		$command->setOption( 'preview', $work . '/preview.json' );
		$command->setOption( 'approve', $approval );
		$command->setOption( 'actor', $user->getName() );
		$command->setOption( 'journal', $work . '/' . $name . '.jsonl' );
		$command->setOption( 'limit', $limit );
		$command->setOption( 'after', $after );
		if ( $write ) {
			$command->setOption( 'write', true );
		}
		return $command;
	};
	rejects( static fn () => $apply( 'no-write', false, $approved['sha256'] )->execute(), 'No implicit write' );
	rejects( static fn () => $apply( 'bad-approval', true, str_repeat( '0', 64 ) )->execute(), 'Approval digest required' );
	check( !file_exists( $work . '/no-write.jsonl' ) && !file_exists( $work . '/bad-approval.jsonl' ),
		'Invalid invocations never open a write journal' );
	$planInput = Reconciliation::readJson( $work . '/plan.json' );
	$tampered = $approved['data'];
	$tampered['pages'][0]['rules'][$from]['changes']['authors'] = 'Injected author';
	rejects( static fn () => Reconciliation::approvedActions(
		$snapshot, $input['sha256'], $planInput['data'], $planInput['sha256'],
		$tampered, $approved['sha256'], $approved['sha256']
	), 'Rebuild rules instead of trusting approved report fields' );

	// Exercise writer-level checks independently of the maintenance wrapper.
	$actions = Reconciliation::approvedActions(
		$snapshot, $input['sha256'], $planInput['data'], $planInput['sha256'],
		$approved['data'], $approved['sha256'], $approved['sha256']
	);
	$id = (int)$first->getPageId();
	$action = $actions[$id];
	same( [ 'status' => 'permission_denied' ], CorrectionWriter::apply(
		$id, $action, $language, $services->getUserFactory()->newAnonymous(), $approved['sha256']
	), 'Anonymous account refused even with a valid approval' );
	$wrongOld = $action;
	$wrongOld['old_sha256'] = str_repeat( '0', 64 );
	same( [ 'status' => 'content_mismatch' ], CorrectionWriter::apply(
		$id, $wrongOld, $language, $user, $approved['sha256']
	), 'Incorrect source content digest refused' );
	$wrongNew = $action;
	$wrongNew['new_sha256'] = str_repeat( '0', 64 );
	same( [ 'status' => 'preview_mismatch' ], CorrectionWriter::apply(
		$id, $wrongNew, $language, $user, $approved['sha256']
	), 'Incorrect expected output digest refused' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	same( $first->getId(), $lookup->getRevisionByTitle(
		Title::newFromText( 'WD reconciliation first' ), 0, IDBAccessObject::READ_LATEST
	)->getId(), 'All refused attempts leave the original revision intact' );

	$newFourth = $save( 'WD reconciliation fourth', $source . "\nLater edit, after approval" );
	$apply( 'first-batch', true, $approved['sha256'], 1 )->execute();
	$journal = static function ( string $name ) use ( $work ): array {
		return array_map( static fn ( string $line ): array => json_decode( $line, true, 512, JSON_THROW_ON_ERROR ),
			file( $work . '/' . $name . '.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) );
	};
	$events = $journal( 'first-batch' );
	same( [ 'start', 'attempt', 'result', 'summary' ], array_column( $events, 'type' ), 'Durable per-page journal' );
	same( 'saved', $events[2]['status'], 'Approved edit saved through PageUpdater' );
	same( 1, $events[3]['saved'], 'One page in first batch' );
	$current = $lookup->getRevisionByTitle( Title::newFromText( 'WD reconciliation first' ), 0, IDBAccessObject::READ_LATEST );
	same( $first->getId(), $current->getParentId(), 'Normal revision with original parent' );
	same( $user->getId(), $current->getUser()->getId(), 'Existing actor credited' );
	same( $target, $current->getContent( SlotRecord::MAIN )->getText(), 'Exact preview persisted, including quotation and page' );
	same( $events[2]['new_revision'], $current->getId(), 'Journal contains saved revision' );
	same( $language === 'fr' ? 'Correction des références bibliographiques' : 'Correction of bibliographic references',
		$current->getComment()->text, 'Localized public edit summary without technical digest' );
	same( 1, (int)$db->newSelectQueryBuilder()->select( 'rc_bot' )->from( 'recentchanges' )
		->where( [ 'rc_this_oldid' => $current->getId() ] )->caller( __METHOD__ )->fetchField(),
		'Native recentchanges bot flag follows the existing bot right' );
	$indexed = $db->newSelectQueryBuilder()->select( [ 'wbr_hash', 'wbr_revision' ] )
		->from( ReferenceIndex::TABLE )->where( [ 'wbr_page' => $first->getPageId() ] )
		->caller( __METHOD__ )->fetchRow();
	same( $to, $indexed->wbr_hash, 'Normal save hook reconciles autocomplete identity' );
	same( $current->getId(), (int)$indexed->wbr_revision, 'Index bound to new revision' );

	$apply( 'second-batch', true, $approved['sha256'], 20, $events[3]['resume_after'] )->execute();
	$events2 = $journal( 'second-batch' );
	same( 'stale_or_unavailable', $events2[2]['status'], 'Change made after approval is not overwritten' );
	same( 0, $events2[3]['saved'], 'Second batch edits no page' );
	same( $newFourth->getId(), $lookup->getRevisionByTitle(
		Title::newFromText( 'WD reconciliation fourth' ), 0, IDBAccessObject::READ_LATEST
	)->getId(), 'Concurrent human revision preserved' );
	$apply( 'repeat', true, $approved['sha256'] )->execute();
	$repeat = $journal( 'repeat' );
	same( 0, $repeat[array_key_last( $repeat )]['saved'], 'Replaying approved plan cannot create duplicate revisions' );
	same( $current->getId(), $lookup->getRevisionByTitle(
		Title::newFromText( 'WD reconciliation first' ), 0, IDBAccessObject::READ_LATEST
	)->getId(), 'Already reconciled page left alone' );
	echo "OK: $language ({$db->getType()}) explicit approval, permission and digest guards, batch journal, exact persisted revision, index refresh and post-preview conflict refusal\n";

	// Fresh export after a partial earlier application. A unique keyboard
	// spelling need not exist in the source corpus; real writer guards and
	// index hooks must work on that deterministic new identity as well.
	$keyboardSource = str_replace( [ 'Le Suicide', 'SECRET EXCERPT' ],
		[ 'L’œuvre d’Émile «unique»…', 'SECRET EXCERPT d’auteur…' ], $target );
	$linkName = $language === 'fr' ? 'lien' : 'link';
	$keyboardSource = str_replace( '}}}}', '|' . $linkName . '=https://example.test/edition#page=42}}}}', $keyboardSource );
	$keyboardExpected = str_replace( 'L’œuvre d’Émile «unique»…', "L'oeuvre d'Émile «unique»...", $keyboardSource );
	$keyboardRevision = $save( 'WD reconciliation keyboard', $keyboardSource );
	$keyboardId = (int)$keyboardRevision->getPageId();
	$freshExport = new ExportBibliography();
	$freshExport->setOption( 'output', $work . '/keyboard-export.json' );
	$freshExport->execute();
	$prepare = [ PHP_BINARY, dirname( __DIR__ ) . '/maintenance/PrepareKeyboardBibliographyPlan.php',
		$work . '/export.json', $work . '/plan.json', $work . '/keyboard-export.json',
		$work . '/keyboard-plan.json', $work . '/keyboard-review.json' ];
	$process = proc_open( $prepare, [ STDIN, STDOUT, STDERR ], $pipes );
	check( is_resource( $process ) && proc_close( $process ) === 0, 'Offline keyboard rebase succeeds' );
	$keyboardReview = Reconciliation::readJson( $work . '/keyboard-review.json' )['data'];
	check( $keyboardReview['statistics']['pages'] >= 1, 'New review includes the keyboard fixture' );
	$keyboardPreview = new PreviewBibliographyCorrections();
	$keyboardPreview->setOption( 'snapshot', $work . '/keyboard-export.json' );
	$keyboardPreview->setOption( 'plan', $work . '/keyboard-plan.json' );
	$keyboardPreview->setOption( 'output', $work . '/keyboard-preview.json' );
	$keyboardPreview->execute();
	$keyboardApproval = Reconciliation::readJson( $work . '/keyboard-preview.json' );
	$keyboardPages = array_column( $keyboardApproval['data']['pages'], null, 'id' );
	same( 'ready', $keyboardPages[$keyboardId]['status'], 'New unobserved keyboard spelling previewed' );
	same( hash( 'sha256', $keyboardExpected ), $keyboardPages[$keyboardId]['new_sha256'], 'Exact normalized content' );
	$writer = $apply( 'keyboard', true, $keyboardApproval['sha256'], 1, $keyboardId - 1 );
	$writer->setOption( 'snapshot', $work . '/keyboard-export.json' );
	$writer->setOption( 'plan', $work . '/keyboard-plan.json' );
	$writer->setOption( 'preview', $work . '/keyboard-preview.json' );
	$writer->execute();
	$keyboardEvents = $journal( 'keyboard' );
	same( 'saved', $keyboardEvents[2]['status'], 'Keyboard plan saved a normal revision' );
	$savedKeyboard = $lookup->getRevisionByTitle(
		Title::newFromText( 'WD reconciliation keyboard' ), 0, IDBAccessObject::READ_LATEST
	);
	same( $keyboardExpected, $savedKeyboard->getContent( SlotRecord::MAIN )->getText(),
		'Only metadata changed, citation and passage link untouched' );
	same( ReferenceExtractor::extract( $keyboardExpected, $language )[0]['hash'],
		$db->newSelectQueryBuilder()->select( 'wbr_hash' )->from( ReferenceIndex::TABLE )
			->where( [ 'wbr_page' => $keyboardId ] )->caller( __METHOD__ )->fetchField(),
		'Normalized identity refreshed by ordinary save hook' );
	echo "OK: $language ({$db->getType()}) fresh keyboard plan, exact preview, revision and refreshed index\n";

	// Exercise the separate structure plan through the actual preview and
	// writer in both languages and storage engines, not only the pure rules.
	$workName = $language === 'fr' ? 'ouvrage' : 'work';
	$publisherName = $language === 'fr' ? 'édition' : 'publisher';
	$articleSource = str_replace( 'Le Suicide', 'Fixture Journal', $source );
	$articleSource = str_replace( '}}}}', '|' . $linkName . '=https://example.test/news#section}}}}', $articleSource );
	$bookSource = str_replace( $workName . '=Le Suicide', 'article=«Fixture book»|' . $workName . '=Fixture Press', $source );
	$articleExpected = str_replace( '|' . $workName . '=', '|article=Fixture story|' . $workName . '=', $articleSource );
	$bookExpected = str_replace( [
		'|date=1960',
		'article=«Fixture book»|' . $workName . '=Fixture Press',
	], [
		'|' . $publisherName . '=Fixture Press|date=1960',
		$workName . '=«Fixture book»',
	], $bookSource );
	$structureArticle = $save( 'WD reconciliation structure article', $articleSource );
	$structureBook = $save( 'WD reconciliation structure book', $bookSource );
	$structureExport = new ExportBibliography();
	$structureExport->setOption( 'output', $work . '/structure-export.json' );
	$structureExport->execute();
	$structureInput = Reconciliation::readJson( $work . '/structure-export.json' );
	$evidence = [ 'reason' => 'Verified structure', 'evidence' => 'Original fixture publication',
		'source_url' => 'https://example.test/source' ];
	Reconciliation::writeJson( $work . '/structure-plan.json', [
		'version' => 1, 'type' => Reconciliation::STRUCTURE_PLAN,
		'wiki' => $structureInput['data']['wiki'], 'snapshot_sha256' => $structureInput['sha256'],
		'corrections' => [
			[ 'from' => ReferenceExtractor::extract( $articleSource, $language )[0]['hash'],
				'operation' => 'complete_article', 'article' => 'Fixture story',
				'pages' => [ (int)$structureArticle->getPageId() ] ] + $evidence,
			[ 'from' => ReferenceExtractor::extract( $bookSource, $language )[0]['hash'],
				'operation' => 'article_to_work_and_publisher',
				'pages' => [ (int)$structureBook->getPageId() ] ] + $evidence,
		],
	] );
	$structurePreview = new PreviewBibliographyCorrections();
	$structurePreview->setOption( 'snapshot', $work . '/structure-export.json' );
	$structurePreview->setOption( 'plan', $work . '/structure-plan.json' );
	$structurePreview->setOption( 'output', $work . '/structure-preview.json' );
	$structurePreview->execute();
	$structureApproval = Reconciliation::readJson( $work . '/structure-preview.json' );
	$structurePages = array_column( $structureApproval['data']['pages'], null, 'id' );
	foreach ( [ [ $structureArticle, $articleExpected ], [ $structureBook, $bookExpected ] ] as [ $rev, $expected ] ) {
		$row = $structurePages[$rev->getPageId()];
		same( 'ready', $row['status'], 'Structural preview is ready' );
		same( hash( 'sha256', $expected ), $row['new_sha256'], 'Exact structural preview content' );
	}
	$writer = $apply( 'structure', true, $structureApproval['sha256'] );
	$writer->setOption( 'snapshot', $work . '/structure-export.json' );
	$writer->setOption( 'plan', $work . '/structure-plan.json' );
	$writer->setOption( 'preview', $work . '/structure-preview.json' );
	$writer->execute();
	$structureEvents = $journal( 'structure' );
	same( 2, $structureEvents[array_key_last( $structureEvents )]['saved'], 'Both structural edits saved' );
	foreach ( [ [ $structureArticle, $articleExpected ], [ $structureBook, $bookExpected ] ] as [ $rev, $expected ] ) {
		$current = $lookup->getRevisionByTitle(
			$factory->newFromID( $rev->getPageId() )->getTitle(), 0, IDBAccessObject::READ_LATEST
		);
		same( $expected, $current->getContent( SlotRecord::MAIN )->getText(), 'Exact structure edit saved' );
		same( ReferenceExtractor::extract( $expected, $language )[0]['hash'],
			$db->newSelectQueryBuilder()->select( 'wbr_hash' )->from( ReferenceIndex::TABLE )
				->where( [ 'wbr_page' => $rev->getPageId() ] )->caller( __METHOD__ )->fetchField(),
			'Structural identity refreshed in autocomplete index' );
	}
	echo "OK: $language ({$db->getType()}) explicit structure plan, exact preview and native save with refreshed index\n";

	// Cleanup-only rules keep the metadata hash but create a new revision.
	// An author-only plan can also remove other empty bibliography fields.
	$authorName = $language === 'fr' ? 'auteurs' : 'authors';
	$authorSource = str_replace(
		[ $authorName . '=E. Durkheim', $workName . '=Le Suicide', 'date=1960' ],
		[ $authorName . '=', $workName . '=Fixture authorless book', 'date=1960|article=|volume=' ],
		$source
	);
	$authorExpected = str_replace(
		[ $authorName . '=|', '|article=|volume=' ],
		[ $authorName . '=Ada Test|', '' ],
		$authorSource
	);
	$cleanupSource = str_replace( $workName . '=Le Suicide', $workName . '=Fixture empty book|article= |volume=', $source );
	$cleanupExpected = str_replace( '|article= |volume=', '', $cleanupSource );
	$authorRevision = $save( 'WD reconciliation missing authors', $authorSource );
	$cleanupRevision = $save( 'WD reconciliation empty metadata', $cleanupSource );
	$enrichExport = new ExportBibliography();
	$enrichExport->setOption( 'output', $work . '/enrich-export.json' );
	$enrichExport->execute();
	$enrichInput = Reconciliation::readJson( $work . '/enrich-export.json' );
	$authorHash = ReferenceExtractor::extract( $authorSource, $language )[0]['hash'];
	$cleanupHash = ReferenceExtractor::extract( $cleanupSource, $language )[0]['hash'];
	Reconciliation::writeJson( $work . '/enrich-plan.json', [
		'version' => 1, 'type' => Reconciliation::ENRICHMENT_PLAN,
		'wiki' => $enrichInput['data']['wiki'], 'snapshot_sha256' => $enrichInput['sha256'],
		'remove_empty_metadata' => true,
		'corrections' => [ [
			'from' => $authorHash, 'authors' => 'Ada Test', 'reason' => 'Reviewed original byline',
			'evidence' => [ 'kind' => 'external', 'url' => 'https://example.test/book', 'note' => 'Fixture byline' ],
			'pages' => [ (int)$authorRevision->getPageId() ],
		] ],
	] );
	$enrichPreview = new PreviewBibliographyCorrections();
	$enrichPreview->setOption( 'snapshot', $work . '/enrich-export.json' );
	$enrichPreview->setOption( 'plan', $work . '/enrich-plan.json' );
	$enrichPreview->setOption( 'output', $work . '/enrich-preview.json' );
	$enrichPreview->execute();
	$enrichApproval = Reconciliation::readJson( $work . '/enrich-preview.json' );
	$enrichPages = array_column( $enrichApproval['data']['pages'], null, 'id' );
	foreach ( [ [ $authorRevision, $authorExpected ], [ $cleanupRevision, $cleanupExpected ] ] as [ $rev, $expected ] ) {
		$row = $enrichPages[$rev->getPageId()];
		same( 'ready', $row['status'], 'Enrichment and cleanup preview ready' );
		same( hash( 'sha256', $expected ), $row['new_sha256'], 'Exact author and empty metadata preview' );
	}
	$writer = $apply( 'enrich', true, $enrichApproval['sha256'] );
	$writer->setOption( 'snapshot', $work . '/enrich-export.json' );
	$writer->setOption( 'plan', $work . '/enrich-plan.json' );
	$writer->setOption( 'preview', $work . '/enrich-preview.json' );
	$writer->execute();
	$enrichEvents = $journal( 'enrich' );
	check( $enrichEvents[array_key_last( $enrichEvents )]['saved'] >= 2, 'Both bulk enrichment fixtures saved' );
	foreach ( [ [ $authorRevision, $authorExpected ], [ $cleanupRevision, $cleanupExpected ] ] as [ $rev, $expected ] ) {
		$current = $lookup->getRevisionByTitle(
			$factory->newFromID( $rev->getPageId() )->getTitle(), 0, IDBAccessObject::READ_LATEST
		);
		same( $expected, $current->getContent( SlotRecord::MAIN )->getText(), 'Exact author/cleanup bytes persisted' );
		$indexed = $db->newSelectQueryBuilder()->select( [ 'wbr_hash', 'wbr_revision' ] )
			->from( ReferenceIndex::TABLE )->where( [ 'wbr_page' => $rev->getPageId() ] )
			->caller( __METHOD__ )->fetchRow();
		same( ReferenceExtractor::extract( $expected, $language )[0]['hash'], $indexed->wbr_hash,
			'Enrichment index hash matches the saved metadata' );
		same( (int)$current->getId(), (int)$indexed->wbr_revision, 'Cleanup-only revision refreshes index provenance' );
	}
	same( $cleanupHash, ReferenceExtractor::extract( $cleanupExpected, $language )[0]['hash'],
		'Deleting empty metadata does not change exact bibliographic identity' );
	echo "OK: $language ({$db->getType()}) bulk author enrichment and empty parameter cleanup through native preview and save\n";


	// Two incomplete references converge on an identity absent from the
	// export. Exercise the real preview, writer and index hooks in FR/EN.
	$metadataBase = str_replace( $workName . '=Le Suicide', 'article=Fixture metadata article', $source );
	$metadataBase = str_replace( '}}}}', '|' . $linkName . '=https://example.test/metadata}}}}', $metadataBase );
	$metadataA = str_replace( 'date=1960', 'date=1960|' . $publisherName . '=', $metadataBase );
	$metadataB = str_replace( $authorName . '=E. Durkheim|', $workName . '=Fixture Journal|', $metadataBase );
	$metadataAExpected = str_replace(
		[ '|date=1960', '|' . $publisherName . '=' ],
		[ '|' . $workName . '=Fixture Journal|date=1960', '' ], $metadataA
	);
	$metadataBExpected = str_replace( '|' . $workName . '=', '|' . $authorName . '=E. Durkheim|' . $workName . '=', $metadataB );
	$metadataRevisionA = $save( 'WD reconciliation metadata A', $metadataA );
	$metadataRevisionB = $save( 'WD reconciliation metadata B', $metadataB );
	$metadataExport = new ExportBibliography();
	$metadataExport->setOption( 'output', $work . '/metadata-export.json' );
	$metadataExport->execute();
	$metadataInput = Reconciliation::readJson( $work . '/metadata-export.json' );
	$hashA = ReferenceExtractor::extract( $metadataA, $language )[0]['hash'];
	$hashB = ReferenceExtractor::extract( $metadataB, $language )[0]['hash'];
	$mergedHash = ReferenceExtractor::extract( $metadataAExpected, $language )[0]['hash'];
	same( $mergedHash, ReferenceExtractor::extract( $metadataBExpected, $language )[0]['hash'],
		'Complementary fixtures share one new identity' );
	check( !isset( Reconciliation::snapshot( $metadataInput['data'] )[$mergedHash] ),
		'New identity absent from original export' );
	Reconciliation::writeJson( $work . '/metadata-plan.json', [
		'version' => 1, 'type' => Reconciliation::METADATA_PLAN,
		'wiki' => $metadataInput['data']['wiki'], 'snapshot_sha256' => $metadataInput['sha256'],
		'corrections' => [
			[ 'from' => $hashA, 'changes' => [ 'work' => 'Fixture Journal' ],
				'reason' => 'Reviewed publication', 'evidence' => [
					'work' => [ 'kind' => 'corpus', 'hash' => $hashB, 'note' => 'Same document' ],
				] ],
			[ 'from' => $hashB, 'changes' => [ 'authors' => 'E. Durkheim' ],
				'reason' => 'Reviewed author', 'evidence' => [
					'authors' => [ 'kind' => 'corpus', 'hash' => $hashA, 'note' => 'Same document' ],
				] ],
		],
	] );
	$metadataPreview = new PreviewBibliographyCorrections();
	$metadataPreview->setOption( 'snapshot', $work . '/metadata-export.json' );
	$metadataPreview->setOption( 'plan', $work . '/metadata-plan.json' );
	$metadataPreview->setOption( 'output', $work . '/metadata-preview.json' );
	$metadataPreview->execute();
	$metadataApproval = Reconciliation::readJson( $work . '/metadata-preview.json' );
	$metadataPages = array_column( $metadataApproval['data']['pages'], null, 'id' );
	foreach ( [ [ $metadataRevisionA, $metadataAExpected ], [ $metadataRevisionB, $metadataBExpected ] ] as [ $rev, $expected ] ) {
		$row = $metadataPages[$rev->getPageId()];
		same( 'ready', $row['status'], 'Reviewed metadata preview ready' );
		same( hash( 'sha256', $expected ), $row['new_sha256'], 'Exact complementary metadata preview' );
	}
	$writer = $apply( 'metadata', true, $metadataApproval['sha256'] );
	$writer->setOption( 'snapshot', $work . '/metadata-export.json' );
	$writer->setOption( 'plan', $work . '/metadata-plan.json' );
	$writer->setOption( 'preview', $work . '/metadata-preview.json' );
	$writer->execute();
	$metadataEvents = $journal( 'metadata' );
	same( 2, $metadataEvents[array_key_last( $metadataEvents )]['saved'], 'Both complementary edits saved' );
	foreach ( [ [ $metadataRevisionA, $metadataAExpected ], [ $metadataRevisionB, $metadataBExpected ] ] as [ $rev, $expected ] ) {
		$current = $lookup->getRevisionByTitle(
			$factory->newFromID( $rev->getPageId() )->getTitle(), 0, IDBAccessObject::READ_LATEST
		);
		same( $expected, $current->getContent( SlotRecord::MAIN )->getText(), 'Exact metadata bytes persisted' );
		$indexed = $db->newSelectQueryBuilder()->select( [ 'wbr_hash', 'wbr_revision' ] )
			->from( ReferenceIndex::TABLE )->where( [ 'wbr_page' => $rev->getPageId() ] )
			->caller( __METHOD__ )->fetchRow();
		same( $mergedHash, $indexed->wbr_hash, 'Both pages indexed under the same new identity' );
		same( (int)$current->getId(), (int)$indexed->wbr_revision, 'Index bound to saved revision' );
	}
	echo "OK: $language ({$db->getType()}) reviewed complementary metadata, exact preview and native save with shared index identity\n";

} finally {
	foreach ( glob( $work . '/*' ) as $file ) {
		unlink( $file );
	}
	rmdir( $work );
}
