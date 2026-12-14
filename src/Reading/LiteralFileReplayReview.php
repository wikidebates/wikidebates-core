<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;

/**
 * Independent class authority. The V3 envelope authenticates a domain-separated
 * epoch; old pilot and global epochs are never implicitly class approvals.
 * A read approval can outlive a compatible software release. New publication
 * additionally needs an exact reviewed renderer/model descriptor.
 */
final class LiteralFileReplayReview {
	public const CONFIG = 'WikidebatesNativeGraphLiteralFileClassReview';

	private static function digest(mixed $value): bool {
		return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
	}

	private static function model(mixed $model): bool {
		return is_array($model) && FileTransclusionWitness::valid([$model]) &&
			$model['namespace'] === 10 && $model['title'] === 'Argument';
	}

	/** Pure descriptor check. False remains the default; no global or indirect approval. */
	public static function validated(mixed $value, string $language, mixed $base, mixed $indirect): ?array {
		if ($language !== 'fr' || $indirect !== false ||
			($base !== false && (!FileReplayPolicy::configured($base) || FileReplayPolicy::epoch($base) !== null)) ||
			!is_array($value) || count($value) !== 2 ||
			!self::digest($value['security_epoch'] ?? null) || !array_key_exists('publication', $value)) {
			return null;
		}
		$p = $value['publication'];
		if ($p !== false && (!is_array($p) || count($p) !== 5 ||
			!self::digest($p['graph_contract'] ?? null) || !self::digest($p['environment_sha256'] ?? null) ||
			!self::digest($p['review_sha256'] ?? null) || !self::digest($p['model_sha256'] ?? null) ||
			!self::model($p['model'] ?? null))) {
			return null;
		}
		$epoch = hash('sha256', 'wikidebates-file-class-epoch-v1:' . LiteralArgumentFileClass::NAME .
			':' . $value['security_epoch']);
		if (is_array($base) && ($base['security_epoch'] ?? null) === $epoch) { return null; }
		return ['epoch' => $epoch, 'publication' => $p];
	}

	private static function configured($config): ?array {
		try {
			$value = $config->get(self::CONFIG);
			if ($value === false) { return null; }
			return self::validated($value, $config->get('LanguageCode'),
				$config->get(FileReplayPolicy::CONFIG), $config->get(FileReplayPolicy::INDIRECT_CONFIG));
		} catch (\Throwable $error) { return null; }
	}

	/** Cheap read-side policy: no source text, environment scan or SQL. */
	public static function readBase($config): ?array {
		$review = self::configured($config);
		return $review === null ? null : ['security_epoch' => $review['epoch'], 'legacy_sources' => []];
	}

	/** Only called after authenticating the original MAC; never confers read permission. */
	public static function forAuthenticatedEntry($config, array $entry, string $kind, int $namespace): ?array {
		if ($namespace !== 0 || ($entry['retention']['version'] ?? null) !== 3) { return null; }
		$base = self::readBase($config);
		if ($base === null || ($entry['retention']['security_epoch'] ?? null) !== $base['security_epoch']) {
			return null;
		}
		$sources = $entry['retention']['transclusions'] ?? null;
		if (!is_array($sources) || count($sources) !== 1 || !self::model($sources[0] ?? null)) {
			return null;
		}
		if ($kind === 'reading') {
			// The first class does not certify direct API parses or profile
			// equivalence. Only the exact original HTML derivation is covered.
			$proof = $entry['metadata']['_graph_html'] ?? null;
			if (!is_array($proof) || array_key_exists('profile', $proof) ||
				($entry['metadata']['_graph_cache'] ?? null) !== null ||
				($proof['stamp']['reason'] ?? null) !== 'page-view') {
				return null;
			}
		} elseif ($kind !== 'html') {
			return null;
		}
		return $base;
	}

	/**
	 * New publication only. The independently supplied review_sha256 records
	 * an external full renderer review; it is not inferred from the current
	 * code or a passing lexical predicate.
	 */
	public static function publication($config, array $identity, string $kind): ?array {
		try {
			$review = self::configured($config);
			$p = $review['publication'] ?? false;
			if ($p === false || !in_array($kind, ['html', 'reading'], true) ||
				($identity[$kind === 'html' ? 'contract' : 'graphContract'] ?? null) !== $p['graph_contract'] ||
				GraphReadReview::configuredContract('fr') !== $p['graph_contract'] ||
				GraphHtmlProfile::environmentDigest($config) !== $p['environment_sha256']) {
				return null;
			}
			return $review;
		} catch (\Throwable $error) { return null; }
	}

	/**
	 * Admission-only signature for the reviewed MAIN reconstruction frontier
	 * and passive coverage observations. Do not bind a freeze or renewal of
	 * the publication descriptor when the approved read epoch is unchanged.
	 */
	public static function admissionState($config): array {
		$base = $config->get(FileReplayPolicy::CONFIG);
		$indirect = $config->get(FileReplayPolicy::INDIRECT_CONFIG);
		$class = $config->get(self::CONFIG);
		$vector = GraphHtmlProfile::standardVectorEnabled($config);
		$transition = $config->get(GraphHtmlProfile::TRANSITION_CONFIG);
		if ($base === false && $indirect === false && $class === false &&
			!$vector && $transition === false) { return []; }
		if ($base !== false && !FileReplayPolicy::configured($base)) {
			throw new \RuntimeException('Invalid file replay review');
		}
		if ($indirect !== false && ($indirect !== FileReplayPolicy::epoch($base) || !self::digest($indirect))) {
			throw new \RuntimeException('Invalid indirect review');
		}
		if (is_array($base)) {
			if (isset($base['scope'])) { sort($base['scope'], SORT_STRING); }
			ksort($base['legacy_sources'], SORT_STRING);
			ksort($base, SORT_STRING);
		}
		$classBase = $class === false ? null : self::readBase($config);
		if ($class !== false && $classBase === null) {
			throw new \RuntimeException('Invalid literal file class review');
		}
		$state = ['base' => $base, 'indirect' => $indirect,
			'class_epoch' => $classBase['security_epoch'] ?? false,
			'retention' => $config->get(GraphFileRetention::CONFIG) === true];
		// These settings change the effective canonical key or which original
		// file may be admitted. Bind them even when the graph contract is unchanged.
		// Preserve historical signatures when both settings are disabled.
		if ($vector) { $state['standard_vector'] = true; }
		if ($transition !== false) {
			// Source lists are sets. Normalize their order without repairing
			// malformed descriptors or treating this signature as authorization.
			if (is_array($transition) && is_array($transition['sources'] ?? null)) {
				foreach ($transition['sources'] as $skin => $sources) {
					if (is_array($sources) && array_is_list($sources) &&
						count(array_filter($sources, 'is_string')) === count($sources)) {
						sort($sources, SORT_STRING);
						$transition['sources'][$skin] = $sources;
					}
				}
				ksort($transition['sources'], SORT_STRING);
				if (is_array($transition['scope'] ?? null) && array_is_list($transition['scope']) &&
					count(array_filter($transition['scope'], 'is_string')) === count($transition['scope'])) {
					sort($transition['scope'], SORT_STRING);
				}
				ksort($transition, SORT_STRING);
			}
			$state['profile_transition'] = $transition;
		}
		return $state;
	}
}
