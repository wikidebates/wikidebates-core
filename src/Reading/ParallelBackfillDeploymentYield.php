<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Read-only coordination with the Farm updater's durable pending journal.
 * Its presence is a request to yield, never an authorization to deploy.
 */
final class ParallelBackfillDeploymentYield {
	private const FARM = '/home/users/webmaster/www/farm.wikidebates.org/w';
	private const JOURNAL_DIRECTORY = '/home/users/webmaster/files/wikidebates-updates';

	public static function applies(string $root, string|false $mode): bool {
		return $root === self::FARM && $mode === 'shared';
	}

	public static function pending(): bool {
		return self::pendingAt(self::JOURNAL_DIRECTORY);
	}

	/** Read only existence, including malformed/dangling entries. No auto-clear. */
	public static function pendingAt(string $directory): bool {
		clearstatcache(true, $directory);
		// In the installed Farm this private directory must be observable.
		// An uncertain observation defers optional long work conservatively.
		if (!is_dir($directory) || is_link($directory) ||
			!is_readable($directory) || !is_executable($directory)) {
			return true;
		}
		$pending = $directory . '/pending.json';
		clearstatcache(true, $pending);
		return file_exists($pending) || is_link($pending);
	}
}
