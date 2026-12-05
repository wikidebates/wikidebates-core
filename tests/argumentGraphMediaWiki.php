<?php

/** Synthetic fixture only: the shared harness creates a fresh disposable wiki. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
check( !GraphStore::available( $db ), 'The staging tables are not automatically installed' );
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
check( GraphStore::available( $db ), 'Both real staging tables installed explicitly' );
$config = AutoParentLink::supportedConfig( $language );
$user = User::newSystemUser( 'WD graph fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$flush = static function () use ( $services ): void {
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture saved' );
	$flush();
	return $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
};
$argumentTemplate = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$save( $argumentTemplate, 'Graph template version one' );
$child = Title::newFromText( 'WD graph child' );
$alias = Title::newFromText( 'WD graph alias' );
$parent = Title::newFromText( 'WD graph parent' );
$childRevision = $save( $child, '{{' . $config['argumentTemplate'] . '}}' );
$aliasRevision = $save( $alias, '#REDIRECT [[' . $child->getPrefixedText() . ']]' );
$parentRevision = $save( $parent, '{{' . $config['argumentTemplate'] . '}}' );
$parentId = $parentRevision->getPageId();
$count = static fn ( string $table ): int => (int)$db->newSelectQueryBuilder()
	->select( 'COUNT(*)' )->from( $table )->caller( __METHOD__ )->fetchField();
same( 0, $count( GraphStore::PAGES ), 'Ordinary saves never stage a graph candidate' );

// A real current anonymous ParserCache entry carrying a synthetic native
// projection. This tests the storage boundary, not the full renderer.
$seed = static function ( RevisionRecord $revision, array $left, array $right ) use ( $services, $parent, $language ): void {
	$page = $services->getPageStore()->getPageById( $revision->getPageId(), IDBAccessObject::READ_LATEST );
	$options = ParserOptions::newFromAnon();
	$options->setRenderReason( 'wikidebates-argument-map' );
	$source = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC )->getText();
	$output = $services->getParserFactory()->create()->parse(
		$source, $parent, $options, true, true, $revision->getId()
	);
	ArgumentMapProjection::record( $output, ArgumentMapProjection::compact( 'argument', $language, $left, $right ) );
	$output->setCacheTime( wfTimestampNow() );
	$output->setCacheRevisionId( $revision->getId() );
	$output->updateCacheExpiry( 120 );
	$cache = $services->getParserCache();
	$cache->save( $output, $page, $options );
	$hit = $cache->get( $page, $options );
	check( $hit && ArgumentMapProjection::fromOutput( $hit )['status'] === 'candidate',
		'Real ParserCache contains the candidate projection' );
};
$item = static fn ( string $page ): array => [ 'page' => $page, 'title' => 'Displayed title' ];
$left = [ $item( $child->getText() ), $item( $alias->getText() ), $item( $child->getText() ) ];
$right = [ $item( 'WD graph missing' ), $item( str_repeat( 'x', 300 ) ) ];
$seed( $parentRevision, $left, $right );
$candidate = GraphCandidate::capture( $parent );
check( $candidate !== null && $candidate->sourceStillCurrent(), 'Current public source and dependencies captured' );
check( count( $candidate->dependencies ) > 0, 'Actual template dependency observed' );
same( 'staged', GraphStore::stage( $parent ), 'First explicit stage succeeds' );
same( 'unchanged-edges', GraphStore::stage( $parent ), 'Unchanged projection does not rewrite edges' );
same( 1, $count( GraphStore::PAGES ), 'One source state' );
same( 5, $count( GraphStore::EDGES ), 'Five occurrences, including invalid/missing targets' );

$rows = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => $parentId ] )->orderBy( [ 'wage_type', 'wage_position' ] )
	->caller( __METHOD__ )->fetchResultSet();
$edges = [];
foreach ( $rows as $row ) {
	$edges[] = $row;
}
same( [ 'argument', 'argument', 'argument', 'missing', 'invalid' ], array_column( $edges, 'wage_resolution' ),
	'Real title and redirect resolution' );
same( $childRevision->getPageId(), (int)$edges[1]->wage_child, 'Alias resolves to actual child' );
same( $aliasRevision->getPageId(), (int)$edges[1]->wage_target_page, 'Alias retains actual direct ID' );
same( $childRevision->getId(), (int)$edges[0]->wage_target_revision, 'Direct resolution records revision' );

// The old snapshot must not be certified after a template edit.
$save( $argumentTemplate, 'Graph template version two' );
check( !$candidate->sourceStillCurrent(), 'Dependency edit invalidates old snapshot' );
$seed( $parentRevision, $left, $right );
check( GraphCandidate::capture( $parent ) !== null, 'Fresh dependency snapshot available' );

// A hidden target is not an observed argument even when its old row existed.
$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $childRevision->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$hidden = GraphCandidate::capture( $parent );
check( $hidden !== null, 'Public source can still be observed' );
same( 'unverified', $hidden->edges[0]['wage_resolution'], 'Hidden target not resolved' );
same( null, $hidden->edges[0]['wage_child'], 'No hidden child ID' );
$db->update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $childRevision->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );

// A new revision with an empty projection replaces every previous occurrence.
$parentRevision = $save( $parent, '{{' . $config['argumentTemplate'] . '|fixture=changed}}' );
check( !$candidate->sourceStillCurrent(), 'Old source revision rejected' );
$seed( $parentRevision, [], [] );
same( 'staged', GraphStore::stage( $parent ), 'New empty projection staged' );
same( 1, $count( GraphStore::PAGES ), 'Explicit zero-edge page state retained' );
same( 0, $count( GraphStore::EDGES ), 'Previous occurrences removed' );
$state = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => $parentId ] )->caller( __METHOD__ )->fetchRow();
same( $parentRevision->getId(), (int)$state->wagp_revision, 'State tracks newest revision' );
same( 'candidate', $state->wagp_status, 'No authoritative state introduced' );

$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $parentRevision->getId() ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( 'unavailable', GraphStore::stage( $parent ), 'Hidden source cannot be staged' );
echo "OK: $language {$db->getType()} real cache, source revisions, dependency fence, visibility and transactional staging\n";
