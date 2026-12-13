<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\Reading\{AnonymousCacheSafety,ArgumentCategory,FileTransclusionWitness,GraphPreparationWindow,LiteralArgumentFileClass};
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\{ParserOptions,ParserOutput};
use MediaWiki\Revision\{RevisionRecord,SlotRecord};
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\{IDatabase,IDBAccessObject,ILoadBalancer};

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/**
 * Passive inventory only. No rendering, scope changes, cache filling,
 * file reads, publication, queue acknowledgements or authorization.
 * Run with a fresh independent seed under the shared deployment lock.
 */
final class InspectLiteralArgumentFileClass extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Measure the conservative literal argument source class without rendering.');
		$this->requireExtension('Wikidebates');
		$this->addOption('model-sha256', 'Independently reviewed exact public Argument template SHA256', true, true);
		$this->addOption('seed', 'Optional independent sample seed; random if omitted', false, true);
	}

	private static function publicSource($services, array $identity): ?string {
		$revision = $services->getRevisionLookup()->getRevisionById($identity['revisionId'], IDBAccessObject::READ_LATEST);
		if (!$revision || (int)$revision->getPageId() !== $identity['pageId'] || $revision->getVisibility() !== 0) {
			return null;
		}
		$content = $revision->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
		return $content instanceof WikitextContent && !$content->isRedirect() ? $content->getText() : null;
	}

	/** Bounded batched link footprint: never infer historical sources from it. */
	private static function footprints(IDatabase $db, array $ids): array {
		$flags = array_fill_keys($ids, []);
		if (!$ids) { return $flags; }
		foreach (['imagelinks' => 'il_from', 'langlinks' => 'll_from',
			'iwlinks' => 'iwl_from', 'interlanguage_links' => 'ill_from'] as $table => $field) {
			foreach ($db->newSelectQueryBuilder()->select($field)->distinct()->from($table)
				->where([$field => $ids])->caller(__METHOD__)->fetchResultSet() as $row) {
				$flags[(int)$row->$field][] = $table;
			}
		}
		foreach ($db->newSelectQueryBuilder()->select('pp_page')->distinct()->from('page_props')
			->where(['pp_page' => $ids, 'pp_propname' => ['wikirouge-langlinks', 'interlanguage_pages']])
			->caller(__METHOD__)->fetchResultSet() as $row) {
			$flags[(int)$row->pp_page][] = 'foreign-property';
		}
		return $flags;
	}

	public function execute() {
		$started = microtime(true);
		$stage = 'preconditions';
		try {
			$s = MediaWikiServices::getInstance();
			$s->getReadOnlyMode()->setReason('Passive literal file class inventory');
			$config = $s->getMainConfig();
			$seed = (string)$this->getOption('seed', bin2hex(random_bytes(16)));
			$expectedHash = (string)$this->getOption('model-sha256');
			$fence = GraphPreparationWindow::capture();
			if ($config->get('LanguageCode') !== 'fr' || $fence === null ||
				!preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) ||
				!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $seed)) {
				throw new RuntimeException('Invalid language, model or reviewed graph');
			}
			$db = $s->getDBLoadBalancer()->getConnection(ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
			if ($db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag(IDatabase::DBO_TRX)) {
				throw new RuntimeException('Autocommit primary required');
			}
			$stage = 'model';
			$modelTitle = Title::makeTitle(NS_TEMPLATE, 'Argument');
			$modelPage = AnonymousCacheSafety::forTitle($modelTitle);
			$modelText = $modelPage === null ? null : self::publicSource($s, $modelPage);
			if ($modelText === null || !LiteralArgumentFileClass::modelMatches($modelText, $expectedHash)) {
				throw new RuntimeException('Reviewed model mismatch');
			}
			$model = ['pageid' => $modelPage['pageId'], 'revision' => $modelPage['revisionId'],
				'namespace' => NS_TEMPLATE, 'title' => 'Argument'];
			$stage = 'sample';
			$category = ArgumentCategory::dbKey($config);
			$rows = $db->newSelectQueryBuilder()->select('page_id')->from('page')
				->join('categorylinks', null, 'cl_from=page_id')
				->where(['page_namespace' => NS_MAIN, 'page_is_redirect' => 0, 'cl_to' => $category])
				->limit(100001)->caller(__METHOD__)->fetchResultSet();
			$ids = (static function () use ($rows): Generator {
				foreach ($rows as $row) { yield (int)$row->page_id; }
			})();
			$sample = LiteralArgumentFileClass::sampleIds($ids, $seed);
			$stage = 'observe';
			$selected = $sample['ids'];
			$before = self::footprints($db, $selected);
			$options = ParserOptions::newFromAnon();
			$options->setRenderReason('page-view');
			$counts = $original = $observed = [];
			$complete = true;
			foreach ($selected as $id) {
				if (microtime(true) - $started >= 20 || sys_getloadavg()[0] > 4) {
					$complete = false;
					break;
				}
				$row = $db->newSelectQueryBuilder()->select(['page_id','page_namespace','page_title',
					'page_latest','page_touched','page_is_redirect'])->from('page')
					->where(['page_id' => $id, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
					->caller(__METHOD__)->fetchRow();
				$title = $row ? Title::newFromRow($row) : null;
				$page = $title ? AnonymousCacheSafety::forTitle($title) : null;
				if (!$page || $page['pageId'] !== $id || $page['revisionId'] !== (int)$row->page_latest ||
					$page['touched'] !== (string)$row->page_touched ||
					!ArgumentCategory::containsPage($db, $id, $category)) {
					$observed[$id] = ['source' => 'changed-or-unavailable', 'original' => 'not-inspected'];
					continue;
				}
				$text = self::publicSource($s, $page);
				$source = $text === null ? 'source-unavailable' : LiteralArgumentFileClass::sourceStatus('fr', $text);
				$witness = 'not-inspected';
				if ($source === 'literal-candidate') {
					if ($before[$id] !== []) {
						$source = 'external-source-footprint';
					} else {
						$record = $s->getPageStore()->getPageByName(NS_MAIN, $title->getDBkey(), IDBAccessObject::READ_LATEST);
						$output = $record && (int)$record->getLatest() === $page['revisionId'] &&
							(string)$record->getTouched() === $page['touched'] ? $s->getParserCache()->get($record, $options) : null;
						if (!$output instanceof ParserOutput || !$output->isCacheable() ||
							$output->getCacheRevisionId() !== $page['revisionId'] ||
							!GraphRenderCache::admits($output->getExtensionData(GraphRenderCache::DATA_KEY),
								$title, $id, $page['revisionId'], $page['touched'], 'page-view')) {
							$witness = 'parser-not-admitted';
						} else {
							$sources = FileTransclusionWitness::capture($output);
							$witness = LiteralArgumentFileClass::originalStatus($sources, $model,
								$output->getModules(), $output->getModuleStyles());
							if ($witness === 'original-witness-compatible' && !FileTransclusionWitness::stillPublic($sources)) {
								$witness = 'historical-source-not-public';
							}
						}
					}
				}
				$observed[$id] = ['source' => $source, 'original' => $witness, 'title' => $title, 'page' => $page];
			}
			$stage = 'recheck';
			$after = self::footprints($db, array_keys($observed));
			foreach ($observed as $id => $facts) {
				if (isset($facts['title']) && ($before[$id] !== $after[$id] ||
					AnonymousCacheSafety::forTitle($facts['title']) !== $facts['page'] ||
					!ArgumentCategory::containsPage($db, $id, $category))) {
					$facts = ['source' => 'changed-or-unavailable', 'original' => 'not-inspected'];
				}
				$counts[$facts['source']] = ($counts[$facts['source']] ?? 0) + 1;
				$original[$facts['original']] = ($original[$facts['original']] ?? 0) + 1;
			}
			$complete = $complete && count($observed) === count($selected) &&
				GraphPreparationWindow::capture() === $fence &&
				AnonymousCacheSafety::forTitle($modelTitle) === $modelPage &&
				!$db->trxLevel() && !$db->getFlag(IDatabase::DBO_TRX);
			ksort($counts);
			ksort($original);
			$this->output(json_encode([
				'type' => 'wikidebates-literal-file-class-inventory-v1',
				'class' => LiteralArgumentFileClass::NAME, 'language' => 'fr',
				'seed' => $seed, 'population' => $sample['population'], 'selected' => count($selected),
				'checked' => count($observed), 'complete' => $complete, 'source_status' => $counts,
				'original_status' => $original, 'graph_epoch' => $fence['epoch'],
				'seconds' => round(microtime(true) - $started, 3),
				'publication_authorized' => false, 'replay_authorized' => false,
			], JSON_THROW_ON_ERROR) . "\n");
			if (!$complete) { $this->fatalError('Incomplete class inventory.'); }
		} catch (Throwable $e) {
			$this->fatalError('Class inventory unavailable at ' . $stage . '.');
		}
	}
}

$maintClass = InspectLiteralArgumentFileClass::class;
require_once RUN_MAINTENANCE_IF_MAIN;
