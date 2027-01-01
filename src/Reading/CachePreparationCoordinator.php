<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Small, testable state machine for one page from the persistent edit queue.
 * It never acknowledges a request unless all three cache operations report
 * safe completion, its generation is unchanged, and a primary-database
 * revision check still matches. An initially obsolete request is separately
 * reconciled under its record lock before any anonymous rendering.
 */
final class CachePreparationCoordinator {
	public const PHASES = ['vector', 'minerva', 'reading'];

	/**
	 * Optional reviewed-graph window factory. A null result defers the page;
	 * a callable checks that the same clean generation remains current.
	 * Legacy consumers without a factory retain their existing behavior.
	 */
	public function __construct(
		private CachePreparationQueue $queue, private ?\Closure $openWindow = null,
		private ?\Closure $excludedPage = null
	) {
	}

	/** Maintenance scope only: never an anonymous replay or publication authorization. */
	public static function isExcludedNamespace(int $namespace): bool {
		// Wikidebates reserves 3200 for Archive (including inert Lua source).
		return in_array($namespace, [NS_FILE, NS_MEDIAWIKI, 3200], true);
	}

	/** Check the exact current revision on PRIMARY, not a title or a replica row. */
	public static function isExcludedPage($primary, int $id, int $revision): bool {
		$row = $primary->selectRow('page', ['page_namespace', 'page_content_model'],
			['page_id' => $id, 'page_latest' => $revision], __METHOD__);
		return $row && self::isExcludedPageRecord($row);
	}

	/** Apply the same maintenance scope to a row already read from PRIMARY. */
	public static function isExcludedPageRecord($row): bool {
		// Flow boards and user CSS/JS are not reviewed article HTML.
		// Use the PRIMARY content model, never a filename or a generic BYPASS.
		return self::isExcludedNamespace((int)$row->page_namespace) ||
			$row->page_content_model === 'flow-board' ||
			((int)$row->page_namespace === NS_USER &&
				in_array($row->page_content_model, ['css', 'javascript'], true));
	}

	/**
	 * A standalone Reading sweep may advance past a missing source only
	 * after the ordinary reviewed renderers confirm explicit no-cache policy.
	 * The caller supplies a fresh graph/public revision guard at each boundary.
	 * Never interpret a missing source, a generic BYPASS or a failed child as policy.
	 */
	public static function confirmReadingNoCache(callable $current, callable $prepare): bool {
		if (!$current()) { return false; }
		$vector = $prepare('vector');
		if (!$current() || ($vector['ok'] ?? null) !== true ||
			($vector['status'] ?? null) !== 'SKIPPED_CACHE_POLICY') {
			return false;
		}
		$mobile = $prepare('minerva');
		return $current() && ($mobile['ok'] ?? null) === true &&
			self::hasExplicitNoCachePolicy(['vector' => $vector['status'], 'minerva' => $mobile['status'] ?? null]);
	}

	private function excluded(int $id, int $revision): bool {
		return $this->excludedPage !== null && ($this->excludedPage)($id, $revision) === true;
	}

	private function openWindow(): ?\Closure {
		return $this->openWindow === null ? static fn(): bool => true : ($this->openWindow)();
	}

	/**
	 * Explicit parser cache policy: the native Vector renderer has not
	 * written HTML and each requested Minerva variant was refused because
	 * ParserOutput's cache expiry is zero (__NOCACHE__ is one cause).
	 *
	 * This is intentionally stricter than any BYPASS: it must never silently
	 * reclassify a storage failure, a stale page, or an access-control error.
	 * It detects the real parser outcome instead of searching raw wikitext.
	 *
	 * @param array<string,string> $phases
	 */
	public static function hasExplicitNoCachePolicy(array $phases): bool {
		if (!in_array($phases['vector'] ?? null,
			['SKIPPED_NONCONTENT', 'SKIPPED_CACHE_POLICY'], true)) {
			return false;
		}
		$mobile = $phases['minerva'] ?? null;
		if (!is_string($mobile) || $mobile === '') {
			return false;
		}
		if ($mobile !== 'BYPASS-parser-expiry') {
			$seen = [];
			foreach (explode(';', $mobile) as $device) {
				if (!preg_match('/\A(android|iphone)=BYPASS-parser-expiry\z/D', $device, $match) ||
					isset($seen[$match[1]])) {
					return false;
				}
				$seen[$match[1]] = true;
			}
			if ($seen === []) { return false; }
		}
		// A fragment actually published on a previous phase would make a
		// blanket "no cache was created" assertion unsafe.
		return !isset($phases['reading']) ||
			$phases['reading'] === 'skipped-cache-policy';
	}

	/**
	 * A confirmed no-cache render has produced no anonymous HTML to publish.
	 * After a concurrent page_touched change, allow the scan to skip it only
	 * if two fresh PRIMARY reads still find the same nonredirect revision and
	 * the anonymous visibility guard still accepts the page. A newer revision
	 * must not inherit a previous revision's cache-policy exclusion.
	 *
	 * @param array<string,mixed> $result
	 * @param callable(int):?array{revisionId:int,isRedirect:bool} $pageSnapshot
	 * @param callable(int):?string $publicIdentity
	 */
	public static function canCheckpointNoCacheRace(
		array $result, callable $pageSnapshot, callable $publicIdentity
	): bool {
		if (!self::isExplicitNoCacheRace($result) ||
			!is_int($result['pageId'] ?? null) || $result['pageId'] < 1) {
			return false;
		}
		$id = $result['pageId'];
		$revision = $result['revisionId'];
		$before = $pageSnapshot($id);
		$public = $publicIdentity($id);
		$after = $pageSnapshot($id);
		return is_array($before) && is_array($after) &&
			($before['revisionId'] ?? null) === $revision &&
			($after['revisionId'] ?? null) === $revision &&
			($before['isRedirect'] ?? null) === false &&
			($after['isRedirect'] ?? null) === false &&
			is_string($public) && $public !== '';
	}

	/** @param array<string,mixed> $result */
	public static function isExplicitNoCacheRace(array $result): bool {
		return in_array($result['state'] ?? null, [
			'retry-page-changed', 'public-identity-changed'
		], true) &&
			is_int($result['revisionId'] ?? null) &&
			($result['revisionId'] ?? 0) > 0 &&
			is_array($result['phases'] ?? null) &&
			self::hasExplicitNoCachePolicy($result['phases']);
	}

	/**
	 * @param array{schema:int,pageId:int,revisionId:int,generation?:string,ready?:bool} $record
	 * @param callable(int):?int $latestRevision Read current page_latest from PRIMARY.
	 * @param callable(string,int):array{ok:bool,status:string} $prepare Run one phase.
	 * @param callable(int):?string|null $publicIdentity PRIMARY/ACL fingerprint, null if unsafe.
	 * @return array<string,mixed>
	 */
	public function process(
		array $record, callable $latestRevision, callable $prepare, ?callable $publicIdentity = null
	): array {
		$pageId = $record['pageId'] ?? 0;
		$revision = $record['revisionId'] ?? 0;
		if (!is_int($pageId) || $pageId < 1 || !is_int($revision) || $revision < 1 ||
			!in_array($record['schema'] ?? null, [1, 2, 3], true) ||
			($record['schema'] >= 2 && (!is_string($record['generation'] ?? null) ||
				!preg_match('/\A[a-f0-9]{32}\z/D', $record['generation']))) ||
			($record['schema'] === 3 && !is_bool($record['ready'] ?? null))) {
			throw new \InvalidArgumentException('Invalid pending page revision');
		}
		$report = ['pageId' => $pageId, 'revisionId' => $revision, 'state' => 'pending',
			'phases' => []];
		try {
			if ($record['schema'] === 3) {
				$report['state'] = 'retired-semantic-record';
				return $report;
			}
			$current = $this->matchingRequest($record);
			if ($current === null) {
				$report['state'] = 'superseded';
				return $report;
			}
			if ($latestRevision($pageId) !== $revision) {
				$report['state'] = $this->queue->reconcileRevision(
					$pageId, $revision, $record['generation'] ?? null, $latestRevision
				);
				return $report;
			}
			if ($this->excluded($pageId, $revision)) {
				// Recheck the namespace/revision inside the generation lock. A
				// move into scope or a newer request must retain pending work.
				$report['state'] = $this->queue->acknowledge(
					$pageId, $revision, $record['generation'] ?? null,
					fn(): bool => $this->excluded($pageId, $revision)
				) ? 'discarded-out-of-scope' : 'superseded';
				return $report;
			}
			$baselineIdentity = $publicIdentity !== null ? $publicIdentity($pageId) : null;
			if ($publicIdentity !== null && (!is_string($baselineIdentity) ||
				$baselineIdentity === '')) {
				$report['state'] = 'unsafe-for-anonymous-cache';
				return $report;
			}
			$window = $this->openWindow();
			if ($window === null) {
				$report['state'] = 'graph-deferred';
				return $report;
			}
			if (CachePreparationQueue::retryDeferred($current)) {
				$report['state'] = 'retry-cooldown';
				return $report;
			}
			foreach (self::PHASES as $phase) {
				if (!$window()) {
					$report['state'] = 'graph-deferred';
					return $report;
				}
				// A new edit can be recorded while a previous renderer runs.
				if (!$this->requestMatches($record) ||
					!$this->revisionMatches($pageId, $revision, $latestRevision)) {
					$report['state'] = 'revision-changed-or-deleted';
					return $report;
				}
				if ($publicIdentity !== null) {
					$currentIdentity = $publicIdentity($pageId);
					if (!is_string($currentIdentity) || $currentIdentity === '') {
						$report['state'] = 'unsafe-for-anonymous-cache';
						return $report;
					}
					if (!hash_equals($baselineIdentity, $currentIdentity)) {
						$report['state'] = 'public-identity-changed';
						return $report;
					}
				}
				if ($phase === 'reading' && self::hasExplicitNoCachePolicy($report['phases'])) {
					// A zero-expiry parser response cannot supply a durable
					// Reading fragment either. Do not render it just to retry.
					$report['phases']['reading'] = 'skipped-cache-policy';
					continue;
				}
				$outcome = $prepare($phase, $pageId);
				if (!is_array($outcome) || !is_bool($outcome['ok'] ?? null) ||
					!is_string($outcome['status'] ?? null)) {
					throw new \RuntimeException('Malformed cache preparation outcome');
				}
				$report['phases'][$phase] = $outcome['status'];
				// A temporary graph outage or generation change is not a
				// page error, even if a child returned a cache-policy veto.
				if (!$window()) {
					$report['state'] = 'graph-deferred';
					return $report;
				}
				if (!$outcome['ok']) {
					$report['state'] = 'retry';
					// Only explicitly allowlisted page-local refusal codes are
					// delayed by the queue, for every phase. This never acknowledges
					// the request or bypasses the page's admission checks.
					$this->queue->deferRetry($record, $outcome['status']);
					return $report;
				}
				if (!$this->revisionMatches($pageId, $revision, $latestRevision)) {
					$report['state'] = 'revision-changed-or-deleted';
					return $report;
				}
				if ($publicIdentity !== null) {
					$currentIdentity = $publicIdentity($pageId);
					if (!is_string($currentIdentity) || $currentIdentity === '') {
						$report['state'] = 'unsafe-for-anonymous-cache';
						return $report;
					}
					if (!hash_equals($baselineIdentity, $currentIdentity)) {
						$report['state'] = 'public-identity-changed';
						return $report;
					}
				}
			}
			if (!$this->requestMatches($record) ||
				!$this->revisionMatches($pageId, $revision, $latestRevision)) {
				$report['state'] = 'revision-changed-or-deleted';
				return $report;
			}
			if ($publicIdentity !== null) {
				$currentIdentity = $publicIdentity($pageId);
				if (!is_string($currentIdentity) || $currentIdentity === '') {
					$report['state'] = 'unsafe-for-anonymous-cache';
					return $report;
				}
				if (!hash_equals($baselineIdentity, $currentIdentity)) {
					$report['state'] = 'public-identity-changed';
					return $report;
				}
			}
			if (!$window()) {
				$report['state'] = 'graph-deferred';
				return $report;
			}
			// A successful render is acknowledged only here, with both revision- and
			// generation-safe under the per-page exclusive lock.
			$report['state'] = $this->queue->acknowledge($pageId, $revision, $record['generation'] ?? null) ?
				'acknowledged' : 'superseded';
		} catch (\Throwable $e) {
			// The record stays queued. Do not log exceptions or response bodies
			// containing potentially private HTTP/DB data.
			$report['state'] = 'retry';
			$report['errorType'] = get_class($e);
		}
		return $report;
	}



	/**
	 * Prepare a page discovered by the background cursor rather than the edit queue.
	 * The cursor advances only after a stable primary revision and public identity
	 * have been checked before and after every cache operation.
	 *
	 * @param callable(int):?int $latestRevision
	 * @param callable(string,int):array{ok:bool,status:string} $prepare
	 * @param callable(int):?string $publicIdentity
	 * @param callable(int,int,string):bool|null $matchesPublicIdentity Fresh combined PRIMARY guard.
	 * @return array<string,mixed>
	 */
	public function processUnqueued(
		int $pageId, int $revision, callable $latestRevision, callable $prepare,
		callable $publicIdentity, ?callable $matchesPublicIdentity = null
	): array {
		if ($pageId < 1 || $revision < 1) {
			throw new \InvalidArgumentException('Invalid page or revision for cache sweep');
		}
		$report = ['pageId' => $pageId, 'revisionId' => $revision,
			'state' => 'pending', 'phases' => []];
		try {
			if ($this->excluded($pageId, $revision)) {
				$report['state'] = $this->excluded($pageId, $revision)
					? 'skipped-out-of-scope' : 'retry-page-changed';
				return $report;
			}
			$baselineIdentity = $publicIdentity($pageId);
			if ($baselineIdentity === null) {
				// Permanently ineligible pages must not trap a resumable cursor.
				$report['state'] = 'skipped-nonpublic';
				return $report;
			}
			if (!is_string($baselineIdentity) || $baselineIdentity === '') {
				throw new \RuntimeException('Unexpected public page identity');
			}
			// Keep every boundary. The combined reader is optional for
			// callers of the legacy API, and is never used by process()
			// because direct edits need independent revision reconciliation.
			$matches = static fn(): bool => $matchesPublicIdentity === null
				? $latestRevision($pageId) === $revision && $publicIdentity($pageId) === $baselineIdentity
				: $matchesPublicIdentity($pageId, $revision, $baselineIdentity) === true;
			$window = $this->openWindow();
			if ($window === null) {
				$report['state'] = 'graph-deferred';
				return $report;
			}
			// The daily scan may encounter an edit already deferred by the
			// direct worker. A stable current request stays queued, not complete.
			$queued = $this->queue->current($pageId);
			if ($queued !== null && $queued['revisionId'] === $revision &&
				CachePreparationQueue::retryDeferred($queued)) {
				$report['state'] = !$window() ? 'graph-deferred' :
					($matches() ? 'retry-cooldown' : 'retry-page-changed');
				return $report;
			}
			foreach (self::PHASES as $phase) {
				if (!$window()) {
					$report['state'] = 'graph-deferred';
					return $report;
				}
				if (!$matches()) {
					$report['state'] = 'retry-page-changed';
					return $report;
				}
				if ($phase === 'reading' && self::hasExplicitNoCachePolicy($report['phases'])) {
					// A zero-expiry parser response cannot supply a durable
					// Reading fragment either. Do not render it just to retry.
					$report['phases']['reading'] = 'skipped-cache-policy';
					continue;
				}
				$outcome = $prepare($phase, $pageId);
				if (!is_array($outcome) || !is_bool($outcome['ok'] ?? null) ||
					!is_string($outcome['status'] ?? null)) {
					throw new \RuntimeException('Malformed cache preparation outcome');
				}
				$report['phases'][$phase] = $outcome['status'];
				// A temporary graph outage or generation change is not a
				// page error, even if a child returned a cache-policy veto.
				if (!$window()) {
					$report['state'] = 'graph-deferred';
					return $report;
				}
				if (!$outcome['ok']) {
					$report['state'] = 'retry';
					// A due request sampled before the scan is still eligible for
					// the same bounded delay as a direct queue attempt. Never mark
					// a newly enqueued or restored generation on its behalf.
					if ($queued !== null && $queued['schema'] === 2 &&
						$queued['revisionId'] === $revision && $matches()) {
						$this->queue->deferRetry($queued, $outcome['status']);
					}
					return $report;
				}
				if (!$matches()) {
					$report['state'] = 'retry-page-changed';
					return $report;
				}
			}
			// The Reading no-op must pass the same final identity checks as
			// the real renderer before a normal no-cache skip is checkpointed.
			if (!$matches()) {
				$report['state'] = 'retry-page-changed';
				return $report;
			}
			if (!$window()) {
				$report['state'] = 'graph-deferred';
				return $report;
			}
			$report['state'] = self::hasExplicitNoCachePolicy($report['phases']) ?
				'skipped-cache-policy' : 'complete';
		} catch (\Throwable $e) {
			$report['state'] = 'retry';
			$report['errorType'] = get_class($e);
		}
		return $report;
	}

	/**
	 * A replaced request may have a different generation even at the same
	 * revision. This check must be repeated before each phase and after the
	 * last render; acknowledge() performs its own locked final comparison.
	 */
	private function requestMatches(array $record): bool {
		return $this->matchingRequest($record) !== null;
	}

	private function matchingRequest(array $record): ?array {
		$current = $this->queue->current($record['pageId']);
		if (!$current || $current['revisionId'] !== $record['revisionId'] ||
			$current['schema'] !== $record['schema']) {
			return null;
		}
		if ($record['schema'] === 1) {
			return !isset($record['generation']) ? $current : null;
		}
		return $current['schema'] === 2 && hash_equals($current['generation'], $record['generation'])
			? $current : null;
	}

	/**
	 * An edit arriving without a successful PageSaveComplete callback must not
	 * lose its pending work. In that case advance the record to the actual
	 * primary-database revision and leave it for a subsequent worker pass.
	 */
	private function revisionMatches(int $pageId, int $expected, callable $latestRevision): bool {
		$actual = $latestRevision($pageId);
		if (!is_int($actual) || $actual < 1) { return false; }
		if ($actual > $expected) {
			$this->queue->enqueue($pageId, $actual);
		}
		return $actual === $expected;
	}
}
