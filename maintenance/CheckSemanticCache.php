<?php

use MediaWiki\MediaWikiServices;
use SMW\Services\ServicesFactory as SemanticServices;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/** Configuration/schema inspection only; never reads or consumes the job queue. */
class CheckSemanticCache extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Inspect the retired semantic purge configuration and legacy tables without consuming jobs.');
		$this->requireExtension('Wikidebates');
		$this->requireExtension('SemanticMediaWiki');
		$this->addOption('require-purge-ready', 'Always exit nonzero: dependent-page semantic purges are retired.');
		$this->addOption('json', 'Emit a machine-readable JSON report.');
	}

	/** Public for integration tests against the real MediaWiki configuration/database. */
	public function inspectConfiguration(): array {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$semantic = SemanticServices::getInstance();
		$settings = [];
		foreach ([
			'WikidebatesSemanticCacheTracking',
			'WikidebatesSemanticCacheEagerPurge',
			'WikidebatesSemanticCachePurgeBatchSize',
			'WikidebatesSemanticCachePurgeLog'
		] as $key) {
			$settings[$key] = $config->get($key);
		}
		$settings['smwgEnabledQueryDependencyLinksStore'] =
			$semantic->getSettings()->get('smwgEnabledQueryDependencyLinksStore');
		$settings['smwgQueryProfiler'] = $semantic->getSettings()->get('smwgQueryProfiler');
		// These extension tables are installed in the wiki's primary database.
		// Do not report a just-installed table absent due to replica lag.
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$tables = [];
		foreach (['wd_smw_entity_revisions', 'wd_smw_purge_state', 'smw_query_links', 'smw_object_ids'] as $table) {
			$tables[$table] = $db->tableExists($table, __METHOD__);
		}
		// Inspect the actual JobFactory, not only the job database counters.
		// Constructing a job does not enqueue, execute or acknowledge it.
		$jobType = 'wikidebatesSemanticCachePurge';
		$jobClasses = $config->get('JobClasses');
		$jobClassConfigured = is_array($jobClasses) && isset($jobClasses[$jobType]);
		// Retired jobs can be acknowledged without any cache mutation.
		$excluded = $config->get('JobTypesExcludedFromDefaultQueue');
		$excludedFromDefaultWorker = is_array($excluded) && in_array($jobType, $excluded, true);
		$jobFactoryReady = false;
		if ($jobClassConfigured) {
			try {
				$job = $services->getJobFactory()->newJob($jobType, [
					'namespace' => NS_MAIN,
					'title' => 'Wikidebates_semantic_cache_check',
					'dependencyIds' => [],
					'cursor' => 0
				]);
				$jobFactoryReady = $job instanceof \MediaWiki\Extension\Wikidebates\Reading\SemanticCachePurgeJob;
			} catch (\Throwable $e) {
				// The check must report a blocker, not expose exception internals.
			}
		}
		$blockers = ['Dependent-page semantic purges are retired; do not enable the old tracking or purge flags.'];
		if (!$jobClassConfigured || !$jobFactoryReady) {
			$blockers[] = 'Legacy no-op job handler unavailable; inspect remaining queued jobs.';
		}

		return [
			'status' => 'retired',
			'settings' => $settings,
			'tables' => $tables,
			'job_class_configured' => $jobClassConfigured,
			'job_factory_ready' => $jobFactoryReady,
			'excluded_from_default_worker' => $excludedFromDefaultWorker,
			'effective_batch_size' => max(1, min(5000, (int)$settings['WikidebatesSemanticCachePurgeBatchSize'])),
			'purge_preconditions_met' => false,
			'coalescing_table_available' => $tables['wd_smw_purge_state'],
			'blockers' => $blockers,
			'warnings' => [],
			'scope' => 'Read-only legacy configuration and table inventory; no old tracking, purge scheduling or semantic cache validation is active.'
		];
	}

	public function execute() {
		try {
			$report = $this->inspectConfiguration();
		} catch (Throwable $e) {
			// Never dump SQL, credentials or filesystem paths in a diagnostic.
			$this->fatalError('Semantic cache check failed (' . get_class($e) . ').');
		}
		if ($this->hasOption('json')) {
			$this->output(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
		} else {
			$this->output('status = retired' . "\n");
			foreach ($report['settings'] as $key => $value) {
				$this->output($key . ' = ' . json_encode($value) . "\n");
			}
			foreach ($report['tables'] as $table => $exists) {
				$this->output($table . ' = ' . ($exists ? 'OK' : 'ABSENTE') . "\n");
			}
			$this->output('job_class_configured = ' . json_encode($report['job_class_configured']) . "\n");
			$this->output('job_factory_ready = ' . json_encode($report['job_factory_ready']) . "\n");
			$this->output('excluded_from_default_worker = ' . json_encode($report['excluded_from_default_worker']) . "\n");
			$this->output('effective_batch_size = ' . $report['effective_batch_size'] . "\n");
			$this->output('purge_preconditions_met = ' . json_encode($report['purge_preconditions_met']) . "\n");
			foreach (array_merge($report['blockers'], $report['warnings'], [$report['scope']]) as $message) {
				$this->output($message . "\n");
			}
		}
		if ($this->hasOption('require-purge-ready') && !$report['purge_preconditions_met']) {
			$this->fatalError('Dependent-page semantic purges are retired. No jobs were consumed.');
		}
	}
}

$maintClass = CheckSemanticCache::class;
require_once RUN_MAINTENANCE_IF_MAIN;
