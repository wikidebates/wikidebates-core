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

	/** Producer provenance stays immutable even after the one-time binding migration. */
	private static function assertProvenance( array $state, array $installed, array $review,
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
		if ( ( $state['database_sha256'] ?? null ) !== $review['database_sha256'] ||
			( $state['capture_sha256'] ?? null ) !== $review['capture_sha256'] ||
			!self::sameSchema( $state['schema_sha256'] ?? null, $review['schema_sha256'] ) ) {
			throw new RuntimeException( 'Reviewed maintenance installation differs: producer provenance' );
		}
	}

	private static function sameSchema( mixed $left, mixed $right ): bool {
		if ( !is_array( $left ) || !is_array( $right ) ) {
			return false;
		}
		ksort( $left, SORT_STRING );
		ksort( $right, SORT_STRING );
		return $left === $right;
	}

	/** The independent relation observation is not a new reader review. */
	private static function observedBinding( array $installed ): array {
		$binding = [
			'format' => 'relation-binding-v1',
			'owner_sha256' => $installed['relation_owner_sha256'] ?? null,
			'schema_sha256' => $installed['relation_schema_sha256'] ?? null,
			'capture_sha256' => $installed['capture']['relation_metadata_sha256'] ?? null,
			'continuity_sha256' => $installed['relation_continuity_sha256'] ?? null,
			'epoch_floor' => $installed['relation_epoch'] ?? null,
		];
		foreach ( [ 'owner_sha256', 'capture_sha256', 'continuity_sha256' ] as $key ) {
			if ( !is_string( $binding[$key] ) || !preg_match( '/^[0-9a-f]{64}$/D', $binding[$key] ) ) {
				throw new RuntimeException( 'Incomplete relation binding observation' );
			}
		}
		if ( !is_array( $binding['schema_sha256'] ) || count( $binding['schema_sha256'] ) !== 3 ||
			array_diff( [ 'wk_argument_graph_change', 'wk_argument_graph_edge', 'wk_argument_graph_page' ],
				array_keys( $binding['schema_sha256'] ) ) ||
			!is_int( $binding['epoch_floor'] ) || $binding['epoch_floor'] < 0 ) {
			throw new RuntimeException( 'Incomplete relation schema or continuity observation' );
		}
		foreach ( $binding['schema_sha256'] as $digest ) {
			if ( !is_string( $digest ) || !preg_match( '/^[0-9a-f]{64}$/D', $digest ) ) {
				throw new RuntimeException( 'Incomplete relation schema digest' );
			}
		}
		return $binding;
	}

	public static function assertBinding( array $state, array $installed, array $review,
		string $language, string $campaignId ): void {
		self::assertProvenance( $state, $installed, $review, $language, $campaignId );
		if ( array_key_exists( 'relation_binding', $state ) ) {
			$saved = $state['relation_binding'];
			$observed = self::observedBinding( $installed );
			if ( !is_array( $saved ) || !is_int( $saved['epoch_floor'] ?? null ) ||
				$saved['epoch_floor'] < 0 || $observed['epoch_floor'] < $saved['epoch_floor'] ) {
				throw new RuntimeException( 'Relation installation continuity not demonstrated' );
			}
			$observed['epoch_floor'] = $saved['epoch_floor'];
			if ( !self::sameSchema( $saved['schema_sha256'] ?? null, $observed['schema_sha256'] ) ) {
				throw new RuntimeException( 'Reviewed relation schema differs' );
			}
			$saved['schema_sha256'] = $observed['schema_sha256'];
			ksort( $saved, SORT_STRING );
			ksort( $observed, SORT_STRING );
			if ( $saved !== $observed ) {
				throw new RuntimeException( 'Reviewed relation installation differs' );
			}
			return;
		}
		if ( !GraphSqlCapture::matchesBinding( $installed['capture'], $review['capture_sha256'] ) ||
			( $installed['database_sha256'] ?? null ) !== $review['database_sha256'] ||
			!self::sameSchema( $installed['schema_sha256'] ?? null, $review['schema_sha256'] ) ) {
			throw new RuntimeException( 'Reviewed legacy maintenance installation differs' );
		}
	}

	/** Only the explicitly locked migration CLI calls this; no graph writes. */
	public static function migrateBinding( array $state, array $installed, array $review,
		string $language, string $campaignId ): array {
		self::assertProvenance( $state, $installed, $review, $language, $campaignId );
		if ( array_key_exists( 'relation_binding', $state ) ) {
			// Idempotent after interruption; never fall back to a legacy match.
			self::assertBinding( $state, $installed, $review, $language, $campaignId );
			return $state;
		}
		$capture = $installed['capture'];
		if ( ( $installed['checkpoint_state'] ?? null ) !== 'published' ||
			( $installed['legacy_server_database_sha256'] ?? $installed['database_sha256'] ?? null ) !== $review['database_sha256'] ||
			!self::sameSchema( $installed['schema_sha256'] ?? null, $review['schema_sha256'] ) ||
			!in_array( $review['capture_sha256'], [ $capture['legacy_server_metadata_sha256'] ?? $capture['metadata_sha256'] ?? null,
				$capture['legacy_server_previous_touch_capture_sha256'] ?? $capture['previous_touch_capture_sha256'] ?? null ], true ) ) {
			throw new RuntimeException( 'Exact legacy installation proof required for relation migration' );
		}
		$state['relation_binding'] = self::observedBinding( $installed );
		self::assertBinding( $state, $installed, $review, $language, $campaignId );
		return $state;
	}

	/** Propose only a physical continuity change; the caller must prove
	 * current complete relation equivalence before persisting this value.
	 */
	public static function relocationCandidate( array $state, array $installed, array $review,
		string $language, string $campaignId ): array {
		if ( !is_array( $state['relation_binding'] ?? null ) ||
			!is_string( $state['relation_binding']['continuity_sha256'] ?? null ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $state['relation_binding']['continuity_sha256'] ) ) {
			throw new RuntimeException( 'Migrate the original relation binding before relocation' );
		}
		$observed = self::observedBinding( $installed );
		$next = $state;
		$next['relation_binding']['continuity_sha256'] = $observed['continuity_sha256'];
		self::assertBinding( $next, $installed, $review, $language, $campaignId );
		return $next;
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
			throw new ArgumentGraphReaderAuthorityChanged( 'Handoff target does not match configured reader authority' );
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

/** A reader approval is not evidence that stored relation rows are wrong. */
final class ArgumentGraphReaderAuthorityChanged extends RuntimeException {
}
