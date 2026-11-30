<?php

/** Real SMW formatter, frozen typed values and parsed-query guards. */
use MediaWiki\Extension\DebatePHP\EmptyParentQuery;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;

foreach (['Parent A', 'Parent B'] as $name) { fsSave('Property:WD FS ' . $name, '[[Has type::Page]]'); }
fsSave('Property:WD FS Flag', '[[Has type::Boolean]]');
fsSave('WD FS native values', '{{#set:WD FS Text=é|WD FS Text=0|WD FS Number=0|WD FS Number=12.5|WD FS Flag=no|WD FS Page=WD FS A|WD FS Page=WD FS B|WD FS Date=2026-01-01}}');
fsFlush();

// Recent contributions resolve their two property names in a single grouped
// lookup, preserving the individual ID sets (including repeated or missing labels).
$findRecentPropertyIds = new ReflectionMethod(
	\MediaWiki\Extension\Wikidebates\RecentDebateChanges::class, 'findPropertyIds'
);
$recentDb = $services->getConnectionProvider()->getReplicaDatabase();
$recentLabels = [
	'parent' => 'WD FS Parent A',
	'breadcrumb' => 'WD FS Parent B',
	'alias' => 'WD_FS_Parent_A',
	'missing' => 'WD FS deliberately absent property'
];
$recentIds = $findRecentPropertyIds->invoke(null, $recentDb, $recentLabels);
foreach ($recentLabels as $key => $label) {
	$dbKey = \MediaWiki\Title\Title::newFromText($label, SMW_NS_PROPERTY)->getDBkey();
	$ids = [];
	foreach ($recentDb->newSelectQueryBuilder()->select('smw_id')->from('smw_object_ids')
		->where(['smw_namespace' => SMW_NS_PROPERTY, 'smw_title' => $dbKey])
		->caller(__METHOD__)->fetchResultSet() as $row) {
		$ids[] = (int)$row->smw_id;
	}
	sort($ids);
	$actual = $recentIds[$key];
	sort($actual);
	same($ids, $actual, 'Grouped property IDs match individual SQL lookup: ' . $key);
}
check($recentIds['parent'] !== [] && $recentIds['breadcrumb'] !== [], 'Real SMW property IDs were grouped');
same($recentIds['parent'], $recentIds['alias'], 'Normalized property aliases share the same IDs');
same([], $recentIds['missing'], 'Missing properties retain an empty group');
same([], $findRecentPropertyIds->invoke(null, $recentDb, []), 'No requested properties');
$queryStore = static fn(array $parameters) => NativeSemanticApi::query($store, $parameters);
$raw = ['[[WD FS Parent A::WD FS never a parent target]] OR [[WD FS Parent B::WD FS never a parent target]]', '?WD FS Parent A=pro', '?WD FS Parent B=con', 'limit=200', 'link=none'];
$oneBased = static fn(array $values): array => array_combine(range(1, count($values)), $values);
$query = $oneBased($raw);
$probe = $queryStore($raw);
$builtQuery = $probe->getQuery();
same('WikidebatesNativeSemanticApi', $builtQuery->getOption(\SMW\Query\Query::PROC_CONTEXT), 'Native SMW statistics label');
$relabeled = clone $builtQuery;
$relabeled->setOption(\SMW\Query\Query::PROC_CONTEXT, 'DifferentStatisticsLabel');
same($builtQuery->getHash(), $relabeled->getHash(), 'Statistics label does not affect the result-cache key');
same($builtQuery->getQueryId(), $relabeled->getQueryId(), 'Statistics label does not affect query identity');
$relabeledResult = $store->getQueryResult($relabeled);
same($probe->getCount(), $relabeledResult->getCount(), 'Statistics label does not affect result count');
same($probe->getErrors(), $relabeledResult->getErrors(), 'Statistics label does not affect parser errors');
check(EmptyParentQuery::certified($probe, $query), 'Real typed empty parent union certifies unnecessary fallback reads');
$report['native_reads'] = ['empty_union' => ['description' => get_class($probe->getQuery()->getDescription()), 'errors' => count($probe->getErrors()),
	'count' => $probe->getCount(), 'further' => $probe->hasFurtherResults(), 'certified' => EmptyParentQuery::certified($probe, $query)]];
$empty = $context->readSemantic($query, 'debate-parents');
same(null, $empty->rows, 'Empty native union retains historical null result');
same(EmptyParentQuery::certified($probe, $query), $empty->completeEmpty, 'Native adapter uses the real parsed-query proof');
fsSave('WD FS native parent', '[[WD FS Parent A::WD FS never a parent target]]');
fsFlush();
$populated = $context->readSemantic($query, 'debate-parents');
check($populated->rows !== null && !$populated->completeEmpty, 'A newly persisted parent cancels the empty-union certificate');
same(1, count($populated->rows), 'Exactly one newly persisted parent');
same('[[:WD FS native parent|WD FS native parent]]', $populated->rows[1][1], 'New parent page identity');
same('[[:WD FS never a parent target|WD FS never a parent target]]', $populated->rows[1]['pro'], 'Matched parent property');
same(null, $populated->rows[1]['con'], 'Unmatched parent property remains empty');
fsSave('WD FS native parent', 'Removed parent relation');
fsFlush();
check($context->readSemantic($query, 'debate-parents')->completeEmpty, 'Removing the persisted relation restores certified emptiness');
foreach ([['limit=0', 3], ['offset=1', 5]] as [$parameter, $index]) {
	$restricted = $raw; $restricted[$index] = $parameter;
	check(!EmptyParentQuery::certified($queryStore($restricted), $oneBased($restricted)), 'A limited or offset query cannot certify all parents absent');
}
$invalid = $queryStore($raw);
$invalid->addErrors(['Synthetic query error']);
check(!EmptyParentQuery::certified($invalid, $query), 'Errors retain parent fallbacks');
// Even the former delimiter warning pair is no longer a valid proof.
$oldWarnings = $queryStore($raw);
$oldWarnings->addErrors(['[2,"smw_unexpectedpart","("]', '[2,"smw_unexpectedpart",")"]']);
check(!EmptyParentQuery::certified($oldWarnings, $query), 'Reject the former delimiter warning pair');
$legacyRaw = ['(' . $raw[0] . ' )', ...array_slice($raw, 1)];
check(!EmptyParentQuery::certified($queryStore($legacyRaw), $oneBased($legacyRaw)), 'Legacy syntax is not certified');
// No additional warning is accepted.
$extra = $queryStore($raw);
$extra->addErrors(['[2,"smw_unexpectedpart","other"]']);
check(!EmptyParentQuery::certified($extra, $query), 'Additional parser warnings retain fallbacks');
$truncated = new \SMW\Query\QueryResult($probe->getPrintRequests(), $probe->getQuery(), [], $store, true);
check(!EmptyParentQuery::certified($truncated, $query), 'A genuine QueryResult marked incomplete cannot certify emptiness');
$cached = new \SMW\Query\QueryResult($probe->getPrintRequests(), $probe->getQuery(), [], $store);
$cached->setFromCache(true);
check(!EmptyParentQuery::certified($cached, $query), 'An empty cached union must retain potentially fresher fallback queries');
$malformed = $queryStore($raw);
$malformed->addErrors(['{"a":2,"b":"smw_unexpectedpart","c":"("}']);
check(!EmptyParentQuery::certified($malformed, $query), 'Malformed warning data is conservatively rejected');
$simple = ['[[WD FS Parent A::WD FS never a parent target]]', 'limit=200', 'link=none'];
check(!EmptyParentQuery::certified($queryStore($simple), $oneBased($simple)), 'Single branch cannot certify an empty union');
$differentTargets = $raw;
$differentTargets[0] = str_replace('Parent B::WD FS never a parent target', 'Parent B::WD FS a different target', $raw[0]);
check(!EmptyParentQuery::certified($queryStore($differentTargets), $oneBased($differentTargets)), 'Different target pages retain parent fallbacks');
$reordered = $query;
unset($reordered[1]); $reordered[1] = $raw[0];
check(!EmptyParentQuery::certified($probe, $reordered), 'Unexpected parameter order retains parent fallbacks');
$readQueries = [
	['[[WD FS Text::updated]]', '?WD FS Text=text', '?WD FS Number=number', '?WD FS Page=target', 'mainlabel=page', 'link=none', 'limit=10'],
	['[[WD FS Text::first]]', '?WD FS Text=text', '?WD FS Number=number', '?WD FS Date=date', 'mainlabel=page', 'link=none', 'limit=10'],
	$legacyRaw, ['[[WD FS Text::updated]]', '?WD FS Text=1', '?WD FS Number=01', 'limit=10'],
	['[[WD FS native values]]', '?WD FS Text=duplicate', '?WD FS Number=duplicate', 'mainlabel=-', 'limit=10'],
	['[[WD FS native values]]', '?WD FS Text=', '?WD FS Number=', '?WD FS Parent A=missing', 'limit=10'],
	['[[WD FS native values]]', '?WD FS Page=pages', 'link=all', 'limit=10'],
	['[[WD FS native values]]', '?WD FS Text=text', '?WD FS Number=numbers', '?WD FS Flag=flag', '?WD FS Page=pages', '?WD FS Date=date', 'limit=10']
];
$expected = json_decode(file_get_contents(__DIR__ . '/../debatephp/tests/fixtures/fullstack-contract.json'), true, 512, JSON_THROW_ON_ERROR)['semantic_reads'];
same(count($readQueries), count($expected), 'All frozen read fixtures retained');
foreach ($readQueries as $index => $parameters) {
	same($expected[$index]['parameters'], $parameters, 'Frozen query input');
	$native = $context->readSemantic($parameters, 'other');
	same($expected[$index]['rows'], $native->rows, 'Exact frozen native SMW values and one-based conversion: ' . $index);
}
same(false, $native->rows[1]['flag'], 'Native formatter retains semantic boolean false');
check(is_array($native->rows[1]['numbers']) && in_array(0, $native->rows[1]['numbers'], true) && in_array(12.5, $native->rows[1]['numbers'], true), 'Native formatter retains multivalued numeric zero and decimal');
check(is_array($native->rows[1]['pages']) && count($native->rows[1]['pages']) === 2, 'Native formatter retains multivalued formatted pages');
$report['native_reads']['formatter_comparisons'] = count($readQueries);
// A reduced limit gives a small real-store counterexample to union = two branches.
// At the production limit of 200, the same issue occurs beyond 200 distinct parents.
fsSave('WD FS limit parent A', '[[WD FS Parent A::WD FS limit target]]');
fsSave('WD FS limit parent B', '[[WD FS Parent B::WD FS limit target]]');
fsFlush();
$union = $queryStore(['[[WD FS Parent A::WD FS limit target]] OR [[WD FS Parent B::WD FS limit target]]', 'limit=1', 'link=none']);
$a = $queryStore(['[[WD FS Parent A::WD FS limit target]]', 'limit=1', 'link=none']);
$b = $queryStore(['[[WD FS Parent B::WD FS limit target]]', 'limit=1', 'link=none']);
same(1, $union->getCount(), 'Union limit applies to both parent branches together');
check($union->hasFurtherResults(), 'Limited parent union is incomplete in the genuine store');
same(2, $a->getCount() + $b->getCount(), 'Separate queries retain one result per branch');
$report['native_reads']['parent_union_limit_counterexample'] = ['limit' => 1, 'union_count' => $union->getCount(), 'union_further' => $union->hasFurtherResults(), 'separate_count' => $a->getCount() + $b->getCount()];
// Keep an independent comparison with the historical query shape.
foreach (['Parent C', 'Parent D'] as $name) {
	fsSave('Property:WD FS ' . $name, '[[Has type::Page]]');
}
fsSave('Property:WD FS Chain', '[[Has type::Text]]');
fsSave('WD FS variant A', '{{#set:WD FS Parent A=WD FS variant target|WD FS Parent B=WD FS variant target|WD FS Chain=Root A|WD FS Chain=Root B|WD FS Text=Name A}}');
fsSave('WD FS variant C', '{{#set:WD FS Parent C=WD FS variant target|WD FS Chain=Root C|WD FS Text=Name C}}');
fsSave('WD FS variant D', '{{#set:WD FS Parent D=WD FS variant target|WD FS Chain=Root D}}');
fsFlush();
$observe = static function(array $params) use ($queryStore): array {
	$result = $queryStore($params);
	return [
		'count' => $result->getCount(),
		'further' => $result->hasFurtherResults(),
		'errors' => $result->getErrors(),
		'rows' => NativeSemanticApi::format($result)
	];
};
foreach (['WD FS variant target', 'WD FS variant absent'] as $target) {
	foreach ([1, 200] as $limit) {
		$parts = array_map(static fn(string $suffix): string => '[[WD FS Parent ' . $suffix . '::' . $target . ']]', ['A', 'B', 'C', 'D']);
		$two = implode(' OR ', array_slice($parts, 0, 2));
		$four = implode(' OR ', $parts);
		foreach ([
			[$two, ['?WD FS Parent A=pro', '?WD FS Parent B=con']],
			[$four, ['?WD FS Chain=chain', '?WD FS Text=debateName']]
		] as [$condition, $printouts]) {
			$options = [...$printouts, 'limit=' . $limit, 'link=none'];
			$old = $observe(['(' . $condition . ' )', ...$options]);
			$clean = $observe([$condition, ...$options]);
			// Compare actual typed/formatted rows in exact order and cardinality.
			same([], $clean['errors'], 'Ungrouped top-level union has no delimiter warnings');
			unset($old['errors'], $clean['errors']);
			same($old, $clean, 'Removing outer parentheses preserves top-level union result');
			if (count($printouts) === 2 && $printouts[1] === '?WD FS Text=debateName') {
				$reduced = $observe([$condition, $printouts[0], 'limit=' . $limit, 'link=none']);
				same([], $reduced['errors'], 'Reduced breadcrumb query has no errors');
				unset($reduced['errors']);
				if ($clean['rows'] !== null) {
					foreach ($clean['rows'] as &$row) { unset($row['debateName']); }
					unset($row);
				}
				same($clean, $reduced, 'Removing unused debate name preserves ordered breadcrumb projection');
			}
		}
	}
}
$report['native_reads']['query_variant_comparisons'] = 12;

/**
 * Isolated SMW 7.4.1 experiment: compare the production builder with a
 * structured candidate. Do not use this candidate to render wiki pages.
 * Differences are evidence against adoption, not reasons to alter the oracle.
 */
if (SMW_VERSION === '7.4.1') {
	fsSave('WD FS variant french', '{{#set:WD FS Parent A=WD FS cible : débat ?|WD FS Chain=Racine française}}');
	fsFlush();
	$productionBuilder = new ReflectionMethod(NativeSemanticApi::class, 'buildQuery');
	$typedBuilder = static function(array $properties, string $target, array $printoutSpecs, int $limit): \SMW\Query\Query {
		$title = \MediaWiki\Title\Title::newFromText($target);
		check($title !== null, 'Typed experiment uses a valid title');
		$page = \SMW\DataItems\WikiPage::newFromTitle($title);
		$factory = \SMW\DataValueFactory::getInstance();
		$branches = [];
		$token = new \SMW\Query\QueryToken();
		foreach ($properties as $label) {
			$propertyValue = $factory->newPropertyValueByLabel($label);
			check($propertyValue->isValid(), 'Valid experiment property: ' . $label);
			$propertyValue->setOption(\SMW\DataValues\DataValue::OPT_QUERY_CONTEXT, true);
			check(!$propertyValue->isRestricted(), 'Unrestricted experiment property: ' . $label);
			$property = $propertyValue->getDataItem();
			check($property instanceof \SMW\DataItems\Property && !$property->isInverse() &&
				$property->findPropertyValueType() === '_wpg', 'Experiment only supports forward page properties');
			$value = new \SMW\Query\Language\ValueDescription($page, $property);
			$token->addFromDescription($value);
			$branches[] = new \SMW\Query\Language\SomeProperty($property, $value);
		}
		$printouts = [];
		foreach ($printoutSpecs as $spec) {
			$request = \SMW\Query\PrintRequest::newFromText(substr($spec, 1));
			check($request !== null, 'Valid experiment printout: ' . $spec);
			$printouts[] = $request;
		}
		\SMW\Query\QueryProcessor::addThisPrintout($printouts, []);
		// These options deliberately model only the fixed parent-query shape.
		// In particular, default namespaces and disabled query features still
		// need separate investigation before any production change.
		$query = new \SMW\Query\Query(new \SMW\Query\Language\Disjunction($branches), \SMW\Query\QueryContext::SPECIAL_PAGE);
		$query->setQueryToken($token);
		$query->setQueryString(implode(' OR ', array_map(
			static fn(string $label): string => '[[' . $label . '::' . $target . ']]', $properties
		)));
		$query->setQueryMode(\SMW\Query\Query::MODE_INSTANCES);
		$query->setExtraPrintouts($printouts);
		$query->setMainLabel('');
		$query->setQuerySource('');
		$query->setOption('self.reference', false);
		$query->setOffset(0);
		$query->setLimit($limit);
		$query->setSortKeys(['' => 'ASC']);
		$query->setOption(\SMW\Query\Query::PROC_CONTEXT, 'WikidebatesNativeSemanticApi');
		return $query;
	};
	$snapshotQuery = static function(\SMW\Query\Query $query): array {
		return [
			'identity' => $query->getQueryId(),
			'fingerprint' => $query->getDescription()->getFingerprint(),
			'parameters' => $query->toArray(),
			'printouts' => array_map(static fn($request) => $request->getHash(), $query->getDescription()->getPrintRequests()),
			'errors' => $query->getErrors(),
			'tokens' => $query->getQueryToken()?->getTokens(),
			'self_reference' => $query->getOption('self.reference'),
			'sort_disabled' => $query->getOption(\SMW\Query\Query::SORT_DISABLED),
			'cursor' => $query->getCursorAfter()
		];
	};
	$snapshotResult = static function(\SMW\Query\Query $query) use ($store): array {
		// The text result must not mask a candidate mismatch through the result cache.
		$query->setOption(\SMW\Query\Query::NO_CACHE, true);
		$store->clear();
		$result = $store->getQueryResult($query);
		check(!$result->isFromCache(), 'Independent experiment store result');
		return [
			'count' => $result->getCount(),
			'further' => $result->hasFurtherResults(),
			'errors' => $result->getErrors(),
			'rows' => NativeSemanticApi::format($result)
		];
	};
	$experiment = [];
	$median = static function(array $values): float {
		sort($values, SORT_NUMERIC);
		return $values[intdiv(count($values), 2)];
	};
	foreach (['WD FS variant target', 'WD FS variant absent', 'WD FS cible : débat ?'] as $target) {
		foreach ([1, 200] as $limit) {
			foreach ([2, 4] as $width) {
				$properties = array_slice(['WD FS Parent A', 'WD FS Parent B', 'WD FS Parent C', 'WD FS Parent D'], 0, $width);
				$printoutSpecs = $width === 2 ? ['?WD FS Parent A=pro', '?WD FS Parent B=con'] : ['?WD FS Chain=chain'];
				$raw = [implode(' OR ', array_map(static fn($property) => '[[' . $property . '::' . $target . ']]', $properties)),
					...$printoutSpecs, 'limit=' . $limit, 'link=none'];
				$builders = [
					'text' => static fn() => $productionBuilder->invoke(null, $raw),
					'typed' => static fn() => $typedBuilder($properties, $target, $printoutSpecs, $limit)
				];
				$reference = $builders['text']();
				$candidate = $builders['typed']();
				$expectedQuery = $snapshotQuery($reference);
				$actualQuery = $snapshotQuery($candidate);
				$expectedResult = $snapshotResult($reference);
				$actualResult = $snapshotResult($candidate);
				// Compare every field strictly; do not silently canonicalize.
				$differences = [];
				foreach ($expectedQuery as $key => $value) {
					if ($value !== $actualQuery[$key]) {
						$differences['query.' . $key] = ['text' => $value, 'typed' => $actualQuery[$key]];
					}
				}
				foreach ($expectedResult as $key => $value) {
					if ($value !== $actualResult[$key]) {
						$differences['result.' . $key] = ['text' => $value, 'typed' => $actualResult[$key]];
					}
				}
				// A bounded, paired warm-process measurement of construction only.
				// Alternate the order to reduce drift; never gate CI on timings.
				$times = ['text' => [], 'typed' => []];
				foreach (range(0, 6) as $round) {
					$order = $round % 2 === 0 ? ['text', 'typed'] : ['typed', 'text'];
					foreach ($order as $kind) {
						$started = hrtime(true);
						for ($iteration = 0; $iteration < 20; $iteration++) {
							$built = $builders[$kind]();
						}
						$times[$kind][] = (hrtime(true) - $started) / 20000000;
					}
				}
				$experiment[] = [
					'target' => $target, 'limit' => $limit, 'branches' => $width,
					'equivalent' => $differences === [], 'differences' => $differences,
					'count' => $expectedResult['count'], 'further' => $expectedResult['further'],
					'text_median_ms' => round($median($times['text']), 4),
					'typed_median_ms' => round($median($times['typed']), 4)
				];
			}
		}
	}
	same(12, count($experiment), 'All structured-query experiment cases executed');
	$report['native_reads']['typed_query_experiment'] = [
		'version' => SMW_VERSION, 'mode' => 'warm construction only',
		'rounds' => 7, 'iterations_per_round' => 20, 'cases' => $experiment
	];
	echo 'Typed SMW query experiment: ' . json_encode($report['native_reads']['typed_query_experiment'],
		JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}
echo 'Native SMW reads: exact formatted values; empty union proof ' . ($empty->completeEmpty ? 'accepted' : 'conservatively rejected') . "\n";
