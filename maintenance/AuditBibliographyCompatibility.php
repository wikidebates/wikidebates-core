<?php

/** Offline: reads only a complete public index report, not wiki pages. */
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceCompatibility.php';

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceCompatibility;

if ( PHP_SAPI !== 'cli' || $argc !== 3 ) {
	fwrite( STDERR, "Usage: php maintenance/AuditBibliographyCompatibility.php DAILY.json REPORT.json\n" );
	exit( 1 );
}

try {
	$input = Reconciliation::readJson( $argv[1] );
	$start = hrtime( true );
	$report = ReferenceCompatibility::fromDaily( $input['data'] );
	$report['source_sha256'] = $input['sha256'];
	$report['source_generated_at'] = $input['data']['generated_at'] ?? null;
	$report['empty_index_warning'] = $report['statistics']['distinct_exact_references'] === 0;
	$report['statistics']['analysis_ms'] = round( ( hrtime( true ) - $start ) / 1e6, 3 );
	Reconciliation::writeJson( $argv[2], $report );
	echo json_encode( $report['statistics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
	if ( $report['empty_index_warning'] ) {
		echo "WARNING: No current public index rows; verify the index before interpreting this report.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
