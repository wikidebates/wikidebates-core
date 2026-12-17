<?php

namespace MediaWiki\Extension\Wikidebates;

/**
 * Candidate adapter component, not a production entry point.
 * Caller owns deployment identity, campaign lock, authorization, workspace
 * reconciliation and independent host/cache observations.
 */
final class ArgumentTitleMigrationBatch {
	public function __construct(
		private ArgumentTargetMaintenance $writer,
		private ArgumentTitleMigrationReceipt $receipt
	) {
	}

	public function execute( string $wiki, int $after, int $limit, string $approvedDigest,
		callable $authorize, callable $graph, callable $health
	): array {
		$review = $this->writer->previewDisplayedTitleBatch( $wiki, $after, $limit );
		if ( !hash_equals( $review['review_sha256'], $approvedDigest ) ||
			$authorize( $review ) !== true ) {
			throw new \RuntimeException( 'Migration batch not authorized.' );
		}
		$this->receipt->append( [ 'type' => 'reviewed', 'review' => $review ] );
		$gate = function ( string $phase, int $id, int $revision ) use ( $graph, $health ): bool {
			if ( $health( $phase, $id, $revision ) !== true ||
				$graph( $phase, $id, $revision ) !== true ) {
				return false;
			}
			$this->receipt->append( [
				'type' => $phase === 'before' ? 'before-verified' : 'verified',
				'id' => $id,
				'revision' => $revision,
			] );
			return true;
		};
		$result = $this->writer->executeReviewedDisplayedTitleBatch(
			$wiki, $after, $limit, $approvedDigest, $gate,
			fn ( array $event ) => $this->receipt->append( $event )
		);
		$this->receipt->append( [ 'type' => 'batch-result', 'result' => $result ] );
		return $result;
	}
}
