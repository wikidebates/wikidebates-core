<?php

/** Verify the real production retention on the disposable WAN/Redis backend. */
use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;

function perfMapRetentionStudy(Redis $redis, Title $title, string $lang, string $kind, int $count, int $pass): array {
	check(getenv('WD_MAP_PERF_DISPOSABLE') === '1', 'Retention check requires disposable Redis');
	$services = MediaWikiServices::getInstance();
	$reader = ArgumentMapCache::newFromServices();
	$wan = $services->getMainWANObjectCache();
	$result = $reader->read($title);
	same('candidate', $result['status'], 'Retention fixture has a certified map');
	same('wan', $result['origin'], 'Retention fixture has a real shared cache hit');
	$identity = AnonymousCacheSafety::forTitle($title);
	$format = (new ReflectionClass(ArgumentMapCache::class))->getConstant('FORMAT');
	$key = $wan->makeKey('wd-map-lists', $format, $identity['pageId'], $identity['revisionId'],
		$identity['fingerprint'], $services->getMainConfig()->get('CacheEpoch'));
	$value = $wan->get($key, $logicalTTL);
	check(is_array($value) && isset($value['validUntil']) && $logicalTTL > 0, 'Actual WAN entry and logical TTL');
	$remaining = $value['validUntil'] - MWTimestamp::time();
	check($remaining > 0, 'Projection remains valid');
	$expected = min(86400, $remaining);
	check($logicalTTL <= $expected + 1 && $logicalTTL > $expected - 30,
		'Published WAN value uses the 24-hour cap without exceeding parser validity');
	// KEYS is acceptable only in this private, port-disabled disposable Redis.
	$physical = array_values(array_filter($redis->keys('WANCache:*'), static fn(string $name): bool =>
		str_contains($name, $key) && $redis->type($name) === Redis::REDIS_STRING));
	same(1, count($physical), 'Exactly one physical Redis entry for this WAN value');
	$physical = $physical[0];
	$physicalTTL = $redis->ttl($physical);
	check($physicalTTL > 0 && $physicalTTL <= $expected + 1 && $physicalTTL > $expected - 30,
		'Redis actually retains the published value for the expected duration');
	$bytes = $redis->rawCommand('MEMORY', 'USAGE', $physical);
	check(is_int($bytes) && $bytes > 0, 'Redis reports actual per-key memory');
	$row = ['lang' => $lang, 'kind' => $kind, 'items' => $count, 'pass' => $pass,
		'parser_remaining_s' => $remaining, 'logical_ttl_s' => $logicalTTL,
		'physical_ttl_s' => $physicalTTL, 'redis_bytes' => $bytes,
		'stored_value_bytes' => $redis->strlen($physical),
		'serialized_list_bytes' => strlen(serialize($result['data']))];
	echo 'WD_MAP_RETENTION_STUDY ' . json_encode($row, JSON_THROW_ON_ERROR) . "\n";
	return $row;
}
