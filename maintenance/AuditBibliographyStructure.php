<?php

/** Offline: no MediaWiki configuration, network or database connection. */
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceStructure.php';

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceStructure;

if ( PHP_SAPI !== 'cli' || $argc !== 3 ) {
	fwrite( STDERR, "Usage: php maintenance/AuditBibliographyStructure.php EXPORT.json REPORT.json\n" );
	exit( 1 );
}

try {
	$input = Reconciliation::readJson( $argv[1] );
	$report = ReferenceStructure::audit( $input['data'] );
	$report['source_sha256'] = $input['sha256'];
	Reconciliation::writeJson( $argv[2], $report );
	echo json_encode( $report['statistics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
	if ( $report['statistics']['distinct_references'] === 0 ) {
		echo "WARNING: Empty export; check the source inventory.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
