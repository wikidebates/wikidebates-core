<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;

/**
 * Staging-only writer. Deliberately not registered in the manifest, hooks,
 * renderer, API or maintenance entry points. Never serves candidate rows.
 */
final class GraphStore {
	public const PAGES = 'wk_argument_graph_page';
	public const EDGES = 'wk_argument_graph_edge';

	public static function database(): IDatabase {
		return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
	}

	public static function available( IDatabase $db ): bool {
		return $db->tableExists( self::PAGES, __METHOD__ ) &&
			$db->tableExists( self::EDGES, __METHOD__ );
	}

	/** Explicit internal staging only; no automatic reads or writes on a web request. */
	public static function stage( Title $title ): string {
		$db = self::database();
		if ( !self::available( $db ) ) {
			return 'not-installed';
		}
		$candidate = GraphCandidate::capture( $title );
		return $candidate ? self::replace( $db, $candidate ) : 'unavailable';
	}

	private static function replace( IDatabase $db, GraphCandidate $candidate ): string {
		$id = $candidate->identity['pageId'];
		$revision = $candidate->identity['revisionId'];
		$hash = hash( 'sha256', json_encode( $candidate->edges, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $candidate, $id, $revision, $hash ): string {
			// Serialize writers for the same source with ordinary MediaWiki page edits.
			$page = $db->newSelectQueryBuilder()
				->select( [ 'page_latest', 'page_namespace', 'page_title', 'page_touched', 'page_is_redirect', 'rev_deleted' ] )
				->from( 'page' )->join( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
				->where( [ 'page_id' => $id ] )
				->forUpdate()->caller( __METHOD__ )->fetchRow();
			if ( !$page || (int)$page->page_latest !== $revision ||
				(int)$page->page_namespace !== NS_MAIN || (int)$page->page_is_redirect || (int)$page->rev_deleted !== 0 ||
				$page->page_title !== $candidate->title->getDBkey() ||
				(string)$page->page_touched !== $candidate->identity['touched'] ||
				!$candidate->sourceStillCurrent() ) {
				return 'stale';
			}
			$state = [
				'wagp_page' => $id,
				'wagp_revision' => $revision,
				'wagp_title' => $candidate->title->getDBkey(),
				'wagp_touched' => $candidate->identity['touched'],
				'wagp_fingerprint' => $candidate->identity['fingerprint'],
				'wagp_kind' => $candidate->kind,
				'wagp_language' => $candidate->language,
				'wagp_status' => 'candidate',
				'wagp_format' => ArgumentMapProjection::DATA_KEY,
				'wagp_valid_until' => $candidate->validUntil,
				'wagp_dependencies' => json_encode( $candidate->dependencies, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
				'wagp_edges_hash' => $hash,
			];
			$oldHash = $db->newSelectQueryBuilder()->select( 'wagp_edges_hash' )
				->from( self::PAGES )->where( [ 'wagp_page' => $id ] )
				->forUpdate()->caller( __METHOD__ )->fetchField();
			// Even a zero-edge projection has a state row. Missing state is not empty.
			$db->delete( self::PAGES, [ 'wagp_page' => $id ], __METHOD__ );
			$db->insert( self::PAGES, $state, __METHOD__ );
			if ( $oldHash !== $hash ) {
				$db->delete( self::EDGES, [ 'wage_parent' => $id ], __METHOD__ );
				foreach ( array_chunk( $candidate->edges, 200 ) as $chunk ) {
					$db->insert( self::EDGES, array_map( static fn ( array $row ): array =>
						[ 'wage_parent' => $id ] + $row, $chunk ), __METHOD__ );
				}
			}
			return $oldHash === $hash ? 'unchanged-edges' : 'staged';
		}, IDatabase::ATOMIC_CANCELABLE );
	}
}
