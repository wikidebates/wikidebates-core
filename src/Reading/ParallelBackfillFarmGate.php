<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Opt-in farm-wide admission, using only private stable lock inodes.
 * Both wikis must use the same reviewed directory. The owner file is an
 * ephemeral session witness, not a cursor or a durable completion claim.
 */
final class ParallelBackfillFarmGate {
	public const CONFIG = 'WikidebatesCachePreparationFarmDirectory';
	private const WIKIS = ['enwikidebates', 'frwikidebates'];

	public static function fromConfig(mixed $directory, string $wiki): ?self {
		if ($directory === false) {
			return null;
		}
		if (!is_string($directory)) {
			throw new \InvalidArgumentException('Invalid common farm preparation directory.');
		}
		return new self($directory, $wiki);
	}

	public function __construct(private string $directory, private string $wiki) {
		$real = realpath($directory);
		$info = $real === false ? false : @lstat($real);
		if ($directory === '' || $directory[0] !== '/' || $real !== rtrim($directory, '/') ||
			!in_array($wiki, self::WIKIS, true) || !$info ||
			($info['mode'] & 0170777) !== 0040700 || !is_writable($real)) {
			throw new \RuntimeException('Farm preparation directory must be canonical, private and existing.');
		}
		foreach ([defined('MW_INSTALL_PATH') ? MW_INSTALL_PATH : '', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
			$web = $root === '' ? false : realpath($root);
			if ($web !== false && ($real === $web || str_starts_with($real, rtrim($web, '/') . '/'))) {
				throw new \RuntimeException('Farm preparation gate cannot be inside a web root.');
			}
		}
		$this->directory = $real;
	}

	/** Read-only identity of the common private workspace, never its path. */
	public function identity(): string {
		clearstatcache(true, $this->directory);
		$info = @lstat($this->directory);
		if (!$info || ($info['mode'] & 0170777) !== 0040700 ||
			realpath($this->directory) !== $this->directory || !is_writable($this->directory)) {
			throw new \RuntimeException('Farm preparation workspace changed.');
		}
		return hash('sha256', $info['dev'] . ':' . $info['ino']);
	}

	/** @return resource */
	private function open(string $name, bool $inheritGuard = false) {
		$path = $this->directory . '/cache-farm-' . $name . '.lock';
		clearstatcache(true, $path);
		if (is_link($path)) {
			throw new \RuntimeException('Unsafe farm preparation lock.');
		}
		$previous = umask(0077);
		try {
			// Never pass a supervisor's owner or peer locks across exec.
			// Actual preparation guards deliberately survive exec into
			// renderer subprocesses, including a renderer orphaned by PHP.
			$handle = @fopen($path, $inheritGuard ? 'c+b' : 'c+be');
		} finally {
			umask($previous);
		}
		if (!$handle) {
			throw new \RuntimeException('Cannot open farm preparation lock.');
		}
		clearstatcache(true, $path);
		$actual = fstat($handle);
		$named = @lstat($path);
		$owner = @fileowner($this->directory);
		if (!$actual || !$named || $owner === false || $actual['uid'] !== $owner ||
			($actual['mode'] & 0170777) !== 0100600 || $actual['nlink'] !== 1 ||
			$named['dev'] !== $actual['dev'] || $named['ino'] !== $actual['ino'] ||
			$named['mode'] !== $actual['mode'] || $named['uid'] !== $actual['uid'] ||
			$named['nlink'] !== 1) {
			fclose($handle);
			throw new \RuntimeException('Unsafe farm preparation lock inode.');
		}
		return $handle;
	}

	/** @return resource|false */
	private function lock(string $name, int $mode, bool $inheritGuard = false) {
		$handle = $this->open($name, $inheritGuard);
		$busy = 0;
		if (!flock($handle, $mode | LOCK_NB, $busy)) {
			fclose($handle);
			if (!$busy) {
				throw new \RuntimeException('Farm preparation lock failed.');
			}
			return false;
		}
		return $handle;
	}

	/**
	 * Start only after both wiki guards are free, including orphan children.
	 * Nonblocking acquisition avoids deadlocks and never waits on visitor I/O.
	 *
	 * @return array<string,resource>|null
	 */
	public function trySupervisor(): ?array {
		$lease = [];
		$owner = $this->lock('owner', LOCK_EX);
		if ($owner === false) {
			return null;
		}
		$lease['owner'] = $owner;
		$success = false;
		try {
			// An interrupted owner may leave a stale session witness on disk.
			// Clear it before admitting a new journal or any children.
			if (!ftruncate($owner, 0) || !fflush($owner)) {
				throw new \RuntimeException('Cannot clear stale farm supervisor witness.');
			}
			foreach (self::WIKIS as $wiki) {
				$guard = $this->lock($wiki, LOCK_EX);
				if ($guard === false) {
					return null;
				}
				$lease[$wiki] = $guard;
			}
			$success = true;
			return $lease;
		} finally {
			if (!$success) { self::release($lease); }
		}
	}

	private function witness(string $session): string {
		if (!preg_match('/\A[a-f0-9]{32}\z/D', $session)) {
			throw new \InvalidArgumentException('Invalid farm preparation session.');
		}
		return $this->wiki . ':' . $session . "\n";
	}

	/**
	 * Called after activation of the durable journal, before spawning any
	 * child. Keep the owner lock and own shared guard, release only the peer.
	 */
	public function publishSupervisor(array &$lease, string $session): void {
		$witness = $this->witness($session);
		$owner = $lease['owner'] ?? null;
		$own = $lease[$this->wiki] ?? null;
		if (!is_resource($owner) || !is_resource($own) || count($lease) !== 3 ||
			!ftruncate($owner, 0) || !rewind($owner) ||
			fwrite($owner, $witness) !== strlen($witness) || !fflush($owner) ||
			!flock($own, LOCK_SH | LOCK_NB)) {
			throw new \RuntimeException('Cannot publish farm preparation supervisor.');
		}
		foreach (self::WIKIS as $wiki) {
			if ($wiki !== $this->wiki) {
				fclose($lease[$wiki]);
				unset($lease[$wiki]);
			}
		}
	}

	/**
	 * Independently opened guard survives the supervisor's death. A stale
	 * owner file alone cannot authorize a worker; a live exclusive lock and
	 * exact wiki/session witness are both required.
	 *
	 * @return resource|false
	 */
	public function tryWorker(string $session) {
		$expected = $this->witness($session);
		$guard = $this->lock($this->wiki, LOCK_SH, true);
		if ($guard === false) {
			return false;
		}
		$admitted = false;
		try {
			$owner = $this->open('owner');
			try {
				$busy = 0;
				if (flock($owner, LOCK_SH | LOCK_NB, $busy)) {
					return false;
				}
				if (!$busy) {
					throw new \RuntimeException('Cannot inspect farm supervisor liveness.');
				}
				$actual = fread($owner, 128);
				$admitted = $actual === $expected;
				return $admitted ? $guard : false;
			} finally {
				fclose($owner);
			}
		} finally {
			if (!$admitted) { fclose($guard); }
		}
	}

	/** @return resource|false */
	public function tryDaily() {
		return $this->lock($this->wiki, LOCK_EX, true);
	}

	public static function release(array $lease): void {
		// Owner last, after all guards that this supervisor still owns.
		foreach (array_reverse($lease) as $handle) {
			if (is_resource($handle)) { fclose($handle); }
		}
	}
}
