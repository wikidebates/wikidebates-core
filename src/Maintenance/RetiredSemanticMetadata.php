<?php

namespace MediaWiki\Extension\Wikidebates\Maintenance;

use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use SMW\DataItems\Property;
use SMW\PropertyRegistry;
use SMW\SQLStore\SQLStore;
use SMW\TypesRegistry;
use Wikimedia\Rdbms\IDatabase;

/**
 * One-time CLI migration for the six retired revision/user annotations.
 * Never loaded by a parser hook or a web request. No direct SQL writes.
 */
final class RetiredSemanticMetadata {
	public const FIXED = [
		'_CDAT' => 'smw_fpt_cdat',
		'_MDAT' => 'smw_fpt_mdat',
		'_LEDT' => 'smw_fpt_ledt',
	];
	public const SESP = [
		'___CUSER' => [ '_wpg', 'Page creator', 'smw_di_wikipage' ],
		'___USERREG' => [ '_dat', 'User registration date', 'smw_di_time' ],
		'___USERGROUP' => [ '_txt', 'User group', 'smw_di_blob' ],
	];

	public static function assertDisabled(): void {
		if ( PHP_SAPI !== 'cli' || !defined( 'SMW_VERSION' ) || SMW_VERSION !== '7.4.1' ||
			( $GLOBALS['smwgPageSpecialProperties'] ?? null ) !== [] ||
			ExtensionRegistry::getInstance()->isLoaded( 'SemanticExtraSpecialProperties' ) ) {
			throw new \RuntimeException( 'Requires CLI, SMW 7.4.1, empty automatic property list and unloaded SESP.' );
		}
	}

	/**
	 * Restore storage definitions in this process only, not the annotators.
	 * SMW's normal updater then removes the retired values and maintains
	 * property hashes, auxiliary maps, indexes and usage statistics.
	 */
	public static function registerStorage( SQLStore $store, array $fixed ): void {
		self::assertDisabled();
		$registry = PropertyRegistry::getInstance();
		foreach ( self::SESP as $key => [ $type, $label ] ) {
			$registry->registerProperty( $key, $type, $label, false, false );
		}
		MediaWikiServices::getInstance()->getHookContainer()->register(
			'SMW::SQLStore::AddCustomFixedPropertyTables',
			static function ( array &$properties, array &$prefixes ) use ( $fixed ): void {
				foreach ( $fixed as $key => $table ) {
					if ( ( self::FIXED[$key] ?? null ) !== $table ) {
						throw new \RuntimeException( 'Unexpected retired table.' );
					}
					$properties[$key] = strtolower( $key );
					$prefixes[$key] = 'smw_fpt';
				}
			}
		);
		$store->clear();
		foreach ( $fixed as $key => $table ) {
			if ( $store->findPropertyTableID( new Property( $key ) ) !== $table ) {
				throw new \RuntimeException( 'Unexpected fixed property mapping: ' . $key );
			}
		}
		foreach ( self::SESP as $key => [ , , $table ] ) {
			if ( $store->findPropertyTableID( new Property( $key ) ) !== $table ) {
				throw new \RuntimeException( 'Unexpected shared property mapping: ' . $key );
			}
		}
	}

	/** Exact property ID/table filters; no guessed numeric IDs for SESP. */
	public static function targets( IDatabase $db ): array {
		$targets = [];
		$ids = TypesRegistry::getFixedProperties( 'id' );
		foreach ( self::FIXED as $key => $table ) {
			if ( $db->tableExists( $table, __METHOD__ ) ) {
				$targets[] = [ 'key' => $key, 'table' => $table, 'where' => [] ];
			}
			$targets[] = [ 'key' => $key, 'table' => $key === '_LEDT' ? 'smw_di_wikipage' : 'smw_di_time',
				'where' => [ 'p_id' => (int)$ids[$key] ] ];
		}
		foreach ( self::SESP as $key => [ , , $table ] ) {
			foreach ( [ 'smw_fpt_', 'smw_ftp_sesp_', 'smw_fpt_sesp_' ] as $prefix ) {
				$unexpected = $prefix . strtolower( ltrim( $key, '_' ) );
				if ( $db->tableExists( $unexpected, __METHOD__ ) ) {
					throw new \RuntimeException( 'Dedicated SESP table requires a separate migration: ' . $unexpected );
				}
			}
			$propertyIds = $db->newSelectQueryBuilder()->select( 'smw_id' )->from( 'smw_object_ids' )
				->where( [ 'smw_title' => $key, 'smw_namespace' => SMW_NS_PROPERTY, 'smw_subobject' => '' ] )
				->caller( __METHOD__ )->fetchFieldValues();
			if ( $propertyIds ) {
				$targets[] = [ 'key' => $key, 'table' => $table, 'where' => [ 'p_id' => $propertyIds ] ];
			}
		}
		return $targets;
	}

	/** Include missing/marked/nonlocal subjects in the report, never silently delete them. */
	public static function inventory( IDatabase $db, array $targets ): array {
		$counts = $pages = $unresolved = [];
		foreach ( $targets as $target ) {
			$table = $target['table'];
			$query = $db->newSelectQueryBuilder()
				->select( [ 's_id', 'smw_id', 'smw_title', 'smw_namespace', 'smw_iw', 'page_id',
					'rows' => 'COUNT(*)' ] )->from( $table, 'v' )
				->leftJoin( 'smw_object_ids', 's', 's.smw_id = v.s_id' )
				->leftJoin( 'page', 'p', "p.page_namespace = s.smw_namespace AND p.page_title = s.smw_title AND s.smw_iw = ''" )
				->groupBy( [ 's_id', 'smw_id', 'smw_title', 'smw_namespace', 'smw_iw', 'page_id' ] )
				->caller( __METHOD__ );
			if ( $target['where'] ) {
				$query->where( $target['where'] );
			}
			foreach ( $query->fetchResultSet() as $row ) {
				$count = (int)$row->rows;
				$counts[$target['key']] = ( $counts[$target['key']] ?? 0 ) + $count;
				$title = $row->page_id !== null ?
					Title::makeTitleSafe( (int)$row->smw_namespace, $row->smw_title ) : null;
				if ( $title && $title->canExist() && !$title->isExternal() && !$title->hasFragment() ) {
					$pages[(int)$row->page_id] = $title;
				} else {
					$unresolved[(int)$row->s_id] = ( $unresolved[(int)$row->s_id] ?? 0 ) + $count;
				}
			}
		}
		ksort( $pages, SORT_NUMERIC );
		return [
			'counts' => array_replace( array_fill_keys( array_merge( array_keys( self::FIXED ), array_keys( self::SESP ) ), 0 ), $counts ),
			'pages' => $pages,
			'unresolved_subjects' => count( $unresolved ),
			'unresolved_rows' => array_sum( $unresolved ),
		];
	}
}
