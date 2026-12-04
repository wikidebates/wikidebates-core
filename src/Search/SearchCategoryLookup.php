<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\MediaWikiServices;

/** Batch lookup for MediaWiki 1.43. Categories are derived data, not revision proof. */
final class SearchCategoryLookup {
	public const BATCH_SIZE = 100;

	public static function key( array $record ): string {
		return $record['id'] . ':' . $record['revision'];
	}

	/**
	 * Input: records already verified as public current wikitext.
	 * Output: debates, arguments, missing, both, or unavailable by revision key.
	 * A matching page_latest only checks identity; it cannot prove link freshness.
	 */
	public static function fetch( MediaWikiServices $services, string $language, array $records ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Unsupported category language.' );
		}
		if ( count( $records ) > self::BATCH_SIZE ) {
			throw new \InvalidArgumentException( 'Category lookup exceeds batch bound.' );
		}
		if ( !$records ) {
			return [];
		}
		$debates = $language === 'fr' ? 'Débats' : 'Debates';
		$ids = $memberships = $result = [];
		foreach ( $records as $record ) {
			$key = self::key( $record );
			$ids[$record['id']][$key] = $record['revision'];
			$memberships[$key] = [];
			$result[$key] = 'missing';
		}

		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_latest', 'cl_to' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'page_id = cl_from' )
			->where( [
				'cl_from' => array_keys( $ids ),
				'cl_to' => [ $debates, 'Arguments' ],
				'page_namespace' => NS_MAIN,
				'page_is_redirect' => 0,
			] )
			->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			foreach ( $ids[(int)$row->page_id] ?? [] as $key => $revision ) {
				if ( (int)$row->page_latest !== $revision ) {
					$result[$key] = 'unavailable';
					continue;
				}
				$type = match ( $row->cl_to ) {
					$debates => 'debates',
					'Arguments' => 'arguments',
					default => null,
				};
				if ( $type !== null ) {
					$memberships[$key][$type] = true;
				}
			}
		}
		foreach ( $memberships as $key => $types ) {
			if ( $result[$key] === 'unavailable' ) {
				continue;
			}
			$result[$key] = match ( count( $types ) ) {
				0 => 'missing',
				1 => array_key_first( $types ),
				default => 'both',
			};
		}
		return $result;
	}
}
