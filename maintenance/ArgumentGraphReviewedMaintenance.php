<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;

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
		if ( ( $state['capture_sha256'] ?? null ) !== $review['capture_sha256'] ||
			!GraphSqlCapture::matchesBinding( $installed['capture'], $review['capture_sha256'] ) ) {
			throw new RuntimeException( 'Reviewed maintenance installation differs: capture_sha256' );
		}
		foreach ( [ 'database_sha256' => $installed['database_sha256'] ?? null,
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

	/** Both descriptors must already have been independently approved. */
	public static function previousContract( array $previous, array $next, string $language ): string {
		$old = self::contract( $previous, $language );
		$new = self::contract( $next, $language );
		if ( $old === null || $new === null || $old === $new ||
			$previous['review_sha256'] === $next['review_sha256'] ) {
			throw new RuntimeException( 'Handoff requires distinct independently reviewed contracts' );
		}
		foreach ( [ 'language', 'campaign_id', 'database_sha256', 'capture_sha256', 'producer_runtime_sha256' ] as $key ) {
			if ( $previous[$key] !== $next[$key] ) {
				throw new RuntimeException( 'Handoff cannot change migration provenance: ' . $key );
			}
		}
		$oldSchema = $previous['schema_sha256'];
		$newSchema = $next['schema_sha256'];
		ksort( $oldSchema, SORT_STRING );
		ksort( $newSchema, SORT_STRING );
		if ( $oldSchema !== $newSchema ||
			( GraphReadReview::readerContract( $previous, $language ) === null ) !==
				( GraphReadReview::readerContract( $next, $language ) === null ) ) {
			throw new RuntimeException( 'Handoff cannot change schema or reader authority domain' );
		}
		if ( isset( $previous['web_deployment_sha256'] ) &&
			$previous['web_deployment_sha256'] !== $next['web_deployment_sha256'] &&
			$previous['reader_review_sha256'] === $next['reader_review_sha256'] ) {
			throw new RuntimeException( 'Changed web deployment requires separate reader review' );
		}
		return $old;
	}

	public static function assertHandoffConfiguration( array $review, string $language ): void {
		$reader = GraphReadReview::readerContract( $review, $language );
		if ( ( $reader !== null && GraphReadReview::configuredContract( $language ) !== $reader ) ||
			( $reader === null && GraphReadReview::enabled() ) ) {
			throw new RuntimeException( 'Handoff target does not match configured reader authority' );
		}
	}

	/** Observe a configured shared review without exporting the file or path. */
	public static function configuredReviewObservation( string $language ): array {
		$source = defined( 'WD_GRAPH_READ_REVIEW_SOURCE_SHA256' ) ?
			constant( 'WD_GRAPH_READ_REVIEW_SOURCE_SHA256' ) : null;
		$contract = GraphReadReview::configuredContract( $language );
		if ( $contract === null || !is_string( $source ) || !preg_match( '/^[0-9a-f]{64}$/D', $source ) ) {
			return [ 'configured_review_source_sha256' => null, 'configured_review_descriptor_sha256' => null ];
		}
		$review = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig()->get( GraphReadReview::CONFIG );
		ksort( $review, SORT_STRING );
		ksort( $review['schema_sha256'], SORT_STRING );
		return [
			'configured_review_source_sha256' => $source,
			'configured_review_descriptor_sha256' => hash( 'sha256', json_encode( $review, JSON_THROW_ON_ERROR ) ),
		];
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
