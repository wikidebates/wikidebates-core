<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Bounded, ephemeral telemetry for a collected trial session.
 * The durable journal remains the authority. Never use these aggregates
 * to grant permits, acknowledge edits, advance a cursor or establish HITs.
 */
final class ParallelBackfillTrialMeasurements {
	public const TYPE = 'wikidebates-trial-page-v1';
	private const PREFIX = '{"type":"' . self::TYPE . '"';
	private const MAX_EVENTS = 200000;
	private const MAX_LINE = 16384;
	private const COUNTERS = ['completed', 'skipped', 'deferred', 'queue_acknowledged'];
	private const PREPARED = 1;
	private const HISTORICAL = 2;
	private const QUEUE = 4;
	private array $counts = ['completed' => 0, 'skipped' => 0, 'deferred' => 0, 'queue_acknowledged' => 0];
	private array $pages = [];
	private array $buffers = [];
	private array $last = [];
	private ?string $problem = null;
	private int $events = 0;

	public function __construct(private array $lanes) {
		foreach ($lanes as $lane => $range) {
			$this->last[$lane] = $range['after'];
		}
	}

	/**
	 * Consume stdout only, independently per child, because pipe reads may
	 * split or combine records. Return ordinary diagnostics unmodified.
	 * Measurement events never need to leave this private supervisor.
	 */
	public function consume(string $worker, string $chunk): string {
		$data = ($this->buffers[$worker] ?? '') . $chunk;
		unset($this->buffers[$worker]);
		$lines = explode("\n", $data);
		$tail = array_pop($lines);
		$out = '';
		foreach ($lines as $line) {
			if (str_starts_with($line, self::PREFIX)) {
				$this->record($worker, $line);
			} else {
				$out .= $line . "\n";
			}
		}
		if ($tail !== '') {
			if (strlen($tail) > self::MAX_LINE) {
				$this->problem ??= 'oversized-worker-output';
				// Preserve diagnostics rather than buffering without bound.
				if (!str_starts_with($tail, self::PREFIX)) { $out .= $tail; }
			} else {
				$this->buffers[$worker] = $tail;
			}
		}
		return $out;
	}

	public function workerExited(string $worker): string {
		$tail = $this->buffers[$worker] ?? '';
		unset($this->buffers[$worker]);
		if ($tail !== '' && (str_starts_with($tail, self::PREFIX) || str_starts_with(self::PREFIX, $tail))) {
			$this->problem ??= 'incomplete-page-event';
			return '';
		}
		return $tail;
	}

	private function record(string $worker, string $line): void {
		if ($this->problem !== null) { return; }
		if (strlen($line) > self::MAX_LINE || ++$this->events > self::MAX_EVENTS) {
			$this->problem = 'measurement-budget-exceeded';
			return;
		}
		$row = json_decode($line, true, 4);
		if (!is_array($row) || array_keys($row) !== ['type', 'page_id', 'state'] ||
			$row['type'] !== self::TYPE || !is_int($row['page_id']) || $row['page_id'] < 1 ||
			!in_array($row['state'], ['complete', 'acknowledged', 'skipped-nonpublic',
				'skipped-cache-policy', 'skipped-out-of-scope', 'discarded-out-of-scope', 'deferred'], true)) {
			$this->problem = 'invalid-page-event';
			return;
		}
		$id = $row['page_id'];
		$state = $row['state'];
		$prepared = in_array($state, ['complete', 'acknowledged'], true);
		$flags = $prepared ? self::PREPARED : 0;
		if ($worker === 'queue') {
			if (!in_array($state, ['acknowledged', 'discarded-out-of-scope'], true)) {
				$this->problem = 'invalid-queue-event';
				return;
			}
			$flags |= self::QUEUE;
		} else {
			if (!preg_match('/\Alane-([0-9]|1[0-5])\z/D', $worker, $match)) {
				$this->problem = 'unknown-worker';
				return;
			}
			$lane = (int)$match[1];
			$range = $this->lanes[$lane] ?? null;
			if ($range === null || $range['done'] ||
				$id <= $this->last[$lane] || $id > $range['end']) {
				$this->problem = 'invalid-lane-event';
				return;
			}
			$this->last[$lane] = $id;
			$flags |= self::HISTORICAL;
			$key = $prepared ? 'completed' : ($state === 'deferred' ? 'deferred' : 'skipped');
			$this->counts[$key]++;
		}
		if (in_array($state, ['acknowledged', 'discarded-out-of-scope'], true)) { $this->counts['queue_acknowledged']++; }
		$this->pages[$id] = ($this->pages[$id] ?? 0) | $flags;
	}

	/**
	 * A crash between journal commit and pipe write loses an event. Report
	 * unavailable rather than pretend a lower bound is an exact count.
	 */
	public function summarize(array $before, array $after, array $finalLanes): array {
		$unavailable = static fn(string $reason): array => [
			'status' => 'unavailable', 'reason' => $reason, 'scope' => 'supervisor-session'
		];
		if ($this->problem !== null || $this->buffers !== []) {
			return $unavailable($this->problem ?? 'uncollected-worker-output');
		}
		foreach (self::COUNTERS as $key) {
			$a = $before[$key] ?? 0;
			$b = $after[$key] ?? null;
			if (!is_int($a) || !is_int($b) || $a < 0 || $b < $a || $b - $a !== $this->counts[$key]) {
				return $unavailable('journal-event-mismatch');
			}
		}
		foreach ($this->lanes as $lane => $initial) {
			$final = $finalLanes[$lane] ?? null;
			if ($final === null || $final['start'] !== $initial['start'] || $final['end'] !== $initial['end'] ||
				$final['after'] < $this->last[$lane]) {
				return $unavailable('journal-lane-mismatch');
			}
		}
		$prepared = $historical = $queue = $both = 0;
		foreach ($this->pages as $flags) {
			$prepared += (int)(($flags & self::PREPARED) !== 0);
			$historical += (int)(($flags & self::HISTORICAL) !== 0);
			$queue += (int)(($flags & self::QUEUE) !== 0);
			$both += (int)(($flags & (self::HISTORICAL | self::QUEUE)) === (self::HISTORICAL | self::QUEUE));
		}
		return [
			'status' => 'reconciled', 'scope' => 'supervisor-session',
			'events' => $this->events, 'operations' => $this->counts,
			'unique_processed_pages' => count($this->pages),
			'unique_prepared_pages' => $prepared,
			'unique_historical_pages' => $historical,
			'unique_direct_queue_pages' => $queue,
			'unique_both_sources' => $both
		];
	}
}
