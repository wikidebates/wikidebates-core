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
