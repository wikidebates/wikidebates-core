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
})();

$services = MediaWikiServices::getInstance();
$db = ReferenceIndex::database();
check( !ReferenceIndex::available( $db ), 'Export independent of autocomplete index' );
$user = User::newSystemUser( 'WD reconciliation fixture', [ 'steal' => false ] );
check( $user !== null, 'Test author exists' );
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
	same( 2, count( $refs[$from]['pages'] ), 'Source used on two pages' );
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
	foreach ( [ $first, $second, $newThird ] as $revision ) {
		$current = $lookup->getRevisionById( $revision->getId(), IDBAccessObject::READ_LATEST );
		$page = $factory->newFromID( $revision->getPageId() );
		same( $revision->getId(), $lookup->getRevisionByTitle(
			$page->getTitle(), 0, IDBAccessObject::READ_LATEST
		)->getId(), 'Simulation does not create revisions' );
	}
	check( !ReferenceIndex::available( $db ), 'No index table created by the audit' );
	echo "OK: $language live export and offline audit, exact preview and stale revision rejection without any writes\n";
} finally {
	foreach ( glob( $work . '/*.json' ) as $file ) {
		unlink( $file );
	}
	rmdir( $work );
}
