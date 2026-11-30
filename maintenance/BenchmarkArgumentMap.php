<?php

use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/** Benchmark real native readers without invalidating production cache entries. */
class BenchmarkArgumentMap extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Measure real native argument-map list reads and their cache origins.');
		$this->requireExtension('Wikidebates');
		$this->addOption('limit', 'Maximum main-namespace nonredirect pages (default 100, maximum 1000)', false, true);
		$this->addOption('after-id', 'Resume after this page ID (default 0)', false, true);
		$this->addOption('ids', 'Optional comma-separated positive page IDs', false, true);
		$this->addOption('rounds', 'Reads per page (default 5, maximum 20)', false, true);
	}

	private function emit(array $row): void {
		$this->output(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
			JSON_THROW_ON_ERROR) . "\n");
	}

	private static function stats(array $samples): array {
		sort($samples, SORT_NUMERIC);
		$n = count($samples);
		return ['count' => $n, 'median_ms' => $n ? round(($samples[intdiv($n - 1, 2)] +
			$samples[intdiv($n, 2)]) / 2, 4) : null,
			'p95_ms' => $n ? round($samples[max(0, (int)ceil($n * 0.95) - 1)], 4) : null];
	}

	public function execute() {
		$limit = (int)$this->getOption('limit', 100);
		$after = (int)$this->getOption('after-id', 0);
		$rounds = (int)$this->getOption('rounds', 5);
		$rawIds = trim((string)$this->getOption('ids', ''));
		if ($limit < 1 || $limit > 1000 || $after < 0 || $rounds < 1 || $rounds > 20 ||
			($rawIds !== '' && !preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D', $rawIds))) {
			$this->fatalError('Invalid limit, after-id, rounds or ids.');
		}
		$ids = $rawIds === '' ? [] : array_values(array_unique(array_map('intval', explode(',', $rawIds))));
		if (count($ids) > 1000 || count($ids) > $limit) {
			$this->fatalError('Explicit IDs must fit within the selected limit (maximum 1000).');
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getReplicaDatabase();
		$where = ['page_namespace' => NS_MAIN, 'page_is_redirect' => 0, $db->expr('page_id', '>', $after)];
		if ($ids) {
			$where['page_id'] = $ids;
		}
		$pages = $db->newSelectQueryBuilder()->select(['page_id', 'page_title'])->from('page')
			->where($where)->orderBy('page_id')->limit($limit)->caller(__METHOD__)->fetchResultSet();
		$cache = ArgumentMapCache::newFromServices();
		$counts = [];
		$timings = [];
		$seen = [];
		$errors = 0;
		$unstable = 0;
		$retention = ['candidate_pages' => 0, 'first_read_origins' => [],
			'parser_ttl_at_most_1h' => 0, 'parser_ttl_1h_to_24h' => 0, 'parser_ttl_over_24h' => 0,
			'serialized_list_bytes_total' => 0, 'serialized_list_bytes_max' => 0];
		foreach ($pages as $page) {
			$id = (int)$page->page_id;
			$seen[] = $id;
			$title = Title::makeTitle(NS_MAIN, $page->page_title);
			try {
				$first = null;
				$firstCandidate = null;
				$measurements = [];
				$changed = false;
				for ($round = 0; $round < $rounds; $round++) {
					$started = hrtime(true);
					$result = $cache->read($title);
					$elapsed = (hrtime(true) - $started) / 1000000;
					$status = $result['status'];
					$origin = $result['origin'] ?? $status;
					$counts[$origin] = ($counts[$origin] ?? 0) + 1;
					$phase = $round === 0 ? 'first' : 'repeat';
					$identity = [$status, $result['data'] ?? null, $result['dependencies'] ?? null];
					$first ??= $identity;
					$changed = $changed || $identity !== $first;
					$measurements[] = [$phase, $origin, $elapsed];
					if ($round === 0 && $status === 'candidate') {
						$firstCandidate = [$origin, $result['ttl'], strlen(serialize($result['data']))];
					}
				}
				if ($changed) {
					$unstable++;
					$this->emit(['type' => 'unstable', 'page_id' => $id,
						'note' => 'Status, data or dependencies changed during repeated reads; excluded from timings.']);
					continue;
				}
				if ($firstCandidate !== null) {
					[$origin, $ttl, $bytes] = $firstCandidate;
					$retention['candidate_pages']++;
					$retention['first_read_origins'][$origin] = ($retention['first_read_origins'][$origin] ?? 0) + 1;
					$bucket = $ttl <= 3600 ? 'parser_ttl_at_most_1h' :
						($ttl <= 86400 ? 'parser_ttl_1h_to_24h' : 'parser_ttl_over_24h');
					$retention[$bucket]++;
					$retention['serialized_list_bytes_total'] += $bytes;
					$retention['serialized_list_bytes_max'] = max($retention['serialized_list_bytes_max'], $bytes);
				}
				foreach ($measurements as [$phase, $origin, $elapsed]) {
					$timings[$phase][$origin][] = $elapsed;
				}
			} catch (\Throwable $error) {
				$errors++;
				$this->emit(['type' => 'error', 'page_id' => $id, 'exception' => get_class($error)]);
			}
		}
		foreach ($timings as &$phase) {
			foreach ($phase as &$samples) {
				$samples = self::stats($samples);
			}
			unset($samples);
		}
		unset($phase);
		$this->emit(['type' => 'summary', 'wiki' => $db->getDBname(),
			'php' => PHP_VERSION, 'pages' => count($seen), 'rounds' => $rounds,
			'resume_after' => $seen ? end($seen) : $after, 'missing_ids' => array_values(array_diff($ids, $seen)),
			'errors' => $errors, 'unstable_pages' => $unstable, 'read_origins' => $counts, 'timings' => $timings,
			'retention_sample' => $retention,
			'retention_scope' => 'Stable candidate first reads only. Parser TTL is remaining validity, not storage TTL. Serialized list bytes exclude metadata, compression and Redis overhead. Sample origins are not a production traffic hit rate.',
			'scope' => 'Real CLI native reads; first read is not necessarily cold. Normal shared cache entries may warm. No explicit purge, edit or semantic update; other parser functions may execute on a miss.']);
		if ($errors || $unstable || array_diff($ids, $seen)) {
			$this->fatalError('Incomplete or unstable benchmark.');
		}
	}
}

$maintClass = BenchmarkArgumentMap::class;
require_once RUN_MAINTENANCE_IF_MAIN;
