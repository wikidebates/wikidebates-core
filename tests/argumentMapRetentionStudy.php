<?php

/** Real WAN/Redis storage experiment, only called by the disposable perf lab. */
use MediaWiki\Extension\DebatePHP\ArgumentMapCache;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;

function perfMapRetentionStudy(Redis $redis, Title $title, string $lang, string $kind, int $count, int $pass): array {
	check(getenv('WD_MAP_PERF_DISPOSABLE') === '1', 'Retention experiment requires disposable Redis');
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
	$value = $wan->get($key, $beforeTTL);
	check(is_array($value) && isset($value['validUntil']) && $beforeTTL > 0, 'Actual WAN entry and logical TTL');
	$remaining = $value['validUntil'] - MWTimestamp::time();
	check($remaining > 0, 'Projection remains valid');
	// KEYS is acceptable only in this private, port-disabled disposable Redis.
	// Discover the real physical key, not an assumed serializer or overhead.
	$physical = array_values(array_filter($redis->keys('WANCache:*'), static fn(string $name): bool =>
		str_contains($name, $key) && $redis->type($name) === Redis::REDIS_STRING));
	same(1, count($physical), 'Exactly one physical Redis entry for this WAN value');
	$physical = $physical[0];
	$measure = static function() use ($redis, $physical): array {
		$bytes = $redis->rawCommand('MEMORY', 'USAGE', $physical);
		check(is_int($bytes) && $bytes > 0, 'Redis reports actual per-key memory');
		return ['physical_ttl_s' => $redis->ttl($physical), 'redis_bytes' => $bytes,
			'stored_value_bytes' => $redis->strlen($physical)];
	};
	$before = ['logical_ttl_s' => $beforeTTL] + $measure();
	// Same actual value and key; vary only the proposed cap, never its
	// embedded parser validity. This does not change the production constant.
	$proposed = min(86400, $remaining);
	try {
		check($wan->set($key, $value, $proposed), 'Set the same private WAN value with proposed cap');
		$wan->clearProcessCache();
		$saved = $wan->get($key, $afterTTL);
		same($value, $saved, 'Longer retention does not change data or validity');
		check($afterTTL > 0 && $afterTTL <= $proposed + 1, 'WAN TTL respects the candidate cap');
		$after = ['logical_ttl_s' => $afterTTL] + $measure();
		$certified = $reader->read($title);
		same('wan', $certified['origin'], 'Normal reader accepts a still-valid entry with longer retention');
		same($result['data'], $certified['data'], 'Retention does not change map projection');
	} finally {
		$ttl = $value['validUntil'] - MWTimestamp::time();
		if ($ttl > 0) {
			$wan->set($key, $value, min(3600, $ttl));
		}
		$wan->clearProcessCache();
	}
	$row = ['lang' => $lang, 'kind' => $kind, 'items' => $count, 'pass' => $pass,
		'parser_remaining_s' => $remaining, 'current_cap' => $before, 'proposed_cap' => $after,
		'serialized_list_bytes' => strlen(serialize($result['data']))];
	echo 'WD_MAP_RETENTION_STUDY ' . json_encode($row, JSON_THROW_ON_ERROR) . "\n";
	return $row;
}
