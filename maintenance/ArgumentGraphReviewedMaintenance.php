<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;

/**
 * Explicit review for handing off the completed migration to the deployed
 * maintenance code. The original migration cursor and provenance are not
 * rewritten. A reviewed-maintenance seal is NOT a web-reader contract.
 */
final class ArgumentGraphReviewedMaintenance {
	public static function contract( mixed $review, string $language ): ?string {
		$digests = [ 'database_sha256', 'capture_sha256', 'producer_runtime_sha256',
			'maintenance_runtime_sha256', 'review_sha256' ];
		$keys = [ 'language', 'campaign_id', 'schema_sha256', ...$digests ];
		if ( !is_array( $review ) || count( $review ) !== count( $keys ) ||
			array_diff_key( array_fill_keys( $keys, true ), $review ) ||
			!in_array( $language, [ 'fr', 'en' ], true ) || $review['language'] !== $language ||
			!is_string( $review['campaign_id'] ) || !preg_match( '/^[0-9a-f]{32}$/D', $review['campaign_id'] ) ) {
			return null;
		}
		$parts = [ 'wikidebates-graph-reviewed-maintenance-v1', $language, $review['campaign_id'] ];
		foreach ( $digests as $key ) {
			if ( !is_string( $review[$key] ) || !preg_match( '/^[0-9a-f]{64}$/D', $review[$key] ) ) {
				return null;
			}
			$parts[] = $review[$key];
		}
		$schema = $review['schema_sha256'];
		if ( !is_array( $schema ) || count( $schema ) !== 3 ) {
			return null;
		}
		foreach ( [ GraphChangeJournal::TABLE, GraphStore::EDGES, GraphStore::PAGES ] as $table ) {
			if ( !is_string( $schema[$table] ?? null ) || !preg_match( '/^[0-9a-f]{64}$/D', $schema[$table] ) ) {
				return null;
			}
			$parts[] = $schema[$table];
		}
		return hash( 'sha256', serialize( $parts ) );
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
		if ( self::contract( $review, $language ) === null ||
			( $runtime['status'] ?? null ) !== 'runtime-observed' ||
			( $runtime['runtime_sha256'] ?? null ) !== $review['maintenance_runtime_sha256'] ) {
			throw new RuntimeException( 'Reviewed maintenance runtime differs' );
		}
	}
}
