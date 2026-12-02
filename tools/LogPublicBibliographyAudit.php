<?php

// Emit metadata only, for analysis from the workflow logs. Complete original
// snapshot and audit are retained in the private-to-repository job artifact.
if ( PHP_SAPI !== 'cli' || $argc !== 2 ) {
	exit( 1 );
}
$data = json_decode( file_get_contents( $argv[1] ), true, 512, JSON_THROW_ON_ERROR );
function auditLine( string $type, array $value ): void {
	echo 'WD_AUDIT_' . $type . ' ' . json_encode(
		$value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
	) . "\n";
}
auditLine( 'META', array_intersect_key( $data, array_flip( [
	'version', 'wiki', 'language', 'snapshot_sha256', 'statistics', 'ungrouped_count',
] ) ) );
$covered = [];
foreach ( $data['candidate_groups'] as $group ) {
	auditLine( 'GROUP', $group );
	foreach ( $group['hashes'] as $hash ) {
		$covered[$hash] = true;
	}
}
foreach ( $data['references'] as $record ) {
	if ( isset( $covered[$record['hash']] ) ) {
		auditLine( 'REFERENCE', $record );
	}
}
auditLine( 'END', [ 'groups' => count( $data['candidate_groups'] ), 'grouped_references' => count( $covered ) ] );
