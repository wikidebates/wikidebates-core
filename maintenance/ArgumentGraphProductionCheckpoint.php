<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationReview;
use Wikimedia\Rdbms\IDatabase;

/**
 * Short, manually reviewed first-pilot publication. The caller must own
 * the campaign lock and obtain the installation and initialized deployment
 * observations locally, not from a historical diagnostic report.
 * Neither a matching descriptor nor this class constitutes independent
 * review of arbitrary hooks, deployment processes or upstream caches.
 */
final class ArgumentGraphProductionCheckpoint {
	public static function binding( array $state, array $installed, mixed $review,
		string $language, string $campaignId ): string {
		$contract = GraphNavigationReview::contract( $review, $language );
		if ( $contract === null || ( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
			( $state['scan_complete'] ?? null ) !== true ||
			!is_int( $state['after'] ?? null ) || !is_int( $state['through'] ?? null ) ||
			$state['after'] < 0 || $state['after'] > $state['through'] ||
			( $state['campaign_id'] ?? null ) !== $campaignId || $review['campaign_id'] !== $campaignId ||
			( $state['language'] ?? null ) !== $language ||
			( $state['runtime_sha256'] ?? null ) !== $review['producer_runtime_sha256'] ||
			( $installed['capture']['status'] ?? null ) !== 'metadata-match' ||
			( $installed['capture']['matched_triggers'] ?? null ) !== 21 ||
			( $installed['foreign_tables'] ?? null ) !== [] ) {
			throw new RuntimeException( 'Completed producer and owned capture binding required' );
		}
		foreach ( [
			'database_sha256' => $installed['database_sha256'] ?? null,
			'capture_sha256' => $installed['capture']['metadata_sha256'] ?? null,
			'schema_sha256' => $installed['schema_sha256'] ?? null,
		] as $key => $observed ) {
			if ( $key === 'schema_sha256' && is_array( $observed ) &&
				is_array( $state[$key] ?? null ) ) {
				// JSON object key order is immaterial, but key/value types
				// and all three hashes must match exactly.
				$approved = $review[$key];
				$saved = $state[$key];
				ksort( $observed, SORT_STRING );
				ksort( $approved, SORT_STRING );
				ksort( $saved, SORT_STRING );
				if ( $observed === $approved && $observed === $saved ) {
					continue;
				}
			} elseif ( $observed === $review[$key] && $observed === ( $state[$key] ?? null ) ) {
				continue;
			}
			throw new RuntimeException( 'Production installation binding differs: ' . $key );
		}
		return $contract;
	}

	public static function assertDeployment( array $review, array $runtime, mixed $configuredReview,
		mixed $configuredContract, mixed $configuredTitles, string $language ): void {
		$contract = GraphNavigationReview::contract( $review, $language );
		if ( $contract === null || $contract !== GraphNavigationReview::contract( $configuredReview, $language ) ||
			$contract !== $configuredContract || $configuredTitles !== $review['pilot_titles'] ||
			( $runtime['status'] ?? null ) !== 'runtime-observed' ||
			( $runtime['runtime_sha256'] ?? null ) !== $review['deployment_sha256'] ) {
			throw new RuntimeException( 'Reviewed deployment or pilot configuration differs' );
		}
	}

	/**
	 * Recheck the guarded installation/deployment immediately before and
	 * after the existing compact transactional coverage assessment.
	 * No staging repairs, cursor changes or renewal scheduler.
	 * The revoke callback rolls back any failed transaction and clears
	 * only the same owned contract; never silently adopts another seal.
	 */
	public static function publish( IDatabase $db, string $language, string $contract,
		int $seconds, callable $commit, callable $guard, callable $revoke ): array {
		if ( $seconds < 1 || $seconds > 300 ) {
			throw new InvalidArgumentException( 'First-pilot lifetime must be 1-300 seconds' );
		}
		try {
			$guard();
			$commit();
			$epoch = GraphChangeJournal::epoch( $db );
			$commit();
			$result = ArgumentGraphCheckpointAssessment::publishReviewed(
				$db, $language, $contract, $epoch, $seconds );
			$commit();
			$guard();
			$commit();
			if ( $result['checkpoint_written'] && !GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
				$result['status'] = 'blocked';
				$result['reason'] = 'superseded-after-publication';
			}
			$commit();
		} catch ( Throwable $error ) {
			try {
				$revoke();
			} catch ( Throwable $cleanup ) {
				throw new RuntimeException( 'Publication refused; owned revocation failed: ' .
					get_class( $cleanup ) . '; disable the pilot and inspect the private log', 0, $error );
			}
			throw $error;
		}
		if ( $result['status'] === 'blocked' ) {
			$result['revocation'] = $revoke();
		}
		return $result;
	}
}
