<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;

/** Shared, public page identity checks and direct HTML links for the portals. */
final class PortalPages {
	public const BATCH_SIZE = 200;

	public static function categoryKey( string $name ): string {
		$title = Title::newFromText( $name, NS_CATEGORY );
		if ( !$title || $title->getNamespace() !== NS_CATEGORY || $title->isExternal() ) {
			throw new \RuntimeException( 'Invalid configured category' );
		}
		return $title->getDBkey();
	}

	/** Read exact local, public, nonredirect pages, optionally in a direct category. */
	public static function read( MediaWikiServices $services, array $keys, ?string $category = null, bool $byId = false,
		?IDatabase $db = null, bool $withRevision = false ): array {
		if ( !$keys ) {
			return [];
		}
		$db ??= $services->getConnectionProvider()->getPrimaryDatabase();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$pages = [];
		$categoryKey = $category === null ? null : self::categoryKey( $category );
		foreach ( array_chunk( array_values( array_unique( array_map( $byId ? 'intval' : 'strval', $keys ) ) ),
			self::BATCH_SIZE ) as $batch ) {
			$query = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest',
					'page_touched', 'page_is_redirect' ] )
				->from( 'page' )
				->join( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
				->where( [ 'page_namespace' => NS_MAIN, ( $byId ? 'page_id' : 'page_title' ) => $batch,
					'page_is_redirect' => 0 ] )
				->andWhere( '(rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
				->caller( __METHOD__ );
			if ( $categoryKey !== null ) {
				$query->join( 'categorylinks', null, 'cl_from = page_id' )
					->andWhere( [ 'cl_to' => $categoryKey ] );
			}
			foreach ( $query->fetchResultSet() as $row ) {
				$title = Title::newFromRow( $row );
				if ( $title && $permissions->userCan( 'read', $anonymous, $title ) ) {
					$page = [ 'title' => $title, 'id' => (int)$row->page_id ];
					if ( $withRevision ) {
						$page['revision'] = (int)$row->page_latest;
					}
					$pages[$byId ? (int)$row->page_id : $row->page_title] = $page;
				}
			}
		}
		return $pages;
	}

	/** Preserve ranking and stop checking candidates once the requested view is filled. */
	public static function takeRanked( array $keys, int $limit, callable $read ): array {
		if ( $limit <= 0 ) {
			return [];
		}
		$rows = [];
		$size = min( $limit, self::BATCH_SIZE );
		for ( $offset = 0; $offset < count( $keys ); $offset += count( $batch ) ) {
			$batch = array_slice( $keys, $offset, $size );
			$public = $read( $batch );
			foreach ( $batch as $key ) {
				if ( isset( $public[$key] ) ) {
					$rows[] = $public[$key];
					if ( count( $rows ) >= $limit ) {
						return $rows;
					}
				}
			}
			// Backfill missing/inaccessible candidates without an N+1 query loop.
			$size = min( self::BATCH_SIZE, max( $limit - count( $rows ), $size * 2 ) );
		}
		return $rows;
	}

	public static function knownLink( ?Parser $parser, Title $title, int $id ): string {
		$parser?->getOutput()->addLink( $title, $id );
		return Html::element( 'a', [ 'href' => $title->getLocalURL(), 'title' => $title->getPrefixedText() ],
			$title->getText() );
	}

	/** User and footer links retain MediaWiki's normal known/missing-link behavior. */
	public static function link( ?Parser $parser, Title $title, string $label ): string {
		$parser?->getOutput()->addLink( $title, $title->getArticleID() );
		return MediaWikiServices::getInstance()->getLinkRenderer()->makeLink( $title, $label );
	}
}
