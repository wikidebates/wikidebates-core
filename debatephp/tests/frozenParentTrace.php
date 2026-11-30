<?php

/**
 * Test-only projection into the immutable pre-cleanup oracle's query syntax.
 * The actual query is exercised separately against the real SMW store and
 * the raw renderer boundary. Do not use this in production or for new tests.
 */
function frozenParentTrace(array $query): array {
	$condition = $query[1] ?? null;
	if (!is_string($condition) || !str_starts_with($condition, '[[')) {
		return $query;
	}
	// Match only the old two parent relation pairs, with the same options.
	if (array_keys($query) === [1, 2, 3, 4, 5] &&
		$query[4] === 'limit=200' && $query[5] === 'link=none' &&
		((str_ends_with($query[2], '=pro') && str_ends_with($query[3], '=con')) ||
			(str_ends_with($query[2], '=justif') && str_ends_with($query[3], '=obj'))) &&
		preg_match('/^\[\[[^\[\]{}|<>]+::[^\[\]{}|<>]+\]\] OR \[\[[^\[\]{}|<>]+::[^\[\]{}|<>]+\]\]$/uD', $condition)) {
		$query[1] = '(' . $condition . ' )';
		return $query;
	}
	// The production rendering catalog has exactly these two breadcrumb names.
	$name = match ($query[2] ?? null) {
		"?Fil d'Ariane=chain" => '?Nom de débat=debateName',
		'?Breadcrumb=chain' => '?Debate name=debateName',
		default => null
	};
	if ($name !== null && array_keys($query) === [1, 2, 3, 4] &&
		$query[3] === 'limit=200' && $query[4] === 'link=none' &&
		preg_match('/^\[\[[^\[\]{}|<>]+::[^\[\]{}|<>]+\]\](?: OR \[\[[^\[\]{}|<>]+::[^\[\]{}|<>]+\]\]){3}$/uD', $condition)) {
		return [1 => '(' . $condition . ' )', 2 => $query[2], 3 => $name, 4 => $query[3], 5 => $query[4]];
	}
	return $query;
}
