<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow;
use MediaWiki\Extension\Wikidebates\Reading\ReconstructionGraphWindow;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile;
use MediaWiki\Extension\Wikidebates\Reading\LiteralFileReplayReview;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCommands;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationCoordinator;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\DailyCacheScanIncident;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillGovernor;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillDeploymentYield;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillTrialMeasurements;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillRegimePolicy;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillRegimeObservations;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillReconstructionPolicy;
use MediaWiki\Extension\Wikidebates\Reading\ReviewedCacheCoverage;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillHealth;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFpmStatus;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillJournal;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFarmGate;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillState;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillWorkerExit;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillRetryPolicy;
use MediaWiki\WikiMap\WikiMap;
use MediaWiki\Title\Title;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/**
 * Explicit, one-time parallel scan. The supervisor owns the legacy per-wiki
 * worker lock throughout the run. Each child is a long-lived MediaWiki CLI
 * process with its own disjoint scan lane; direct edits use one queue child.
 *
 * No existing daily cron calls this command. Scan cursor publication is
 * all-or-nothing: only after EVERY fixed lane is exhausted is the legacy
 * daily cursor reset. Individual lane checkpoints survive crashes.
 */
class PrepareParallelCaches extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Explicit resumable parallel preparation of anonymous HTML caches.');
		$this->requireExtension('Wikidebates');
		$this->addOption('execute', 'Explicitly enable cache creation and durable state changes.');
		$this->addOption('status', 'Read-only progress report.');
		$this->addOption('regime-context', 'Read-only reviewed coverage observation context.');
		$this->addOption('regime-observation', 'Read-only bounded profile-aware coverage sample and FR/EN queue totals.');
		$this->addOption('regime-preview', 'Read-only regime recommendation from two bounded JSON observations on stdin.');
		$this->addOption('regime-refresh', 'Persist bounded local observations and compute advice only; no cache preparation.');
		$this->addOption('report-errors', 'Read-only per-page and supervisor incident summary.');
		$this->addOption('mail-errors', 'With --report-errors: send a rate-limited aggregated email.');
		$this->addOption('test-mail', 'With --report-errors --mail-errors: send one explicit delivery-test email.');
		$this->addOption('stop', 'Request graceful stop at the next page boundary.');
		$this->addOption('new-cycle', 'Start a fresh cycle after completion, trial end or explicit retirement.');
		$this->addOption('trial', 'Reviewed bounded measurement; after a clean stop retain evidence without advancing the daily cursor.');
		$this->addOption('full-sweep', 'Scan main-namespace pages from zero; reviewed trial or bounded reconstruction.');
		$this->addOption('scheduled-reconstruction', 'Explicit bounded reconstruction pilot: choose start or resume from trusted local evidence.');
		$this->addOption('retire-cycle', 'Archive a stopped incompatible checkpoint and rewind the daily scan; requires exact retirement reference from --status.', false, true);
		$this->addOption('reviewed-graph', 'Opt in to the generation-pinned reviewed graph pilot.');
		$this->addOption('graph-epoch', 'Internal: exact graph generation reserved by supervisor.', false, true);
		$this->addOption('expand-lanes', 'Resume a paused manual massive reconstruction with additional lanes, without losing completed prefixes.');
		$this->addOption('workers', 'Fixed historical scan lanes (1-8 normally; 2-16 with explicit reviewed regime).', false, true);
		$this->addOption('regime', 'Reviewed supervisor regime: maintenance or massive (explicit trial or full reconstruction).', false, true);
		$this->addOption('active-workers', 'Explicit ceiling of concurrent preparations, including the direct-edit permit.', false, true);
		$this->addOption('minerva-devices', 'android, iphone, or android,iphone.', false, true);
		$this->addOption('minerva-delay-ms', 'Pause between mobile variants (250-60000; default 250).', false, true);
		$this->addOption('max-load', 'Maximum tolerable 1-minute load (default 10).', false, true);
		$this->addOption('reserve-mb', 'Required available RAM (default 2048 MB).', false, true);
		$this->addOption('max-health-ms', 'Maximum public-site GET latency (default 2500 ms).', false, true);
		$this->addOption('max-db-ms', 'Maximum PRIMARY indexed query latency (default 500 ms).', false, true);
		$this->addOption('health-title', 'Existing public page for health GET; main page by default.', false, true);
		$this->addOption('fpm-status-url', 'Optional loopback HTTP PHP-FPM status endpoint (?json).', false, true);
		$this->addOption('max-seconds', 'Stop gracefully after this budget (600-86400; default 28800).', false, true);
		$this->addOption('worker-lane', 'Internal: run one reserved lane.', false, true);
		$this->addOption('worker-queue', 'Internal: consume recent direct edits while scanning.');
		$this->addOption('session', 'Internal: supervisor run generation.', false, true);
		$this->addOption('json', 'Emit machine-readable progress reports.');
	}

	private function number(string $name, int $default, int $min, int $max): int {
		$raw = (string)$this->getOption($name, $default);
		if ($raw === '' || !ctype_digit($raw) || (int)$raw < $min || (int)$raw > $max) {
			$this->fatalError('Invalid --' . $name . ' (expected ' . $min . '..' . $max . ').');
		}
		return (int)$raw;
	}

	private function scheduledQuiet(): bool {
		return $this->hasOption('scheduled-reconstruction') && $this->hasOption('json');
	}

	private function report(array $data): void {
		if ($this->scheduledQuiet() && ($data['mode'] ?? null) !== 'execute') { return; }
		$this->output(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
	}

	private function deferScheduled(string $wiki, string $reason): bool {
		$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
			'mode' => 'execute', 'state' => 'schedule-deferred', 'scheduled_reconstruction' => true,
			'schedule' => ['action' => 'wait', 'reason' => $reason]]);
		return true;
	}

	public function execute() {
		$services = $this->getServiceContainer();
		$config = $services->getMainConfig();
		// Only explicit --regime-refresh may write the separate advice state.
		if ($this->hasOption('regime-context') || $this->hasOption('regime-preview') ||
			$this->hasOption('regime-observation') || $this->hasOption('regime-refresh')) {
			return $this->previewRegime($config, WikiMap::getCurrentWikiId());
		}
		$directory = $config->get('WikidebatesCachePreparationDirectory');
		if (!is_string($directory) || $directory === '') {
			$this->fatalError('A private per-wiki preparation directory must be configured.');
		}
		$wiki = WikiMap::getCurrentWikiId();
		$queue = new CachePreparationQueue($directory, $wiki);
		$journal = new ParallelBackfillJournal($queue, $wiki);
		$trial = $this->hasOption('trial');
		$fullSweep = $this->hasOption('full-sweep');
		$reconstruction = $fullSweep && !$trial;
		$scheduled = $this->hasOption('scheduled-reconstruction');
		$expandLanes = $this->hasOption('expand-lanes');
		$explicitRegime = $this->hasOption('regime');
		$regime = (string)$this->getOption('regime', 'maintenance');
		if ($expandLanes && (!$reconstruction || !$explicitRegime || $regime !== 'massive' ||
			$scheduled || $this->hasOption('new-cycle') || !$this->hasOption('execute') ||
			!$this->hasOption('reviewed-graph') || !$this->hasOption('workers'))) {
			$this->fatalError('Lane expansion requires a paused manual reviewed massive reconstruction.');
		}
		if ($scheduled && (!$reconstruction || !$explicitRegime || $regime !== 'maintenance' ||
			$this->hasOption('new-cycle') || !$this->hasOption('execute') ||
			!$this->hasOption('reviewed-graph') || getenv('WD_FARM_DEPLOY_LOCK_MODE') !== 'shared' ||
			!ctype_digit((string)getenv('WD_FARM_DEPLOY_LOCK_FD')))) {
			$this->fatalError('Scheduled reconstruction requires explicit bounded reviewed maintenance, the shared deployment helper and no --new-cycle.');
		}
		// Durable reconstruction is explicit; a scheduled run remains bounded
		// maintenance. A manual massive full sweep uses the existing CPU envelope.
		if ($reconstruction && (!$explicitRegime || !in_array($regime, ['maintenance', 'massive'], true) ||
			!$this->hasOption('max-load') || !$this->hasOption('max-seconds'))) {
			$this->fatalError('Full reconstruction requires explicit reviewed regime, load and time limits.');
		}
		if ($explicitRegime || $this->hasOption('active-workers')) {
			if (!$explicitRegime || !$this->hasOption('active-workers') || !$this->hasOption('workers') ||
				!$this->hasOption('execute') || !$this->hasOption('reviewed-graph') ||
				!in_array($regime, ['maintenance', 'massive'], true)) {
				$this->fatalError('An explicit reviewed regime requires execution, workers and active-workers.');
			}
			foreach (['status', 'stop', 'report-errors', 'mail-errors', 'test-mail', 'retire-cycle',
				'worker-lane', 'worker-queue', 'session', 'graph-epoch'] as $option) {
				if ($this->hasOption($option)) {
					$this->fatalError('Regime options belong to the supervisor only.');
				}
			}
			if ($regime === 'massive' && ((!$trial && !$reconstruction) || !$this->hasOption('max-load'))) {
				$this->fatalError('Massive preparation requires an explicit trial or full reconstruction with a load ceiling.');
			}
			if ($regime === 'massive' && $reconstruction &&
				(getenv('WD_FARM_DEPLOY_LOCK_MODE') !== 'shared' ||
				!ctype_digit((string)getenv('WD_FARM_DEPLOY_LOCK_FD')))) {
				$this->fatalError('Massive full reconstruction requires the shared deployment helper.');
			}
		}
		if ($trial) {
			if (!$this->hasOption('execute') || !$this->hasOption('reviewed-graph')) {
				$this->fatalError('--trial requires explicit reviewed graph execution.');
			}
			foreach (['status', 'stop', 'report-errors', 'mail-errors', 'test-mail',
				'retire-cycle', 'worker-lane', 'worker-queue', 'session', 'graph-epoch'] as $option) {
				if ($this->hasOption($option)) {
					$this->fatalError('--trial is a separate supervisor mode.');
				}
			}
		}

		if ($this->hasOption('retire-cycle')) {
			foreach (['execute', 'status', 'stop', 'report-errors', 'mail-errors', 'test-mail',
				'new-cycle', 'worker-lane', 'worker-queue', 'session', 'graph-epoch', 'reviewed-graph'] as $option) {
				if ($this->hasOption($option)) {
					$this->fatalError('--retire-cycle is a separate explicit recovery operation.');
				}
			}
			$journal->retire((string)$this->getOption('retire-cycle'));
			$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
				'mode' => 'retire', 'state' => 'retired', 'no_cache_deleted' => true]);
			return true;
		}

		if ($this->hasOption('report-errors')) {
			if ($this->hasOption('status') || $this->hasOption('stop') ||
				$this->hasOption('execute') || $this->hasOption('worker-lane') ||
				$this->hasOption('worker-queue') || $this->hasOption('new-cycle')) {
				$this->fatalError('Error reporting cannot be combined with cache operations.');
			}
			if ($this->hasOption('test-mail') && !$this->hasOption('mail-errors')) {
				$this->fatalError('--test-mail requires --report-errors --mail-errors.');
			}
			$failures = new ParallelBackfillFailures($queue);
			$snapshot = $journal->snapshot();
			$incident = ParallelBackfillHealth::incident($snapshot);
			if ($incident === null && $snapshot === null && $wiki === 'enwikidebates') {
				// EN has no checkpoint until the FR supervisor launches it.
				// Report a missing EN launch only well after FR completed.
				$frQueue = new CachePreparationQueue($directory, 'frwikidebates');
				$frJournal = new ParallelBackfillJournal($frQueue, 'frwikidebates');
				$incident = ParallelBackfillHealth::missingNextWiki($frJournal->snapshot());
			}
			if ($incident === null && $snapshot !== null && !ParallelBackfillJournal::blocksDailyScan($snapshot)) {
				$incident = (new DailyCacheScanIncident($queue))->incident();
			}
			$summary = $failures->summary();
			if ($incident !== null) {
				$publicIncident = $incident;
				unset($publicIncident['key']);
				$summary['system'] = $publicIncident;
			}
			$mailStatus = null;
			if ($this->hasOption('mail-errors') && $this->hasOption('test-mail')) {
				$mailStatus = \UserMailer::send(
					new \MailAddress('erreurcache@wikidebats.org'),
					new \MailAddress('noreply@wikidebats.org', 'Wikidebats'),
					'[Wikidebates cache] ' . $wiki . ' - delivery test',
					'Explicit MediaWiki cache monitoring email test for ' . $wiki . '.' .
						"\nNo cache, queue, checkpoint or alert deduplication state was changed."
				)->isOK() ? 'test-sent' : 'failed';
			} elseif ($this->hasOption('mail-errors')) {
				$mailStatus = $failures->alert(
					static function (array $data) use ($wiki): bool {
						$lines = [
							'Wikidebates cache preparation incident report',
							'Wiki: ' . $wiki,
							'Unresolved page failures: ' . $data['open'],
							'Previously resolved: ' . $data['resolved']
						];
						if (isset($data['system'])) {
							$system = $data['system'];
							$lines[] = '';
							$lines[] = 'Cache maintenance incident: ' . $system['type'];
							$lines[] = 'Internal reason: ' . $system['reason'];
							$lines[] = 'Lane: ' . $system['lane'];
							$lines[] = 'Page ID: ' . $system['page_id'];
							$lines[] = 'Incident reference (UTC): ' .
								($system['at'] > 0 ? gmdate('Y-m-d H:i:s', $system['at']) : 'unknown');
							$lines[] = 'Inspect the maintenance and parallel status logs.';
						}
						if ($data['open'] > 0) {
							$lines[] = '';
							$lines[] = 'Recent unresolved pages (ID / revision / error / attempts):';
							foreach ($data['recent'] as $item) {
								$lines[] = implode(' / ', [
									$item['page_id'], $item['revision_id'],
									$item['reason'], $item['attempts']
								]);
							}
							$lines[] = '';
							$lines[] = 'These page failures remain durably queued for retry.';
						}
						$lines[] = 'No failed or private HTML was declared cacheable.';
						$subject = '[Wikidebates cache] ' . $wiki . ' - ' .
							(isset($data['system']) ? 'maintenance incident, ' : '') .
							$data['open'] . ' pages to retry';
						return \UserMailer::send(
							new \MailAddress('erreurcache@wikidebats.org'),
							new \MailAddress('noreply@wikidebats.org', 'Wikidebats'),
							$subject, implode("\n", $lines)
						)->isOK();
					},
					3600,
					$incident
				);
			}
			unset($summary['signature']);
			$this->report([
				'type' => 'wikidebates-parallel-backfill',
				'wiki' => $wiki, 'mode' => 'errors',
				'summary' => $summary,
				'mail_status' => $mailStatus
			]);
			return $mailStatus !== 'failed';
		}
		if ($this->hasOption('mail-errors') || $this->hasOption('test-mail')) {
			$this->fatalError('Mail operations require --report-errors (and --mail-errors for tests).');
		}

		if ($this->hasOption('status')) {
			if ($this->hasOption('execute') || $this->hasOption('stop') ||
				$this->hasOption('worker-lane') || $this->hasOption('worker-queue')) {
				$this->fatalError('Read-only --status cannot be combined with mutations.');
			}
			$snapshot = $journal->snapshot();
			if ($snapshot !== null) {
				if (ParallelBackfillJournal::blocksDailyScan($snapshot)) {
					$snapshot['retirement_reference'] = ParallelBackfillJournal::retirementReference($snapshot);
				}
				$snapshot['metrics']['deferred'] ??= 0;
				$snapshot['contiguous_after'] =
					(new ParallelBackfillState($snapshot['lanes']))->contiguousAfter();
				if (($snapshot['trial'] ?? false) === true) {
					$snapshot['trial_session_fingerprint'] = hash('sha256', 'wikidebates-trial-session:' . $snapshot['run_id']);
				}
				unset($snapshot['run_id']);
			}
			$gateIdentity = null;
			try {
				$gateIdentity = ParallelBackfillFarmGate::fromConfig(
					$config->get(ParallelBackfillFarmGate::CONFIG), $wiki)?->identity();
			} catch (\Throwable $error) {
				// An invalid or disabled configuration cannot authorize peer work.
			}
			$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
				'mode' => 'status', 'checkpoint' => $snapshot, 'farm_gate_identity' => $gateIdentity]);
			return true;
		}
		if ($this->hasOption('stop')) {
			if ($this->hasOption('worker-lane') || $this->hasOption('worker-queue')) {
				$this->fatalError('--stop cannot be used by a worker.');
			}
			$journal->requestManualStop();
			$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
				'mode' => 'stop-requested']);
			return true;
		}
		if (!$this->hasOption('execute')) {
			$this->fatalError('Preparation is opt-in; use --execute, --status or --stop.');
		}
		$reviewed = GraphReadReview::enabled();
		if ($reviewed !== $this->hasOption('reviewed-graph')) {
			$this->fatalError('Reviewed graph execution requires explicit --reviewed-graph; legacy mode forbids it.');
		}
		$fence = null;
		if (!$config->get('WikidebatesReadingFragments') ||
			!$config->get('WikidebatesReadingPrewarm') ||
			!$config->get('MinervaFileCacheEnabled') ||
			!$config->get('MinervaFileCacheDebugHeaders') ||
			!$config->get('UseFileCache')) {
			$this->fatalError('Vector, Minerva diagnostics and Reading prewarm must all be enabled.');
		}
		$devices = explode(',', (string)$this->getOption('minerva-devices', 'android,iphone'));
		if (!in_array($devices, [['android'], ['iphone'], ['android', 'iphone']], true)) {
			$this->fatalError('Invalid --minerva-devices.');
		}
		$devices = GraphHtmlProfile::mobileDevices($config, $devices);
		if ($scheduled && !GraphHtmlProfile::standardMobileEnabled($config) && $devices !== ['android', 'iphone']) {
			$this->fatalError('Scheduled reconstruction requires both reviewed mobile variants.');
		}
		$minervaDelay = $this->number('minerva-delay-ms', 250, 250, 60000);
		$gate = ParallelBackfillFarmGate::fromConfig($config->get(ParallelBackfillFarmGate::CONFIG), $wiki);
		if (($regime === 'massive' || $reconstruction) && $gate === null) {
			$this->fatalError('Massive preparation or full reconstruction requires the reviewed common FR/EN farm gate.');
		}
		$session = (string)$this->getOption('session', '');
		if ($this->hasOption('worker-lane') || $this->hasOption('worker-queue')) {
			if ($this->hasOption('new-cycle') || !preg_match('/\A[a-f0-9]{32}\z/D', $session)) {
				$this->fatalError('Invalid internal worker session.');
			}
			$lane = $this->hasOption('worker-lane') ?
				$this->number('worker-lane', 0, 0, 15) : null;
			if ($reviewed) {
				$contract = GraphReadReview::configuredContract($config->get('LanguageCode'));
				if ($contract === null || !$this->hasOption('graph-epoch')) {
					$this->fatalError('Reviewed worker requires the supervisor graph generation and contract.');
				}
				$fence = ['contract' => $contract,
					'epoch' => $this->number('graph-epoch', 0, 1, PHP_INT_MAX)];
			} elseif ($this->hasOption('graph-epoch')) {
				$this->fatalError('Graph epoch is only valid for a reviewed worker.');
			}
			$guard = $gate?->tryWorker($session);
			if ($gate !== null && $guard === false) {
				$this->fatalError('Parallel child cannot join the active farm supervisor.');
			}
			try {
				return $this->runWorker($queue, $journal, $wiki, $session, $lane,
					$devices, $minervaDelay, $fence);
			} finally {
				if (is_resource($guard)) { fclose($guard); }
			}
		}
		if ($session !== '' || $this->hasOption('graph-epoch')) {
			$this->fatalError('Session and graph epoch are only valid for internal workers.');
		}
		$workers = $this->number('workers', 4, 1, $explicitRegime ? 16 : 8);
		$activeWorkers = $explicitRegime ? $this->number('active-workers', 0, 2, $workers) : $workers;
		$loadRaw = (string)$this->getOption('max-load', '10');
		if (!preg_match('/\A(?:[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?\z/D', $loadRaw) ||
			(float)$loadRaw > 256) {
			$this->fatalError('Invalid --max-load.');
		}
		$reserveMb = $this->number('reserve-mb', 2048, 128, 65536);
		$healthMs = $this->number('max-health-ms', 2500, 200, 20000);
		$dbMsLimit = $this->number('max-db-ms', 500, 50, 5000);
		$maxSeconds = $this->number('max-seconds', 28800, 600, 86400);
		if (($trial || $scheduled || ($reconstruction && $regime !== 'massive')) && $maxSeconds > 1800) {
			$this->fatalError('Trial or maintenance reconstruction requires an explicit 600-1800 second budget.');
		}
		// Lane geometry is durable; the active ceiling is an execution parameter.
		// Neither regime may weaken the reviewed graph or health protections.
		if ($reviewed) {
			$capacity = $regime === 'massive' ? ParallelBackfillGovernor::observedLinuxCpuCapacity() : null;
			try {
				ParallelBackfillGovernor::validateReviewedLimits($regime, $trial, $workers, $activeWorkers,
					(float)$loadRaw, $reserveMb, $healthMs, $dbMsLimit, $capacity, $reconstruction);
			} catch (\InvalidArgumentException $error) {
				$this->fatalError($error->getMessage());
			}
		}
		$fpmUrl = (string)$this->getOption('fpm-status-url', '');
		if ($fpmUrl !== '') {
			$fpmParts = parse_url($fpmUrl);
			if (!is_array($fpmParts) ||
				($fpmParts['scheme'] ?? null) !== 'http' ||
				!in_array($fpmParts['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true) ||
				isset($fpmParts['user']) || isset($fpmParts['pass']) ||
				isset($fpmParts['fragment'])) {
				$this->fatalError('PHP-FPM status must use a local loopback HTTP endpoint.');
			}
		}
		if (!function_exists('curl_init')) {
			$this->fatalError('The PHP cURL extension is required for public availability checks.');
		}
		$server = (string)$config->get('Server');
		$parts = parse_url($server);
		$loopbackLab = is_array($parts) && ($parts['scheme'] ?? null) === 'http' &&
			in_array($parts['host'] ?? '', ['127.0.0.1', '::1', 'localhost'], true);
		if (!is_array($parts) ||
			(($parts['scheme'] ?? null) !== 'https' && !$loopbackLab) ||
			!isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
			isset($parts['query']) || isset($parts['fragment']) ||
			isset($parts['path'])) {
			$this->fatalError('The wiki needs an HTTPS origin (HTTP only for localhost lab).');
		}
		$healthTitleRaw = (string)$this->getOption('health-title', '');
		$healthTitle = $healthTitleRaw === '' ? Title::newMainPage() :
			Title::newFromText($healthTitleRaw);
		if (!$healthTitle || !$healthTitle->canExist()) {
			$this->fatalError('Invalid public health page title.');
		}
		if (AnonymousCacheSafety::forTitle($healthTitle) === null) {
			$this->fatalError('The public health page must exist and be readable anonymously.');
		}
		$healthUrl = $healthTitle->getFullURL();
		$healthParts = parse_url($healthUrl);
		if (!is_array($healthParts) ||
			($healthParts['scheme'] ?? null) !== $parts['scheme'] ||
			($healthParts['host'] ?? null) !== $parts['host'] ||
			($healthParts['port'] ?? null) !== ($parts['port'] ?? null) ||
			isset($healthParts['user']) || isset($healthParts['pass'])) {
			$this->fatalError('Health URL escaped the configured public wiki origin.');
		}
		if ($regime === 'massive' || $reconstruction) {
			// A locally configured gate is not proof the peer uses the same
			// lock inodes. Check the actual peer configuration before taking
			// ownership or changing the historical checkpoint.
			$peer = $wiki === 'frwikidebates' ? 'en' : 'fr';
			$peerGate = (new CachePreparationCommands(MW_INSTALL_PATH, $peer, 250, 30))->farmGateIdentity();
			if ($peerGate === null || !hash_equals($gate->identity(), $peerGate)) {
				$this->fatalError('Both wikis must report the same private farm preparation workspace.');
			}
		}
		// Only the installed Farm's reviewed full reconstruction yields. Ordinary
		// graph renewal and direct-edit preparation must remain available.
		$yieldToDeployment = $reviewed && $reconstruction &&
			ParallelBackfillDeploymentYield::applies(MW_INSTALL_PATH, getenv('WD_FARM_DEPLOY_LOCK_MODE'));
		if ($yieldToDeployment && ParallelBackfillDeploymentYield::pending()) {
			if ($scheduled) { return $this->deferScheduled($wiki, 'deployment-pending'); }
			$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
				'mode' => 'execute', 'state' => 'deployment-deferred']);
			return true;
		}
		$lease = $gate?->trySupervisor();
		if ($gate !== null && $lease === null) {
			if ($scheduled) { return $this->deferScheduled($wiki, 'farm-gate-busy'); }
			$this->fatalError('Farm preparation gate busy; no parallel checkpoint changed.');
		}
		$lock = null;
		try {
			$lock = $queue->tryLockWorker();
			if (!$lock) {
				if ($scheduled) { return $this->deferScheduled($wiki, 'wiki-worker-busy'); }
				$this->fatalError('A normal or parallel cache preparation worker is already active.');
			}
			if ($reviewed) {
				$fence = GraphPreparationWindow::capture();
				if ($fence === null) {
					if ($scheduled) { return $this->deferScheduled($wiki, 'reviewed-context-unavailable'); }
					$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
						'mode' => 'execute', 'state' => 'graph-deferred']);
					return true;
				}
			}
			$existing = $journal->snapshot();
			$cursor = $queue->dailyCursor();
			if (ParallelBackfillJournal::blocksDailyScan($existing)) {
				$expectedCursor = $existing['reconstruction_cursor_before'] ??
					$existing['trial_cursor_before'] ?? $existing['start_after'];
				if ($cursor !== $expectedCursor && (isset($existing['reconstruction_cursor_before']) ||
					($existing['trial'] ?? false) ||
					!(new ParallelBackfillState($existing['lanes']))->finished())) {
					$this->fatalError('Legacy cursor changed during unfinished parallel run; refusing resume.');
				}
			}
			$db = $services->getConnectionProvider()->getPrimaryDatabase();
			// Match the reviewed coverage population. Only independent full sweeps
			// narrow their historical range; ordinary scans and the edit queue do not.
			$historicalScope = $fullSweep ? ParallelBackfillJournal::MAIN_SCOPE :
				ParallelBackfillJournal::ALL_SCOPE;
			$highest = (int)$db->selectField('page', 'MAX(page_id)',
				$fullSweep ? ParallelBackfillJournal::historicalConditions($historicalScope) : [], __METHOD__);
			$scanStart = $fullSweep ? 0 : $cursor;
			if ($existing === null && $highest <= $scanStart) {
				$this->report(['type' => 'wikidebates-parallel-backfill',
					'wiki' => $wiki, 'mode' => 'execute', 'state' => 'nothing-to-scan']);
				return true;
			}
			$signature = $this->cacheSignature($config, $devices, $historicalScope);
			$newCycle = $this->hasOption('new-cycle');
			if ($scheduled) {
				// Neither external stdout nor an old recommendation grants
				// execution. Both actual wiki gates are reserved here.
				$peer = $wiki === 'frwikidebates' ? 'en' : 'fr';
				$peerStatus = (new CachePreparationCommands(MW_INSTALL_PATH, $peer, 250, 30))->farmGateStatus();
				$plan = ['action' => 'wait', 'reason' => 'peer-checkpoint-unavailable'];
				if ($peerStatus !== null && $peerStatus['terminal'] &&
					hash_equals($gate->identity(), $peerStatus['identity'])) {
					try {
						$context = $this->regimeContext($config, $wiki, $fence);
						$store = new ParallelBackfillRegimeObservations($queue, $wiki);
						$plan = $store->schedule($existing, $signature, $context,
							$this->regimeHealth($context), time());
						if ($context === null || $context !== $this->regimeContext(
							$config, $wiki, GraphPreparationWindow::capture())) {
							$plan = ['action' => 'wait', 'reason' => 'context-changed'];
						}
						if ($plan['action'] === 'resume' && count($existing['lanes']) !== $workers) {
							$plan = ['action' => 'wait', 'reason' => 'reconstruction-lanes-changed'];
						}
					} catch (\Throwable $error) {
						$plan = ['action' => 'wait', 'reason' => 'schedule-context-unavailable'];
					}
				}
				if (!in_array($plan['action'], ['start', 'resume'], true)) {
					$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
						'mode' => 'execute', 'state' => 'schedule-deferred',
						'schedule' => $plan, 'scheduled_reconstruction' => true]);
					return true;
				}
				$newCycle = $plan['action'] === 'start';
			}
			if ($yieldToDeployment && ParallelBackfillDeploymentYield::pending()) {
				if ($scheduled) { return $this->deferScheduled($wiki, 'deployment-pending'); }
				$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
					'mode' => 'execute', 'state' => 'deployment-deferred']);
				return true;
			}
			$run = $journal->activate(
				ParallelBackfillJournal::blocksDailyScan($existing)
					? $existing['start_after'] : $scanStart,
				$highest, $workers, $signature,
				$newCycle, $reviewed, $trial, ($fullSweep && $trial) ? $cursor : null,
				$reconstruction ? $cursor : null, $scheduled, $historicalScope, $expandLanes
			);
			if ($gate !== null) {
				$gate->publishSupervisor($lease, $run['run_id']);
			}
			return $this->supervise($queue, $journal, $wiki, $run, $activeWorkers,
				$devices, $minervaDelay, (float)$loadRaw, $reserveMb,
				$healthMs, $maxSeconds, $healthUrl, $fpmUrl, $dbMsLimit, $fence,
				$reviewed ? $regime : 'legacy', $yieldToDeployment);
		} finally {
			if (is_resource($lock)) { fclose($lock); }
			if ($lease !== null) { ParallelBackfillFarmGate::release($lease); }
		}
	}

	/**
	 * A bounded number of long-lived children; no shared PHP state or shared
	 * scan cursor. Their journal generation changes atomically on resume.
	 */
	private function supervise(
		CachePreparationQueue $queue, ParallelBackfillJournal $journal, string $wiki,
		array $run, int $activeWorkers, array $devices, int $minervaDelay,
		float $maxLoad, int $reserveMb, int $healthMs, int $maxSeconds,
		string $healthUrl, string $fpmUrl, int $dbMsLimit, ?array $fence, string $regime,
		bool $yieldToDeployment
	): bool {
		$started = microtime(true);
		$runId = $run['run_id'];
		$measurements = ($run['trial'] ?? false) ? new ParallelBackfillTrialMeasurements($run['lanes']) : null;
		$trialFingerprint = $measurements === null ? null : hash('sha256', 'wikidebates-trial-session:' . $runId);
		$root = defined('MW_INSTALL_PATH') ? MW_INSTALL_PATH : dirname(__DIR__, 3);
		$entrypoint = realpath($root . '/maintenance/run.php');
		if ($entrypoint === false) {
			throw new \RuntimeException('No MediaWiki maintenance runner');
		}
		$children = [];
		$commands = [];
		$restartCounts = [];
		$governor = new ParallelBackfillGovernor($activeWorkers, $maxLoad, $reserveMb, $healthMs, $dbMsLimit);
		$lastProbe = 0.0;
		$previousProgressAt = $started;
		$previousCompleted = $run['metrics']['completed'] + $run['metrics']['skipped'];
		$initialCompleted = $previousCompleted;
		$longPressureSince = null;
		$cpuEnvelopeLost = false;
		$trialResourceSamples = 0;
		$trialPermitSamples = array_fill(0, $activeWorkers + 1, 0);
		$trialCpuMinimum = null;
		$failure = false;
		$deploymentYield = false;
		$rolling = $fence !== null && isset($run['reconstruction_cursor_before']);
		$graphUnavailableSince = null;
		$graphArgs = $fence === null ? [] : ['--reviewed-graph', '--graph-epoch=' . $fence['epoch']];
		try {
			foreach ($run['lanes'] as $lane => $checkpoint) {
				if ($checkpoint['done']) { continue; }
				if ($yieldToDeployment && ParallelBackfillDeploymentYield::pending()) {
					$journal->stop();
					$deploymentYield = true;
					break;
				}
				$command = [PHP_BINARY, $entrypoint, 'Wikidebates:prepareParallelCaches',
					'--wiki=' . $wiki, '--execute', '--worker-lane=' . $lane,
					'--session=' . $runId, '--minerva-devices=' . implode(',', $devices),
					'--minerva-delay-ms=' . $minervaDelay, ...$graphArgs];
				$key = 'lane-' . $lane;
				$commands[$key] = $command;
				$restartCounts[$key] = 0;
				$children[$key] = $this->spawn($command);
			}
			if ($children !== [] && !$deploymentYield) {
				$command = [PHP_BINARY, $entrypoint, 'Wikidebates:prepareParallelCaches',
					'--wiki=' . $wiki, '--execute', '--worker-queue', '--session=' . $runId,
					'--minerva-devices=' . implode(',', $devices),
					'--minerva-delay-ms=' . $minervaDelay, ...$graphArgs];
				$commands['queue'] = $command;
				$restartCounts['queue'] = 0;
				$children['queue'] = $this->spawn($command);
			}
			while ($children !== []) {
				$now = microtime(true);
				$snapshot = $journal->snapshot();
				if ($snapshot['run_id'] !== $runId) {
					throw new \RuntimeException('Parallel backfill session was superseded');
				}
				// Use the existing non-sticky stop, then collect children normally.
				// Never terminate a page only because a deploy is waiting.
				if ($yieldToDeployment && !$snapshot['stop_requested'] &&
					$snapshot['state'] === 'running' && ParallelBackfillDeploymentYield::pending()) {
					$journal->stop();
					$deploymentYield = true;
					$snapshot = $journal->snapshot();
				}
				$finishedLanes = (new ParallelBackfillState($snapshot['lanes']))->finished();
				if ($finishedLanes && !$snapshot['stop_requested']) {
					$journal->stop();
				}
				if ($snapshot['state'] === 'failed') {
					$failure = true;
				}
				if (!$rolling && $fence !== null && $now - $lastProbe >= 5 && !$snapshot['stop_requested'] &&
					$snapshot['state'] === 'running' && GraphPreparationWindow::open($fence) === null) {
					$journal->stopForGraph($runId);
					$snapshot = $journal->snapshot();
				}
				if ($now - $lastProbe >= 5 && !$snapshot['stop_requested'] &&
					$snapshot['state'] === 'running') {
					$lastProbe = $now;
					$load = sys_getloadavg();
					$available = $this->availableMemoryMb();
					[$httpStatus, $latency] = $this->probePublic($healthUrl);
					$fpm = $fpmUrl !== '' ? $this->probeFpm($fpmUrl) : null;
					$databaseMs = $this->probeDatabaseLatency();
					// Observe again after the health probes: the operating
					// envelope may have changed since admission or the last tick.
					$cpuCapacity = $regime === 'massive' ?
						ParallelBackfillGovernor::observedLinuxCpuCapacity() : null;
					$cpuEnvelopeHealthy = $regime !== 'massive' ||
						ParallelBackfillGovernor::massiveCpuEnvelopeValid($activeWorkers, $maxLoad, $cpuCapacity);
					$healthPermits = $governor->sample(
						is_array($load) && isset($load[0]) ? (float)$load[0] : null,
						$available, $httpStatus, $latency, $fpm, $fpmUrl !== '',
						$databaseMs, true, $cpuEnvelopeHealthy
					);
					$inCooldown = time() < $snapshot['cooldown_until'];
					$permits = $inCooldown ? 0 : $healthPermits;
					$totalCompleted = $snapshot['metrics']['completed'] +
						$snapshot['metrics']['skipped'];
					$interval = max(0.001, $now - $previousProgressAt);
					$currentRate = max(0, $totalCompleted - $previousCompleted) / $interval;
					$averageRate = max(0, $totalCompleted - $initialCompleted) /
						max(0.001, $now - $started);
					$previousProgressAt = $now;
					$previousCompleted = $totalCompleted;
					if (!$cpuEnvelopeHealthy) {
						// No restart or automatic promotion when the agreed
						// CPU envelope is lost. Drain the trial or reconstruction
						// without advancing the ordinary historical cursor.
						$cpuEnvelopeLost = true;
						$journal->stop();
						$permits = 0;
					} elseif ($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null) {
						$permits = 0;
						$graphUnavailableSince ??= $now;
						if (!$rolling || $now - $graphUnavailableSince >= 180) {
							$journal->stopForGraph($runId);
						} else {
							$journal->heartbeat($runId, 0, $currentRate, $averageRate);
						}
					} else {
						$graphUnavailableSince = null;
						$journal->heartbeat($runId, $permits, $currentRate, $averageRate);
					}
					// Sample counts describe granted permits, not actual
					// concurrent CPU use or render duration.
					if ($measurements !== null) {
						$trialResourceSamples++;
						$trialPermitSamples[$permits]++;
						if ($cpuCapacity !== null) {
							$trialCpuMinimum = min($trialCpuMinimum ?? $cpuCapacity, $cpuCapacity);
						}
					}
					if ($healthPermits === 0) {
						$longPressureSince ??= $now;
					} else {
						$longPressureSince = null;
					}
					$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
						'mode' => 'resources', 'permits' => $permits,
						...($trialFingerprint === null ? [] : [
							'trial_session_fingerprint' => $trialFingerprint,
							'trial_sample_index' => $trialResourceSamples
						]),
						'regime' => $regime, 'lane_count' => count($run['lanes']),
						'active_ceiling' => $activeWorkers,
						'graph_waiting' => $graphUnavailableSince !== null,
						'cpu_capacity' => $cpuCapacity,
						'cpu_envelope_healthy' => $cpuEnvelopeHealthy,
						'load_1m' => is_array($load) ? round((float)$load[0], 2) : null,
						'available_mb' => $available, 'health_http' => $httpStatus,
						'health_ms' => $latency,
						'http_cooldown_until' => $snapshot['cooldown_until'],
						'database_ms' => $databaseMs,
						'fpm_active' => $fpm['active'] ?? null,
						'fpm_idle' => $fpm['idle'] ?? null,
						'fpm_listen_queue' => $fpm['listen_queue'] ?? null,
						'pages_per_second_current' => round($currentRate, 3),
						'pages_per_second_average' => round($averageRate, 3),
						'processes_alive' => count($children)]);
					// Never ignore a publicly visible access denial or throttle.
					if (in_array($httpStatus, [403, 429], true)) {
						$journal->failed($runId, -1, 0, 'public-http-' . $httpStatus);
						$failure = true;
					} elseif ($longPressureSince !== null && $now - $longPressureSince > 180) {
						// A sustained measured load with healthy public/DB probes is
						// not a terminal reconstruction failure. Drain unchanged lanes.
						if ($rolling && $governor->recoverableLoadPressure(
							is_array($load) && isset($load[0]) ? (float)$load[0] : null,
							$available, $httpStatus, $latency, $fpm, $fpmUrl !== '', $databaseMs,
							$cpuEnvelopeHealthy
						)) {
							$journal->stopForPressure($runId);
						} else {
							$journal->failed($runId, -1, 0, 'resource-pressure-timeout');
							$failure = true;
						}
					}
				}
				if ($now - $started >= $maxSeconds && !$snapshot['stop_requested']) {
					$journal->stop();
				}
				foreach ($children as $key => $child) {
					foreach ([1, 2] as $channel) {
						$chunk = @fread($child['pipes'][$channel], 8192);
						if (is_string($chunk) && $chunk !== '') {
							if ($channel === 1 && $measurements !== null) {
								$chunk = $measurements->consume($key, $chunk);
							}
							if ($chunk !== '' && !$this->scheduledQuiet()) { fwrite(STDERR, '[' . $wiki . '/' . $key . '] ' . $chunk); }
						}
					}
					$status = proc_get_status($child['process']);
					if ($status['running']) { continue; }
					foreach ([1, 2] as $channel) {
						$remaining = stream_get_contents($child['pipes'][$channel]);
						if (is_string($remaining) && $remaining !== '') {
							if ($channel === 1 && $measurements !== null) {
								$remaining = $measurements->consume($key, $remaining);
							}
							if ($remaining !== '' && !$this->scheduledQuiet()) { fwrite(STDERR, '[' . $wiki . '/' . $key . '] ' . $remaining); }
						}
						if ($channel === 1 && $measurements !== null) {
							$tail = $measurements->workerExited($key);
							if ($tail !== '' && !$this->scheduledQuiet()) { fwrite(STDERR, '[' . $wiki . '/' . $key . '] ' . $tail); }
						}
						fclose($child['pipes'][$channel]);
					}
					$closeExit = (int)@proc_close($child['process']);
					unset($children[$key]);
					$current = $journal->snapshot();
					// Check the durable lane frontier *after* collecting the
					// child: an old snapshot could predate its final commit.
					$needed = $current['run_id'] === $runId &&
						$current['state'] === 'running' && !$current['stop_requested'] &&
						($key === 'queue'
							? !(new ParallelBackfillState($current['lanes']))->finished()
							: !$current['lanes'][(int)substr($key, 5)]['done']);
					$decision = ParallelBackfillWorkerExit::decide(
						$status, $closeExit, $needed, $restartCounts[$key]
					);
					$this->report([
						'type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
						'mode' => 'worker-exit', 'worker' => $key,
						'exit_code' => $decision['exit_code'],
						'signal' => $decision['signal'],
						'reason' => $decision['reason'],
						'action' => $decision['action'],
						'restarts' => $restartCounts[$key]
					]);
					if ($decision['action'] === 'restart') {
						// The old child's lane lock is released by process
						// exit. Reuse the identical session and page range.
						// Never change a cursor or acknowledge pending edits.
						$restartCounts[$key]++;
						try {
							$children[$key] = $this->spawn($commands[$key]);
						} catch (\RuntimeException $e) {
							// Process-table exhaustion or another global
							// spawning failure is not a recoverable page
							// error. Persist a bounded reason, not the
							// environment-specific exception message.
							$failure = true;
							$journal->failed($runId, -1, 0,
								'worker-respawn-failed-' . $key);
						}
					} elseif ($decision['action'] === 'fatal') {
						$failure = true;
						$journal->failed($runId, -1, 0,
							$decision['reason'] . '-' . $key);
					}
				}
				if ($failure && $children === []) { break; }
				if ($children !== []) { usleep(250000); }
			}
			$snapshot = $journal->snapshot();
			$state = new ParallelBackfillState($snapshot['lanes']);
			if (!$failure && ($snapshot['trial'] ?? false) && $snapshot['state'] === 'running' &&
				($state->finished() || $snapshot['stop_requested'])) {
				if (!$snapshot['stop_requested']) { $journal->stop(); }
				$journal->markTrialEnded($runId);
				$snapshot = $journal->snapshot();
			} elseif (!$failure && $state->finished() && $snapshot['state'] === 'running') {
				// No unfinished page can be hidden behind an optimistic cursor.
				// The independent full-range cycle never publishes its frontier
				// to the ordinary scan, even when it finishes.
				if (isset($snapshot['reconstruction_cursor_before'])) {
					if (!$snapshot['stop_requested']) { $journal->stop(); }
				} else {
					$queue->saveDailyCursor(0);
				}
				$journal->markComplete($runId);
				$snapshot = $journal->snapshot();
			} elseif ($fence !== null && !$failure && $snapshot['state'] === 'running' &&
				$snapshot['stop_requested']) {
				$journal->markPaused($runId);
				$snapshot = $journal->snapshot();
			}
			$this->report(['type' => 'wikidebates-parallel-backfill', 'wiki' => $wiki,
				'mode' => 'execute', 'state' => $snapshot['state'],
				...($trialFingerprint === null ? [] : ['trial_session_fingerprint' => $trialFingerprint]),
				'regime' => $regime, 'lane_count' => count($run['lanes']),
				'active_ceiling' => $activeWorkers,
				'stop_requested' => $snapshot['stop_requested'],
				'historical_scope' => ParallelBackfillJournal::historicalScope($snapshot),
				'contiguous_after' => $state->contiguousAfter(),
				'high_watermark' => $snapshot['high_watermark'],
				'metrics' => $snapshot['metrics'], 'last_failure' => $snapshot['last_failure'],
				'page_measurements' => $measurements?->summarize($run['metrics'], $snapshot['metrics'], $snapshot['lanes']),
				'trial_resource_measurements' => $measurements === null ? null : [
					'samples' => $trialResourceSamples,
					'permit_sample_counts' => $trialPermitSamples,
					'peak_sampled_permits' => $trialResourceSamples > 0 ?
						max(array_keys(array_filter($trialPermitSamples))) : null,
					'minimum_observed_cpu_capacity' => $trialCpuMinimum,
					'cpu_envelope_lost' => $cpuEnvelopeLost,
					'counts_are_not_time_weighted' => true
				],
				'deployment_yield' => $deploymentYield,
				'pause_reason' => $snapshot['pause_reason'] ?? null,
				'trial' => $snapshot['trial'] ?? false,
				'start_after' => $snapshot['start_after'],
				'trial_cursor_before' => $snapshot['trial_cursor_before'] ?? null,
				'reconstruction_cursor_before' => $snapshot['reconstruction_cursor_before'] ?? null,
				'scheduled_reconstruction' => $snapshot['scheduled_reconstruction'] ?? false,
				'trial_end_reason' => $snapshot['trial_end_reason'] ?? null,
				'duration_seconds' => round(microtime(true) - $started, 3)]);
			return !$failure && (in_array($snapshot['state'], ['complete', 'trial-ended'], true) ||
				($fence !== null && $snapshot['state'] === 'paused'));
		} finally {
			if ($children !== []) {
				$journal->stop();
				foreach ($children as $child) {
					@proc_terminate($child['process'], 15);
					fclose($child['pipes'][1]);
					fclose($child['pipes'][2]);
					@proc_close($child['process']);
				}
			}
		}
	}

	/** @return array{process:resource,pipes:array} */
	private function spawn(array $command): array {
		$proc = @proc_open($command, [
			0 => ['file', '/dev/null', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w']
		], $pipes);
		if (!is_resource($proc)) {
			throw new \RuntimeException('Could not start parallel backfill worker');
		}
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		return ['process' => $proc, 'pipes' => $pipes];
	}

	/** Private worker telemetry, emitted only AFTER the durable journal update. */
	private function reportTrialPage(array $snapshot, int $id, string $state): void {
		if (($snapshot['trial'] ?? false) === true) {
			$this->report(['type' => ParallelBackfillTrialMeasurements::TYPE,
				'page_id' => $id, 'state' => $state]);
		}
	}

	/** Each lane processes only its own monotonically increasing ID range. */
	private function runWorker(
		CachePreparationQueue $queue, ParallelBackfillJournal $journal, string $wiki,
		string $session, ?int $lane, array $devices, int $minervaDelay, ?array $fence
	): bool {
		$lock = $lane === null ? $journal->tryLockLane(63) : $journal->tryLockLane($lane);
		if (!$lock) {
			$this->fatalError('A worker already owns this parallel lane.');
		}
		try {
			$db = $this->getServiceContainer()->getConnectionProvider()->getPrimaryDatabase();
			$config = $this->getServiceContainer()->getMainConfig();
			$categoryKey = ArgumentCategory::dbKey($config);
			$latest = static function (int $id) use ($db): ?int {
				$row = $db->selectRow('page', ['page_latest'], ['page_id' => $id], __METHOD__);
				return $row ? (int)$row->page_latest : null;
			};
			$identity = static fn(int $id): ?string => AnonymousCacheSafety::fingerprint($id);
			$root = defined('MW_INSTALL_PATH') ? MW_INSTALL_PATH : dirname(__DIR__, 3);
			$commands = new CachePreparationCommands($root, $wiki, $minervaDelay, 180, $devices);
			$initial = $journal->snapshot();
			if ($initial === null || $initial['run_id'] !== $session) { return false; }
			$rolling = $fence !== null && isset($initial['reconstruction_cursor_before']);
			// Each invocation of the factory pins a fresh generation for that page only.
			$coordinator = new CachePreparationCoordinator($queue,
				$fence === null ? null : static fn() => ReconstructionGraphWindow::open($fence, $rolling),
				static fn(int $id, int $revision): bool => CachePreparationCoordinator::isExcludedPage($db, $id, $revision));
			$failures = new ParallelBackfillFailures($queue);
			$prepare = static fn(string $phase, int $id): array =>
				$phase === 'reading' && !ArgumentCategory::containsPage($db, $id, $categoryKey)
					? ['ok' => true, 'status' => 'not-an-argument']
					: ($rolling ? $commands->prepareReviewed($phase, $id) : $commands->prepare($phase, $id));
			$processed = 0;
			$consecutiveErrors = 0;
			$deferredQueuePages = [];
			while (true) {
				$snapshot = $journal->snapshot();
				if ($snapshot === null || $snapshot['run_id'] !== $session ||
					!hash_equals($snapshot['cache_signature'], $this->cacheSignature($config, $devices,
						ParallelBackfillJournal::historicalScope($snapshot))) ||
					$lane !== null && !isset($snapshot['lanes'][$lane])) {
					return false;
				}
				if ($snapshot['stop_requested'] || $snapshot['state'] !== 'running') {
					return true;
				}
				if (time() - $snapshot['heartbeat_at'] > 45) {
					// Never continue a detached orphan after supervisor exit.
					return false;
				}
				if (!$this->lanePermitted($snapshot, $lane)) {
					usleep(500000);
					continue;
				}
				if ($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null) {
					if ($rolling) { usleep(500000); continue; }
					$journal->stopForGraph($session);
					return true;
				}
				if ($lane === null) {
					// A private/deleted/superseded direct-edit record must not
					// cause a tight loop that starves newer queued pages.
					$pending = $queue->pending(100, true, true);
					$attempts = 0;
					foreach ($pending as $sample) {
						if ($attempts >= 10 || $journal->snapshot()['stop_requested']) { break; }
						$id = $sample['pageId'];
						$deferred = $deferredQueuePages[$id] ?? null;
						if ($deferred !== null && $deferred['until'] > time() &&
							$deferred['generation'] === ($sample['generation'] ?? '')) {
							continue;
						}
						$attempts++;
						$result = $this->processWithRetry(
							$queue, $journal, $session, $id, null, $fence, $rolling,
							static function () use ($queue, $coordinator, $latest, $prepare, $identity, $id): array {
								$current = $queue->current($id);
								if ($current === null || $current['schema'] === 3) {
									return ['state' => 'superseded', 'phases' => []];
								}
								return $coordinator->process($current, $latest, $prepare, $identity);
							}
						);
						if ($result['state'] === 'interrupted') { return true; }
						if ($result['state'] === 'graph-deferred' ||
							($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null)) {
							if ($rolling) { break; }
							$journal->stopForGraph($session);
							return true;
						}
						if (in_array($result['state'], ['acknowledged', 'discarded-out-of-scope'], true)) {
							unset($deferredQueuePages[$id]);
							$failures->resolved($id);
							$journal->acknowledgedQueue($session, $result['phases']);
							$this->reportTrialPage($snapshot, $id, $result['state']);
							$this->report(['mode' => 'queue', 'page_id' => $id,
								'state' => $result['state']]);
						} elseif ($result['state'] === 'discarded-deleted') {
							unset($deferredQueuePages[$id]);
							$failures->resolved($id);
							$this->report(['mode' => 'queue', 'page_id' => $id,
								'state' => 'discarded-deleted']);
						} else {
							$deferredQueuePages[$id] = [
								'until' => time() + ($result['state'] === 'retry' ? 300 : 60),
								'generation' => $sample['generation'] ?? ''
							];
							if ($result['state'] === 'retry') {
								$reason = ParallelBackfillJournal::safeFailureReason($result);
								$record = $queue->current($id);
								if ($record !== null) {
									$failures->record($id, $record['revisionId'], $reason);
								}
								$this->report(['mode' => 'queue-deferred', 'page_id' => $id,
									'reason' => $reason]);
							}
						}
					}
					// Bound the in-memory exception list even for very long runs.
					if (count($deferredQueuePages) > 10000) {
						$deferredQueuePages = array_filter($deferredQueuePages,
							static fn(array $entry): bool => $entry['until'] > time());
					}
					sleep($pending === [] ? 3 : 1);
					continue;
				}
				$laneState = $snapshot['lanes'][$lane];
				if ($laneState['done']) { return true; }
				$after = $laneState['after'];
				$end = $laneState['end'];
				$historicalScope = ParallelBackfillJournal::historicalScope($snapshot);
				$rows = $db->newSelectQueryBuilder()
					->select(['page_id', 'page_latest'])
					->from('page')
					->where([...ParallelBackfillJournal::historicalConditions($historicalScope),
						$db->expr('page_id', '>', $after),
						$db->expr('page_id', '<=', $end)])
					->orderBy('page_id')
					->limit(25)
					->caller(__METHOD__)->fetchResultSet();
				$found = 0;
				foreach ($rows as $row) {
					$found++;
					$id = (int)$row->page_id;
					$snapshot = $journal->snapshot();
					if ($snapshot['run_id'] !== $session || $snapshot['stop_requested'] ||
						$snapshot['state'] !== 'running') {
						return true;
					}
					if (!$this->lanePermitted($snapshot, $lane)) {
						break;
					}
					$result = $this->processWithRetry(
						$queue, $journal, $session, $id, $lane, $fence, $rolling,
						static function () use (
							$queue, $coordinator, $latest, $prepare, $identity, $id, $db, $historicalScope
						): array {
							// A move after the batch query is not permission to render
							// the former main page in a different namespace. Defer at the
							// graph boundary rather than acknowledge or count it as a hit.
							$current = null;
							if ($historicalScope === ParallelBackfillJournal::MAIN_SCOPE) {
								$current = $db->selectRow('page',
									['page_latest', 'page_is_redirect', 'page_namespace'],
									['page_id' => $id], __METHOD__);
								if ($current && (int)$current->page_namespace !== NS_MAIN) {
									return ['state' => 'graph-deferred', 'phases' => []];
								}
							}
							$queued = $queue->current($id);
							if ($queued !== null) {
								$result = $coordinator->process($queued, $latest, $prepare, $identity);
								// A newly enqueued generation must not be skipped.
								if ($result['state'] === 'discarded-deleted') {
									// A lane can skip a missing row, not a restored page.
									$result['state'] = $queue->current($id) === null && $latest($id) === null
										? 'skipped-nonpublic' : 'queue-changed-after-preparation';
								} elseif (in_array($result['state'], ['acknowledged', 'discarded-out-of-scope'], true) &&
									$queue->current($id) !== null) {
									$result['state'] = 'queue-changed-after-preparation';
								}
							} else {
								// The batch's original page_latest may be stale after
								// a concurrent edit or purge. Re-read PRIMARY on EVERY
								// retry instead of repeating with the old revision.
								$current ??= $db->selectRow('page',
									['page_latest', 'page_is_redirect'],
									['page_id' => $id], __METHOD__);
								if (!$current || (int)$current->page_is_redirect !== 0) {
									// Deleted or newly redirected: no new cache to publish.
									return ['state' => 'skipped-nonpublic', 'phases' => []];
								}
								$revision = (int)$current->page_latest;
								if ($revision < 1) {
									return ['state' => 'retry', 'phases' => []];
								}
								$result = $coordinator->processUnqueued(
									$id, $revision, $latest, $prepare, $identity,
									AnonymousCacheSafety::matchesFingerprint(...)
								);
								if (in_array($result['state'], ['complete', 'skipped-out-of-scope'], true) &&
									$queue->current($id) !== null) {
									$result['state'] = 'queue-changed-after-preparation';
								}
							}
							return $result;
						}
					);
					if ($result['state'] === 'interrupted') { return true; }
					if ($result['state'] === 'graph-deferred' ||
						($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null)) {
						// Re-read the same frontier in a fresh window; do not acknowledge
						// or count the interrupted page as complete.
						if ($rolling) { usleep(250000); break; }
						$journal->stopForGraph($session);
						return true;
					}
					// A page that explicitly forbids all anonymous file-cache
					// variants must not stop the entire sweep merely because
					// page_touched changed during the mobile GETs. Only skip if
					// NONE of the phases published a file, the latest revision
					// remains identical, and PRIMARY still confirms public ACLs.
					if (CachePreparationCoordinator::isExplicitNoCacheRace($result)) {
						$build = $queue->lockBuildPage($id);
						try {
							$snapshotPage = static function (int $pid) use ($db): ?array {
								$row = $db->selectRow('page',
									['page_latest', 'page_is_redirect'],
									['page_id' => $pid], __METHOD__);
								return $row ? [
									'revisionId' => (int)$row->page_latest,
									'isRedirect' => (bool)$row->page_is_redirect
								] : null;
							};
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
					if (!in_array($result['state'], [
						'complete', 'skipped-nonpublic', 'skipped-cache-policy', 'acknowledged',
						'skipped-out-of-scope', 'discarded-out-of-scope'
					], true)) {
						$reason = ParallelBackfillJournal::safeFailureReason($result);
						$cooldown = $result['state'] === 'retry-cooldown';
						// Do not confuse "continue" with accepting an incomplete
						// cache: the latest revision MUST be queued durably
						// before this lane may advance its checkpoint.
						$build = $queue->lockBuildPage($id);
						try {
							$current = $db->selectRow('page',
								['page_latest'], ['page_id' => $id], __METHOD__);
							$revision = $current ? (int)$current->page_latest : 0;
							if ($revision < 1) {
								$journal->failed($session, $lane, $id, 'missing-retry-revision');
								return false;
							}
							if ($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null) {
								if ($rolling) { break; }
								$journal->stopForGraph($session);
								return true;
							}
							$queue->enqueueAfterScanFailure($id, $revision, $result);
							if (!$journal->deferred($session, $lane, $id, $reason, $queue,
								$cooldown ? null : static fn() => $failures->record($id, $revision, $reason))) {
								return true;
							}
						} finally {
							fclose($build);
						}
						$this->reportTrialPage($snapshot, $id, 'deferred');
						if (!$cooldown) { $consecutiveErrors++; }
						$this->report(['mode' => 'scan-deferred', 'lane' => $lane,
							'page_id' => $id, 'reason' => $reason,
							'consecutive_errors' => $consecutiveErrors]);
						if ($consecutiveErrors >= 12) {
							$journal->failed($session, $lane, $id,
								'too-many-consecutive-page-errors');
							return false;
						}
						continue;
					}
					if ($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null) {
						if ($rolling) { break; }
						$journal->stopForGraph($session);
						return true;
					}
					if (!$journal->completed($session, $lane, $id,
						$result['state'], $result['phases'])) {
						return true;
					}
					$this->reportTrialPage($snapshot, $id, $result['state']);
					$failures->resolved($id);
					$consecutiveErrors = 0;
					if ($result['state'] === 'skipped-cache-policy') {
						$this->report([
							'mode' => 'cache-policy-skip',
							'lane' => $lane,
							'page_id' => $id,
							'reason' => 'parser-expiry'
						]);
					}
					$processed++;
					if ($processed % 10 === 0) {
						$this->report(['mode' => 'scan', 'lane' => $lane,
							'processed' => $processed, 'last_page_id' => $id]);
					}
				}
				if ($found === 0) {
					if ($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null) {
						if ($rolling) { usleep(500000); continue; }
						$journal->stopForGraph($session);
						return true;
					}
					if (!$journal->exhausted($session, $lane)) {
						return true;
					}
					$this->report(['mode' => 'lane-complete', 'lane' => $lane,
						'processed' => $processed, 'after' => $end]);
					return true;
				}
			}
		} catch (\RuntimeException $e) {
			// Another lane may fail after this worker validated its page but
			// before its checkpoint write. Treat that as a graceful, shared
			// stop rather than producing a secondary exception in every lane.
			$current = $journal->snapshot();
			if ($current !== null && $current['run_id'] === $session &&
				$current['state'] === 'failed') {
				return true;
			}
			throw $e;
		} finally {
			fclose($lock);
		}
	}

	/**
	 * Permits follow the first unfinished lanes, not fixed numeric lane IDs.
	 * Otherwise a throttled 4-lane sweep with a single worker would finish
	 * lane 0 and leave lanes 1-3 waiting forever.
	 */
	private function lanePermitted(array $snapshot, ?int $lane): bool {
		if ($snapshot['desired_workers'] === 0 ||
			time() < $snapshot['cooldown_until']) {
			return false;
		}
		if ($lane === null) {
			return true;
		}
		// In the reviewed pilot the queue worker consumes one of the
		// granted permits, instead of silently exceeding the governor.
		$scanPermits = $snapshot['desired_workers'] - ($this->hasOption('reviewed-graph') ? 1 : 0);
		return $scanPermits > 0 && (new ParallelBackfillState($snapshot['lanes']))->laneMayRun(
			$lane, $scanPermits
		);
	}

	/**
	 * Retry a transient HTTP failure at most twice with a globally visible
	 * cooldown. Release the per-page build lock between attempts, but always
	 * repeat every phase and the coordinator's fresh identity checks.
	 *
	 * @param callable():array<string,mixed> $prepareAttempt
	 * @return array<string,mixed>
	 */
	private function processWithRetry(
		CachePreparationQueue $queue, ParallelBackfillJournal $journal,
		string $session, int $pageId, ?int $lane, ?array $fence, bool $rolling, callable $prepareAttempt
	): array {
		for ($attempt = 0; $attempt < 3; $attempt++) {
			while (true) {
				$snapshot = $journal->snapshot();
				if ($snapshot === null || $snapshot['run_id'] !== $session ||
					$snapshot['stop_requested'] || $snapshot['state'] !== 'running' ||
					time() - $snapshot['heartbeat_at'] > 45) {
					return ['state' => 'interrupted', 'phases' => []];
				}
				if ($this->lanePermitted($snapshot, $lane)) {
					break;
				}
				usleep(250000);
			}
			$build = $queue->lockBuildPage($pageId);
			try {
				// Lock acquisition can block behind another lane. Do not start
				// work using permissions sampled before acquiring that lock.
				$snapshot = $journal->snapshot();
				if ($snapshot === null || $snapshot['run_id'] !== $session ||
					$snapshot['stop_requested'] || $snapshot['state'] !== 'running' ||
					time() - $snapshot['heartbeat_at'] > 45) {
					return ['state' => 'interrupted', 'phases' => []];
				}
				if (!$this->lanePermitted($snapshot, $lane)) {
					$attempt--; // No actual attempt consumed.
					continue;
				}
				if ($fence !== null && ReconstructionGraphWindow::open($fence, $rolling) === null) {
					return ['state' => 'graph-deferred', 'phases' => []];
				}
				$result = $prepareAttempt();
			} finally {
				fclose($build);
			}
			$delay = ParallelBackfillRetryPolicy::delay($result, $attempt);
			if ($delay === null) {
				$identityDelay = ParallelBackfillRetryPolicy::identityDelayMicroseconds(
					$result, $attempt
				);
				if ($identityDelay === null) {
					return $result;
				}
				$this->report([
					'mode' => 'identity-retry',
					'page_id' => $pageId,
					'lane' => $lane,
					'attempt' => $attempt + 1,
					'state' => $result['state']
				]);
				usleep($identityDelay);
				continue;
			}
			$journal->cooldown($session, $delay);
			$this->report([
				'mode' => 'transient-retry',
				'page_id' => $pageId,
				'lane' => $lane,
				'attempt' => $attempt + 1,
				'delay_seconds' => $delay,
				'reason' => end($result['phases'])
			]);
		}
		return ['state' => 'retry', 'phases' => []];
	}

	private function previewRegime($config, string $wiki): bool {
		foreach (['execute', 'status', 'stop', 'report-errors', 'mail-errors', 'test-mail',
			'retire-cycle', 'trial', 'full-sweep', 'scheduled-reconstruction', 'new-cycle', 'regime', 'active-workers', 'workers',
			'worker-lane', 'worker-queue', 'session', 'graph-epoch', 'minerva-devices',
			'minerva-delay-ms', 'max-load', 'reserve-mb', 'max-health-ms', 'max-db-ms',
			'health-title', 'fpm-status-url', 'max-seconds'] as $option) {
			if ($this->hasOption($option)) {
				$this->fatalError('Regime diagnostics cannot be combined with preparation options.');
			}
		}
		$modes = (int)$this->hasOption('regime-context') + (int)$this->hasOption('regime-preview') +
			(int)$this->hasOption('regime-observation') + (int)$this->hasOption('regime-refresh');
		if ($modes !== 1 || !$this->hasOption('reviewed-graph') ||
			!in_array($wiki, ['frwikidebates', 'enwikidebates'], true)) {
			$this->fatalError('Select exactly one regime diagnostic with --reviewed-graph on FR or EN.');
		}
		if ($this->hasOption('regime-refresh')) {
			return $this->refreshRegime($config, $wiki);
		}
		$fence = GraphPreparationWindow::capture();
		$context = $this->regimeContext($config, $wiki, $fence);
		if ($this->hasOption('regime-observation')) {
			return $this->observeRegime($config, $wiki, $context, $fence);
		}
		if ($this->hasOption('regime-context')) {
			// Recheck after computing the configuration signature. A clean
			// graph generation is a scheduling hint, not a render proof.
			if ($fence !== GraphPreparationWindow::capture()) { $context = null; }
			$this->report(['type' => 'wikidebates-cache-regime-context-v1', 'wiki' => $wiki,
				'context' => $context, 'observed_at' => time(), 'preview_only' => true]);
			return true;
		}
		$raw = stream_get_contents(STDIN, 65537);
		if (!is_string($raw) || strlen($raw) > 65536) {
			$this->fatalError('Regime evidence exceeds its bounded input.');
		}
		try {
			$input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException $error) {
			$this->fatalError('Invalid regime evidence JSON.');
		}
		if (!is_array($input) || !is_string($input['current_regime'] ?? null) ||
			!is_array($input['observations'] ?? null)) {
			$this->fatalError('Expected current_regime and observations.');
		}
		$health = $this->regimeHealth($context);
		if ($fence !== GraphPreparationWindow::capture()) { $context = null; }
		$result = ParallelBackfillRegimePolicy::recommend(
			$input['current_regime'], $context, $input['observations'], $health, time()
		);
		$this->report(['type' => 'wikidebates-cache-regime-preview-v1', 'wiki' => $wiki,
			'preview_only' => true, 'health' => $health] + $result);
		return true;
	}

	/**
	 * Produce one observation from the installed validators, never from a
	 * pasted or synthesized report. The caller must hold the shared Farm
	 * deployment lock. No persistent evidence or scheduling state is written.
	 */
	private function observeRegime($config, string $wiki, ?array $context, ?array $fence): bool {
		$report = ['type' => 'wikidebates-cache-regime-observation-v1', 'wiki' => $wiki,
			'preview_only' => true, 'execution_authorized' => false];
		$this->report($report + $this->collectRegimeObservation($config, $context, $fence));
		return true;
	}

	/** Bind durable advice to the reviewed validator and collector release,
	 * not only to cache keys or extension-declared version strings. */
	private function regimeSignature($config): string {
		foreach (['UseFileCache', 'MinervaFileCacheEnabled', 'MinervaFileCacheDebugHeaders',
			'WikidebatesReadingFragments', 'WikidebatesReadingPrewarm'] as $name) {
			if (!$config->get($name)) { throw new \RuntimeException('Reviewed cache service disabled'); }
		}
		ReviewedCacheCoverage::verifyRelease();
		$hashes = [];
		foreach ([ReviewedCacheCoverage::class, ParallelBackfillRegimePolicy::class,
			ParallelBackfillRegimeObservations::class, ParallelBackfillReconstructionPolicy::class] as $class) {
			$file = (new \ReflectionClass($class))->getFileName();
			$hash = is_string($file) ? @hash_file('sha256', $file) : false;
			if (!is_string($hash)) { throw new \RuntimeException('Unusable regime observation release'); }
			$hashes[] = $hash;
		}
		return hash('sha256', json_encode([$this->cacheSignature($config, ['android', 'iphone'], ParallelBackfillJournal::MAIN_SCOPE), $hashes],
			JSON_THROW_ON_ERROR));
	}

	private function regimeContext($config, string $wiki, ?array $fence): ?array {
		try {
			if ($fence === null) { return null; }
			$signature = $this->regimeSignature($config);
			return $fence === GraphPreparationWindow::capture() ?
				['wiki' => $wiki, 'signature' => $signature, 'graph_epoch' => $fence['epoch']] : null;
		} catch (\Throwable $error) { return null; }
	}

	private function regimeHealth(?array $context): array {
		$load = sys_getloadavg();
		return [
			'cpu_capacity' => ParallelBackfillGovernor::observedLinuxCpuCapacity(),
			'load_1m' => is_array($load) && isset($load[0]) ? (float)$load[0] : null,
			'available_mb' => $this->availableMemoryMb(),
			'database_ms' => $context === null ? null : $this->probeDatabaseLatency()
		];
	}

	private function refreshRegime($config, string $wiki): bool {
		$report = ['type' => 'wikidebates-cache-regime-refresh-v1', 'wiki' => $wiki,
			'preview_only' => true, 'execution_authorized' => false];
		try {
			// Use the existing deployment helper for each bounded observation.
			// Its environment is a misuse check, not an authorization grant.
			if (getenv('WD_FARM_DEPLOY_LOCK_MODE') !== 'shared' ||
				!ctype_digit((string)getenv('WD_FARM_DEPLOY_LOCK_FD'))) {
				throw new \RuntimeException('Shared deployment helper required');
			}
			$directory = $config->get('WikidebatesCachePreparationDirectory');
			if (!is_string($directory)) { throw new \RuntimeException('Private preparation directory required'); }
			$queue = new CachePreparationQueue($directory, $wiki);
			$store = new ParallelBackfillRegimeObservations($queue, $wiki);
			$journal = new ParallelBackfillJournal($queue, $wiki);
			$context = fn(): ?array => $this->regimeContext($config, $wiki, GraphPreparationWindow::capture());
			$result = $store->refresh($context,
				function (array $current) use ($config, $context): ?array {
					$fence = GraphPreparationWindow::capture();
					if ($fence === null || $fence['epoch'] !== $current['graph_epoch'] || $context() !== $current) {
						return null;
					}
					return $this->collectRegimeObservation($config, $current, $fence)['observation'];
				}, fn(?array $current): array => $this->regimeHealth($current), static fn(): int => time(),
				fn(): array => ['checkpoint' => $journal->snapshot(),
					'cache_signature' => $this->cacheSignature($config, ['android', 'iphone'], ParallelBackfillJournal::MAIN_SCOPE)]);
			$this->report($report + $result);
		} catch (\Throwable $error) {
			$this->report($report + ['regime' => 'maintenance', 'reason' => 'observation-state-unavailable',
				'collection' => 'unavailable', 'retained' => 0,
				'schedule' => ['action' => 'wait', 'reason' => 'observation-state-unavailable']]);
		}
		return true;
	}

	private function collectRegimeObservation($config, ?array $context, ?array $fence): array {
		$reason = 'reviewed-context-unavailable';
		$observation = null;
		try {
			$load = sys_getloadavg();
			$memory = $this->availableMemoryMb();
			if ($context !== null && is_array($load) && isset($load[0]) &&
				$load[0] <= 4 && $memory !== null && $memory >= 2048) {
				$reason = 'queue-observation-unavailable';
				$started = time();
				$queues = [];
				foreach (['fr', 'en'] as $peer) {
					$runner = new CachePreparationCommands(MW_INSTALL_PATH, $peer, 250, 30);
					$count = $runner->queueSummary();
					if ($count === null) { break; }
					$queues[$peer . 'wikidebates'] = $count;
				}
				if (count($queues) === 2) {
					$reason = 'coverage-validator-or-sample-unavailable';
					$this->getServiceContainer()->getReadOnlyMode()->setReason('Reviewed cache regime observation');
					$sample = ReviewedCacheCoverage::sampleHtml(bin2hex(random_bytes(16)));
					$finished = time();
					$reason = 'context-changed-or-incomplete-sample';
					if ($sample['complete'] === true && $finished - $started <= 300 &&
						$fence === GraphPreparationWindow::capture() &&
						hash_equals($context['signature'], $this->regimeSignature($config)) &&
						$fence === GraphPreparationWindow::capture()) {
						$observation = ['context' => $context, 'started_at' => $started,
							'finished_at' => $finished, 'seed' => $sample['seed'],
							'mode' => 'html', 'complete' => true, 'profile_aware' => true,
							'groups' => $sample['groups'], 'queues' => $queues];
						if (isset($sample['mobile_profile'])) {
							$observation['mobile_profile'] = $sample['mobile_profile'];
						}
						$reason = 'observed';
					}
				}
			} elseif ($context !== null) {
				$reason = 'resource-pressure-or-unavailable';
			}
		} catch (\Throwable $error) {
			// A diagnostic failure must not reveal private paths or SQL.
			$observation = null;
		}
		return ['reason' => $reason, 'observation' => $observation];
	}

	/**
	 * Resume may not skip an earlier range when the cache identity/config
	 * changed and all files in that range need regeneration.
	 */
	private function cacheSignature($config, array $devices,
		string $historicalScope = ParallelBackfillJournal::ALL_SCOPE): string {
		$keys = [
			'CacheEpoch', 'MinervaFileCacheEpoch', 'WikidebatesReadingCacheEpoch',
			'FileCacheDirectory', 'MinervaFileCacheDirectory',
			'WikidebatesReadingCacheDirectory', 'MinervaFileCacheTTL',
			'WikidebatesReadingCacheTTL', 'WikidebatesReadingArgumentCategory',
			'DefaultSkin', 'LanguageCode', 'Server'
		];
		$values = [];
		if (GraphHtmlProfile::standardMobileEnabled($config)) {
			$values['mobileProfile'] = 'standard';
			$devices = GraphHtmlProfile::mobileDevices($config, $devices);
		}
		if ($config->get(ParallelBackfillFarmGate::CONFIG) !== false) {
			$values['farmGate'] = $config->get(ParallelBackfillFarmGate::CONFIG);
		}
		foreach ($keys as $key) {
			$values[$key] = $config->get($key);
		}
		if ($this->hasOption('reviewed-graph')) {
			$values['reviewedContract'] = GraphReadReview::configuredContract($config->get('LanguageCode'));
			$values['profileEnvironment'] = GraphHtmlProfile::environmentDigest($config);
			$values['profileReview'] = $config->get(GraphHtmlProfile::CONFIG);
			$values['minervaDevices'] = $devices;
			if ($values['reviewedContract'] === null || $values['profileEnvironment'] === null) {
				throw new \RuntimeException('Unusable reviewed cache signature');
			}
		}
		// Keep the legacy all-namespace signature byte-for-byte compatible.
		// A scoped frontier and the coverage advice must not be resumed under
		// the old signature, or mistaken for a completed all-namespace cycle.
		if ($historicalScope !== ParallelBackfillJournal::ALL_SCOPE) {
			if ($historicalScope !== ParallelBackfillJournal::MAIN_SCOPE ||
				!$this->hasOption('reviewed-graph')) {
				throw new \RuntimeException('Unusable reviewed historical scan scope');
			}
			$values['historicalScope'] = $historicalScope;
			// Admission changes require new coverage evidence and a compatible
			// frontier. Publication-only changes do not discard prior work.
			$admission = LiteralFileReplayReview::admissionState($config);
			if ($admission !== []) { $values['fileReplayAdmission'] = $admission; }
		}
		return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
	}

	/**
	 * Measure one indexed PRIMARY query. A slow or unavailable database
	 * pauses new cache writes, without revealing SQL errors in public logs.
	 */
	private function probeDatabaseLatency(): ?int {
		try {
			$db = $this->getServiceContainer()->getConnectionProvider()->getPrimaryDatabase();
			$started = microtime(true);
			$db->selectField('page', 'page_id', ['page_id' => 1], __METHOD__);
			return max(0, (int)round((microtime(true) - $started) * 1000));
		} catch (\Throwable $e) {
			return null;
		}
	}

	/** @return int|null */
	private function availableMemoryMb(): ?int {
		$raw = @file_get_contents('/proc/meminfo');
		if (!is_string($raw) || !preg_match('/^MemAvailable:\s+([0-9]+)\s+kB/m', $raw, $match)) {
			return null;
		}
		return intdiv((int)$match[1], 1024);
	}

	/**
	 * Optional local PHP-FPM scoreboard; never send credentials or expose
	 * the response body in a public progress report.
	 *
	 * @return array{active:int,idle:int,listen_queue:int}|null
	 */
	private function probeFpm(string $url): ?array {
		$handle = curl_init($url);
		if ($handle === false) { return null; }
		$body = '';
		curl_setopt_array($handle, [
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT_MS => 500,
			CURLOPT_TIMEOUT_MS => 1500,
			CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
				if (strlen($body) + strlen($chunk) > 8192) { return 0; }
				$body .= $chunk;
				return strlen($chunk);
			}
		]);
		$ok = curl_exec($handle) !== false;
		$status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
		curl_close($handle);
		return $ok && $status === 200 ? ParallelBackfillFpmStatus::parse($body) : null;
	}

	/** @return array{0:int|null,1:int|null} */
	private function probePublic(string $url): array {
		$handle = curl_init($url);
		if ($handle === false) { return [null, null]; }
		curl_setopt_array($handle, [
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT_MS => 2500,
			CURLOPT_TIMEOUT_MS => 5000,
			CURLOPT_USERAGENT => 'WikidebatesCachePreparationHealth/1',
			CURLOPT_COOKIE => '',
			CURLOPT_WRITEFUNCTION => static fn($ch, string $body): int => strlen($body)
		]);
		$started = microtime(true);
		$ok = curl_exec($handle) !== false;
		$code = $ok ? (int)curl_getinfo($handle, CURLINFO_HTTP_CODE) : null;
		$duration = (int)round((microtime(true) - $started) * 1000);
		curl_close($handle);
		return [$code, $duration];
	}
}

$maintClass = PrepareParallelCaches::class;
require_once RUN_MAINTENANCE_IF_MAIN;
