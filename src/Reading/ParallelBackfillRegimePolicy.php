<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Read-only scheduling advice from two complete, context-bound coverage
 * observations. No admission authority, cursor updates or subprocesses.
 * A missing HTML snapshot is a candidate gap, not proof it is cacheable.
 */
final class ParallelBackfillRegimePolicy {
	private const WIKIS = ['frwikidebates', 'enwikidebates'];
	private const MAX_POPULATION = 100000;
	private const SAMPLE_SIZE = 200;
	private const MIN_DURABILITY_ADMISSIONS = 10;

	/**
	 * Context must come from the current reviewed runtime. Observations must
	 * come from a trusted collector, which checks the context before and
	 * after each sample. Schema validation cannot establish provenance.
	 *
	 * @return array<string,mixed>
	 */
	public static function recommend(
		string $current, ?array $context, array $observations, array $health, int $now
	): array {
		$fallback = static fn(string $reason, array $details = []): array =>
			['regime' => 'maintenance', 'reason' => $reason, 'execution_authorized' => false] + $details;
		if (!in_array($current, ['maintenance', 'massive'], true)) {
			return $fallback('invalid-current-regime');
		}
		if (!self::validContext($context) || $now < 1) {
			return $fallback('reviewed-context-unavailable');
		}
		if (!array_is_list($observations) || count($observations) !== 2 ||
			!is_array($observations[0]) || !is_array($observations[1])) {
			return $fallback('two-observations-required');
		}
		[$first, $last] = $observations;
		$a = self::observe($first, $context, $now);
		$b = self::observe($last, $context, $now);
		if ($a === null || $b === null ||
			$first['context']['graph_epoch'] > $last['context']['graph_epoch'] ||
			($first['mobile_profile'] ?? 'exact') !== ($last['mobile_profile'] ?? 'exact') ||
			$last['started_at'] < $first['finished_at'] + 60 ||
			$now - $last['finished_at'] > 300 || $first['seed'] === $last['seed']) {
			return $fallback('invalid-stale-or-repeated-observation');
		}
		$details = ['observations' => [$a, $b],
			'note' => 'Main-namespace sampled estimates; not a census or visitor HIT rate.'];
		if (abs($a['population'] - $b['population']) > max(10, $a['population'] * 0.05)) {
			return $fallback('population-changed', $details);
		}
		if ($a['uncertain_fraction_upper'] > 0.05 || $b['uncertain_fraction_upper'] > 0.05) {
			return $fallback('admission-uncertain', $details);
		}
		foreach (self::WIKIS as $wiki) {
			$before = $first['queues'][$wiki];
			$after = $last['queues'][$wiki];
			if ($after - $before > max(50, $before * 0.10)) {
				return $fallback('edit-queue-growing', $details);
			}
		}
		if (!self::healthy($health)) {
			return $fallback('resource-pressure-or-unavailable', $details);
		}
		// A cold or strict-only installation must keep ordinary maintenance
		// until two reviewed samples demonstrate source-independent replay.
		if (!$a['durability_ready'] || !$b['durability_ready']) {
			return $fallback('durability-not-proven', $details);
		}
		// A completed reconstruction is not evidence that its files last.
		// Do not rearm on ordinary admission coverage alone.
		if ($a['durable_fraction'] >= 0.90 && $b['durable_fraction'] >= 0.90 &&
			$a['argument_durable_fraction'] >= 0.90 && $b['argument_durable_fraction'] >= 0.90) {
			return $fallback('coverage-restored', $details);
		}
		$enter = $a['candidate_gap_fraction_lower'] >= 0.60 && $b['candidate_gap_fraction_lower'] >= 0.60 &&
			$a['estimated_candidate_gaps_lower'] >= 1000 && $b['estimated_candidate_gaps_lower'] >= 1000;
		return [
			'regime' => $enter ? 'massive' : $current,
			'reason' => $enter ? 'large-observed-gap' : 'hysteresis',
			'execution_authorized' => false
		] + $details;
	}

	/** Validate persisted evidence with the same rules as scheduling advice. */
	public static function acceptsObservation(array $row, ?array $context, int $now): bool {
		return self::validContext($context) && $now > 0 && self::observe($row, $context, $now) !== null;
	}

	public static function validContext(?array $context): bool {
		return $context !== null && count($context) === 3 &&
			in_array($context['wiki'] ?? null, self::WIKIS, true) &&
			is_string($context['signature'] ?? null) &&
			preg_match('/\A[a-f0-9]{64}\z/D', $context['signature']) === 1 &&
			is_int($context['graph_epoch'] ?? null) && $context['graph_epoch'] > 0;
	}

	public static function healthy(array $health): bool {
		$load = $health['load_1m'] ?? null;
		return is_int($health['cpu_capacity'] ?? null) && $health['cpu_capacity'] >= 5 &&
			(is_int($load) || is_float($load)) && is_finite((float)$load) && $load >= 0 && $load <= 4 &&
			is_int($health['available_mb'] ?? null) && $health['available_mb'] >= 2048 &&
			is_int($health['database_ms'] ?? null) && $health['database_ms'] >= 0 && $health['database_ms'] <= 500;
	}

	private static function observe(array $row, array $context, int $now): ?array {
		$observed = $row['context'] ?? null;
		if (!is_array($observed) || !self::validContext($observed) ||
			$observed['wiki'] !== $context['wiki'] ||
			!hash_equals($context['signature'], $observed['signature']) ||
			// A completed sample is historical statistical evidence, not a render
			// permit. Ordinary newer clean generations do not erase it.
			$observed['graph_epoch'] > $context['graph_epoch'] ||
			($row['mode'] ?? null) !== 'html' || ($row['complete'] ?? null) !== true ||
			($row['profile_aware'] ?? null) !== true ||
			!is_string($row['seed'] ?? null) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $row['seed']) ||
			!is_int($row['started_at'] ?? null) || !is_int($row['finished_at'] ?? null) ||
			$row['started_at'] < max(1, $now - 1800) || $row['finished_at'] > $now ||
			$row['finished_at'] < $row['started_at'] ||
			$row['finished_at'] - $row['started_at'] > 300 ||
			!is_array($row['groups'] ?? null) || count($row['groups']) !== 2 ||
			!is_array($row['queues'] ?? null) || count($row['queues']) !== 2) {
			return null;
		}
		foreach (self::WIKIS as $wiki) {
			if (!self::countValue($row['queues'][$wiki] ?? null, 1000000)) {
				return null;
			}
		}
		$mobileProfile = $row['mobile_profile'] ?? 'exact';
		if (!in_array($mobileProfile, ['exact', 'standard'], true)) { return null; }
		$population = 0;
		$admitted = 0.0;
		$gaps = 0.0;
		$uncertain = 0.0;
		$durable = 0.0;
		$argumentDurable = null;
		$ready = false;
		$durabilityComplete = true;
		foreach (['arguments', 'other'] as $group) {
			$variants = $mobileProfile === 'standard' ? ['vector', 'minerva'] :
				['vector', 'minerva_android', 'minerva_iphone'];
			if ($group === 'arguments') { $variants[] = 'reading'; }
			$data = $row['groups'][$group] ?? null;
			$sample = is_array($data) ? self::stratum($data, $variants) : null;
			if ($sample === null) { return null; }
			$population += $sample['population'];
			$admitted += $sample['admitted'];
			$gaps += $sample['gaps'];
			$uncertain += $sample['uncertain'];
			$proof = self::durabilityStratum($data, $variants);
			if ($proof === null) {
				$durabilityComplete = false;
			} else {
				$selected = $data['selected'];
				$fraction = $selected > 0 ? $proof['joint'] / $selected : 0.0;
				$durable += $sample['population'] * $fraction;
				if ($group === 'arguments') {
					$argumentDurable = $fraction;
					$ready = $proof['ready'];
				}
			}
		}
		if ($population < 1 || $population > self::MAX_POPULATION) { return null; }
		return [
			'population' => $population,
			'admitted_fraction' => $admitted / $population,
			'durable_fraction' => $durabilityComplete ? $durable / $population : null,
			'argument_durable_fraction' => $durabilityComplete ? $argumentDurable : null,
			'durability_ready' => $durabilityComplete && $ready,
			'candidate_gap_fraction_lower' => $gaps / $population,
			'uncertain_fraction_upper' => $uncertain / $population,
			'estimated_candidate_gaps_lower' => (int)floor($gaps)
		];
	}

	/**
	 * Reconcile the new aggregate schema with actual admitted snapshots.
	 * Old or malformed evidence never permits an automatic full sweep.
	 * For each argument variant, require at least ten admitted snapshots,
	 * at least 90% durable among those admissions, and an original file
	 * that actually crossed its source deadline. A newly derived fragment
	 * created after the source expired does not meet the last condition.
	 * This is a conservative scheduling gate, not a population guarantee.
	 */
	private static function durabilityStratum(array $data, array $variants): ?array {
		$proofs = $data['admitted_durability'] ?? null;
		$joint = $data['durable_joint'] ?? null;
		$all = $data['joint']['all-admitted'];
		if (!is_array($proofs) || array_diff(array_keys($proofs), $variants) ||
			!is_array($joint) || count($joint) !== 2 ||
			!self::countValue($joint['all-durable'] ?? null, $all) ||
			!self::countValue($joint['all-durable-source-elapsed'] ?? null, $joint['all-durable'])) {
			return null;
		}
		$states = ['strict-only', 'legacy-seal', 'v3-no-separation', 'unclassified',
			'independent-pending', 'independent-elapsed', 'derived-pending', 'derived-elapsed', 'derived-after-source'];
		$ready = true;
		$durableSum = $elapsedSum = 0;
		foreach ($variants as $variant) {
			$admitted = $data['variants'][$variant]['admitted'] ?? 0;
			$counts = $proofs[$variant] ?? [];
			if (!is_array($counts) || array_diff(array_keys($counts), $states)) { return null; }
			foreach ($counts as $value) {
				if (!self::countValue($value, $admitted)) { return null; }
			}
			if (array_sum($counts) !== $admitted) { return null; }
			$derived = ($counts['derived-pending'] ?? 0) + ($counts['derived-elapsed'] ?? 0) +
				($counts['derived-after-source'] ?? 0);
			if ($variant !== 'reading' && $derived !== 0) { return null; }
			$crossed = ($counts['independent-elapsed'] ?? 0) + ($counts['derived-elapsed'] ?? 0);
			$elapsed = $crossed + ($counts['derived-after-source'] ?? 0);
			$durable = $elapsed + ($counts['independent-pending'] ?? 0) + ($counts['derived-pending'] ?? 0);
			if ($joint['all-durable'] > $durable || $joint['all-durable-source-elapsed'] > $elapsed) {
				return null;
			}
			$durableSum += $durable;
			$elapsedSum += $elapsed;
			$ready = $ready && $admitted >= self::MIN_DURABILITY_ADMISSIONS &&
				10 * $durable >= 9 * $admitted && $crossed > 0;
		}
		$maximumOutsideIntersection = (count($variants) - 1) * $data['checked'];
		if ($joint['all-durable'] < $durableSum - $maximumOutsideIntersection ||
			$joint['all-durable-source-elapsed'] < $elapsedSum - $maximumOutsideIntersection) {
			return null;
		}
		return ['joint' => $joint['all-durable'], 'ready' => $ready];
	}

	private static function countValue(mixed $value, int $maximum): bool {
		return is_int($value) && $value >= 0 && $value <= $maximum;
	}

	/**
	 * Joint admission is observed per page. Marginal proof-refused counts
	 * are only a union upper bound; subtract that bound, not an assumed
	 * number of distinct refused pages. Unknown and excluded pages remain
	 * in the denominator rather than making incomplete samples look better.
	 *
	 * @param string[] $variants
	 */
	private static function stratum(array $data, array $variants): ?array {
		foreach (['population', 'selected', 'checked', 'excluded_or_changed'] as $key) {
			if (!self::countValue($data[$key] ?? null, self::MAX_POPULATION)) { return null; }
		}
		$n = $data['population'];
		$selected = $data['selected'];
		$checked = $data['checked'];
		$excluded = $data['excluded_or_changed'];
		if ($selected !== min(self::SAMPLE_SIZE, $n) || $checked + $excluded !== $selected ||
			!is_array($data['joint'] ?? null) || count($data['joint']) !== 4 ||
			!is_array($data['variants'] ?? null)) {
			return null;
		}
		$joint = $data['joint'];
		foreach (['all-admitted', 'some-admitted', 'none-admitted', 'uncertain'] as $state) {
			if (!self::countValue($joint[$state] ?? null, $checked)) { return null; }
		}
		if (array_sum($joint) !== $checked) { return null; }
		if ($checked === 0) {
			if ($data['variants'] !== []) { return null; }
			return ['population' => $n, 'admitted' => 0.0, 'gaps' => 0.0, 'uncertain' => (float)$n];
		}
		if (count($data['variants']) !== count($variants)) { return null; }
		$proofUpper = 0;
		$unknownUpper = 0;
		$admittedSum = 0;
		$states = ['admitted', 'missing', 'invalid', 'proof-refused', 'busy', 'unavailable'];
		foreach ($variants as $variant) {
			$counts = $data['variants'][$variant] ?? null;
			if (!is_array($counts) || array_diff(array_keys($counts), $states)) { return null; }
			foreach ($counts as $value) {
				if (!self::countValue($value, $checked)) { return null; }
			}
			$admitted = $counts['admitted'] ?? 0;
			$unknown = ($counts['busy'] ?? 0) + ($counts['unavailable'] ?? 0);
			if (array_sum($counts) !== $checked || $admitted < $joint['all-admitted'] ||
				$admitted > $checked - $joint['none-admitted'] || $unknown > $joint['uncertain'] ||
				($counts['proof-refused'] ?? 0) > $checked - $joint['all-admitted']) {
				return null;
			}
			$admittedSum += $admitted;
			$proofUpper += $counts['proof-refused'] ?? 0;
			$unknownUpper += $unknown;
		}
		$required = count($variants);
		if ($unknownUpper < $joint['uncertain'] ||
			$admittedSum < $required * $joint['all-admitted'] + $joint['some-admitted'] ||
			$admittedSum > $required * $joint['all-admitted'] +
				($required - 1) * ($joint['some-admitted'] + $joint['uncertain'])) {
			return null;
		}
		$gapLower = max(0, $joint['some-admitted'] + $joint['none-admitted'] - $proofUpper);
		$uncertainUpper = min($selected, $excluded + $joint['uncertain'] + $proofUpper);
		$weight = $n / $selected;
		return ['population' => $n, 'admitted' => $weight * $joint['all-admitted'],
			'gaps' => $weight * $gapLower, 'uncertain' => $weight * $uncertainUpper];
	}
}
