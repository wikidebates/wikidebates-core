<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\WikiMap\WikiMap;

/**
 * Live, private, per-wiki security fence for the explicitly approved global
 * indirect-retention policy. The ordinary parser and graph epochs are not
 * revocation tokens. Ordinary requests never initialize or modify this file.
 *
 * The inode is stable: the operator changes its contents under LOCK_EX,
 * NEVER by rename/unlink. A short shared lock spans admission or atomic
 * publication. A worker holding yesterday's configuration cannot publish
 * after the live epoch has been revoked. In-flight ordinary page rendering
 * is not a cache publication and remains subject to native permissions.
 */
final class FileSecurityFence {
	private static function epoch(string $value): bool {
		return preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
	}

	private static function state(string $value): bool {
		return $value === 'revoked' || self::epoch($value);
	}

	private static function path(string $root, string $wiki): ?string {
		$directory = realpath($root);
		return $root !== '' && $directory !== false && is_dir($directory) && $wiki !== ''
			? rtrim($directory, '/') . '/.wd-file-security-' . hash('sha256', $wiki) . '.lock'
			: null;
	}

	/** Refuse links, substitutions and writable-by-other-users markers. */
	private static function stable($handle, string $path): bool {
		clearstatcache(true, $path);
		$a = @fstat($handle);
		$b = @lstat($path);
		return is_array($a) && is_array($b) &&
			($b['mode'] & 0170000) === 0100000 &&
			($b['mode'] & 0022) === 0 && $a['nlink'] === 1 &&
			$a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
	}

	private static function read($handle): ?string {
		if (!rewind($handle)) { return null; }
		$value = fread($handle, 66);
		if (!is_string($value) || !str_ends_with($value, "\n")) { return null; }
		$value = substr($value, 0, -1);
		return self::state($value) ? $value : null;
	}

	/** Return a held shared lock, or false. Never create a marker. */
	public static function acquire(string $root, string $wiki, string $epoch): mixed {
		$path = self::path($root, $wiki);
		if ($path === null || !self::epoch($epoch) || is_link($path)) { return false; }
		$handle = @fopen($path, 'rb');
		if (!$handle) { return false; }
		if (!@flock($handle, LOCK_SH | LOCK_NB) || !self::stable($handle, $path) ||
			self::read($handle) !== $epoch) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	/** The native companion must cover both visibility reduction and history transfer. */
	private static function supportsSourceGuards(string $store, string $move, string $merge): bool {
		$history = '::WIKIDEBATES_SOURCE_HISTORY_GUARD_VERSION';
		return defined($store . '::SOURCE_VISIBILITY_GUARD_VERSION') &&
			constant($store . '::SOURCE_VISIBILITY_GUARD_VERSION') === 1 &&
			defined($move . $history) && constant($move . $history) === 1 &&
			defined($merge . $history) && constant($merge . $history) === 1;
	}

	/**
	 * Non-global/pilot configurations keep their existing admission policy.
	 * Global indirect retention requires the matching live marker, even if a
	 * worker's config snapshot is stale. Never make indirect invalidation
	 * depend on this marker: the write-generation fence must remain active.
	 */
	public static function acquireForConfig($config): mixed {
		try {
			$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			if ($epoch === null || $config->get(FileReplayPolicy::INDIRECT_CONFIG) !== $epoch) {
				return true;
			}
			$store = \MediaWiki\Extension\MinervaFileCache\Store::class;
			if (!self::supportsSourceGuards($store,
				\MediaWiki\Page\MovePage::class, \MediaWiki\Page\MergeHistory::class)) {
				return false;
			}
			$root = $config->get('MinervaFileCacheDirectory');
			return is_string($root) ? self::acquire($root, WikiMap::getCurrentWikiId(), $epoch) : false;
		} catch (\Throwable $error) {
			return false;
		}
	}

	public static function release(mixed $handle): void {
		if (is_resource($handle)) { fclose($handle); }
	}

	/**
	 * Native administrative event only. Ordinary saves, reads and
	 * restorations never withdraw the shared approval. An explicit
	 * approval remains required after the native caches are made safe.
	 */
	public static function onBeforeSourceVisibilityReduction(int $namespace): bool {
		if (!in_array($namespace, [NS_MEDIAWIKI, NS_FILE], true)) { return true; }
		try {
			$config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
			$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			if ($epoch === null || $config->get(FileReplayPolicy::INDIRECT_CONFIG) !== $epoch) {
				return true;
			}
			$root = $config->get('MinervaFileCacheDirectory');
			return is_string($root) && self::withdraw($root, WikiMap::getCurrentWikiId(), $epoch);
		} catch (\Throwable $error) { return false; }
	}

	/**
	 * A native visibility reduction may only withdraw, never initialize
	 * or approve an epoch. Already revoked is an idempotent success.
	 * Contention or an inconsistent marker aborts the administrative
	 * operation before the source becomes less public.
	 */
	public static function withdraw(string $root, string $wiki, string $expected): bool {
		return self::epoch($expected) && self::change($root, $wiki, $expected, 'revoked', true);
	}

	/** Log immediately. Never hold the marker lock during delivery or undo a withdrawal on mail failure. */
	private static function notify(string $wiki): void {
		if (!preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D', $wiki)) { return; }
		syslog(LOG_ALERT, "Wikidebates cache: persistence-revoked wiki=$wiki");
		try {
			if ($wiki !== WikiMap::getCurrentWikiId()) { return; }
			$config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
			$recipient = $config->get('WikidebatesFileRevocationRecipient');
			if (!$recipient) { return; }
			if ($config->get('EnableEmail') && \UserMailer::send(
				new \MailAddress($recipient), new \MailAddress($config->get('PasswordSender')),
				"[Wikidebates cache] $wiki — persistance révoquée",
				gmdate('Y-m-d H:i:s') . " UTC\nLa réutilisation et la publication des fichiers HTML et Lecture " .
				"sont suspendues sur $wiki. Vérifier les changements de visibilité et les caches sources " .
				"avant toute nouvelle approbation."
			)->isOK()) { return; }
		} catch (\Throwable $error) {
			// Do not expose recipient addresses, marker contents or exceptions.
		}
		syslog(LOG_ERR, "Wikidebates cache: revocation-mail-failed wiki=$wiki");
	}

	private static function writeState($handle, string $state): bool {
		$bytes = $state . "\n";
		if (!rewind($handle) || !ftruncate($handle, 0)) { return false; }
		return fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle);
	}

	/**
	 * CLI-only compare-and-set. Null expected means explicitly initialize a
	 * missing marker, never adopt an existing file. Busy/mismatched/malformed
	 * state fails closed. A failed in-place write cannot approve a new epoch.
	 * Never re-use a revoked security epoch.
	 */
	public static function rotate(string $root, string $wiki, ?string $expected, string $next): bool {
		if (PHP_SAPI !== 'cli' || !self::state($next) ||
			($expected !== null && (!self::state($expected) || $expected === $next))) {
			return false;
		}
		return self::change($root, $wiki, $expected, $next, false);
	}

	private static function change(string $root, string $wiki, ?string $expected, string $next,
		bool $idempotent): bool {
		$path = self::path($root, $wiki);
		if ($path === null || is_link($path)) { return false; }
		$handle = @fopen($path, $expected === null ? 'x+b' : 'r+b');
		if (!$handle) { return false; }
		try {
			if (!@flock($handle, LOCK_EX | LOCK_NB)) { return false; }
			if ($expected === null && !@chmod($path, 0600)) { return false; }
			if (!self::stable($handle, $path)) { return false; }
			$current = $expected === null ? null : self::read($handle);
			if ($idempotent && $current === 'revoked') { return true; }
			if ($current !== $expected || !self::writeState($handle, $next)) { return false; }
		} finally { fclose($handle); }
		if ($expected !== null && $next === 'revoked') { self::notify($wiki); }
		return true;
	}
}
