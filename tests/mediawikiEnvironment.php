<?php

/** Isolated MediaWiki 1.43 integration tests. No existing wiki settings or database is used. */
$install = getenv('MW_INSTALL_PATH');
if (!$install || !is_file($install . '/includes/Setup.php')) {
	fwrite(STDERR, "Set MW_INSTALL_PATH to a MediaWiki 1.43 checkout with vendor/.\n");
	exit(1);
}
if (!extension_loaded('pdo_sqlite')) { throw new RuntimeException('Tests require pdo_sqlite'); }
$temporary = sys_get_temp_dir() . '/wikidebates-' . bin2hex(random_bytes(8));
mkdir($temporary, 0700);
register_shutdown_function(static function() use ($temporary): void {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) { $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
	rmdir($temporary);
});
$testDatabase = 'wikidebates_test';
$testSocket = getenv('WD_TEST_MARIADB_SOCKET') ?: null;
if ($testSocket !== null) {
	// Explicit disposable-server opt-in. Unix socket only: no TCP/production host.
	checkIsolatedSocket($testSocket);
	$testDatabase = 'wd_isolated_' . bin2hex(random_bytes(8));
	$connection = new mysqli('localhost', 'root', '', '', 0, $testSocket);
	$databases = [$testDatabase];
	if (defined('WD_TEST_DUAL_WIKI_HTTP')) {
		require_once __DIR__ . '/argumentGraphHttpFixtureIdentity.php';
		$language = getenv('WD_TEST_LANGUAGE');
		if (!wdGraphHttpCiSocket($testSocket) || !in_array($language, ['fr', 'en'], true) ||
			(int)$connection->query('SELECT @@skip_networking')->fetch_row()[0] !== 1 ||
			$connection->query('SELECT @@socket')->fetch_row()[0] !== '/run/mysqld/mariadb.sock') {
			throw new RuntimeException('Named fixture needs the isolated CI MariaDB container');
		}
		$existing = array_column($connection->query('SHOW DATABASES')->fetch_all(), 0);
		if (array_diff($existing, ['information_schema', 'mysql', 'performance_schema', 'sys'])) {
			throw new RuntimeException('Named fixture refuses any pre-existing user database');
		}
		$testDatabase = $language . 'wikidebates';
		$databases = [$testDatabase, ($language === 'fr' ? 'en' : 'fr') . 'wikidebates'];
	}
	foreach ($databases as $database) {
		// Never use IF NOT EXISTS. Cleanup is registered only for a database
		// this invocation actually created on the guarded disposable socket.
		$connection->query('CREATE DATABASE `' . $database . '` CHARACTER SET binary');
		register_shutdown_function(static function() use ($testSocket, $database): void {
			$connection = new mysqli('localhost', 'root', '', '', 0, $testSocket);
			$connection->query('DROP DATABASE `' . $database . '`');
		});
		$connection->select_db($database);
		$connection->multi_query(file_get_contents($install . '/maintenance/tables-generated.sql'));
		do {
			$result = $connection->store_result();
			if ($result) { $result->free(); }
		} while ($connection->more_results() && $connection->next_result());
	}
	$connection->close();
	if (defined('WD_TEST_DUAL_WIKI_HTTP')) {
		$marker = $temporary . '/dual-wiki-fixture.json';
		$bytes = json_encode(['socket' => $testSocket, 'primary' => $testDatabase,
			'peer' => $databases[1]], JSON_THROW_ON_ERROR);
		if (file_put_contents($marker, $bytes) !== strlen($bytes) || !chmod($marker, 0600)) {
			throw new RuntimeException('Cannot publish private named fixture marker');
		}
	}
} elseif (defined('WD_TEST_LUA_ARCHIVE_FIXTURE')) {
	// A private SQLite snapshot created by the archive migration regression.
	$fixture = WD_TEST_LUA_ARCHIVE_FIXTURE;
	if (!is_file($fixture) || is_link($fixture) || !copy($fixture, $temporary . '/wikidebates_test.sqlite')) {
		throw new RuntimeException('Unable to copy disposable Lua archive fixture');
	}
} else {
	$db = new PDO('sqlite:' . $temporary . '/wikidebates_test.sqlite');
	$db->exec(file_get_contents($install . '/maintenance/sqlite/tables-generated.sql'));
	$db = null;
}

function checkIsolatedSocket(string $socket): void {
	if (getenv('WD_TEST_DISPOSABLE_MARIADB') !== '1' || !str_starts_with(basename(dirname($socket)), 'wikidebates-lab-')
		|| filetype($socket) !== 'socket') {
		throw new RuntimeException('MariaDB tests require an explicitly disposable server and a wikidebates-lab-* Unix socket directory');
	}
}

define('MEDIAWIKI', true);
define('MW_ENTRY_POINT', 'cli');
define('MW_INSTALL_PATH', realpath($install));
define('MW_CONFIG_CALLBACK', 'wikidebatesTestConfig');
function wikidebatesTestConfig($settings): void {
	global $temporary, $testSocket, $testDatabase;
	// The SEO file-cache lab does not install SMW or a Vector skin.
	$semanticCacheLab = getenv('WD_TEST_SEMANTIC_BASELINE') === '1' ||
		(defined('WD_FULLSTACK_TEST') && defined('WD_TEST_PAGE_OWNED_CACHE'));
	$settings->overrideConfigValues([
		'Server' => 'https://example.test',
		'ScriptPath' => '/w',
		'ArticlePath' => '/wiki/$1',
		'Sitename' => 'Wikidebates tests',
		'LanguageCode' => getenv('WD_TEST_LANGUAGE') ?: 'en',
		'DBtype' => $testSocket === null ? 'sqlite' : 'mysql',
		'DBserver' => $testSocket === null ? 'localhost' : 'localhost:' . $testSocket,
		'DBuser' => $testSocket === null ? '' : 'root',
		'DBpassword' => '',
		'DBname' => $testDatabase,
		'SQLiteDataDir' => $temporary,
		'SecretKey' => getenv('WD_TEST_PARENT_FILE_RETENTION') === '1' ?
			'disposable-parent-file-retention-main-fixture-key-only' : 'isolated-wikidebates-tests',
		'CacheDirectory' => $temporary,
		'MainCacheType' => CACHE_NONE,
		'MessageCacheType' => CACHE_NONE,
		'ParserCacheType' => (defined('WD_TEST_SEO_PUBLICATION_CACHE') || defined('WD_TEST_CREATION_CACHE') || $semanticCacheLab) ? CACHE_DB : CACHE_NONE,
		// Do not change the settings of existing integration suites.
		...(defined('WD_TEST_PAGE_OWNED_CACHE') ? [
			'UseFileCache' => true,
			'FileCacheDirectory' => $temporary . '/vector-files',
			'FileCacheDepth' => 0,
			'UseGzip' => false,
			'CacheEpoch' => '20200101000000',
			'DefaultSkin' => 'vector'
		] : []),
		...(defined('WD_TEST_LUA_ARCHIVE_DESTINATION') ? [
			'ExtraNamespaces' => [3200 => 'Archive', 3201 => 'Discussion_archive'],
			'NonincludableNamespaces' => [3200, 3201]
		] : []),
		'UseDatabaseMessages' => defined('WD_I18N_TEST'),
		'JobRunRate' => 0,
		// The isolated lab inspects legacy jobs without consuming them implicitly.
		'JobTypesExcludedFromDefaultQueue' => ['wikidebatesSemanticCachePurge'],
		...(defined('WD_TEST_GRAPH_NAVIGATION_CACHE') ? [
			'WikidebatesNativeGraphCachePilotTitles' => ['WD_incremental_child'],
			'WikidebatesNativeGraphCachePilotContract' => hash('sha256', 'fixture only local renewal ' . (getenv('WD_TEST_LANGUAGE') ?: 'en'))
		] : []),
		...(defined('WD_TEST_GRAPH_READ_REVIEW') ? [
			'WikidebatesNativeGraphReadReview' => WD_TEST_GRAPH_READ_REVIEW
		] : []),
		...(defined('WD_TEST_GRAPH_SMW_REVIEW') ? [
			'WikidebatesNativeGraphCachePilotTitles' => WD_TEST_GRAPH_SMW_REVIEW['pilot_titles'],
			'WikidebatesNativeGraphCachePilotContract' => WD_TEST_GRAPH_SMW_CONTRACT,
			'WikidebatesNativeGraphNavigationReview' => WD_TEST_GRAPH_SMW_REVIEW
		] : []),
		'WikidebatesReadingFragments' => $semanticCacheLab || defined('WD_TEST_GRAPH_RENDER_CACHE'),
		'WikidebatesReadingCacheDirectory' => $semanticCacheLab || defined('WD_TEST_GRAPH_RENDER_CACHE') ? $temporary : false,
		...(defined('WD_TEST_GRAPH_RENDER_CACHE') ? [
			'WikidebatesNativeGraphCacheReuse' => true,
			'WikidebatesNativeGraphParentFileRetention' => getenv('WD_TEST_PARENT_FILE_RETENTION') === '1'
		] : []),
		...(defined('WD_TEST_GRAPH_PREWARM_WINDOW') ? [
			'WikidebatesNativeGraphHtmlCacheReuse' => true
		] : []),
		'WikidebatesCachePreparationDirectory' => defined('WD_TEST_SEO_PUBLICATION_CACHE') || defined('WD_TEST_GRAPH_QUEUE') ? $temporary : false,
		...(defined('WD_TEST_PENDING_MOBILE_PROFILE') ? [
			'PageLanguageUseDB' => true,
			'MinervaFileCacheSharedMobileProfile' => true
		] : []),
		...(defined('WD_TEST_STRUCTURAL_QUEUE_WORKER') ? [
			'UseFileCache' => true,
			'FileCacheDirectory' => $temporary . '/vector-files',
			'WikidebatesReadingFragments' => true,
			'WikidebatesReadingPrewarm' => true,
			'WikidebatesReadingCacheDirectory' => $temporary . '/reading-files',
			'WikidebatesReadingArgumentCategory' => 'WD_fixture_argument',
			'MinervaFileCacheEnabled' => true,
			'MinervaFileCacheDebugHeaders' => true
		] : []),
		'ShowExceptionDetails' => true,
		...(defined('WD_TEST_STORED_RENDER_PROFILE') ? StoredRenderProfile::settings(true) : [])
	]);
	if (defined('WD_TEST_MAP_PERFORMANCE')) {
		$socket = getenv('WD_MAP_PERF_REDIS_SOCKET');
		if (getenv('WD_MAP_PERF_DISPOSABLE') !== '1' || !$socket ||
			!str_starts_with(dirname($socket), '/tmp/wd-map-perf.') ||
			basename($socket) !== 'redis.sock' || is_link($socket) || filetype($socket) !== 'socket') {
			throw new RuntimeException('Map benchmarks require a private disposable Redis socket');
		}
		$settings->overrideConfigValues([
			'MainCacheType' => 'wd-map-perf',
			'ParserCacheType' => 'wd-map-perf',
			'ObjectCaches' => \MediaWiki\MainConfigSchema::ObjectCaches['default'] + [
				'wd-map-perf' => ['class' => \Wikimedia\ObjectCache\RedisBagOStuff::class,
					'servers' => [$socket], 'persistent' => false, 'automaticFailover' => false]
			]
		]);
	}
	if (defined('WD_FULLSTACK_TEST')) {
		// These paths always belong to the new temporary SQLite installation above.
		$GLOBALS['smwgConfigFileDir'] = $temporary;
		$GLOBALS['smwgEnabledDeferredUpdate'] = true;
		$GLOBALS['smwgEnableUpdateJobs'] = true;
		if (defined('WD_TEST_NO_SEMANTIC_REVISION_METADATA')) {
			$GLOBALS['smwgPageSpecialProperties'] = [];
		}
		if ($semanticCacheLab) {
			$GLOBALS['smwgEnabledQueryDependencyLinksStore'] = true;
			$GLOBALS['smwgQueryProfiler'] = 0;
			$GLOBALS['smwgQueryResultCacheType'] = 0;
		}
		$GLOBALS['wgScribuntoDefaultEngine'] = 'luastandalone';
		// Test-only oracle: retained Lua snapshots still call HTML Tags.
		// Native production renderers and default test configurations do not.
		if (getenv('WD_FULLSTACK_LEGACY_HTMLTAGS') === '1') {
			$GLOBALS['wgHTMLTagsAttributes'] = ['a' => ['href', 'data-href', 'class', 'title'],
				'script' => ['class', 'type']];
		}
	}
	foreach (array_filter(explode(',', getenv('WD_TEST_EXTENSIONS') ?: '')) as $extension) {
		if (!in_array($extension, ['Scribunto', 'ParserFunctions', 'Cite', 'PageForms', 'PageFormsWikidebates', 'ShortDescription', 'Variables', 'Arrays', 'Loops', 'VariablesLua', 'WikiSEO', 'HTMLTags', 'SemanticMediaWiki', 'SemanticResultFormats', 'SemanticScribunto'], true)) {
			throw new RuntimeException('Unsupported test extension: ' . $extension);
		}
		wfLoadExtension($extension);
	}
	if (defined('WD_TEST_LINK_PREVIEW')) {
		$GLOBALS['wgPFEnableStringFunctions'] = true;
	}
	if ($semanticCacheLab || defined('WD_TEST_LINK_PREVIEW') || defined('WD_TEST_GRAPH_RENDER_CACHE') ||
		defined('WD_TEST_GRAPH_PANEL_SKIN')) {
		wfLoadSkin('Vector');
	}
	if (defined('WD_TEST_PENDING_MOBILE_PROFILE')) {
		wfLoadSkin('MinervaNeue');
		wfLoadExtension('MobileFrontend');
		wfLoadExtension('MinervaFileCache');
	}
	if (defined('WD_TEST_LUA_ARCHIVE')) {
		wfLoadExtension('WikidebatesLuaArchive', dirname(__DIR__) . '/lua-archive/extension.json');
	}
	if (!defined('WD_TEST_WITHOUT_WIKIDEBATES')) {
		wfLoadExtension('Wikidebates', dirname(__DIR__) . '/extension.json');
	}
}
if (defined('WD_FULLSTACK_TEST') && getenv('WD_FULLSTACK_AUTOLOAD')) {
	// Optional dependency autoloader for manual isolated SMW installations.
	require getenv('WD_FULLSTACK_AUTOLOAD');
}
require MW_INSTALL_PATH . '/includes/BootstrapHelperFunctions.php';
require MW_INSTALL_PATH . '/includes/Setup.php';
require __DIR__ . '/bootstrap.php';
