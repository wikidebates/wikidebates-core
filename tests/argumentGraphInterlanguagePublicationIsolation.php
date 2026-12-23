<?php

use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache;

require_once __DIR__ . '/../src/Reading/GraphHtmlCache.php';

// Exercise only the actual request-local candidate state, not a second
// implementation of publication or of interlanguage admission.
$property = new ReflectionProperty(GraphHtmlCache::class, 'candidates');
$out = new stdClass();
$other = new stdClass();
$state = (object)['blocked' => null, 'complete' => true];
$unrelated = (object)['blocked' => null];
$map = new WeakMap();
$map[$out] = $state;
$map[$other] = $unrelated;
$property->setValue(null, $map);
GraphHtmlCache::reserveInterlanguageProjection(new stdClass());
GraphHtmlCache::reserveInterlanguageProjection($out);
GraphHtmlCache::reserveInterlanguageProjection($out);
if (($state->interlanguageProjection ?? false) !== true || $state->blocked !== null || !$state->complete ||
	!GraphHtmlCache::candidate($out) || $unrelated->blocked !== null || isset($unrelated->interlanguageProjection) || count($map) !== 2) {
	throw new RuntimeException('Interlanguage scope must forbid only its own ordinary publication');
}
echo "INTERLANGUAGE_ORDINARY_PUBLICATION_ISOLATION=PASS\n";
