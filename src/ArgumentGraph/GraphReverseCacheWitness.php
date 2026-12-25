<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Compare complete incoming adjacency of the original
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
		string $contract, int $epoch, bool $semantic = false, ?array $scope = null,
		?int $subject = null ): ?string {
		if ( $nodes === [] || count( $nodes ) > self::MAX_NODES ||
			!in_array( $language, [ 'fr', 'en' ], true ) || $epoch < 1 ||
			$db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			return null;
		}
		foreach ( $nodes as $id => $node ) {
			if ( !is_int( $id ) || $id < 1 || $id > 4294967295 ||
				( $node['id'] ?? null ) !== $id ||
				!is_int( $node['revision'] ?? null ) || $node['revision'] < 1 || !is_string( $node['title'] ?? null ) ) {
				return null;
			}
		}
		// Only the new semantic proof may use a complete, live local
		// publication. Every reached node (not merely the subject) must
		// be outside its exact incoming impact.
		if ( $scope !== null && ( !$semantic || $subject === null || !isset( $nodes[$subject] ) ||
			!isset( $scope['index_seal'], $scope['publication'] ) || $scope['epoch'] !== $epoch ||
			array_intersect( array_keys( $nodes ), GraphScopedNavigationProof::incomingImpact( $scope ) ) ) ) {
			return null;
		}
		$list = implode( ',', array_keys( $nodes ) );
		$pages = $db->tableName( GraphStore::PAGES );
		$edges = $db->tableName( GraphStore::EDGES );
		$pageTable = $db->tableName( 'page' );
		$revisionTable = $db->tableName( 'revision' );
		$now = time();
		$predicate = $scope === null ? GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch ) :
			GraphScopedNavigationProof::predicate( $db, $subject, $contract, $scope, $now, true );
		if ( $predicate === '1=0' ) {
			return null;
		}
		$observed = $scope['directional']['current'] ?? [];
		$exceptions = $observed ? ' AND p.page_id NOT IN (' . implode( ',', array_column( $observed, 'id' ) ) . ')' : '';
		$identities = [ '(p.page_latest=g.wagp_revision AND p.page_title=g.wagp_title AND p.page_touched=g.wagp_touched' .
			$exceptions . ')' ];
		foreach ( $observed as $node ) {
			$identities[] = '(' . $db->makeList( [
				'p.page_id' => $node['id'], 'p.page_latest' => $node['revision'],
				'p.page_title' => $node['title'], 'p.page_touched' => $node['touched'],
			], IDatabase::LIST_AND ) . ')';
		}
		$identity = '(' . implode( ' OR ', $identities ) . ')';
		// An old public revision must still exist and remain public. We
		// compare navigation semantics, not bypass revision visibility.
		$originalJoin = '';
		if ( $semantic ) {
			$cases = [];
			foreach ( $nodes as $id => $node ) {
				$cases[] = "WHEN $id THEN " . $node['revision'];
			}
			$originalJoin = "JOIN $revisionTable AS original ON original.rev_page=g.wagp_page
				AND original.rev_id=(CASE g.wagp_page " . implode( ' ', $cases ) . " END)
				AND original.rev_deleted=0";
		}
		$lang = $db->addQuotes( $language );
		$format = $db->addQuotes( ArgumentMapProjection::DATA_KEY );
		$sql = "SELECT g.wagp_page, g.wagp_revision, p.page_title AS wagp_title, g.wagp_touched,
				g.wagp_kind, g.wagp_fingerprint, e.wage_parent, e.wage_type, e.wage_resolution
			FROM $pages AS g
			JOIN $pageTable AS p ON p.page_id=g.wagp_page
			JOIN $revisionTable AS r ON r.rev_id=p.page_latest AND r.rev_page=p.page_id
			$originalJoin
			LEFT JOIN $edges AS e FORCE INDEX (wage_child_parent) ON e.wage_child=g.wagp_page
			WHERE g.wagp_page IN ($list) AND g.wagp_status='candidate'
				AND g.wagp_language=$lang AND g.wagp_format=$format
				AND g.wagp_valid_until>$now AND p.page_namespace=0
				AND p.page_is_redirect=0 AND p.page_content_model='wikitext' AND r.rev_deleted=0
				AND $identity AND ($predicate)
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
				( !$semantic && $nodes[$id]['revision'] !== (int)$row->wagp_revision ) ||
				( $parent !== null && !isset( $nodes[$parent] ) ) ) {
				return null;
			}
			$seen[$id] = true;
			// Stable row order, including zero-edge nodes and multiplicity.
			// Renewal-only fields and the global generation are not content.
			$relation = [ $parent, $row->wage_type === null ? null : (int)$row->wage_type, $row->wage_resolution ];
			// v3 exact bytes remain unchanged. v4 separately binds the
			// actual complete incoming adjacency and navigation identity.
			hash_update( $hash, serialize( $semantic ?
				[ $id, $row->wagp_title, (int)$row->wagp_kind, ...$relation ] :
				[ $id, (int)$row->wagp_revision, $row->wagp_title, $row->wagp_touched,
					(int)$row->wagp_kind, $row->wagp_fingerprint, ...$relation ] ) );
		}
		if ( count( $seen ) !== count( $nodes ) || $db->trxLevel() ||
			( $scope !== null && $scope['valid_until'] <= time() ) ) {
			return null;
		}
		return hash_final( $hash );
	}
}
