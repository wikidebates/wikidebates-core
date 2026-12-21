<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Parse explicit success states from the three maintenance commands.
 * Process exit code 0 is necessary but NOT sufficient for acknowledgement:
 * Minerva can return zero even when HTTP is not cacheable.
 */
final class CachePreparationResults {
	/**
	 * Keep useful bounded diagnostics from failed Vector child processes.
	 * Only report our known internal codes, never stderr, raw URLs, titles,
	 * exception messages or arbitrary page output.
	 */
	public static function knownVectorFailure(int $pageId, string $stdout): ?string {
		$report = json_decode(trim($stdout), true);
		if (!is_array($report) || ($report['pageId'] ?? null) !== $pageId) {
			return null;
		}
		$status = $report['state'] ?? null;
		return is_string($status) && in_array($status, [
			'REJECTED_SHORT_OUTPUT',
			'RETRY_PUBLIC_IDENTITY_CHANGED',
			'RETRY_PAGE_CHANGED',
			'WRITE_FAILED',
			'RETRY_MISSING_TOC',
			'RETRY_LEGACY_SHORTDESC',
			'RETRY_REVIEWED_LEGACY_OPTIONS',
			'RETRY_REVIEWED_DISABLED',
			'RETRY_REVIEWED_ORIGIN',
			'RETRY_REVIEWED_TRANSPORT',
			'RETRY_REVIEWED_RESPONSE',
			'RETRY_REVIEWED_COOKIE_CHRONOLOGY',
			'RETRY_REVIEWED_COOKIE_OTHER',
			'RETRY_REVIEWED_COOKIE_UNOBSERVED',
			'RETRY_REVIEWED_GRAPH_PROOF',
			'RETRY_REVIEWED_PARSER_PROOF',
			'RETRY_REVIEWED_PARSER_BLOCKED',
			'RETRY_REVIEWED_RETAINED_FILE',
			'RETRY_REVIEWED_SECURITY_FENCE',
			'RETRY_REVIEWED_PROFILE',
			'RETRY_REVIEWED_PARSER_EXPIRY',
			'RETRY_REVIEWED_PARSER_DEADLINE',
			'RETRY_REVIEWED_NOT_STORED',
			'RETRY_REVIEWED_NO_HEADER',
			'RETRY_REVIEWED_BYPASS'
		], true) ? $status : null;
	}

	/**
	 * @return array{ok:bool,status:string}
	 */
	public static function interpret(string $phase, int $pageId, int $exit, string $stdout): array {
		if ($exit !== 0) {
			return ['ok' => false, 'status' => 'command-exit-' . $exit];
		}
		if ($phase === 'vector') {
			$report = json_decode(trim($stdout), true);
			if (!is_array($report) || ($report['pageId'] ?? null) !== $pageId) {
				return ['ok' => false, 'status' => 'invalid-vector-report'];
			}
			$status = (string)($report['state'] ?? '');
			// REUSED historically meant a local disk check with no GET.
			// The reviewed Vector command currently performs a real GET
			// even on a hit, so retain that distinction for pacing.
			if ($status === 'REUSED' && ($report['mode'] ?? null) === 'reviewed-http') {
				return ['ok' => true, 'status' => 'HTTP_HIT'];
			}
			if ($status === 'LOCAL_HIT') {
				return ['ok' => ($report['mode'] ?? null) === 'reviewed-local', 'status' => 'LOCAL_HIT'];
			}
			return [
				'ok' => in_array($status, ['CREATED', 'REUSED', 'SKIPPED_NONCONTENT', 'SKIPPED_NONPUBLIC',
					'SKIPPED_CACHE_POLICY', 'SKIPPED_REDIRECT_OR_INVALID', 'SKIPPED_SMW_ARTICLE',
					'SKIPPED_FILENAME_TOO_LONG', 'SKIPPED_MISSING_VIEW'], true),
				'status' => $status ?: 'empty-vector-status'
			];
		}
		if ($phase === 'reading') {
			$report = json_decode(trim($stdout), true);
			if (!is_array($report) || ($report['target_page_id'] ?? null) !== $pageId ||
				($report['complete'] ?? null) !== true ||
				!in_array($report['inspected'] ?? null, [0, 1], true)) {
				return ['ok' => false, 'status' => 'invalid-reading-report'];
			}
			if ($report['inspected'] === 0) {
				return ['ok' => true, 'status' => 'not-an-argument'];
			}
			$statuses = (array)($report['statuses'] ?? []);
			// Historical no-HTML skips are retained for legacy mode. A reviewed
			// absence is an explicit retry and must not acknowledge the queue.
			$accepted = ['created', 'already-valid', 'skipped', 'not-cacheable', 'deferred-no-html', 'deferred-reviewed-html'];
			$ok = 0;
			$status = '';
			foreach ($statuses as $name => $count) {
				if (!is_int($count) || $count < 0) {
					return ['ok' => false, 'status' => 'invalid-reading-count'];
				}
				if ($count === 0) { continue; }
				if ($count !== 1 || !in_array($name, $accepted, true) || $ok !== 0) {
					return ['ok' => false, 'status' => 'reading-not-prepared'];
				}
				$ok++;
				$status = $name;
			}
			return ['ok' => $ok === 1 && $status !== 'deferred-reviewed-html',
				'status' => $status ?: 'reading-not-prepared'];
		}
		if ($phase === 'minerva') {
			if (!preg_match('/^Completed ([0-9]+) pages; (\{[^\r\n]*\})$/mD',
				trim($stdout), $match) || (int)$match[1] !== 1) {
				return ['ok' => false, 'status' => 'invalid-minerva-report'];
			}
			$stats = json_decode($match[2], true);
			if (!is_array($stats)) {
				return ['ok' => false, 'status' => 'invalid-minerva-json'];
			}
			$nonzero = [];
			foreach ($stats as $name => $count) {
				if ($name === 'bypassReasons') { continue; }
				if (!is_int($count) || $count < 0) {
					return ['ok' => false, 'status' => 'invalid-minerva-count'];
				}
				if ($count > 0) { $nonzero[$name] = $count; }
			}
			if ($nonzero === ['HIT' => 1] || $nonzero === ['MISS' => 1] ||
				$nonzero === ['LOCAL_HIT' => 1]) {
				return ['ok' => true, 'status' => (string)array_key_first($nonzero)];
			}
			// SMW's own ArticleFromTitle handler replaces our mobile adapter on
			// Property and Concept pages. The Minerva CLI verifies this locally
			// without HTTP; only this explicit safe skip may advance the cursor.
			if ($nonzero === ['SKIPPED_SMW_ARTICLE' => 1]) {
				return ['ok' => true, 'status' => 'SKIPPED_SMW_ARTICLE'];
			}
			// Flow boards deliberately have zero parser-cache lifetime and cannot
			// produce a persistent anonymous Minerva snapshot. The CLI verifies
			// their exact page content model without issuing a mobile HTTP GET.
			if ($nonzero === ['SKIPPED_FLOW_BOARD' => 1]) {
				return ['ok' => true, 'status' => 'SKIPPED_FLOW_BOARD'];
			}
			if ($nonzero === ['BYPASS' => 1]) {
				$reasons = $stats['bypassReasons'] ?? [];
				// Only a single well-formed diagnostic reason is safe to include in reports.
				if (is_array($reasons) && count($reasons) === 1) {
					$reason = (string)array_key_first($reasons);
					if (($reasons[$reason] ?? null) === 1 &&
						preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $reason)) {
						// Explicit policy exclusions can complete. A Set-Cookie response
						// cannot be stored in a shared anonymous HTML cache, so treating
						// that refusal as a safe skip avoids pinning the daily cursor.
						// Never accept storage errors, busy locks or unknown headers.
						$safe = in_array($reason, [
							'not-public', 'parser-expiry', 'extension-veto', 'page', 'redirect',
							'header-set-cookie'
						], true);
						return ['ok' => $safe, 'status' => 'BYPASS-' . $reason];
					}
				}
				return ['ok' => false, 'status' => 'BYPASS-invalid-reason'];
			}
			// A successful prewarm process can still receive an HTTP error, a
			// CDN response without the diagnostic header, or an unknown header.
			// Preserve only a bounded, known state; never leak response bodies or URLs.
			if (count($nonzero) === 1) {
				$state = (string)array_key_first($nonzero);
				if ($nonzero[$state] === 1 && (
					in_array($state, ['NO_HEADER', 'UNKNOWN_HEADER'], true) ||
					preg_match('/\AHTTP_[1-5][0-9]{2}\z/D', $state)
				)) {
					return ['ok' => false, 'status' => $state];
				}
			}
			return ['ok' => false, 'status' => 'minerva-not-prepared'];
		}
		throw new \InvalidArgumentException('Unknown cache preparation phase');
	}
}
