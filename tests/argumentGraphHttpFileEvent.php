<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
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
		$event = $this->getOption('event');
		if (in_array($event, ['subject-delete', 'subject-undelete', 'subject-move'], true)) {
			return $this->subjectLifecycle($services, $actor, $id, $event);
		}
		$templateEvent = in_array($event, ['template-edit', 'template-hide', 'template-restore'], true);
		$subjectVisibilityEvent = in_array($event, ['subject-hide', 'subject-restore'], true);
		$parentVisibilityEvent = in_array($event, ['parent-hide', 'parent-restore'], true);
		$messageEvent = in_array($event, ['message-edit', 'message-hide', 'message-hide-blocked'], true);
		$messageVisibility = $messageEvent && $event !== 'message-edit';
		$messageFixture = $messageEvent && getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
			getenv('GITHUB_ACTIONS') === 'true' && getenv('CI') === 'true' && $title &&
			$title->getNamespace() === NS_MEDIAWIKI && $title->getDBkey() === 'Wd-durable-source-fixture';
		if ($messageEvent && !$messageFixture) {
			throw new RuntimeException('Invalid disposable interface-source event target');
		}
		$parentFixture = getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
			getenv('GITHUB_ACTIONS') === 'true' && getenv('CI') === 'true' && $title &&
			$title->getNamespace() === NS_MAIN && $title->getDBkey() === 'WD_native_recent_A_parent' &&
			in_array($event, ['parent-edit', 'parent-hide', 'parent-restore'], true);
		$projectFixture = getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
			getenv('GITHUB_ACTIONS') === 'true' && getenv('CI') === 'true' && $title &&
			$title->getNamespace() === NS_PROJECT && $title->getDBkey() === 'WD_reviewed_ordinary_page' &&
			in_array($event, ['purge', 'null-save', 'save', 'subject-hide', 'subject-restore'], true);
		if (($parentVisibilityEvent || $event === 'parent-edit') && !$parentFixture) {
			throw new RuntimeException('Invalid disposable parent event target');
		}
		if (!$title || !$actor->getId() || (!$projectFixture && !$parentFixture && !$messageFixture && ($templateEvent
			? $title->getNamespace() !== NS_TEMPLATE || $title->getDBkey() !== 'WD_retained_source_witness'
			: $title->getNamespace() !== NS_MAIN || $title->getDBkey() !== 'WD_native_recent_B_child'))) {
			throw new RuntimeException('Not the exact disposable subject or source');
		}
		if ($event === 'repair') {
			// A real maintenance worker starts a fresh service container.
			// Do not reuse the long-running fixture parent's template/blob
			// caches after an independently committed template edit.
			$db = GraphStore::database();
			$factory = $services->getDBLoadBalancerFactory();
			$pending = GraphChangeJournal::pending($db);
			$factory->commitPrimaryChanges(__METHOD__);
			$result = $pending === [] ? ['status' => 'empty'] :
				GraphRepairBatch::runCampaign(100, 10, false, 50, null, true, true, true);
			if (!in_array($result['status'], ['empty', 'reconciled-candidates'], true) ||
				GraphChangeJournal::pending($db) !== []) {
				// Keep the exact failure reason visible; never publish an
				// artificial checkpoint over an unsuccessful repair.
				throw new RuntimeException('Fresh native repair failed: ' . json_encode($result, JSON_THROW_ON_ERROR));
			}
			$factory->commitPrimaryChanges(__METHOD__);
			$this->output(json_encode(['event' => 'repair', 'status' => $result['status']],
				JSON_THROW_ON_ERROR) . "\n");
			return true;
		}
		$page = $services->getWikiPageFactory()->newFromTitle($title);
		$before = ['revision' => (int)$page->getLatest(), 'touched' => (string)$page->getTouched()];
		$historical = null;
		if ($event === 'template-hide' || $event === 'template-restore' || $subjectVisibilityEvent || $parentVisibilityEvent || $messageVisibility) {
			$latest = $services->getRevisionLookup()->getRevisionById($before['revision']);
			$historical = $latest ? $latest->getParentId() : 0;
			$old = $historical ? $services->getRevisionLookup()->getRevisionById($historical) : null;
			if (!$old || $old->getPageId() !== $id || !$latest) {
				throw new RuntimeException('Unexpected historical fixture');
			}
			$source = $latest->getContent(SlotRecord::MAIN)->serialize();
			if ($messageVisibility ? $source !== 'WD successor public interface source' :
				($parentVisibilityEvent ? !str_contains($source, 'WD successor public parent summary') : ($subjectVisibilityEvent ?
				($projectFixture ? $source !== 'WD revised ordinary public content' :
					!str_contains($source, 'WD graph readable summary after own save')) :
				$source !== 'WD successor public template bytes'))) {
				throw new RuntimeException('Unexpected current fixture source');
			}
			$context = \MediaWiki\Context\RequestContext::getMain();
			$context->setUser($actor);
			$list = \RevisionDeleter::createList('revision', $context, $title, [$historical]);
			$status = $list->setVisibility(['value' => [
				\MediaWiki\Revision\RevisionRecord::DELETED_TEXT => in_array($event, ['template-hide', 'subject-hide', 'parent-hide', 'message-hide', 'message-hide-blocked'], true) ? 1 : 0,
			], 'comment' => 'Disposable retained file visibility']);
			if ($event === 'message-hide-blocked') {
				if ($status->successCount !== 0 || !$status->hasMessage('wikidebates-file-security-fence-unavailable')) {
					throw new RuntimeException('Native RevDel did not refuse at the security fence');
				}
			} elseif (!$status->isOK() || $status->successCount !== 1) {
				throw new RuntimeException('Historical source visibility operation failed');
			}
		} elseif ($event === 'purge') {
			// Give the native touch a distinct timestamp, not a synthetic SQL edit.
			$deadline = microtime(true) + 2.5;
			while (wfTimestampNow() <= $before['touched'] && microtime(true) < $deadline) {
				usleep(20000);
			}
			if (!$page->doPurge()) { throw new RuntimeException('Native purge failed'); }
		} elseif ($event === 'save' || $event === 'null-save' || $event === 'template-edit' || $event === 'parent-edit' || $event === 'message-edit') {
			$content = $page->getContent();
			if (!$content || $content->getModel() !== CONTENT_MODEL_WIKITEXT) {
				throw new RuntimeException('Unexpected fixture content');
			}
			if ($event === 'message-edit') {
				if ($content->serialize() !== 'WD original public interface source') {
					throw new RuntimeException('Unexpected original interface-source fixture');
				}
				$content = ContentHandler::makeContent('WD successor public interface source', $title);
			} elseif ($event === 'template-edit') {
				if ($content->serialize() !== 'WD updated public template bytes') {
					throw new RuntimeException('Unexpected original template fixture');
				}
				$content = ContentHandler::makeContent('WD successor public template bytes', $title);
			} elseif ($event === 'parent-edit') {
				$source = $content->serialize();
				if (substr_count($source, 'Robot edit') !== 1) {
					throw new RuntimeException('Unexpected original graph parent fixture');
				}
				$content = ContentHandler::makeContent(str_replace('Robot edit',
					'WD successor public parent summary', $source), $title);
			} elseif ($event === 'save' && $projectFixture) {
				if ($content->serialize() !== 'Ordinary content independent of the graph') {
					throw new RuntimeException('Unexpected project fixture source');
				}
				$content = ContentHandler::makeContent('WD revised ordinary public content', $title);
			} elseif ($event === 'save') {
				$source = $content->serialize();
				$needle = 'WD graph readable summary changed';
				if (substr_count($source, $needle) !== 1) {
					throw new RuntimeException('Unexpected own-save fixture source');
				}
				$content = ContentHandler::makeContent(str_replace($needle,
					'WD graph readable summary after own save {{WD retained source witness}}', $source), $title);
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
		if (in_array($event, ['save', 'template-edit', 'parent-edit', 'message-edit'], true) === ($after['revision'] === $before['revision']) ||
			($event === 'purge' && $after['touched'] <= $before['touched'])) {
			throw new RuntimeException('Native event identity did not change as expected');
		}
		$observed = [];
		if ($messageVisibility) {
			$bits = $services->getConnectionProvider()->getPrimaryDatabase()->newSelectQueryBuilder()
				->select('rev_deleted')->from('revision')->where(['rev_id' => $historical, 'rev_page' => $id])
				->caller(__METHOD__)->fetchField();
			$expected = $event === 'message-hide-blocked' ? 0 : \MediaWiki\Revision\RevisionRecord::DELETED_TEXT;
			if ($bits === false || (int)$bits !== $expected) {
				throw new RuntimeException('Unexpected native historical interface-source visibility');
			}
			$observed['historical_visibility'] = (int)$bits;
			$factory->commitPrimaryChanges(__METHOD__);
		}
		if ($projectFixture || $parentFixture) {
			$pending = GraphChangeJournal::pending(GraphStore::database());
			$observed = ['graph_pending' => count($pending),
				'global_pending' => in_array(-2, array_column($pending, 'namespace'), true)];
			$factory->commitPrimaryChanges(__METHOD__);
		}
		$this->output(json_encode(['event' => $event, 'before' => $before, 'after' => $after, 'historical' => $historical] +
			$observed, JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
	/** Only the exact disposable subject, with fixed destination and archive identity. */
	private function subjectLifecycle($services, $actor, int $id, string $event): bool {
		$title = Title::makeTitle(NS_MAIN, 'WD_native_recent_B_child');
		$target = Title::makeTitle(NS_MAIN, 'WD_graph_retained_subject_moved');
		$db = GraphStore::database();
		$factory = $services->getDBLoadBalancerFactory();
		$find = static fn(Title $name) => $db->newSelectQueryBuilder()
			->select(['page_id', 'page_latest', 'page_is_redirect'])
			->from('page')->where(['page_namespace' => NS_MAIN, 'page_title' => $name->getDBkey()])
			->caller(__METHOD__)->fetchRow();
		$archive = static fn() => $db->newSelectQueryBuilder()
			->select(['ar_page_id', 'ar_rev_id'])->from('archive')
			->where(['ar_namespace' => NS_MAIN, 'ar_title' => $title->getDBkey()])
			->caller(__METHOD__)->fetchResultSet();
		$row = $find($title);
		if (!$actor->getId() || $id < 1 || $find($target)) {
			throw new RuntimeException('Unexpected lifecycle fixture actor or destination');
		}
		$before = $row ? (int)$row->page_latest : 0;
		$page = $services->getWikiPageFactory()->newFromTitle($title);
		if ($event === 'subject-undelete') {
			if ($row || Title::newFromID($id)) {
				throw new RuntimeException('Disposable subject must be absent before restoration');
			}
			$revisions = [];
			foreach ($archive() as $archived) {
				if ((int)$archived->ar_page_id !== $id) {
					throw new RuntimeException('Unexpected archived page identity');
				}
				$revisions[] = (int)$archived->ar_rev_id;
			}
			if ($revisions === []) {
				throw new RuntimeException('Missing exact archived subject');
			}
			$factory->commitPrimaryChanges(__METHOD__);
			$status = $services->getUndeletePageFactory()->newUndeletePage($page, $actor)
				->undeleteUnsafe('Disposable retained subject restoration');
		} else {
			$source = $page->getContent()?->serialize();
			if (!$row || (int)$row->page_id !== $id || (int)$row->page_is_redirect !== 0 ||
				$before < 1 || !is_string($source) || !str_contains($source, 'WD graph readable summary after own save')) {
				throw new RuntimeException('Unexpected live lifecycle subject');
			}
			$factory->commitPrimaryChanges(__METHOD__);
			$status = $event === 'subject-delete'
				? $services->getDeletePageFactory()->newDeletePage($page, $actor)
					->forceImmediate(true)->deleteUnsafe('Disposable retained subject deletion')
				: $services->getMovePageFactory()->newMovePage($title, $target)
					->move($actor, 'Disposable retained subject move', false);
		}
		if (!$status->isOK()) {
			throw new RuntimeException('Native subject lifecycle failed: ' . $event);
		}
		$factory->commitPrimaryChanges(__METHOD__);
		DeferredUpdates::doUpdates();
		$factory->commitPrimaryChanges(__METHOD__);
		Title::clearCaches();
		$old = $find($title);
		$new = $find($target);
		$after = $event === 'subject-move' ? $new : $old;
		if ($event === 'subject-delete') {
			$found = false;
			foreach ($archive() as $archived) {
				$found = $found || ((int)$archived->ar_page_id === $id && (int)$archived->ar_rev_id === $before);
			}
			if ($old || $new || !$found) {
				throw new RuntimeException('Native delete did not archive the exact subject');
			}
		} elseif (!$after || (int)$after->page_id !== $id || (int)$after->page_is_redirect !== 0 ||
			($event === 'subject-move' ? (bool)$old :
				($new || !in_array((int)$after->page_latest, $revisions, true)))) {
			throw new RuntimeException('Native lifecycle identity mismatch: ' . $event . ' ' .
				json_encode(['before' => $before, 'old' => $old, 'new' => $new], JSON_THROW_ON_ERROR));
		}
		$moveNullRevision = false;
		if ($event === 'subject-move') {
			// MediaWiki 1.43 MovePage creates a real null revision. Do not
			// mistake that technical history entry for an edit of wikicode.
			$moved = $services->getRevisionLookup()->getRevisionById((int)$after->page_latest);
			$moveNullRevision = $moved !== null && $moved->getId() !== $before &&
				$moved->getPageId() === $id && $moved->getParentId() === $before &&
				$moved->getContent(SlotRecord::MAIN)?->serialize() === $source;
			if (!$moveNullRevision) {
				throw new RuntimeException('Native move did not create the expected same-content null revision');
			}
		}
		$factory->commitPrimaryChanges(__METHOD__);
		$this->output(json_encode(['event' => $event, 'before' => ['revision' => $before],
			'after' => ['revision' => $after ? (int)$after->page_latest : 0], 'pageid' => $id,
			'move_null_revision' => $moveNullRevision],
			JSON_THROW_ON_ERROR) . "\n");
		return true;
	}
}

$maintClass = WDGraphHttpFileEvent::class;
