<?php

use MediaWiki\Content\TextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use SMW\DataItems\WikiPage;
use SMW\Services\ServicesFactory;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';
require_once dirname(__DIR__) . '/tests/argumentMapStorageStudy.php';

/** Temporary, read-only inventory. No parse, edit, purge, job or schema change. */
class AuditArgumentMapStorage extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Inventory stored argument-map HTML, reconstruction parity and literal source consumers.');
		$this->requireExtension('Wikidebates');
		$this->requireExtension('SemanticMediaWiki');
		$this->addOption('after', 'Resume after page ID (default 0)', false, true);
		$this->addOption('limit', 'Maximum current pages (default 200)', false, true);
		$this->addOption('sources-only', 'Scan public current source slots without reading stored SMW data');
	}

	private function emit(array $row): void {
		$this->output(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
			JSON_THROW_ON_ERROR) . "\n");
	}

	public function execute() {
		$after = (int)$this->getOption('after', 0);
		$limit = (int)$this->getOption('limit', 200);
		$sourcesOnly = $this->hasOption('sources-only');
		if ($after < 0 || $limit < 1) {
			$this->fatalError('Invalid after or limit');
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getReplicaDatabase();
		$revisions = $services->getRevisionLookup();
		$permission = $services->getPermissionManager();
		$anon = $services->getUserFactory()->newAnonymous();
		$store = $sourcesOnly ? null : ServicesFactory::getInstance()->getStore();
		$upper = (int)$db->newSelectQueryBuilder()->select('MAX(page_id)')->from('page')
			->caller(__METHOD__)->fetchField();
		$start = $after;
		$summary = ['type' => 'summary', 'wiki' => $db->getDBname(),
			'language' => $services->getContentLanguage()->getCode(), 'start_after' => $start,
			'upper_page_id' => $upper, 'sources_only' => $sourcesOnly, 'pages' => 0,
			'slots' => 0, 'unreadable' => 0, 'errors' => 0, 'source_signals' => [], 'storage' => [], 'source_reconstruction' => []];
		$exhausted = false;
		while ($summary['pages'] < $limit && $after < $upper) {
			$rows = $db->newSelectQueryBuilder()->select([
				'page_id', 'page_latest', 'page_namespace', 'page_title', 'page_is_redirect'
			])->from('page')->where([$db->expr('page_id', '>', $after), $db->expr('page_id', '<=', $upper)])
				->orderBy('page_id')->limit(min(200, $limit - $summary['pages']))
				->caller(__METHOD__)->fetchResultSet();
			$found = 0;
			foreach ($rows as $page) {
				$found++;
				$after = (int)$page->page_id;
				$summary['pages']++;
				$title = Title::makeTitle((int)$page->page_namespace, $page->page_title);
				$base = ['page_id' => $after, 'revision_id' => (int)$page->page_latest];
				try {
					if (!$permission->userCan('read', $anon, $title)) {
						$summary['unreadable']++;
						continue;
					}
					$base['title'] = $title->getPrefixedText();
					$revision = $revisions->getRevisionById($base['revision_id']);
					if (!$revision || (int)$revision->getPageId() !== $after ||
						$revision->isDeleted(RevisionRecord::DELETED_TEXT) || !$revision->getSlotRoles()) {
						$summary['unreadable']++;
						continue;
					}
					$mainSource = null;
					foreach ($revision->getSlotRoles() as $role) {
						$content = $revision->getContent($role, RevisionRecord::FOR_PUBLIC);
						if (!$content) {
							$summary['unreadable']++;
							continue;
						}
						$source = $content instanceof TextContent ? $content->getText() : $content->serialize();
						if (!is_string($source)) {
							throw new RuntimeException('Nonserializable source');
						}
						$summary['slots']++;
						if ($role === \MediaWiki\Revision\SlotRecord::MAIN && $content->getModel() === CONTENT_MODEL_WIKITEXT) {
							$mainSource = $source;
						}
						$signals = ArgumentMapStorageStudy::sourceSignals($source);
						foreach ($signals as $signal) {
							$summary['source_signals'][$signal] = ($summary['source_signals'][$signal] ?? 0) + 1;
						}
						if ($signals !== []) {
							$this->emit(['type' => 'source-candidate', 'slot' => $role, 'signals' => $signals] + $base);
						}
					}
					if ($store !== null && !(int)$page->page_is_redirect) {
						$data = $store->getSemanticData(WikiPage::newFromTitle($title));
						$properties = ArgumentMapStorageStudy::snapshot($data);
						$observations = ArgumentMapStorageStudy::inspect($properties);
						if ($observations === []) {
							continue;
						}
						$candidate = $mainSource === null ? ['status' => 'no-public-wikitext'] :
							ArgumentMapStorageStudy::fromSource($mainSource, $summary['language']);
						foreach ($observations as $row) {
							$status = ArgumentMapStorageStudy::compareSource($properties, $candidate, $row);
							$summary['source_reconstruction'][$status] = ($summary['source_reconstruction'][$status] ?? 0) + 1;
							if ($status !== 'exact') {
								$this->emit(['type' => 'source-reconstruction-candidate', 'status' => $status] + $base);
							}
							ArgumentMapStorageStudy::tally($summary['storage'], $row);
							if ($row['status'] !== 'exact') {
								$this->emit(['type' => 'storage-candidate'] + $base + $row);
							}
						}
					}
				} catch (\Throwable $error) {
					$summary['errors']++;
					$this->emit(['type' => 'error', 'exception' => get_class($error)] + $base);
				}
			}
			$store?->clear();
			if (!$found) {
				$exhausted = true;
				break;
			}
		}
		$summary['resume_after'] = $after;
		$summary['range_exhausted'] = $exhausted || $after >= $upper;
		$summary['full_current_scan'] = $start === 0 && $summary['range_exhausted'] &&
			$summary['unreadable'] === 0 && $summary['errors'] === 0;
		$summary['scope'] = 'Public current slots; nonredirect page subjects only, not SMW subobjects or orphan records. ' .
			'Raw typed storage bytes, not final HTML or disk usage. Lexical signals require review; dynamic consumers may be missed. ' .
			'Not an atomic snapshot. No content/semantic mutation; technical caches may warm.';
		$this->emit($summary);
		if ($summary['errors'] || $summary['unreadable']) {
			$this->fatalError('Incomplete inventory; do not retire map storage.');
		}
	}
}

$maintClass = AuditArgumentMapStorage::class;
require_once RUN_MAINTENANCE_IF_MAIN;
