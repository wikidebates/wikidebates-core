<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Independent reader approval. A maintenance-only seal cannot authorize
 * web rendering. The administrative digests are review inputs, not
 * evidence of the bytes executed by HTTP workers or upstream proxies.
 */
final class GraphReadReview {
	public const CONFIG = 'WikidebatesNativeGraphReadReview';

	public static function maintenanceContract( mixed $review, string $language ): ?string {
		$digests = [ 'database_sha256', 'capture_sha256', 'producer_runtime_sha256',
			'maintenance_runtime_sha256', 'review_sha256' ];
		$compatible = is_array( $review ) && array_key_exists( 'maintenance_compatibility_sha256', $review );
		if ( $compatible ) {
			$digests[] = 'maintenance_compatibility_sha256';
		}
		$keys = [ 'language', 'campaign_id', 'schema_sha256', ...$digests ];
		if ( !is_array( $review ) || count( $review ) !== count( $keys ) ||
			array_diff_key( array_fill_keys( $keys, true ), $review ) ||
			!in_array( $language, [ 'fr', 'en' ], true ) || $review['language'] !== $language ||
			!is_string( $review['campaign_id'] ) || !preg_match( '/^[0-9a-f]{32}$/D', $review['campaign_id'] ) ) {
			return null;
		}
		$parts = [ $compatible ? 'wikidebates-graph-reviewed-maintenance-v2' :
			'wikidebates-graph-reviewed-maintenance-v1', $language, $review['campaign_id'] ];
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

	public static function readerContract( mixed $review, string $language ): ?string {
		if ( !is_array( $review ) ) {
			return null;
		}
		foreach ( [ 'web_deployment_sha256', 'reader_review_sha256' ] as $key ) {
			if ( !is_string( $review[$key] ?? null ) || !preg_match( '/^[0-9a-f]{64}$/D', $review[$key] ) ) {
				return null;
			}
		}
		$base = self::maintenanceContract( array_diff_key( $review, [
			'web_deployment_sha256' => true, 'reader_review_sha256' => true,
		] ), $language );
		return $base === null ? null : hash( 'sha256', serialize( [
			'wikidebates-graph-reviewed-read-v1', $base,
			$review['web_deployment_sha256'], $review['reader_review_sha256'],
		] ) );
	}

	/** Malformed non-false configuration also closes old cache admission. */
	public static function enabled(): bool {
		return MediaWikiServices::getInstance()->getMainConfig()->get( self::CONFIG ) !== false;
	}

	public static function configuredContract( string $language ): ?string {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if ( $services->getContentLanguage()->getCode() !== $language ||
			$config->get( GraphNavigationReview::CONFIG ) !== false ||
			$config->get( GraphNavigationCache::PILOT_TITLES ) !== [] ||
			$config->get( GraphNavigationCache::PILOT_CONTRACT ) !== false ) {
			return null;
		}
		return self::readerContract( $config->get( self::CONFIG ), $language );
	}

	/** Check the same epoch on a separate fresh primary, without writes. */
	public static function currentEpochMatches( string $contract, int $epoch, int $until ): bool {
		$now = time();
		if ( $epoch < 1 || $until <= $now || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return false;
		}
		try {
			$db = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$matched = $db->newSelectQueryBuilder()->select( 'wagc_generation' )
				->from( GraphChangeJournal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
					GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch ),
				] )->caller( __METHOD__ )->fetchField();
			return (int)$matched === $epoch && $until > time() && !$db->trxLevel();
		} catch ( DBError $error ) {
			return false;
		}
	}
}
