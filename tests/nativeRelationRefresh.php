<?php

/** Native write-path invalidation without SMW or SRF, in an isolated wiki. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\Wikidebates\ArgumentRelationRefresh;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

check( !NativeSemanticApi::available(), 'Fixture runs without SMW' );
$services = MediaWikiServices::getInstance();
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$user = User::newSystemUser( 'WD native relation refresh fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Native refresh fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save: ' . $title->getText() );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved fixture revision' );
	$flush();
	return $revision;
};
$save( Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] ),
	'<includeonly>{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}</includeonly>' );
$role = array_key_first( $config['types'] );
$map = $config['types'][$role];
$parent = Title::newFromText( 'WD native refresh parent' );
$child = Title::newFromText( 'WD native refresh child' );
$source = '{{' . $config['argumentTemplate'] . '}}';
$childRev = $save( $child, $source );
$save( $parent, '{{' . $config['debateTemplate'] . '|' . $map['parameter'] .
	'={{' . $map['template'] . '|page=' . $child->getText() . '}}}}' );
$cache = $services->getParserCache();
$options = ParserOptions::newFromAnon();
$options->setRenderReason( 'wikidebates-argument-map' );
$page = static fn () => $services->getPageStore()->getPageById( $childRev->getPageId(), IDBAccessObject::READ_LATEST );
$warm = static function () use ( $cache, $page, $options, $child, $childRev, $source, $commit ): void {
	$output = ArgumentMapProjection::parse( $source, $child, $childRev->getId(), $options );
	$cache->save( $output, $page(), $options );
	$commit();
	check( (bool)$cache->get( $page(), $options ), 'Real current parser cache populated' );
	$commit();
};
$assertCached = static function ( bool $expected, string $label ) use ( $cache, $page, $options, $commit ): void {
	same( $expected, (bool)$cache->get( $page(), $options ), $label );
	$commit();
};

$warm();
AutoParentLink::refreshLinkedArgument( $parent, $child, $childRev->getId() + 1, $role, $config, true );
$flush();
$assertCached( true, 'Stale child revision cannot purge a current cache' );
ArgumentRelationRefresh::afterRename( $child, $childRev->getPageId() + 100000, [] );
$flush();
$assertCached( true, 'Wrong moved page identity cannot purge a current cache' );

AutoParentLink::refreshLinkedArgument( $parent, $child, $childRev->getId(), $role, $config, true );
$flush();
$assertCached( false, 'Committed literal attachment invalidates current parser cache without SMW' );
$warm();
ArgumentRelationRefresh::afterRename( $child, $childRev->getPageId(), [] );
$flush();
$assertCached( false, 'Verified rename refresh invalidates native cache without SMW' );

$actual = $services->getRevisionLookup()->getRevisionByTitle( $child, 0, IDBAccessObject::READ_LATEST );
same( $childRev->getId(), $actual->getId(), 'Refresh never creates another child revision' );
echo "OK: native attachment and rename cache refresh without SMW ($language)\n";
