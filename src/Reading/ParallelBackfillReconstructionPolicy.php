<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Scheduling advice only, evaluated again under the real supervisor locks
 * before activation. A completed full sweep is not a cacheability proof.
 * Do not loop over intrinsically uncacheable pages with the same signature.
 */
final class ParallelBackfillReconstructionPolicy {
	private static function terminal(?array $checkpoint): bool {
		return ($checkpoint['state'] ?? null) === 'complete' ||
			(($checkpoint['state'] ?? null) === 'trial-ended' && ($checkpoint['trial'] ?? false) === true);
	}

	public static function validRecovery(mixed $value): bool {
		return is_array($value) && count($value) === 3 &&
			is_string($value['cycle'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $value['cycle']) === 1 &&
			is_string($value['evidence_signature'] ?? null) &&
			preg_match('/\A[a-f0-9]{64}\z/D', $value['evidence_signature']) === 1 &&
			is_int($value['at'] ?? null) && $value['at'] > 0;
	}

	private static function recoveryMatches(?array $recovery, array $history, array $context, int $now): bool {
		return self::validRecovery($recovery) &&
			hash_equals($history['cycle'], $recovery['cycle']) &&
			hash_equals($context['signature'], $recovery['evidence_signature']) &&
			$recovery['at'] > $history['completed_at'] && $recovery['at'] <= $now;
	}

	/**
	 * Preserve recovery proof only for the exact completed reconstruction
	 * and reviewed collector release. Graph epochs can renew normally.
	 * A pair already used for a previous cycle cannot rearm the scheduler.
	 */
	public static function recovery(?array $previous, ?array $checkpoint, string $cacheSignature,
		?array $context, array $rows, array $health, int $now): ?array {
		$history = ParallelBackfillJournal::reconstructionHistory($checkpoint);
		if ($history === null || !hash_equals($history['cache_signature'], $cacheSignature)) { return null; }
		if ($context === null) {
			return self::validRecovery($previous) && $previous['cycle'] === $history['cycle'] &&
				$previous['at'] > $history['completed_at'] && $previous['at'] <= $now ? $previous : null;
		}
		if (!ParallelBackfillRegimePolicy::validContext($context) ||
			($checkpoint['wiki'] ?? null) !== $context['wiki']) { return null; }
		if (self::recoveryMatches($previous, $history, $context, $now)) { return $previous; }
		if (!self::terminal($checkpoint)) { return null; }
		$decision = ParallelBackfillRegimePolicy::recommend('maintenance', $context, $rows, $health, $now);
		if ($decision['reason'] !== 'coverage-restored' || $rows[0]['started_at'] <= $history['completed_at']) {
			return null;
		}
		return ['cycle' => $history['cycle'], 'evidence_signature' => $context['signature'],
			'at' => $rows[1]['finished_at']];
	}

	public static function plan(?array $checkpoint, string $cacheSignature, ?array $context,
		array $rows, array $health, int $now, ?array $recovery): array {
		$answer = static fn(string $action, string $reason): array => ['action' => $action, 'reason' => $reason];
		if (!ParallelBackfillRegimePolicy::validContext($context) || $now < 1 ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $cacheSignature)) {
			return $answer('wait', 'reviewed-context-unavailable');
		}
		if ($checkpoint === null || ($checkpoint['wiki'] ?? null) !== $context['wiki']) {
			return $answer('wait', 'historical-checkpoint-unavailable');
		}
		if (!ParallelBackfillRegimePolicy::healthy($health)) { return $answer('wait', 'resource-pressure-or-unavailable'); }
		if (!self::terminal($checkpoint)) {
			// Never silently restart an old initial fill, manual trial,
			// retired/failed run, or an explicitly stopped scheduled cycle.
			if (($checkpoint['scheduled_reconstruction'] ?? false) !== true ||
				($checkpoint['manual_stop_requested'] ?? false) ||
				!in_array($checkpoint['state'] ?? null, ['running', 'paused'], true) ||
				!isset($checkpoint['reconstruction_cursor_before'])) {
				return $answer('wait', 'explicit-review-required');
			}
			if (!hash_equals($checkpoint['cache_signature'], $cacheSignature)) {
				return $answer('wait', 'reconstruction-signature-changed');
			}
			if ($checkpoint['state'] === 'running' &&
				($checkpoint['heartbeat_at'] > $now || $now - $checkpoint['heartbeat_at'] <= 90)) {
				return $answer('wait', 'supervisor-recently-active');
			}
			// An unfinished range need not remain globally cold, but it
			// still needs the same fresh durability and safety evidence.
			$decision = ParallelBackfillRegimePolicy::recommend('maintenance', $context, $rows, $health, $now);
			if (!in_array($decision['reason'], ['large-observed-gap', 'hysteresis', 'coverage-restored'], true)) {
				return $answer('wait', $decision['reason']);
			}
			return $answer('resume', 'unfinished-scheduled-reconstruction');
		}
		$decision = ParallelBackfillRegimePolicy::recommend('maintenance', $context, $rows, $health, $now);
		if ($decision['reason'] !== 'large-observed-gap') { return $answer('maintenance', $decision['reason']); }
		$history = ParallelBackfillJournal::reconstructionHistory($checkpoint);
		if ($history !== null) {
			if ($history['completed_at'] > $now || $rows[0]['started_at'] <= $history['completed_at']) {
				return $answer('maintenance', 'fresh-post-reconstruction-observations-required');
			}
			if (hash_equals($history['cache_signature'], $cacheSignature)) {
				if (!self::recoveryMatches($recovery, $history, $context, $now) ||
					$rows[0]['started_at'] <= $recovery['at']) {
					return $answer('maintenance', 'already-reconstructed-without-new-loss');
				}
			}
		}
		return $answer('start', 'new-large-observed-gap');
	}
}
