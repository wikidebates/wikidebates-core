<?php

/** One of two independent native write transactions in the disposable MariaDB lab. */
require __DIR__ . '/bootstrap.php';

if ( PHP_SAPI !== 'cli' || $wdArgumentDb !== 'mariadb' ||
	getenv( 'WD_ARGUMENT_HTTP_SEMANTIC' ) !== '1' ||
	!in_array( $argv[1] ?? '', [ 'first', 'second' ], true ) ) {
	throw new RuntimeException( 'Only the disposable MariaDB cycle race is supported' );
}

define( 'MEDIAWIKI', true );
define( 'MW_ENTRY_POINT', 'cli' );
define( 'MW_INSTALL_PATH', $wdArgumentInstall );
require MW_INSTALL_PATH . '/includes/BootstrapHelperFunctions.php';
require MW_INSTALL_PATH . '/includes/Setup.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentCycleGuard;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IDatabase;

$side = $argv[1];
$other = $side === 'first' ? 'second' : 'first';
$prefix = $wdArgumentLab . '/cycle-race-' . $side;
$services = MediaWikiServices::getInstance();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
$lb = $services->getDBLoadBalancerFactory();
$user = $services->getUserFactory()->newFromName(
	$side === 'first' ? 'ArgumentHttpEditor' : 'ArgumentHttpOtherEditor'
);
$subject = Title::newFromText( 'WD HTTP cycle race ' . $side );
$target = Title::newFromText( 'WD HTTP cycle race ' . $other );
if ( !$user || !$user->isRegistered() || !$subject || !$target ) {
	throw new RuntimeException( 'Missing disposable race fixture' );
}
$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
$context = new RequestContext();
$context->setUser( $user );
$context->setTitle( $subject );
$lb->commitPrimaryChanges( __METHOD__ );
$db->query( 'SET SESSION innodb_snapshot_isolation = OFF', __METHOD__ );
$db->query( 'SET SESSION innodb_lock_wait_timeout = 5', __METHOD__ );
if ( $db->trxLevel() ) {
	throw new RuntimeException( 'Race requires a fresh transaction' );
}
$section = $db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
try {
	$lookup = $services->getRevisionLookup();
	$previous = $lookup->getRevisionByTitle( $subject, 0, IDBAccessObject::READ_LATEST );
	$content = $previous?->getContent( SlotRecord::MAIN );
	$targetRevision = static function () use ( $db, $target ): int {
		return (int)$db->newSelectQueryBuilder()
			->select( 'page_latest' )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $target->getDBkey() ] )
			->caller( __METHOD__ )->fetchField();
	};
	$snapshot = $targetRevision();
	$text = '{{Argument|justifications={{Justification|page=' . $target->getText() . '}}}}';
	$proof = [];
	if ( !$previous || !$content instanceof WikitextContent || !$snapshot ||
		ArgumentCycleGuard::validate( $context, $subject, $content->getText(), $text, $config, $proof ) !== 'ok' ||
		!$proof || !ArgumentCycleGuard::stage( $subject, $previous, $text, $config, $proof ) ) {
		throw new RuntimeException( 'Both reciprocal additions must pass their initial snapshot validation' );
	}
	file_put_contents( $prefix . '.ready', json_encode( [
		'base' => $previous->getId(),
		'target_revision' => $snapshot,
	], JSON_THROW_ON_ERROR ) );
	$deadline = microtime( true ) + 35;
	while ( !is_file( $prefix . '.go' ) ) {
		if ( microtime( true ) >= $deadline ) {
			throw new RuntimeException( 'Cycle race barrier timed out' );
		}
		usleep( 20000 );
	}
	// The second transaction must retain the old consistent-read snapshot
	// even after the first has committed. Its late locking read must differ.
	$stillObserved = $targetRevision();
	if ( $stillObserved !== $snapshot || !$db->trxLevel() ) {
		throw new RuntimeException( 'Repeatable-read snapshot was not retained' );
	}
	$updater = $services->getWikiPageFactory()->newFromTitle( $subject )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$saved = $updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable reciprocal cycle test' ) );
	$status = $updater->getStatus();
	$result = [
		'success' => $updater->wasSuccessful() && $updater->wasRevisionCreated(),
		'graph_changed' => $status->hasMessage( 'wikidebates-argument-relation-changed' ),
		'base' => $previous->getId(),
		'new_revision' => $saved?->getId(),
		'snapshot_target_before' => $snapshot,
		'snapshot_target_after' => $stillObserved,
	];
	$db->endAtomic( __METHOD__ );
	$section = null;
	$lb->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$lb->commitPrimaryChanges( __METHOD__ );
	file_put_contents( $prefix . '.result', json_encode( $result, JSON_THROW_ON_ERROR ) );
	echo json_encode( $result, JSON_THROW_ON_ERROR ) . "\n";
} finally {
	ArgumentCycleGuard::discard( $subject );
	if ( $section !== null ) {
		$db->cancelAtomic( __METHOD__, $section );
	}
}
