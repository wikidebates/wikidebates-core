<?php

/** Offline: no MediaWiki configuration or database connection. */
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;

if ( PHP_SAPI !== 'cli' || $argc !== 3 ) {
	fwrite( STDERR, "Usage: php maintenance/AuditBibliography.php EXPORT.json AUDIT.json\n" );
	exit( 1 );
}

try {
	$input = Reconciliation::readJson( $argv[1] );
	$snapshot = $input['data'];
	Reconciliation::snapshot( $snapshot );
	$groups = Reconciliation::candidates( $snapshot['references'] );
	$covered = [];
	foreach ( $groups as $group ) {
		foreach ( $group['hashes'] as $hash ) {
			$covered[$hash] = true;
		}
	}
	$references = [];
	foreach ( $snapshot['references'] as $record ) {
		if ( isset( $covered[$record['hash']] ) ) {
			$references[] = [
				'hash' => $record['hash'], 'fields' => $record['fields'],
				'page_count' => count( $record['pages'] ),
				'occurrences' => $record['occurrences'],
			];
		}
	}
	// The AI needs only metadata and frequency, not page IDs or revision IDs.
	Reconciliation::writeJson( $argv[2], [
		'version' => Reconciliation::VERSION, 'wiki' => $snapshot['wiki'],
		'language' => $snapshot['language'], 'snapshot_sha256' => $input['sha256'],
		'statistics' => $snapshot['statistics'] ?? [],
		'candidate_groups' => $groups, 'references' => $references,
		'ungrouped_count' => count( $snapshot['references'] ) - count( $references ),
	] );
	echo count( $groups ) . ' candidate groups, ' . count( $references ) . " distinct candidate references.\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}
