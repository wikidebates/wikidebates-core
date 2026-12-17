<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Reconstruction scheduling only. Never substitutes for cache admission.
 */
final class ReconstructionGraphWindow {
	public static function open(array $expected, bool $rollGeneration): ?\Closure {
		if (!$rollGeneration) {
			return GraphPreparationWindow::open($expected);
		}
		$fence = GraphPreparationWindow::capture();
		if (!self::matchesExpected($fence, $expected, true)) {
			return null;
		}
		// Recheck the exact selected generation, then pin it for this page.
		return GraphPreparationWindow::open($fence);
	}

	public static function matchesExpected(?array $fence, array $expected, bool $rollGeneration): bool {
		return $fence !== null && ($rollGeneration
			? isset($fence['contract'], $expected['contract']) && $fence['contract'] === $expected['contract']
			: $fence === $expected);
	}
}
