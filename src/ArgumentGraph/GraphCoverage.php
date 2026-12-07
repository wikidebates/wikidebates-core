<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use Wikimedia\Rdbms\IDatabase;

/**
 * Diagnostic structural coverage checks on the primary database.
 * Passing these checks is necessary for the proposed all-source gate,
 * not sufficient for an authoritative graph. There is deliberately no
 * certified/ready flag, cached result, or production renderer caller.
 */
final class GraphCoverage {
	/**
	 * Start from current pages, NOT the graph table. In particular a newly
	 * created nonredirect page with no state must cause a gap.
	 *
	 * Assumes the experimental schema exists. SQL errors must propagate.
	 * Null means no structural gap was observed by this statement only.
	 */
	public static function sourceGap( IDatabase $db, string $language, int $now ): ?int {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $now < 1 ) {
			throw new \InvalidArgumentException( 'Invalid coverage language or time' );
		}
		$edges = $db->tableName( GraphStore::EDGES );
		$positive = "(g.wagp_kind IN (1, 2) AND g.wagp_status=" . $db->addQuotes( 'candidate' ) . ')';
		$negative = '(g.wagp_kind=0 AND g.wagp_status=' . $db->addQuotes( GraphCandidate::NO_CALL_STATUS ) .
			' AND g.wagp_edges_hash=' . $db->addQuotes( hash( 'sha256', '[]' ) ) .
			" AND NOT EXISTS (SELECT 1 FROM $edges AS e WHERE e.wage_parent=g.wagp_page))";
		$gap = implode( ' OR ', [
			'g.wagp_page IS NULL',
			'p.page_latest <= 0',
			'r.rev_id IS NULL',
			'r.rev_deleted IS NULL',
			'r.rev_deleted <> 0',
			'p.page_content_model IS NULL',
			'p.page_content_model <> ' . $db->addQuotes( 'wikitext' ),
			'g.wagp_revision <> p.page_latest',
			'g.wagp_title <> p.page_title',
			'g.wagp_touched <> p.page_touched',
			"NOT ($positive OR $negative)",
			'g.wagp_language <> ' . $db->addQuotes( $language ),
			'g.wagp_format <> ' . $db->addQuotes( ArgumentMapProjection::DATA_KEY ),
			'g.wagp_valid_until <= ' . $db->addQuotes( $now ),
		] );
		$value = $db->newSelectQueryBuilder()->select( 'p.page_id' )
			->from( 'page', 'p' )
			->leftJoin( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->leftJoin( GraphStore::PAGES, 'g', 'g.wagp_page = p.page_id' )
			->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0, "($gap)" ] )
			->limit( 1 )->caller( __METHOD__ )->fetchField();
		return $value === false ? null : (int)$value;
	}

	/** Catch a staged source that has disappeared, moved out, or become a redirect. */
	public static function obsoleteState( IDatabase $db ): ?int {
		$value = $db->newSelectQueryBuilder()->select( 'g.wagp_page' )
			->from( GraphStore::PAGES, 'g' )
			->leftJoin( 'page', 'p', 'p.page_id = g.wagp_page' )
			->where( '(p.page_id IS NULL OR p.page_namespace <> ' . (int)NS_MAIN . ' OR p.page_is_redirect <> 0)' )
			->limit( 1 )->caller( __METHOD__ )->fetchField();
		return $value === false ? null : (int)$value;
	}

	/** An edge must have a source state, even for an unresolved child. */
	public static function orphanEdge( IDatabase $db ): ?int {
		$value = $db->newSelectQueryBuilder()->select( 'e.wage_parent' )
			->from( GraphStore::EDGES, 'e' )
			->leftJoin( GraphStore::PAGES, 'g', 'g.wagp_page = e.wage_parent' )
			->where( 'g.wagp_page IS NULL' )
			->limit( 1 )->caller( __METHOD__ )->fetchField();
		return $value === false ? null : (int)$value;
	}

	/** Bounded numeric diagnostics of unresolved relation occurrences; no titles or text. */
	public static function unresolvedEdges( IDatabase $db ): array {
		$unresolved = [];
		$rows = $db->newSelectQueryBuilder()->select( [
			'wage_parent', 'wage_type', 'wage_position', 'wage_target_page',
			'wage_target_revision', 'wage_resolution',
		] )->from( GraphStore::EDGES )
			->where( "(wage_target_title IS NOT NULL OR wage_resolution <> 'invalid') " .
				"AND wage_resolution NOT IN ('argument','wrong-kind','missing','broken-redirect')" )
			->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )->limit( 101 )
			->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			$unresolved[] = [
				'source_id' => (int)$row->wage_parent,
				'role' => (int)$row->wage_type,
				'position' => (int)$row->wage_position,
				'target_id' => $row->wage_target_page === null ? null : (int)$row->wage_target_page,
				'target_revision' => $row->wage_target_revision === null ? null : (int)$row->wage_target_revision,
				'resolution' => $row->wage_resolution,
			];
		}
		return [
			'unresolved_sample' => array_slice( $unresolved, 0, 100 ),
			'unresolved_sample_truncated' => count( $unresolved ) > 100,
		];
	}

	/** For audit/benchmark only; three statements, not an atomic publication seal. */
	public static function inspect( IDatabase $db, string $language, int $now ): array {
		return [
			'source_gap' => self::sourceGap( $db, $language, $now ),
			'obsolete_state' => self::obsoleteState( $db ),
			'orphan_edge' => self::orphanEdge( $db ),
			'coverage_certified' => false,
		];
	}
}
