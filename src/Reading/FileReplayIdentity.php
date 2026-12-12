<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Stable subject comparison for a future, independently authorized replay.
 * This is ONLY a candidate filter: it neither authenticates the old entry
 * nor allows a hit, and must never be used to publish or derive a new file.
 *
 * Deliberately do not compare the publication's runtime contract, deployment
 * epochs or indirect touched timestamp. Those fields remain intact inside
 * the original MAC; security/format compatibility and explicit revocation
 * are separate, mandatory decisions, not consequences of this comparison.
 */
final class FileReplayIdentity {
	public static function sameSubject(array $original, array $current, string $kind): bool {
		$left = self::subject($original, $kind);
		$right = self::subject($current, $kind);
		return $left !== null && $right !== null && $left === $right;
	}

	private static function subject(array $identity, string $kind): ?array {
		$fields = ['format', 'pageid', 'revision', 'touched', 'epoch', 'coreEpoch'];
		if ($kind === 'html') {
			$fields = [...$fields, 'contract', 'skin'];
			if (($identity['format'] ?? null) !== 'WikidebatesReviewedGraphHTML-1' ||
				!in_array($identity['skin'] ?? null, ['vector', 'vector-2022', 'minerva'], true)) {
				return null;
			}
			$contract = $identity['contract'] ?? null;
		} elseif ($kind === 'reading') {
			$fields = [...$fields, 'graphContract', 'sourceEpoch'];
			if (($identity['format'] ?? null) !== 5) {
				return null;
			}
			$contract = $identity['graphContract'] ?? null;
		} else {
			return null;
		}
		if (count($identity) !== count($fields) || array_diff_key(array_fill_keys($fields, true), $identity) ||
			!is_int($identity['pageid']) || $identity['pageid'] < 1 ||
			!is_int($identity['revision']) || $identity['revision'] < 1 ||
			!is_string($identity['touched']) || !preg_match('/\A[0-9]{14}\z/D', $identity['touched']) ||
			!is_string($contract) || !preg_match('/\A[a-f0-9]{64}\z/D', $contract)) {
			return null;
		}
		foreach (['epoch', 'coreEpoch'] as $field) {
			if (!is_string($identity[$field]) && !is_int($identity[$field])) {
				return null;
			}
		}
		if ($kind === 'reading' && $identity['sourceEpoch'] !== null &&
			!is_string($identity['sourceEpoch']) && !is_int($identity['sourceEpoch'])) {
			return null;
		}
		$subject = [$identity['format'], $identity['pageid'], $identity['revision']];
		if ($kind === 'html') {
			$subject[] = $identity['skin'];
		}
		return $subject;
	}
}
