<?php

/**
 * Test-only comparison with frozen pre-retirement fingerprints.
 * Assert the actual output has no retired properties or queries before
 * reconstructing the historical trace. Never use this for rendering or timing.
 */
function frozenNumberEffects(array $effects, array $lookups, string $language): array {
	$names = [
		'Argument page name' => 'Argument number',
		"Nom de page d'argument" => "Numéro d'argument",
		'Debate name' => 'Debate number',
		'Nom de débat' => 'Numéro de débat',
	];
	$retired = array_fill_keys(array_values($names), true);
	foreach ($effects['set'] as &$properties) {
		if (array_intersect_key($properties, $retired) !== []) {
			throw new LogicException('Renderer emits retired semantic page numbers');
		}
		$legacy = [];
		foreach ($properties as $key => $value) {
			$legacy[$key] = $value;
			if (isset($names[$key])) {
				// The frozen standalone fixtures always have page ID 42.
				$legacy[$names[$key]] = '42';
			}
		}
		$properties = $legacy;
	}
	unset($properties);
	foreach ($effects['ask'] as $query) {
		foreach ($retired as $property => $_) {
			if (str_contains(implode("\n", $query), '[[' . $property . '::')) {
				throw new LogicException('Renderer queries a retired semantic page number');
			}
		}
	}
	// The index and ID come from the actual native lookup, not the fixture's expectation.
	$debate = $language === 'fr' ? 'Numéro de débat' : 'Debate number';
	$argument = $language === 'fr' ? "Numéro d'argument" : 'Argument number';
	foreach (array_reverse($lookups) as $lookup) {
		$id = $lookup['id'];
		$query = [1 => '[[' . $debate . '::' . $id . ']] OR [[' . $argument . '::' . $id . ']]',
			2 => 'limit=1', 3 => 'link=none'];
		array_splice($effects['ask'], $lookup['offset'], 0, [$query]);
	}
	return $effects;
}
