<?php

namespace MediaWiki\Extension\Wikidebates\Tests;

use MediaWiki\Extension\Wikidebates\PortalPages;
use MediaWiki\Extension\Wikidebates\RecentEditPolicy;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

/** Diagnostic alternative only. Never called by the production parser. */
final class RecentDebateSourceCandidate {
	public static function read( MediaWikiServices $services, array $names, int $limit, ?int $batchSize = null ): array {
		$batchSize ??= $limit;
		if ( $batchSize < 1 || $batchSize > $limit ) {
			throw new \InvalidArgumentException( 'Invalid candidate batch size' );
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$bots = RecentEditPolicy::botActorIds( $db );
		$latest = RecentEditPolicy::latestHumanRevisionSQL( $db, 'p', $bots );
		$membership = $db->newSelectQueryBuilder()
			->select( '1' )->from( 'categorylinks', 'cl' )
			->where( 'cl.cl_from = p.page_id' )
			->andWhere( [ 'cl.cl_to' => [ PortalPages::categoryKey( $names['debates'] ),
				PortalPages::categoryKey( $names['arguments'] ) ] ] )
			->getSQL();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$rows = [];
		$cursor = null;
		do {
			$query = $db->newSelectQueryBuilder()
				->select( [ 'page_id' => 'p.page_id', 'page_namespace' => 'p.page_namespace',
					'page_title' => 'p.page_title', 'page_latest' => 'p.page_latest',
					'page_touched' => 'p.page_touched', 'page_is_redirect' => 'p.page_is_redirect',
					'rev_id' => 'r.rev_id', 'rev_timestamp' => 'r.rev_timestamp' ] )
				->from( 'page', 'p' )
				->join( 'revision', 'latest_rev', 'latest_rev.rev_id = p.page_latest AND latest_rev.rev_page = p.page_id' )
				->join( 'revision', 'r', 'r.rev_id = (' . $latest . ')' )
				->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0 ] )
				->andWhere( '(latest_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
				->andWhere( 'EXISTS (' . $membership . ')' )
				->orderBy( [ 'r.rev_timestamp', 'r.rev_id' ], 'DESC' )
				->limit( $batchSize )->caller( __METHOD__ );
			if ( $cursor !== null ) {
				$query->andWhere( $db->expr( 'r.rev_timestamp', '<', $cursor[0] )
					->orExpr( $db->expr( 'r.rev_timestamp', '=', $cursor[0] )->and( 'r.rev_id', '<', $cursor[1] ) ) );
			}
			$count = 0;
			foreach ( $query->fetchResultSet() as $row ) {
				$count++;
				$cursor = [ (string)$row->rev_timestamp, (int)$row->rev_id ];
				$title = Title::newFromRow( $row );
				if ( $title && $permissions->userCan( 'read', $anonymous, $title ) ) {
					$rows[] = $title->getDBkey();
					if ( count( $rows ) >= $limit ) {
						return $rows;
					}
				}
			}
		} while ( $count === $batchSize );
		return $rows;
	}
}
