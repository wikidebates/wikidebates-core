<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

/** Fixed, guarded native event entrypoint for the disposable HTTP lab. */
if (!defined('WD_TEST_HTTP_FILE_EVENT_ENTRYPOINT') ||
	WD_TEST_HTTP_FILE_EVENT_ENTRYPOINT !== true ||
	getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' ||
	getenv('WD_TEST_INDIRECT_FILE_RETENTION') !== '1' || PHP_SAPI !== 'cli') {
	throw new RuntimeException('Not a guarded file event fixture');
}

final class WDGraphHttpFileEvent extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption('page-id', 'Disposable subject ID', true, true);
		$this->addOption('event', 'Fixed event', true, true);
		$this->addOption('actor-id', 'Disposable editor ID', true, true);
	}

	public function execute() {
		global $cfg, $state;
		$services = $this->getServiceContainer();
		if (!wdGraphHttpDatabaseAllowed($cfg, $state) ||
			WikiMap::getCurrentWikiId() !== $cfg['database'] ||
			$services->getMainConfig()->get('LanguageCode') !== $cfg['language'] ||
			!FileReplayPolicy::indirectEnabled()) {
			throw new RuntimeException('Invalid disposable file event wiki or policy');
		}
		$id = (int)$this->getOption('page-id');
		$title = Title::newFromID($id);
		$actor = $services->getUserFactory()->newFromId((int)$this->getOption('actor-id'));
		if (!$title || $title->getNamespace() !== NS_MAIN ||
			$title->getDBkey() !== 'WD_native_recent_B_child' || !$actor->getId()) {
			throw new RuntimeException('Not the exact disposable subject');
		}
		$page = $services->getWikiPageFactory()->newFromTitle($title);
		$before = ['revision' => (int)$page->getLatest(), 'touched' => (string)$page->getTouched()];
		$event = $this->getOption('event');
		if ($event === 'purge') {
			// Give the native touch a distinct timestamp, not a synthetic SQL edit.
			$deadline = microtime(true) + 2.5;
			while (wfTimestampNow() <= $before['touched'] && microtime(true) < $deadline) {
				usleep(20000);
			}
			if (!$page->doPurge()) { throw new RuntimeException('Native purge failed'); }
		} elseif ($event === 'save' || $event === 'null-save') {
			$content = $page->getContent();
			if (!$content || $content->getModel() !== CONTENT_MODEL_WIKITEXT) {
				throw new RuntimeException('Unexpected fixture content');
			}
			if ($event === 'save') {
				$source = $content->serialize();
				$needle = 'WD graph readable summary changed';
				if (substr_count($source, $needle) !== 1) {
					throw new RuntimeException('Unexpected own-save fixture source');
				}
				$content = ContentHandler::makeContent(str_replace($needle,
					'WD graph readable summary after own save', $source), $title);
			}
			$updater = $page->newPageUpdater($actor);
			$updater->setContent(SlotRecord::MAIN, $content);
			$updater->saveRevision(CommentStoreComment::newUnsavedComment('Disposable file event fixture'), EDIT_SUPPRESS_RC);
			if (!$updater->wasSuccessful() || $updater->getEditResult()->isNullEdit() !== ($event === 'null-save')) {
				throw new RuntimeException('Native save did not produce expected revision outcome');
			}
		} else {
			throw new RuntimeException('Unknown disposable event');
		}
		$factory = $services->getDBLoadBalancerFactory();
		$factory->commitPrimaryChanges(__METHOD__);
		DeferredUpdates::doUpdates();
		$factory->commitPrimaryChanges(__METHOD__);
		Title::clearCaches();
		$page = $services->getWikiPageFactory()->newFromID($id);
		$after = ['revision' => (int)$page->getLatest(), 'touched' => (string)$page->getTouched()];
		if (($event === 'save') === ($after['revision'] === $before['revision']) ||
			($event === 'purge' && $after['touched'] <= $before['touched'])) {
			throw new RuntimeException('Native event identity did not change as expected');
		}
		$this->output(json_encode(['event' => $event, 'before' => $before, 'after' => $after],
			JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
}

$maintClass = WDGraphHttpFileEvent::class;
