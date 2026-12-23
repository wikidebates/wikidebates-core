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
	public const INDIRECT_CONFIG = 'WikidebatesNativeGraphIndirectFileRetention';
	public const DEADLINE_CONFIG = 'WikidebatesNativeGraphIndependentFileDeadline';

	/**
	 * Independent explicit approval of ALL incorporated sources in the
	 * deployed renderer, including sources outside native ParserOutput.
	 * The approval is the current security epoch, not a software digest.
	 * Keep hard invalidations active even during temporary read shutdowns.
	 */
	public static function indirectEnabled(): bool {
		try {
			$config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
			$approval = $config->get(self::INDIRECT_CONFIG);
			$epoch = self::epoch($config->get(self::CONFIG));
			$store = \MediaWiki\Extension\MinervaFileCache\Store::class;
			$hooks = \MediaWiki\Extension\MinervaFileCache\Hooks::class;
			return $epoch !== null && $approval === $epoch &&
				defined($store . '::INDIRECT_GENERATION_VERSION') &&
				constant($store . '::INDIRECT_GENERATION_VERSION') === 1 &&
				is_callable([$hooks, 'invalidateTitle']);
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Publication-only opt-in for the independently reviewed global policy.
	 * An existing original deadline is immutable; security revocation still
	 * withdraws the epoch and all affected original seals.
	 */
	public static function independentDeadlineEnabled(): bool {
		try {
			$config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
			$epoch = self::epoch($config->get(self::CONFIG));
			return $epoch !== null && $config->get(self::DEADLINE_CONFIG) === $epoch &&
				$config->get(GraphFileRetention::CONFIG) === true && self::indirectEnabled();
		} catch (\Throwable $error) {
			return false;
		}
	}

	/** Original fresh-publication deadline, not the independent file TTL. */
	public static function sourceDeadline(array $entry): ?int {
		$expires = $entry['expires'] ?? null;
		if (!is_int($expires)) { return null; }
		if (!array_key_exists('publication_source_expires', $entry)) { return $expires; }
		$source = $entry['publication_source_expires'];
		return is_int($source) && is_int($entry['created'] ?? null) &&
			$entry['created'] < $source && $source < $expires ? $source : null;
	}

	/**
	 * Shared scope for indirect purges and mandatory hard event handlers.
	 * The old companion's main-only behavior remains safe during transition.
	 */
	public static function indirectForTitle($title): bool {
		return $title && $title->canExist() && self::indirectEnabled();
	}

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

	/**
	 * A bounded pilot approves the exact original subject and its touch
	 * timestamp. It is not a wiki-wide review, an indirect approval, a
	 * profile V2 approval or a fresh-render proof.
	 */
	public static function scopeDigest(string $page, array $identity): ?string {
		$id = $identity['pageid'] ?? null;
		$revision = $identity['revision'] ?? null;
		$touched = $identity['touched'] ?? null;
		if ($page === '' || strlen($page) > 512 || !is_int($id) || $id < 1 ||
			!is_int($revision) || $revision < 1 || !is_string($touched) ||
			!preg_match('/\A[0-9]{14}\z/D', $touched)) {
			return null;
		}
		try {
			return hash('sha256', json_encode(['wikidebates-file-replay-pilot-v1',
				$page, $id, $revision, $touched], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		} catch (\Throwable $error) {
			return null;
		}
	}

	private static function scopedBase(mixed $review): ?array {
		if (!is_array($review) || count($review) !== 3 ||
			!is_array($review['scope'] ?? null) || !array_is_list($review['scope']) ||
			$review['scope'] === [] || count($review['scope']) > 256 ||
			($review['legacy_sources'] ?? null) !== []) {
			return null;
		}
		foreach ($review['scope'] as $digest) {
			if (!self::digest($digest)) { return null; }
		}
		if (count(array_unique($review['scope'])) !== count($review['scope'])) { return null; }
		$base = $review;
		unset($base['scope']);
		return self::epoch($base) !== null ? $base : null;
	}

	/** For capability checks only; epoch() remains the wiki-wide gate. */
	public static function configured(mixed $review): bool {
		return self::epoch($review) !== null || self::scopedBase($review) !== null;
	}

	/**
	 * Outside a valid pilot preserve the existing false/V1 policy. An
	 * invalid pilot descriptor is not equivalent to an absent descriptor.
	 * No SQL, no new authority and no change to publication envelope bytes.
	 */
	public static function forSubject(mixed $review, string $page, array $identity): mixed {
		if (!is_array($review) || !array_key_exists('scope', $review)) { return $review; }
		$base = self::scopedBase($review);
		$digest = self::scopeDigest($page, $identity);
		if ($base === null || $digest === null) { return []; }
		return in_array($digest, $review['scope'], true) ? $base : false;
	}

	/** Only after MAC authentication. A scoped approval never migrates V1/V2. */
	public static function acceptsSubjectSeal(mixed $review, array $entry, string $kind,
		string $page, array $identity): bool {
		$effective = self::forSubject($review, $page, $identity);
		if (is_array($review) && array_key_exists('scope', $review) && $effective !== false &&
			($entry['retention']['version'] ?? null) !== 3) {
			return false;
		}
		return self::acceptsSeal($effective, $entry, $kind);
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
	 * Only the caller which has authenticated a V3 source-bearing seal,
	 * validated its live sources and checked the explicit indirect review
	 * may pass sourceRetention=true. Own revision and variant stay exact.
	 */
	public static function permitsIdentityChange(mixed $review, array $original, array $current, string $kind,
		bool $sourceRetention = false): bool {
		return self::epoch($review) !== null &&
			FileReplayIdentity::sameSubject($original, $current, $kind) &&
			($sourceRetention || $original['touched'] === $current['touched']);
	}
}
