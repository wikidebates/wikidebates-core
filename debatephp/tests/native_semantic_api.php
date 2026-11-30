<?php

require __DIR__ . '/../../tests/bootstrap.php';
require __DIR__ . '/semantic_api_double.php';

use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\DebatePHP\Tests\SemanticApiDouble;
use SMW\Query\QueryResult;

check(NativeSemanticApi::available(), 'Direct PHP API is detected without a Scribunto class');
check(!class_exists(\SMW\Scribunto\LibraryFactory::class), 'No historical bridge class');
same(null, NativeSemanticApi::format(new QueryResult([])), 'Empty result remains null');
SemanticApiDouble::$trueWords = 'vrai,oui';
$result = new QueryResult([
	[
		['text', [['_txt', '0']]],
		['missing', []],
		['', [['_num', 0.0]]],
		['boolean', [['_boo', 'OUI'], ['_boo', 'no'], ['_boo', null]]],
		['numbers', [['_num', 42.0], ['_num', -1.25]]],
		['page', [['_wpg', '[[:A|Label]]']]],
		['duplicate', [['_txt', 'old']]],
		['duplicate', [['_txt', 'last']]]
	],
	[
		['', [['_txt', 'second']]],
		['01', [['_txt', 'numeric string alias']]],
		['0', [['_txt', 'numeric zero alias']]]
	]
]);
same([
	['text' => '0', 'missing' => null, 1 => 0, 'boolean' => [true, false, false],
		'numbers' => [42, -1.25], 'page' => '[[:A|Label]]', 'duplicate' => 'last'],
	[2 => 'second', '01' => 'numeric string alias', 0 => 'numeric zero alias']
], NativeSemanticApi::format($result), 'Formatted values preserve null, types, cardinality, duplicates and cross-row unnamed indices');
// Instrumented queries use exactly the same SMW boundary and propagate failures.
$raw = ['[[WD FS Parent::Target]]', '?WD FS Parent=parent', 'limit=200', 'link=none'];
$store = new \SMW\Store();
$events = [];
$telemetry = new \MediaWiki\Extension\DebatePHP\Telemetry(true, false, [], static function(array $event) use (&$events): void {
	$events[] = $event;
});
SemanticApiDouble::$rows = [[['parent', [['_txt', 'value']]]]];
$expected = NativeSemanticApi::format(NativeSemanticApi::query($store, $raw));
same($expected, NativeSemanticApi::format(NativeSemanticApi::query($store, $raw, $telemetry, 'breadcrumb')), 'Profiling preserves exact formatted query result');
same($raw, SemanticApiDouble::$query, 'Profiling preserves parameter order');
same('WikidebatesNativeSemanticApi', SemanticApiDouble::$lastQuery->options[\SMW\Query\Query::PROC_CONTEXT], 'Profiling preserves query context');
SemanticApiDouble::$fail = true;
try {
	NativeSemanticApi::query($store, $raw, $telemetry, 'breadcrumb');
	throw new LogicException('Expected query failure');
} catch (RuntimeException $e) {
	same('test failure', $e->getMessage(), 'Profiled query preserves the thrown exception');
} finally {
	SemanticApiDouble::$fail = false;
}
$telemetry->report();
$phases = $events[0]['semantic']['breadcrumb'];
same(2, $phases['query-build']['calls'], 'Both queries were constructed');
same(0, $phases['query-build']['failures'], 'Construction succeeded');
same(2, $phases['query-store']['calls'], 'Both store calls were attempted');
same(1, $phases['query-store']['failures'], 'Failed store call retained');
check(!str_contains(json_encode($events), 'WD FS Parent') && !str_contains(json_encode($events), 'test failure'), 'No query values or errors in profile');
echo "OK: native SMW formatter and query phase profiling contract\n";
