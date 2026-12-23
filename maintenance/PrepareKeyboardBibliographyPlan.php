<?php

/** Offline: prepare a new plan and a review. Never access a wiki database. */
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;

if ( PHP_SAPI !== 'cli' || $argc !== 6 ) {
	fwrite( STDERR, "Usage: php PrepareKeyboardBibliographyPlan.php ORIGINAL_EXPORT OLD_PLAN CURRENT_EXPORT NEW_PLAN REVIEW\n" );
	exit( 1 );
}

try {
	$old = Reconciliation::readJson( $argv[1] );
	$previous = Reconciliation::readJson( $argv[2] );
	$current = Reconciliation::readJson( $argv[3] );
	$result = Reconciliation::rebaseKeyboardPlan(
		$old['data'], $old['sha256'], $previous['data'], $current['data'], $current['sha256']
	);
	$review = Reconciliation::keyboardReview( $current['data'], $current['sha256'], $result['plan'] );
	$summary = [
		'previous_proposals' => count( $previous['data']['corrections'] ),
		'retained_proposals' => count( $result['plan']['corrections'] ),
		'skipped_proposals' => count( $result['skipped'] ),
		'pages' => $review['pages'], 'occurrences' => $review['occurrences'],
		'groups' => count( $review['groups'] ), 'unsafe_pages' => $review['unsafe_pages'],
	];
	Reconciliation::writeJson( $argv[4], $result['plan'] );
	Reconciliation::writeJson( $argv[5], [
		'wiki' => $current['data']['wiki'], 'snapshot_sha256' => $current['sha256'],
		'statistics' => $summary, 'skipped_previous_proposals' => $result['skipped'],
		'changes' => $review['groups'],
	] );
	echo json_encode( $summary, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}
