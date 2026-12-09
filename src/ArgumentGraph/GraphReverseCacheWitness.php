<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * TEST-ONLY candidate: compare complete incoming adjacency of the original
 * closed reverse witness. Do not query just known parents: a new incoming
 * edge from a previously unobserved page must also invalidate the proof.
 *
 * This digest is NOT read authority. GraphRenderCache still checks current
 * core page identity, anonymous permissions and the same final live fence.
 */
final class GraphReverseCacheWitness {
	private const MAX_NODES = 2000;
	private const MAX_ROWS = 10000;

	/** @param array $nodes Canonical, complete reverse witness keyed by page ID */
	public static function digest( IDatabase $db, array $nodes, string $language,
		string $contract, int $epoch ): ?string {
		if ( $nodes === [] || count( $nodes ) > self::MAX_NODES ||
			!in_array( $language, [ 'fr', 'en' ], true ) || $epoch < 1 ||
			$db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			return null;
		}
		foreach ( $nodes as $id => $node ) {
			if ( !is_int( $id ) || $id < 1 || $id > 4294967295 ||
				( $node['id'] ?? null ) !== $id ||
				!is_int( $node['revision'] ?? null ) || !is_string( $node['title'] ?? null ) ) {
				return null;
			}
		}
		$list = implode( ',', array_keys( $nodes ) );
		$pages = $db->tableName( GraphStore::PAGES );
		$edges = $db->tableName( GraphStore::EDGES );
		$pageTable = $db->tableName( 'page' );
		$revisionTable = $db->tableName( 'revision' );
		$now = time();
		$predicate = GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch );
		$lang = $db->addQuotes( $language );
		$format = $db->addQuotes( ArgumentMapProjection::DATA_KEY );
		$sql = "SELECT g.wagp_page, g.wagp_revision, g.wagp_title, g.wagp_touched,
				g.wagp_kind, g.wagp_fingerprint, e.wage_parent, e.wage_type, e.wage_resolution
			FROM $pages AS g
			JOIN $pageTable AS p ON p.page_id=g.wagp_page
			JOIN $revisionTable AS r ON r.rev_id=p.page_latest AND r.rev_page=p.page_id
			LEFT JOIN $edges AS e FORCE INDEX (wage_child_parent) ON e.wage_child=g.wagp_page
			WHERE g.wagp_page IN ($list) AND g.wagp_status='candidate'
				AND g.wagp_language=$lang AND g.wagp_format=$format
				AND g.wagp_valid_until>$now AND p.page_namespace=0
				AND p.page_is_redirect=0 AND p.page_content_model='wikitext' AND r.rev_deleted=0
				AND p.page_latest=g.wagp_revision AND p.page_title=g.wagp_title
				AND p.page_touched=g.wagp_touched AND ($predicate)
			ORDER BY g.wagp_page, e.wage_parent, e.wage_type, e.wage_position
			LIMIT " . ( self::MAX_ROWS + 1 );
		$hash = hash_init( 'sha256' );
		$seen = [];
		$count = 0;
		foreach ( $db->query( $sql, __METHOD__ ) as $row ) {
			$id = (int)$row->wagp_page;
			$parent = $row->wage_parent === null ? null : (int)$row->wage_parent;
			if ( ++$count > self::MAX_ROWS || !isset( $nodes[$id] ) ||
				$nodes[$id]['title'] !== $row->wagp_title ||
				$nodes[$id]['revision'] !== (int)$row->wagp_revision ||
				( $parent !== null && !isset( $nodes[$parent] ) ) ) {
				return null;
			}
			$seen[$id] = true;
			// Stable row order, including zero-edge nodes and multiplicity.
			// Renewal-only fields and the global generation are not content.
			hash_update( $hash, serialize( [
				$id, (int)$row->wagp_revision, $row->wagp_title, $row->wagp_touched,
				(int)$row->wagp_kind, $row->wagp_fingerprint, $parent,
				$row->wage_type === null ? null : (int)$row->wage_type, $row->wage_resolution,
			] ) );
		}
		if ( count( $seen ) !== count( $nodes ) || $db->trxLevel() ) {
			return null;
		}
		return hash_final( $hash );
	}
}
