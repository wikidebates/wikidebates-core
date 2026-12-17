<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Bounded, private memory for scheduling advice, separate from the work
 * journal. A recommendation is never an execution or cache admission permit.
 * Caller holds the existing shared deployment lock; no renderer is invoked.
 */
final class ParallelBackfillRegimeObservations {
	private const MAX_BYTES = 65536;
	private const INTERVAL = 60;
	private string $directory;

	public function __construct(CachePreparationQueue $queue, private string $wiki) {
		if (!in_array($wiki, ['frwikidebates', 'enwikidebates'], true)) {
			throw new \InvalidArgumentException('Unsupported regime observation wiki');
		}
		$this->directory = $queue->parallelDirectory();
	}

	private static function fallback(string $reason): array {
		return ['regime' => 'maintenance', 'reason' => $reason, 'execution_authorized' => false];
	}

	private function safeFile(array|false $info): bool {
		return $info !== false && ($info['mode'] & 0170777) === 0100600 &&
			$info['uid'] === @fileowner($this->directory) && $info['nlink'] === 1;
	}

	/** @return resource|false */
	private function tryLock() {
		$path = $this->directory . '/regime-observations.lock';
		clearstatcache(true, $path);
		$existing = @lstat($path);
		if ($existing !== false && !$this->safeFile($existing)) {
			throw new \RuntimeException('Unsafe regime observation lock');
		}
		$mask = umask(0077);
		try {
			$handle = @fopen($path, 'c+be');
		} finally {
			umask($mask);
		}
		if (!$handle) { throw new \RuntimeException('Cannot open regime observation lock'); }
		clearstatcache(true, $path);
		$actual = fstat($handle);
		$named = @lstat($path);
		if (!$this->safeFile($actual) || !$this->safeFile($named) ||
			$actual['dev'] !== $named['dev'] || $actual['ino'] !== $named['ino']) {
			fclose($handle);
			throw new \RuntimeException('Unsafe regime observation lock inode');
		}
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	private function emptyState(): array {
		return ['schema' => 2, 'wiki' => $this->wiki, 'regime' => 'maintenance',
			'last_attempt' => 0, 'observations' => [], 'recovery' => null];
	}

	private function read(): array {
		$path = $this->directory . '/regime-observations.json';
		clearstatcache(true, $path);
		$info = @lstat($path);
		if ($info === false) { return $this->emptyState(); }
		if (!$this->safeFile($info)) {
			throw new \RuntimeException('Unsafe regime observation state');
		}
		if ($info['size'] > self::MAX_BYTES) { return $this->emptyState(); }
		$raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
		if (!is_string($raw)) { throw new \RuntimeException('Cannot read regime observation state'); }
		$state = json_decode($raw, true, 16);
		if (!is_array($state) ||
			!in_array($state['schema'] ?? null, [1, 2], true) ||
			count($state) !== ($state['schema'] === 1 ? 5 : 6) ||
			($state['schema'] === 2 && (!array_key_exists('recovery', $state) ||
				($state['recovery'] !== null && !ParallelBackfillReconstructionPolicy::validRecovery($state['recovery'])))) ||
			($state['wiki'] ?? null) !== $this->wiki ||
			!in_array($state['regime'] ?? null, ['maintenance', 'massive'], true) ||
			!is_int($state['last_attempt'] ?? null) || $state['last_attempt'] < 0 ||
			!is_array($state['observations'] ?? null) || !array_is_list($state['observations']) ||
			count($state['observations']) > 2) {
			return $this->emptyState();
		}
		if ($state['schema'] === 1) {
			$state['schema'] = 2;
			$state['recovery'] = null;
		}
		return $state;
	}

	private function write(array $state): void {
		$raw = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		if (strlen($raw) > self::MAX_BYTES) {
			throw new \RuntimeException('Regime observations exceed their bound');
		}
		$temp = @tempnam($this->directory, '.regime-');
		if ($temp === false || dirname($temp) !== $this->directory) {
			if (is_string($temp)) { @unlink($temp); }
			throw new \RuntimeException('Cannot allocate private regime observation state');
		}
		try {
			if (!@chmod($temp, 0600) || file_put_contents($temp, $raw) !== strlen($raw) ||
				!@rename($temp, $this->directory . '/regime-observations.json')) {
				throw new \RuntimeException('Cannot publish regime observation state');
			}
		} finally {
			if (is_file($temp)) { @unlink($temp); }
		}
	}

	/**
	 * Re-evaluate persisted local evidence, without collecting/rendering or
	 * publishing advice. The caller holds the supervisor and wiki guards,
	 * supplies the actual checkpoint, and rechecks the context afterward.
	 */
	public function schedule(?array $checkpoint, string $cacheSignature, ?array $context,
		array $health, int $now): array {
		$lock = $this->tryLock();
		if ($lock === false) { return ['action' => 'wait', 'reason' => 'observation-lock-busy']; }
		try {
			$state = $this->read();
			$rows = $state['observations'];
			foreach ($rows as $row) {
				if (!is_array($row) || !ParallelBackfillRegimePolicy::acceptsObservation($row, $context, $now) ||
					$row['finished_at'] > $state['last_attempt'] || $state['last_attempt'] > $now) {
					$rows = [];
					break;
				}
			}
			return ParallelBackfillReconstructionPolicy::plan($checkpoint, $cacheSignature, $context,
				$rows, $health, $now, $state['recovery']);
		} finally {
			fclose($lock);
		}
	}

	/**
	 * At most one collection per minute, across processes. Collect only
	 * through the trusted local callback, never from stdin or a report.
	 * A failed attempt breaks the evidence chain. A new wiki or release
	 * signature invalidates earlier observations and hysteresis. Clean epochs
	 * may advance between samples; each new sample still pins its own context.
	 */
	public function refresh(callable $context, callable $collect, callable $health, callable $clock,
		?callable $scheduleContext = null): array {
		$lock = $this->tryLock();
		if ($lock === false) {
			return self::fallback('observation-lock-busy') + ['collection' => 'busy', 'retained' => 0,
				'schedule' => ['action' => 'wait', 'reason' => 'observation-lock-busy']];
		}
		try {
			$state = $this->read();
			$now = $clock();
			$current = $context();
			if ($now < 1 || $state['last_attempt'] > $now) { $state = $this->emptyState(); }
			$rows = $state['observations'];
			foreach ($rows as $row) {
				if (!is_array($row) || !ParallelBackfillRegimePolicy::acceptsObservation($row, $current, $now) ||
					$row['finished_at'] > $state['last_attempt']) {
					$rows = [];
					break;
				}
			}
			if ($rows === []) { $state['regime'] = 'maintenance'; }
			if ($current === null) {
				$rows = [];
				$collection = 'context-unavailable';
			} elseif ($state['last_attempt'] > 0 && $now - $state['last_attempt'] < self::INTERVAL) {
				$collection = 'not-due';
			} else {
				// Store the attempt before potentially expensive sampling.
				// A crash cannot cause immediate repeated sampling or reuse
				// old evidence as though this attempted sample had succeeded.
				$state['last_attempt'] = $now;
				$this->write(array_replace($state, ['regime' => 'maintenance', 'observations' => []]));
				$row = $collect($current);
				$now = $clock();
				$state['last_attempt'] = $now;
				if (is_array($row) && ($row['context'] ?? null) === $current &&
					ParallelBackfillRegimePolicy::acceptsObservation($row, $current, $now) &&
					$row['started_at'] >= ($rows === [] ? 0 : $rows[count($rows) - 1]['finished_at'] + self::INTERVAL) &&
					!in_array($row['seed'], array_column($rows, 'seed'), true)) {
					$rows = array_slice([...$rows, $row], -2);
					$collection = 'observed';
				} else {
					$rows = [];
					$collection = 'observation-unavailable';
				}
			}
			$resources = $health($current);
			$now = $clock();
			if ($current !== $context()) {
				$current = null;
				$rows = [];
				$collection = 'context-changed';
			}
			$decision = ParallelBackfillRegimePolicy::recommend($state['regime'], $current, $rows, $resources, $now);
			// A stale/invalid pair or pressure must never preserve a massive
			// recommendation. Retain the newest valid sample if appropriate.
			if ($current === null || $rows === [] || $collection === 'observation-unavailable') {
				$rows = [];
			}
			$state['regime'] = $decision['regime'];
			$state['observations'] = $rows;
			$schedule = ['action' => 'wait', 'reason' => 'schedule-context-unavailable'];
			if ($scheduleContext !== null) {
				try {
					$inputs = $scheduleContext();
					if (is_array($inputs) && is_string($inputs['cache_signature'] ?? null) &&
						array_key_exists('checkpoint', $inputs)) {
						$state['recovery'] = ParallelBackfillReconstructionPolicy::recovery(
							$state['recovery'], $inputs['checkpoint'], $inputs['cache_signature'],
							$current, $rows, $resources, $now);
						$schedule = ParallelBackfillReconstructionPolicy::plan(
							$inputs['checkpoint'], $inputs['cache_signature'], $current,
							$rows, $resources, $now, $state['recovery']);
					}
				} catch (\Throwable $error) {
					$schedule = ['action' => 'wait', 'reason' => 'schedule-context-unavailable'];
				}
			}
			$this->write($state);
			return $decision + ['collection' => $collection, 'retained' => count($rows),
				'schedule' => $schedule];
		} finally {
			fclose($lock);
		}
	}
}
