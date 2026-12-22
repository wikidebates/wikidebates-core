<?php
/** Disposable PHP CLI/FPM compatibility probe. Not a MediaWiki installation. */
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;

require_once dirname( __DIR__ ) . '/src/ArgumentGraph/GraphValidationContext.php';

$hash = static fn ( array $data ): string => hash( 'sha256', serialize( $data ) );
$manifest = file_get_contents( dirname( __DIR__ ) . '/extension.json' );
$components = [ 'Wikidebates' => [ null, hash( 'sha256', $manifest ) ] ];
$rows = [];
foreach ( [ 'fr', 'en' ] as $language ) {
	$settings = [ 'LanguageCode' => $language, 'CacheEpoch' => '20261218170000',
		'GroupPermissions' => [ '*' => [ 'read' => true ] ] ];
	$versions = [ '1.43.14-fixture', PHP_VERSION, $language, 'projection-fixture' ];
	$parts = [
		'settings_sha256' => $hash( $settings ),
		'components_sha256' => $hash( $components ),
		'hook_descriptions_sha256' => $hash( [ 'fixture hook' ] ),
		'wikidebates_source_sha256' => hash_file( 'sha256',
			dirname( __DIR__ ) . '/src/ArgumentGraph/GraphValidationContext.php' ),
		'versions_sha256' => $hash( $versions ),
		'native_config_sha256' => $hash( [ $language, 'fixture native config' ] ),
	];
	$rows[$language] = [
		'exact' => $hash( $parts ),
		'parts' => $parts,
		'compatibility' => GraphValidationContext::maintenanceCompatibility( $settings, $parts, $versions,
			$components, $manifest ),
		'no_manifest' => GraphValidationContext::maintenanceCompatibility( $settings, $parts, $versions ),
	];
}
if ( PHP_SAPI !== 'cli' ) {
	header( 'Content-Type: application/json' );
}
echo json_encode( [ 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'wikis' => $rows ], JSON_THROW_ON_ERROR ), "\n";
