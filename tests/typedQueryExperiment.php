<?php

/**
 * Test-only comparison of SMW 7.4.1 structured and textual query builders.
 * The production renderer never calls these experimental helpers.
 */
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;

function wdTypedQueryBuild(array $properties, string $target, array $printoutSpecs, int $limit): \SMW\Query\Query {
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
}

function wdTypedQuerySnapshot(\SMW\Query\Query $query): array {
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
}

/** Start independent CLI processes over copies of the same isolated database. */
function wdTypedColdComparison(string $source, string $fixture): array {
	$db = new PDO('sqlite:' . $source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$db->exec('VACUUM INTO ' . $db->quote($fixture));
	$db = null;
	$samples = ['text' => [], 'typed' => []];
	$differences = [];
	foreach (range(0, 4) as $round) {
		$order = $round % 2 === 0 ? ['text', 'typed'] : ['typed', 'text'];
		$pair = [];
		foreach ($order as $kind) {
			$process = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', __FILE__, $kind, $fixture],
				[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
			check(is_resource($process), 'Start isolated query worker');
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			$status = proc_close($process);
			check($status === 0 && preg_match('/^WD_TYPED_COLD (.+)$/m', $output, $match) === 1,
				'Isolated query worker completed: ' . $output);
			$observation = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
			$pair[$kind] = $observation;
			$samples[$kind][] = $observation['timings'];
		}
		foreach (['query', 'result'] as $key) {
			if ($pair['text'][$key] !== $pair['typed'][$key]) {
				$differences[] = ['round' => $round, 'field' => $key,
					'text' => $pair['text'][$key], 'typed' => $pair['typed'][$key]];
			}
		}
	}
	$medians = [];
	foreach ($samples as $kind => $rows) {
		foreach (array_keys($rows[0]) as $phase) {
			$values = array_column($rows, $phase);
			sort($values, SORT_NUMERIC);
			$medians[$kind][$phase] = $values[intdiv(count($values), 2)];
		}
	}
	return ['mode' => 'first read after MediaWiki bootstrap, CLI OPcache disabled',
		'rounds' => 5, 'branches' => 4, 'equivalent' => $differences === [], 'differences' => $differences,
		'medians_ms' => $medians, 'samples_ms' => $samples];
}

// This file is also the child entry point; inclusion in fullstackNativeReads
// only defines the shared helpers above.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	$kind = $_SERVER['argv'][1] ?? '';
	$fixture = $_SERVER['argv'][2] ?? '';
	if (PHP_SAPI !== 'cli' || !in_array($kind, ['text', 'typed'], true) ||
		getenv('WD_TEST_MARIADB_SOCKET') || basename($fixture) !== 'typed-query-fixture.sqlite' ||
		!str_starts_with(basename(dirname($fixture)), 'wikidebates-') ||
		!is_file($fixture) || is_link($fixture)) {
		throw new RuntimeException('Expected an isolated SQLite query experiment fixture');
	}
	define('WD_FULLSTACK_TEST', true);
	define('WD_TEST_SQLITE_FIXTURE', $fixture);
	putenv('WD_TEST_LANGUAGE=en');
	putenv('WD_TEST_EXTENSIONS=ParserFunctions,Cite,SemanticMediaWiki,Variables,PageForms,ShortDescription,WikiSEO');
	require __DIR__ . '/mediawikiEnvironment.php';
	same('7.4.1', SMW_VERSION, 'Cold query worker uses exact SMW release');
	check(\SMW\Site::isReady(), 'MediaWiki bootstrap completed');
	$schema = $GLOBALS;
	(new \SMW\SetupFile)->loadSchema($schema);
	\SMW\Globals::replace($schema);

	$properties = ['WD FS Parent A', 'WD FS Parent B', 'WD FS Parent C', 'WD FS Parent D'];
	$target = 'WD FS variant target';
	$printouts = ['?WD FS Chain=chain'];
	$raw = [implode(' OR ', array_map(static fn($property) => '[[' . $property . '::' . $target . ']]', $properties)),
		...$printouts, 'limit=200', 'link=none'];
	$productionBuilder = new ReflectionMethod(NativeSemanticApi::class, 'buildQuery');

	$start = hrtime(true);
	$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
	$storeInit = hrtime(true);
	$query = $kind === 'text' ? $productionBuilder->invoke(null, $raw) : wdTypedQueryBuild($properties, $target, $printouts, 200);
	$built = hrtime(true);
	$query->setOption(\SMW\Query\Query::NO_CACHE, true);
	$result = $store->getQueryResult($query);
	$executed = hrtime(true);
	$rows = NativeSemanticApi::format($result);
	$formatted = hrtime(true);
	check(!$result->isFromCache(), 'First read is independent of the result cache');
	same(3, $result->getCount(), 'Cold query worker sees all persisted fixture parents');
	echo 'WD_TYPED_COLD ' . json_encode([
		'timings' => [
			'store-init' => round(($storeInit - $start) / 1000000, 4),
			'query-build' => round(($built - $storeInit) / 1000000, 4),
			'query-store' => round(($executed - $built) / 1000000, 4),
			'result' => round(($formatted - $executed) / 1000000, 4),
			'total' => round(($formatted - $start) / 1000000, 4)
		],
		'query' => wdTypedQuerySnapshot($query),
		'result' => ['count' => $result->getCount(), 'further' => $result->hasFurtherResults(),
			'errors' => $result->getErrors(), 'rows' => $rows]
	], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}
