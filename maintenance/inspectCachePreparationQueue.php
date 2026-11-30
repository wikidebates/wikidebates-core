<?php

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/**
 * A read-only view of pages awaiting coordinated anonymous cache preparation.
 * This command does not generate HTML, acknowledge records or start a job.
 */
class InspectCachePreparationQueue extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Inspect directly modified pages pending anonymous cache preparation.');
		$this->requireExtension('Wikidebates');
		$this->addOption('limit', 'Maximum pending entries to display (1-10000, default 100)', false, true);
		$this->addOption('json', 'Emit a machine-readable JSON report');
		$this->addOption('summary', 'Count every journal record, including legacy schema 3, without listing pages');
	}

	public function execute() {
		$summaryOnly = $this->hasOption('summary');
		if ($summaryOnly && $this->hasOption('limit')) {
			$this->fatalError('--summary counts every record; do not combine it with --limit.');
		}
		$limit = (int)$this->getOption('limit', 100);
		if ($limit < 1 || $limit > 10000) {
			$this->fatalError('Invalid preparation queue limit; expected 1..10000.');
		}
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$directory = $config->get('WikidebatesCachePreparationDirectory');
		if (!is_string($directory) || $directory === '') {
			$this->fatalError('The preparation journal is disabled; no queue was opened.');
		}
		try {
			$wiki = WikiMap::getCurrentWikiId();
			$queue = new CachePreparationQueue($directory, $wiki);
			if ($summaryOnly) {
				$report = ['wiki' => $wiki, 'mode' => 'summary'] + $queue->summary();
				$report['note'] = 'Full scan, per-record locks; not an atomic snapshot. No journal entry or HTML cache changed.';
				if ($this->hasOption('json')) {
					$this->output(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
				} else {
					foreach ($report as $key => $value) {
						$this->output($key . ' = ' . $value . "\n");
					}
				}
				return;
			}
			$pending = $queue->pending($limit);
		} catch (\Throwable $e) {
			$this->fatalError('The preparation queue is unavailable (' . get_class($e) . ').');
		}
		$awaiting = count(array_filter($pending,
			static fn(array $row): bool => ($row['schema'] ?? null) === 3 &&
				($row['ready'] ?? null) === false));
		$report = [
			'wiki' => $wiki,
			'sampled' => count($pending),
			'awaiting_deferred_touch' => $awaiting,
			'limit' => $limit,
			'truncated' => count($pending) === $limit,
			'pending' => $pending,
			'note' => 'Read-only snapshot: no HTML was generated and no item was acknowledged.'
		];
		if ($this->hasOption('json')) {
			$this->output(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
			return;
		}
		$this->output('Wiki: ' . $wiki . '; sampled pending pages: ' . count($pending) . "\n");
		foreach ($pending as $item) {
			$this->output($item['pageId'] . "\t" . $item['revisionId'] . "\t" .
				gmdate(DATE_ATOM, $item['queuedAt']) . "\n");
		}
	}
}

$maintClass = InspectCachePreparationQueue::class;
require_once RUN_MAINTENANCE_IF_MAIN;
