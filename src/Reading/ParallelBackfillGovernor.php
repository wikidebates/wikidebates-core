<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Additive increase, rapid decrease for an explicitly requested initial fill.
 * Resource sampling is performed by the supervisor, never by queue hooks.
 * A zero permit count temporarily pauses all new pages while in-flight pages
 * finish their identity-checked cache operations.
 */
final class ParallelBackfillGovernor {
	private int $permitted;
	private int $healthyTicks = 0;

	public function __construct(
		private int $maximum,
		private float $maximumLoad,
		private int $minimumAvailableMb,
		private int $maximumResponseMs,
		private int $maximumDatabaseMs = 500
	) {
		if ($maximum < 1 || $maximum > 16 || $maximumLoad <= 0 ||
			$minimumAvailableMb < 128 || $maximumResponseMs < 200 ||
			$maximumDatabaseMs < 50) {
			throw new \InvalidArgumentException('Invalid parallel backfill resource limits');
		}
		$this->permitted = min(2, $maximum);
	}

	/**
	 * @param float|null $load 1-minute Linux load average.
	 * @param int|null $availableMb MemAvailable from /proc/meminfo.
	 * @param int|null $responseCode HTTP status, null means unavailable.
	 * @param int|null $responseMs End-to-end public site response duration.
	 * @param int|null $databaseMs Time of one indexed PRIMARY query.
	 */
	public function sample(
		?float $load, ?int $availableMb, ?int $responseCode, ?int $responseMs,
		?array $fpm = null, bool $fpmRequired = false,
		?int $databaseMs = null, bool $databaseRequired = false,
		bool $cpuEnvelopeHealthy = true
	): int {
		$unavailable = $load === null || $availableMb === null ||
			$responseCode === null || $responseMs === null;
		// Health must be the requested anonymous HTML page itself: a redirect
		// to login or a CDN challenge is not proof of public availability.
		$publicProblem = $responseCode !== 200 || $responseMs === null ||
			$responseMs > $this->maximumResponseMs;
		// A configured status endpoint becomes a mandatory signal, while sites
		// without one still rely on the public response-time safeguard.
		$fpmUnhealthy = $fpmRequired && ($fpm === null ||
			!is_int($fpm['listen_queue'] ?? null) ||
			!is_int($fpm['active'] ?? null) ||
			!is_int($fpm['idle'] ?? null) ||
			$fpm['listen_queue'] > 0);
		$databaseUnhealthy = $databaseRequired &&
			($databaseMs === null || $databaseMs > $this->maximumDatabaseMs);
		$hardPressure = !$cpuEnvelopeHealthy || $unavailable || $publicProblem || $fpmUnhealthy ||
			$databaseUnhealthy || $availableMb < $this->minimumAvailableMb ||
			$load > $this->maximumLoad * 1.2;
		$softPressure = $load > $this->maximumLoad;
		if ($hardPressure) {
			$this->permitted = 0;
			$this->healthyTicks = 0;
		} elseif ($softPressure) {
			// A previous hard pause cannot recover while load is still high.
			$this->permitted = $this->permitted === 0 ? 0 : max(1, intdiv($this->permitted, 2));
			$this->healthyTicks = 0;
		} else {
			$this->healthyTicks++;
			if ($this->healthyTicks >= 3) {
				$this->permitted = min($this->maximum, max(1, $this->permitted + 1));
				$this->healthyTicks = 0;
			}
		}
		return $this->permitted;
	}

	/**
	 * A measured host load above the configured ceiling with otherwise
	 * healthy probes is a scheduling pause, not evidence of a broken cache.
	 * Unknown probes, public errors and other resource failures stay fatal.
	 */
	public function recoverableLoadPressure(
		?float $load, ?int $availableMb, ?int $responseCode, ?int $responseMs,
		?array $fpm, bool $fpmRequired, ?int $databaseMs, bool $cpuEnvelopeHealthy
	): bool {
		return $this->permitted === 0 && $cpuEnvelopeHealthy &&
			$load !== null && is_finite($load) && $load > $this->maximumLoad &&
			$availableMb !== null && $availableMb >= $this->minimumAvailableMb &&
			$responseCode === 200 && $responseMs !== null && $responseMs >= 0 &&
			$responseMs <= $this->maximumResponseMs &&
			$databaseMs !== null && $databaseMs >= 0 && $databaseMs <= $this->maximumDatabaseMs &&
			(!$fpmRequired || ($fpm !== null && ($fpm['listen_queue'] ?? null) === 0 &&
				is_int($fpm['active'] ?? null) && is_int($fpm['idle'] ?? null)));
	}

	/**
	 * Reviewed operating envelopes. Massive operation is explicit and limited
	 * to a bounded trial or a durable full reconstruction.
	 * The CPU headroom is a ceiling, not a promise of CPU isolation.
	 */
	public static function validateReviewedLimits(
		string $regime, bool $trial, int $lanes, int $active,
		float $load, int $memory, int $httpMs, int $sqlMs, ?int $cpuCapacity, bool $reconstruction = false
	): void {
		if ($lanes < 2 || $lanes > 16 || $active < 2 || $active > $lanes ||
			!is_finite($load) || $load <= 0 || $memory < 2048 ||
			$httpMs < 200 || $httpMs > 2500 || $sqlMs < 50 || $sqlMs > 500) {
			throw new \InvalidArgumentException('Invalid reviewed lane, permit or resource limits.');
		}
		if ($regime === 'maintenance') {
			if ($active > 3 || $load > 4) {
				throw new \InvalidArgumentException('Reviewed maintenance requires 2-3 permits and load <= 4.');
			}
			return;
		}
		// Reserve two logical CPUs for other services and one preparation
		// permit for the other wiki's ordinary coordinator.
		if ($regime !== 'massive' || $trial === $reconstruction || !self::massiveCpuEnvelopeValid($active, $load, $cpuCapacity)) {
			throw new \InvalidArgumentException('Massive trial or full reconstruction requires two CPUs of headroom, one peer-wiki permit and an explicit conservative load ceiling.');
		}
	}

	/**
	 * Use the same CPU envelope at admission and every runtime resource
	 * sample. A quota or affinity change cannot silently enlarge the
	 * approved load or concurrency relative to the available CPUs.
	 */
	public static function massiveCpuEnvelopeValid(int $active, float $load, ?int $cpuCapacity): bool {
		return $active >= 2 && $active <= 16 && is_finite($load) && $load > 0 &&
			$cpuCapacity !== null && $cpuCapacity >= 5 &&
			$active <= $cpuCapacity - 3 &&
			$load <= min((float)($cpuCapacity - 2), (float)max(4, $active));
	}

	/** Count the kernel's allowed logical CPU list; reject malformed ranges. */
	public static function affinityCapacity(string $status): ?int {
		if (!preg_match('/^Cpus_allowed_list:\s*([0-9,-]+)\s*$/m', $status, $match)) {
			return null;
		}
		$count = 0;
		$previous = -1;
		foreach (explode(',', $match[1]) as $range) {
			if (!preg_match('/\A([0-9]{1,6})(?:-([0-9]{1,6}))?\z/D', $range, $parts)) {
				return null;
			}
			$first = (int)$parts[1];
			$last = isset($parts[2]) ? (int)$parts[2] : $first;
			if ($first <= $previous || $last < $first) {
				return null;
			}
			$count += $last - $first + 1;
			$previous = $last;
		}
		return $count > 0 ? $count : null;
	}

	/**
	 * The effective whole-CPU budget is the smallest affinity or ancestor
	 * cgroup-v2 quota. No quota observation, malformed input or sub-CPU
	 * allocation is not evidence that a massive run can safely start.
	 *
	 * @param string[] $quotaRecords cpu.max contents from observed ancestors
	 */
	public static function effectiveCpuCapacity(int $affinity, array $quotaRecords): ?int {
		if ($affinity < 1 || !$quotaRecords) {
			return null;
		}
		$capacity = $affinity;
		foreach ($quotaRecords as $record) {
			if (!is_string($record) || !preg_match('/\A(max|[1-9][0-9]{0,11})[ \t]+([1-9][0-9]{0,11})\z/D',
				trim($record), $parts)) {
				return null;
			}
			if ($parts[1] !== 'max') {
				$capacity = min($capacity, intdiv((int)$parts[1], (int)$parts[2]));
			}
		}
		return $capacity > 0 ? $capacity : null;
	}

	/** Read only Linux affinity and cgroup-v2 CPU limits; never log paths. */
	public static function observedLinuxCpuCapacity(): ?int {
		$status = @file_get_contents('/proc/self/status');
		$cgroup = @file_get_contents('/proc/self/cgroup');
		$root = realpath('/sys/fs/cgroup');
		if (!is_string($status) || !is_string($cgroup) || $root !== '/sys/fs/cgroup' ||
			!preg_match('~^0::(/[^\r\n]*)$~m', $cgroup, $match) ||
			($affinity = self::affinityCapacity($status)) === null) {
			return null;
		}
		$group = realpath($root . rtrim($match[1], '/'));
		if ($group === false || !is_dir($group) ||
			($group !== $root && !str_starts_with($group, $root . '/'))) {
			return null;
		}
		$quotas = [];
		while (true) {
			$file = $group . '/cpu.max';
			if (is_file($file)) {
				$value = @file_get_contents($file, false, null, 0, 256);
				if (!is_string($value)) {
					return null;
				}
				$quotas[] = $value;
			} elseif ($group !== $root) {
				return null;
			}
			if ($group === $root) {
				break;
			}
			$group = dirname($group);
		}
		return self::effectiveCpuCapacity($affinity, $quotas);
	}

	public function permitted(): int {
		return $this->permitted;
	}
}
