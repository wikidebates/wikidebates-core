<?php

/** Private config override and manifest selection; no database or live settings. */
final class ExtensionRegistry {
	private static self $instance;
	public array $queue = [];
	public static function getInstance(): self {
		return self::$instance ??= new self();
	}
	public function getQueue(): array {
		return $this->queue;
	}
	public function clearQueue(): void {
		$this->queue = [];
	}
	public function queue( string $path ): void {
		$this->queue[$path] = filemtime( $path );
	}
}

final class FixtureGraphSettings {
	public array $values = [ 'EnableParserLimitReporting' => false, 'MaxTemplateDepth' => 40 ];
	public function overrideConfigValue( string $key, mixed $value ): void {
		$this->values[$key] = $value;
	}
}

$dir = sys_get_temp_dir() . '/wd-graph-settings-' . bin2hex( random_bytes( 8 ) );
mkdir( $dir, 0700 );
try {
	file_put_contents( "$dir/original.json", '{"name":"Wikidebates"}' );
	file_put_contents( "$dir/other.json", '{"name":"Other"}' );
	file_put_contents( "$dir/LocalSettings.php", '<?php $wgEnableParserLimitReporting = false; return null;' );
	putenv( "WD_GRAPH_BASE_SETTINGS=$dir/LocalSettings.php" );
	putenv( 'WD_GRAPH_SERVER=en.example.test' );
	$registry = ExtensionRegistry::getInstance();
	$registry->queue( "$dir/other.json" );
	$registry->queue( "$dir/original.json" );
	require dirname( __DIR__ ) . '/maintenance/ArgumentGraphSettings.php';
	$settings = new FixtureGraphSettings();
	call_user_func( MW_SETUP_CALLBACK, $settings );
	if ( $settings->values !== [ 'EnableParserLimitReporting' => true, 'MaxTemplateDepth' => 40 ] ||
		array_keys( $registry->getQueue() ) !== [
			"$dir/other.json", realpath( dirname( __DIR__ ) . '/extension.json' )
		] || $_SERVER['HTTP_HOST'] !== 'en.example.test' ) {
		throw new RuntimeException( 'Private graph configuration regression' );
	}
	echo "OK: private limit reports enabled, expansion limits and other extensions preserved\n";
} finally {
	foreach ( glob( "$dir/*" ) as $file ) {
		unlink( $file );
	}
	rmdir( $dir );
}


// A cold runtime bound by the former launcher can only be bridged to a
// reviewed initialized digest, without touching its completed cursor.
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphRuntimeBinding.php';
$cold = str_repeat( 'a', 64 );
$warm = str_repeat( 'b', 64 );
$pair = "$cold:$warm";
$binding = [
	'campaign_id' => str_repeat( 'c', 32 ), 'language' => 'en',
	'database_sha256' => str_repeat( 'd', 64 ), 'capture_sha256' => str_repeat( 'e', 64 ),
	'schema_sha256' => [ 'table' => str_repeat( 'f', 64 ) ], 'runtime_sha256' => $warm,
];
$state = array_replace( $binding, [ 'runtime_sha256' => $cold ] ) + [
	'migration' => 'verified-refresh-v1', 'after' => 100, 'through' => 100, 'scan_complete' => true,
];
$runtime = [
	'status' => 'runtime-observed', 'runtime_sha256' => $warm,
	'before_models_sha256' => $cold, 'before_parser_sha256' => $warm,
	'initialization_changed_parts' => [ 'settings_sha256' ], 'parser_initialization_changed_parts' => [],
];
$next = ArgumentGraphRuntimeBinding::resumeInitialized( $state, $binding, $runtime, $pair );
if ( $next !== array_replace( $state, [
	'runtime_sha256' => $warm, 'initialized_from_runtime_sha256' => $cold,
] ) || ArgumentGraphRuntimeBinding::resumeInitialized( $next, $binding, $runtime, $pair ) !== $next ) {
	throw new RuntimeException( 'Completed cursor preservation or idempotent retry failed' );
}
foreach ( [
	[ array_replace( $state, [ 'scan_complete' => false ] ), $binding, $runtime, $pair ],
	[ array_replace( $state, [ 'after' => 99 ] ), $binding, $runtime, $pair ],
	[ array_replace( $state, [ 'language' => 'fr' ] ), $binding, $runtime, $pair ],
	[ $state, array_replace( $binding, [ 'database_sha256' => str_repeat( '0', 64 ) ] ), $runtime, $pair ],
	[ $state, array_replace( $binding, [ 'schema_sha256' => [] ] ), $runtime, $pair ],
	[ $state, $binding, array_replace( $runtime, [ 'before_models_sha256' => str_repeat( '0', 64 ) ] ), $pair ],
	[ $state, $binding, array_replace( $runtime, [ 'runtime_sha256' => str_repeat( '0', 64 ) ] ), $pair ],
	[ $state, $binding, array_replace( $runtime, [ 'initialization_changed_parts' => [ 'settings_sha256', 'components_sha256' ] ] ), $pair ],
	[ $state, $binding, $runtime, "$cold:$cold" ],
] as $args ) {
	$refused = false;
	try {
		ArgumentGraphRuntimeBinding::resumeInitialized( ...$args );
	} catch ( RuntimeException $error ) {
		$refused = true;
	}
	if ( !$refused ) {
		throw new RuntimeException( 'Unreviewed runtime transition was accepted' );
	}
}
echo "OK: completed initialized runtime bridge, unchanged cursor, idempotent retry and nine refusal cases\n";


// Reproduce the actual cold -> initialized settings mutation in one
// process. A subsequent observation must use the initialized digest.
$initial = [ 'status' => 'runtime-observed', 'runtime_sha256' => $cold,
	'parts' => [ 'settings_sha256' => $cold, 'components_sha256' => $warm ] ];
$initialized = [ 'status' => 'runtime-observed', 'runtime_sha256' => $warm,
	'parts' => [ 'settings_sha256' => $warm, 'components_sha256' => $warm ] ];
$current = $initial;
$commits = 0;
$observe = static function () use ( &$current, $initialized, &$commits ): array {
	return ArgumentGraphRuntimeBinding::observe(
		static function () use ( &$current ): array { return $current; },
		static function () use ( &$current, $initialized ): array {
			$current = $initialized;
			return [ 'status' => 'compatible-models' ];
		},
		static function () use ( &$commits ): void { $commits++; },
		static function (): void {}
	);
};
$first = $observe();
$second = $observe();
if ( $first['runtime_sha256'] !== $warm || $first['before_models_sha256'] !== $cold ||
	$first['initialization_changed_parts'] !== [ 'settings_sha256' ] ||
	$second['runtime_sha256'] !== $warm || $second['before_models_sha256'] !== $warm ||
	$second['initialization_changed_parts'] !== [] || $commits !== 8 ) {
	throw new RuntimeException( 'Runtime preflight must bind only the initialized stable observation' );
}
$calls = 0;
try {
	ArgumentGraphRuntimeBinding::observe(
		static function () use ( &$calls, $initial, $initialized ): array {
			return in_array( ++$calls, [ 2, 3 ], true ) ? $initialized : $initial;
		},
		static fn (): array => [ 'status' => 'compatible-models' ],
		static function (): void {},
		static function (): void {}
	);
	throw new RuntimeException( 'Unstable runtime was accepted' );
} catch ( RuntimeException $error ) {
	if ( $error->getMessage() !== 'Initialized runtime did not stabilize' ) {
		throw $error;
	}
}
echo "OK: initialize before binding and reject later drift\n";


// Reproduce both deferred initialization phases and the reviewed
// English migration recovery. No stored cursor is reset.
$hot = str_repeat( '1', 64 );
$initial['parts']['hook_descriptions_sha256'] = $cold;
$initialized['parts']['hook_descriptions_sha256'] = $cold;
$parserReady = array_replace( $initialized, [ 'runtime_sha256' => $hot ] );
$parserReady['parts']['hook_descriptions_sha256'] = $hot;
$current = $initial;
$parserCalls = 0;
$first = ArgumentGraphRuntimeBinding::observe(
	static function () use ( &$current ): array { return $current; },
	static function () use ( &$current, $initialized ): array {
		$current = $initialized;
		return [ 'status' => 'compatible-models' ];
	},
	static function (): void {},
	static function () use ( &$current, $parserReady, &$parserCalls ): void {
		$current = $parserReady;
		$parserCalls++;
	}
);
if ( $first['runtime_sha256'] !== $hot || $first['before_parser_sha256'] !== $warm ||
	$first['parser_initialization_changed_parts'] !== [ 'hook_descriptions_sha256' ] ||
	$first['initialization_changed_parts'] !== [ 'settings_sha256', 'hook_descriptions_sha256' ] ||
	$parserCalls !== 2 ) {
	throw new RuntimeException( 'Parser must initialize before binding and remain stable on repeated construction' );
}
$hotBinding = array_replace( $binding, [ 'runtime_sha256' => $hot ] );
$bridge = ArgumentGraphRuntimeBinding::resumeInitialized( $next, $hotBinding, $first, "$warm:$hot" );
if ( $bridge !== array_replace( $next, [
	'runtime_sha256' => $hot, 'initialized_from_runtime_sha256' => $warm,
	'prior_initialization_runtime_sha256' => $cold,
] ) || ArgumentGraphRuntimeBinding::resumeInitialized( $bridge, $hotBinding, $first, "$warm:$hot" ) !== $bridge ) {
	throw new RuntimeException( 'Parser initialization bridge must preserve both cursor and prior binding' );
}
foreach ( [
	array_replace( $first, [ 'before_parser_sha256' => $cold ] ),
	array_replace( $first, [ 'parser_initialization_changed_parts' => [ 'hook_descriptions_sha256', 'settings_sha256' ] ] ),
	array_replace( $first, [ 'parser_initialization_changed_parts' => [] ] ),
] as $unreviewed ) {
	$refused = false;
	try {
		ArgumentGraphRuntimeBinding::resumeInitialized( $next, $hotBinding, $unreviewed, "$warm:$hot" );
	} catch ( RuntimeException $error ) {
		$refused = true;
	}
	if ( !$refused ) {
		throw new RuntimeException( 'Unreviewed parser transition accepted' );
	}
}
$current = $initial;
$parserCalls = 0;
try {
	ArgumentGraphRuntimeBinding::observe(
		static function () use ( &$current ): array { return $current; },
		static function () use ( &$current, $initialized ): array {
			$current = $initialized;
			return [ 'status' => 'compatible-models' ];
		},
		static function (): void {},
		static function () use ( &$current, &$parserCalls, $parserReady, $initialized ): void {
			$current = ++$parserCalls === 1 ? $parserReady : $initialized;
		}
	);
	throw new RuntimeException( 'Unstable parser initialization accepted' );
} catch ( RuntimeException $error ) {
	if ( $error->getMessage() !== 'Initialized runtime did not stabilize' ) {
		throw $error;
	}
}
echo "OK: two-phase parser initialization, exact reviewed recovery, repeated-construction stability and refusal of unrelated drift\n";
