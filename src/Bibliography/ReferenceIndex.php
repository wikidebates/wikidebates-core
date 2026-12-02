<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IDatabase;

/** Rebuildable, wiki-local index. Each row is tied to one current source revision. */
final class ReferenceIndex {
	public const TABLE = 'wk_bibliographic_reference';

	public static function database(): IDatabase {
		return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
	}

	public static function available( IDatabase $db ): bool {
		return $db->tableExists( self::TABLE, __METHOD__ );
	}

	private static function publicSource( object $page, string $language ): array {
		if ( (int)$page->page_namespace !== NS_MAIN || (int)$page->page_is_redirect ||
			(int)$page->page_latest <= 0 ) {
			return [];
		}
		$services = MediaWikiServices::getInstance();
		$title = Title::makeTitle( NS_MAIN, $page->page_title );
		$anonymous = $services->getUserFactory()->newAnonymous();
		if ( !$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ) {
			return [];
		}
		$revision = $services->getRevisionLookup()->getRevisionById(
			(int)$page->page_latest, IDBAccessObject::READ_LATEST
		);
		if ( !$revision || $revision->getPageId() !== (int)$page->page_id ||
			$revision->getVisibility() !== 0 ) {
			return [];
		}
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		return $content instanceof WikitextContent ?
			ReferenceExtractor::extract( $content->getText(), $language ) : [];
	}

	private static function source( IDatabase $db, int $pageId, bool $lock ): ?object {
		$query = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest', 'page_is_redirect' ] )
			->from( 'page' )
			->where( [ 'page_id' => $pageId ] )
			->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		return $query->fetchRow() ?: null;
	}

	/** No index writes: used by the initial audit. */
	public static function preview( int $pageId, string $language ): int {
		$page = self::source( self::database(), $pageId, false );
		return $page ? count( self::publicSource( $page, $language ) ) : 0;
	}

	/**
	 * Replace a page's derived rows atomically. Read the current revision, not
	 * the revision of the triggering hook; delayed updates cannot roll back
	 * a newer edit. No page content, parser cache or semantic data is changed.
	 */
	public static function refresh( int $pageId, string $language ): int {
		$db = self::database();
		if ( !self::available( $db ) ) {
			return 0;
		}
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $pageId, $language ): int {
			$page = self::source( $db, $pageId, true );
			$records = $page ? self::publicSource( $page, $language ) : [];
			$db->delete( self::TABLE, [ 'wbr_page' => $pageId ], __METHOD__ );
			$rows = [];
			foreach ( $records as $record ) {
				$rows[] = [
					'wbr_page' => $pageId,
					'wbr_revision' => (int)$page->page_latest,
					'wbr_hash' => $record['hash'],
					'wbr_fields' => json_encode( $record['fields'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
					'wbr_search' => $record['search'],
				];
			}
			if ( $rows ) {
				$db->insert( self::TABLE, $rows, __METHOD__ );
			}
			return count( $rows );
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * One bounded read of the small derived index for daily monitoring.
	 * No revisions are parsed. Never silently truncate a report.
	 * A row is one exact reference per source page, NOT an occurrence count.
	 */
	public static function auditRecords(): array {
		$db = self::database();
		if ( !self::available( $db ) ) {
			throw new \RuntimeException( 'Bibliography index not installed. Run the schema update and rebuild first.' );
		}
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'b.wbr_hash', 'b.wbr_fields', 'p.page_id', 'p.page_title' ] )
			->from( self::TABLE, 'b' )
			->join( 'page', 'p', 'p.page_id = b.wbr_page AND p.page_latest = b.wbr_revision' )
			->join( 'revision', 'r', 'r.rev_id = b.wbr_revision AND r.rev_page = p.page_id' )
			->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0, 'r.rev_deleted' => 0 ] )
			->orderBy( [ 'b.wbr_page', 'b.wbr_hash' ] )->limit( 100001 )
			->caller( __METHOD__ )->fetchResultSet();
		$services = MediaWikiServices::getInstance();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$permissions = $services->getPermissionManager();
		$records = [];
		$lastPage = 0;
		$readable = false;
		$scanned = $public = $pages = 0;
		foreach ( $rows as $row ) {
			if ( ++$scanned > 100000 ) {
				throw new \RuntimeException( 'Daily audit row cap exceeded; no incomplete report produced.' );
			}
			$page = (int)$row->page_id;
			if ( $page !== $lastPage ) {
				$lastPage = $page;
				$title = Title::makeTitle( NS_MAIN, $row->page_title );
				$readable = $permissions->userCan( 'read', $anonymous, $title );
				$pages += (int)$readable;
			}
			if ( !$readable ) {
				continue;
			}
			$public++;
			$hash = $row->wbr_hash;
			$fields = json_decode( $row->wbr_fields, true, 512, JSON_THROW_ON_ERROR );
			if ( !is_array( $fields ) ||
				hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) !== $hash ) {
				throw new \RuntimeException( 'Inconsistent index metadata hash; rebuild before auditing.' );
			}
			$records[$hash] ??= [ 'hash' => $hash, 'fields' => $fields, 'page_count' => 0 ];
			$records[$hash]['page_count']++;
		}
		return [
			'statistics' => [ 'index_rows_scanned' => $scanned, 'public_index_rows' => $public,
				'pages_with_indexed_references' => $pages ],
			'references' => array_values( $records ),
		];
	}

	/**
	 * Only read currently visible, publicly readable source revisions.
	 * Use primary rather than replica: stale replica visibility is unsafe.
	 * The LIKE scan touches only the small bibliography index, never wikitext.
	 */
	public static function search( string $query, string $field, User $user ): array {
		$terms = ReferenceExtractor::terms( $query );
		if ( !$terms || !in_array( $field, [ 'work', 'article' ], true ) ) {
			return [];
		}
		$db = self::database();
		if ( !self::available( $db ) ) {
			return [];
		}
		$conditions = [
			'p.page_namespace' => NS_MAIN,
			'p.page_is_redirect' => 0,
			'r.rev_deleted' => 0,
		];
		foreach ( $terms as $term ) {
			$conditions[] = 'b.wbr_search ' . $db->buildLike( $db->anyString(), $term, $db->anyString() );
		}
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'b.wbr_hash', 'b.wbr_fields', 'p.page_id', 'p.page_title' ] )
			->from( self::TABLE, 'b' )
			->join( 'page', 'p', 'p.page_id = b.wbr_page AND p.page_latest = b.wbr_revision' )
			->join( 'revision', 'r', 'r.rev_id = b.wbr_revision AND r.rev_page = p.page_id' )
			->where( $conditions )
			->orderBy( [ 'b.wbr_hash', 'p.page_id' ] )
			->limit( 500 )
			->caller( __METHOD__ )
			->fetchResultSet();

		$services = MediaWikiServices::getInstance();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$readable = [];
		$results = [];
		$normalized = ReferenceExtractor::normalize( $query );
		$scanned = 0;
		foreach ( $rows as $row ) {
			$scanned++;
			$pageId = (int)$row->page_id;
			if ( !array_key_exists( $pageId, $readable ) ) {
				$title = Title::makeTitle( NS_MAIN, $row->page_title );
				$readable[$pageId] = $permissions->userCan( 'read', $anonymous, $title ) &&
					$permissions->userCan( 'read', $user, $title );
			}
			if ( !$readable[$pageId] ) {
				continue;
			}
			$fields = json_decode( $row->wbr_fields, true, 512, JSON_THROW_ON_ERROR );
			if ( empty( $fields[$field] ) ) {
				continue;
			}
			// A URL may point to a particular copy or passage. Group only
			// identical metadata apart from the URL; keep exact source hashes
			// in the stored index and in reconciliation snapshots.
			$link = $fields['link'] ?? null;
			unset( $fields['link'] );
			$identity = $fields;
			ksort( $identity, SORT_STRING );
			$hash = hash( 'sha256', json_encode( $identity, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
			if ( !isset( $results[$hash] ) ) {
				$title = ReferenceExtractor::normalize( $fields[$field] );
				$results[$hash] = [
					'fields' => $fields,
					'pages' => [],
					'links' => [],
					'rank' => $title === $normalized ? 0 : ( str_starts_with( $title, $normalized ) ? 1 : 2 ),
				];
			}
			$results[$hash]['pages'][$pageId] = true;
			if ( $link !== null && $link !== '' ) {
				$results[$hash]['links'][$link] = true;
			}
		}
		foreach ( $results as &$result ) {
			$result['uses'] = count( $result['pages'] );
			// Do not propose an arbitrary URL. When the SQL candidate
			// cap is reached we cannot establish uniqueness either.
			if ( $scanned < 500 && count( $result['links'] ) === 1 ) {
				$result['fields']['link'] = array_key_first( $result['links'] );
			}
			unset( $result['pages'], $result['links'] );
		}
		unset( $result );
		usort( $results, static fn ( array $a, array $b ): int =>
			[ $a['rank'], -$a['uses'], $a['fields'][$field] ] <=>
			[ $b['rank'], -$b['uses'], $b['fields'][$field] ]
		);
		return array_map( static fn ( array $item ): array => $item['fields'], array_slice( $results, 0, 10 ) );
	}
}
