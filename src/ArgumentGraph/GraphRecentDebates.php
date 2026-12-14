<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\RecentDebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Current, bounded batch observation for the recent debate portals.
 * Not a production permission to use a checkpoint: the eventual caller
 * still needs reviewed authority and cache isolation. Never mutates a
 * source, graph row, checkpoint, caller transaction or parser cache.
 */
final class GraphRecentDebates {
	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	/** The exact ordered human sample, including revision and touched. */
	public static function sampleDigest( array $sources ): string {
		return hash( 'sha256', serialize( $sources ) );
	}

	private static function fresh( DBConnRef $db ): bool {
		return $db->getType() === 'mysql' && $db->getReferenceRole() === ILoadBalancer::DB_PRIMARY &&
			!$db->trxLevel() && !$db->getFlag( IDatabase::DBO_TRX );
	}

	public static function observe( MediaWikiServices $services, array $names, string $language,
		string $contract, int $limit ): array {
		if ( $limit < 1 || $limit > 250 || !in_array( $language, [ 'fr', 'en' ], true ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			$services->getContentLanguage()->getCode() !== $language ) {
			throw new \InvalidArgumentException( 'Invalid recent debate observation' );
		}
		try {
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( !self::fresh( $db ) ) {
				return self::unavailable( 'fresh-primary-required' );
			}
			$epoch = GraphChangeJournal::epoch( $db );
			if ( !GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
				return self::unavailable( 'fence-unavailable' );
			}
			$sources = [];
			foreach ( RecentDebatePortal::scanHumanSourceRows( $services, $names, 500, $db ) as $source ) {
				$sources[] = $source;
				if ( count( $sources ) === $limit ) {
					break;
				}
			}
			return self::observeOnPrimary( $db, $services, $sources, $language, $contract, $epoch );
		} catch ( DBError $error ) {
			return self::unavailable( 'database-unavailable' );
		}
	}

	/** Current graph identity and, when supplied by the actual SQL scan,
	 * the historical human revision used to determine ordering. Synthetic
	 * callers lacking the latter remain valid diagnostic graph observations,
	 * but cannot claim a complete original file-source witness. */
	public static function observeOnPrimary( DBConnRef $db, MediaWikiServices $services, array $sources,
		string $language, string $contract, int $epoch, ?int $pathRoot = null,
		int $maxRows = 100000, int $maxWork = 1000000 ): array {
		if ( !array_is_list( $sources ) || count( $sources ) > 250 ||
			!in_array( $language, [ 'fr', 'en' ], true ) ||
			$services->getContentLanguage()->getCode() !== $language ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) || $epoch < 1 ) {
			throw new \InvalidArgumentException( 'Invalid recent source binding' );
		}
		$expected = $titles = [];
		foreach ( $sources as $source ) {
			$id = $source['id'] ?? null;
			$title = $source['title'] ?? null;
			if ( !is_int( $id ) || $id < 1 || $id > 4294967295 ||
				!is_string( $title ) || $title === '' || strlen( $title ) > 255 ||
				!is_int( $source['revision'] ?? null ) || $source['revision'] < 1 ||
				!is_string( $source['touched'] ?? null ) ||
				!preg_match( '/^[0-9]{14}$/D', $source['touched'] ) ||
				isset( $expected[$id] ) || isset( $titles[$title] ) ) {
				throw new \InvalidArgumentException( 'Invalid or duplicate recent source identity' );
			}
			$expected[$id] = $source;
			$titles[$title] = true;
		}
		try {
			if ( !self::fresh( $db ) ) {
				return self::unavailable( 'fresh-primary-required' );
			}
			$walk = $sources ? GraphTraversal::walkUpBatch( $db, array_keys( $expected ), $maxRows,
				$contract, time(), $epoch, $maxWork, $pathRoot ) : [
					'status' => 'candidate', 'nodes' => [], 'selected_roots' => [],
					'rows_read' => 0, 'work' => 0,
				];
			if ( $walk['status'] !== 'candidate' ) {
				return $walk;
			}
			// Check every source and ancestor, including roots not selected
			// by the short-chain rule. Do not silently hide one invalid node.
			$permissions = $services->getPermissionManager();
			$anonymous = $services->getUserFactory()->newAnonymous();
			$minimum = PHP_INT_MAX;
			$witness = [];
			foreach ( array_chunk( array_keys( $walk['nodes'] ), 500 ) as $ids ) {
				$seen = [];
				$rows = $db->newSelectQueryBuilder()
					->select( [ 'g.wagp_page', 'g.wagp_revision', 'g.wagp_title', 'g.wagp_kind',
						'g.wagp_touched', 'g.wagp_valid_until' ] )
					->from( GraphStore::PAGES, 'g' )
					->join( 'page', 'p', 'p.page_id=g.wagp_page' )
					->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
					->where( [
						'g.wagp_page' => $ids, 'g.wagp_language' => $language,
						'g.wagp_format' => ArgumentMapProjection::DATA_KEY, 'g.wagp_status' => 'candidate',
						'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0,
						'p.page_content_model' => 'wikitext', 'r.rev_deleted' => 0,
						'p.page_latest=g.wagp_revision', 'p.page_title=g.wagp_title',
						'p.page_touched=g.wagp_touched', 'p.page_latest>0',
						'g.wagp_valid_until>' . $db->addQuotes( time() ),
						GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch ),
					] )->caller( __METHOD__ )->fetchResultSet();
				foreach ( $rows as $row ) {
					$id = (int)$row->wagp_page;
					$node = $walk['nodes'][$id];
					$title = Title::makeTitleSafe( NS_MAIN, $row->wagp_title );
					if ( $node['title'] !== $row->wagp_title || $node['kind'] !== (int)$row->wagp_kind ||
						$node['language'] !== $language || !$title || !$title->canExist() ||
						$title->getDBkey() !== $row->wagp_title ||
						!$permissions->userCan( 'read', $anonymous, $title ) ) {
						return self::unavailable( 'node-or-permission-unavailable' );
					}
					if ( isset( $expected[$id] ) && ( $expected[$id]['title'] !== $row->wagp_title ||
						$expected[$id]['revision'] !== (int)$row->wagp_revision ||
						$expected[$id]['touched'] !== (string)$row->wagp_touched ) ) {
						return self::unavailable( 'source-identity-changed' );
					}
					$seen[$id] = true;
					$witness[] = [ 'id' => $id, 'title' => (string)$row->wagp_title,
						'revision' => (int)$row->wagp_revision ];
					$minimum = min( $minimum, (int)$row->wagp_valid_until );
				}
				if ( count( $seen ) !== count( $ids ) ) {
					return self::unavailable( 'current-state-or-fence-unavailable' );
				}
			}
			// Keep human source order. Within a source use ascending
			// canonical title collation, then exact byte tie. This is a
			// candidate for comparison with the historical SMW sort keys.
			$collator = new \Collator( $language );
			$parents = [];
			foreach ( $sources as $source ) {
				$roots = array_map( static fn ( int $id ): string => $walk['nodes'][$id]['title'],
					array_keys( $walk['selected_roots'][$source['id']] ) );
				usort( $roots, static fn ( string $a, string $b ): int =>
					$collator->compare( str_replace( '_', ' ', $a ), str_replace( '_', ' ', $b ) ) ?:
					strcmp( $a, $b ) );
				$parents[$source['title']] = $roots;
			}
			$related = [];
			if ( $pathRoot !== null ) {
				foreach ( $sources as $source ) {
					if ( array_key_exists( $source['id'], $walk['selected_first_hops'] ?? [] ) ) {
						$first = $walk['selected_first_hops'][$source['id']];
						$related[$source['title']] = $first === null ? '' :
							str_replace( '_', ' ', $walk['nodes'][$first]['title'] );
					}
				}
			}
			$now = time();
			$deadline = $db->newSelectQueryBuilder()->select( 'wagc_valid_until' )
				->from( GraphChangeJournal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
					GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch ),
				] )->caller( __METHOD__ )->fetchField();
			$until = min( $minimum, (int)$deadline );
			if ( !self::fresh( $db ) || $deadline === false || $until <= time() ) {
				return self::unavailable( 'superseded-observation' );
			}
			return [
				'status' => 'candidate', 'authoritative' => false, 'parents' => $parents,
				'repair_epoch' => $epoch, 'valid_until' => $until,
				'cache_witness' => $witness, 'cache_sample' => self::sampleDigest( $sources ),
				'file_sources' => self::fileSources( $sources, $witness ),
				'source_count' => count( $sources ), 'node_count' => count( $walk['nodes'] ),
				'rows_read' => $walk['rows_read'], 'work' => $walk['work'],
			] + ( $pathRoot === null ? [] : [ 'related_arguments' => $related ] );
		} catch ( DBError $error ) {
			return self::unavailable( 'database-unavailable' );
		}
	}

	/** Construct the original manifest without another SQL read.
	 * Include the whole ordered sample and ancestor set, not just displayed roots.
	 */
	private static function fileSources( array $sources, array $witness ): ?array {
		$result = [];
		$add = static function ( int $page, string $title, int $revision ) use ( &$result ): bool {
			if ( $page < 1 || $title === '' || $revision < 1 ) { return false; }
			$row = [ 'pageid' => $page, 'revision' => $revision,
				'namespace' => NS_MAIN, 'title' => $title ];
			if ( isset( $result[$revision] ) && $result[$revision] !== $row ) { return false; }
			$result[$revision] = $row;
			return count( $result ) <= 2000;
		};
		foreach ( $sources as $source ) {
			$human = $source['human_revision'] ?? null;
			if ( !is_int( $human ) || !$add( $source['id'], $source['title'], $human ) ||
				!$add( $source['id'], $source['title'], $source['revision'] ) ) {
				return null;
			}
		}
		foreach ( $witness as $node ) {
			if ( !$add( $node['id'], $node['title'], $node['revision'] ) ) { return null; }
		}
		ksort( $result, SORT_NUMERIC );
		return array_values( $result );
	}
}
