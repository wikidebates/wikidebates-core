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


/** Measure independent requests sharing a warmed, private PHP-FPM OPcache. */
function wdTypedFpmComparison(string $fixture): array {
	$fpm = getenv('WD_TYPED_FPM_BIN');
	$fcgi = getenv('WD_TYPED_FCGI_BIN');
	check(PHP_SAPI === 'cli' && is_executable($fpm) && $fcgi && is_executable($fcgi), 'Isolated FPM tools available');
	$directory = dirname($fixture);
	$socket = $directory . '/typed-fpm.sock';
	$config = $directory . '/typed-fpm.conf';
	$log = $directory . '/typed-fpm.log';
	$identity = posix_getpwuid(posix_geteuid());
	check($identity !== false && posix_geteuid() !== 0, 'Run private FPM as the unprivileged CI user');
	$group = posix_getgrgid($identity['gid']);
	check($group !== false, 'Resolve CI group');
	file_put_contents($config, "[global]\nerror_log=$log\npid=$directory/typed-fpm.pid\ndaemonize=no\n" .
		"[typed]\nuser={$identity['name']}\ngroup={$group['name']}\nlisten=$socket\nlisten.mode=0600\n" .
		"pm=static\npm.max_children=1\nclear_env=yes\ncatch_workers_output=yes\n" .
		"request_terminate_timeout=30s\nsecurity.limit_extensions=.php\n");
	$scripts = [];
	foreach (['text', 'typed'] as $kind) {
		$scripts[$kind] = $directory . '/typed-' . $kind . '.php';
		file_put_contents($scripts[$kind], "<?php\n" .
			'define("WD_TYPED_FPM_WORKER", ' . var_export(['kind' => $kind, 'fixture' => $fixture], true) . ");\n" .
			'putenv(' . var_export('MW_INSTALL_PATH=' . MW_INSTALL_PATH, true) . ");\n" .
			'require ' . var_export(__FILE__, true) . ";\n");
	}
	$command = [$fpm, '-F', '-y', $config,
		'-d', 'memory_limit=768M', '-d', 'opcache.enable=1', '-d', 'opcache.memory_consumption=512',
		'-d', 'opcache.interned_strings_buffer=32', '-d', 'opcache.max_accelerated_files=30000',
		'-d', 'opcache.validate_timestamps=1', '-d', 'opcache.revalidate_freq=2',
		'-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=disable', '-d', 'opcache.jit_buffer_size=0'];
	$environment = getenv();
	if (php_ini_loaded_file()) {
		array_push($command, '-c', php_ini_loaded_file());
	}
	if (php_ini_scanned_files()) {
		$environment['PHP_INI_SCAN_DIR'] = implode(PATH_SEPARATOR, array_unique(array_map(
			'dirname', preg_split('/,\s*/', trim(php_ini_scanned_files()), -1, PREG_SPLIT_NO_EMPTY)
		)));
	}
	$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
		$pipes, null, $environment);
	check(is_resource($process), 'Start private FPM pool');
	try {
		for ($attempt = 0; $attempt < 250 && !file_exists($socket); $attempt++) {
			check(proc_get_status($process)['running'], 'FPM process running: ' . @file_get_contents($log));
			usleep(20000);
		}
		check(filetype($socket) === 'socket', 'Private FastCGI socket ready');
		$request = static function(string $kind) use ($fcgi, $socket, $scripts, $directory, $log): array {
			$script = $scripts[$kind];
			$env = [
				'SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/' . basename($script),
				'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/' . basename($script),
				'DOCUMENT_ROOT' => $directory, 'SERVER_PROTOCOL' => 'HTTP/1.1',
				'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80',
				'REMOTE_ADDR' => '127.0.0.1', 'REDIRECT_STATUS' => '200'
			];
			$worker = proc_open(['timeout', '40s', $fcgi, '-bind', '-connect', $socket],
				[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
			check(is_resource($worker), 'Start private FastCGI request');
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			$status = proc_close($worker);
			check($status === 0 && preg_match('/^WD_TYPED_COLD (.+)$/m', $output, $match) === 1,
				'FPM worker completed: ' . $output . "\n" . substr((string)@file_get_contents($log), -4000));
			$result = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
			same('fpm-fcgi', $result['sapi'], 'Actual FPM request');
			same(PHP_VERSION, $result['php'], 'FPM and CLI use the same PHP version');
			check($result['opcache']['enabled'] && !$result['opcache']['full'] && !$result['opcache']['restart_pending'],
				'FPM OPcache active with room for all scripts');
			return $result;
		};
		// Prime both code paths in the same worker; retain cache counters so
		// a partially warmed measurement cannot be mistaken for a warm one.
		for ($round = 0; $round < 3; $round++) {
			foreach (['text', 'typed'] as $kind) {
				$warm = $request($kind);
			}
		}
		$samples = ['text' => [], 'typed' => []];
		$differences = [];
		$opcacheBefore = $warm['opcache'];
		foreach (range(0, 6) as $round) {
			$order = $round % 2 === 0 ? ['text', 'typed'] : ['typed', 'text'];
			$pair = [];
			foreach ($order as $kind) {
				$observation = $request($kind);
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
		return ['mode' => 'first read in independent FPM requests after MediaWiki test bootstrap; shared OPcache',
			'rounds' => 7, 'warmup_requests' => 6, 'equivalent' => $differences === [], 'differences' => $differences,
			'opcache_before' => $opcacheBefore, 'opcache_after' => $observation['opcache'],
			'medians_ms' => $medians, 'samples_ms' => $samples];
	} finally {
		proc_terminate($process);
		proc_close($process);
	}
}

// This file is also the child entry point; inclusion in fullstackNativeReads
// only defines the shared helpers above.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ || defined('WD_TYPED_FPM_WORKER')) {
	$privateFpm = PHP_SAPI === 'fpm-fcgi' && defined('WD_TYPED_FPM_WORKER');
	$kind = $privateFpm ? WD_TYPED_FPM_WORKER['kind'] : ($_SERVER['argv'][1] ?? '');
	$fixture = $privateFpm ? WD_TYPED_FPM_WORKER['fixture'] : ($_SERVER['argv'][2] ?? '');
	if ((PHP_SAPI !== 'cli' && !$privateFpm) || !in_array($kind, ['text', 'typed'], true) ||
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
	$cacheStatus = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
	$cache = is_array($cacheStatus) ? [
		'enabled' => $cacheStatus['opcache_enabled'], 'full' => $cacheStatus['cache_full'],
		'restart_pending' => $cacheStatus['restart_pending'],
		'scripts' => $cacheStatus['opcache_statistics']['num_cached_scripts'],
		'hits' => $cacheStatus['opcache_statistics']['hits'], 'misses' => $cacheStatus['opcache_statistics']['misses']
	] : null;
	echo 'WD_TYPED_COLD ' . json_encode([
		'sapi' => PHP_SAPI, 'php' => PHP_VERSION, 'opcache' => $cache,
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
