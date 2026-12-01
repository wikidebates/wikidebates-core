<?php

/**
 * Paired native creation study, on private MariaDB + Redis only.
 * This driver is identical for the baseline and the throwaway candidate.
 */
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_MAP_PERFORMANCE', true );
define( 'WD_TEST_STORED_RENDER_PROFILE', true );
require __DIR__ . '/../debatephp/tests/integration/StoredRenderProfile.php';

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use SMW\DataItems\WikiPage as SemanticPage;
use Wikimedia\ScopedCallback;

$lang = $argv[1] ?? '';
$variant = $argv[2] ?? '';
$destination = $argv[3] ?? '';
$pass = (int)getenv( 'WD_CREATION_PERF_PASS' );
$socket = getenv( 'WD_MAP_PERF_REDIS_SOCKET' );
$install = getenv( 'MW_INSTALL_PATH' );
if ( !in_array( $lang, [ 'fr', 'en' ], true ) ||
	!in_array( $variant, [ 'baseline', 'prepared' ], true ) ||
	!in_array( $pass, [ 1, 2 ], true ) || !$destination ||
	!$install || is_file( $install . '/LocalSettings.php' ) ||
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ||
	getenv( 'WD_MAP_PERF_DISPOSABLE' ) !== '1' || !$socket ||
	!str_starts_with( dirname( $socket ), '/tmp/wd-map-perf.' ) ||
	basename( $socket ) !== 'redis.sock' || is_link( $socket ) || filetype( $socket ) !== 'socket' ) {
	throw new RuntimeException( 'An explicitly disposable paired MariaDB/Redis laboratory is required' );
}
putenv( 'WD_TEST_LANGUAGE=' . $lang );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
$redis = new Redis();
if ( !$redis->connect( $socket ) || !$redis->flushDB() ) {
	throw new RuntimeException( 'Private Redis unavailable' );
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';
$services = MediaWikiServices::getInstance();
check( $services->getObjectCacheFactory()->getLocalClusterInstance() instanceof
	\Wikimedia\ObjectCache\RedisBagOStuff, 'Real Redis backend' );
same( 'mysql', $services->getMainConfig()->get( 'DBtype' ), 'Real MariaDB backend' );
$fsUser = \MediaWiki\User\User::newSystemUser( 'WD creation benchmark', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
require __DIR__ . '/argumentCreationSemanticFixtures.php';

function creationSqlCount(): int {
	$count = 0;
	foreach ( Profiler::instance()->getFunctionStats() as $row ) {
		if ( preg_match( '/^(?:role-primary:\s*)?(SELECT|INSERT|UPDATE|DELETE|REPLACE|SHOW|SET|BEGIN|START|COMMIT|ROLLBACK|EXPLAIN|WITH|DESCRIBE|CREATE|DROP|ALTER|TRUNCATE|SAVEPOINT|RELEASE|LOCK|UNLOCK)\b/i', $row['name'] ) ) {
			$count += $row['calls'];
		}
	}
	return $count;
}

check( Profiler::instance() instanceof ProfilerSectionOnly, 'Native SQL profiler active' );
$sqlBefore = creationSqlCount();
$id = $services->getConnectionProvider()->getReplicaDatabase()->newSelectQueryBuilder()
	->select( 'page_id' )->from( 'page' )->where( [ 'page_id' => Title::newFromText( $debate )->getArticleID() ] )
	->caller( __METHOD__ )->fetchField();
check( (int)$id > 0 && creationSqlCount() > $sqlBefore, 'Actual SELECT profiling verified' );

// Keep user properties and structural SMW metadata, excluding timestamps,
// revision author metadata and other per-run internal accounting fields.
function creationSnapshot( string $name ): array {
	$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
	$store->clear();
	$snapshot = fsSnapshot( $store->getSemanticData( SemanticPage::newFromTitle( Title::newFromText( $name ) ) ), true );
	$normalize = static function ( array $node ) use ( &$normalize ): array {
		$node['properties'] = array_filter( $node['properties'],
			static fn ( string $key ): bool => !str_starts_with( $key, '_' ) ||
				in_array( $key, [ '_INST', '_SKEY', '_REDI', '_ERRC', '_SOBJ', '_TYPE', '_UNIT', '_SUBP', '_SUBC' ], true ),
			ARRAY_FILTER_USE_KEY );
		$node['subobjects'] = array_map( $normalize, $node['subobjects'] );
		return $node;
	};
	return $normalize( $snapshot );
}

$phase = null;
$focus = [];
$events = [];
$countEvent = static function ( string $event, ?Title $title ) use ( &$phase, &$focus, &$events ): void {
	if ( $phase === null || !$title ) {
		return;
	}
	$kind = $focus[$title->getPrefixedDBkey()] ?? 'other';
	$events[$phase][$event][$kind]++;
};
$hooks = $services->getHookContainer();
$parseScope = $hooks->scopedRegister( 'ParserAfterParse',
	static function ( $parser ) use ( $countEvent ): void {
		$countEvent( 'parses', $parser->getTitle() );
	} );
$storeScope = $hooks->scopedRegister( 'SMW::Store::AfterDataUpdateComplete',
	static function ( $store, $data ) use ( $countEvent ): void {
		$countEvent( 'semantic_writes', $data->getSubject()->getTitle() );
	} );
$measure = static function ( string $name, callable $call ) use ( &$phase, &$events ) {
	$phase = $name;
	$events[$name] = [
		'parses' => [ 'parent' => 0, 'child' => 0, 'other' => 0 ],
		'semantic_writes' => [ 'parent' => 0, 'child' => 0, 'other' => 0 ],
	];
	$sql = creationSqlCount();
	$start = hrtime( true );
	try {
		return $call();
	} finally {
		$events[$name]['ms'] = ( hrtime( true ) - $start ) / 1e6;
		$events[$name]['sql_queries'] = creationSqlCount() - $sql;
		$phase = null;
	}
};

fsSave( 'Property:WD creation note', '[[Has type::Text]]' );
for ( $i = 1; $i <= 100; $i++ ) {
	// Existing titled arguments, not red links.
	fsSave( 'WD creation sibling ' . $i, '{{' . $config['argumentTemplate'] . '|' .
		$summary . '=Existing synthetic sibling}}' );
}
fsFlush();

$append = static function ( string $source, string $target, string $role ) use ( $config ): string {
	$plan = AutoParentLink::planLink( $source, $target, $role, $config );
	same( 'insert', $plan['status'], 'Real literal parent fixture' );
	return $plan['text'];
};
$rows = [];
$sizes = $pass === 1 ? [ 3, 100 ] : [ 100, 3 ];
foreach ( $sizes as $size ) {
	$rootName = 'WD creation benchmark debate ' . $size;
	$argName = 'WD creation benchmark argument ' . $size;
	$argText = '{{' . $config['argumentTemplate'] . '|' . $summary . '=Benchmark parent}}';
	fsSave( $argName, $argText );
	$rootText = $append( '{{' . $config['debateTemplate'] . '}}', $argName, $roles[0] );
	for ( $i = 1; $i <= $size; $i++ ) {
		$sibling = 'WD creation sibling ' . $i;
		$rootText = $append( $rootText, $sibling, $roles[$i % 2] );
		$argText = $append( $argText, $sibling, $roles[2 + $i % 2] );
	}
	// The production update must preserve semantic annotations outside the
	// native renderer, including genuine typed subobjects.
	$tail = "\n{{#set:WD creation note=Parent annotation}}\n" .
		"{{#subobject:WD-proof|WD creation note=Subobject annotation}}";
	fsSave( $rootName, $rootText . $tail );
	fsFlush();
	fsSave( $argName, $argText . $tail );
	fsFlush();
	foreach ( [ 'arg_pro', 'arg_con', 'justif', 'obj' ] as $index => $key ) {
		$parentName = $index < 2 ? $rootName : $argName;
		$parent = Title::newFromText( $parentName );
		for ( $round = 0; $round < 3; $round++ ) {
			$childName = "WD creation benchmark child $size $index $round";
			$child = Title::newFromText( $childName );
			$focus = [ $parent->getPrefixedDBkey() => 'parent', $child->getPrefixedDBkey() => 'child' ];
			$events = [];
			$text = '{{' . $config['argumentTemplate'] . '|' . $config['initializationParam'] . '=' .
				$roles[$index] . '@' . $parent->getArticleID() . '|' . $summary . '=New synthetic argument}}';
			$store->clear();
			$guard = DeferredUpdates::preventOpportunisticUpdates();
			try {
				$measure( 'save', static function () use ( $services, $childName, $text ): void {
					fsSave( $childName, $text );
					$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				} );
				$pendingAfterSave = DeferredUpdates::pendingUpdatesCount();
				$measure( 'presend', static function () use ( $services ): void {
					DeferredUpdates::doUpdates( DeferredUpdates::PRESEND );
					$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				} );
				$pendingAfterPresend = DeferredUpdates::pendingUpdatesCount();
				// No diagnostic queries, explicit purge or jobs before first view.
				$store->clear();
				$first = $measure( 'first_view', static fn () =>
					$services->getWikiPageFactory()->newFromTitle( $child )->getParserOutput( ParserOptions::newFromAnon() ) );
				check( $first instanceof \MediaWiki\Parser\ParserOutput && $first->isCacheable(), 'First view is cacheable' );
				$dom = new DOMDocument();
				@$dom->loadHTML( '<?xml encoding="UTF-8">' . $first->getText(), LIBXML_NONET );
				$xpath = new DOMXPath( $dom );
				$kind = $index % 2 === 0 ? 'is-pro' : 'is-against';
				$links = $xpath->query( '//div[contains(@class,"bandeau-en-tete") and contains(@class,"wk-icon-argument") and contains(@class,"' .
					$kind . '")]//a[@title="' . $parentName . '"]' );
				check( $links->length > 0, 'First native view shows correct parent without reload' );
				$expected = [ 9, $child->getDBkey() . '#0##' ];
				$expectedDebate = [ 9, str_replace( ' ', '_', $rootName ) . '#0##' ];
				check( in_array( $expected, fsValues( $parentName, $prop( $key ) ), true ), 'Parent relation already indexed' );
				check( in_array( $expectedDebate, fsValues( $childName, $prop( 'parent_debate' ) ), true ),
					'Child debate membership already indexed' );
				if ( $index >= 2 ) {
					check( in_array( [ 9, $parent->getDBkey() . '#0##' ],
						fsValues( $childName, $prop( 'parent_argument' ) ), true ), 'Child argument parent already indexed' );
				}
				$before = [ 'parent' => creationSnapshot( $parentName ), 'child' => creationSnapshot( $childName ) ];
				check( $before['parent']['subobjects'] !== [], 'Genuine parent subobject persisted' );
				$jobs = $measure( 'postsend_jobs', static fn () => fsFlush() );
			} finally {
				ScopedCallback::consume( $guard );
			}
			$after = [ 'parent' => creationSnapshot( $parentName ), 'child' => creationSnapshot( $childName ) ];
			check( in_array( $expected, fsValues( $parentName, $prop( $key ) ), true ), 'Parent relation survives jobs' );
			check( in_array( $expectedDebate, fsValues( $childName, $prop( 'parent_debate' ) ), true ), 'Child membership survives jobs' );
			$warm = $measure( 'warm_view', static fn () =>
				$services->getWikiPageFactory()->newFromTitle( $child )->getParserOutput( ParserOptions::newFromAnon() ) );
			check( $warm && str_contains( $warm->getText(), $parentName ), 'Warm view still correct' );
			// Include warm-up in the functional parity check, but not statistics.
			$rows[] = [
				'items_initial' => $size, 'role' => $key, 'round' => $round,
				'measured' => $round > 0, 'phases' => $events, 'jobs' => $jobs,
				'pending_after_save' => $pendingAfterSave, 'pending_after_presend' => $pendingAfterPresend,
				'semantic_before_jobs' => $before, 'semantic_after_jobs' => $after,
			];
			fsFlush();
		}
		echo "WD_CREATION_CASE $variant $pass $lang $size $key\n";
	}
}
$parseScope = null;
$storeScope = null;
fsAssertEmptyPerformanceQueue();
file_put_contents( $destination, json_encode( [
	'variant' => $variant, 'pass' => $pass, 'lang' => $lang,
	'php' => PHP_VERSION, 'smw' => SMW_VERSION,
	'backend' => 'MariaDB/Redis', 'rows' => $rows
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
echo "OK: paired creation diagnostics ($variant / $lang / $pass)\n";
