<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Independent administrative security approval for existing files. Ordinary
 * releases keep the same security epoch. A security revocation advances it
 * and withdraws predecessor approvals. Runtime digests are NOT security
 * epochs. False retains the historical exact-identity policy.
 *
 * V1 migration approves the original contract/epoch tuple for this security
 * epoch. New V2 publications authenticate the epoch in their own envelope.
 * This class does not authorize serving, check SQL or certify a renderer.
 */
final class FileReplayPolicy {
	public const CONFIG = 'WikidebatesNativeGraphFileReplayReview';

	private static function digest(mixed $value): bool {
		return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
	}

	public static function epoch(mixed $review): ?string {
		if (!is_array($review) || count($review) !== 2 ||
			!self::digest($review['security_epoch'] ?? null) ||
			!is_array($review['legacy_sources'] ?? null) || count($review['legacy_sources']) > 128) {
			return null;
		}
		foreach ($review['legacy_sources'] as $source => $epoch) {
			if (!self::digest($source) || !self::digest($epoch)) { return null; }
		}
		return $review['security_epoch'];
	}

	/** Administrative migration identifier; never a new file signature. */
	public static function legacySource(array $identity, string $kind): ?string {
		if (!FileReplayIdentity::sameSubject($identity, $identity, $kind)) { return null; }
		$source = $kind === 'html'
			? [$identity['contract'], $identity['coreEpoch'], $identity['epoch']]
			: [$identity['graphContract'], $identity['coreEpoch'], $identity['epoch'], $identity['sourceEpoch']];
		try {
			return hash('sha256', json_encode(['wikidebates-legacy-file-source-v1', $kind, $source],
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		} catch (\Throwable $error) {
			return null;
		}
	}

	/** Called only after authenticating the original MAC. */
	public static function acceptsSeal(mixed $review, array $entry, string $kind): bool {
		$version = $entry['retention']['version'] ?? null;
		if ($review === false) { return $version === 1; }
		$epoch = self::epoch($review);
		if ($epoch === null) { return false; }
		if ($version === 2 || $version === 3) { return ($entry['retention']['security_epoch'] ?? null) === $epoch; }
		if ($version !== 1 || !is_array($entry['identity'] ?? null)) { return false; }
		$source = self::legacySource($entry['identity'], $kind);
		return $source !== null && ($review['legacy_sources'][$source] ?? null) === $epoch;
	}

	/**
	 * Software releases, not arbitrary dependency touches. Until complete
	 * incorporated-source visibility is established, preserve touched and
	 * every physical generation guard.
	 */
	public static function permitsIdentityChange(mixed $review, array $original, array $current, string $kind): bool {
		return self::epoch($review) !== null &&
			FileReplayIdentity::sameSubject($original, $current, $kind) &&
			$original['touched'] === $current['touched'];
	}
}
