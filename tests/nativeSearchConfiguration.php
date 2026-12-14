<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\Search\NativeSearchSettings as Settings;

$manifest = json_decode( file_get_contents( dirname( __DIR__ ) . '/extension.json' ), true, 64, JSON_THROW_ON_ERROR );
same( 'native', $manifest['config']['WikidebatesNativeSearchMode']['value'], 'No implicit activation on fresh installations' );

foreach ( [ 'native', 'hybrid', 'indexing', 'full', 'invalid', null, [] ] as $mode ) {
	$flags = Settings::resolve( $mode, [] );
	$hybrid = in_array( $mode, [ 'hybrid', 'indexing', 'full' ], true );
	foreach ( Settings::HYBRID_FLAGS as $flag ) {
		same( $hybrid, $flags[$flag], 'Preset hybrid feature: ' . $flag );
	}
	same( in_array( $mode, [ 'indexing', 'full' ], true ),
		$flags['WikidebatesNativeSearchTypeIndexEnabled'], 'Index migration gate' );
	same( $mode === 'full', $flags['WikidebatesNativeSearchTypeFiltersEnabled'], 'Public filters gate' );
	foreach ( $flags as $flag => $enabled ) {
		same( null, $manifest['config'][$flag]['value'], 'Legacy setting inherits the preset: ' . $flag );
		same( !$enabled, Settings::resolve( $mode, [ $flag => !$enabled ] )[$flag], 'Explicit legacy override wins' );
		same( $enabled, Settings::resolve( $mode, [ $flag => null ] )[$flag], 'Null inherits' );
	}
}

$full = Settings::resolve( 'full', [] );
same( $full, Settings::resolve( 'native', array_fill_keys( array_keys( $full ), true ) ),
	'Existing fully enabled configuration unchanged' );
same( array_fill_keys( array_keys( $full ), false ), Settings::resolve( 'full', array_fill_keys( array_keys( $full ), false ) ),
	'Explicit emergency switches are not ignored' );
same( null, Settings::alternatives( null, false, 'CirrusSearch', true ), 'Native mode does not register typed backend' );
same( null, Settings::alternatives( null, true, 'SearchMySQL', true ), 'Non-Cirrus default remains unchanged' );
same( null, Settings::alternatives( null, true, 'CirrusSearch', false ), 'Missing extension remains safe' );
same( [ Settings::BACKEND ], Settings::alternatives( null, true, 'CirrusSearch', true ), 'Automatic backend registration' );
same( [ 'OtherBackend', Settings::BACKEND ], Settings::alternatives( [ 'OtherBackend' ], true, 'CirrusSearch', true ),
	'Other alternative engines preserved' );
same( [ 'OtherBackend', Settings::BACKEND ], Settings::alternatives( [ 'OtherBackend', Settings::BACKEND ], true, 'CirrusSearch', true ),
	'Legacy backend registration not duplicated' );
same( [ Settings::BACKEND ], Settings::alternatives( [ Settings::BACKEND ], false, 'CirrusSearch', true ),
	'Existing explicit alternative remains available' );
echo "OK: search presets, migration gates, legacy settings and alternative backend registration\n";
