<?php

use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCommands;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCoordinator;
use MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\DailyCacheDeferral;
use MediaWiki\Extension\Wikidebates\Reading\DailyCacheScanIncident;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillJournal;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFarmGate;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures;
use MediaWiki\Extension\Wikidebates\Reading\QueueStructuralCooldown;
use MediaWiki\WikiMap\WikiMap;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/**
 * One bounded daily worker for the direct-edit queue and historical pages.
 * Preview is read-only. Execution shares the queue's per-wiki worker lock and
 * persists one cursor only after a page has completed its safe cache phases.
 */
class PrepareDailyCaches extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Preview or run a bounded, resumable anonymous cache maintenance cycle.');
		$this->requireExtension('Wikidebates');
		$this->addOption('execute', 'Allow cache creation, queue acknowledgement and cursor writes.');
		$this->addOption('queue-only', 'Process direct edits only, without scanning historical pages or moving the cursor.');
		$this->addOption('limit', 'Maximum pages per invocation (default 20; maximum 100).', false, true);
		$this->addOption('queue-limit', 'Maximum direct edits to prioritize (default 10).', false, true);
		$this->addOption('batch-size', 'Maximum pages fetched per scan query (default 25).', false, true);
		$this->addOption('max-seconds', 'Wall-clock budget (default 1200; 480-14400).', false, true);
		$this->addOption('delay-ms', 'Pacing after actual cache work (default 1000).', false, true);
		$this->addOption('minerva-delay-ms', 'Minerva HTTP pacing (default 6000).', false, true);
		$this->addOption('minerva-devices', 'Mobile variants: android (default) or android,iphone.', false, true);
		$this->addOption('max-load', 'Optional absolute 1-minute load average ceiling; 0 disables.', false, true);
		$this->addOption('json', 'Produce one machine-readable report (always enabled).');
	}

	private function bounded(string $name, int $default, int $min, int $max): int {
		$value = (string)$this->getOption($name, $default);
		if ($value === '' || !ctype_digit($value) || (int)$value < $min || (int)$value > $max) {
			$this->fatalError('Invalid --' . $name . ': expected ' . $min . '..' . $max);
		}
		return (int)$value;
	}

	/** @return bool */
	public function execute() {
		$limit = $this->bounded('limit', 20, 1, 100);
		$queueLimit = min($limit, $this->bounded('queue-limit', 10, 0, 100));
		$batchSize = $this->bounded('batch-size', 25, 1, 100);
		$budget = $this->bounded('max-seconds', 1200, 480, 14400);
		$delay = $this->bounded('delay-ms', 1000, 0, 60000);
		$minervaDelay = $this->bounded('minerva-delay-ms', 6000, 250, 60000);

		$devicesRaw = (string)$this->getOption('minerva-devices', 'android');
		$devices = explode(',', $devicesRaw);
		if (!in_array($devices, [['android'], ['iphone'], ['android', 'iphone']], true)) {
			$this->fatalError('Invalid --minerva-devices; use android, iphone or android,iphone.');
		}
		$loadRaw = (string)$this->getOption('max-load', '0');
		if (!preg_match('/\A(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?\z/D', $loadRaw) ||
			(float)$loadRaw > 256) {
			$this->fatalError('Invalid --max-load; use 0 or a positive load threshold <= 256.');
		}
		$maxLoad = (float)$loadRaw;
		$execute = $this->hasOption('execute');
		$queueOnly = $this->hasOption('queue-only');
		if ($queueOnly && $queueLimit === 0) {
			$this->fatalError('--queue-only requires a positive --queue-limit.');
		}

		$services = $this->getServiceContainer();
		$config = $services->getMainConfig();
		$devices = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::mobileDevices($config, $devices);
		$directory = $config->get('WikidebatesCachePreparationDirectory');
		if (!is_string($directory) || $directory === '') {
			$this->fatalError('The private direct-edit cache queue is not configured.');
		}
		$wiki = WikiMap::getCurrentWikiId();
		$queue = new CachePreparationQueue($directory, $wiki);
		if ($execute && (!$config->get('WikidebatesReadingFragments') ||
			!$config->get('WikidebatesReadingPrewarm') ||
			!$config->get('MinervaFileCacheEnabled') ||
			!$config->get('MinervaFileCacheDebugHeaders') ||
			!$config->get('UseFileCache'))) {
			$this->fatalError('All three cache preparation services must be enabled.');
		}

		$lock = null;
		$farmGuard = null;
		$started = microtime(true);
		$overloaded = static function () use ($maxLoad): bool {
			if ($maxLoad === 0.0) { return false; }
			$load = sys_getloadavg();
			// If an explicitly configured overload guard cannot be measured,
			// do not launch expensive cache renders without its protection.
			return !is_array($load) || !isset($load[0]) || $load[0] > $maxLoad;
		};
		$report = [
			'type' => 'wikidebates-daily-cache-preparation',
			'wiki' => $wiki, 'mode' => $execute ? 'execute' : 'preview',
			'limit' => $limit, 'queue_processed' => 0, 'queue_acknowledged' => 0,
			'queue_discarded_deleted' => 0,
			'scan_processed' => 0, 'scan_deferred' => 0, 'scan_skipped_queue' => 0,
			'stop_reason' => 'complete', 'pages' => []
		];
		try {
			if ($execute) {
				$gate = ParallelBackfillFarmGate::fromConfig($config->get(ParallelBackfillFarmGate::CONFIG), $wiki);
				$farmGuard = $gate?->tryDaily();
				if ($farmGuard === false) {
					$this->fatalError('Farm preparation gate busy; no daily cursor changed.');
				}
				$lock = $queue->tryLockWorker();
				if (!$lock) {
					$this->fatalError('Another preparation worker owns the wiki lock.');
				}
				// An interrupted parallel sweep retains its own lane checkpoints.
				// Never run the legacy cursor scan past those unfinished lanes.
				// Queue-only recovery remains available after a parallel stop.
				if (!$queueOnly) {
					$parallel = (new ParallelBackfillJournal($queue, $wiki))->snapshot();
					if (ParallelBackfillJournal::blocksDailyScan($parallel)) {
						$this->fatalError(
							'An unfinished parallel backfill exists; resume or explicitly retire it, or use --queue-only.'
						);
					}
				}
			}
			$cursor = $queue->dailyCursor();
			$report['start_after'] = $cursor;
			$processedIds = [];
			$primary = $services->getConnectionProvider()->getPrimaryDatabase();
			$latest = static function (int $id) use ($primary): ?int {
				$row = $primary->selectRow('page', ['page_latest'], ['page_id' => $id], __METHOD__);
				return $row ? (int)$row->page_latest : null;
			};
			$categoryKey = $execute ? ArgumentCategory::dbKey($config) : '';
			$identity = static fn(int $id): ?string => AnonymousCacheSafety::fingerprint($id);
			$snapshotPage = static function (int $id) use ($primary): ?array {
				$row = $primary->selectRow('page',
					['page_latest', 'page_is_redirect'], ['page_id' => $id], __METHOD__);
				return $row ? [
					'revisionId' => (int)$row->page_latest,
					'isRedirect' => (bool)$row->page_is_redirect
				] : null;
			};
			$coordinator = new CachePreparationCoordinator($queue, GraphPreparationWindow::open(...));
			$failures = $execute ? new ParallelBackfillFailures($queue) : null;
			$deferral = $execute ? new DailyCacheDeferral($queue, $failures) : null;
			$commands = null;
			if ($execute) {
				$root = defined('MW_INSTALL_PATH') ? MW_INSTALL_PATH : dirname(__DIR__, 3);
				$commands = new CachePreparationCommands($root, $wiki, $minervaDelay, 100, $devices);
			}
			$prepare = static fn(string $phase, int $id): array =>
				$phase === 'reading' && !ArgumentCategory::containsPage($primary, $id, $categoryKey)
					? ['ok' => true, 'status' => 'not-an-argument']
					: $commands->prepare($phase, $id);
			$remaining = static function () use ($started, $budget, $devices): bool {
				// Vector, Reading and each selected mobile variant have bounded children.
				return microtime(true) - $started < $budget - (230 + 100 * count($devices));
			};
			$needsPacing = static function (array $result): bool {
				foreach ($result['phases'] ?? [] as $status) {
					// An explicit policy BYPASS still made an HTTP request. Space
					// such requests just like MISS/HIT, without pacing LOCAL_HIT.
					if (preg_match('/(?:\A|[=;])(CREATED|MISS|HIT|HTTP_HIT|created|BYPASS-[a-z0-9-]+)(?:;|\z)/D', $status)) {
						return true;
					}
				}
				return false;
			};

			// Only the hourly direct-edit path participates. Historical
			// cursors, previews, parallel sweeps and cache admission are
			// deliberately unchanged. Missing evidence means ordinary work.
			$cooldownRegime = $execute && $queueOnly && $remaining() && !$overloaded()
				? QueueStructuralCooldown::regime() : null;
			$pending = $queueLimit > 0 ? $queue->pending($queueLimit +
				($cooldownRegime !== null ? QueueStructuralCooldown::MAX_SKIPS : 0), true) : [];
			if ($cooldownRegime !== null) {
				$selection = QueueStructuralCooldown::select($pending, $queueLimit,
					static function (array $record) use ($queue, $failures, $cooldownRegime,
						$remaining, $overloaded): bool {
						if (!$remaining() || $overloaded()) {
							return false;
						}
						return QueueStructuralCooldown::holds($record,
							$failures->cooldownCandidate($record['pageId']), time(),
							static function (array $candidate, string $reason) use ($queue, $cooldownRegime): ?string {
								if ($queue->current($candidate['pageId']) !== $candidate) {
									return null;
								}
								$key = QueueStructuralCooldown::capture($candidate, $reason, $cooldownRegime);
								return $queue->current($candidate['pageId']) === $candidate ? $key : null;
							});
					});
				$pending = $selection['records'];
				$report['queue_cooldown'] = $selection['skipped'];
				$report['queue_cooldown_skip_budget_reached'] = $selection['skip_budget_reached'];
			}

			foreach ($pending as $record) {
				if (count($report['pages']) >= $limit) { break; }
				if ($execute && $overloaded()) {
					$report['stop_reason'] = 'system-load';
					break;
				}
				if ($execute && !$remaining()) {
					$report['stop_reason'] = 'time-budget';
					break;
				}
				$id = $record['pageId'];
				$processedIds[$id] = true;
				$baseline = null;
				$observeIdentity = static function (int $id) use ($identity, &$baseline): ?string {
					$value = $identity($id);
					$baseline ??= $value;
					return $value;
				};
				$result = $execute ? $coordinator->process($record, $latest, $prepare, $observeIdentity) :
					['pageId' => $id, 'revisionId' => $record['revisionId'], 'state' => 'preview-queue'];
				$report['pages'][] = $result;
				$report['queue_processed']++;
				if ($result['state'] === 'graph-deferred') {
					$report['stop_reason'] = 'graph-deferred';
					break;
				}
				if ($result['state'] === 'acknowledged') {
					$report['queue_acknowledged']++;
					$failures->resolved($id);
				} elseif ($result['state'] === 'discarded-deleted') {
					$report['queue_discarded_deleted']++;
					$failures->resolved($id);
				}
				if ($result['state'] === 'retry') {
					// The durable edit record remains intact. One bad page
					// must not block other edits in this bounded cron batch.
					$reason = ParallelBackfillJournal::safeFailureReason($result);
					$key = null;
					if ($cooldownRegime !== null && $baseline !== null &&
						$queue->current($id) === $record) {
						$key = QueueStructuralCooldown::capture($record, $reason, $cooldownRegime, $baseline);
						if ($queue->current($id) !== $record) {
							$key = null;
						}
					}
					$failures->record($id, $record['revisionId'], $reason, $key);
					$report['queue_deferred'] = ($report['queue_deferred'] ?? 0) + 1;
				}
				if ($execute && $delay > 0 && $needsPacing($result)) { usleep($delay * 1000); }
			}

			if ($report['stop_reason'] === 'complete' && !$queueOnly) {
				$consecutiveDeferred = 0;
				$replica = $services->getConnectionProvider()->getReplicaDatabase();
				while (count($report['pages']) < $limit) {
					if ($execute && $overloaded()) {
						$report['stop_reason'] = 'system-load';
						break;
					}
					if ($execute && !$remaining()) {
						$report['stop_reason'] = 'time-budget';
						break;
					}
					$rows = $replica->newSelectQueryBuilder()
						->select(['page_id', 'page_latest'])
						->from('page')
						->where(['page_is_redirect' => 0, $replica->expr('page_id', '>', $cursor)])
						->orderBy('page_id')
						->limit(min($batchSize, $limit - count($report['pages'])))
						->caller(__METHOD__)->fetchResultSet();
					$found = 0;
					foreach ($rows as $row) {
						$found++;
						if ($execute && $overloaded()) {
							$report['stop_reason'] = 'system-load';
							break 2;
						}
						$id = (int)$row->page_id;
						if ($execute && !$remaining()) {
							$report['stop_reason'] = 'time-budget';
							break 2;
						}
						if (isset($processedIds[$id])) {
							$result = ['pageId' => $id, 'state' => 'already-processed-from-queue'];
							$report['scan_skipped_queue']++;
						} elseif ($execute) {
							$result = $coordinator->processUnqueued(
								$id, (int)$row->page_latest, $latest, $prepare, $identity,
								AnonymousCacheSafety::matchesFingerprint(...)
							);
							if ($result['state'] === 'graph-deferred') {
								// No page failure or extra queue entry: the
								// current cursor is retained for a later pass.
								$report['stop_reason'] = 'graph-deferred';
								$report['pages'][] = $result;
								break 2;
							}
							if (CachePreparationCoordinator::isExplicitNoCacheRace($result)) {
								$build = $queue->lockBuildPage($id);
								try {
									if (CachePreparationCoordinator::canCheckpointNoCacheRace(
										$result, $snapshotPage, $identity
									)) {
										$result['state'] = 'skipped-cache-policy';
										$result['phases']['reading'] = 'skipped-cache-policy';
									}
								} finally {
									fclose($build);
								}
							}
							if (!in_array($result['state'],
								['complete', 'skipped-nonpublic', 'skipped-cache-policy'], true)) {
								$reason = ParallelBackfillJournal::safeFailureReason($result);
								if (!$deferral->enqueue($id, $latest, $reason)) {
									// A deleted PRIMARY revision or an unresolved semantic
									// barrier cannot be acknowledged as a durable retry.
									$report['stop_reason'] = 'retry-required';
									$report['pages'][] = $result;
									break 2;
								}
								$result['state'] = 'deferred';
								$result['reason'] = $reason;
								$report['scan_deferred']++;
								$consecutiveDeferred++;
								if ($consecutiveDeferred >= 12) {
									// Stop a likely systemic outage rather than silently
									// deferring thousands of pages. Do not move the cursor.
									$report['stop_reason'] = 'systemic-page-errors';
									$report['pages'][] = $result;
									break 2;
								}
							} else {
								$consecutiveDeferred = 0;
							}
						} else {
							$result = ['pageId' => $id, 'revisionId' => (int)$row->page_latest,
								'state' => 'preview-scan'];
						}
						$report['pages'][] = $result;
						if ($result['state'] !== 'deferred') {
							$report['scan_processed']++;
						}
						$cursor = $id;
						if ($execute) { $queue->saveDailyCursor($cursor); }
						if ($execute && $delay > 0 && $needsPacing($result)) { usleep($delay * 1000); }
					}
					if ($found === 0) {
						$report['stop_reason'] = 'cycle-complete';
						if ($execute && $cursor !== 0) {
							$queue->saveDailyCursor(0);
							$cursor = 0;
						}
						break;
					}
				}
				if ($report['stop_reason'] === 'complete' &&
					count($report['pages']) >= $limit) {
					$report['stop_reason'] = 'limit';
				}
			}
			if ($report['stop_reason'] === 'complete' && $queueOnly) {
				$report['stop_reason'] = 'queue-only';
			}
			$report['last_page_id'] = $cursor;
		} finally {
			if (is_resource($lock)) { fclose($lock); }
			if (is_resource($farmGuard)) { fclose($farmGuard); }
		}
		$report['duration_seconds'] = round(microtime(true) - $started, 3);
		if ($execute && !$queueOnly) {
			$scanIncident = new DailyCacheScanIncident($queue);
			if (in_array($report['stop_reason'],
				['retry-required', 'systemic-page-errors'], true)) {
				$last = end($report['pages']);
				$failedId = is_array($last) && is_int($last['pageId'] ?? null) ?
					$last['pageId'] : 0;
				$scanIncident->failed($report['stop_reason'], $failedId);
			} elseif (in_array($report['stop_reason'],
				['limit', 'time-budget', 'cycle-complete'], true) &&
				($report['scan_processed'] + $report['scan_deferred'] > 0 ||
					$report['stop_reason'] === 'cycle-complete')) {
				$scanIncident->resolved();
			}
		}
		$this->output(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
		return !in_array($report['stop_reason'],
			['retry-required', 'systemic-page-errors'], true);
	}
}

$maintClass = PrepareDailyCaches::class;
require_once RUN_MAINTENANCE_IF_MAIN;
