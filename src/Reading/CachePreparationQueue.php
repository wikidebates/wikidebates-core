<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * An opt-in, filesystem-backed queue of pages needing cache preparation.
 *
 * A fresh random generation identifies each new direct-edit request. A worker must acknowledge
 * both revision AND generation under the per-page lock; late events cannot be
 * lost while HTML is rendered. No jobs or cache files are touched here.
 */
final class CachePreparationQueue {
	private const RETRY_COOLDOWN_SECONDS = 900;
	private const RETRY_COOLDOWN_REASONS = [
		'BYPASS-parser-revision', 'BYPASS-parser-proof-missing', 'BYPASS-mobile-profile',
		'BYPASS-parser-deadline-elapsed', 'BYPASS-parser-proof-blocked', 'BYPASS-retained-file',
		'RETRY_REVIEWED_PARSER_PROOF', 'RETRY_REVIEWED_PARSER_BLOCKED',
		'RETRY_REVIEWED_PARSER_EXPIRY', 'RETRY_REVIEWED_PARSER_DEADLINE',
		'RETRY_REVIEWED_BYPASS', 'RETRY_REVIEWED_RETAINED_FILE', 'RETRY_REVIEWED_PROFILE',
		'deferred-reviewed-html'
	];

	private string $root;

	public function __construct(string $directory, string $wikiId) {
		if ($directory === '' || $directory[0] !== '/' || $wikiId === '') {
			throw new \InvalidArgumentException('An absolute private directory and wiki ID are required');
		}
		$real = realpath($directory);
		if ($real === false || is_link($directory) || !is_dir($real) || !is_writable($real) ||
			(fileperms($real) & 0077) !== 0) {
			throw new \RuntimeException('Preparation queue root must exist and be private');
		}
		foreach ([defined('MW_INSTALL_PATH') ? MW_INSTALL_PATH : '', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $webRoot) {
			$webRoot = $webRoot === '' ? false : realpath($webRoot);
			if ($webRoot && ($real === $webRoot || str_starts_with($real . '/', rtrim($webRoot, '/') . '/'))) {
				throw new \RuntimeException('Preparation queue cannot be inside a web root');
			}
		}
		$this->root = rtrim($real, '/') . '/' . hash('sha256', $wikiId);
	}

	private function ensureDirectory(): void {
		if (!is_dir($this->root) && !@mkdir($this->root, 0700) && !is_dir($this->root)) {
			throw new \RuntimeException('Cannot create wiki preparation queue directory');
		}
		if (is_link($this->root) || (fileperms($this->root) & 0077) !== 0) {
			throw new \RuntimeException('Preparation queue directory is not private');
		}
		$locks = $this->root . '/locks';
		if (!is_dir($locks) && !@mkdir($locks, 0700) && !is_dir($locks)) {
			throw new \RuntimeException('Cannot create durable queue lock directory');
		}
		if (is_link($locks) || (fileperms($locks) & 0077) !== 0) {
			throw new \RuntimeException('Preparation queue locks are not private');
		}
	}


	/**
	 * Publish an empty, private wakeup hint AFTER a real editorial commit.
	 * The preparation journal can change while caches are drained; these
	 * worker operations must not spend the graph observer's probe budget.
	 * The file has no page identity or authority to read/repair the graph.
	 */
	public function signalGraphMutation(): void {
		$this->ensureDirectory();
		$directory = $this->root . '/locks';
		$path = $directory . '/graph-mutation-hint';
		clearstatcache(true, $this->root);
		clearstatcache(true, $directory);
		clearstatcache(true, $path);
		foreach ([$this->root, $directory] as $private) {
			$info = @lstat($private);
			if (!$info || ($info['mode'] & 0170777) !== 0040700) {
				throw new \RuntimeException('Graph mutation hint directory is not private');
			}
		}
		$existing = @lstat($path);
		if ($existing && (($existing['mode'] & 0170777) !== 0100600 ||
			$existing['uid'] !== @fileowner($directory) || $existing['nlink'] !== 1 ||
			$existing['size'] !== 0)) {
			throw new \RuntimeException('Invalid existing graph mutation hint');
		}
		// Atomic replacement, even for multiple commits in the same second.
		// A temporary file stays in locks/, outside the record enumeration.
		$temp = @tempnam($directory, '.graph-mutation-');
		if ($temp === false || dirname($temp) !== $directory) {
			if (is_string($temp)) { @unlink($temp); }
			throw new \RuntimeException('Cannot allocate graph mutation hint');
		}
		try {
			if (!@chmod($temp, 0600) || !@rename($temp, $path)) {
				throw new \RuntimeException('Cannot publish graph mutation hint');
			}
		} finally {
			if (is_file($temp)) { @unlink($temp); }
		}
	}

	/**
	 * Read-only liveness hint for the optional native graph observer.
	 * The lock is in the existing locks subdirectory, not the queue's
	 * record directory. It grants no authority to read or repair a graph.
	 * A missing, idle or unsafe lock means no bounded move-response wait.
	 */
	public function graphWakeupObserverActive(): bool {
		$directory = $this->root . '/locks';
		$path = $directory . '/graph-wakeup-active.lock';
		clearstatcache(true, $this->root);
		clearstatcache(true, $directory);
		clearstatcache(true, $path);
		foreach ([$this->root, $directory] as $private) {
			$info = @lstat($private);
			if (!$info || ($info['mode'] & 0170777) !== 0040700) {
				return false;
			}
		}
		$info = @lstat($path);
		if (!$info || ($info['mode'] & 0170777) !== 0100600 ||
			$info['nlink'] !== 1 || $info['uid'] !== @fileowner($directory)) {
			return false;
		}
		$handle = @fopen($path, 'rb');
		if (!$handle) {
			return false;
		}
		try {
			$opened = fstat($handle);
			if (!$opened || $opened['dev'] !== $info['dev'] || $opened['ino'] !== $info['ino'] ||
				$opened['mode'] !== $info['mode'] || $opened['uid'] !== $info['uid'] ||
				$opened['nlink'] !== 1) {
				return false;
			}
			$wouldBlock = 0;
			if (@flock($handle, LOCK_SH | LOCK_NB, $wouldBlock)) {
				flock($handle, LOCK_UN);
				return false;
			}
			return $wouldBlock === 1;
		} finally {
			fclose($handle);
		}
	}

	/**
	 * Only one active coordinated worker per wiki. This lock is independent
	 * of page locks and is never removed while a process may still hold it.
	 * @return resource|false
	 */
	public function tryLockWorker() {
		$this->ensureDirectory();
		$path = $this->root . '/locks/preparation-worker.lock';
		if (is_link($path)) { throw new \RuntimeException('Refusing a symlinked worker lock'); }
		$handle = @fopen($path, 'c');
		if (!$handle || !@chmod($path, 0600)) {
			if ($handle) { fclose($handle); }
			throw new \RuntimeException('Cannot open a private preparation worker lock');
		}
		if (!@flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	private function checkId(int $id): void {
		if ($id < 1) {
			throw new \InvalidArgumentException('Expected a positive page or revision ID');
		}
	}

	private function recordPath(int $pageId): string {
		return $this->root . '/' . $pageId . '.json';
	}

	private function lock(int $pageId, int $mode) {
		$this->ensureDirectory();
		$path = $this->root . '/locks/' . $pageId . '.lock';
		if (is_link($path)) {
			throw new \RuntimeException('Refusing a symlinked queue lock');
		}
		$handle = @fopen($path, 'c');
		if (!$handle || !@chmod($path, 0600) || !@flock($handle, $mode)) {
			if ($handle) { fclose($handle); }
			throw new \RuntimeException('Cannot lock preparation queue record');
		}
		return $handle;
	}

	/** Called only while holding the corresponding page lock. */
	private function readRecord(int $pageId): ?array {
		$path = $this->recordPath($pageId);
		if (is_link($path)) { throw new \RuntimeException('Refusing a symlinked preparation record'); }
		if (!is_file($path)) { return null; }
		clearstatcache(true, $path);
		if (filesize($path) > 4096) { throw new \RuntimeException('Preparation record is too large'); }
		$data = @file_get_contents($path);
		if ($data === false) { throw new \RuntimeException('Cannot read preparation record'); }
		$record = json_decode($data, true);
		$schema = $record['schema'] ?? null;
		if (!is_array($record) || !in_array($schema, [1, 2, 3], true) ||
			($record['pageId'] ?? null) !== $pageId ||
			!is_int($record['revisionId'] ?? null) || $record['revisionId'] < 1 ||
			!is_int($record['queuedAt'] ?? null) || $record['queuedAt'] < 0 ||
			($schema === 1 && array_key_exists('generation', $record)) ||
			($schema === 2 && (!is_string($record['generation'] ?? null) ||
				!preg_match('/\A[a-f0-9]{32}\z/D', $record['generation']))) ||
			($schema === 3 && (!is_string($record['generation'] ?? null) ||
				!preg_match('/\A[a-f0-9]{32}\z/D', $record['generation']) ||
				!is_string($record['touchAfter'] ?? null) ||
				!preg_match('/\A[0-9]{14}\z/D', $record['touchAfter']) ||
				!is_bool($record['ready'] ?? null)))) {
			throw new \RuntimeException('Invalid preparation record');
		}
		if (array_key_exists('retryAt', $record) || array_key_exists('retryReason', $record)) {
			if ($schema !== 2 || !is_int($record['retryAt'] ?? null) || $record['retryAt'] < 1 ||
				!in_array($record['retryReason'] ?? null, self::RETRY_COOLDOWN_REASONS, true)) {
				throw new \RuntimeException('Invalid preparation retry marker');
			}
		}
		return $record;
	}

	/**
	 * A refusal marker is only a bounded scheduling hint, never a successful
	 * preparation or a cache admission decision. Clock rollback cannot
	 * turn a past failure into an indefinitely deferred request.
	 */
	public static function retryDeferred(array $record, ?int $now = null): bool {
		$now ??= time();
		$at = $record['retryAt'] ?? null;
		return ($record['schema'] ?? null) === 2 && is_int($at) && $at > 0 &&
			in_array($record['retryReason'] ?? null, self::RETRY_COOLDOWN_REASONS, true) &&
			$now >= $at && $now - $at < self::RETRY_COOLDOWN_SECONDS;
	}

	/**
	 * Persist a delay for only the exact attempted direct-edit generation.
	 * No legacy record or concurrently restored/edited page inherits it.
	 * Duplicate reports during the delay do not move its deadline.
	 */
	public function deferRetry(array $attempted, string $reason, ?int $now = null): bool {
		if (($attempted['schema'] ?? null) !== 2 ||
			!in_array($reason, self::RETRY_COOLDOWN_REASONS, true)) {
			return false;
		}
		$id = $attempted['pageId'];
		$revision = $attempted['revisionId'];
		$generation = $attempted['generation'];
		$this->checkId($id);
		$this->checkId($revision);
		$now ??= time();
		if ($now < 1) { throw new \InvalidArgumentException('Invalid retry time'); }
		$lock = $this->lock($id, LOCK_EX);
		try {
			$current = $this->readRecord($id);
			if (!self::matchesDirectRecord($current, $revision, $generation)) { return false; }
			if (!self::retryDeferred($current, $now)) {
				$current['retryAt'] = $now;
				$current['retryReason'] = $reason;
				$this->writeRecord($id, $current);
			}
			return true;
		} finally { fclose($lock); }
	}

	/**
	 * Enqueue the latest known edit without allowing a late older hook to
	 * overwrite a newer revision. Returns false for duplicate or stale events.
	 */
	public function enqueue(int $pageId, int $revisionId): bool {
		return $this->enqueueRecord($pageId, $revisionId, null);
	}

	/**
	 * A scan that just rendered an unqueued revision may create an already
	 * cooling request. Never apply its failure to an existing generation,
	 * a newer revision or a non-page-local outcome.
	 */
	public function enqueueAfterScanFailure(int $pageId, int $revisionId, array $result): bool {
		$phases = $result['phases'] ?? null;
		$reason = is_array($phases) && $phases !== [] ? $phases[array_key_last($phases)] : null;
		$retryReason = ($result['state'] ?? null) === 'retry' &&
			($result['pageId'] ?? null) === $pageId &&
			($result['revisionId'] ?? null) === $revisionId &&
			!isset($result['errorType']) &&
			in_array($reason, self::RETRY_COOLDOWN_REASONS, true) ? $reason : null;
		return $this->enqueueRecord($pageId, $revisionId, $retryReason);
	}

	private function enqueueRecord(int $pageId, int $revisionId, ?string $retryReason): bool {
		$this->checkId($pageId);
		$this->checkId($revisionId);
		$lock = $this->lock($pageId, LOCK_EX);
		try {
			$current = $this->readRecord($pageId);
			if ($current && $current['revisionId'] >= $revisionId) { return false; }
			// A pending older revision may have been replaced by an editorial
			// event while the scan ran. Its successor must remain immediately due.
			$this->publishRecord($pageId, $revisionId, $current === null ? $retryReason : null);
			return true;
		} finally { fclose($lock); }
	}


	/** Called with the corresponding page's exclusive lock held. */
	private function publishRecord(int $pageId, int $revisionId, ?string $retryReason = null): void {
		$now = time();
		$record = [
			'schema' => 2, 'pageId' => $pageId, 'revisionId' => $revisionId,
			'generation' => bin2hex(random_bytes(16)), 'queuedAt' => $now
		];
		if ($retryReason !== null) {
			$record['retryAt'] = $now;
			$record['retryReason'] = $retryReason;
		}
		$this->writeRecord($pageId, $record);
	}

	/** Atomic replacement of a private queue record. */
	private function writeRecord(int $pageId, array $record): void {
		$encoded = json_encode($record, JSON_THROW_ON_ERROR);
		$temp = @tempnam($this->root, '.queue-');
		if (!$temp || dirname($temp) !== $this->root) {
			throw new \RuntimeException('Cannot allocate a private temporary queue record');
		}
		try {
			if (!@chmod($temp, 0600) ||
				@file_put_contents($temp, $encoded) !== strlen($encoded) ||
				!@rename($temp, $this->recordPath($pageId))) {
				throw new \RuntimeException('Cannot publish preparation queue record');
			}
		} finally {
			if (is_file($temp)) { @unlink($temp); }
		}
	}

	/** @return array{schema:int,pageId:int,revisionId:int,queuedAt:int,generation?:string,touchAfter?:string,ready?:bool}|null */
	public function current(int $pageId): ?array {
		$this->checkId($pageId);
		if (!is_dir($this->root)) { return null; }
		$lock = $this->lock($pageId, LOCK_SH);
		try { return $this->readRecord($pageId); }
		finally { fclose($lock); }
	}

	/** A restore may reuse a page ID and an older or identical revision. */
	public function recordRestoredPage(int $pageId, callable $latestRevision): bool {
		$this->checkId($pageId);
		$lock = $this->lock($pageId, LOCK_EX);
		try {
			// Validate the existing file; a restore must not conceal corruption.
			$this->readRecord($pageId);
			$actual = $latestRevision($pageId);
			if (!is_int($actual) || $actual < 1) { return false; }
			$this->publishRecord($pageId, $actual);
			return true;
		} finally { fclose($lock); }
	}

	/**
	 * Recheck an initially mismatching revision against PRIMARY under the
	 * record lock. A missing row is not a successful cache preparation.
	 * A restored older revision also needs a fresh generation.
	 *
	 * @param callable(int):?int $latestRevision Null means no page row, not a DB error.
	 */
	public function reconcileRevision(
		int $pageId, int $expectedRevision, ?string $expectedGeneration, callable $latestRevision
	): string {
		$this->checkId($pageId);
		$this->checkId($expectedRevision);
		if (!is_dir($this->root)) { return 'superseded'; }
		$lock = $this->lock($pageId, LOCK_EX);
		try {
			if (!self::matchesDirectRecord($this->readRecord($pageId), $expectedRevision, $expectedGeneration)) {
				return 'superseded';
			}
			$actual = $latestRevision($pageId);
			if ($actual === null) {
				$this->removeRecord($pageId);
				return 'discarded-deleted';
			}
			if (is_int($actual) && $actual > 0 && $actual !== $expectedRevision) {
				$this->publishRecord($pageId, $actual);
			}
			return 'revision-changed-or-deleted';
		} finally { fclose($lock); }
	}

	private static function matchesDirectRecord(?array $current, int $revision, ?string $generation): bool {
		return $current !== null && $current['revisionId'] === $revision &&
			(($current['schema'] === 1 && $generation === null) ||
				($current['schema'] === 2 && hash_equals($current['generation'], $generation ?? '')));
	}

	/** Called only under the exclusive lock for this record. */
	private function removeRecord(int $pageId): void {
		if (!@unlink($this->recordPath($pageId))) {
			throw new \RuntimeException('Cannot remove preparation queue record');
		}
	}

	/**
	 * Remove only the exact direct-edit request the worker prepared.
	 * Schema 1 remains acknowledgeable without a generation; retired schema 3
	 * is inspectable but never acknowledged by current workers.
	 */
	public function acknowledge(
		int $pageId, int $preparedRevisionId, ?string $expectedGeneration = null,
		?callable $stillEligible = null
	): bool {
		$this->checkId($pageId);
		$this->checkId($preparedRevisionId);
		if (!is_dir($this->root)) { return false; }
		$lock = $this->lock($pageId, LOCK_EX);
		try {
			if (!self::matchesDirectRecord($this->readRecord($pageId), $preparedRevisionId, $expectedGeneration) ||
				($stillEligible !== null && $stillEligible() !== true)) {
				return false;
			}
			$this->removeRecord($pageId);
			return true;
		} finally { fclose($lock); }
	}

	/**
	 * A separate one-time Vector view migration cursor. It never changes the
	 * daily scan cursor, direct edit queue, or parallel backfill journal.
	 *
	 * @return array{version:int,high_watermark:int,after:int,created_at:int,state:string}|null
	 */
	public function vectorRebuildCheckpoint(): ?array {
		$path = $this->root . '/vector-rebuild-checkpoint.json';
		if (is_link($path)) { throw new \RuntimeException('Symlinked Vector rebuild checkpoint'); }
		if (!is_file($path)) { return null; }
		clearstatcache(true, $path);
		if (filesize($path) > 512) {
			throw new \RuntimeException('Oversized Vector rebuild checkpoint');
		}
		$raw = @file_get_contents($path);
		$data = $raw === false ? null : json_decode($raw, true);
		if (!is_array($data) || !self::validVectorRebuildCheckpoint($data)) {
			throw new \RuntimeException('Malformed Vector rebuild checkpoint');
		}
		return $data;
	}

	/** Called only with tryLockWorker() held; atomic and separate from other cursors. */
	public function saveVectorRebuildCheckpoint(array $data): void {
		if (!self::validVectorRebuildCheckpoint($data)) {
			throw new \InvalidArgumentException('Invalid Vector rebuild checkpoint');
		}
		$this->ensureDirectory();
		$path = $this->root . '/vector-rebuild-checkpoint.json';
		if (is_link($path)) { throw new \RuntimeException('Symlinked Vector rebuild checkpoint'); }
		$temp = @tempnam($this->root, '.vector-rebuild-');
		if ($temp === false || dirname($temp) !== $this->root) {
			throw new \RuntimeException('Cannot allocate private Vector checkpoint');
		}
		try {
			$json = json_encode($data, JSON_THROW_ON_ERROR) . "\n";
			if (!@chmod($temp, 0600) ||
				@file_put_contents($temp, $json) !== strlen($json) ||
				!@rename($temp, $path)) {
				throw new \RuntimeException('Cannot persist Vector checkpoint');
			}
		} finally {
			if (is_file($temp)) { @unlink($temp); }
		}
	}

	private static function validVectorRebuildCheckpoint(array $data): bool {
		return ($data['version'] ?? null) === 1 &&
			is_int($data['high_watermark'] ?? null) && $data['high_watermark'] > 0 &&
			is_int($data['after'] ?? null) && $data['after'] >= 0 &&
			$data['after'] <= $data['high_watermark'] &&
			is_int($data['created_at'] ?? null) && $data['created_at'] > 0 &&
			in_array($data['state'] ?? null, ['running', 'complete'], true) &&
			($data['state'] !== 'complete' ||
				$data['after'] === $data['high_watermark']);
	}

	/**
	 * The daily sweep cursor lives inside this wiki's private queue directory.
	 * Missing cursor means the first cycle; malformed state must fail closed.
	 */
	public function dailyCursor(): int {
		$path = $this->root . '/daily-cursor.json';
		if (is_link($path)) { throw new \RuntimeException('Symlinked daily cursor'); }
		if (!is_file($path)) { return 0; }
		clearstatcache(true, $path);
		if (filesize($path) > 512) { throw new \RuntimeException('Oversized daily cursor'); }
		$raw = @file_get_contents($path);
		$data = $raw === false ? null : json_decode($raw, true);
		if (!is_array($data) || ($data['version'] ?? null) !== 1 ||
			!is_int($data['after'] ?? null) || $data['after'] < 0) {
			throw new \RuntimeException('Malformed daily cursor');
		}
		return $data['after'];
	}

	/** Call only under tryLockWorker(); atomic replacement survives interruption. */
	public function saveDailyCursor(int $after): void {
		if ($after < 0) { throw new \InvalidArgumentException('Invalid daily cursor'); }
		$this->ensureDirectory();
		$path = $this->root . '/daily-cursor.json';
		if (is_link($path)) { throw new \RuntimeException('Symlinked daily cursor'); }
		$temp = @tempnam($this->root, '.daily-cursor-');
		if ($temp === false || dirname($temp) !== $this->root) {
			throw new \RuntimeException('Cannot allocate daily cursor');
		}
		try {
			$json = json_encode(['version' => 1, 'after' => $after], JSON_THROW_ON_ERROR) . "\n";
			if (!@chmod($temp, 0600) ||
				@file_put_contents($temp, $json) !== strlen($json) ||
				!@rename($temp, $path)) {
				throw new \RuntimeException('Cannot persist daily cursor');
			}
		} finally {
			if (is_file($temp)) { @unlink($temp); }
		}
	}

	/**
	 * Count all persisted journal entries without keeping page IDs in memory.
	 * Each record is read under its existing lock, not as a global snapshot.
	 * No entry is changed or acknowledged; concurrent changes may affect counts.
	 */
	public function summary(): array {
		$counts = [
			'total' => 0, 'schema_1' => 0, 'schema_2' => 0,
			'legacy_ready' => 0, 'legacy_blocked' => 0, 'disappeared' => 0
		];
		if (!file_exists($this->root) && !is_link($this->root)) { return $counts; }
		if (is_link($this->root) || !is_dir($this->root) ||
			(fileperms($this->root) & 0077) !== 0) {
			throw new \RuntimeException('Preparation queue directory is not private');
		}
		foreach (new \FilesystemIterator($this->root, \FilesystemIterator::SKIP_DOTS) as $file) {
			if (!preg_match('/\A([0-9]+)\.json\z/D', $file->getFilename(), $match)) {
				continue;
			}
			$pageId = (int)$match[1];
			if ($pageId < 1 || (string)$pageId !== $match[1] || $file->isLink()) {
				throw new \RuntimeException('Invalid preparation record path');
			}
			$record = $this->current($pageId);
			if ($record === null) {
				// A worker may have acknowledged the record since enumeration.
				// Existing non-regular paths must not be reported as absent.
				clearstatcache(true, $this->recordPath($pageId));
				if (file_exists($this->recordPath($pageId)) || is_link($this->recordPath($pageId))) {
					throw new \RuntimeException('Invalid preparation record path');
				}
				$counts['disappeared']++;
				continue;
			}
			$key = match ($record['schema']) {
				1 => 'schema_1',
				2 => 'schema_2',
				3 => $record['ready'] ? 'legacy_ready' : 'legacy_blocked'
			};
			$counts[$key]++;
			$counts['total']++;
		}
		return $counts;
	}

	/**
	 * Bounded, unordered snapshot. Completed items are removed by acknowledge,
	 * so an interrupted worker needs no fragile numeric offset or global cursor.
	 * The worker must recheck the current page revision before acknowledging.
	 *
	 * @return array<int,array{schema:int,pageId:int,revisionId:int,queuedAt:int,generation?:string,touchAfter?:string,ready?:bool}>
	 */
	public function pending(int $limit = 1000, bool $directEditsOnly = false, bool $dueOnly = false): array {
		if ($limit < 1 || $limit > 10000) {
			throw new \InvalidArgumentException('Preparation queue batch must contain 1 to 10000 pages');
		}
		if (!is_dir($this->root)) { return []; }
		$batch = [];
		// The filesystem iteration order is not a scheduling policy. Keep a
		// bounded heap of the oldest eligible requests: an expired retry goes
		// behind work that has waited longer than its last render attempt.
		$now = time();
		$due = $dueOnly ? new \SplPriorityQueue() : null;
		foreach (new \FilesystemIterator($this->root, \FilesystemIterator::SKIP_DOTS) as $file) {
			if (!$file->isFile() || $file->isLink() ||
				!preg_match('/\A([1-9][0-9]*)\.json\z/D', $file->getFilename(), $match)) {
				continue;
			}
			$pageId = (int)$match[1];
			if ((string)$pageId !== $match[1]) { continue; }
			$record = $this->current($pageId);
			// Legacy schema-3 entries came from indirect SMW changes. Keep
			// them inspectable, but never prepare them in the direct-edit worker.
			if ($record !== null && (!$directEditsOnly || $record['schema'] !== 3) &&
				(!$dueOnly || !self::retryDeferred($record, $now))) {
				if ($due !== null) {
					$last = min($now, max($record['queuedAt'], $record['retryAt'] ?? 0));
					$due->insert($record, [$last, $pageId]);
					if ($due->count() > $limit) { $due->extract(); }
				} else {
					$batch[] = $record;
				}
			}
			if (!$dueOnly && count($batch) >= $limit) { break; }
		}
		if ($due !== null) {
			while (!$due->isEmpty()) { $batch[] = $due->extract(); }
			$batch = array_reverse($batch);
		}
		return $batch;
	}

	/**
	 * Serialize expensive preparation for one page across queue and sweep
	 * workers. Separate from the short per-record lock so edits/invalidation
	 * hooks never wait for an HTML render.
	 *
	 * @return resource
	 */
	public function lockBuildPage(int $pageId) {
		$this->checkId($pageId);
		$this->ensureDirectory();
		$path = $this->root . '/locks/build-' . $pageId . '.lock';
		if (is_link($path)) {
			throw new \RuntimeException('Symlinked page preparation lock');
		}
		$handle = @fopen($path, 'c');
		if (!$handle || !@chmod($path, 0600) || !@flock($handle, LOCK_EX)) {
			if ($handle) { fclose($handle); }
			throw new \RuntimeException('Cannot lock page cache preparation');
		}
		return $handle;
	}

	/**
	 * Dedicated private workspace for resumable parallel backfill state.
	 * This does not change the existing queue or the daily scan cursor.
	 */
	public function parallelDirectory(): string {
		$this->ensureDirectory();
		$path = $this->root . '/parallel';
		if (is_link($path) || (file_exists($path) && !is_dir($path))) {
			throw new \RuntimeException('Invalid parallel backfill workspace');
		}
		if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
			throw new \RuntimeException('Cannot create parallel backfill workspace');
		}
		if ((fileperms($path) & 0077) !== 0) {
			throw new \RuntimeException('Parallel backfill workspace is not private');
		}
		return $path;
	}

}
