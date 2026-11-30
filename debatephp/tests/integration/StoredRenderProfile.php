<?php

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Logger\Spi;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Psr\Log\AbstractLogger;
use Wikimedia\ScopedCallback;

/** Diagnostic driver, not a production hook or a new profiler. */
final class StoredRenderProfile {
	public static function settings(bool $instrument): array {
		return [
			'Profiler' => [
				'class' => $instrument ? ProfilerSectionOnly::class : ProfilerStub::class,
				'cliEnable' => true,
				'sampling' => 1,
				'output' => []
			],
			'EnableParserLimitReporting' => $instrument,
			'DebatePHPProfiling' => $instrument,
			'DebatePHPDiagnostics' => false
		];
	}

	private static function cpuMicros(): int {
		$usage = getrusage();
		return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000 +
			$usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
	}

	/** Native DB profiler sections contain generalized SQL, not just SELECTs.
	 * Export only recognized statement-verb aggregates, never SQL text. */
	private static function sqlSnapshot(): array {
		$result = [];
		foreach (Profiler::instance()->getFunctionStats() as $row) {
			if (!preg_match('/^(?:role-primary:\s*)?(SELECT|INSERT|UPDATE|DELETE|REPLACE|SHOW|SET|BEGIN|START|COMMIT|ROLLBACK|EXPLAIN|WITH|DESCRIBE|CREATE|DROP|ALTER|TRUNCATE|SAVEPOINT|RELEASE|LOCK|UNLOCK)\b/i', $row['name'], $match)) {
				continue;
			}
			$verb = strtoupper($match[1]);
			$result[$verb] ??= ['calls' => 0, 'wall_ms' => 0.0];
			$result[$verb]['calls'] += $row['calls'];
			$result[$verb]['wall_ms'] += $row['real'];
		}
		return $result;
	}

	private static function sqlDelta(array $before, array $after): array {
		$result = ['calls' => 0, 'wall_ms' => 0.0, 'by_verb' => []];
		foreach ($after as $verb => $row) {
			$calls = $row['calls'] - ($before[$verb]['calls'] ?? 0);
			$ms = $row['wall_ms'] - ($before[$verb]['wall_ms'] ?? 0);
			if ($calls < 0 || $ms < -0.001) {
				throw new RuntimeException('Unexpected reset of the native SQL profiler');
			}
			if ($calls === 0) {
				continue;
			}
			$ms = max(0, $ms);
			$result['calls'] += $calls;
			$result['wall_ms'] += $ms;
			$result['by_verb'][$verb] = ['calls' => $calls, 'wall_ms' => round($ms, 3)];
		}
		ksort($result['by_verb']);
		$result['wall_ms'] = round($result['wall_ms'], 3);
		return $result;
	}

	public static function observe(MediaWikiServices $services, string $text, bool $instrument): array {
		$config = $services->getMainConfig();
		if ($instrument && (!Profiler::instance() instanceof ProfilerSectionOnly ||
			!$config->get('DebatePHPProfiling') || !$config->get('EnableParserLimitReporting'))) {
			throw new RuntimeException('Requested profiling settings were not applied during CLI setup');
		}
		$title = Title::newFromText($text);
		$anon = $services->getUserFactory()->newAnonymous();
		if (!$title || $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
			!$services->getPermissionManager()->userCan('read', $anon, $title)) {
			throw new InvalidArgumentException('Expected an anonymously readable main-namespace title');
		}
		$page = $services->getWikiPageFactory()->newFromTitle($title);
		$revision = $services->getRevisionLookup()->getRevisionByTitle($title);
		$content = $revision?->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
		if (!$page->exists() || $page->isRedirect() || !$content || $content->getModel() !== CONTENT_MODEL_WIKITEXT) {
			throw new InvalidArgumentException('Expected an existing nonredirect page with a public wikitext revision');
		}
		$options = ParserOptions::newFromAnon();
		$renderer = $services->getContentRenderer();
		if ($instrument) {
			// A known bounded SELECT verifies the actual DB callback, outside the timed interval.
			$dbr = $services->getConnectionProvider()->getReplicaDatabase();
			$before = self::sqlSnapshot();
			$id = $dbr->newSelectQueryBuilder()->select('page_id')->from('page')
				->where(['page_id' => $page->getId()])->caller(__METHOD__)->fetchField();
			$check = self::sqlDelta($before, self::sqlSnapshot());
			if ((int)$id !== $page->getId() || ($check['by_verb']['SELECT']['calls'] ?? 0) < 1) {
				throw new RuntimeException('Unable to verify native SQL query profiling');
			}
		}
		if (DeferredUpdates::pendingUpdatesCount() !== 0) {
			throw new RuntimeException('Pending updates before measurement; refusing to render');
		}

		// Reuse DebatePHP telemetry via the official logger provider. Other channels
		// remain untouched; only selected numerical profile fields are collected.
		$provider = LoggerFactory::getProvider();
		$collector = new class extends AbstractLogger {
			public array $profiles = [];
			public function log($level, $message, array $context = []): void {
				$event = json_decode((string)$message, true);
				if (is_array($event) && ($event['event'] ?? null) === 'profile') {
					$this->profiles[] = array_intersect_key($event, array_flip([
						'module', 'total_ms', 'render_other_ms', 'stages', 'counters', 'preprocessing',
						'semantic', 'semantic_cache_hits', 'semantic_fallbacks_skipped'
					]));
				}
			}
		};
		if ($instrument) {
			LoggerFactory::registerProvider(new class($provider, $collector) implements Spi {
				public function __construct(private Spi $previous, private AbstractLogger $collector) {}
				public function getLogger($channel) {
					return $channel === 'DebatePHP' ? $this->collector : $this->previous->getLogger($channel);
				}
			});
		}
		$guard = DeferredUpdates::preventOpportunisticUpdates();
		try {
			$before = $instrument ? self::sqlSnapshot() : [];
			memory_reset_peak_usage();
			$memory = memory_get_usage();
			$cpu = self::cpuMicros();
			$start = hrtime(true);
			$out = $renderer->getParserOutput($content, $revision->getPage(), $revision, $options);
			$wallMs = (hrtime(true) - $start) / 1e6;
			$cpuMs = (self::cpuMicros() - $cpu) / 1000;
			$peak = max(0, memory_get_peak_usage() - $memory);
			$sql = $instrument ? self::sqlDelta($before, self::sqlSnapshot()) : null;
			$pending = DeferredUpdates::pendingUpdatesCount();
		} finally {
			ScopedCallback::consume($guard);
			if ($instrument) {
				LoggerFactory::registerProvider($provider);
			}
		}
		$limits = array_intersect_key($out->getLimitReportData(), array_flip([
			'limitreport-cputime', 'limitreport-walltime', 'limitreport-ppvisitednodes',
			'limitreport-postexpandincludesize', 'limitreport-templateargumentsize',
			'limitreport-expansiondepth', 'limitreport-expensivefunctioncount', 'limitreport-timingprofile'
		]));
		return [
			'type' => 'stored_render_profile',
			'title' => $title->getPrefixedText(),
			'revision' => $revision->getId(),
			'wiki_language' => $services->getContentLanguage()->getCode(),
			'php' => PHP_VERSION,
			'smw' => defined('SMW_VERSION') ? SMW_VERSION : null,
			'opcache_cli' => (bool)ini_get('opcache.enable_cli'),
			'instrumented' => $instrument,
			'wall_ms' => round($wallMs, 3),
			'cpu_ms' => round($cpuMs, 3),
			'incremental_php_peak_bytes' => $peak,
			'parser_html_bytes' => strlen($out->getRawText()),
			'sql' => $sql,
			'native' => $collector->profiles,
			'limits' => $limits,
			'deferred_updates_pending' => $pending,
			'scope' => 'One CLI ContentRenderer call on an existing public revision; excludes lookup, page skin, output hooks and HTTP. No explicit ParserCache save, edit or purge. Technical caches can warm. SQL and native stage timings overlap; instrumentation adds overhead.'
		];
	}
}
