<?php

/** Offline: full exports only, no MediaWiki configuration or database. */
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceAuthorAudit.php';

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceAuthorAudit;

if ( PHP_SAPI !== 'cli' || !in_array( $argc, [ 4, 5 ], true ) ) {
	fwrite( STDERR, "Usage: php maintenance/PrepareBibliographyEnrichment.php FR-EXPORT.json EN-EXPORT.json NEW-OUTPUT-DIR [EVIDENCE.json]\n" );
	exit( 1 );
}

try {
	$result = ReferenceAuthorAudit::prepare( [
		'fr' => Reconciliation::readJson( $argv[1] ),
		'en' => Reconciliation::readJson( $argv[2] ),
	], $argc === 5 ? Reconciliation::readJson( $argv[4] )['data'] : null );
	if ( !mkdir( $argv[3], 0700 ) ) {
		throw new RuntimeException( 'Output directory must be new.' );
	}
	foreach ( $result['plans'] as $language => $plan ) {
		Reconciliation::writeJson( $argv[3] . '/' . $language . '-plan.json', $plan );
	}
	Reconciliation::writeJson( $argv[3] . '/authors-review.json', $result['report'] );
	echo json_encode( $result['report']['statistics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
	echo "Proposals only; no wiki pages edited.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
