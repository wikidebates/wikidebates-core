<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\Reading\{AnonymousCacheSafety,ArgumentCategory,FileTransclusionWitness,GraphPreparationWindow,LiteralArgumentFileClass,LiteralArgumentSourceInventory};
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
	private static function footprints(IDatabase $db, array $ids, bool $supplementalPresent): array {
		$flags = array_fill_keys($ids, []);
		if (!$ids) { return $flags; }
		foreach (['imagelinks' => 'il_from', 'langlinks' => 'll_from',
			'iwlinks' => 'iwl_from'] + ($supplementalPresent ? ['interlanguage_links' => 'ill_from'] : []) as $table => $field) {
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

	/** Batched primary subject and permission snapshots for the same sample. */
	private static function subjects(IDatabase $db, array $ids, string $category): array {
		if ($ids === []) { return []; }
		$rows = $titles = [];
		foreach ($db->newSelectQueryBuilder()->select(['page_id', 'page_namespace', 'page_title',
			'page_latest', 'page_touched', 'page_is_redirect'])->from('page')
			->join('categorylinks', null, 'cl_from=page_id')
			->where(['page_id' => $ids, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0,
				'cl_to' => $category])->caller(__METHOD__)->fetchResultSet() as $row) {
			$id = (int)$row->page_id;
			$title = Title::newFromRow($row);
			if ($title) {
				$rows[$id] = $row;
				$titles[$id] = $title;
			}
		}
		$public = AnonymousCacheSafety::forTitles($titles);
		$result = [];
		foreach ($rows as $id => $row) {
			$identity = $public[$id]['identity'] ?? null;
			if ($identity !== null && $identity['pageId'] === $id &&
				$identity['revisionId'] === (int)$row->page_latest &&
				$identity['touched'] === (string)$row->page_touched) {
				$result[$id] = ['title' => $titles[$id], 'page' => $identity];
			}
		}
		return $result;
	}

	private static function healthy(): bool {
		$load = sys_getloadavg();
		return is_array($load) && isset($load[0]) && $load[0] <= 4;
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
			if (!self::healthy() || $config->get('LanguageCode') !== 'fr' || $fence === null ||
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
			$supplemental = $db->tableExists('interlanguage_links', __METHOD__);
			$subjects = self::subjects($db, $selected, $category);
			$before = self::footprints($db, $selected, $supplemental);
			$options = ParserOptions::newFromAnon();
			$options->setRenderReason('page-view');
			$counts = $original = $parser = $features = $blockedFeatures = $footprints = $observed = [];
			$literalRelations = $compatible = $uncertain = 0;
			$complete = true;
			foreach ($selected as $id) {
				if (microtime(true) - $started >= 20 || !self::healthy()) {
					$complete = false;
					break;
				}
				$facts = $subjects[$id] ?? null;
				$text = $facts === null ? null : self::publicSource($s, $facts['page']);
				if ($text === null) {
					$observed[$id] = null;
					continue;
				}
				$title = $facts['title'];
				$page = $facts['page'];
				$profile = LiteralArgumentSourceInventory::profile('fr', $text);
				$source = $profile['status'];
				if ($source === 'literal-candidate' && $before[$id] !== []) {
					$source = 'external-source-footprint';
				}
				// Observe the existing ParserCache even for excluded syntax.
				// Never parse a replacement. Distinguish MISS from class veto.
				$record = $s->getPageStore()->getPageByName(NS_MAIN, $title->getDBkey(), IDBAccessObject::READ_LATEST);
				$output = $record && (int)$record->getLatest() === $page['revisionId'] &&
					(string)$record->getTouched() === $page['touched'] ? $s->getParserCache()->get($record, $options) : null;
				$admitted = $output instanceof ParserOutput && $output->isCacheable() &&
					$output->getCacheRevisionId() === $page['revisionId'] &&
					GraphRenderCache::admits($output->getExtensionData(GraphRenderCache::DATA_KEY),
						$title, $id, $page['revisionId'], $page['touched'], 'page-view');
				$witness = 'parser-not-admitted';
				if ($admitted) {
					$sources = FileTransclusionWitness::capture($output);
					$witness = LiteralArgumentFileClass::originalStatus($sources, $model,
						$output->getModules(), $output->getModuleStyles());
					if ($witness === 'original-witness-compatible' && !FileTransclusionWitness::stillPublic($sources)) {
						$witness = 'historical-source-not-public';
					}
				}
				$observed[$id] = ['source' => $source, 'original' => $witness,
					'profile' => $profile, 'parser' => $admitted ? 'admitted' : 'not-admitted'];
			}
			$stage = 'recheck';
			$after = self::footprints($db, array_keys($observed), $supplemental);
			$final = self::subjects($db, array_keys($observed), $category);
			foreach ($observed as $id => $facts) {
				if ($facts === null || !isset($final[$id]) || $before[$id] !== $after[$id] ||
					$subjects[$id]['page'] !== $final[$id]['page']) {
					$uncertain++;
					continue;
				}
				$counts[$facts['source']] = ($counts[$facts['source']] ?? 0) + 1;
				$original[$facts['original']] = ($original[$facts['original']] ?? 0) + 1;
				$parser[$facts['parser']] = ($parser[$facts['parser']] ?? 0) + 1;
				foreach ($facts['profile']['features'] as $feature) {
					$features[$feature] = ($features[$feature] ?? 0) + 1;
					if ($facts['source'] !== 'literal-candidate') {
						$blockedFeatures[$feature] = ($blockedFeatures[$feature] ?? 0) + 1;
					}
				}
				foreach ($before[$id] as $flag) {
					$footprints[$flag] = ($footprints[$flag] ?? 0) + 1;
				}
				if ($facts['profile']['literal_relations']) { $literalRelations++; }
				if ($supplemental && $facts['source'] === 'literal-candidate' &&
					$facts['original'] === 'original-witness-compatible') { $compatible++; }
			}
			$complete = $complete && count($observed) === count($selected) &&
				GraphPreparationWindow::capture() === $fence &&
				AnonymousCacheSafety::forTitle($modelTitle) === $modelPage &&
				$db->tableExists('interlanguage_links', __METHOD__) === $supplemental &&
				!$db->trxLevel() && !$db->getFlag(IDatabase::DBO_TRX) && self::healthy();
			foreach ([&$counts, &$original, &$parser, &$features, &$blockedFeatures, &$footprints] as &$map) { ksort($map); }
			unset($map);
			$this->output(json_encode([
				'type' => 'wikidebates-literal-file-class-inventory-v2',
				'class' => LiteralArgumentFileClass::NAME, 'language' => 'fr',
				'seed' => $seed, 'population' => $sample['population'], 'selected' => count($selected),
				'checked' => count($observed), 'complete' => $complete, 'source_status' => $counts,
				'original_status' => $original, 'parser_status' => $parser,
				'uncertain' => $uncertain, 'features' => $features, 'excluded_features' => $blockedFeatures,
				'footprints' => $footprints, 'literal_relation_projection' => $literalRelations,
				'supplemental_table_present' => $supplemental, 'compatible_observations' => $compatible,
				'graph_epoch' => $fence['epoch'],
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
