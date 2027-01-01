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
		if (in_array($event, ['message-delete', 'media-setup', 'media-old-delete', 'media-delete'], true)) {
			if (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') !== '1' || getenv('GITHUB_ACTIONS') !== 'true' ||
				getenv('CI') !== 'true' || !$title || !$actor->getId() ||
				$title->getNamespace() !== NS_MEDIAWIKI || $title->getDBkey() !== 'Wd-durable-source-fixture') {
				throw new RuntimeException('Invalid disposable native source deletion');
			}
			return $this->sourceDeletion($services, $actor, $title, $event);
		}
		$templateEvent = in_array($event, ['template-edit', 'template-hide', 'template-restore'], true);
		$subjectVisibilityEvent = in_array($event, ['subject-hide', 'subject-restore',
			'subject-text-hide', 'subject-text-restore'], true);
		$parentVisibilityEvent = in_array($event, ['parent-hide', 'parent-restore'], true);
		$messageEvent = in_array($event, ['message-edit', 'message-hide'], true);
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
			in_array($event, ['purge', 'explicit-purge', 'null-save', 'save', 'subject-hide', 'subject-restore',
				'subject-text-hide', 'subject-text-restore', 'subject-protect', 'subject-unprotect'], true);
		if (in_array($event, ['subject-protect', 'subject-unprotect', 'subject-text-hide', 'subject-text-restore'], true) &&
			!$projectFixture) {
			throw new RuntimeException('Invalid disposable project history or protection target');
		}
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
			// Historical authorship remains a deliberately hard revocation.
			// Other source tests hide actual incorporated historical text.
			$bit = in_array($event, ['subject-hide', 'subject-restore'], true)
				? \MediaWiki\Revision\RevisionRecord::DELETED_USER : \MediaWiki\Revision\RevisionRecord::DELETED_TEXT;
			$status = $list->setVisibility(['value' => [
				$bit => in_array($event, ['template-hide', 'subject-hide', 'subject-text-hide', 'parent-hide', 'message-hide'], true) ? 1 : 0,
			], 'comment' => 'Disposable retained file visibility']);
			if (!$status->isOK() || $status->successCount !== 1) {
				throw new RuntimeException('Historical source visibility operation failed');
			}
		} elseif (in_array($event, ['subject-protect', 'subject-unprotect'], true)) {
			$cascade = false;
			$level = $event === 'subject-protect' ? 'sysop' : '';
			$status = $page->doUpdateRestrictions(['edit' => $level, 'move' => $level],
				['edit' => 'infinity', 'move' => 'infinity'], $cascade, 'Disposable protection fixture', $actor);
			if (!$status->isOK()) { throw new RuntimeException('Native protection change failed'); }
		} elseif (in_array($event, ['purge', 'explicit-purge'], true)) {
			// Give the native touch a distinct timestamp, not a synthetic SQL edit.
			$deadline = microtime(true) + 2.5;
			while (wfTimestampNow() <= $before['touched'] && microtime(true) < $deadline) {
				usleep(20000);
			}
			// The Core-only fixture exercises the post-purge hook on an older
			// Farm. The companion Farm exposes the actual explicit native route.
			$companion = method_exists($page, 'doExplicitPurge');
			$explicit = $event === 'explicit-purge';
			if (!($explicit && $companion ? $page->doExplicitPurge() : $page->doPurge())) {
				throw new RuntimeException('Native purge failed');
			}
			if ($explicit && !$companion) {
				$services->getHookContainer()->run('WikidebatesAfterExplicitPagePurge', [$page]);
			}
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
		if (in_array($event, ['save', 'template-edit', 'parent-edit', 'message-edit',
			'subject-protect', 'subject-unprotect'], true) === ($after['revision'] === $before['revision']) ||
			(in_array($event, ['purge', 'explicit-purge'], true) && $after['touched'] <= $before['touched'])) {
			throw new RuntimeException('Native event identity did not change as expected');
		}
		$observed = [];
		if ($messageVisibility) {
			$bits = $services->getConnectionProvider()->getPrimaryDatabase()->newSelectQueryBuilder()
				->select('rev_deleted')->from('revision')->where(['rev_id' => $historical, 'rev_page' => $id])
				->caller(__METHOD__)->fetchField();
			$expected = \MediaWiki\Revision\RevisionRecord::DELETED_TEXT;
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
	/** Real native deletion, restricted to the exact disposable source fixtures. */
	private function sourceDeletion($services, $actor, Title $title, string $event): bool {
		global $state;
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$factory = $services->getDBLoadBalancerFactory();
		$flush = static function () use ($factory): void {
			$factory->commitPrimaryChanges(__METHOD__);
			DeferredUpdates::doUpdates();
			$factory->commitPrimaryChanges(__METHOD__);
		};
		$assertStatus = static function ($status) use ($event): void {
			if (!$status->isOK()) {
				throw new RuntimeException('Unexpected native source deletion status: ' . $event);
			}
		};
		if (str_starts_with($event, 'message-')) {
			$id = $title->getArticleID();
			$page = $services->getWikiPageFactory()->newFromTitle($title);
			$revision = (int)$page->getLatest();
			$source = $page->getContent()?->serialize();
			if ($id < 1 || $revision < 1 || $source !== 'WD successor public interface source') {
				throw new RuntimeException('Unexpected disposable message source');
			}
			$factory->commitPrimaryChanges(__METHOD__);
			$status = $services->getDeletePageFactory()->newDeletePage($page, $actor)
				->forceImmediate(true)->deleteUnsafe('Disposable interface-source deletion');
			$assertStatus($status);
			$flush();
			$live = $db->newSelectQueryBuilder()->select('page_latest')->from('page')
				->where(['page_id' => $id])->caller(__METHOD__)->fetchField();
			$archive = $db->newSelectQueryBuilder()->select('ar_rev_id')->from('archive')
				->where(['ar_page_id' => $id, 'ar_rev_id' => $revision])->caller(__METHOD__)->fetchField();
			if ($live !== false || (int)$archive !== $revision) {
				throw new RuntimeException('Native message deletion identity mismatch');
			}
			$result = ['live' => $live !== false, 'archived' => $archive !== false];
		} else {
			$media = Title::makeTitle(NS_FILE, 'Wd-durable-source-fixture.png');
			$repo = $services->getRepoGroup()->getLocalRepo();
			$name = $media->getDBkey();
			$observe = static function () use ($db, $name): array {
				$current = $db->newSelectQueryBuilder()->select('img_timestamp')->from('image')
					->where(['img_name' => $name])->caller(__METHOD__)->fetchField();
				$old = $db->newSelectQueryBuilder()->select('oi_archive_name')->from('oldimage')
					->where(['oi_name' => $name])->caller(__METHOD__)->fetchField();
				$archived = $db->newSelectQueryBuilder()->select('COUNT(*)')->from('filearchive')
					->where(['fa_name' => $name])->caller(__METHOD__)->fetchField();
				return ['current' => $current, 'old' => $old, 'archived' => (int)$archived];
			};
			$before = $observe();
			if ($event === 'media-setup') {
				if ($before !== ['current' => false, 'old' => false, 'archived' => 0] ||
					$services->getMainConfig()->get('UploadDirectory') !== $state . '/source-uploads' ||
					!is_dir($state . '/source-uploads')) {
					throw new RuntimeException('Unexpected disposable upload repository');
				}
				$context = \MediaWiki\Context\RequestContext::getMain();
				$context->setUser($actor);
				$chunk = static fn(string $type, string $data): string =>
					pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
				foreach ([0, 255] as $i => $pixel) {
					$bytes = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)) .
						$chunk('IDAT', gzcompress("\0" . chr($pixel) . "\0\0")) . $chunk('IEND', '');
					$src = tempnam($state, 'source-media-');
					if ($src === false) { throw new RuntimeException('Cannot create disposable PNG'); }
					try {
						if (file_put_contents($src, $bytes) !== strlen($bytes)) {
							throw new RuntimeException('Cannot write disposable PNG');
						}
						$status = $repo->newFile($media)->upload($src, 'Disposable source upload', 'Disposable media source',
							0, false, wfTimestamp(TS_MW, time() - 10 + $i), $context->getAuthority());
						if (!$status->isOK()) { throw new RuntimeException('Native media upload failed'); }
						$flush();
					} finally { if (is_file($src)) { unlink($src); } }
				}
				$result = $observe();
				if ($result['current'] === false || $result['old'] === false || $result['archived'] !== 0) {
					throw new RuntimeException('Expected current and old native media versions');
				}
				$output = new \MediaWiki\Parser\ParserOutput();
				$output->addImage($name);
				$output->addTemplate(Title::makeTitle(NS_MEDIAWIKI, 'Wd-missing-interface-fixture'), 0, null);
				if (\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($output) !== []) {
					throw new RuntimeException('Reviewed local image and missing interface message vetoed publication');
				}
			} else {
				$oldOnly = str_starts_with($event, 'media-old-');
				if ($before['current'] === false || ($oldOnly ? $before['old'] === false : $before['old'] !== false)) {
					throw new RuntimeException('Unexpected native media source state');
				}
				$factory->commitPrimaryChanges(__METHOD__);
				$file = $repo->newFile($media);
				$status = $oldOnly ? $file->deleteOldFile($before['old'], 'Disposable old media deletion', $actor) :
					$file->deleteFile('Disposable current media deletion', $actor);
				$assertStatus($status);
				$flush();
				$result = $observe();
				$expected = ['current' => $oldOnly ? $before['current'] : false,
					'old' => false, 'archived' => $before['archived'] + 1];
				if ($result !== $expected) {
					throw new RuntimeException('Native media deletion identity mismatch: ' . $event);
				}
			}
		}
		$factory->commitPrimaryChanges(__METHOD__);
		$this->output(json_encode(['event' => $event] + $result, JSON_THROW_ON_ERROR) . "\n");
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
