<?php

/** Test-only restoration of the first annotation in the immutable corpus. */
function frozenTitleEffects(array $effects, array $case, string $language, bool $completed): array {
	$retired = array_fill_keys(['Argument page name', "Nom de page d'argument",
		'Debate name', 'Nom de débat'], true);
	$name = ($case['module'] ?? 'Argument') === 'Argument' ?
		($language === 'fr' ? "Nom de page d'argument" : 'Argument page name') :
		($language === 'fr' ? 'Nom de débat' : 'Debate name');
	foreach ($effects['set'] as &$properties) {
		if (array_intersect_key($properties, $retired) !== []) {
			throw new LogicException('Renderer emits retired semantic page title');
		}
		if ($properties === []) {
			throw new LogicException('Renderer attempts an empty semantic write');
		}
		$properties = [$name => $case['title']] + $properties;
	}
	unset($properties);
	// The former title-only argument write is absent altogether. Restore its
	// comparison trace only for successful SMW-enabled argument fixtures.
	// The frozen hash still detects the loss of any other former annotation.
	if ($effects['set'] === [] && $completed &&
		($case['module'] ?? 'Argument') === 'Argument' && ($case['smw'] ?? true)) {
		$effects['set'][] = [$name => $case['title']];
	}
	return $effects;
}
