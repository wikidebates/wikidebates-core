<?php

/** Run the same A/B guard study on the existing disposable MariaDB harness. */
$language = $argv[1] ?? '';
if (!in_array($language, ['fr', 'en'], true) || getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' ||
	!getenv('WD_TEST_MARIADB_SOCKET')) {
	throw new RuntimeException('Explicit disposable MariaDB fixture and fr/en required');
}
putenv('WD_TEST_LANGUAGE=' . $language);
define('WD_TEST_HISTORICAL_CACHE_BOUNDARY', true);
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

$services = MediaWikiServices::getInstance();
$title = Title::newFromText('WD historical cache boundary fixture');
$user = User::newSystemUser('WD historical boundary fixture', ['steal' => false]);
if (!$title || !$user) {
	throw new RuntimeException('Could not construct fixture');
}
$updater = $services->getWikiPageFactory()->newFromTitle($title)->newPageUpdater($user);
$updater->setContent(SlotRecord::MAIN, new WikitextContent('Disposable historical cache boundary.'));
$updater->saveRevision(CommentStoreComment::newUnsavedComment('Disposable fixture'));
if (!$updater->wasSuccessful()) {
	throw new RuntimeException('Could not save fixture');
}
$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
DeferredUpdates::doUpdates();
$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
$run = require __DIR__ . '/readingFragments/historicalCacheBoundaryBenchmark.php';
echo json_encode($run($title->getPrefixedText()) + ['language' => $language], JSON_THROW_ON_ERROR) . "\n";
