<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

/**
 * Domain separation for a future explicitly reviewed production publication.
 * A descriptor is an administrative approval input, NOT evidence that its
 * stated digests are correct. A separate publisher must verify the live
 * installation, producer and deployment binding before issuing this seal.
 * No production publisher is implemented by this class.
 */
final class GraphNavigationReview {
	public const CONFIG = 'WikidebatesNativeGraphNavigationReview';

	public static function contract( mixed $review, string $language ): ?string {
		$digests = [ 'database_sha256', 'capture_sha256', 'producer_runtime_sha256',
			'deployment_sha256', 'review_sha256' ];
		$keys = [ 'language', 'campaign_id', 'schema_sha256', 'pilot_titles', ...$digests ];
		if ( !is_array( $review ) || count( $review ) !== count( $keys ) ||
			array_diff_key( array_fill_keys( $keys, true ), $review ) ||
			!in_array( $language, [ 'fr', 'en' ], true ) || $review['language'] !== $language ||
			!is_string( $review['campaign_id'] ) || !preg_match( '/^[0-9a-f]{32}$/D', $review['campaign_id'] ) ) {
			return null;
		}
		$titles = $review['pilot_titles'];
		if ( !is_array( $titles ) || !array_is_list( $titles ) || !$titles || count( $titles ) > 10 ) {
			return null;
		}
		foreach ( $titles as $title ) {
			if ( !is_string( $title ) || $title === '' || strlen( $title ) > 255 ||
				preg_match( '//u', $title ) !== 1 || preg_match( '/[\s\x00-\x1f\x7f#]/u', $title ) ) {
				return null;
			}
		}
		if ( count( array_unique( $titles ) ) !== count( $titles ) ) {
			return null;
		}
		$parts = [ 'wikidebates-graph-reviewed-navigation-v2', $language, $review['campaign_id'], $titles ];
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
}
