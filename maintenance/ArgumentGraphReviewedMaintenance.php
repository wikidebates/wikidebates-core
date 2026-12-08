<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;

/**
 * Explicit review for handing off the completed migration to the deployed
 * maintenance code. The original migration cursor and provenance are not
 * rewritten. Only an explicitly extended reader review selects the separate web domain.
 */
final class ArgumentGraphReviewedMaintenance {
	public static function contract( mixed $review, string $language ): ?string {
		return GraphReadReview::maintenanceContract( $review, $language ) ??
			GraphReadReview::readerContract( $review, $language );
	}

	public static function assertBinding( array $state, array $installed, array $review,
		string $language, string $campaignId ): void {
		if ( self::contract( $review, $language ) === null ||
			( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
			( $state['scan_complete'] ?? null ) !== true ||
			!is_int( $state['after'] ?? null ) || !is_int( $state['through'] ?? null ) ||
			$state['after'] < 0 || $state['after'] > $state['through'] ||
			( $state['campaign_id'] ?? null ) !== $campaignId || $review['campaign_id'] !== $campaignId ||
			( $state['language'] ?? null ) !== $language ||
			( $state['runtime_sha256'] ?? null ) !== $review['producer_runtime_sha256'] ||
			( $installed['capture']['status'] ?? null ) !== 'metadata-match' ||
			( $installed['capture']['matched_triggers'] ?? null ) !== 21 ||
			( $installed['foreign_tables'] ?? null ) !== [] ) {
			throw new RuntimeException( 'Reviewed maintenance requires completed producer and owned capture' );
		}
		foreach ( [ 'database_sha256' => $installed['database_sha256'] ?? null,
			'capture_sha256' => $installed['capture']['metadata_sha256'] ?? null,
			'schema_sha256' => $installed['schema_sha256'] ?? null ] as $key => $observed ) {
			$saved = $state[$key] ?? null;
			$approved = $review[$key];
			if ( $key === 'schema_sha256' && is_array( $saved ) && is_array( $observed ) ) {
				ksort( $saved, SORT_STRING );
				ksort( $observed, SORT_STRING );
				ksort( $approved, SORT_STRING );
			}
			if ( $saved !== $observed || $approved !== $observed ) {
				throw new RuntimeException( 'Reviewed maintenance installation differs: ' . $key );
			}
		}
	}

	public static function assertRuntime( array $review, array $runtime, string $language ): void {
		$compatible = array_key_exists( 'maintenance_compatibility_sha256', $review );
		$observed = $compatible ? 'maintenance_compatibility_sha256' : 'runtime_sha256';
		$approved = $compatible ? 'maintenance_compatibility_sha256' : 'maintenance_runtime_sha256';
		if ( self::contract( $review, $language ) === null ||
			( $runtime['status'] ?? null ) !== 'runtime-observed' ||
			!is_string( $runtime['runtime_sha256'] ?? null ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $runtime['runtime_sha256'] ) ||
			( $runtime[$observed] ?? null ) !== $review[$approved] ) {
			throw new RuntimeException( 'Reviewed maintenance runtime differs' );
		}
	}
}
