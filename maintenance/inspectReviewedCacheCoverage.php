<?php

use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\ILoadBalancer;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';
require_once __DIR__ . '/ReviewedCacheCoverage.php';

/** Bounded, aggregate-only inspection of the exact published cache release. */
final class InspectReviewedCacheCoverage extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Inspect existing reviewed cache files without creating or warming them.');
		$this->requireExtension('Wikidebates');
		$this->addOption('parser-only', 'Only look up existing canonical anonymous ParserOutput; normal read metrics apply.');
		$this->addOption('sample-per-group', 'Maximum 1..200 pages per stratum (default 50)', false, true);
		$this->addOption('seed', 'Deterministic sample seed (default coverage-v1)', false, true);
		$this->addOption('max-seconds', 'Soft deadline at page boundaries (default 45)', false, true);
	}

	public function execute() {
		$size = filter_var($this->getOption('sample-per-group', 50), FILTER_VALIDATE_INT);
		$budget = filter_var($this->getOption('max-seconds', 45), FILTER_VALIDATE_INT);
		$seed = (string)$this->getOption('seed', 'coverage-v1');
		if ($size === false || $size < 1 || $size > 200 || $budget === false || $budget < 1 ||
			$budget > 300 || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $seed)) {
			$this->fatalError('Invalid sample size, deadline or seed');
		}
		$parserOnly = $this->hasOption('parser-only');
		ReviewedCacheCoverage::verifyRelease($parserOnly);
		$started = microtime(true);
		$services = MediaWikiServices::getInstance();
		$services->getReadOnlyMode()->setReason('Reviewed cache coverage inspection');
		$db = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
		$category = ArgumentCategory::dbKey($services->getMainConfig());
		// Select only IDs and category membership. No parser, HTTP request,
		// revision text, random SQL sort, journal acknowledgement or cache fill.
		$rows = $db->newSelectQueryBuilder()->select(['page_id', 'cl_from'])->from('page')
			->leftJoin('categorylinks', null, 'cl_from=page_id AND cl_to=' . $db->addQuotes($category))
			->where(['page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
			->limit(100001)->caller(__METHOD__)->fetchResultSet();
		$sample = ['arguments' => [], 'other' => []];
		$population = ['arguments' => 0, 'other' => 0];
		foreach ($rows as $row) {
			$group = $row->cl_from === null ? 'other' : 'arguments';
			$population[$group]++;
			if (array_sum($population) > 100000) { $this->fatalError('Population exceeds audit bound'); }
			$id = (int)$row->page_id;
			$rank = hash('sha256', $seed . ':' . $id) . ':' . $id;
			$sample[$group][$rank] = $id;
			if (count($sample[$group]) > $size) {
				ksort($sample[$group], SORT_STRING);
				array_pop($sample[$group]);
			}
		}
		$report = [];
		$work = [];
		foreach ($sample as $group => $items) {
			ksort($items, SORT_STRING);
			$report[$group] = ['population' => $population[$group], 'selected' => count($items),
				'checked' => 0, 'excluded_or_changed' => 0, 'variants' => []];
			foreach ($items as $rank => $id) { $work[$rank] = [$group, $id]; }
		}
		ksort($work, SORT_STRING);
		$complete = true;
		foreach ($work as [$group, $id]) {
			if (microtime(true) - $started >= $budget) { $complete = false; break; }
			$row = $db->newSelectQueryBuilder()->select(['page_id', 'page_namespace', 'page_title',
				'page_latest', 'page_touched', 'page_is_redirect'])->from('page')
				->where(['page_id' => $id, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0])
				->caller(__METHOD__)->fetchRow();
			$title = $row ? Title::newFromRow($row) : null;
			$page = $title ? AnonymousCacheSafety::forTitle($title) : null;
			if (!$page || $page['pageId'] !== $id ||
				$page['revisionId'] !== (int)$row->page_latest || $page['touched'] !== (string)$row->page_touched ||
				ArgumentCategory::containsPage($db, $id, $category) !== ($group === 'arguments')) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$result = $parserOnly ? ['parser' => ReviewedCacheCoverage::observeParser($title, $page)] :
				ReviewedCacheCoverage::observe($title, $page, $group === 'arguments');
			if (($result['parser'] ?? null) === 'changed' || AnonymousCacheSafety::forTitle($title) !== $page) {
				$report[$group]['excluded_or_changed']++;
				continue;
			}
			$report[$group]['checked']++;
			foreach ($result as $variant => $state) {
				$report[$group]['variants'][$variant][$state] =
					($report[$group]['variants'][$variant][$state] ?? 0) + 1;
			}
		}
		$this->output(json_encode(['type' => $parserOnly ? 'reviewed-parser-coverage-v1' : 'reviewed-cache-coverage-v1', 'wiki' => WikiMap::getCurrentWikiId(),
			'seed' => $seed, 'complete' => $complete, 'groups' => $report,
			'duration_seconds' => round(microtime(true) - $started, 3),
			'note' => $parserOnly ?
				'Canonical anonymous page-view ParserCache get only; no rendering or save. Ordinary cache lookup metrics and backend effects apply. Not visitor hit rate. Non-atomic observation.' :
				'Main namespace nonredirect stratified sample; local canonical variant admission, not visitor hit rate. No target cache publication or journal acknowledgement. Non-atomic observation.'],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
	}
}

$maintClass = InspectReviewedCacheCoverage::class;
require_once RUN_MAINTENANCE_IF_MAIN;
