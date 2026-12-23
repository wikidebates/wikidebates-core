<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\MinervaFileCache\TargetedHttpPacing;
use MediaWiki\Extension\MinervaFileCache\Prewarm;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Sequential, bounded subprocesses for a single page. No shell is involved.
 * Each command still performs its own authorization and cacheability checks.
 */
final class CachePreparationCommands {
	private string $entrypoint;

	public function __construct(
		string $installRoot,
		private string $wiki,
		private int $minervaDelayMs = 6000,
		private int $timeoutSeconds = 100,
		private array $minervaDevices = ['android']
	) {
		$path = realpath(rtrim($installRoot, '/') . '/maintenance/run.php');
		if ($path === false || !is_file($path) ||
			!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $wiki) ||
			$minervaDelayMs < 250 || $minervaDelayMs > 60000 ||
			$timeoutSeconds < 10 || $timeoutSeconds > 180 ||
			$minervaDevices === [] || count($minervaDevices) !== count(array_unique($minervaDevices)) ||
			array_diff($minervaDevices, ['android', 'iphone'])) {
			throw new \InvalidArgumentException('Invalid private cache preparation runner configuration');
		}
		$this->entrypoint = $path;
	}

	/**
	 * Positive local evidence is a scheduling hint under the caller's page
	 * lock, identity checks and graph window. A miss or exception uses the
	 * unchanged targeted command; no refusal is promoted to a success.
	 */
	public static function preferLocal(string $phase, callable $probe, callable $fallback): array {
		try {
			$status = $probe();
			$accepted = match ($phase) {
				'vector' => ['LOCAL_HIT'],
				'minerva' => ['LOCAL_HIT', 'android=LOCAL_HIT;iphone=LOCAL_HIT'],
				'reading' => ['already-valid'],
				default => []
			};
			if (in_array($status, $accepted, true)) { return ['ok' => true, 'status' => $status]; }
		} catch (\Throwable $error) {
			// Unavailable local services must never acknowledge a page.
		}
		return $fallback();
	}

	public function prepareReviewed(string $phase, int $pageId): array {
		return self::preferLocal($phase, fn() => $this->reviewedLocalHit($phase, $pageId),
			fn() => $this->prepare($phase, $pageId));
	}

	private function reviewedLocalHit(string $phase, int $id): ?string {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if (PHP_SAPI !== 'cli' || !GraphReadReview::enabled() ||
			!$config->get('UseFileCache') || !$config->get('WikidebatesNativeGraphHtmlCacheReuse') ||
			!$config->get('MinervaFileCacheEnabled') || !$config->get('MinervaFileCacheDebugHeaders') ||
			!$config->get('WikidebatesReadingFragments') || !$config->get('WikidebatesReadingPrewarm')) {
			return null;
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->selectRow('page', ['page_id', 'page_namespace', 'page_title',
			'page_latest', 'page_touched', 'page_is_redirect', 'page_content_model'],
			['page_id' => $id], __METHOD__);
		// Keep non-main, special handlers, redirects and ambiguous identities
		// on the established child path, including its explicit skip policies.
		if (!$row || (int)$row->page_namespace !== NS_MAIN || (int)$row->page_is_redirect !== 0 ||
			$row->page_content_model === 'flow-board') { return null; }
		$title = Title::makeTitleSafe((int)$row->page_namespace, (string)$row->page_title);
		if (!$title || VectorCacheEligibility::hasSmwSpecialArticle($title->getNamespace())) { return null; }
		$public = AnonymousCacheSafety::forTitle($title);
		$revision = (int)$row->page_latest;
		$touched = (string)$row->page_touched;
		if ($public === null || $public['pageId'] !== $id || $public['revisionId'] !== $revision ||
			$public['touched'] !== $touched) { return null; }
		$url = $title->getFullURL();
		if (!VectorCacheEligibility::reviewedSameOrigin((string)$config->get('Server'), $url)) { return null; }
		$status = null;
		if ($phase === 'vector') {
			$skin = (string)$config->get('DefaultSkin');
			if (in_array($skin, ['vector', 'vector-2022'], true) &&
				in_array(NS_MAIN, $services->getNamespaceInfo()->getContentNamespaces(), true) &&
				GraphHtmlCache::prewarmLocalHit($title, $id, $revision, $touched, $skin, $url,
					VectorCacheEligibility::REVIEWED_DESKTOP_UA)) {
				$status = 'LOCAL_HIT';
			}
		} elseif ($phase === 'minerva') {
			$devices = GraphHtmlProfile::mobileDevices($config, $this->minervaDevices);
			foreach ($devices as $device) {
				if (!GraphHtmlCache::prewarmLocalHit($title, $id, $revision, $touched, 'minerva', $url,
					Prewarm::userAgent($device))) { return null; }
			}
			$status = count($devices) === 1 ? 'LOCAL_HIT' : 'android=LOCAL_HIT;iphone=LOCAL_HIT';
		} elseif ($phase === 'reading') {
			// Same anonymous warming context and admission path as targeted CLI,
			// with source lookup, parser fallback and publication disabled.
			$job = new WarmFragmentsJob($title, [], false, true);
			if ($job->run() && ($job->getPreparation()['status'] ?? null) === 'already-valid') {
				$status = 'already-valid';
			}
		}
		return $status !== null &&
			AnonymousCacheSafety::matchesFingerprint($id, $revision, $public['fingerprint']) ? $status : null;
	}

	/** @return array{ok:bool,status:string} */
	public function prepare(string $phase, int $pageId, bool $forceExistingVectorView = false): array {
		if ($pageId < 1 || !in_array($phase, CachePreparationCoordinator::PHASES, true) ||
			($forceExistingVectorView && $phase !== 'vector')) {
			throw new \InvalidArgumentException('Unknown cache target');
		}
		if ($phase === 'minerva') {
			$statuses = [];
			$previousMadeHttpRequest = false;
			foreach ($this->minervaDevices as $device) {
				// With the matching Farm capability, let the child check the
				// second variant locally before deciding whether to wait.
				// Older Farm installations retain the full parent-side delay.
				$deferPacing = $previousMadeHttpRequest &&
					defined(TargetedHttpPacing::class . '::VERSION') && TargetedHttpPacing::VERSION === 1;
				if ($previousMadeHttpRequest && !$deferPacing) {
					usleep($this->minervaDelayMs * 1000);
				}
				$args = [
					'MinervaFileCache:prewarm', '--page-id=' . $pageId,
					'--device=' . $device, '--skip-valid',
					...($deferPacing ? ['--pace-before-http'] : []),
					'--delay-ms=' . $this->minervaDelayMs, '--timeout=30', '--retries=0'
				];
				$command = [PHP_BINARY, $this->entrypoint, ...$args, '--wiki=' . $this->wiki];
				$result = $this->execute($command);
				if (!$result['ok']) {
					return ['ok' => false, 'status' => $result['status']];
				}
				$outcome = CachePreparationResults::interpret($phase, $pageId, 0, $result['stdout']);
				if (!$outcome['ok']) { return $outcome; }
				$statuses[$device] = $outcome['status'];
				$previousMadeHttpRequest = !in_array($outcome['status'],
					['LOCAL_HIT', 'SKIPPED_SMW_ARTICLE', 'SKIPPED_FLOW_BOARD'], true);
			}
			if (count($statuses) === 1) {
				return ['ok' => true, 'status' => reset($statuses)];
			}
			$parts = [];
			foreach ($statuses as $device => $status) { $parts[] = $device . '=' . $status; }
			return ['ok' => true, 'status' => implode(';', $parts)];
		}
		$args = $phase === 'vector'
			? ['Wikidebates:prepareVectorViewCache', '--page-id=' . $pageId,
				...($forceExistingVectorView ? ['--force-view', '--existing-only'] : ['--repair-missing-toc', '--repair-legacy-shortdesc']),
				'--json']
			: ['Wikidebates:prepareReadingCache', '--page-id=' . $pageId,
				'--json', '--sleep-ms=0', '--progress-every=0', '--max-seconds=70'];
		$command = [PHP_BINARY, $this->entrypoint, ...$args, '--wiki=' . $this->wiki];
		$result = $this->execute($command);
		if (!$result['ok']) {
			// The Vector command reports certain intentional refusals with
			// exit 1 and a small JSON status on stdout. Preserve only those
			// allowlisted diagnostics; never expose arbitrary child output.
			if ($phase === 'vector' && $result['status'] === 'subprocess-exit-1') {
				$reason = CachePreparationResults::knownVectorFailure(
					$pageId, $result['stdout']
				);
				if ($reason !== null) {
					return ['ok' => false, 'status' => $reason];
				}
			}
			return ['ok' => false, 'status' => $result['status']];
		}
		return CachePreparationResults::interpret($phase, $pageId, 0, $result['stdout']);
	}

	/** Fixed peer status probe; expose only the gate identity. */
	public function farmGateIdentity(): ?string {
		return $this->farmGateStatus()['identity'] ?? null;
	}

	/** Bounded peer checkpoint admission hint, never a worker credential. */
	public function farmGateStatus(): ?array {
		$result = $this->execute([PHP_BINARY, $this->entrypoint,
			'Wikidebates:prepareParallelCaches', '--wiki=' . $this->wiki, '--status']);
		if (!$result['ok']) { return null; }
		$row = json_decode($result['stdout'], true);
		$wiki = match ($this->wiki) {
			'fr' => 'frwikidebates', 'en' => 'enwikidebates', default => $this->wiki
		};
		if (!is_array($row) || ($row['type'] ?? null) !== 'wikidebates-parallel-backfill' ||
			($row['wiki'] ?? null) !== $wiki || ($row['mode'] ?? null) !== 'status' ||
			!is_string($row['farm_gate_identity'] ?? null) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $row['farm_gate_identity'])) {
			return null;
		}
		$checkpoint = $row['checkpoint'] ?? null;
		$terminal = is_array($checkpoint) && (
			in_array($checkpoint['state'] ?? null, ['complete', 'retired'], true) ||
			(($checkpoint['state'] ?? null) === 'trial-ended' && ($checkpoint['trial'] ?? false) === true)
		);
		return ['identity' => $row['farm_gate_identity'], 'terminal' => $terminal];
	}

	/** Fixed read-only queue summary, not an arbitrary command interface. */
	public function queueSummary(): ?int {
		$result = $this->execute([PHP_BINARY, $this->entrypoint,
			'Wikidebates:inspectCachePreparationQueue', '--wiki=' . $this->wiki, '--summary', '--json']);
		if (!$result['ok']) { return null; }
		$row = json_decode($result['stdout'], true);
		$wiki = match ($this->wiki) {
			'fr' => 'frwikidebates', 'en' => 'enwikidebates', default => $this->wiki
		};
		if (!is_array($row) || ($row['wiki'] ?? null) !== $wiki ||
			($row['mode'] ?? null) !== 'summary' || !is_int($row['total'] ?? null) ||
			$row['total'] < 0 || $row['total'] > 1000000) {
			return null;
		}
		return $row['total'];
	}

	/**
	 * Never assemble a shell command. Drain stdout/stderr concurrently and
	 * reject noisy, blocking or overlong child processes.
	 *
	 * @param string[] $command
	 * @return array{ok:bool,status:string,stdout:string}
	 */
	private function execute(array $command): array {
		$process = @proc_open($command, [
			0 => ['file', '/dev/null', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		], $pipes);
		if (!is_resource($process)) {
			return ['ok' => false, 'status' => 'subprocess-unavailable', 'stdout' => ''];
		}
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$outputs = [1 => '', 2 => ''];
		$started = microtime(true);
		$status = null;
		$exitCode = null;
		$failure = null;
		try {
			while (true) {
				$read = [];
				foreach ([1, 2] as $index) {
					if (!feof($pipes[$index])) { $read[] = $pipes[$index]; }
				}
				if ($read !== []) {
					$write = $except = null;
					if (@stream_select($read, $write, $except, 0, 100000) !== false) {
						foreach ($read as $pipe) {
							$index = $pipe === $pipes[1] ? 1 : 2;
							$chunk = @fread($pipe, 8192);
							if ($chunk !== false) { $outputs[$index] .= $chunk; }
						}
					}
				}
				if (strlen($outputs[1]) > 65536 || strlen($outputs[2]) > 65536) {
					$failure = 'subprocess-output-too-large';
					break;
				}
				$status = proc_get_status($process);
				if (!$status['running'] && $exitCode === null && $status['exitcode'] >= 0) {
					$exitCode = (int)$status['exitcode'];
				}
				if (!$status['running'] && feof($pipes[1]) && feof($pipes[2])) {
					break;
				}
				if (microtime(true) - $started >= $this->timeoutSeconds) {
					$failure = 'subprocess-time-limit';
					break;
				}
			}
			if ($failure !== null) {
				@proc_terminate($process, 15);
				usleep(100000);
				@proc_terminate($process, 9);
				return ['ok' => false, 'status' => $failure, 'stdout' => ''];
			}
			$exit = $exitCode ?? -1;
			return $exit === 0
				? ['ok' => true, 'status' => 'complete', 'stdout' => $outputs[1]]
				: ['ok' => false, 'status' => 'subprocess-exit-' . $exit, 'stdout' => $outputs[1]];
		} finally {
			fclose($pipes[1]);
			fclose($pipes[2]);
			@proc_close($process);
		}
	}
}
