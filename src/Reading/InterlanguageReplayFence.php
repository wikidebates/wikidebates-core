<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

/**
 * Independent visibility-fence primitive for a reviewed two-wiki renderer.
 *
 * Reuses FileSecurityFence's stable inode, nonblocking shared locks and
 * irreversible withdrawal. Does not change the existing HTML/Reading
 * approval or its namespace scope. No serving path consumes this lease
 * yet. An explicit deployment review must establish the same trusted
 * private filesystem in both runtimes, complete permission/mutation
 * coverage, and quiescence of older configurations before enabling it.
 *
 * A lease protects only reductions routed through the companion guard,
 * not arbitrary SQL, configuration changes or freshness of ordinary edits.
 */
final class InterlanguageReplayFence {
	public const CONFIG = 'WikidebatesInterlanguageReplayFence';

	private static function wiki(mixed $value): bool {
		return is_string($value) && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_-]{0,127}\z/D', $value) === 1;
	}

	private static function review(mixed $value): ?array {
		if (!is_array($value) || count($value) !== 3 || ($value['version'] ?? null) !== 1 ||
			!is_string($value['directory'] ?? null) || $value['directory'] === '' ||
			!is_array($value['epochs'] ?? null) || count($value['epochs']) !== 2) {
			return null;
		}
		$root = $value['directory'];
		// The root is chosen by the operator, never by a request/receipt.
		// Require a canonical private directory, not a symlink or a root
		// writable/readable by other users. Deployment must verify parents.
		clearstatcache(true, $root);
		$mode = @fileperms($root);
		if ($root === '/' || $root[0] !== '/' || realpath($root) !== $root ||
			!is_dir($root) || is_link($root) || !is_int($mode) || ($mode & 0077) !== 0) {
			return null;
		}
		foreach ($value['epochs'] as $wiki => $epoch) {
			if (!self::wiki($wiki) || !is_string($epoch) ||
				preg_match('/\A[a-f0-9]{64}\z/D', $epoch) !== 1) {
				return null;
			}
		}
		if (count(array_unique($value['epochs'])) !== 2) {
			return null;
		}
		return $value;
	}

	/** Distinct marker namespace: never withdraw an existing local V3 approval. */
	public static function marker(string $wiki): string {
		if (!self::wiki($wiki)) {
			throw new \InvalidArgumentException('Invalid interlanguage fence wiki');
		}
		return 'interlanguage-replay-v1:' . $wiki;
	}

	private static function nativeGuards(): bool {
		foreach ([
			\RevDelList::class,
			\MediaWiki\Page\DeletePage::class,
			\MediaWiki\Page\MovePage::class,
			\MediaWiki\Page\MergeHistory::class,
		] as $class) {
			$constant = $class . '::WIKIDEBATES_INTERLANGUAGE_VISIBILITY_GUARD_VERSION';
			if (!defined($constant) || constant($constant) !== 1) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Acquire both exact configured approvals, in deterministic wiki order.
	 * Null means no lease. Partial acquisition is released before returning.
	 * Never initialize markers or infer an epoch from a source observation.
	 * The future consumer must hold the lease across both observations and
	 * the synchronous output handoff, and release it in finally.
	 */
	public static function acquireForPair($config, string $source, string $dependent): ?array {
		$handles = [];
		$complete = false;
		try {
			if (!self::wiki($source) || !self::wiki($dependent) || $source === $dependent ||
				!in_array(WikiMap::getCurrentWikiId(), [$source, $dependent], true)) {
				return null;
			}
			$review = self::review($config->get(self::CONFIG));
			if ($review === null || !isset($review['epochs'][$source], $review['epochs'][$dependent]) ||
				!self::nativeGuards()) {
				return null;
			}
			$epochs = $review['epochs'];
			ksort($epochs, SORT_STRING);
			foreach ($epochs as $wiki => $epoch) {
				$handle = FileSecurityFence::acquire($review['directory'], self::marker($wiki), $epoch);
				if (!is_resource($handle)) {
					return null;
				}
				$handles[$wiki] = $handle;
			}
			$complete = true;
			return $handles;
		} catch (\Throwable $error) {
			return null;
		} finally {
			if (!$complete) {
				self::release($handles);
			}
		}
	}

	public static function release(array $handles): void {
		foreach (array_reverse($handles, true) as $handle) {
			FileSecurityFence::release($handle);
		}
	}

	/**
	 * Explicit pre-configuration withdrawal from the OLD runtime.
	 * Unlike the native hook, disabled is NOT success. The caller must
	 * serialize configuration operations and keep approval revoked until
	 * all affected changes, jobs, cache repairs and worker drains finish.
	 * No path, peer marker, initialization or approval can be requested.
	 */
	public static function withdrawForConfigurationChange(
		$config, string $wiki, string $expectedEpoch
	): bool {
		try {
			if (PHP_SAPI !== 'cli' || !self::wiki($wiki) || WikiMap::getCurrentWikiId() !== $wiki) {
				return false;
			}
			$review = self::review($config->get(self::CONFIG));
			return $review !== null && isset($review['epochs'][$wiki]) &&
				$review['epochs'][$wiki] === $expectedEpoch &&
				FileSecurityFence::withdraw($review['directory'], self::marker($wiki), $expectedEpoch);
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Native administrative event only, before a protected mutation.
	 * Disabled configurations keep their old behavior. Once explicitly
	 * enabled, an invalid config/marker or a busy reader refuses mutation.
	 * Withdraw only the local wiki's independent marker. The other wiki
	 * cannot acquire the pair again even with an older source observation.
	 *
	 * This hook is deliberately separate from the existing local V3
	 * guard. No ordinary save or restore invokes it.
	 */
	public static function onBeforeVisibilityReduction(): bool {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$value = $config->get(self::CONFIG);
			if ($value === false) {
				return true;
			}
			$review = self::review($value);
			$wiki = WikiMap::getCurrentWikiId();
			return $review !== null && isset($review['epochs'][$wiki]) &&
				FileSecurityFence::withdraw($review['directory'], self::marker($wiki), $review['epochs'][$wiki]);
		} catch (\Throwable $error) {
			return false;
		}
	}
}
