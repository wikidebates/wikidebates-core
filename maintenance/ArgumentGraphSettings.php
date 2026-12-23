<?php

/**
 * Private maintenance config wrapper. Use --conf with this file and point
 * WD_GRAPH_BASE_SETTINGS at the ordinary farm config. Only this CLI process
 * loads the pinned experimental extension; nothing edits the live config.
 */
if ( PHP_SAPI !== 'cli' ) {
	throw new RuntimeException( 'Graph campaign config is CLI-only' );
}
$wdGraphBaseSettings = getenv( 'WD_GRAPH_BASE_SETTINGS' );
if ( !is_string( $wdGraphBaseSettings ) || !str_starts_with( $wdGraphBaseSettings, '/' ) ||
	!is_file( $wdGraphBaseSettings ) || realpath( $wdGraphBaseSettings ) === __FILE__ ) {
	throw new RuntimeException( 'Expected an absolute base farm settings path' );
}
$wdGraphServer = getenv( 'WD_GRAPH_SERVER' );
if ( $wdGraphServer !== false && $wdGraphServer !== '' ) {
	if ( !preg_match( '/\A[a-zA-Z0-9.-]+\z/D', $wdGraphServer ) ) {
		throw new RuntimeException( 'Invalid explicit farm server name' );
	}
	$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = $wdGraphServer;
}
$wdGraphReturnedSettings = require $wdGraphBaseSettings;
if ( defined( 'MW_SETUP_CALLBACK' ) ) {
	throw new RuntimeException( 'Base settings already define MW_SETUP_CALLBACK; use an explicitly reviewed private config' );
}
function wdGraphReplaceManifest( $settings ): void {
	// The hosting farm disables limit reports for web requests. Private
	// projections require all five counters, without raising any limit.
	// Apply after the ordinary/farm settings, before parser initialization.
	$settings->overrideConfigValue( 'EnableParserLimitReporting', true );
	$registry = ExtensionRegistry::getInstance();
	$queue = array_keys( $registry->getQueue() );
	$manifest = realpath( dirname( __DIR__ ) . '/extension.json' );
	$replaced = 0;
	foreach ( $queue as &$path ) {
		$info = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		if ( ( $info['name'] ?? null ) === 'Wikidebates' ) {
			$path = $manifest;
			$replaced++;
		}
	}
	unset( $path );
	if ( $manifest === false || $replaced !== 1 ) {
		throw new RuntimeException( 'Expected exactly one queued Wikidebates manifest' );
	}
	$registry->clearQueue();
	foreach ( $queue as $path ) {
		$registry->queue( $path );
	}
}
define( 'MW_SETUP_CALLBACK', 'wdGraphReplaceManifest' );
return $wdGraphReturnedSettings;
