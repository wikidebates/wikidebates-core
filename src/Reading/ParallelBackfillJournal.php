<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Private, atomic, wiki-scoped parallel scan checkpoint.
 *
 * Caller holds CachePreparationQueue::tryLockWorker() for the entire run,
 * excluding the ordinary daily/queue coordinators. Workers independently
 * hold a lane lock, and all journal mutations are serialized here.
 *
 * The journal never acknowledges queue records, publishes HTML, or resets
 * the daily cursor during normal worker updates. The controller resets it
 * after exhaustion, or an explicit audited retirement rewinds it to zero.
 */
final class ParallelBackfillJournal {
	public const ALL_SCOPE = 'all';
	public const MAIN_SCOPE = 'main-v1';

	private string $directory;
	private string $path;
	private string $lockPath;

	public function __construct(private CachePreparationQueue $queue, private string $wiki) {
		if (!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $wiki)) {
			throw new \InvalidArgumentException('Invalid backfill wiki');
		}
		$this->directory = $queue->parallelDirectory();
		$this->path = $this->directory . '/checkpoint.json';
		$this->lockPath = $this->directory . '/checkpoint.lock';
	}

	/** @return resource|false */
	public function tryLockLane(int $lane) {
		if ($lane < 0 || $lane >= 64) {
			throw new \InvalidArgumentException('Invalid backfill lane');
		}
		$path = $this->directory . '/lane-' . $lane . '.lock';
		if (is_link($path)) {
			throw new \RuntimeException('Symlinked parallel lane lock');
		}
		$handle = @fopen($path, 'c');
		if (!$handle || !@chmod($path, 0600)) {
			if ($handle) { fclose($handle); }
			throw new \RuntimeException('Cannot open private parallel lane lock');
		}
		if (!@flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	/** @return array<string,mixed>|null */
	public function snapshot(): ?array {
		return $this->locked(false, fn() => $this->read());
	}

	/** Historical SQL selection only; direct-edit queue admission is unchanged. */
	public static function historicalConditions(string $scope): array {
		return match ($scope) {
			self::ALL_SCOPE => ['page_is_redirect' => 0],
			self::MAIN_SCOPE => ['page_is_redirect' => 0, 'page_namespace' => NS_MAIN],
			default => throw new \InvalidArgumentException('Unknown historical scan scope')
		};
	}

	/** Older checkpoints without this field retain their all-namespace meaning. */
	public static function historicalScope(array $checkpoint): string {
		if (!array_key_exists('historical_scope', $checkpoint)) { return self::ALL_SCOPE; }
		if ($checkpoint['historical_scope'] !== self::MAIN_SCOPE) {
			throw new \RuntimeException('Invalid historical scan scope');
		}
		return self::MAIN_SCOPE;
	}

	/** A retired sweep or a collected trial no longer owns the daily cursor. */
	public static function blocksDailyScan(?array $checkpoint): bool {
		return $checkpoint !== null &&
			!in_array($checkpoint['state'] ?? null, ['complete', 'retired'], true) &&
			!(($checkpoint['state'] ?? null) === 'trial-ended' && ($checkpoint['trial'] ?? null) === true);
	}

	/**
	 * Keep the last actually completed full reconstruction across subsequent
	 * trials and cycles. Its identity is not a worker session credential.
	 * Older completed reconstruction checkpoints can be read conservatively.
	 */
	public static function reconstructionHistory(?array $checkpoint): ?array {
		if ($checkpoint === null) { return null; }
		if (isset($checkpoint['last_reconstruction'])) { return $checkpoint['last_reconstruction']; }
		if (($checkpoint['state'] ?? null) !== 'complete' ||
			!isset($checkpoint['reconstruction_cursor_before'])) { return null; }
		return self::completedReconstruction($checkpoint, $checkpoint['heartbeat_at']);
	}

	private static function completedReconstruction(array $data, int $at): array {
		return ['cycle' => hash('sha256', 'full-reconstruction:' . $data['run_id']),
			'cache_signature' => $data['cache_signature'], 'completed_at' => $at];
	}

	public static function validReconstructionHistory(mixed $history): bool {
		return is_array($history) && count($history) === 3 &&
			is_string($history['cycle'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $history['cycle']) === 1 &&
			is_string($history['cache_signature'] ?? null) &&
			preg_match('/\A[a-f0-9]{64}\z/D', $history['cache_signature']) === 1 &&
			is_int($history['completed_at'] ?? null) && $history['completed_at'] > 0;
	}

	/** Exact compare-and-retire reference, without exporting a worker token. */
	public static function retirementReference(array $checkpoint): string {
		return hash('sha256', json_encode($checkpoint, JSON_THROW_ON_ERROR |
			JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
	}

	/**
	 * Explicit recovery for an incompatible or abandoned unfinished sweep.
	 * Never adopt its frontier under new cache rules. Archive the checkpoint
	 * unchanged, rewind the daily cursor, then publish the terminal state.
	 * An interruption before the last write leaves the old scan blocked;
	 * retrying the same reference is safe. No HTML or edit record is removed.
	 */
	public function retire(string $expected): void {
		if (!preg_match('/\A[a-f0-9]{64}\z/D', $expected)) {
			throw new \InvalidArgumentException('Invalid retirement reference');
		}
		$worker = $this->queue->tryLockWorker();
		if (!$worker) {
			throw new \RuntimeException('Cannot retire while a supervisor or daily worker owns the wiki');
		}
		$lanes = [];
		try {
			// A crashed supervisor may have left a live child. Never retire
			// until every possible scan lane and the edit worker are free.
			foreach ([...range(0, 15), 63] as $lane) {
				$lock = $this->tryLockLane($lane);
				if (!$lock) {
					throw new \RuntimeException('Cannot retire while a parallel child owns a lane');
				}
				$lanes[] = $lock;
			}
			$this->locked(true, function () use ($expected) {
				$data = $this->read();
				if ($data === null) {
					throw new \RuntimeException('No parallel checkpoint to retire');
				}
				if ($data['state'] === 'retired' &&
					hash_equals($data['retirement_reference'], $expected)) {
					return; // A retry must not rewind a later daily scan.
				}
				if (!self::blocksDailyScan($data) ||
					($data['state'] === 'running' && !$data['stop_requested']) ||
					!hash_equals(self::retirementReference($data), $expected)) {
					throw new \RuntimeException('Checkpoint changed, is complete, or has not been stopped');
				}
				$archive = $this->directory . '/retired-' . $expected . '.json';
				$raw = file_get_contents($this->path);
				if (!is_string($raw) || (fileperms($this->path) & 0077) !== 0 ||
					is_link($archive)) {
					throw new \RuntimeException('Unsafe retirement archive');
				}
				// Atomic, non-overwriting archival of the existing private
				// inode. Later checkpoint writes replace rather than edit it.
				if (!file_exists($archive) && !@link($this->path, $archive)) {
					throw new \RuntimeException('Cannot retain original parallel checkpoint');
				}
				if (!is_file($archive) || is_link($archive) ||
					(fileperms($archive) & 0077) !== 0 || filesize($archive) !== strlen($raw) ||
					file_get_contents($archive) !== $raw) {
					throw new \RuntimeException('Retirement archive does not match checkpoint');
				}
				$this->queue->saveDailyCursor(0);
				$data['state'] = 'retired';
				$data['stop_requested'] = true;
				$data['desired_workers'] = 0;
				$data['retirement_reference'] = $expected;
				$data['retired_at'] = time();
				$this->write($data);
			});
		} finally {
			foreach ($lanes as $lock) { fclose($lock); }
			fclose($worker);
		}
	}

	/**
	 * Begin or resume the same bounded sweep. Repartitioning an unfinished
	 * sweep is forbidden: each saved lane cursor is tied to its original range.
	 *
	 * @return array<string,mixed>
	 */
	public function activate(
		int $startAfter, int $highWatermark, int $workers, string $cacheSignature,
		bool $newCycle = false, bool $startPaused = false, bool $trial = false,
		?int $trialCursorBefore = null, ?int $reconstructionCursorBefore = null,
		bool $scheduled = false, string $historicalScope = self::ALL_SCOPE, bool $expandLanes = false
	): array {
		if (!preg_match('/\A[a-f0-9]{64}\z/D', $cacheSignature) ||
			$startAfter < 0 || $highWatermark < $startAfter ||
			$workers < 1 || $workers > 16 || ($trial && !$startPaused) ||
			($trialCursorBefore !== null && (!$trial || $startAfter !== 0 || $trialCursorBefore < 0)) ||
			($reconstructionCursorBefore !== null &&
				($trial || !$startPaused || $startAfter !== 0 || $reconstructionCursorBefore < 0)) ||
			($scheduled && $reconstructionCursorBefore === null) ||
			!in_array($historicalScope, [self::ALL_SCOPE, self::MAIN_SCOPE], true) ||
			($historicalScope === self::MAIN_SCOPE &&
				$trialCursorBefore === null && $reconstructionCursorBefore === null)) {
			throw new \InvalidArgumentException('Invalid parallel backfill bounds');
		}
		$laneLocks = [];
		try {
			if ($expandLanes) {
				if ($newCycle || $trial || $scheduled || $reconstructionCursorBefore === null ||
					$historicalScope !== self::MAIN_SCOPE || !$startPaused) {
					throw new \RuntimeException('Lane expansion requires an existing manually paused full reconstruction');
				}
				foreach ([...range(0, 15), 63] as $lane) {
					$lock = $this->tryLockLane($lane);
					if (!$lock) { throw new \RuntimeException('Cannot expand while a child owns a lane'); }
					$laneLocks[] = $lock;
				}
			}
			return $this->locked(true, function () use ($startAfter, $highWatermark, $workers, $cacheSignature, $newCycle, $startPaused, $trial, $trialCursorBefore, $reconstructionCursorBefore, $scheduled, $historicalScope, $expandLanes) {
				$data = $this->read();
				if (($trial || $reconstructionCursorBefore !== null) && $data === null) {
					throw new \RuntimeException('Full reconstruction or trial requires a previous historical checkpoint');
				}
				$preservedCursor = $reconstructionCursorBefore ?? ($trial ? ($trialCursorBefore ?? $startAfter) : null);
				if ($preservedCursor !== null && $this->queue->dailyCursor() !== $preservedCursor) {
					throw new \RuntimeException('Ordinary cursor does not match trial or reconstruction admission');
				}
				if ($expandLanes && ($data === null || $data['state'] !== 'paused' ||
					($data['scheduled_reconstruction'] ?? false) || $workers <= count($data['lanes']))) {
					throw new \RuntimeException('Lane expansion requires a paused checkpoint and a larger lane count');
				}
				if (self::blocksDailyScan($data)) {
					if ($newCycle || ($data['trial'] ?? false) !== $trial ||
						($scheduled && (($data['scheduled_reconstruction'] ?? false) !== true ||
							($data['manual_stop_requested'] ?? false) || $data['state'] === 'failed')) || $data['start_after'] !== $startAfter ||
						($data['trial_cursor_before'] ?? null) !== $trialCursorBefore ||
						($data['reconstruction_cursor_before'] ?? null) !== $reconstructionCursorBefore ||
						self::historicalScope($data) !== $historicalScope ||
						!hash_equals($data['cache_signature'], $cacheSignature) ||
						(!$expandLanes && count($data['lanes']) !== $workers)) {
						throw new \RuntimeException('Unfinished parallel scan must resume unchanged');
					}
					if ($expandLanes) {
						$data['lanes'] = (new ParallelBackfillState($data['lanes']))->expanded($workers)->lanes();
					}
					// A high-water mark is a fixed snapshot; new page IDs belong
					// to the next maintenance cycle or the direct-edit queue.
					$data['run_id'] = bin2hex(random_bytes(16));
					$data['state'] = 'running';
					$data['stop_requested'] = false;
					$data['desired_workers'] = $startPaused ? 0 : min(2, $workers);
					unset($data['pause_reason'], $data['manual_stop_requested']);
					$data['heartbeat_at'] = time();
					$data['cooldown_until'] = 0;
					$data['last_failure'] = null;
				} else {
					if ($data !== null && !$newCycle) {
						throw new \RuntimeException('Parallel cycle terminal; --new-cycle required');
					}
					if ($highWatermark <= $startAfter) {
						throw new \RuntimeException('No page IDs above the starting cursor');
					}
					$history = self::reconstructionHistory($data);
					$data = [
						'version' => 1,
						'wiki' => $this->wiki,
						'start_after' => $startAfter,
						'high_watermark' => $highWatermark,
						'cache_signature' => $cacheSignature,
						'created_at' => time(),
						'run_id' => bin2hex(random_bytes(16)),
						'state' => 'running',
						'heartbeat_at' => time(),
						'desired_workers' => $startPaused ? 0 : min(2, $workers),
						'stop_requested' => false,
						'cooldown_until' => 0,
						'lanes' => ParallelBackfillState::create($startAfter, $highWatermark, $workers)->lanes(),
						'metrics' => [
							'completed' => 0, 'skipped' => 0, 'deferred' => 0,
							'queue_acknowledged' => 0,
							'cache_created' => 0, 'cache_reused' => 0,
							'rate_current' => 0.0, 'rate_average' => 0.0,
							'by_phase' => array_fill_keys(
								CachePreparationCoordinator::PHASES,
								['created' => 0, 'reused' => 0, 'skipped' => 0]
							)
						],
						'last_failure' => null
					];
					if ($historicalScope === self::MAIN_SCOPE) { $data['historical_scope'] = $historicalScope; }
					if ($history !== null) { $data['last_reconstruction'] = $history; }
					if ($trial) { $data['trial'] = true; }
					if ($trialCursorBefore !== null) { $data['trial_cursor_before'] = $trialCursorBefore; }
					if ($reconstructionCursorBefore !== null) {
						$data['reconstruction_cursor_before'] = $reconstructionCursorBefore;
						if ($scheduled) { $data['scheduled_reconstruction'] = true; }
					}
				}
				$this->write($data);
				return $data;
			});
		} finally {
			foreach ($laneLocks as $laneLock) { fclose($laneLock); }
		}
	}

	public function heartbeat(
		string $runId, int $desiredWorkers, float $currentRate = 0.0, float $averageRate = 0.0
	): void {
		$this->locked(true, function () use ($runId, $desiredWorkers, $currentRate, $averageRate) {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') {
				throw new \RuntimeException('Cannot renew failed supervisor heartbeat');
			}
			if ($desiredWorkers < 0 || $desiredWorkers > count($data['lanes'])) {
				throw new \InvalidArgumentException('Invalid desired worker count');
			}
			if (!is_finite($currentRate) || !is_finite($averageRate) ||
				$currentRate < 0 || $averageRate < 0) {
				throw new \InvalidArgumentException('Invalid measured preparation throughput');
			}
			$data['heartbeat_at'] = time();
			$data['desired_workers'] = $data['stop_requested'] ? 0 : $desiredWorkers;
			$data['metrics']['rate_current'] = round($currentRate, 3);
			$data['metrics']['rate_average'] = round($averageRate, 3);
			$this->write($data);
		});
	}

	/**
	 * A transient HTTP throttle applies to EVERY lane, not only its origin.
	 * The supervisor temporarily reports zero permits while this barrier
	 * is active. No failed result is checkpointed.
	 */
	public function cooldown(string $runId, int $seconds): void {
		if ($seconds < 1 || $seconds > 120) {
			throw new \InvalidArgumentException('Invalid parallel HTTP retry cooldown');
		}
		$this->locked(true, function () use ($runId, $seconds) {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') {
				throw new \RuntimeException('Cannot cool down inactive backfill');
			}
			$data['cooldown_until'] = max($data['cooldown_until'], time() + $seconds);
			$this->write($data);
		});
	}

	/** An operator stop persists even after a scheduled session has paused. */
	public function requestManualStop(): void {
		$this->locked(true, function () {
			$data = $this->read();
			if ($data === null || !in_array($data['state'], ['running', 'paused'], true)) { return; }
			if (($data['scheduled_reconstruction'] ?? false) === true) {
				$data['manual_stop_requested'] = true;
			} elseif ($data['state'] !== 'running') {
				return;
			}
			$data['stop_requested'] = true;
			$this->write($data);
		});
	}

	public function stop(): void {
		$this->locked(true, function () {
			$data = $this->read();
			if ($data !== null && $data['state'] === 'running') {
				$data['stop_requested'] = true;
				$this->write($data);
			}
		});
	}

	/**
	 * A graph transition interrupts the whole session, never the page's
	 * retry budget. A stale child cannot stop a later supervisor.
	 */
	public function stopForGraph(string $runId): void {
		$this->locked(true, function () use ($runId) {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') { return; }
			$data['stop_requested'] = true;
			$data['desired_workers'] = 0;
			$data['pause_reason'] = 'graph-deferred';
			$this->write($data);
		});
	}

	/** A healthy-but-loaded host drains a reviewed reconstruction safely. */
	public function stopForPressure(string $runId): void {
		$this->locked(true, function () use ($runId) {
			$data = $this->requireRun($runId);
			if (!isset($data['reconstruction_cursor_before'])) {
				throw new RuntimeException('Resource pause requires a full reconstruction');
			}
			if ($data['state'] !== 'running' || $data['stop_requested']) { return; }
			$data['stop_requested'] = true;
			$data['desired_workers'] = 0;
			$data['pause_reason'] = 'resource-pressure';
			$this->write($data);
		});
	}

	/** Only the supervisor calls this after collecting all its children. */
	public function markPaused(string $runId): void {
		$this->locked(true, function () use ($runId) {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running' || !$data['stop_requested'] ||
				(new ParallelBackfillState($data['lanes']))->finished() ||
				(isset($data['reconstruction_cursor_before']) &&
					$this->queue->dailyCursor() !== $data['reconstruction_cursor_before'])) {
				throw new \RuntimeException('Cannot pause an active, failed or completed run');
			}
			$data['state'] = 'paused';
			$data['desired_workers'] = 0;
			$data['pause_reason'] ??= 'stop-requested';
			$data['heartbeat_at'] = time();
			$this->write($data);
		});
	}

	/**
	 * Called only after the real coordinator has confirmed a successful,
	 * final-identity-checked full page. A failed page is never checkpointed.
	 */
	public function completed(string $runId, int $lane, int $pageId, string $status, array $phases): bool {
		return $this->locked(true, function () use ($runId, $lane, $pageId, $status, $phases): bool {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') {
				throw new \RuntimeException('Cannot checkpoint a failed run');
			}
			if (!in_array($status, [
				'complete', 'skipped-nonpublic', 'skipped-cache-policy', 'acknowledged',
				'skipped-out-of-scope', 'discarded-out-of-scope'
			], true)) {
				throw new \InvalidArgumentException('Unsafe parallel completion');
			}
			if (($data['pause_reason'] ?? null) === 'graph-deferred') {
				return false; // Another child already observed a graph transition.
			}
			if ($status === 'skipped-cache-policy' &&
				!CachePreparationCoordinator::hasExplicitNoCachePolicy($phases)) {
				throw new \InvalidArgumentException('No verified non-cacheable page policy');
			}
			if (in_array($status, ['skipped-out-of-scope', 'discarded-out-of-scope'], true) && $phases !== []) {
				throw new \InvalidArgumentException('Out-of-scope pages cannot report cache preparation');
			}
			$state = (new ParallelBackfillState($data['lanes']))->completed($lane, $pageId);
			$data['lanes'] = $state->lanes();
			$key = in_array($status, ['skipped-nonpublic', 'skipped-cache-policy', 'skipped-out-of-scope', 'discarded-out-of-scope'], true) ?
				'skipped' : 'completed';
			$data['metrics'][$key]++;
			if (in_array($status, ['acknowledged', 'discarded-out-of-scope'], true)) {
				$data['metrics']['queue_acknowledged']++;
			}
			$this->recordPhases($data['metrics'], $phases);
			$this->write($data);
			return true;
		});
	}

	/**
	 * A page-level preparation failure may be passed over ONLY when its
	 * current or newer revision is durably queued for later remediation.
	 * The failed page is NOT completed and no HTML cache is declared valid.
	 * Keep all bookkeeping under the same atomic journal checkpoint lock.
	 */
	public function deferred(
		string $runId, int $lane, int $pageId, string $reason,
		CachePreparationQueue $queue, ?callable $recordFailure = null
	): bool {
		return $this->locked(true, function () use ($runId, $lane, $pageId, $reason, $queue, $recordFailure): bool {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') {
				throw new \RuntimeException('Cannot defer a page in a failed run');
			}
			if (($data['pause_reason'] ?? null) === 'graph-deferred') {
				return false;
			}
			$record = $queue->current($pageId);
			if ($record === null || $record['schema'] === 3 || ($record['revisionId'] ?? 0) < 1) {
				throw new \RuntimeException('Cannot advance past an unqueued failed page');
			}
			$data['lanes'] = (new ParallelBackfillState($data['lanes']))
				->completed($lane, $pageId)->lanes();
			$data['metrics']['deferred'] = ($data['metrics']['deferred'] ?? 0) + 1;
			$data['last_deferred'] = [
				'page_id' => $pageId,
				'reason' => preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D', $reason)
					? $reason : 'invalid-outcome',
				'at' => time()
			];
			// Retain the diagnostic before publishing a deferred frontier, but
			// only after the atomic graph-pause check has admitted the update.
			if ($recordFailure !== null) {
				$recordFailure();
			}
			$this->write($data);
			return true;
		});
	}

	/** Successful edit-queue work outside a scan lane does not advance the frontier. */
	public function acknowledgedQueue(string $runId, array $phases = []): void {
		$this->locked(true, function () use ($runId, $phases) {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') {
				throw new \RuntimeException('Cannot update failed run statistics');
			}
			$data['metrics']['queue_acknowledged']++;
			$this->recordPhases($data['metrics'], $phases);
			$this->write($data);
		});
	}

	/** Exhaustion is only legal after the caller has queried the entire lane. */
	public function exhausted(string $runId, int $lane): bool {
		return $this->locked(true, function () use ($runId, $lane): bool {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running') {
				throw new \RuntimeException('Cannot exhaust a lane after failure');
			}
			if (($data['pause_reason'] ?? null) === 'graph-deferred') {
				return false;
			}
			$data['lanes'] = (new ParallelBackfillState($data['lanes']))->exhausted($lane)->lanes();
			$this->write($data);
			return true;
		});
	}

	/**
	 * Use a bounded diagnostic from the last phase when possible, otherwise
	 * retain the safe coordinator state. Composite Minerva statuses contain
	 * delimiters and must never be replaced by an unhelpful generic label.
	 *
	 * @param array<string,mixed> $result
	 */
	public static function safeFailureReason(array $result): string {
		$phases = $result['phases'] ?? null;
		$lastPhase = is_array($phases) && $phases !== [] ?
			$phases[array_key_last($phases)] : null;
		foreach ([$lastPhase, $result['state'] ?? null] as $candidate) {
			if (is_string($candidate) &&
				preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D', $candidate)) {
				return $candidate;
			}
		}
		return 'invalid-outcome';
	}

	public function failed(string $runId, int $lane, int $pageId, string $reason): void {
		$this->locked(true, function () use ($runId, $lane, $pageId, $reason) {
			$data = $this->requireRun($runId);
			if ($data['state'] === 'failed') {
				// Preserve the first failure rather than masking its cause.
				return;
			}
			$data['state'] = 'failed';
			$data['stop_requested'] = true;
			// Never store a response body, URL, title or exception message.
			$data['last_failure'] = [
				'lane' => $lane, 'page_id' => $pageId,
				'reason' => preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/D', $reason)
					? $reason : 'invalid-outcome',
				'at' => time()
			];
			$this->write($data);
		});
	}

	/**
	 * End an explicit trial only after every child has been collected.
	 * The caller still owns the ordinary wiki worker lock. Do not publish
	 * ANY trial frontier to the daily cursor: ordinary scanning will
	 * recheck the same pages under its usual proof and visibility rules.
	 */
	public function markTrialEnded(string $runId): void {
		$lanes = [];
		try {
			foreach ([...range(0, 15), 63] as $lane) {
				$lock = $this->tryLockLane($lane);
				if (!$lock) {
					throw new \RuntimeException('Cannot end a trial while a parallel child owns a lane');
				}
				$lanes[] = $lock;
			}
			$this->locked(true, function () use ($runId) {
				$data = $this->requireRun($runId);
				if (($data['trial'] ?? false) !== true || $data['state'] !== 'running' ||
					!$data['stop_requested'] || $data['last_failure'] !== null ||
					$this->queue->dailyCursor() !== ($data['trial_cursor_before'] ?? $data['start_after'])) {
					throw new \RuntimeException('Cannot end an active, failed or changed trial');
				}
				$data['trial_end_reason'] = (new ParallelBackfillState($data['lanes']))->finished()
					? 'range-exhausted' : ($data['pause_reason'] ?? 'stop-requested');
				$data['state'] = 'trial-ended';
				$data['desired_workers'] = 0;
				$data['trial_ended_at'] = $data['heartbeat_at'] = time();
				$this->write($data);
			});
		} finally {
			foreach ($lanes as $lock) { fclose($lock); }
		}
	}

	/**
	 * The legacy controller calls this after its ordinary cursor reset.
	 * A full reconstruction instead leaves that cursor untouched throughout.
	 * A crash after the last lane is durable is harmless in either mode.
	 */
	public function markComplete(string $runId): void {
		$this->locked(true, function () use ($runId) {
			$data = $this->requireRun($runId);
			if ($data['state'] !== 'running' || ($data['trial'] ?? false)) {
				throw new \RuntimeException('Cannot complete failed backfill or trial');
			}
			if (!(new ParallelBackfillState($data['lanes']))->finished()) {
				throw new \RuntimeException('Cannot complete parallel scan with unfinished lanes');
			}
			if (isset($data['reconstruction_cursor_before']) &&
				(!$data['stop_requested'] ||
					$this->queue->dailyCursor() !== $data['reconstruction_cursor_before'])) {
				throw new \RuntimeException('Cannot complete an uncollected or changed reconstruction');
			}
			$data['state'] = 'complete';
			$data['stop_requested'] = true;
			if (isset($data['reconstruction_cursor_before'])) {
				$data['desired_workers'] = 0;
				$data['heartbeat_at'] = time();
				$data['last_reconstruction'] = self::completedReconstruction($data, $data['heartbeat_at']);
			}
			$this->write($data);
		});
	}

	/**
	 * Account for cache writes separately for Vector, both Minerva variants,
	 * and Reading. Explicit policy exclusions remain skips, never creations.
	 */
	private function recordPhases(array &$metrics, array $phases): void {
		foreach ($phases as $phase => $phaseStatus) {
			if (!in_array($phase, CachePreparationCoordinator::PHASES, true) ||
				!is_string($phaseStatus)) {
				throw new \InvalidArgumentException('Invalid phase outcome');
			}
			$tokens = $phase === 'minerva' ? explode(';', $phaseStatus) : [$phaseStatus];
			foreach ($tokens as $token) {
				$state = str_contains($token, '=') ? substr($token, strpos($token, '=') + 1) : $token;
				$key = in_array($state, ['CREATED', 'MISS', 'created'], true) ? 'created' :
					(in_array($state, ['REUSED', 'HIT', 'HTTP_HIT', 'LOCAL_HIT', 'already-valid'], true) ?
						'reused' : 'skipped');
				$metrics['by_phase'][$phase][$key]++;
				if ($key === 'created') { $metrics['cache_created']++; }
				if ($key === 'reused') { $metrics['cache_reused']++; }
			}
		}
	}

	/** Serialize state updates across all worker processes. */
	private function locked(bool $exclusive, callable $action): mixed {
		if (is_link($this->lockPath)) {
			throw new \RuntimeException('Symlinked parallel state lock');
		}
		$handle = @fopen($this->lockPath, 'c');
		if (!$handle || !@chmod($this->lockPath, 0600) ||
			!@flock($handle, $exclusive ? LOCK_EX : LOCK_SH)) {
			if ($handle) { fclose($handle); }
			throw new \RuntimeException('Cannot lock parallel backfill state');
		}
		try {
			return $action();
		} finally {
			@flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	private function requireRun(string $runId): array {
		$data = $this->read();
		if ($data === null || !preg_match('/\A[a-f0-9]{32}\z/D', $runId) ||
			!hash_equals($data['run_id'], $runId) ||
			!in_array($data['state'], ['running', 'failed'], true)) {
			throw new \RuntimeException('Stale or inactive parallel backfill run');
		}
		return $data;
	}

	private function read(): ?array {
		if (is_link($this->path)) {
			throw new \RuntimeException('Symlinked parallel checkpoint');
		}
		if (!is_file($this->path)) {
			return null;
		}
		clearstatcache(true, $this->path);
		if (filesize($this->path) > 32768) {
			throw new \RuntimeException('Oversized parallel checkpoint');
		}
		$raw = @file_get_contents($this->path);
		$data = $raw === false ? null : json_decode($raw, true);
		if (!is_array($data) || ($data['version'] ?? null) !== 1 ||
			($data['wiki'] ?? null) !== $this->wiki ||
			!is_int($data['start_after'] ?? null) ||
			!is_int($data['high_watermark'] ?? null) ||
			!is_string($data['cache_signature'] ?? null) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $data['cache_signature']) ||
			!is_int($data['heartbeat_at'] ?? null) ||
			!is_string($data['run_id'] ?? null) ||
			!preg_match('/\A[a-f0-9]{32}\z/D', $data['run_id']) ||
			!in_array($data['state'] ?? null, ['running', 'failed', 'complete', 'paused', 'retired', 'trial-ended'], true) ||
			!is_int($data['desired_workers'] ?? null) ||
			!is_bool($data['stop_requested'] ?? null) ||
			!is_int($data['cooldown_until'] ?? null) || $data['cooldown_until'] < 0 ||
			!is_array($data['metrics'] ?? null) ||
			!is_array($data['lanes'] ?? null)) {
			throw new \RuntimeException('Malformed parallel backfill checkpoint');
		}
		$state = new ParallelBackfillState($data['lanes']);
		$trial = $data['trial'] ?? false;
		if ((array_key_exists('trial', $data) && $trial !== true) ||
			($trial && $data['state'] === 'complete') ||
			(array_key_exists('trial_cursor_before', $data) && (!$trial || $data['start_after'] !== 0 ||
				!is_int($data['trial_cursor_before']) || $data['trial_cursor_before'] < 0))) {
			throw new \RuntimeException('Malformed trial checkpoint');
		}
		if (array_key_exists('reconstruction_cursor_before', $data) &&
			($trial || $data['start_after'] !== 0 ||
				!is_int($data['reconstruction_cursor_before']) || $data['reconstruction_cursor_before'] < 0)) {
			throw new \RuntimeException('Malformed full reconstruction checkpoint');
		}
		if (self::historicalScope($data) === self::MAIN_SCOPE &&
			!isset($data['trial_cursor_before']) && !isset($data['reconstruction_cursor_before'])) {
			throw new \RuntimeException('Scoped historical scan requires an independent full sweep');
		}
		if ((array_key_exists('scheduled_reconstruction', $data) &&
				($data['scheduled_reconstruction'] !== true || !isset($data['reconstruction_cursor_before']))) ||
			(array_key_exists('manual_stop_requested', $data) &&
				($data['manual_stop_requested'] !== true || ($data['scheduled_reconstruction'] ?? false) !== true ||
					!$data['stop_requested']))) {
			throw new \RuntimeException('Malformed scheduled reconstruction checkpoint');
		}
		if (array_key_exists('last_reconstruction', $data) &&
			(!self::validReconstructionHistory($data['last_reconstruction']) ||
				($data['state'] === 'complete' && isset($data['reconstruction_cursor_before']) &&
					$data['last_reconstruction'] !== self::completedReconstruction($data, $data['heartbeat_at'])))) {
			throw new \RuntimeException('Malformed reconstruction completion history');
		}
		if ($data['state'] === 'trial-ended') {
			$reason = $data['trial_end_reason'] ?? null;
			if (!$trial || !$data['stop_requested'] || $data['desired_workers'] !== 0 ||
				!array_key_exists('last_failure', $data) || $data['last_failure'] !== null ||
				!is_int($data['trial_ended_at'] ?? null) ||
				$reason !== ($state->finished() ? 'range-exhausted' :
					($data['pause_reason'] ?? 'stop-requested'))) {
				throw new \RuntimeException('Malformed collected trial');
			}
		} elseif (array_key_exists('trial_end_reason', $data) || array_key_exists('trial_ended_at', $data)) {
			throw new \RuntimeException('Unexpected trial end metadata');
		}
		if ($data['start_after'] !== $data['lanes'][0]['start'] ||
			$data['high_watermark'] !== $data['lanes'][array_key_last($data['lanes'])]['end'] ||
			$data['desired_workers'] < 0 || $data['desired_workers'] > count($data['lanes']) ||
			($data['state'] === 'complete' && !$state->finished()) ||
			(isset($data['pause_reason']) && !in_array($data['pause_reason'],
				['graph-deferred', 'stop-requested', 'resource-pressure'], true)) ||
			($data['state'] === 'paused' && (!$data['stop_requested'] || $data['desired_workers'] !== 0 ||
				!isset($data['pause_reason']) || $state->finished())) ||
			($data['state'] === 'retired' && (!$data['stop_requested'] || $data['desired_workers'] !== 0 ||
				!is_string($data['retirement_reference'] ?? null) ||
				!preg_match('/\A[a-f0-9]{64}\z/D', $data['retirement_reference']) ||
				!is_int($data['retired_at'] ?? null)))) {
			throw new \RuntimeException('Inconsistent parallel backfill bounds');
		}
		foreach (['completed', 'skipped', 'queue_acknowledged', 'cache_created', 'cache_reused'] as $key) {
			if (!is_int($data['metrics'][$key] ?? null) || $data['metrics'][$key] < 0) {
				throw new \RuntimeException('Invalid parallel backfill counter');
			}
		}
		foreach (['rate_current', 'rate_average'] as $rateName) {
			if (!is_float($data['metrics'][$rateName] ?? null) ||
				!is_finite($data['metrics'][$rateName]) || $data['metrics'][$rateName] < 0) {
				throw new \RuntimeException('Invalid parallel throughput counter');
			}
		}
		if (!is_array($data['metrics']['by_phase'] ?? null) ||
			array_keys($data['metrics']['by_phase']) !== CachePreparationCoordinator::PHASES) {
			throw new \RuntimeException('Malformed per-cache preparation counters');
		}
		foreach ($data['metrics']['by_phase'] as $counters) {
			if (!is_array($counters) ||
				array_keys($counters) !== ['created', 'reused', 'skipped']) {
				throw new \RuntimeException('Invalid per-cache counter schema');
			}
			foreach ($counters as $value) {
				if (!is_int($value) || $value < 0) {
					throw new \RuntimeException('Invalid per-cache counter value');
				}
			}
		}
		return $data;
	}

	private function write(array $data): void {
		if (is_link($this->path)) {
			throw new \RuntimeException('Symlinked parallel checkpoint');
		}
		$json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
		$temp = @tempnam($this->directory, '.parallel-state-');
		if (!$temp || dirname($temp) !== $this->directory) {
			throw new \RuntimeException('Cannot allocate parallel checkpoint file');
		}
		try {
			$handle = @fopen($temp, 'wb');
			if (!$handle || !@chmod($temp, 0600)) {
				throw new \RuntimeException('Cannot write private parallel checkpoint');
			}
			try {
				if (fwrite($handle, $json) !== strlen($json) ||
					!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
					throw new \RuntimeException('Cannot flush parallel checkpoint');
				}
			} finally {
				fclose($handle);
			}
			if (!@rename($temp, $this->path)) {
				throw new \RuntimeException('Cannot atomically publish parallel checkpoint');
			}
		} finally {
			if (is_file($temp)) { @unlink($temp); }
		}
	}
}
