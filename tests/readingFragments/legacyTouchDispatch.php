<?php

/** Exercise deferred legacy recovery with actual file locks; SQL/core services are doubles. */
namespace MediaWiki\Deferred {
	final class DeferredUpdates {
		public const PRESEND = 1;
		public static array $callbacks = [];
		public static function addCallableUpdate(callable $callback, int $stage, $db): void {
			if ($stage !== self::PRESEND) { throw new \RuntimeException('Wrong deferred stage'); }
			self::$callbacks[] = $callback;
		}
	}
}
namespace MediaWiki {
	final class MediaWikiServices {
		public static object $db;
		public static function getInstance(): self { return new self(); }
		public function getConnectionProvider(): self { return $this; }
		public function getPrimaryDatabase(): object { return self::$db; }
	}
}
namespace {
	use MediaWiki\Deferred\DeferredUpdates;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
	use MediaWiki\Extension\Wikidebates\Reading\SemanticTouchBarrier;

	require dirname(__DIR__, 2) . '/src/Reading/CachePreparationQueue.php';
	require dirname(__DIR__, 2) . '/src/Reading/SemanticTouchBarrier.php';
	$root = sys_get_temp_dir() . '/wd-legacy-touch-' . bin2hex(random_bytes(8));
	if (!mkdir($root, 0700)) { throw new \RuntimeException('Cannot initialize private test root'); }
	$check = static function (bool $ok, string $message): void {
		if (!$ok) { throw new \RuntimeException($message); }
	};
	try {
		$queue = new CachePreparationQueue($root, 'legacy');
		$db = MediaWikiServices::$db = new class {
			public string $touched = '20261122180000';
			public function selectRow(...$args): object {
				return (object)['page_latest' => 11, 'page_touched' => $this->touched,
					'page_namespace' => 0, 'page_title' => 'Fixture'];
			}
		};
		$htmlCache = new class {
			public const PURGE_NAIVE = 2;
			public array $calls = [];
			public bool $fail = false;
			public function purgeTitleUrls(array $titles, int $mode): void {
				$this->calls[] = [$titles, $mode];
				if ($this->fail) { throw new \RuntimeException('Synthetic purge failure'); }
			}
		};
		$target = '20261122180001';
		$generation = $queue->enqueueInvalidation(7, 11, $target);
		$schedule = static function (string $token) use ($queue, $db, $htmlCache, $target): void {
			SemanticTouchBarrier::schedule($queue, [7 => [
				'title' => 'Fixture', 'revisionId' => 11, 'generation' => $token, 'touchAfter' => $target
			]], $db, $htmlCache);
		};
		$runDeferred = static function (): void {
			$callback = array_shift(DeferredUpdates::$callbacks);
			$callback();
		};
		$expectFailure = static function () use ($runDeferred): void {
			try { $runDeferred(); } catch (\RuntimeException $e) {
				if ($e->getMessage() === 'Deferred semantic cache touch barrier incomplete') { return; }
				throw $e;
			}
			throw new \RuntimeException('Expected an incomplete touch barrier');
		};
		$schedule($generation);
		$expectFailure();
		$check($htmlCache->calls === [] && !$queue->current(7)['ready'], 'A stale primary touch must not purge or confirm');
		$db->touched = $target;
		$htmlCache->fail = true;
		$schedule($generation);
		$expectFailure();
		$check(count($htmlCache->calls) === 1 && !$queue->current(7)['ready'], 'A failed purge leaves the exact generation blocked');
		$htmlCache->fail = false;
		$schedule($generation);
		$runDeferred();
		$check($htmlCache->calls === [
			[['Fixture'], $htmlCache::PURGE_NAIVE], [['Fixture'], $htmlCache::PURGE_NAIVE]
		] && $queue->current(7)['ready'], 'Successful direct purge dispatch confirms the legacy generation');
		$schedule($generation);
		$queue->enqueue(7, 12);
		$runDeferred();
		$check(count($htmlCache->calls) === 2 && $queue->current(7)['schema'] === 2,
			'Late deferred callback cannot purge or replace a newer direct edit');
		echo "OK: legacy deferred touch dispatch, failure and supersession\n";
	} finally {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $path) {
			$path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
		}
		rmdir($root);
	}
}
