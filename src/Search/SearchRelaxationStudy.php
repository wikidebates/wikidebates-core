<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Offline replay on already verified V2 candidates. Never used by web search. */
final class SearchRelaxationStudy {
	public const MODES = [ 'reference', 'empty-native', 'no-relaxed-debates', 'no-relaxed-arguments', 'no-relaxed' ];

	/**
	 * All semantic sources were requested by the same combined-search policy.
	 * A removed exact title can change semantic eligibility. Such a case needs
	 * a fresh capture, not a replay with fabricated or missing semantic rows.
	 */
	public static function replay( string $query, string $language, array $sources, array $stages,
		string $mode, int $limit = 5 ): array {
		if ( !in_array( $mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown relaxation replay policy.' );
		}
		$removed = [];
		$eligibilityChanged = [];
		$grossSaved = 0.0;
		foreach ( [ 'debates', 'arguments' ] as $group ) {
			$source = $sources[$group];
			if ( !$source['complete'] || !in_array( $source['semantic_status'], [ 'ok', 'skipped' ], true ) ) {
				throw new \InvalidArgumentException( 'Replay requires a healthy source capture.' );
			}
			$before = NativeSearchRanking::shouldUseSemantic( $query, $language, $source['native'], $source['relaxed'] );
			if ( $before !== ( $source['semantic_status'] === 'ok' ) ) {
				throw new \RuntimeException( 'Semantic eligibility does not match capture.' );
			}
			$stage = $stages['lexical.' . $group . '.relaxed'] ?? null;
			$omit = match ( $mode ) {
				'empty-native' => (bool)$source['native'],
				'no-relaxed-debates' => $group === 'debates',
				'no-relaxed-arguments' => $group === 'arguments',
				'no-relaxed' => true,
				default => false,
			};
			if ( $omit && $stage !== null ) {
				$removed[] = $group;
				$grossSaved += $stage['ms'];
				$sources[$group]['relaxed'] = [];
				$after = NativeSearchRanking::shouldUseSemantic( $query, $language, $source['native'], [] );
				if ( $after !== $before ) {
					$eligibilityChanged[] = $group;
				}
			}
		}
		if ( $eligibilityChanged ) {
			return [
				'comparable' => false, 'reason' => 'semantic_eligibility_changed',
				'changed_eligibility' => $eligibilityChanged, 'omitted_groups' => $removed,
			];
		}
		$d = $sources['debates'];
		$a = $sources['arguments'];
		return [
			'comparable' => true, 'omitted_groups' => $removed,
			// Gross measured stage cost, not a predicted or observed new latency.
			'gross_removed_ms' => $grossSaved,
			'debates' => NativeSearchRanking::rankDebates( $query, $language, $d['native'], $d['relaxed'],
				$d['semantic'], $limit ),
			'arguments' => NativeSearchRanking::rankArgumentsV2( $query, $language, $a['native'], $a['relaxed'],
				$a['semantic'], $a['completion'], $limit ),
		];
	}
}
